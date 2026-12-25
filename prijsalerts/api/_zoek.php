<?php
// Search alerts: a search text (e.g. "Dior Sauvage EDT 100 ml") instead of a Tweakers product.
// Once a day the search pages of a few webshops are fetched and read; the cheapest product whose name has
// every word of the search text counts, per shop. Loaded by _tw.php; requesting this file directly does nothing.
//
// - A search alert lives in the same list as the Tweakers products, with a negative id and kind "query",
//   so ordering, target prices, own shop links and Telegram work the same way.
// - Results and history are shared by everyone who searches for the same text (after lowercasing).

declare(strict_types=1);

const QUERY_EVERY = 24 * 3600;     // search alerts are fetched once a day
const QUERY_FORCE_AFTER = 3600;    // "Ververs" on a search alert: at most once an hour
const MAX_QUERIES = 20;            // search alerts per account (each one searches every shop once a day)

// The shops that are searched. {q} is the search text, url-encoded.
const SEARCH_SHOPS = [
    'Douglas'      => 'https://www.douglas.nl/nl/search?q={q}',
    'Notino'       => 'https://www.notino.nl/search.asp?exps={q}',
    'ICI Paris XL' => 'https://www.iciparisxl.nl/search?text={q}',
    'Parfumdreams' => 'https://www.parfumdreams.nl/?s={q}',
    'bol.com'      => 'https://www.bol.com/nl/nl/s/?searchtext={q}',
];

// ---------- Google Shopping, through SerpApi (optional) ----------
// Google itself blocks servers that read its search pages, and its own search API takes no new customers.
// SerpApi (serpapi.com) delivers Google Shopping results as data; its free plan has 250 searches a month.
// The admin saves the key on the page (Account); it is kept in settings.json in the data folder.
const SERPAPI_MONTHLY = 240;       // stop just under the free plan's 250 a month

function settings(): array { return read_json(data_dir() . '/settings.json'); }
function save_settings(array $s): void { write_json(data_dir() . '/settings.json', $s, true); }
function serpapi_key(): string { return (string)(getenv('SERPAPI_KEY') ?: (settings()['serpapi'] ?? '')); }
function serpapi_used(): int { $s = settings(); return ($s['serpapi_month'] ?? '') === date('Y-m') ? (int)($s['serpapi_used'] ?? 0) : 0; }

// Google Shopping results for a search text: [{shop, name, price, url, image}], or null when not available.
function google_shopping(string $q, array &$log): ?array {
    $key = serpapi_key();
    if ($key === '') { $log[] = ['shop' => 'Google Shopping', 'error' => 'geen SerpApi-sleutel ingesteld']; return null; }
    if (serpapi_used() >= SERPAPI_MONTHLY) { $log[] = ['shop' => 'Google Shopping', 'error' => 'maandtegoed op']; return null; }
    $base = getenv('SERPAPI_BASE') ?: 'https://serpapi.com';
    $url = "$base/search.json?" . http_build_query(['engine' => 'google_shopping', 'q' => $q, 'gl' => 'nl', 'hl' => 'nl', 'google_domain' => 'google.nl', 'api_key' => $key]);
    $ch = curl_init($url);
    curl_setopt_array($ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_ENCODING => '']);
    $body = (string)curl_exec($ch);
    $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $err = curl_error($ch);
    curl_close($ch);
    $j = json_decode($body, true);
    $s = settings();
    if (($s['serpapi_month'] ?? '') !== date('Y-m')) $s = ['serpapi_month' => date('Y-m'), 'serpapi_used' => 0] + $s;
    $s['serpapi_used'] = (int)$s['serpapi_used'] + 1;
    save_settings($s);
    if ($status !== 200 || !is_array($j)) {
        $log[] = ['shop' => 'Google Shopping', 'status' => $status, 'error' => $err ?: (is_array($j) ? (string)($j['error'] ?? '') : 'onleesbaar antwoord')];
        return null;
    }
    $out = [];
    foreach (array_merge($j['shopping_results'] ?? [], $j['inline_shopping_results'] ?? []) as $r) {
        if (!is_array($r)) continue;
        $price = $r['extracted_price'] ?? parse_price($r['price'] ?? null);
        $shop = trim((string)($r['source'] ?? $r['seller'] ?? ''));
        $name = trim((string)($r['title'] ?? ''));
        if ($price === null || $shop === '' || $name === '') continue;
        $link = (string)($r['link'] ?? $r['product_link'] ?? '');
        $out[] = ['shop' => $shop, 'name' => $name, 'price' => round((float)$price, 2),
                  'url' => preg_match('~^https://~', $link) ? $link : '', 'image' => (string)($r['thumbnail'] ?? '')];
    }
    $log[] = ['shop' => 'Google Shopping', 'status' => $status, 'products' => count($out)];
    return $out;
}

// SEARCH_SHOPS_TEST (JSON, same shape) exists only for local testing against fakes.
function search_shops(): array { $t = getenv('SEARCH_SHOPS_TEST'); return $t ? (json_decode($t, true) ?: []) : SEARCH_SHOPS; }

function is_query(array $alert): bool { return ($alert['kind'] ?? '') === 'query'; }
function query_key(string $q): string { return hash('sha256', mb_strtolower(preg_replace('/\s+/u', ' ', trim($q)))); }
function query_file(string $q): string { return data_dir('queries') . '/' . query_key($q) . '.json'; }
function query_history_file(string $q): string { return data_dir('history') . '/q-' . query_key($q) . '.json'; }

// Lowercase, no accents, "100 ml" → "100ml", only letters and digits.
function fold(string $s): string {
    $s = mb_strtolower(html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    $t = @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s);
    $s = $t !== false ? strtolower($t) : $s;
    $s = preg_replace('/(\d)\s*(ml|g|cl|l)\b/', '$1$2', $s);
    $s = trim(preg_replace('/[^a-z0-9]+/', ' ', $s));
    // the usual perfume abbreviations, so "EDT" finds "Eau de Toilette" and the other way round
    return preg_replace(['/\beau de toilette\b/', '/\beau de parfum\b/', '/\beau de cologne\b/', '/\bextrait de parfum\b/'], ['edt', 'edp', 'edc', 'extrait'], $s);
}
// Does a product name contain every word of the search text?
function name_matches(string $q, string $name): bool {
    $words = array_filter(explode(' ', fold($q)), fn($w) => strlen($w) >= 2 || ctype_digit($w));
    if (!$words) return false;
    $hay = ' ' . fold($name) . ' ';
    foreach ($words as $w) if (!str_contains($hay, " $w ")) return false;   // whole words: "100ml" is not "1000ml"
    return true;
}

// Products with a price on a shop's search page: [{name, price, url, image}], in any of three common forms.
function parse_search_results(string $html, string $base): array {
    $found = [];
    $abs = function (string $u) use ($base): string {
        $u = html_entity_decode(trim($u), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if ($u === '') return '';
        if (preg_match('~^https?://~i', $u)) return $u;
        $b = parse_url($base);
        if (str_starts_with($u, '//')) return ($b['scheme'] ?? 'https') . ':' . $u;
        return ($b['scheme'] ?? 'https') . '://' . $b['host'] . (isset($b['port']) ? ':' . $b['port'] : '') . (str_starts_with($u, '/') ? '' : '/') . $u;
    };
    $add = function ($name, $price, $url, $image = '') use (&$found, $abs) {
        $name = is_string($name) ? trim(strip_tags($name)) : '';
        $p = parse_price($price);
        if ($name === '' || $p === null || $p < 0.5 || $p > 100000) return;
        $found[] = ['name' => mb_substr($name, 0, 200), 'price' => round($p, 2), 'url' => is_string($url) ? $abs($url) : '', 'image' => is_string($image) ? $abs($image) : ''];
    };

    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
    libxml_clear_errors();
    $xp = new DOMXPath($doc);

    // 1. JSON-LD: Product nodes (also inside an ItemList), with offers.
    foreach ($xp->query("//script[@type='application/ld+json']") as $sc) {
        $j = json_decode(trim($sc->textContent), true);
        $stack = is_array($j) ? [$j] : [];
        while ($stack) {
            $n = array_pop($stack);
            if (!is_array($n)) continue;
            if (in_array('Product', (array)($n['@type'] ?? []), true)) {
                $o = $n['offers'] ?? [];
                if (isset($o['@type'])) $o = [$o];
                $prices = [];
                foreach ((array)$o as $x) if (is_array($x)) $prices[] = $x['price'] ?? $x['lowPrice'] ?? null;
                $prices = array_filter(array_map('parse_price', $prices), fn($v) => $v !== null);
                $img = $n['image'] ?? '';
                if (is_array($img)) $img = $img['url'] ?? ($img[0] ?? '');
                if ($prices) $add(brand_name($n), min($prices), $n['url'] ?? ($o[0]['url'] ?? ''), $img);
            }
            foreach ($n as $v) if (is_array($v)) $stack[] = $v;
        }
    }

    // 2. Data the page carries for its own scripts (Next.js, Nuxt, window.__STATE__ = {...}): any object with
    //    a name and a price.
    foreach ($xp->query('//script[not(@src)]') as $sc) {
        $t = trim($sc->textContent);
        if (strlen($t) < 50 || !preg_match('/price/i', $t)) continue;
        $j = json_decode($t, true);
        if (!is_array($j) && preg_match('/^[^=]{1,120}=\s*(\{.*\}|\[.*\])\s*;?\s*$/s', $t, $m)) $j = json_decode($m[1], true);
        if (is_array($j)) walk_json($j, $add, 0);
    }

    // 3. Microdata: itemtype="…/Product" with itemprop name and price.
    foreach ($xp->query("//*[contains(@itemtype,'schema.org/Product')]") as $el) {
        $name = $xp->query(".//*[@itemprop='name']", $el)->item(0);
        $price = $xp->query(".//*[@itemprop='price']", $el)->item(0);
        $link = $xp->query(".//a[@href]", $el)->item(0);
        if ($name && $price) $add(text_of($name), $price instanceof DOMElement && $price->hasAttribute('content') ? $price->getAttribute('content') : text_of($price),
            $link instanceof DOMElement ? $link->getAttribute('href') : '');
    }

    // The same product found twice (e.g. in JSON-LD and in the page data): keep one.
    $seen = []; $out = [];
    foreach ($found as $f) { $k = fold($f['name']) . '|' . $f['price']; if (!isset($seen[$k])) { $seen[$k] = 1; $out[] = $f; } }
    return $out;
}

// "Dior" + "Sauvage Eau de Toilette" → "Dior Sauvage Eau de Toilette" (shops often keep the brand apart).
function brand_name(array $n): string {
    $name = trim((string)(is_string($n['name'] ?? null) ? $n['name'] : ''));
    $b = $n['brand'] ?? '';
    if (is_array($b)) $b = $b['name'] ?? '';
    $b = is_string($b) ? trim($b) : '';
    return $b !== '' && stripos($name, $b) === false ? "$b $name" : $name;
}

function walk_json(array $n, callable $add, int $depth): void {
    if ($depth > 40) return;
    $name = null; $price = null; $url = ''; $image = '';
    foreach (['name', 'title', 'productName', 'displayName'] as $k) if (isset($n[$k]) && is_string($n[$k])) { $name = $n[$k]; break; }
    foreach (['price', 'salePrice', 'currentPrice', 'finalPrice', 'sellingPrice', 'priceValue', 'lowestPrice', 'minPrice'] as $k) {
        if (!array_key_exists($k, $n)) continue;
        $v = $n[$k];
        if (is_array($v)) $v = $v['value'] ?? $v['amount'] ?? $v['formattedValue'] ?? $v['current'] ?? (isset($v['centAmount']) ? $v['centAmount'] / 100 : null);
        if (is_numeric($v) || (is_string($v) && preg_match('/\d/', $v))) { $price = $v; break; }
    }
    foreach (['url', 'href', 'link', 'productUrl', 'canonicalUrl', 'path'] as $k) if (isset($n[$k]) && is_string($n[$k])) { $url = $n[$k]; break; }
    foreach (['image', 'imageUrl', 'thumbnail', 'img'] as $k) if (isset($n[$k]) && is_string($n[$k])) { $image = $n[$k]; break; }
    if ($name !== null && $price !== null) $add(brand_name(['name' => $name, 'brand' => $n['brand'] ?? $n['brandName'] ?? '']), $price, $url, $image);
    foreach ($n as $v) if (is_array($v)) walk_json($v, $add, $depth + 1);
}

// Search every shop for one search text, save the result and today's lowest price, message followers on a drop.
function refresh_query(array $alert, bool $debug = false): array {
    $q = (string)$alert['q'];
    $old = read_json(query_file($q));
    $was = isset($old['low']) ? (float)$old['low'] : null;
    $results = []; $log = []; $failed = 0;
    // Google Shopping first: many shops at once. The cheapest matching product per shop counts.
    $g = google_shopping($q, $log);
    if ($g) {
        $hits = array_values(array_filter($g, fn($r) => name_matches($q, $r['name'])));
        usort($hits, fn($a, $b) => $a['price'] <=> $b['price']);
        $log[count($log) - 1]['matching'] = count($hits);
        if ($debug) $log[count($log) - 1]['sample'] = array_slice(array_map(fn($r) => $r['shop'] . ': ' . $r['name'] . ' · ' . $r['price'], $g), 0, 10);
        $per = [];
        foreach ($hits as $h) $per[mb_strtolower($h['shop'])] ??= $h;
        foreach ($per as $h) $results[] = ['shop' => $h['shop'], 'price' => $h['price'], 'url' => $h['url'], 'title' => $h['name'], 'image' => $h['image'], 'via' => 'google'];
    }
    // Then the shops' own search pages.
    foreach (search_shops() as $shop => $tpl) {
        $url = str_replace('{q}', rawurlencode($q), $tpl);
        $page = safe_fetch($url);
        $entry = ['shop' => $shop, 'status' => $page['status'], 'bytes' => strlen($page['body']), 'error' => $page['error']];
        if ($page['status'] !== 200 || $page['body'] === '') { $failed++; $log[] = $entry; continue; }
        $all = parse_search_results($page['body'], $page['final']);
        $hits = array_values(array_filter($all, fn($r) => name_matches($q, $r['name'])));
        usort($hits, fn($a, $b) => $a['price'] <=> $b['price']);
        $entry += ['products' => count($all), 'matching' => count($hits)];
        if ($debug) $entry['sample'] = array_slice(array_map(fn($r) => $r['name'] . ' · ' . $r['price'], $all), 0, 8);
        $log[] = $entry;
        // a shop that Google Shopping already gave: keep the lower price
        $dup = array_search(mb_strtolower($shop), array_map(fn($r) => mb_strtolower($r['shop']), $results), true);
        if ($hits && $dup !== false) { if ($hits[0]['price'] < $results[$dup]['price']) array_splice($results, $dup, 1); else continue; }
        if ($hits) $results[] = ['shop' => $shop, 'price' => $hits[0]['price'], 'url' => $hits[0]['url'] ?: $url, 'title' => $hits[0]['name'],
                                 'image' => $hits[0]['image'], 'more' => count($hits) - 1, 'search' => $url];
    }
    usort($results, fn($a, $b) => $a['price'] <=> $b['price']);
    $data = ['q' => $q, 'fetched' => time(), 'error' => '', 'results' => $results, 'low' => $results[0]['price'] ?? null,
             'image' => ($results[0]['image'] ?? '') ?: (string)($old['image'] ?? '')];
    if (!$results) {
        $data['error'] = $failed === count(search_shops()) && !$g
            ? 'Geen van de webshops was bereikbaar.'
            : 'Geen product gevonden met alle woorden van je zoekopdracht. Maak hem korter of controleer de spelling.';
        if (!empty($old['low'])) $data = array_merge($old, ['error' => $data['error'], 'failed' => time()]);
    }
    write_json(query_file($q), $data);

    if ($data['low'] !== null && $data['error'] === '') {
        $h = read_json(query_history_file($q));
        $day = date('Y-m-d');
        $h[$day] = isset($h[$day]) ? min($h[$day], $data['low']) : $data['low'];
        ksort($h);
        write_json(query_history_file($q), array_slice($h, -KEEP_DAYS, null, true));
        if ($was !== null && $data['low'] < $was - 0.005) {
            foreach (all_alerts() as $uid => $items) foreach ($items as $a) if (is_query($a) && query_key((string)$a['q']) === query_key($q))
                notify_drop($uid, $a + ['name' => $q], ['low' => $data['low'], 'name' => $q, 'shops' => [['shop' => $results[0]['shop']]], 'url' => $results[0]['url']], $was);
        }
    }
    if ($debug) $data['debug'] = ['shops' => $log];
    return $data;
}

// A search alert as the page shows it, in the same shape as a Tweakers product.
function query_view(array $alert, ?array $data = null): array {
    $q = (string)$alert['q'];
    $data ??= read_json(query_file($q));
    $history = [];
    foreach (read_json(query_history_file($q)) as $day => $p) $history[] = [$day, $p];
    $extra = array_map(function ($u) {
        $c = read_json(extra_file($u));
        return ['url' => $u, 'shop' => shop_label($u), 'price' => $c['price'] ?? null, 'fetched' => (int)($c['fetched'] ?? 0), 'error' => (string)($c['error'] ?? ''), 'official' => false];
    }, $alert['extra'] ?? []);
    $results = $data['results'] ?? [];
    return [
        'id' => (int)$alert['id'], 'kind' => 'query', 'q' => $q,
        'name' => $q, 'url' => $results[0]['url'] ?? '', 'target' => $alert['target'] ?? null, 'added' => (int)($alert['added'] ?? 0),
        'image' => (string)($data['image'] ?? ''), 'low' => $data['low'] ?? null, 'count' => count($results),
        'shops' => array_map(fn($r) => ['shop' => $r['shop'], 'price' => $r['price'], 'url' => $r['url'], 'title' => $r['title']], $results),
        'fetched' => (int)($data['fetched'] ?? 0), 'error' => (string)($data['error'] ?? ''),
        'stale' => empty($data['fetched']) || $data['fetched'] < time() - QUERY_EVERY,
        'history' => $history, 'extra' => $extra,
        'extra_stale' => (bool)array_filter($extra, fn($e) => $e['fetched'] < time() - FRESH_FOR),
    ];
}
