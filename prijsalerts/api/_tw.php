<?php
// Shared code for the Prijsalerts API scripts (list.php, product.php, save.php, refresh.php).
// Loaded with require; requesting this file directly does nothing.
//
// What it does
// - Your alerts (Tweakers Pricewatch product + your own target price) are stored in alerts.json.
// - For each product the public Pricewatch page is fetched and read: name, image and the shops
//   with their prices. The lowest price of each day is kept, which builds the price history.
//
// Where data lives
// - In a folder `prijsalerts-data` in the folder ABOVE the website root (not reachable over the web),
//   or in the folder named by the environment variable PRIJSALERTS_DATA. PHP must be able to write there.
//
// Security
// - Only Tweakers Pricewatch pages can be fetched, built from a product number: no arbitrary URLs.
// - Only products on your own list are fetched. Requests must come from this site, with a per-IP rate limit.
// - Changes (save.php) need a POST with a custom header, which a different site cannot send.
// - Put the whole /prijsalerts/ folder behind a password in Plesk (Password-Protected Directories)
//   so only you can see and change your list.
//
// Cookie wall
// - Tweakers may show its privacy/cookie page instead of the product page to a server.
//   Then copy the Cookie header your own browser sends to tweakers.net (developer tools, Network tab)
//   into a file `tweakers.cookie` in the folder ABOVE the website root, or into the environment
//   variable TWEAKERS_COOKIE. A logged-out browser's cookies are enough; you never need your login.
// - TWEAKERS_BASE exists only for local testing against a fake.

declare(strict_types=1);

const RATE_LIMIT = 300;            // requests per IP per 10 minutes, across all scripts
const MAX_ALERTS = 300;
const FRESH_FOR = 3600;            // a product page is fetched again after an hour
const FORCE_AFTER = 5 * 60;        // "Ververs" fetches again only if the last fetch is 5 minutes old
const KEEP_DAYS = 20 * 366;        // price history length (Tweakers' own history can go back years)
const HISTORY_EVERY = 24 * 3600;   // Tweakers' own price history is fetched again once a day
const TOP_SHOPS = 3;

function fail(int $code, string $msg): never {
    http_response_code($code);
    echo json_encode(['error' => $msg], JSON_UNESCAPED_UNICODE);
    exit;
}

function start_api(string $method = 'GET'): void {
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store');
    header('X-Robots-Tag: noindex');
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== $method) fail(405, "Alleen $method.");

    // Same-site only: browsers send Sec-Fetch-Site / Origin; reject cross-site use.
    $site = $_SERVER['HTTP_SEC_FETCH_SITE'] ?? '';
    if ($site !== '' && $site !== 'same-origin' && $site !== 'none') fail(403, 'Niet toegestaan.');
    $origin = $_SERVER['HTTP_ORIGIN'] ?? '';
    if ($origin !== '' && parse_url($origin, PHP_URL_HOST) !== parse_url('//' . ($_SERVER['HTTP_HOST'] ?? ''), PHP_URL_HOST)) fail(403, 'Niet toegestaan.');

    $hitsFile = data_dir('tmp') . '/rl-' . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '') . '-' . intdiv(time(), 600);
    $hits = (int)@file_get_contents($hitsFile) + 1;
    @file_put_contents($hitsFile, (string)$hits, LOCK_EX);
    if ($hits > RATE_LIMIT) fail(429, 'Even rustig aan: probeer het over een paar minuten opnieuw.');
}

function above_webroot(): string {
    return dirname(($_SERVER['DOCUMENT_ROOT'] ?? '') ?: dirname(__DIR__, 2));
}

// The data folder (or a sub folder of it), created when missing.
function data_dir(string $sub = ''): string {
    $dir = getenv('PRIJSALERTS_DATA') ?: above_webroot() . '/prijsalerts-data';
    if ($sub !== '') $dir .= '/' . $sub;
    if (!is_dir($dir) && !@mkdir($dir, 0700, true)) fail(503, 'De server kan de datamap niet aanmaken. Zie de uitleg bovenin prijsalerts/api/_tw.php.');
    return $dir;
}

function read_json(string $file, array $default = []): array {
    if (!is_readable($file)) return $default;
    $v = json_decode((string)file_get_contents($file), true);
    return is_array($v) ? $v : $default;
}

function write_json(string $file, array $value): void {
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        fail(503, 'De server kan niet opslaan in de datamap.');
    }
}

// Run $fn with the alert list, under a lock; whatever $fn returns as list is saved.
function with_alerts(callable $fn): array {
    $lock = fopen(data_dir() . '/alerts.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $list = read_json(data_dir() . '/alerts.json', ['items' => []]);
        $new = $fn($list);
        if ($new !== null) write_json(data_dir() . '/alerts.json', $new);
        return $new ?? $list;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function alerts(): array {
    return read_json(data_dir() . '/alerts.json', ['items' => []])['items'] ?? [];
}

function find_alert(int $id): ?array {
    foreach (alerts() as $a) if ((int)$a['id'] === $id) return $a;
    return null;
}

// "https://tweakers.net/pricewatch/1234567/naam-van-product.html" (or /specificaties/, /prijzen/ ...) → [id, slug].
// Also takes a bare product number.
function parse_product_ref(string $s): ?array {
    $s = trim($s);
    if (preg_match('/^\d{3,9}$/', $s)) return [(int)$s, ''];
    if (preg_match('~tweakers\.net/pricewatch/(\d{3,9})(?:/([a-z0-9][a-z0-9-]{0,150}?))?(?:\.html|/|\?|#|$)~i', $s, $m)) {
        return [(int)$m[1], strtolower($m[2] ?? '')];
    }
    return null;
}

function product_url(int $id, string $slug): string {
    $base = getenv('TWEAKERS_BASE') ?: 'https://tweakers.net';
    return $slug !== '' ? "$base/pricewatch/$id/$slug.html" : "$base/pricewatch/$id/";
}

function tweakers_cookie(): string {
    $c = getenv('TWEAKERS_COOKIE') ?: '';
    if ($c === '' && is_readable(above_webroot() . '/tweakers.cookie')) $c = (string)file_get_contents(above_webroot() . '/tweakers.cookie');
    return trim(preg_replace('/^cookie:\s*/i', '', trim($c)));
}

// Fetch a Pricewatch page. Keeps at least a second between fetches, to be gentle on Tweakers.
function fetch_page(string $url): array {
    $gate = data_dir('tmp') . '/last-fetch';
    $fp = fopen($gate, 'c+');
    flock($fp, LOCK_EX);
    $last = (float)stream_get_contents($fp);
    $wait = $last + 1.2 - microtime(true);
    if ($wait > 0) usleep((int)($wait * 1e6));

    $headers = [
        'Accept: text/html,application/xhtml+xml',
        'Accept-Language: nl-NL,nl;q=0.9,en;q=0.6',
    ];
    if (($c = tweakers_cookie()) !== '') $headers[] = 'Cookie: ' . $c;
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_MAXREDIRS => 5,
        CURLOPT_TIMEOUT => 15,
        CURLOPT_ENCODING => '',
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/131.0 Safari/537.36',
    ]);
    $body = (string)curl_exec($ch);
    $out = [
        'status' => (int)curl_getinfo($ch, CURLINFO_HTTP_CODE),
        'final'  => (string)curl_getinfo($ch, CURLINFO_EFFECTIVE_URL),
        'error'  => curl_error($ch),
        'body'   => $body,
    ];
    curl_close($ch);

    ftruncate($fp, 0); rewind($fp); fwrite($fp, (string)microtime(true));
    flock($fp, LOCK_UN); fclose($fp);
    return $out;
}

// "€ 1.234,56", "€ 199,-", "1234.5", 199 → 1234.56 / 199.0 / 1234.5 / 199.0
function parse_price(mixed $v): ?float {
    if (is_int($v) || is_float($v)) return $v > 0 ? (float)$v : null;
    $s = html_entity_decode(trim((string)$v), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    if (!preg_match('/(\d[\d.,\s\x{00a0}]*)(?:,-)?/u', $s, $m)) return null;
    $n = preg_replace('/[\s\x{00a0}]/u', '', rtrim($m[1], '.,'));
    if (preg_match('/^\d+\.\d{1,2}$/', $n)) return (float)$n > 0 ? (float)$n : null;   // 1234.56 (machine format)
    $n = str_replace('.', '', $n);                                                     // 1.234,56 (Dutch format)
    $n = str_replace(',', '.', $n);
    return is_numeric($n) && (float)$n > 0 ? (float)$n : null;
}

function has_class(string $cls): string {
    return "contains(concat(' ', normalize-space(@class), ' '), ' $cls ')";
}

function text_of(?DOMNode $n): string {
    return $n ? trim(preg_replace('/\s+/u', ' ', $n->textContent)) : '';
}

// Read a Pricewatch product page. Tries the structured data first (JSON-LD), then the shop table.
// Returns name, image, url, shops (cheapest first, one per shop), low, count and, for debugging, which way worked.
function parse_product(string $html): array {
    $doc = new DOMDocument();
    libxml_use_internal_errors(true);
    $doc->loadHTML('<?xml encoding="UTF-8">' . $html, LIBXML_NOWARNING | LIBXML_NOERROR | LIBXML_NONET);
    libxml_clear_errors();
    $xp = new DOMXPath($doc);

    $meta = function (string $prop) use ($xp): string {
        $n = $xp->query("//meta[@property='$prop' or @name='$prop']/@content")->item(0);
        return $n ? trim($n->nodeValue) : '';
    };

    $name = ''; $image = ''; $shops = []; $agg = null; $how = [];

    // 1. JSON-LD: Product with offers (a list of Offer with seller, or an AggregateOffer).
    foreach ($xp->query("//script[@type='application/ld+json']") as $s) {
        $j = json_decode(trim($s->textContent), true);
        if (!is_array($j)) continue;
        $nodes = isset($j['@graph']) ? $j['@graph'] : (array_is_list($j) ? $j : [$j]);
        foreach ($nodes as $p) {
            if (!is_array($p) || !in_array('Product', (array)($p['@type'] ?? []), true)) continue;
            $name = $name ?: trim((string)($p['name'] ?? ''));
            $img = $p['image'] ?? '';
            if (is_array($img)) $img = $img['url'] ?? ($img[0] ?? '');
            $image = $image ?: (is_string($img) ? $img : '');
            $offers = $p['offers'] ?? [];
            if (isset($offers['@type']) && $offers['@type'] === 'AggregateOffer') {
                $agg = ['low' => parse_price($offers['lowPrice'] ?? null), 'count' => (int)($offers['offerCount'] ?? 0)];
                $offers = $offers['offers'] ?? [];
            }
            if (isset($offers['@type'])) $offers = [$offers];
            foreach ((array)$offers as $o) {
                if (!is_array($o)) continue;
                $price = parse_price($o['price'] ?? ($o['priceSpecification']['price'] ?? null));
                $seller = $o['seller']['name'] ?? ($o['offeredBy']['name'] ?? '');
                if ($price && $seller !== '') $shops[] = ['shop' => trim((string)$seller), 'price' => $price, 'url' => (string)($o['url'] ?? '')];
            }
            if ($shops) $how[] = 'json-ld offers';
            elseif ($agg && $agg['low']) $how[] = 'json-ld aggregate';
        }
    }

    // 2. The shop table: a row with a shop name and a price.
    if (!$shops) {
        foreach ($xp->query('//*[' . has_class('shop-name') . ' or @data-shop-name or @data-shopname]') as $n) {
            $row = $n;
            $priceNode = null;
            for ($i = 0; $i < 6 && $row->parentNode instanceof DOMElement; $i++) {
                $row = $row->parentNode;
                $priceNode = $xp->query('.//*[' . has_class('shop-price') . ' or ' . has_class('price') . ']', $row)->item(0);
                if ($priceNode) break;
            }
            if (!$priceNode) continue;
            $shop = $n instanceof DOMElement ? ($n->getAttribute('data-shop-name') ?: $n->getAttribute('data-shopname')) : '';
            $shop = $shop ?: text_of($xp->query('.//a', $n)->item(0) ?? $n);
            $price = parse_price(text_of($priceNode));
            $link = $xp->query('.//a/@href', $priceNode)->item(0)?->nodeValue ?? ($xp->query('.//a/@href', $n)->item(0)?->nodeValue ?? '');
            if ($shop !== '' && $price) $shops[] = ['shop' => $shop, 'price' => $price, 'url' => $link];
        }
        if ($shops) $how[] = 'shop table';
    }

    // One entry per shop (its cheapest), cheapest first.
    $best = [];
    foreach ($shops as $s) {
        $k = mb_strtolower($s['shop']);
        if (!isset($best[$k]) || $s['price'] < $best[$k]['price']) $best[$k] = $s;
    }
    $shops = array_values($best);
    usort($shops, fn($a, $b) => $a['price'] <=> $b['price']);
    foreach ($shops as &$s) {
        $s['price'] = round($s['price'], 2);
        if ($s['url'] !== '' && !preg_match('~^https://~', $s['url'])) $s['url'] = str_starts_with($s['url'], '/') ? 'https://tweakers.net' . $s['url'] : '';
    }
    unset($s);

    $name = $name ?: preg_replace('/\s*[-|]\s*Tweakers.*$/i', '', $meta('og:title')) ?: text_of($xp->query('//h1')->item(0));
    $image = $image ?: $meta('og:image');
    $canon = $xp->query("//link[@rel='canonical']/@href")->item(0)?->nodeValue ?? '';

    $low = $shops ? $shops[0]['price'] : ($agg['low'] ?? null);
    return [
        'name'  => html_entity_decode($name, ENT_QUOTES | ENT_HTML5, 'UTF-8'),
        'image' => preg_match('~^https://~', $image) ? $image : '',
        'url'   => preg_match('~^https://tweakers\.net/pricewatch/~', $canon) ? $canon : '',
        'low'   => $low !== null ? round($low, 2) : null,
        'count' => max(count($shops), (int)($agg['count'] ?? 0)),
        'shops' => array_slice($shops, 0, TOP_SHOPS),
        'how'   => $how,
    ];
}

function cache_file(int $id): string { return data_dir('products') . "/$id.json"; }
function history_file(int $id): string { return data_dir('history') . "/$id.json"; }

// Fetch and read one product, save the result and today's lowest price. Returns the saved data.
// With $debug, also returns what happened along the way.
function refresh_product(array $alert, bool $debug = false): array {
    $id = (int)$alert['id'];
    $url = product_url($id, (string)($alert['slug'] ?? ''));
    $page = fetch_page($url);
    $finalHost = (string)parse_url($page['final'], PHP_URL_HOST);
    $data = ['fetched' => time(), 'error' => ''];
    $parsed = null;

    if ($page['error'] !== '') $data['error'] = 'Tweakers was niet bereikbaar: ' . $page['error'];
    elseif ($finalHost !== '' && !preg_match('/(^|\.)tweakers\.net$/', $finalHost) && !getenv('TWEAKERS_BASE'))
        $data['error'] = 'Tweakers liet een cookiemuur zien in plaats van de productpagina. Zie "Cookie wall" bovenin prijsalerts/api/_tw.php.';
    elseif ($page['status'] === 404) $data['error'] = 'Dit product bestaat niet (meer) in de Pricewatch.';
    elseif ($page['status'] !== 200) $data['error'] = "Tweakers antwoordde met status {$page['status']}.";
    else {
        $parsed = parse_product($page['body']);
        if ($parsed['low'] === null) $data['error'] = $parsed['name'] !== ''
            ? 'Geen prijzen gevonden: misschien is het product nergens leverbaar, of heeft Tweakers de pagina veranderd.'
            : 'De pagina kon niet gelezen worden: misschien heeft Tweakers de pagina veranderd.';
        $data += array_diff_key($parsed, ['how' => 1]);
    }

    // Keep the last good prices when this fetch failed, so the list still shows something.
    $old = read_json(cache_file($id));
    $data['hist_synced'] = (int)($old['hist_synced'] ?? 0);
    $was = isset($old['low']) ? (float)$old['low'] : null;   // the lowest price before this fetch
    if ($data['error'] !== '' && !empty($old['low'])) {
        $data = array_merge($old, ['error' => $data['error'], 'failed' => time()]);
    }
    write_json(cache_file($id), $data);

    // Only drops are reported (not the first price, not rises).
    if ($data['error'] === '' && $data['low'] !== null && $was !== null && $data['low'] < $was - 0.005) notify_drop($alert, $data, $was);

    if ($data['error'] === '' && $data['low'] !== null) {
        $h = read_json(history_file($id));
        $day = date('Y-m-d');
        $h[$day] = isset($h[$day]) ? min($h[$day], $data['low']) : $data['low'];
        ksort($h);
        write_json(history_file($id), array_slice($h, -KEEP_DAYS, null, true));
    }

    // Once a day, fill the history with Tweakers' own (also days before this product was on your list).
    $histLog = [];
    if ($data['error'] === '' && ($debug || $data['hist_synced'] < time() - HISTORY_EVERY)) {
        $theirs = tweakers_history($id, (string)(($parsed['url'] ?? '') !== '' ? (parse_product_ref($parsed['url'])[1] ?? '') : ($alert['slug'] ?? '')), $data['low'], $histLog);
        if ($theirs) {
            $h = read_json(history_file($id));
            foreach ($theirs as $d => $p) $h[$d] = isset($h[$d]) ? min($h[$d], $p) : $p;
            ksort($h);
            write_json(history_file($id), array_slice($h, -KEEP_DAYS, null, true));
        }
        $data['hist_synced'] = time();
        write_json(cache_file($id), $data);
    }

    // The first good fetch fills in the name and the full url when they were unknown.
    if ($parsed && $parsed['name'] !== '' && (($alert['name'] ?? '') === '' || ($alert['slug'] ?? '') === '')) {
        $slug = $parsed['url'] !== '' ? (parse_product_ref($parsed['url'])[1] ?? '') : '';
        with_alerts(function (array $list) use ($id, $parsed, $slug) {
            foreach ($list['items'] as &$a) if ((int)$a['id'] === $id) {
                if (($a['name'] ?? '') === '') $a['name'] = $parsed['name'];
                if (($a['slug'] ?? '') === '' && $slug !== '') $a['slug'] = $slug;
            }
            return $list;
        });
    }

    if ($debug) $data['debug'] = [
        'url' => $url, 'status' => $page['status'], 'final' => $page['final'], 'curl' => $page['error'],
        'bytes' => strlen($page['body']), 'cookie' => tweakers_cookie() !== '', 'how' => $parsed['how'] ?? [],
        'title' => preg_match('~<title[^>]*>(.*?)</title>~is', $page['body'], $m) ? trim(html_entity_decode($m[1])) : '',
        'history' => $histLog,
    ];
    return $data;
}

// ---------- Telegram: a message when a lowest price drops ----------
// Your own bot (made with @BotFather) sends you the messages. Its token and your chat are stored in telegram.json
// in the data folder; they are set up from the page (telegram.php) and never sent back to the browser.
// TELEGRAM_BASE exists only for local testing against a fake.

function telegram(): array { return read_json(data_dir() . '/telegram.json'); }
function save_telegram(?array $t): void {
    $f = data_dir() . '/telegram.json';
    if ($t === null) { @unlink($f); return; }
    write_json($f, $t);
    @chmod($f, 0600);
}

function tg_call(string $token, string $method, array $params = []): ?array {
    $base = getenv('TELEGRAM_BASE') ?: 'https://api.telegram.org';
    $ch = curl_init("$base/bot$token/$method");
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 10, CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => json_encode($params), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
    ]);
    $r = json_decode((string)curl_exec($ch), true);
    curl_close($ch);
    return is_array($r) ? $r : null;
}

function tg_send(string $html): bool {
    $t = telegram();
    if (empty($t['token']) || empty($t['chat'])) return false;
    $r = tg_call($t['token'], 'sendMessage', ['chat_id' => $t['chat'], 'text' => $html, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]);
    return (bool)($r['ok'] ?? false);
}

function eur(float $p): string { return '€ ' . number_format($p, 2, ',', '.'); }

// "📉 Sonos Arc Ultra Zwart: € 899,00 → € 849,00 (−€ 50,00) bij Coolblue", plus the target and a link.
function notify_drop(array $alert, array $data, float $was): void {
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $now = (float)$data['low'];
    $name = ($data['name'] ?? '') ?: (($alert['name'] ?? '') ?: 'Product ' . $alert['id']);
    $shop = $data['shops'][0]['shop'] ?? '';
    $msg = "📉 <b>{$e($name)}</b>\n" . eur($was) . ' → <b>' . eur($now) . '</b> (−' . eur($was - $now) . ')' . ($shop !== '' ? ' bij ' . $e($shop) : '');
    $target = $alert['target'] ?? null;
    if ($target !== null) $msg .= $now <= $target ? "\n✅ Onder je doelprijs van " . eur((float)$target) . '!' : "\nDoel " . eur((float)$target) . ', nog ' . eur($now - $target) . ' erboven';
    $url = ($data['url'] ?? '') ?: product_url((int)$alert['id'], (string)($alert['slug'] ?? ''));
    $msg .= "\n<a href=\"{$e($url)}\">Bekijk op Tweakers</a>";
    tg_send($msg);
}

// Tweakers' own price history, so the chart starts when the product came into the Pricewatch instead of when
// this page first looked. Where Tweakers publishes it is not documented, so known places are tried in turn and
// the data is recognised by its shape: lists of [time, price] pairs, or objects with a date and a price.
// When there are several series (e.g. lowest and average price), the one with the lowest prices is taken.
// Returns ['Y-m-d' => lowest price]; $log says what was tried (shown by product.php?debug=1).
function tweakers_history(int $id, string $slug, ?float $now, array &$log): array {
    $base = getenv('TWEAKERS_BASE') ?: 'https://tweakers.net';
    $urls = ["$base/ajax/price_chart/$id/nl/"];
    if ($slug !== '') $urls[] = "$base/pricewatch/$id/$slug/prijsverloop/";
    foreach ($urls as $url) {
        $page = fetch_page($url);
        $series = $page['status'] === 200 ? find_series(html_entity_decode($page['body'], ENT_QUOTES | ENT_HTML5, 'UTF-8')) : [];
        // Only believable series: at least 3 points, prices of the same order as today's lowest price.
        $series = array_filter($series, function ($days) use ($now) {
            if (count($days) < 3) return false;
            if ($now === null) return true;
            $avg = array_sum($days) / count($days);
            return $avg > $now * 0.2 && $avg < $now * 5;
        });
        $log[] = ['url' => $url, 'status' => $page['status'], 'bytes' => strlen($page['body']),
                  'series' => array_values(array_map(fn($d) => count($d) . ' punten, ' . array_key_first($d) . ' t/m ' . array_key_last($d), $series))];
        if (!$series) continue;
        usort($series, fn($a, $b) => (array_sum($a) / count($a)) <=> (array_sum($b) / count($b)));
        return $series[0];
    }
    return [];
}

// All [time, price] series in a text (JSON or HTML with JSON inside), each as ['Y-m-d' => lowest price that day].
function find_series(string $text): array {
    $out = [];
    $day = function (string $t): ?string {
        if (preg_match('/^\d{4}-\d{2}-\d{2}/', $t)) return substr($t, 0, 10);
        if (!ctype_digit($t)) return null;
        $ts = (int)$t > 1e11 ? intdiv((int)$t, 1000) : (int)$t;   // milliseconds or seconds
        return $ts > 946684800 && $ts < time() + 86400 ? date('Y-m-d', $ts) : null;   // after 2000, not in the future
    };
    $add = function (array $pairs) use (&$out, $day) {
        $days = [];
        foreach ($pairs as [$t, $p]) {
            $d = $day((string)$t);
            $p = parse_price($p);
            if ($d === null || $p === null) continue;
            $days[$d] = isset($days[$d]) ? min($days[$d], $p) : $p;
        }
        if ($days) { ksort($days); $out[] = $days; }
    };
    // [[1700000000000, 499.0], [1700086400000, 489.0], ...]  (times may be quoted dates)
    $pair = '\[\s*"?(\d{10,13}|\d{4}-\d{2}-\d{2}[^",\]]*)"?\s*,\s*"?(\d+(?:\.\d+)?)"?\s*\]';
    if (preg_match_all("/\[\s*$pair(?:\s*,\s*$pair)+\s*\]/", $text, $lists)) {
        foreach ($lists[0] as $list) {
            preg_match_all("/$pair/", $list, $m, PREG_SET_ORDER);
            $add(array_map(fn($x) => [$x[1], $x[2]], $m));
        }
    }
    // [{"x": 1700000000000, "y": 499}, ...] or {"date": "2024-01-01", "price": 499} ...
    $obj = '\{[^{}\[\]]*?"(?:x|t|date|datum|time|timestamp)"\s*:\s*"?([\d-]{8,13})[^"]*?"?\s*,[^{}\[\]]*?"(?:y|price|prijs|value|low|lowest|min)"\s*:\s*"?(\d+(?:\.\d+)?)"?[^{}\[\]]*\}';
    if (preg_match_all("/\[\s*$obj(?:\s*,\s*$obj)+\s*\]/", $text, $lists)) {
        foreach ($lists[0] as $list) {
            preg_match_all("/$obj/", $list, $m, PREG_SET_ORDER);
            $add(array_map(fn($x) => [$x[1], $x[2]], $m));
        }
    }
    return $out;
}

// An alert as the page shows it: your settings, the latest prices and the history.
function view(array $alert, ?array $data = null): array {
    $id = (int)$alert['id'];
    $data ??= read_json(cache_file($id));
    $history = [];
    foreach (read_json(history_file($id)) as $day => $p) $history[] = [$day, $p];
    return [
        'id'      => $id,
        'name'    => (string)(($data['name'] ?? '') ?: ($alert['name'] ?? '')),
        'url'     => (string)(($data['url'] ?? '') ?: product_url($id, (string)($alert['slug'] ?? ''))),
        'target'  => $alert['target'] ?? null,
        'added'   => (int)($alert['added'] ?? 0),
        'image'   => (string)($data['image'] ?? ''),
        'low'     => $data['low'] ?? null,
        'count'   => (int)($data['count'] ?? 0),
        'shops'   => $data['shops'] ?? [],
        'fetched' => (int)($data['fetched'] ?? 0),
        'error'   => (string)($data['error'] ?? ''),
        'stale'   => empty($data['fetched']) || $data['fetched'] < time() - FRESH_FOR,
        'history' => $history,
    ];
}
