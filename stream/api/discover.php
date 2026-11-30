<?php
// Stream 1 discover: what is popular or new on your services in the Netherlands.
//   ?type=movie|tv  &sort=popular|new  &services=netflix,disney,...  &genre=<TMDB genre id>  &page=1..5  &kids=1
//   ?genres=movie|tv  returns the genre list instead.
// See _tmdb.php for how the key is kept on the server and how this is secured.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

if (isset($_GET['genres'])) {
    $t = $_GET['genres'] === 'tv' ? 'tv' : 'movie';
    cached("genres|$t", 86400, function () use ($t) {
        $g = tmdb_get("/genre/$t/list", ['language' => LANG]);
        if ($g === null) fail(502, 'TMDB gaf geen antwoord.');
        return ['genres' => array_map(fn($x) => ['id' => (int)$x['id'], 'name' => (string)$x['name']], $g['genres'] ?? [])];
    });
}

$type = ($_GET['type'] ?? '') === 'tv' ? 'tv' : 'movie';
$sort = ($_GET['sort'] ?? '') === 'new' ? 'new' : 'popular';
$page = max(1, min(5, (int)($_GET['page'] ?? 1)));
$genre = (int)($_GET['genre'] ?? 0);
$kids = ($_GET['kids'] ?? '') === '1';
$services = array_values(array_intersect(explode(',', (string)($_GET['services'] ?? '')), array_keys(SERVICE_MATCH)));
sort($services);
if (!$services) fail(400, 'Kies eerst je diensten.');

// TMDB's own provider ids for NL, looked up by name once a day.
function provider_ids(string $type): array {
    $file = tmp_dir() . "/providers-$type";
    if (is_readable($file) && filemtime($file) > time() - 86400) return json_decode((string)file_get_contents($file), true);
    $list = tmdb_get("/watch/providers/$type", ['watch_region' => COUNTRY, 'language' => LANG]);
    if ($list === null) fail(502, 'TMDB gaf geen antwoord.');
    $ids = [];
    foreach (SERVICE_MATCH as $svc => $re)
        foreach ($list['results'] ?? [] as $p)
            if (preg_match($re, (string)$p['provider_name'])) $ids[$svc][] = (int)$p['provider_id'];
    @file_put_contents($file, json_encode($ids), LOCK_EX);
    return $ids;
}

cached("discover3|$type|$sort|$genre|$page|" . ($kids ? 'k' : '') . '|' . implode(',', $services), 3600 * 6, function () use ($type, $sort, $genre, $page, $services, $kids) {
    $map = provider_ids($type);
    $ids = [];
    foreach ($services as $s) $ids = array_merge($ids, $map[$s] ?? []);
    if (!$ids) return ['results' => [], 'page' => $page, 'pages' => 0];

    $dateField = $type === 'movie' ? 'primary_release_date' : 'first_air_date';
    $params = [
        'language' => LANG, 'watch_region' => COUNTRY, 'page' => $page, 'include_adult' => 'false',
        'with_watch_providers' => implode('|', array_unique($ids)), 'with_watch_monetization_types' => 'flatrate|free|ads',
        'sort_by' => $sort === 'new' ? "$dateField.desc" : 'popularity.desc',
    ];
    if ($sort === 'new') {
        $params["$dateField.lte"] = date('Y-m-d');
        $params['vote_count.gte'] = 5;   // skip empty placeholder entries
    }
    if ($kids) {
        // Kids: Family (10751) for films; Kids (10762) or Family for series. Never horror, thriller, crime or war.
        $family = $type === 'tv' ? '10762|10751' : '10751';
        $params['with_genres'] = $genre > 0 ? ($type === 'tv' ? "10762,$genre" : "10751,$genre") : $family;
        $params['without_genres'] = $type === 'tv' ? '80|10768|9648' : '27|53|80|10752';
    } elseif ($genre > 0) {
        $params['with_genres'] = $genre;
    }
    $d = tmdb_get("/discover/$type", $params);
    if ($d === null) fail(502, 'TMDB gaf geen antwoord.');
    // Which services each result is on, so the page can show their logos (fetched in parallel).
    $rows = $d['results'] ?? [];
    $reqs = [];
    foreach ($rows as $i => $r) $reqs[$i] = ["/$type/" . (int)$r['id'] . '/watch/providers', []];
    $provs = $reqs ? tmdb_many($reqs) : [];
    return [
        'results' => array_map(fn($i, $r) => card($r, $type) + ['stream' => watch_names($provs[$i]['results'][COUNTRY] ?? [])], array_keys($rows), $rows),
        'page'    => (int)($d['page'] ?? $page),
        'pages'   => min(5, (int)($d['total_pages'] ?? 1)),
    ];
});
