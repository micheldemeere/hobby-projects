<?php
// Shared code for the Stream 1 API scripts (search.php, discover.php, title.php).
// Loaded with require; requesting this file directly does nothing.
//
// Security
// - The TMDB key is never in git or in the browser. It is read from (first found):
//     1. the environment variable TMDB_KEY (Plesk: PHP settings / additional directives), or
//     2. a file `tmdb.key` in the folder ABOVE the website root (not reachable over the web).
// - Only fixed TMDB lookups are possible: no arbitrary URLs are proxied.
// - TMDB_BASE, TMDB_IMG and WIKIDATA_BASE environment variables exist only for local testing against fakes.
// - Requests must come from this site, there is a per-IP rate limit, and answers are cached.
// - Put the whole /stream/ folder behind a password in Plesk (Password-Protected Directories)
//   so only you can use the page and these scripts.

declare(strict_types=1);

const COUNTRY = 'NL';
const LANG = 'nl-NL';
const RATE_LIMIT = 400;         // requests per IP per 10 minutes, across all scripts (suggestions while typing count too)

// Your services as Stream 1 knows them, matched to TMDB provider names.
const SERVICE_MATCH = [
    'netflix' => '/netflix/i', 'disney' => '/disney/i', 'prime' => '/amazon prime|prime video/i',
    'videoland' => '/videoland/i', 'hbo' => '/hbo|^max$/i', 'sky' => '/skyshowtime/i', 'npo' => '/npo/i',
    'apple' => '/apple tv/i', 'crunchy' => '/crunchyroll/i', 'goanime' => '/goanime/i',
    'pathe' => '/path[eé]/i', 'youtube' => '/youtube premium/i',
];

function fail(int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

function start_api(): void {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: private, max-age=300');
    header('X-Robots-Tag: noindex');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') fail(405, 'Alleen GET.');

    // Same-site only: browsers send Sec-Fetch-Site / Origin; reject cross-site use.
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    if ($site !== '' && $site !== 'same-origin' && $site !== 'none') fail(403, 'Niet toegestaan.');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) fail(403, 'Niet toegestaan.');

    $hitsFile = tmp_dir() . '/rl-' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '') . '-' . intdiv(time(), 600);
    $hits = (int)@file_get_contents($hitsFile) + 1;
    @file_put_contents($hitsFile, (string)$hits, LOCK_EX);
    if ($hits > RATE_LIMIT) fail(429, 'Even rustig aan: probeer het over een paar minuten opnieuw.');
}

function tmp_dir(): string {
    $dir = sys_get_temp_dir() . '/stream1';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return $dir;
}

function tmdb_key(): string {
    $key = getenv('TMDB_KEY') ?: '';
    if ($key === '') {
        $file = dirname($_SERVER['DOCUMENT_ROOT'] ?: dirname(__DIR__, 2)) . '/tmdb.key';
        if (is_readable($file)) $key = trim((string)file_get_contents($file));
    }
    if ($key === '') fail(503, 'Zoeken is nog niet ingesteld: de TMDB-sleutel ontbreekt op de server.');
    return $key;
}

// Build a TMDB URL and headers for a fixed path plus parameters.
function tmdb_req(string $path, array $params = []): array {
    $key = tmdb_key();
    $headers = ['Accept: application/json'];
    if (strlen($key) > 40) $headers[] = 'Authorization: Bearer ' . $key;   // v4 read access token
    else $params['api_key'] = $key;                                         // v3 API key
    $base = getenv('TMDB_BASE') ?: 'https://api.themoviedb.org/3';          // TMDB_BASE only for local testing
    return [$base . $path . '?' . http_build_query($params), $headers];
}

// Fetch several TMDB paths in parallel; returns decoded JSON (or null) per key.
function tmdb_many(array $reqs): array {
    $mh = curl_multi_init();
    $hs = [];
    foreach ($reqs as $k => [$path, $params]) {
        [$url, $headers] = tmdb_req($path, $params);
        $ch = curl_init($url);
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 8]);
        curl_multi_add_handle($mh, $ch);
        $hs[$k] = $ch;
    }
    do { $st = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh); } while ($running && $st === CURLM_OK);
    $out = [];
    foreach ($hs as $k => $ch) {
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        $out[$k] = $ok ? json_decode((string)curl_multi_getcontent($ch), true) : null;
        curl_multi_remove_handle($mh, $ch);
    }
    curl_multi_close($mh);
    return $out;
}

function tmdb_get(string $path, array $params = []): ?array {
    return tmdb_many(['x' => [$path, $params]])['x'];
}

// Serve from cache when fresh; otherwise run $make, cache and print its result.
function cached(string $name, int $ttl, callable $make): never {
    $file = tmp_dir() . '/c-' . hash('sha256', $name);
    if (is_readable($file) && filemtime($file) > time() - $ttl) { readfile($file); exit; }
    $json = json_encode($make(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    @file_put_contents($file, $json, LOCK_EX);
    echo $json;
    exit;
}

function provider_names(array $prov, string $kind): array {
    return array_values(array_unique(array_map(fn($p) => (string)$p['provider_name'], $prov[$kind] ?? [])));
}

// Where a title can be watched without renting or buying: subscription, free, or free with ads (NPO is often listed so).
function watch_names(array $prov): array {
    return array_values(array_unique(array_merge(provider_names($prov, 'flatrate'), provider_names($prov, 'free'), provider_names($prov, 'ads'))));
}

// Search TMDB and add where each film/series streams in the Netherlands, most popular first.
// Very short queries (1-2 letters) look at two result pages, so enough remain after filtering to your services.
function search_with_providers(string $q): array {
    $pages = mb_strlen($q) <= 2 ? 2 : 1;
    $reqs = [];
    for ($p = 1; $p <= $pages; $p++) $reqs[$p] = ['/search/multi', ['query' => $q, 'language' => LANG, 'region' => COUNTRY, 'include_adult' => 'false', 'page' => $p]];
    $pagesOut = tmdb_many($reqs);
    if (($pagesOut[1] ?? null) === null) fail(502, 'TMDB gaf geen antwoord. Probeer het later opnieuw.');
    $items = [];
    $seen = [];
    foreach ($pagesOut as $page) foreach ($page['results'] ?? [] as $r) {
        if (!in_array($r['media_type'] ?? '', ['movie', 'tv'], true) || isset($seen[$r['media_type'] . $r['id']])) continue;
        $seen[$r['media_type'] . $r['id']] = true;
        $items[] = $r;
    }
    usort($items, fn($a, $b) => ($b['popularity'] ?? 0) <=> ($a['popularity'] ?? 0));
    $reqs = [];
    foreach ($items as $i => $r) $reqs[$i] = ["/{$r['media_type']}/" . (int)$r['id'] . '/watch/providers', []];
    $provs = $reqs ? tmdb_many($reqs) : [];
    $out = [];
    foreach ($items as $i => $r) {
        $prov = $provs[$i]['results'][COUNTRY] ?? [];
        $out[] = ['r' => $r, 'stream' => watch_names($prov), 'link' => (string)($prov['link'] ?? '')];
    }
    return $out;
}

// A compact card for lists (search and discover results).
function card(array $r, string $type): array {
    $date = $r['release_date'] ?? $r['first_air_date'] ?? '';
    return [
        'id'     => (int)$r['id'],
        'type'   => $type,
        'title'  => (string)($r['title'] ?? $r['name'] ?? ''),
        'year'   => $date !== '' ? substr($date, 0, 4) : '',
        'poster' => !empty($r['poster_path']) ? (getenv('TMDB_IMG') ?: 'https://image.tmdb.org/t/p/w342') . $r['poster_path'] : '',
        'gids'   => array_map('intval', $r['genre_ids'] ?? array_column($r['genres'] ?? [], 'id')),   // genre ids, used for the kids filter
    ];
}
