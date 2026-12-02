<?php
// Search the Tweakers Pricewatch: ?q=sonos arc  → {"items": [{"id", "slug", "name", "url", "image", "price"}], "followed": [ids]}
// A Pricewatch link or product number as q gives that one product. Results are kept for 6 hours.
// &debug=1 tells which search addresses were tried and what they gave, for when nothing is found.
// Where Tweakers' search answers is not documented, so known addresses are tried in turn and products are
// recognised by their links (/pricewatch/<number>/<name>.html), with the image and price next to them.
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api();

const SEARCH_FOR = 6 * 3600;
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

$file = data_dir('search') . '/' . hash('sha256', mb_strtolower($q)) . '.json';
$saved = read_json($file);
if (!$debug && isset($saved['items']) && ($saved['at'] ?? 0) > time() - SEARCH_FOR) {
    echo json_encode(['items' => $saved['items'], 'followed' => $followed], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

$base = getenv('TWEAKERS_BASE') ?: 'https://tweakers.net';
$k = rawurlencode($q);
$tries = ["$base/pricewatch/zoeken/?keyword=$k", "$base/zoeken/?keyword=$k&type=pricewatch", "$base/zoeken/?keyword=$k"];
$items = []; $log = [];
foreach ($tries as $url) {
    $page = fetch_page($url);
    $found = $page['status'] === 200 ? relevant(find_products($page['body']), $q) : [];
    $log[] = ['url' => $url, 'status' => $page['status'], 'final' => $page['final'], 'bytes' => strlen($page['body']), 'found' => count($found)];
    if ($found) { $items = array_slice($found, 0, SEARCH_MAX); break; }
}
if ($items || !$debug) write_json($file, ['at' => time(), 'items' => $items]);
$out = ['items' => $items, 'followed' => $followed];
if ($debug) $out['debug'] = ['cookie' => tweakers_cookie() !== '', 'tries' => $log];
echo json_encode($out, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | ($debug ? JSON_PRETTY_PRINT : 0));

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
