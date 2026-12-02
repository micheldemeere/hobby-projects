<?php
// Search the Tweakers Pricewatch: ?q=sonos arc  → {"items": [{"id", "slug", "name", "url", "image", "price"}], "followed": [ids]}
// A Pricewatch link or product number as q gives that one product. Results are kept for 6 hours.
// &debug=1 tells which search addresses were tried and what they gave, for when nothing is found.
// Where Tweakers' search answers is not documented, so known addresses are tried in turn and products are
// recognised by their links (/pricewatch/<number>/<name>.html), with the image and price next to them.
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api();

const SEARCH_FOR = 6 * 3600;      // results are kept 6 hours
const EMPTY_FOR = 15 * 60;        // "nothing found" only 15 minutes, so a hiccup at Tweakers doesn't stick
const SEARCH_MAX = 24;

$q = trim(preg_replace('/\s+/u', ' ', (string)($_GET['q'] ?? '')));
if (mb_strlen($q) < 2) fail(400, 'Typ minstens 2 tekens.');
if (mb_strlen($q) > 100) $q = mb_substr($q, 0, 100);
$debug = ($_GET['debug'] ?? '') === '1';
if (ip_count('search', 600) > 120) fail(429, 'Even rustig aan met zoeken: probeer het over een paar minuten opnieuw.');

$followed = array_map(fn($a) => (int)$a['id'], alerts(uid()));

// A pasted link or number: that product, without searching.
if ($ref = parse_product_ref($q)) {
    [$id, $slug] = $ref;
    $c = read_json(cache_file($id));
    echo json_encode(['items' => [['id' => $id, 'slug' => $slug, 'name' => (string)($c['name'] ?? ''), 'url' => product_url($id, $slug),
        'image' => (string)($c['image'] ?? ''), 'price' => $c['low'] ?? null]], 'followed' => $followed], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

// v2: ignores what was saved before the search used Tweakers' search API (often wrongly empty).
$file = data_dir('search') . '/v2-' . hash('sha256', mb_strtolower($q)) . '.json';
$saved = read_json($file);
if (!$debug && isset($saved['items']) && ($saved['at'] ?? 0) > time() - ($saved['items'] ? SEARCH_FOR : EMPTY_FOR)) {
    echo json_encode(['items' => with_prices($saved['items']), 'followed' => $followed], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$base = getenv('TWEAKERS_BASE') ?: 'https://tweakers.net';
$k = rawurlencode($q);
// Tweakers' search page holds no results itself: its script loads them from /ajax/zoeken/pricewatch/ (JSON with
// "articles": id, name, thumbnail, link; no prices). Other addresses only in case that one changes.
// (/pricewatch/zoeken/ answers servers with 418.)
$tries = [
    ["$base/ajax/zoeken/pricewatch/?keyword=$k", true],
    ["$base/ajax/zoeken/?keyword=$k&type=pricewatch", true],
    ["$base/zoeken/?keyword=$k&type=pricewatch", false],
];
$items = []; $log = [];
foreach ($tries as [$url, $ajax]) {
    $page = fetch_page($url, $ajax);
    $all = $page['status'] === 200 ? find_products($page['body']) : [];
    $found = relevant($all, $q);
    $how = 'links';
    if (!$found && $page['status'] === 200) { $all = find_products_text($page['body']); $found = relevant($all, $q); $how = 'text'; }
    $log[] = ['url' => $url, 'status' => $page['status'], 'final' => $page['final'], 'bytes' => strlen($page['body']),
              'found' => count($found), 'before_filter' => count($all), 'how' => $how] + ($debug ? ['diag' => diag($page['body'])] : []);
    if ($found) { $items = array_slice($found, 0, SEARCH_MAX); break; }
}
if ($items || !$debug) write_json($file, ['at' => time(), 'items' => $items]);
$out = ['items' => with_prices($items), 'followed' => $followed];
if ($debug) $out['debug'] = ['cookie' => tweakers_cookie() !== '', 'tries' => $log];
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($debug ? JSON_PRETTY_PRINT : 0));

// Search results carry no prices: take them from saved product data where there is any, and remember the results,
// so price.php may fetch the others for this account (and nothing else).
function with_prices(array $items): array {
    $seen = read_json(data_dir('tmp') . '/results-' . uid() . '.json');
    foreach ($items as &$p) {
        $c = read_json(cache_file((int)$p['id']));
        if (isset($c['low']) && ($c['fetched'] ?? 0) > time() - FRESH_FOR) { $p['price'] = $c['low']; $p['shop'] = $c['shops'][0]['shop'] ?? ''; $p['priced'] = true; }
        $seen[(string)$p['id']] = (string)$p['slug'];
    }
    unset($p);
    write_json(data_dir('tmp') . '/results-' . uid() . '.json', array_slice($seen, -200, null, true));
    return $items;
}

// Products on a search page (HTML, or JSON with HTML or links inside), in page order.
function find_products(string $body): array {
    $j = json_decode($body, true);
    if (is_array($j)) {   // JSON: products as objects, or HTML in a string
        $out = [];
        array_walk_recursive($j, function ($v) use (&$out) { if (is_string($v) && str_contains($v, '/pricewatch/')) $out = array_merge($out, find_products_html($v)); });
        $objs = [];
        $walk = function ($n) use (&$walk, &$objs) {
            if (!is_array($n)) return;
            $url = (string)($n['url'] ?? $n['link'] ?? $n['href'] ?? '');
            $ref = $url !== '' ? parse_product_ref($url) : null;
            $name = (string)($n['name'] ?? $n['title'] ?? $n['label'] ?? '');
            if ($ref && $name !== '') {
                $img = $n['image'] ?? $n['img'] ?? $n['imageUrl'] ?? $n['thumbnail'] ?? '';
                $objs[] = ['id' => $ref[0], 'slug' => $ref[1], 'name' => trim(strip_tags($name)), 'image' => is_string($img) ? $img : '',
                    'price' => parse_price($n['minPrice'] ?? $n['lowestPrice'] ?? $n['price'] ?? $n['prijs'] ?? null)];
            }
            foreach ($n as $c) $walk($c);
        };
        $walk($j);
        return finish(array_merge($objs, $out));
    }
    return finish(find_products_html($body));
}

function find_products_html(string $html): array {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
    libxml_clear_errors();
    $xp = new DOMXPath($doc);
    $out = [];
    $main = $xp->query('//main')->item(0);   // skip menus and "popular" lists around the results when the page marks them
    foreach ($xp->query(".//a[contains(@href, '/pricewatch/')]", $main ?? $doc->documentElement) as $a) {
        $ref = parse_product_ref(str_starts_with($a->getAttribute('href'), '/') ? 'https://tweakers.net' . $a->getAttribute('href') : $a->getAttribute('href'));
        if (!$ref || $ref[1] === '') continue;   // only real product links (number + name), not category pages
        if (preg_match('~/pricewatch/\d+/[^/]+/(?!$)~', $a->getAttribute('href'))) continue;   // sub pages like /specificaties/
        $name = trim($a->getAttribute('title')) ?: text_of($a);
        // The product's own block: the nearest ancestor that holds no other product.
        $box = $a;
        for ($i = 0; $i < 6 && $box->parentNode instanceof DOMElement; $i++) {
            $up = $box->parentNode;
            $ids = [];
            foreach ($xp->query(".//a[contains(@href, '/pricewatch/')]/@href", $up) as $h) if ($r = parse_product_ref($h->nodeValue)) $ids[$r[0]] = 1;
            if (count($ids) > 1) break;
            $box = $up;
        }
        $img = $xp->query('.//img', $box)->item(0);
        $src = $img instanceof DOMElement ? ($img->getAttribute('data-src') ?: $img->getAttribute('src')) : '';
        if ($name === '' && $img instanceof DOMElement) $name = trim($img->getAttribute('alt'));
        $price = null;
        if (preg_match('/€\s*(?:&nbsp;|\x{00a0})?\s*([\d.]+(?:,\d{1,2}|,-)?)/u', text_of($box), $m)) $price = parse_price($m[1]);
        $out[] = ['id' => $ref[0], 'slug' => $ref[1], 'name' => $name, 'image' => $src, 'price' => $price];
    }
    return $out;
}

// Products anywhere in the text: also in scripts with JSON (where links look like \/pricewatch\/123\/name.html).
// The name comes from a "name"/"title" next to the link, or else from the link itself; price and image when nearby.
function find_products_text(string $body): array {
    $t = str_replace(['\\/', '\\u002F', '\\u002f', '&#x2F;', '&#47;'], '/', $body);
    $t = html_entity_decode($t, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!preg_match_all('~(?:https?://(?:www\.)?tweakers\.net)?/pricewatch/(\d{3,9})/([a-z0-9][a-z0-9-]{1,150})\.html~i', $t, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) return [];
    $out = [];
    $slugify = fn($v) => trim(preg_replace('/[^a-z0-9]+/', '-', strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $v) ?: $v)), '-');
    foreach ($m as $x) {
        $at = $x[0][1];
        $slug = strtolower($x[2][0]);
        $head = implode('-', array_slice(explode('-', $slug), 0, 2));   // a name fits the link when it starts like it
        // The product's own JSON object: from the last "{" before the link to the first "}" after it.
        $open = strrpos(substr($t, max(0, $at - 2000), min($at, 2000)), '{');
        $from = $open === false ? $at : max(0, $at - 2000) + $open;
        $close = strpos($t, '}', $at);
        $obj = substr($t, $from, ($close === false ? $at + 800 : $close + 1) - $from);
        $name = '';
        if (preg_match_all('~"(?:name|title|productName)"\s*:\s*"((?:[^"\\\\]|\\\\.){3,200})"~', $obj, $ns))
            foreach ($ns[1] as $n) { $n = json_decode('"' . $n . '"') ?? $n; if (str_starts_with($slugify($n), $head)) { $name = $n; break; } }
        if ($name === '') $name = ucfirst(str_replace('-', ' ', $slug));   // from the link: "sonos-arc-ultra-zwart" → "Sonos arc ultra zwart"
        $price = preg_match('~"(?:minPrice|lowestPrice|lowPrice|price|prijs)"\s*:\s*"?(\d+(?:[.,]\d{1,2})?)~', $obj, $pm) ? parse_price($pm[1])
               : (preg_match('/€\s*([\d.]+(?:,\d{1,2}|,-)?)/u', strip_tags(substr($t, $at, 600)), $pm) ? parse_price($pm[1]) : null);
        $img = preg_match('~"(?:image|imageUrl|img|thumbnail|src)"\s*:\s*"(https://[^"\s]+?\.(?:jpe?g|png|webp)[^"\s]*)"~i', $obj, $im) ? $im[1] : '';
        $out[] = ['id' => (int)$x[1][0], 'slug' => $slug, 'name' => trim($name), 'image' => $img, 'price' => $price];
    }
    return finish($out);
}

// What a page holds, for debug=1: so the search can be fixed when Tweakers changes its pages.
function diag(string $body): array {
    $t = str_replace(['\\/', '\\u002F', '\\u002f'], '/', $body);
    preg_match_all('~/pricewatch/[^"\'\s<>]{0,120}~', $t, $m);
    $first = strpos($t, '/pricewatch/');
    return [
        'title' => preg_match('~<title[^>]*>(.*?)</title>~is', $body, $tt) ? trim(html_entity_decode($tt[1])) : '',
        'has_main' => stripos($body, '<main') !== false,
        'pricewatch_mentions' => count($m[0]),
        'samples' => array_slice(array_values(array_unique($m[0])), 0, 15),
        'around_first' => $first === false ? '' : mb_substr(preg_replace('/\s+/', ' ', substr($t, max(0, $first - 300), 700)), 0, 700),
        'scripts_json' => preg_match_all('~<script[^>]*type="application/(?:ld\+)?json"~i', $body),
        // Addresses in the page's scripts that look like a search API: where the results really come from.
        'search_refs' => array_slice(array_values(array_unique(preg_match_all('~["\'](?:https?:)?(?://[a-z0-9.-]+)?/[^"\'\s<>]{0,80}(?:search|zoek|suggest|query)[^"\'\s<>]{0,80}["\']~i', $t, $sr) ? $sr[0] : [])), 0, 25),
        'script_srcs' => array_slice(preg_match_all('~<script[^>]+src="([^"]+)"~i', $body, $ss) ? $ss[1] : [], 0, 15),
        'start' => mb_substr(preg_replace('/\s+/', ' ', $body), 0, 400),
    ];
}

// Only products whose name has a word of the search (so stray links on the page don't show up as results).
function relevant(array $items, string $q): array {
    $fold = fn($s) => mb_strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $s) ?: $s);
    $words = array_filter(preg_split('/[^\p{L}\p{N}]+/u', $fold($q)), fn($w) => mb_strlen($w) >= 2);
    if (!$words) return $items;
    return array_values(array_filter($items, function ($p) use ($words, $fold) {
        $name = $fold($p['name']);
        foreach ($words as $w) if (str_contains($name, $w)) return true;
        return false;
    }));
}

// One entry per product (with the best name, image and price found), in first-seen order.
function finish(array $list): array {
    $by = [];
    foreach ($list as $p) {
        $id = (int)$p['id'];
        if (!isset($by[$id])) { $by[$id] = $p; continue; }
        if (mb_strlen($p['name']) > mb_strlen($by[$id]['name'])) $by[$id]['name'] = $p['name'];
        $by[$id]['image'] = $by[$id]['image'] ?: $p['image'];
        $by[$id]['price'] = $by[$id]['price'] ?? $p['price'];
        $by[$id]['slug'] = $by[$id]['slug'] ?: $p['slug'];
    }
    $out = [];
    foreach ($by as $p) {
        if ($p['name'] === '' || mb_strlen($p['name']) < 3) continue;
        $p['name'] = html_entity_decode(mb_substr($p['name'], 0, 200), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $p['image'] = preg_match('~^https://~', (string)$p['image']) ? $p['image'] : '';
        $p['url'] = product_url((int)$p['id'], (string)$p['slug']);
        $out[] = $p;
    }
    return $out;
}
