<?php
// Stream 1 suggestions while typing: ?q= returns up to 6 films/series (no watch providers, so it stays fast).
// See _tmdb.php for how the key is kept on the server and how this is secured.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 2 || mb_strlen($q) > 100) fail(400, 'Typ minstens 2 tekens.');

cached('suggest|' . mb_strtolower($q), 3600 * 6, function () use ($q) {
    $s = tmdb_get('/search/multi', ['query' => $q, 'language' => LANG, 'region' => COUNTRY, 'include_adult' => 'false']);
    if ($s === null) fail(502, 'TMDB gaf geen antwoord.');
    $items = array_values(array_filter($s['results'] ?? [], fn($r) => in_array($r['media_type'] ?? '', ['movie', 'tv'], true)));
    $out = [];
    foreach (array_slice($items, 0, 6) as $r) {
        $c = card($r, $r['media_type']);
        $c['thumb'] = !empty($r['poster_path']) ? (getenv('TMDB_IMG') ?: 'https://image.tmdb.org/t/p/w92') . $r['poster_path'] : '';
        unset($c['poster']);
        $out[] = $c;
    }
    return ['results' => $out];
});
