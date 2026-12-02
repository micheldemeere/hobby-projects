<?php
// Set up Telegram messages from the page.
//   GET                                   → {"connected":bool, "bot":"naam_bot", "chat":"Michel"}
//   POST {"action":"token","token":"…"}   → checks the bot token with Telegram and saves it
//   POST {"action":"link"}                → finds your chat (after you pressed Start in the bot) and sends a test
//   POST {"action":"test"}                → sends a test message
//   POST {"action":"off"}                 → forgets the bot and the chat
// POSTs need the header "X-Prijsalerts: 1", as save.php. The token is never sent back.
declare(strict_types=1);
require __DIR__ . '/_tw.php';

function status(): array {
    $t = telegram();
    return ['connected' => !empty($t['token']) && !empty($t['chat']), 'bot' => (string)($t['bot'] ?? ''), 'chat' => (string)($t['chat_name'] ?? ''), 'has_token' => !empty($t['token'])];
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET') { start_api(); echo json_encode(status(), JSON_UNESCAPED_UNICODE); exit; }

start_api('POST');
if (($_SERVER['HTTP_X_PRIJSALERTS'] ?? '') !== '1') fail(403, 'Niet toegestaan.');
$in = json_decode((string)file_get_contents('php://input', false, null, 0, 10000), true);
if (!is_array($in)) fail(400, 'Ongeldige aanvraag.');
$t = telegram();

switch ($in['action'] ?? '') {
    case 'token':
        $token = trim((string)($in['token'] ?? ''));
        if (!preg_match('/^\d{5,12}:[A-Za-z0-9_-]{30,60}$/', $token)) fail(400, 'Dat lijkt geen bot-token. Het ziet eruit als 123456789:ABCdef… (cijfers, dubbele punt, lange code).');
        $me = tg_call($token, 'getMe');
        if ($me === null) fail(502, 'Telegram is niet bereikbaar vanaf de server. Probeer het later opnieuw.');
        if (!($me['ok'] ?? false)) fail(400, 'Telegram kent dit token niet. Kopieer het nog eens uit je gesprek met BotFather.');
        save_telegram(['token' => $token, 'bot' => (string)($me['result']['username'] ?? '')]);
        break;
    case 'link':
        if (empty($t['token'])) fail(400, 'Sla eerst het token van je bot op.');
        $u = tg_call($t['token'], 'getUpdates', ['allowed_updates' => ['message']]);
        if ($u === null || !($u['ok'] ?? false)) fail(502, 'Telegram gaf geen antwoord. Probeer het zo opnieuw.');
        $chat = null;
        foreach (array_reverse($u['result'] ?? []) as $up) {
            $c = $up['message']['chat'] ?? null;
            if ($c && ($c['type'] ?? '') === 'private') { $chat = $c; break; }
        }
        if (!$chat) fail(404, "Ik zie nog geen bericht aan je bot. Open @{$t['bot']} in Telegram, tik op Start (of stuur een berichtje) en probeer het opnieuw.");
        $t['chat'] = (int)$chat['id'];
        $t['chat_name'] = trim(($chat['first_name'] ?? '') . ' ' . ($chat['last_name'] ?? ''));
        save_telegram($t);
        if (!tg_send("👋 Prijsalerts is gekoppeld. Je krijgt hier een bericht als de laagste prijs van een van je producten daalt.")) fail(502, 'Gekoppeld, maar het testbericht kwam niet aan.');
        break;
    case 'test':
        if (!tg_send("🔔 Testbericht van Prijsalerts. Zo ziet een melding eruit:\n📉 <b>Voorbeeldproduct</b>\n€ 899,00 → <b>€ 849,00</b> (−€ 50,00) bij Voorbeeldwinkel")) fail(502, 'Het testbericht kwam niet aan. Koppel Telegram opnieuw.');
        break;
    case 'off':
        save_telegram(null);
        break;
    default:
        fail(400, 'Onbekende actie.');
}
echo json_encode(status(), JSON_UNESCAPED_UNICODE);
