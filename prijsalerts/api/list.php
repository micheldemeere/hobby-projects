<?php
// Your alerts with their latest prices and history. Prices are not fetched here (that is product.php),
// so the list shows at once; items marked "stale" are then refreshed one by one by the page.
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api();

echo json_encode(['items' => array_map(fn($a) => view($a), alerts(uid()))], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
