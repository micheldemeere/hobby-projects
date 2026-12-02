<?php
// The lowest price of a search result: ?id=1234567 → {"id", "low", "shop", "count", "error"}.
// Only for products from this account's recent search results (search.php remembers them); uses saved product
// data while it is fresh, else fetches the product page (which saves it for everyone, as product.php does).
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api();

$id = (int)($_GET['id'] ?? 0);
$seen = read_json(data_dir('tmp') . '/results-' . uid() . '.json');
if (!isset($seen[(string)$id])) fail(404, 'Dit product kwam niet uit je zoekresultaten.');
if (ip_count('price', 600) > 150) fail(429, 'Even rustig aan: probeer het over een paar minuten opnieuw.');

$c = read_json(cache_file($id));
if (($c['fetched'] ?? 0) < time() - FRESH_FOR) $c = refresh_product(['id' => $id, 'slug' => $seen[(string)$id]]);
echo json_encode(['id' => $id, 'low' => $c['low'] ?? null, 'shop' => $c['shops'][0]['shop'] ?? '', 'count' => (int)($c['count'] ?? 0), 'error' => (string)($c['error'] ?? '')], JSON_UNESCAPED_UNICODE);
