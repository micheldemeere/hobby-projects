<?php
// Stream 1 discover: what is popular or new on your services in the Netherlands.
//   ?type=movie|tv  &sort=popular|new  &services=netflix,disney,...  &genre=<TMDB genre id>  &page=1..5  &kids=1
//   sort=new means "newly added to your services" (see _track.php); until anything has been added since
//   Stream 1 started keeping track, it falls back to the newest releases (mode "release").
//   &recent=1  only titles released in the last two years
//   ?genres=movie|tv  returns the genre list instead.
// See _tmdb.php for how the key is kept on the server and how this is secured.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
require __DIR__ . '/_track.php';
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
$recent = ($_GET['recent'] ?? '') === '1';
$services = requested_services();
// Keep the order the page sends (your own service order): discover takes turns in that order.
if (!$services) fail(400, 'Kies eerst je diensten.');

cached("discover8|$type|$sort|$genre|$page|" . ($kids ? 'k' : '') . ($recent ? 'r' : '') . '|' . implode(',', $services), 3600, function () use ($type, $sort, $genre, $page, $services, $kids, $recent) {
    $map = provider_ids($type);
    $missing = array_values(array_filter($services, fn($s) => empty($map[$s])));
    $found = array_values(array_diff($services, $missing));
    if (!$found) return ['results' => [], 'page' => $page, 'pages' => 0, 'missing' => $missing];

    if ($sort === 'new') {
        // New on your services: what has appeared on them since Stream 1 started keeping track.
        $store = track($type, $found, $map);
        $since = array_intersect_key($store['since'] ?? [], array_flip($found));
        $added = added_titles($store, $found, $kids, $genre, $type);
        if ($added) {
            $slice = array_slice($added, ($page - 1) * 20, 20);
            $preqs = [];
            foreach ($slice as $i => $x) $preqs[$i] = info_req($x['r'], $type);
            $infos = $preqs ? tmdb_many($preqs) : [];
            return [
                'mode'    => 'added',
                'results' => array_map(function ($i, $x) use ($infos, $type) {
                    $info = info_parse($infos[$i] ?? null, $type);
                    return card($x['r'], $type) + ['stream' => watch_names($info['prov']), 'age' => $info['age'], 'added' => $x['added']];
                }, array_keys($slice), $slice),
                'page'    => $page,
                'pages'   => min(5, (int)ceil(count($added) / 20)),
                'missing' => $missing,
                'tracking_since' => $since ? min($since) : time(),
            ];
        }
        // Nothing added yet since tracking started: show the newest releases below, and say so.
        $trackingSince = $since ? min($since) : time();
    }

    $dateField = $type === 'movie' ? 'primary_release_date' : 'first_air_date';
    $base = [
        'language' => LANG, 'watch_region' => COUNTRY, 'include_adult' => 'false',
        'with_watch_monetization_types' => 'flatrate|free|ads',
        'sort_by' => $sort === 'new' ? "$dateField.desc" : 'popularity.desc',
    ];
    if ($sort === 'new') {
        // Newest first, up to today. No minimum number of votes: brand-new titles have none yet.
        // Empty placeholder entries are skipped below by requiring a poster.
        $base["$dateField.lte"] = date('Y-m-d');
    }
    if ($recent) {   // popular among recent releases (used by Kids)
        $base["$dateField.gte"] = date('Y-m-d', strtotime('-2 years'));
        $base["$dateField.lte"] = date('Y-m-d');
    }
    if ($kids) {
        // Kids: Family (10751) for films; Kids (10762) or Family for series. Never horror, thriller, crime or war.
        $family = $type === 'tv' ? '10762|10751' : '10751';
        $base['with_genres'] = $genre > 0 ? ($type === 'tv' ? "10762,$genre" : "10751,$genre") : $family;
        $base['without_genres'] = $type === 'tv' ? '80|10768|9648' : '27|53|80|10752';
    } elseif ($genre > 0) {
        $base['with_genres'] = $genre;
    }

    // Ask each service separately and take turns, so smaller services are not pushed out by the big ones.
    // Each of our pages takes `$per` titles from every service.
    $per = max(3, (int)ceil(20 / count($found)));
    $offset = ($page - 1) * $per;
    $tmdbPage = intdiv($offset, 20) + 1;
    $reqs = [];
    foreach ($found as $svc) $reqs[$svc] = ["/discover/$type", $base + ['page' => $tmdbPage, 'with_watch_providers' => implode('|', array_unique($map[$svc]))]];
    $lists = tmdb_many($reqs);
    if (!array_filter($lists)) fail(502, 'TMDB gaf geen antwoord.');

    $columns = [];
    $more = false;
    foreach ($found as $svc) {
        $d = $lists[$svc] ?? [];
        $list = array_values(array_filter($d['results'] ?? [], fn($r) => !empty($r['poster_path'])));
        $columns[] = array_slice($list, $offset % 20, $per);
        if ((int)($d['total_results'] ?? 0) > $offset + $per) $more = true;
    }
    $rows = [];
    $seen = [];
    for ($i = 0; $i < $per; $i++) {
        foreach ($columns as $col) {
            $r = $col[$i] ?? null;
            if ($r === null || isset($seen[$r['id']])) continue;   // a title on several services shows once
            $seen[$r['id']] = true;
            $rows[] = $r;
        }
    }

    // Which services each result is on, so the page can show their logos (fetched in parallel).
    $preqs = [];
    foreach ($rows as $i => $r) $preqs[$i] = info_req($r, $type);
    $infos = $preqs ? tmdb_many($preqs) : [];
    return [
        'mode'    => $sort === 'new' ? 'release' : 'popular',
        'results' => array_map(function ($i, $r) use ($infos, $type) {
            $info = info_parse($infos[$i] ?? null, $type);
            return card($r, $type) + ['stream' => watch_names($info['prov']), 'age' => $info['age']];
        }, array_keys($rows), $rows),
        'page'    => $page,
        'pages'   => $more ? min(5, $page + 1) : $page,
        'missing' => $missing,
    ] + ($sort === 'new' ? ['tracking_since' => $trackingSince ?? time()] : []);
});
