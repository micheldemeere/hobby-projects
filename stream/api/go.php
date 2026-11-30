<?php
// Stream 1 "watch now": ?svc=netflix&type=movie|tv&id=<TMDB id>&q=<title>
// Sends you straight to the film or series on that service when its own title id is known, otherwise to
// the service's search (or home page). Title ids come from Wikidata (TMDB -> Wikidata -> service id).
// Only fixed service URL templates are used, so this can't redirect anywhere else.
// See _tmdb.php for key handling and security.
declare(strict_types=1);
require __DIR__ . '/_tmdb.php';
start_api();
header('Content-Type: text/plain; charset=utf-8');
header('Cache-Control: no-store');

// Wikidata properties holding each service's own title id, and the page URL built from it.
const DEEP = [
    'netflix' => ['movie' => ['P1874', 'https://www.netflix.com/title/%s'],  'tv' => ['P1874', 'https://www.netflix.com/title/%s']],
    'prime'   => ['movie' => ['P8055', 'https://www.primevideo.com/detail/%s'], 'tv' => ['P8055', 'https://www.primevideo.com/detail/%s']],
    'apple'   => ['movie' => ['P9586', 'https://tv.apple.com/nl/movie/%s'],  'tv' => ['P9751', 'https://tv.apple.com/nl/show/%s']],
    'disney'  => ['movie' => ['P7595', 'https://www.disneyplus.com/movies/-/%s'], 'tv' => ['P7596', 'https://www.disneyplus.com/series/-/%s']],
];
// Fallbacks: the service's search with the title, or its home page.
const FALLBACK = [
    'netflix'   => 'https://www.netflix.com/search?q=%s',
    'disney'    => 'https://www.disneyplus.com/',
    'prime'     => 'https://www.primevideo.com/search?phrase=%s',
    'videoland' => 'https://v2.videoland.com/zoeken?query=%s',
    'hbo'       => 'https://www.hbomax.com/search/result?q=%s',
    'sky'       => 'https://www.skyshowtime.com/watch/search',
    'apple'     => 'https://tv.apple.com/nl/search?term=%s',
    'npo'       => 'https://npo.nl/zoeken?q=%s&searchType=npo',
    'crunchy'   => 'https://www.crunchyroll.com/search?q=%s',
    'goanime'   => 'https://www.goanime.nl/',
    'pathe'     => 'https://www.pathe-thuis.nl/',
    'youtube'   => 'https://www.youtube.com/results?search_query=%s',
    'ziggo'     => 'https://www.ziggogo.tv/',
];

$svc = (string)($_GET['svc'] ?? '');
$type = ($_GET['type'] ?? '') === 'tv' ? 'tv' : 'movie';
$id = (int)($_GET['id'] ?? 0);
$q = mb_substr(trim((string)($_GET['q'] ?? '')), 0, 100);
if (!isset(FALLBACK[$svc])) { http_response_code(400); exit('Onbekende dienst.'); }

function go(string $url): never {
    header('Location: ' . $url, true, 302);
    exit;
}

$fallback = sprintf(FALLBACK[$svc], rawurlencode($q));
if ($id <= 0 || !isset(DEEP[$svc][$type])) go($fallback);

// Look up (and cache for a week) the service's title id for this TMDB title.
[$prop, $template] = DEEP[$svc][$type];
$cacheFile = tmp_dir() . '/deep-' . hash('sha256', "$type|$id");
$ids = null;
if (is_readable($cacheFile) && filemtime($cacheFile) > time() - 7 * 86400) $ids = json_decode((string)file_get_contents($cacheFile), true);
if (!is_array($ids)) {
    $ids = [];
    $ext = tmdb_get("/$type/$id/external_ids");
    $qid = (string)($ext['wikidata_id'] ?? '');
    if (preg_match('/^Q\d+$/', $qid)) {
        $base = getenv('WIKIDATA_BASE') ?: 'https://www.wikidata.org';   // WIKIDATA_BASE only for local testing
        $ch = curl_init("$base/wiki/Special:EntityData/$qid.json");
        curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 6, CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_USERAGENT => 'Stream1/1.0 (personal streaming launcher)']);
        $body = curl_exec($ch);
        $ok = curl_getinfo($ch, CURLINFO_HTTP_CODE) === 200;
        curl_close($ch);
        $claims = $ok ? (json_decode((string)$body, true)['entities'][$qid]['claims'] ?? []) : [];
        foreach (['P1874', 'P8055', 'P9586', 'P9751', 'P7595', 'P7596'] as $p) {
            $v = $claims[$p][0]['mainsnak']['datavalue']['value'] ?? null;
            if (is_string($v) && preg_match('/^[A-Za-z0-9._-]{1,64}$/', $v)) $ids[$p] = $v;
        }
    }
    @file_put_contents($cacheFile, json_encode($ids), LOCK_EX);
}

go(isset($ids[$prop]) ? sprintf($template, rawurlencode($ids[$prop])) : $fallback);
