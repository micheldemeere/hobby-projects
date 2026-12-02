<?php
// Fresh prices for one alert: ?id=1234567 (only products on your own list).
// Fetches Tweakers again when the saved prices are older than an hour, or with &force=1 when older than 5 minutes.
// &debug=1 always fetches and tells what happened, for when prices stay empty.
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api();

$id = (int)($_GET['id'] ?? 0);
$alert = find_alert(uid(), $id);
if (!$alert) fail(404, 'Dit product staat niet in je lijst.');

$debug = ($_GET['debug'] ?? '') === '1';
$saved = read_json(cache_file($id));
$age = time() - (int)($saved['fetched'] ?? 0);
$due = $debug || $age > FRESH_FOR || (($_GET['force'] ?? '') === '1' && $age > FORCE_AFTER);

$data = $due ? refresh_product($alert, $debug) : $saved;
$out = view(find_alert(uid(), $id) ?? $alert, $data);
if ($debug) $out['debug'] = $data['debug'] ?? null;
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($debug ? JSON_PRETTY_PRINT : 0));
