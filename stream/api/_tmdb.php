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
    'pathe' => '/path[eé]/i', 'youtube' => '/youtube premium/i', 'ziggo' => '/ziggo/i',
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
// Every answer carries `updated` (when it was fetched from TMDB). With ?fresh=1 the page asks for new data now;
// that is honoured once the cached copy is a few minutes old, so repeated taps don't hammer TMDB.
const FRESH_MIN_AGE = 180;
function cached(string $name, int $ttl, callable $make): never {
    $file = tmp_dir() . '/c-' . hash('sha256', $name);
    $age = is_readable($file) ? time() - filemtime($file) : PHP_INT_MAX;
    $wantFresh = ($_GET['fresh'] ?? '') === '1' && $age > FRESH_MIN_AGE;
    if ($age < $ttl && !$wantFresh) { readfile($file); exit; }
    $data = $make();
    if (is_array($data)) $data['updated'] = time();
    $json = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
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

// Where a title can only be rented or bought.
function paid_names(array $prov): array {
    return array_values(array_unique(array_merge(provider_names($prov, 'rent'), provider_names($prov, 'buy'))));
}

// One request per title for where it streams in NL and its Dutch age rating (Kijkwijzer), fetched in parallel.
function info_req(array $r, string $type): array {
    return ["/$type/" . (int)$r['id'], ['append_to_response' => 'watch/providers,' . ($type === 'tv' ? 'content_ratings' : 'release_dates')]];
}
function info_parse(?array $d, string $type): array {
    return ['prov' => $d['watch/providers']['results'][COUNTRY] ?? [], 'age' => nl_age($d ?? [], $type)];
}

// Dutch Kijkwijzer age: "AL" (all ages) or 6, 9, 12, 14, 16, 18; '' when TMDB has none for NL.
function nl_age(array $d, string $type): string {
    $found = '';
    if ($type === 'tv') {
        foreach ($d['content_ratings']['results'] ?? [] as $c) if (($c['iso_3166_1'] ?? '') === COUNTRY) $found = (string)($c['rating'] ?? '');
    } else {
        foreach ($d['release_dates']['results'] ?? [] as $c) {
            if (($c['iso_3166_1'] ?? '') !== COUNTRY) continue;
            foreach ($c['release_dates'] ?? [] as $rd) if (trim((string)($rd['certification'] ?? '')) !== '') { $found = (string)$rd['certification']; break; }
        }
    }
    $found = strtoupper(trim($found));
    return in_array($found, ['AL', '6', '9', '12', '14', '16', '18'], true) ? $found : '';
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
    foreach ($items as $i => $r) $reqs[$i] = info_req($r, $r['media_type']);
    $infos = $reqs ? tmdb_many($reqs) : [];
    $out = [];
    foreach ($items as $i => $r) {
        $info = info_parse($infos[$i] ?? null, $r['media_type']);
        $prov = $info['prov'];
        $out[] = ['r' => $r, 'stream' => watch_names($prov), 'paid' => paid_names($prov), 'link' => (string)($prov['link'] ?? ''), 'age' => $info['age']];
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

// The services the page asks about (?services=netflix,disney,...), limited to ones Stream 1 knows.
function requested_services(): array {
    return array_values(array_intersect(explode(',', (string)($_GET['services'] ?? '')), array_keys(SERVICE_MATCH)));
}

// The most popular films and series on the given services (5 pages of each, ~200 titles), cached for 3 hours.
// Used to suggest everything that starts with one or two letters.
function popular_pool(array $services): array {
    $file = tmp_dir() . '/pool-' . hash('sha256', implode(',', $services));
    if (is_readable($file) && filemtime($file) > time() - 3 * 3600) return json_decode((string)file_get_contents($file), true) ?: [];
    $reqs = [];
    foreach (['movie', 'tv'] as $type) {
        $map = provider_ids($type);
        $ids = [];
        foreach ($services as $s) $ids = array_merge($ids, $map[$s] ?? []);
        if (!$ids) continue;
        for ($p = 1; $p <= 5; $p++) $reqs["$type|$p"] = ["/discover/$type", [
            'language' => LANG, 'watch_region' => COUNTRY, 'include_adult' => 'false', 'page' => $p,
            'with_watch_providers' => implode('|', array_unique($ids)), 'with_watch_monetization_types' => 'flatrate|free|ads',
            'sort_by' => 'popularity.desc',
        ]];
    }
    $pool = [];
    foreach (($reqs ? tmdb_many($reqs) : []) as $k => $d) {
        $type = explode('|', $k)[0];
        foreach ($d['results'] ?? [] as $r) $pool[] = $r + ['media_type' => $type];
    }
    @file_put_contents($file, json_encode($pool), LOCK_EX);
    return $pool;
}

function norm_title(string $t): string {
    $t = mb_strtolower(trim($t));
    return strtr($t, ['á'=>'a','à'=>'a','ä'=>'a','â'=>'a','é'=>'e','è'=>'e','ë'=>'e','ê'=>'e','í'=>'i','ï'=>'i','ó'=>'o','ö'=>'o','ô'=>'o','ú'=>'u','ü'=>'u','ç'=>'c','ñ'=>'n']);
}

// Does a title start with these letters? Ignores case, accents and a leading article (The Last of Us -> L).
function starts_with_letters(string $title, string $q): bool {
    $t = norm_title($title); $q = norm_title($q);
    if ($t === '' || $q === '') return false;
    if (str_starts_with($t, $q)) return true;
    $bare = preg_replace('/^(the|de|het|een|a|an|le|la|les|el|los)\s+/u', '', $t);
    return str_starts_with($bare, $q);
}

// Does every word typed start a word in the title? "sto" matches "Toy Story", not "Yellowstone";
// "last of" matches "The Last of Us". Ignores case and accents.
function matches_words(string $title, string $q): bool {
    $words = preg_split('/[^\p{L}\p{N}]+/u', norm_title($title), -1, PREG_SPLIT_NO_EMPTY);
    $typed = preg_split('/[^\p{L}\p{N}]+/u', norm_title($q), -1, PREG_SPLIT_NO_EMPTY);
    if (!$words || !$typed) return false;
    foreach ($typed as $t) {
        $ok = false;
        foreach ($words as $w) if (str_starts_with($w, $t)) { $ok = true; break; }
        if (!$ok) return false;
    }
    return true;
}

// The match rule for suggestions: one or two letters must start the title, longer input must start words.
function suggest_match(array $r, string $q): bool {
    $names = [(string)($r['title'] ?? $r['name'] ?? ''), (string)($r['original_title'] ?? $r['original_name'] ?? '')];
    foreach ($names as $n) {
        if ($n === '') continue;
        if (mb_strlen($q) <= 2 ? starts_with_letters($n, $q) : matches_words($n, $q)) return true;
    }
    return false;
}
