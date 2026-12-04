<?php
// Stream 1 search: titles matching ?q=, each with where it streams in the Netherlands.
// The page shows only the ones on your own services. See _tmdb.php for key handling and security.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();

$q = trim((string)($_GET['q'] ?? ''));
if ($q === '' || mb_strlen($q) > 100) fail(400, 'Geef een zoekterm van maximaal 100 tekens.');

cached('search6|' . mb_strtolower($q), 3600, function () use ($q) {
    return ['results' => array_map(
        fn($x) => card($x['r'], $x['r']['media_type']) + ['stream' => $x['stream'], 'paid' => $x['paid'], 'link' => $x['link'], 'age' => $x['age']],
        search_with_providers($q)
    )];
});
