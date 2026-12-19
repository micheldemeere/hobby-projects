<?php
// Stream 1: keeps track of when titles appear on each service, so "Nieuw" can mean "new on the service"
// instead of "newest release". TMDB doesn't record when a title is added to a service, so every few hours
// we note which films and series each service has (its most popular ~100 and newest ~40 per type) and
// remember when each title was first seen there. The first look at a service is the baseline: what is
// there then counts as already there. Loaded by discover.php; requesting this file directly does nothing.

declare(strict_types=1);

const TRACK_EVERY = 3 * 3600;      // how often the services are looked at again
const TRACK_POP_PAGES = 5;         // pages of 20 by popularity, per service and type
const TRACK_NEW_PAGES = 2;         // pages of 20 newest releases, per service and type

// Kept outside the website (next to tmdb.key) so it survives restarts; falls back to the temp folder.
function data_dir(): string {
    $dir = getenv('STREAM1_DATA') ?: dirname($_SERVER['DOCUMENT_ROOT'] ?: dirname(__DIR__, 2)) . '/stream1-data';
    if (!is_dir($dir)) @mkdir($dir, 0700, true);
    return is_dir($dir) && is_writable($dir) ? $dir : tmp_dir();
}

// Look at the services again when due. Returns the store: [since => [svc => ts], items => [id => [r, svcs => [svc => ts]]]]
// A service's time 0 means "already there at the baseline".
function track(string $type, array $services, array $map): array {
    $file = data_dir() . "/seen-$type.json";
    $fh = fopen($file, 'c+');
    if (!$fh) return ['since' => [], 'items' => []];
    flock($fh, LOCK_EX);   // one refresh at a time
    $store = json_decode((string)stream_get_contents($fh), true) ?: ['since' => [], 'items' => [], 'checked' => []];
    $every = (int)(getenv('STREAM1_TRACK_EVERY') ?: TRACK_EVERY);   // shorter only for local tests
    $due = array_values(array_filter($services, fn($s) => !empty($map[$s]) && time() - ($store['checked'][$s] ?? 0) >= $every));

    if ($due) {
        $dateField = $type === 'movie' ? 'primary_release_date' : 'first_air_date';
        $reqs = [];
        foreach ($due as $svc) {
            $base = ['language' => LANG, 'watch_region' => COUNTRY, 'include_adult' => 'false',
                'with_watch_monetization_types' => 'flatrate|free|ads', 'with_watch_providers' => implode('|', array_unique($map[$svc]))];
            for ($p = 1; $p <= TRACK_POP_PAGES; $p++) $reqs["$svc|p$p"] = ["/discover/$type", $base + ['page' => $p, 'sort_by' => 'popularity.desc']];
            for ($p = 1; $p <= TRACK_NEW_PAGES; $p++) $reqs["$svc|n$p"] = ["/discover/$type", $base + ['page' => $p, 'sort_by' => "$dateField.desc", "$dateField.lte" => date('Y-m-d')]];
        }
        $answers = tmdb_many($reqs);
        $now = time();
        foreach ($due as $svc) {
            $got = false;
            $baseline = !isset($store['since'][$svc]);
            foreach ($answers as $k => $d) {
                if (!str_starts_with($k, "$svc|") || $d === null) continue;
                $got = true;
                foreach ($d['results'] ?? [] as $r) {
                    if (empty($r['poster_path'])) continue;   // skip empty placeholder entries
                    $id = (string)(int)$r['id'];
                    $keep = array_intersect_key($r, array_flip(['id', 'title', 'name', 'original_title', 'original_name',
                        'release_date', 'first_air_date', 'poster_path', 'genre_ids', 'popularity']));
                    $item = $store['items'][$id] ?? ['svcs' => []];
                    $item['r'] = $keep;   // refresh poster, popularity and so on
                    if (!isset($item['svcs'][$svc])) $item['svcs'][$svc] = $baseline ? 0 : $now;
                    $store['items'][$id] = $item;
                }
            }
            if ($got) {   // only count a look that actually got answers
                if ($baseline) $store['since'][$svc] = $now;
                $store['checked'][$svc] = $now;
            }
        }
        ftruncate($fh, 0);
        rewind($fh);
        fwrite($fh, json_encode($store, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        fflush($fh);
    }
    flock($fh, LOCK_UN);
    fclose($fh);
    return $store;
}

// Titles new on these services (not there at the baseline), newest addition first.
// Each comes with `added`: when it first appeared on one of these services.
function added_titles(array $store, array $services, bool $kids, int $genre, string $type): array {
    $kidsGenres = $type === 'tv' ? [10762, 10751] : [10751];
    $notForKids = $type === 'tv' ? [80, 10768, 9648] : [27, 53, 80, 10752];
    $out = [];
    foreach ($store['items'] ?? [] as $item) {
        $times = array_filter(array_intersect_key($item['svcs'] ?? [], array_flip($services)), fn($t) => $t > 0);
        if (!$times) continue;
        $g = $item['r']['genre_ids'] ?? [];
        if ($kids && (!array_intersect($g, $kidsGenres) || array_intersect($g, $notForKids))) continue;
        if ($genre > 0 && !in_array($genre, $g, true)) continue;
        $out[] = ['r' => $item['r'], 'added' => max($times)];
    }
    usort($out, fn($a, $b) => [$b['added'], $b['r']['popularity'] ?? 0] <=> [$a['added'], $a['r']['popularity'] ?? 0]);
    return $out;
}
