<?php
// Stream 1 suggestions while typing: ?q= returns matching films/series with where they stream,
// so the page can suggest only titles on your own services. See _tmdb.php for key handling and security.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

$q = trim((string)($_GET['q'] ?? ''));
if (mb_strlen($q) < 2 || mb_strlen($q) > 100) fail(400, 'Typ minstens 2 tekens.');

cached('suggest2|' . mb_strtolower($q), 3600 * 6, function () use ($q) {
    $out = [];
    foreach (search_with_providers($q) as $x) {
        if (!$x['stream']) continue;   // not streaming anywhere: never a suggestion
        $c = card($x['r'], $x['r']['media_type']);
        $c['thumb'] = !empty($x['r']['poster_path']) ? (getenv('TMDB_IMG') ?: 'https://image.tmdb.org/t/p/w92') . $x['r']['poster_path'] : '';
        unset($c['poster']);
        $out[] = $c + ['stream' => $x['stream']];
    }
    return ['results' => $out];
});
