<?php
// Optional: refresh all prices from the command line, so the history also grows on days you don't open the page.
// Plesk: Scheduled Tasks → "Run a PHP script" → prijsalerts/api/refresh.php, e.g. every 6 hours.
// Not reachable over the web.
declare(strict_types=1);
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require __DIR__ . '/_tw.php';

foreach (alerts() as $a) {
    $saved = read_json(cache_file((int)$a['id']));
    if (time() - (int)($saved['fetched'] ?? 0) < FRESH_FOR - 600) continue;
    $d = refresh_product($a);
    echo $a['id'], ' ', $d['error'] !== '' ? 'FOUT: ' . $d['error'] : '€ ' . number_format((float)$d['low'], 2, ',', '.'), "\n";
}
