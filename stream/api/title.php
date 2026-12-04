<?php
// Stream 1 title details: ?type=movie|tv&id=<TMDB id>
// Returns summary, genres, runtime, a YouTube trailer key and where to watch in the Netherlands.
// See _tmdb.php for how the key is kept on the server and how this is secured.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

$type = ($_GET['type'] ?? '') === 'tv' ? 'tv' : 'movie';
$id = (int)($_GET['id'] ?? 0);
if ($id <= 0) fail(400, 'Onbekende titel.');

cached("title3|$type|$id", 3600 * 6, function () use ($type, $id) {
    $r = tmdb_get("/$type/$id", ['language' => LANG, 'append_to_response' => 'watch/providers,videos,' . ($type === 'tv' ? 'content_ratings' : 'release_dates'), 'include_video_language' => 'nl,en']);
    if ($r === null) fail(404, 'Titel niet gevonden.');
    $prov = $r['watch/providers']['results'][COUNTRY] ?? [];

    $trailer = '';
    foreach ($r['videos']['results'] ?? [] as $v) {
        if (($v['site'] ?? '') === 'YouTube' && in_array($v['type'] ?? '', ['Trailer', 'Teaser'], true)) { $trailer = (string)$v['key']; break; }
    }
    $runtime = $type === 'movie' ? (int)($r['runtime'] ?? 0) : (int)(($r['episode_run_time'] ?? [0])[0] ?? 0);

    return card($r, $type) + [
        'overview' => (string)($r['overview'] ?? ''),
        'genres'   => array_map(fn($g) => (string)$g['name'], $r['genres'] ?? []),
        'runtime'  => $runtime,
        'seasons'  => $type === 'tv' ? (int)($r['number_of_seasons'] ?? 0) : 0,
        'rating'   => round((float)($r['vote_average'] ?? 0), 1),
        'backdrop' => !empty($r['backdrop_path']) ? (getenv('TMDB_IMG') ?: 'https://image.tmdb.org/t/p/w780') . $r['backdrop_path'] : '',
        'trailer'  => preg_match('/^[\w-]{6,20}$/', $trailer) ? $trailer : '',
        'stream'   => watch_names($prov),
        'free'     => array_values(array_unique(array_merge(provider_names($prov, 'free'), provider_names($prov, 'ads')))),
        'rent'     => provider_names($prov, 'rent'),
        'buy'      => provider_names($prov, 'buy'),
        'link'     => (string)($prov['link'] ?? ''),
        'age'      => nl_age($r, $type),
    ];
});
