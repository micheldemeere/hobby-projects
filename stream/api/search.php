<?php
// Stream 1 search: looks a title up on TMDB and returns, per result, where it streams in the Netherlands.
//
// Security
// - The TMDB key is never in git or in the browser. It is read from (first found):
//     1. the environment variable TMDB_KEY (Plesk: PHP settings / additional directives), or
//     2. a file `tmdb.key` in the folder ABOVE the website root (not reachable over the web).
// - Only this one fixed lookup is possible: no arbitrary URLs are proxied.
// - Requests must come from this site, queries are length-limited, there is a per-IP rate limit,
//   and answers are cached for an hour.
// - Put the whole /stream/ folder behind a password in Plesk (Password-Protected Directories)
//   so only you can use the page and this script.

declare(strict_types=1);
header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: private, max-age=300');
header('X-Robots-Tag: noindex');

const MAX_RESULTS = 12;
const RATE_LIMIT = 60;          // requests per IP per 10 minutes
const CACHE_TTL = 3600;
const COUNTRY = 'NL';

function fail(int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['error' => $msg]);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') fail(405, 'Alleen GET.');

// Same-site only: browsers send Sec-Fetch-Site / Origin; reject cross-site use.
$site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
if ($site !== '' && $site !== 'same-origin' && $site !== 'none') fail(403, 'Niet toegestaan.');
$origin = $_SERVER['HTTP_ORIGIN'] ?? '';
$host = $_SERVER['HTTP_HOST'] ?? '';
if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . $host, PHP_URL_HOST)) fail(403, 'Niet toegestaan.');

$q = trim((string)($_GET['q'] ?? ''));
if ($q === '' || mb_strlen($q) > 100) fail(400, 'Geef een zoekterm van maximaal 100 tekens.');

$key = getenv('TMDB_KEY') ?: '';
if ($key === '') {
    $file = dirname($_SERVER['DOCUMENT_ROOT'] ?: dirname(__DIR__, 2)) . '/tmdb.key';
    if (is_readable($file)) $key = trim((string)file_get_contents($file));
}
if ($key === '') fail(503, 'Zoeken is nog niet ingesteld: de TMDB-sleutel ontbreekt op de server.');

// Per-IP rate limit and cache, kept in the system temp folder.
$tmp = sys_get_temp_dir() . '/stream1';
if (!is_dir($tmp)) @mkdir($tmp, 0700, true);
$ipFile = $tmp . '/rl-' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '') . '-' . intdiv(time(), 600);
$hits = (int)@file_get_contents($ipFile) + 1;
@file_put_contents($ipFile, (string)$hits, LOCK_EX);
if ($hits > RATE_LIMIT) fail(429, 'Even rustig aan: probeer het over een paar minuten opnieuw.');

$cacheFile = $tmp . '/q-' . hash('sha256', mb_strtolower($q));
if (is_readable($cacheFile) && filemtime($cacheFile) > time() - CACHE_TTL) {
    readfile($cacheFile);
    exit;
}

$base = getenv('TMDB_BASE') ?: 'https://api.themoviedb.org/3';   // TMDB_BASE only for local testing
$headers = ['Accept: application/json'];
$auth = '';
if (strlen($key) > 40) $headers[] = 'Authorization: Bearer ' . $key;   // v4 read access token
else $auth = 'api_key=' . rawurlencode($key) . '&';                    // v3 API key

function get_json(string $url, array $headers): ?array {
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 8]);
    $body = curl_exec($ch);
    $code = curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);
    return ($body !== false && $code === 200) ? json_decode((string)$body, true) : null;
}

$search = get_json("$base/search/multi?{$auth}query=" . rawurlencode($q) . '&language=nl-NL&region=' . COUNTRY . '&include_adult=false', $headers);
if ($search === null) fail(502, 'TMDB gaf geen antwoord. Probeer het later opnieuw.');

$items = array_values(array_filter($search['results'] ?? [], fn($r) => in_array($r['media_type'] ?? '', ['movie', 'tv'], true)));
$items = array_slice($items, 0, MAX_RESULTS);

// Fetch watch providers for all results in parallel.
$mh = curl_multi_init();
$handles = [];
foreach ($items as $i => $r) {
    $ch = curl_init("$base/{$r['media_type']}/" . (int)$r['id'] . "/watch/providers?{$auth}");
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers, CURLOPT_TIMEOUT => 8]);
    curl_multi_add_handle($mh, $ch);
    $handles[$i] = $ch;
}
do { $status = curl_multi_exec($mh, $running); if ($running) curl_multi_select($mh); } while ($running && $status === CURLM_OK);

$out = [];
foreach ($items as $i => $r) {
    $prov = json_decode((string)curl_multi_getcontent($handles[$i]), true)['results'][COUNTRY] ?? [];
    curl_multi_remove_handle($mh, $handles[$i]);
    $names = fn(string $k) => array_values(array_unique(array_map(fn($p) => (string)$p['provider_name'], $prov[$k] ?? [])));
    $date = $r['release_date'] ?? $r['first_air_date'] ?? '';
    $out[] = [
        'type'     => $r['media_type'],
        'title'    => (string)($r['title'] ?? $r['name'] ?? ''),
        'year'     => $date !== '' ? substr($date, 0, 4) : '',
        'poster'   => !empty($r['poster_path']) ? 'https://image.tmdb.org/t/p/w342' . $r['poster_path'] : '',
        'overview' => mb_substr((string)($r['overview'] ?? ''), 0, 300),
        'stream'   => $names('flatrate'),          // included in a subscription
        'free'     => array_merge($names('free'), $names('ads')),
        'link'     => (string)($prov['link'] ?? ''),
    ];
}
curl_multi_close($mh);

$json = json_encode(['results' => $out], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
@file_put_contents($cacheFile, $json, LOCK_EX);
echo $json;
