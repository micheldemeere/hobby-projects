<?php
// Telegram messages. One bot for the whole site (set up by the owner); each account links its own chat.
//   GET                                   → {"ready", "bot", "admin", "connected", "chat", "link"}
//   POST {"action":"token","token":"…"}   → owner only: checks the bot token with Telegram and saves it
//   POST {"action":"bot_off"}             → owner only: forgets the bot (nobody gets messages any more)
//   POST {"action":"start"}               → gives a link t.me/<bot>?start=<code> for this account (valid 30 minutes)
//   POST {"action":"check"}               → after pressing Start in Telegram: links the chat and sends a welcome
//   POST {"action":"test"}                → sends a test message to this account's chat
//   POST {"action":"off"}                 → this account gets no more messages
// The token is never sent back.
declare(strict_types=1);
require __DIR__ . '/_tw.php';

function status(?string $link = null): array {
    $t = telegram();
    $u = user_by_id(uid()) ?? [];
    $ready = !empty($t['token']) && !empty($t['bot']);
    return [
        'ready' => $ready, 'bot' => (string)($t['bot'] ?? ''), 'admin' => !empty($u['admin']),
        'connected' => $ready && !empty($u['tg_chat']), 'chat' => (string)($u['tg_name'] ?? ''),
        'link' => $link ?? (($u['tg_until'] ?? 0) > time() && $ready ? 'https://t.me/' . $t['bot'] . '?start=' . $u['tg_code'] : ''),
    ];
}
function owner_only(): void {
    if (empty(current_user()['admin'])) fail(403, 'Alleen de beheerder kan de bot instellen.');
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { start_api(); echo json_encode(status(), JSON_UNESCAPED_UNICODE); exit; }

start_api('POST');
$in = json_input(10000);
$t = telegram();
$link = null;

switch ($in['action'] ?? '') {
    case 'token':
        owner_only();
        $token = trim((string)($in['token'] ?? ''));
        if (!preg_match('/^\d{5,12}:[A-Za-z0-9_-]{30,60}$/', $token)) fail(400, 'Dat lijkt geen bot-token. Het ziet eruit als 123456789:ABCdef… (cijfers, dubbele punt, lange code).');
        $me = tg_call($token, 'getMe');
        if ($me === null) fail(502, 'Telegram is niet bereikbaar vanaf de server. Probeer het later opnieuw.');
        if (!($me['ok'] ?? false)) fail(400, 'Telegram kent dit token niet. Kopieer het nog eens uit je gesprek met BotFather.');
        if (($t['token'] ?? '') !== $token) with_users(function (array $us) {   // another bot: chats have to be linked again
            foreach ($us as &$u) unset($u['tg_chat'], $u['tg_name'], $u['tg_code'], $u['tg_until']);
            return $us;
        });
        save_telegram(['token' => $token, 'bot' => (string)($me['result']['username'] ?? ''), 'offset' => 0]);
        break;
    case 'bot_off':
        owner_only();
        save_telegram(null);
        break;
    case 'start':
        if (empty($t['token'])) fail(400, 'Telegram-berichten zijn nog niet ingesteld door de beheerder.');
        $code = bin2hex(random_bytes(8));
        update_user(uid(), ['tg_code' => $code, 'tg_until' => time() + 1800]);
        $link = 'https://t.me/' . $t['bot'] . '?start=' . $code;
        break;
    case 'check':
        if (empty($t['token'])) fail(400, 'Telegram-berichten zijn nog niet ingesteld door de beheerder.');
        tg_poll();
        if (empty(user_by_id(uid())['tg_chat'])) fail(404, "Ik heb je Start nog niet gezien. Open de link, tik in Telegram op Start en probeer het opnieuw.");
        break;
    case 'test':
        $chat = (int)(user_by_id(uid())['tg_chat'] ?? 0);
        if (!tg_send($chat, "🔔 Testbericht van Prijsalerts. Zo ziet een melding eruit:\n📉 <b>Voorbeeldproduct</b>\n€ 899,00 → <b>€ 849,00</b> (−€ 50,00) bij Voorbeeldwinkel")) fail(502, 'Het testbericht kwam niet aan. Koppel Telegram opnieuw.');
        break;
    case 'off':
        with_users(function (array $us) {
            foreach ($us as &$u) if ((int)$u['id'] === uid()) unset($u['tg_chat'], $u['tg_name'], $u['tg_code'], $u['tg_until']);
            return $us;
        });
        break;
    default:
        fail(400, 'Onbekende actie.');
}
echo json_encode(status($link), JSON_UNESCAPED_UNICODE);
