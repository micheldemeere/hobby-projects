<?php
// Shared code for the Prijsalerts API scripts (auth.php, list.php, product.php, save.php, telegram.php, refresh.php).
// Loaded with require; requesting this file directly does nothing.
//
// What it does
// - Anyone can make an account on the page. Each account has its own alerts (a Tweakers Pricewatch product plus
//   an own target price), its own order and its own Telegram chat.
// - For each product the public Pricewatch page is fetched and read: name, image and the shops with their prices.
//   Prices and price history are shared by all accounts: a product is fetched once, however many people follow it.
//
// Where data lives
// - In a folder `prijsalerts-data` in the folder ABOVE the website root (not reachable over the web),
//   or in the folder named by the environment variable PRIJSALERTS_DATA. PHP must be able to write there.
//   users.json (accounts, password hashes), sessions.json, users/<id>/alerts.json, products/, history/, telegram.json.
//
// Security
// - Every script except auth.php needs a logged-in account. Passwords are stored with password_hash; a login gives
//   a random token in an HttpOnly cookie, of which only the SHA-256 is stored.
// - Only Tweakers Pricewatch pages can be fetched, built from a product number: no arbitrary URLs, and only products
//   on the logged-in account's list. Requests must come from this site, with per-IP rate limits.
// - Changes need a POST with a custom header, which a different site cannot send.
// - Limits: MAX_USERS accounts, SIGNUPS_PER_IP new accounts per IP per day, MAX_ALERTS products per account.
// - Forgot a password? Remove that account from users.json; its list stays in users/<id>/ (delete that too if wanted).
//
// Cookie wall
// - Tweakers may show its privacy/cookie page instead of the product page to a server.
//   Then copy the cookies of a browser that is not logged in to tweakers.net (developer tools, Console:
//   copy(document.cookie)) into a file `tweakers.cookie` in the folder ABOVE the website root, or into the
//   environment variable TWEAKERS_COOKIE.
// - TWEAKERS_BASE and TELEGRAM_BASE exist only for local testing against fakes.

declare(strict_types=1);

const RATE_LIMIT = 300;            // requests per IP per 10 minutes, across all scripts
const MAX_ALERTS = 200;            // products per account
const MAX_USERS = 100;
const SIGNUPS_PER_IP = 3;          // new accounts per IP per day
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

function start_api(string $method = 'GET', bool $auth = true): void {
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
    if ($method === 'POST' && ($_SERVER['HTTP_X_PRIJSALERTS'] ?? '') !== '1') fail(403, 'Niet toegestaan.');

    if (ip_count('rl', 600) > RATE_LIMIT) fail(429, 'Even rustig aan: probeer het over een paar minuten opnieuw.');
    if ($auth && current_user() === null) fail(401, 'Log eerst in.');
}

// Counter per IP per time window; $add = 0 only reads.
function ip_count(string $kind, int $window, int $add = 1): int {
    $f = data_dir('tmp') . "/$kind-" . hash('sha256', $_SERVER['REMOTE_ADDR'] ?? '') . '-' . intdiv(time(), $window);
    $n = (int)@file_get_contents($f) + $add;
    if ($add) @file_put_contents($f, (string)$n, LOCK_EX);
    return $n;
}

function json_input(int $max = 200000): array {
    $in = json_decode((string)file_get_contents('php://input', false, null, 0, $max), true);
    if (!is_array($in)) fail(400, 'Ongeldige aanvraag.');
    return $in;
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

function write_json(string $file, array $value, bool $private = false): void {
    $tmp = $file . '.' . bin2hex(random_bytes(4));
    if (@file_put_contents($tmp, json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) === false || !@rename($tmp, $file)) {
        @unlink($tmp);
        fail(503, 'De server kan niet opslaan in de datamap.');
    }
    if ($private) @chmod($file, 0600);
}

// Run $fn with the contents of a JSON file, under a lock; whatever $fn returns (not null) is saved.
function locked(string $file, array $default, callable $fn, bool $private = false): array {
    $lock = fopen($file . '.lock', 'c');
    flock($lock, LOCK_EX);
    try {
        $cur = read_json($file, $default);
        $new = $fn($cur);
        if ($new !== null) write_json($file, $new, $private);
        return $new ?? $cur;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

// ---------- Accounts and sessions ----------
// users.json: {"users": [{"id", "name", "hash", "v", "admin", "created", "tg_chat", "tg_name", "tg_code", "tg_until"}]}
// "v" goes up when the password changes, which ends that account's other sessions.

const SESSION_COOKIE = 'prijsalerts_sessie';
const SESSION_SHORT = 12 * 3600;          // without "ingelogd blijven"
const SESSION_LONG = 90 * 86400;          // with "ingelogd blijven"
const LOGIN_TRIES = 5;                    // failed logins per IP per 15 minutes

function users_file(): string { return data_dir() . '/users.json'; }
function users(): array { return read_json(users_file(), ['users' => []])['users'] ?? []; }
function with_users(callable $fn): array {
    return locked(users_file(), ['users' => []], function (array $d) use ($fn) {
        $new = $fn($d['users'] ?? []);
        return $new === null ? null : ['users' => array_values($new)];
    }, true)['users'];
}
function user_by_id(int $uid): ?array {
    foreach (users() as $u) if ((int)$u['id'] === $uid) return $u;
    return null;
}
function user_by_name(string $name): ?array {
    foreach (users() as $u) if (mb_strtolower($u['name']) === mb_strtolower(trim($name))) return $u;
    return null;
}
// Changes fields of one account.
function update_user(int $uid, array $fields): void {
    with_users(function (array $us) use ($uid, $fields) {
        foreach ($us as &$u) if ((int)$u['id'] === $uid) $u = array_merge($u, $fields);
        return $us;
    });
}

function sessions(): array {
    $now = time();
    return array_filter(read_json(data_dir() . '/sessions.json'), fn($s) => ($s['until'] ?? 0) > $now);
}

// The logged-in account, or null.
function current_user(): ?array {
    static $cache = false;
    if ($cache !== false) return $cache;
    $token = (string)($_COOKIE[SESSION_COOKIE] ?? '');
    $s = $token !== '' ? (sessions()[hash('sha256', $token)] ?? null) : null;
    $u = $s ? user_by_id((int)$s['uid']) : null;
    return $cache = ($u && (int)($u['v'] ?? 0) === (int)($s['v'] ?? -1)) ? $u : null;
}
function uid(): int { return (int)(current_user()['id'] ?? 0); }

function set_session_cookie(string $value, int $until): void {
    setcookie(SESSION_COOKIE, $value, [
        'expires' => $until, 'path' => dirname($_SERVER['SCRIPT_NAME'] ?? '/prijsalerts/api/', 2) . '/',
        'secure' => ($_SERVER['HTTPS'] ?? '') !== '' && ($_SERVER['HTTPS'] ?? '') !== 'off',
        'httponly' => true, 'samesite' => 'Strict',
    ]);
}

function start_session(array $user, bool $remember): void {
    $token = bin2hex(random_bytes(32));
    $until = time() + ($remember ? SESSION_LONG : SESSION_SHORT);
    locked(data_dir() . '/sessions.json', [], function (array $all) use ($token, $until, $user) {
        $now = time();
        $all = array_filter($all, fn($s) => ($s['until'] ?? 0) > $now);
        $all[hash('sha256', $token)] = ['uid' => (int)$user['id'], 'until' => $until, 'v' => (int)($user['v'] ?? 0)];
        return $all;
    }, true);
    set_session_cookie($token, $remember ? $until : 0);
}

function end_session(): void {
    $token = (string)($_COOKIE[SESSION_COOKIE] ?? '');
    if ($token !== '') locked(data_dir() . '/sessions.json', [], function (array $all) use ($token) {
        unset($all[hash('sha256', $token)]);
        return $all;
    }, true);
    set_session_cookie('', time() - 3600);
}

// ---------- Lists ----------
// users/<id>/alerts.json: {"items": [{"id", "slug", "name", "target", "added"}]} in the account's own order.

function alerts_file(int $uid): string { return data_dir("users/$uid") . '/alerts.json'; }
function with_alerts(int $uid, callable $fn): array {
    return locked(alerts_file($uid), ['items' => []], $fn);
}
function alerts(int $uid): array {
    return read_json(alerts_file($uid), ['items' => []])['items'] ?? [];
}
function find_alert(int $uid, int $id): ?array {
    foreach (alerts($uid) as $a) if ((int)$a['id'] === $id) return $a;
    return null;
}
// Every account's list: [uid => items].
function all_alerts(): array {
    $out = [];
    foreach (users() as $u) $out[(int)$u['id']] = alerts((int)$u['id']);
    return $out;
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
function fetch_page(string $url, bool $ajax = false): array {
    $gate = data_dir('tmp') . '/last-fetch';
    $fp = fopen($gate, 'c+');
    flock($fp, LOCK_EX);
    $last = (float)stream_get_contents($fp);
    $wait = $last + 1.2 - microtime(true);
    if ($wait > 0) usleep((int)($wait * 1e6));

    $headers = $ajax ? ['Accept: application/json, text/javascript, */*; q=0.01', 'X-Requested-With: XMLHttpRequest', 'Referer: https://tweakers.net/zoeken/'] : [];
    $headers = array_merge($headers, [
        ...($ajax ? [] : ['Accept: text/html,application/xhtml+xml']),
        'Accept-Language: nl-NL,nl;q=0.9,en;q=0.6',
    ]);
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
    $alert['slug'] = (string)($alert['slug'] ?? '');
    $url = product_url($id, $alert['slug']);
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
    $followers = [];   // [uid => that account's alert for this product]
    foreach (all_alerts() as $uid => $items) foreach ($items as $a) if ((int)$a['id'] === $id) $followers[$uid] = $a;
    if ($data['error'] === '' && $data['low'] !== null && $was !== null && $data['low'] < $was - 0.005)
        foreach ($followers as $uid => $a) notify_drop($uid, $a, $data, $was);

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
    $slug = $parsed && $parsed['url'] !== '' ? (parse_product_ref($parsed['url'])[1] ?? '') : '';
    if ($parsed && $parsed['name'] !== '') foreach ($followers as $uid => $a) {
        if (($a['name'] ?? '') !== '' && (($a['slug'] ?? '') !== '' || $slug === '')) continue;
        with_alerts($uid, function (array $list) use ($id, $parsed, $slug) {
            foreach ($list['items'] as &$x) if ((int)$x['id'] === $id) {
                if (($x['name'] ?? '') === '') $x['name'] = $parsed['name'];
                if (($x['slug'] ?? '') === '' && $slug !== '') $x['slug'] = $slug;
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
// One bot for the whole site, set up once by the owner (the first account) with a token from @BotFather;
// stored in telegram.json, never sent back to the browser. Every account links its own chat: the page gives a
// link t.me/<bot>?start=<code>, the bot receives "/start <code>", and tg_poll() matches the code to the account.

function telegram(): array { return read_json(data_dir() . '/telegram.json'); }
function save_telegram(?array $t): void {
    $f = data_dir() . '/telegram.json';
    if ($t === null) { @unlink($f); return; }
    write_json($f, $t, true);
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

function tg_send(int $chat, string $html): bool {
    $t = telegram();
    if (empty($t['token']) || !$chat) return false;
    $r = tg_call($t['token'], 'sendMessage', ['chat_id' => $chat, 'text' => $html, 'parse_mode' => 'HTML', 'link_preview_options' => ['is_disabled' => true]]);
    return (bool)($r['ok'] ?? false);
}

// Reads new messages to the bot and links accounts whose code came in with /start. Returns the uids linked now.
function tg_poll(): array {
    $t = telegram();
    if (empty($t['token'])) return [];
    $u = tg_call($t['token'], 'getUpdates', ['offset' => (int)($t['offset'] ?? 0), 'allowed_updates' => ['message'], 'timeout' => 0]);
    if (!($u['ok'] ?? false)) return [];
    $linked = [];
    $last = (int)($t['offset'] ?? 0) - 1;
    foreach ($u['result'] ?? [] as $up) {
        $last = max($last, (int)$up['update_id']);
        $m = $up['message'] ?? null;
        if (!$m || ($m['chat']['type'] ?? '') !== 'private') continue;
        if (!preg_match('~^/start\s+([a-f0-9]{16})$~', trim((string)($m['text'] ?? '')), $c)) continue;
        $chat = (int)$m['chat']['id'];
        $name = trim(($m['chat']['first_name'] ?? '') . ' ' . ($m['chat']['last_name'] ?? ''));
        with_users(function (array $us) use ($c, $chat, $name, &$linked) {
            foreach ($us as &$x) if (($x['tg_code'] ?? '') === $c[1] && ($x['tg_until'] ?? 0) > time()) {
                $x['tg_chat'] = $chat; $x['tg_name'] = $name; unset($x['tg_code'], $x['tg_until']);
                $linked[] = (int)$x['id'];
            }
            return $us;
        });
    }
    if ($last >= (int)($t['offset'] ?? 0)) { $t['offset'] = $last + 1; save_telegram($t); }
    foreach ($linked as $uid) tg_send((int)user_by_id($uid)['tg_chat'], "👋 Prijsalerts is gekoppeld. Je krijgt hier een bericht als de laagste prijs van een van je producten daalt.");
    return $linked;
}

function eur(float $p): string { return '€ ' . number_format($p, 2, ',', '.'); }

// "📉 Sonos Arc Ultra Zwart: € 899,00 → € 849,00 (−€ 50,00) bij Coolblue", plus the account's target and a link.
function notify_drop(int $uid, array $alert, array $data, float $was): void {
    $chat = (int)(user_by_id($uid)['tg_chat'] ?? 0);
    if (!$chat) return;
    $e = fn($s) => htmlspecialchars((string)$s, ENT_QUOTES, 'UTF-8');
    $now = (float)$data['low'];
    $name = ($data['name'] ?? '') ?: (($alert['name'] ?? '') ?: 'Product ' . $alert['id']);
    $shop = $data['shops'][0]['shop'] ?? '';
    $msg = "📉 <b>{$e($name)}</b>\n" . eur($was) . ' → <b>' . eur($now) . '</b> (−' . eur($was - $now) . ')' . ($shop !== '' ? ' bij ' . $e($shop) : '');
    $target = $alert['target'] ?? null;
    if ($target !== null) $msg .= $now <= $target ? "\n✅ Onder je doelprijs van " . eur((float)$target) . '!' : "\nDoel " . eur((float)$target) . ', nog ' . eur($now - $target) . ' erboven';
    $url = ($data['url'] ?? '') ?: product_url((int)$alert['id'], (string)($alert['slug'] ?? ''));
    $msg .= "\n<a href=\"{$e($url)}\">Bekijk op Tweakers</a>";
    tg_send($chat, $msg);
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
