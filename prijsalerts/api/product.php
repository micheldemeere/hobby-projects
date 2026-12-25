<?php
// Fresh prices for one alert: ?id=1234567 (only products on your own list).
// Fetches Tweakers again when the saved prices are older than an hour, or with &force=1 when older than 5 minutes.
// &debug=1 always fetches and tells what happened, for when prices stay empty. Own shop links are refreshed too.
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api();

$id = (int)($_GET['id'] ?? 0);
$alert = find_alert(uid(), $id);
if (!$alert) fail(404, 'Dit product staat niet in je lijst.');

$debug = ($_GET['debug'] ?? '') === '1';

// A search alert: the webshops are searched once a day, or with &force=1 at most once an hour.
if (is_query($alert)) {
    $saved = read_json(query_file((string)$alert['q']));
    $age = time() - (int)($saved['fetched'] ?? 0);
    $due = $debug || $age > QUERY_EVERY || (($_GET['force'] ?? '') === '1' && $age > QUERY_FORCE_AFTER);
    $data = $due ? refresh_query($alert, $debug) : $saved;
    if ($due || ($_GET['force'] ?? '') === '1') refresh_extras($alert);
    $out = view($alert, $data);
    if ($debug) $out['debug'] = $data['debug'] ?? null;
    echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($debug ? JSON_PRETTY_PRINT : 0));
    exit;
}
$saved = read_json(cache_file($id));
$age = time() - (int)($saved['fetched'] ?? 0);
$due = $debug || $age > FRESH_FOR || (($_GET['force'] ?? '') === '1' && $age > FORCE_AFTER);

$data = $due ? refresh_product($alert, $debug) : $saved;
// A product someone else already follows: its maker's shop is known, so add it to this list too.
if (($data['official'] ?? '') !== '' && ($alert['official_seen'] ?? '') !== $data['official']) {
    attach_official(uid(), $id, $data['official']);
    $alert = find_alert(uid(), $id) ?? $alert;
}
if ($debug) { $data['debug']['extra'] = array_map(fn($u) => refresh_extra($u, true), $alert['extra'] ?? []); }
elseif ($due || ($_GET['force'] ?? '') === '1') refresh_extras($alert);   // own shop links, when an hour old
else foreach ($alert['extra'] ?? [] as $u) if ((read_json(extra_file($u))['fetched'] ?? 0) < time() - FRESH_FOR) { refresh_extras($alert); break; }
$out = view(find_alert(uid(), $id) ?? $alert, $data);
if ($debug) $out['debug'] = $data['debug'] ?? null;
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($debug ? JSON_PRETTY_PRINT : 0));
