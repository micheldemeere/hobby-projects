<?php
// Site settings for the admin: the SerpApi key for Google Shopping in search alerts.
//   GET                                   → {"admin", "serpapi": {"set", "used", "limit"}}
//   POST {"action":"serpapi","key":"…"}   → saves the key (empty removes it); admin only
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api($_SERVER['REQUEST_METHOD'] === 'POST' ? 'POST' : 'GET');
$admin = !empty(current_user()['admin']);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    if (!$admin) fail(403, 'Alleen de beheerder kan dit instellen.');
    $in = json_input();
    if (($in['action'] ?? '') !== 'serpapi') fail(400, 'Onbekende actie.');
    $key = trim((string)($in['key'] ?? ''));
    if ($key !== '' && !preg_match('/^[A-Za-z0-9_-]{20,128}$/', $key)) fail(400, 'Dit lijkt geen SerpApi-sleutel. Kopieer hem van serpapi.com/manage-api-key.');
    $s = settings();
    if ($key === '') unset($s['serpapi']); else $s['serpapi'] = $key;
    save_settings($s);
}
echo json_encode(['admin' => $admin, 'serpapi' => ['set' => serpapi_key() !== '', 'used' => serpapi_used(), 'limit' => SERPAPI_MONTHLY]]);
