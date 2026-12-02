<?php
// Optional: refresh all prices from the command line, so the history also grows on days you don't open the page.
// Plesk: Scheduled Tasks → "Run a PHP script" → prijsalerts/api/refresh.php, every hour.
// Not reachable over the web.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/_tw.php';

// Every product on anyone's list, once (prices are shared). Then link new Telegram chats.
$products = [];
foreach (all_alerts() as $items) foreach ($items as $a) $products[(int)$a['id']] ??= $a;
foreach ($products as $a) {
    $saved = read_json(cache_file((int)$a['id']));
    if (time() - (int)($saved['fetched'] ?? 0) < FRESH_FOR - 300) continue;   // 5 min slack, so an hourly task never skips one
    $d = refresh_product($a);
    echo $a['id'], ' ', $d['error'] !== '' ? 'FOUT: ' . $d['error'] : '€ ' . number_format((float)$d['low'], 2, ',', '.'), "\n";
}
// Own shop links: every link on anyone's list, once.
$links = [];
foreach (all_alerts() as $items) foreach ($items as $a) foreach ($a['extra'] ?? [] as $u) $links[$u] = true;
foreach (array_keys($links) as $u) {
    if (time() - (int)(read_json(extra_file($u))['fetched'] ?? 0) < FRESH_FOR - 300) continue;
    $d = refresh_extra($u);
    echo $u, ' ', $d['price'] !== null ? '€ ' . number_format((float)$d['price'], 2, ',', '.') : 'FOUT: ' . $d['error'], "\n";
}
tg_poll();
