<?php
// Accounts: anyone can make one. The first account is the owner, who sets up the Telegram bot.
//   GET                                                            → {"user": {"name", "admin"} | null}
//   POST {"action":"signup","name":"…","password":"…"}             → makes an account and logs in
//   POST {"action":"login","name":"…","password":"…","remember":true}
//   POST {"action":"logout"}
//   POST {"action":"password","old":"…","new":"…"}                 → logs this account out everywhere else
// POSTs need the header "X-Prijsalerts: 1".
declare(strict_types=1);
require __DIR__ . '/_tw.php';

const MIN_PASSWORD = 10;

function me(?array $u): array {
    return ['user' => $u ? ['name' => $u['name'], 'admin' => !empty($u['admin'])] : null];
}
function check_password(string $pw): void {
    if (mb_strlen($pw) < MIN_PASSWORD) fail(400, 'Kies een wachtwoord van minstens ' . MIN_PASSWORD . ' tekens.');
    if (strlen($pw) > 200) fail(400, 'Dat wachtwoord is te lang.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { start_api('GET', false); echo json_encode(me(current_user()), JSON_UNESCAPED_UNICODE); exit; }

start_api('POST', false);
$in = json_input(10000);
$name = trim(preg_replace('/\s+/u', ' ', (string)($in['name'] ?? '')));
$pw = (string)($in['password'] ?? '');

switch ($in['action'] ?? '') {
    case 'signup':
        if (!preg_match('/^[\p{L}\p{N}][\p{L}\p{N} ._-]{1,39}$/u', $name)) fail(400, 'Kies een gebruikersnaam van 2 tot 40 letters of cijfers (spaties, punt, streepje en liggend streepje mogen ook).');
        check_password($pw);
        if (ip_count('signup', 86400, 0) >= SIGNUPS_PER_IP) fail(429, 'Er zijn vandaag al genoeg accounts gemaakt vanaf dit adres. Probeer het morgen opnieuw.');
        $user = null;
        with_users(function (array $us) use ($name, $pw, &$user) {
            foreach ($us as $u) if (mb_strtolower($u['name']) === mb_strtolower($name)) fail(409, 'Die gebruikersnaam is al bezet. Kies een andere.');
            if (count($us) >= MAX_USERS) fail(403, 'Er kunnen op dit moment geen nieuwe accounts bij.');
            $user = ['id' => $us ? max(array_column($us, 'id')) + 1 : 1, 'name' => $name, 'hash' => password_hash($pw, PASSWORD_DEFAULT),
                     'v' => 1, 'admin' => !$us, 'created' => time()];
            $us[] = $user;
            return $us;
        });
        ip_count('signup', 86400);
        // The very first account takes over the list (and Telegram chat) from before there were accounts.
        if ($user['admin']) {
            $old = data_dir() . '/alerts.json';
            if (is_file($old) && !is_file(alerts_file($user['id']))) @rename($old, alerts_file($user['id']));
            $t = telegram();
            if (!empty($t['chat'])) { update_user($user['id'], ['tg_chat' => (int)$t['chat'], 'tg_name' => (string)($t['chat_name'] ?? '')]); unset($t['chat'], $t['chat_name']); save_telegram($t); }
        }
        start_session($user, true);
        echo json_encode(me($user), JSON_UNESCAPED_UNICODE);
        exit;

    case 'login':
        if (ip_count('login', 900, 0) >= LOGIN_TRIES) fail(429, 'Te veel mislukte pogingen. Probeer het over een kwartier opnieuw.');
        $u = user_by_name($name);
        if (!$u || !password_verify($pw, (string)$u['hash'])) {
            ip_count('login', 900);
            usleep(800000);   // slows down guessing
            fail(401, 'Gebruikersnaam of wachtwoord klopt niet.');
        }
        if (password_needs_rehash($u['hash'], PASSWORD_DEFAULT)) update_user((int)$u['id'], ['hash' => password_hash($pw, PASSWORD_DEFAULT)]);
        start_session($u, !empty($in['remember']));
        echo json_encode(me($u), JSON_UNESCAPED_UNICODE);
        exit;

    case 'logout':
        end_session();
        echo json_encode(me(null));
        exit;

    case 'password':
        $u = current_user();
        if (!$u) fail(401, 'Log eerst in.');
        if (!password_verify((string)($in['old'] ?? ''), (string)$u['hash'])) { usleep(800000); fail(400, 'Je huidige wachtwoord klopt niet.'); }
        check_password((string)($in['new'] ?? ''));
        $u['v'] = (int)($u['v'] ?? 0) + 1;
        update_user((int)$u['id'], ['hash' => password_hash((string)$in['new'], PASSWORD_DEFAULT), 'v' => $u['v']]);
        start_session($u, true);   // this browser stays logged in
        echo json_encode(me($u), JSON_UNESCAPED_UNICODE);
        exit;
}
fail(400, 'Onbekende actie.');
