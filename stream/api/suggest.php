<?php
// Stream 1 suggestions while typing: ?q=  &services=netflix,disney,...
// Returns matching films/series with where they stream, most popular first, so the page can suggest only
// titles on your own services. Matches come from TMDB's search and from the most popular titles on your
// services; one or two letters must start the title, longer input must start words in it (suggest_match).
// See _tmdb.php for key handling and security.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

$q = trim((string)($_GET['q'] ?? ''));
if ($q === '' || mb_strlen($q) > 100) fail(400, 'Typ minstens 1 teken.');
$services = requested_services();

cached('suggest8|' . mb_strtolower($q) . '|' . implode(',', $services), 3600 * 6, function () use ($q, $services) {
    $rows = [];   // key => [tmdb row, stream names]
    foreach (search_with_providers($q) as $x) {
        if (suggest_match($x['r'], $q)) $rows[$x['r']['media_type'] . $x['r']['id']] = [$x['r'], $x['stream'], $x['paid'], $x['age']];
    }
    if ($services) {
        // Matching titles among the popular ones on your services, so popular titles are never missed.
        $hits = array_values(array_filter(popular_pool($services), fn($r) => suggest_match($r, $q) && !isset($rows[$r['media_type'] . $r['id']])));
        usort($hits, fn($a, $b) => ($b['popularity'] ?? 0) <=> ($a['popularity'] ?? 0));
        $hits = array_slice($hits, 0, 30);
        $reqs = [];
        foreach ($hits as $i => $r) $reqs[$i] = info_req($r, $r['media_type']);
        $infos = $reqs ? tmdb_many($reqs) : [];
        foreach ($hits as $i => $r) {
            $info = info_parse($infos[$i] ?? null, $r['media_type']);
            $rows[$r['media_type'] . $r['id']] = [$r, watch_names($info['prov']), paid_names($info['prov']), $info['age']];
        }
    }

    // Titles you can't watch anywhere are dropped; ones only elsewhere or to rent stay, so the page can say why.
    $rows = array_values(array_filter($rows, fn($x) => $x[1] || $x[2]));
    usort($rows, fn($a, $b) => ($b[0]['popularity'] ?? 0) <=> ($a[0]['popularity'] ?? 0));
    $out = [];
    foreach ($rows as [$r, $stream, $paid, $age]) {
        $c = card($r, $r['media_type']);
        $c['thumb'] = !empty($r['poster_path']) ? (getenv('TMDB_IMG') ?: 'https://image.tmdb.org/t/p/w92') . $r['poster_path'] : '';
        unset($c['poster']);
        $out[] = $c + ['stream' => $stream, 'paid' => $paid, 'age' => $age];
    }
    return ['results' => $out];
});
