<?php
// Stream 1 suggestions while typing: ?q=  &services=netflix,disney,...
// Returns matching films/series with where they stream, most popular first, so the page can suggest
// only titles on your own services. For one or two letters it also takes every title starting with
// them from the most popular titles on your services. See _tmdb.php for key handling and security.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

$q = trim((string)($_GET['q'] ?? ''));
if ($q === '' || mb_strlen($q) > 100) fail(400, 'Typ minstens 1 teken.');
$services = requested_services();
$short = mb_strlen($q) <= 2;

cached('suggest5|' . mb_strtolower($q) . '|' . ($short ? implode(',', $services) : ''), 3600 * 6, function () use ($q, $services, $short) {
    $rows = [];   // key => [tmdb row, stream names]
    foreach (search_with_providers($q) as $x) {
        $r = $x['r'];
        // For one or two letters only titles that start with them, so the list is "everything with S…".
        if ($short && !starts_with_letters((string)($r['title'] ?? $r['name'] ?? ''), $q)
                   && !starts_with_letters((string)($r['original_title'] ?? $r['original_name'] ?? ''), $q)) continue;
        $rows[$r['media_type'] . $r['id']] = [$r, $x['stream']];
    }

    if ($short && $services) {
        // Everything starting with these letters among the popular titles on your services.
        $hits = array_values(array_filter(popular_pool($services), fn($r) =>
            starts_with_letters((string)($r['title'] ?? $r['name'] ?? ''), $q)
            || starts_with_letters((string)($r['original_title'] ?? $r['original_name'] ?? ''), $q)));
        $hits = array_values(array_filter($hits, fn($r) => !isset($rows[$r['media_type'] . $r['id']])));
        usort($hits, fn($a, $b) => ($b['popularity'] ?? 0) <=> ($a['popularity'] ?? 0));
        $hits = array_slice($hits, 0, 30);
        $reqs = [];
        foreach ($hits as $i => $r) $reqs[$i] = ["/{$r['media_type']}/" . (int)$r['id'] . '/watch/providers', []];
        $provs = $reqs ? tmdb_many($reqs) : [];
        foreach ($hits as $i => $r) $rows[$r['media_type'] . $r['id']] = [$r, watch_names($provs[$i]['results'][COUNTRY] ?? [])];
    }

    $rows = array_values(array_filter($rows, fn($x) => $x[1]));   // not streaming anywhere: never a suggestion
    usort($rows, fn($a, $b) => ($b[0]['popularity'] ?? 0) <=> ($a[0]['popularity'] ?? 0));
    $out = [];
    foreach ($rows as [$r, $stream]) {
        $c = card($r, $r['media_type']);
        $c['thumb'] = !empty($r['poster_path']) ? (getenv('TMDB_IMG') ?: 'https://image.tmdb.org/t/p/w92') . $r['poster_path'] : '';
        unset($c['poster']);
        $out[] = $c + ['stream' => $stream];
    }
    return ['results' => $out];
});
