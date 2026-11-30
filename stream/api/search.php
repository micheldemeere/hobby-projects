<?php
// Stream 1 search: titles matching ?q=, each with where it streams in the Netherlands.
// See _tmdb.php for how the key is kept on the server and how this is secured.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

$q = trim((string)($_GET['q'] ?? ''));
if ($q === '' || mb_strlen($q) > 100) fail(400, 'Geef een zoekterm van maximaal 100 tekens.');

cached('search|' . mb_strtolower($q), 3600, function () use ($q) {
    $search = tmdb_get('/search/multi', ['query' => $q, 'language' => LANG, 'region' => COUNTRY, 'include_adult' => 'false']);
    if ($search === null) fail(502, 'TMDB gaf geen antwoord. Probeer het later opnieuw.');
    $items = array_values(array_filter($search['results'] ?? [], fn($r) => in_array($r['media_type'] ?? '', ['movie', 'tv'], true)));
    $items = array_slice($items, 0, 12);

    $reqs = [];
    foreach ($items as $i => $r) $reqs[$i] = ["/{$r['media_type']}/" . (int)$r['id'] . '/watch/providers', []];
    $provs = tmdb_many($reqs);

    $out = [];
    foreach ($items as $i => $r) {
        $prov = $provs[$i]['results'][COUNTRY] ?? [];
        $out[] = card($r, $r['media_type']) + ['stream' => provider_names($prov, 'flatrate'), 'link' => (string)($prov['link'] ?? '')];
    }
    return ['results' => $out];
});
