<?php
// Change your own list. POST JSON with the header "X-Prijsalerts: 1" (another site cannot send that header):
//   {"action":"add", "items":[{"ref":"https://tweakers.net/pricewatch/1234567/naam.html", "target":199, "name":"..."}]}
//   {"action":"target", "id":1234567, "target":179.5}     (target null removes it)
//   {"action":"remove", "id":1234567}
//   {"action":"extra_add", "id":1234567, "url":"https://…"}  /  {"action":"extra_remove", "id":…, "url":…}  (own shop links)
//   {"action":"order", "ids":[1234567, 7654321, ...]}       (your own order, from dragging)
// Answers with the whole list, as list.php does.
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api('POST');
$in = json_input();

function target_of(mixed $v): ?float {
    if ($v === null || $v === '') return null;
    $p = parse_price($v);
    return $p !== null && $p < 1e6 ? round($p, 2) : null;
}

$report = ['added' => 0, 'known' => 0, 'invalid' => 0];
$list = with_alerts(uid(), function (array $list) use ($in, &$report) {
    $items = $list['items'] ?? [];
    $idx = [];
    foreach ($items as $i => $a) $idx[(int)$a['id']] = $i;

    switch ($in['action'] ?? '') {
        case 'add':
            foreach (array_slice((array)($in['items'] ?? []), 0, MAX_ALERTS) as $it) {
                $ref = is_array($it) ? parse_product_ref((string)($it['ref'] ?? '')) : null;
                if (!$ref) { $report['invalid']++; continue; }
                [$id, $slug] = $ref;
                $target = target_of($it['target'] ?? null);
                $name = mb_substr(trim((string)($it['name'] ?? '')), 0, 200);
                if (isset($idx[$id])) {
                    $report['known']++;
                    $a = &$items[$idx[$id]];
                    if ($target !== null) $a['target'] = $target;
                    if (($a['slug'] ?? '') === '' && $slug !== '') $a['slug'] = $slug;
                    if (($a['name'] ?? '') === '' && $name !== '') $a['name'] = $name;
                    unset($a);
                    continue;
                }
                if (count($items) >= MAX_ALERTS) fail(400, 'Je lijst is vol (' . MAX_ALERTS . ' producten).');
                $items[] = ['id' => $id, 'slug' => $slug, 'name' => $name, 'target' => $target, 'added' => time()];
                $idx[$id] = count($items) - 1;
                $report['added']++;
            }
            break;
        case 'target':
            $id = (int)($in['id'] ?? 0);
            if (!isset($idx[$id])) fail(404, 'Dit product staat niet in je lijst.');
            $items[$idx[$id]]['target'] = target_of($in['target'] ?? null);
            break;
        case 'remove':
            $id = (int)($in['id'] ?? 0);
            if (!isset($idx[$id])) fail(404, 'Dit product staat niet in je lijst.');
            array_splice($items, $idx[$id], 1);
            break;
        case 'order':
            // {"action":"order", "ids":[...]}: those first, in that order; anything not named keeps its place after them.
            $first = [];
            foreach ((array)($in['ids'] ?? []) as $id) if (isset($idx[(int)$id]) && !isset($first[(int)$id])) $first[(int)$id] = $items[$idx[(int)$id]];
            $items = array_merge(array_values($first), array_values(array_filter($items, fn($a) => !isset($first[(int)$a['id']]))));
            break;
        case 'extra_add':
            // {"action":"extra_add", "id":1234567, "url":"https://shop.example/product"}: a shop outside Tweakers
            $id = (int)($in['id'] ?? 0);
            if (!isset($idx[$id])) fail(404, 'Dit product staat niet in je lijst.');
            $url = clean_shop_url((string)($in['url'] ?? ''));
            if ($url === null) fail(400, 'Dat is geen bruikbare link naar een webwinkel. Plak het adres van de productpagina, bijv. https://nl.nothing.tech/products/…');
            $ex = $items[$idx[$id]]['extra'] ?? [];
            if (in_array($url, $ex, true)) fail(409, 'Deze link staat al bij dit product.');
            if (count($ex) >= MAX_EXTRA) fail(400, 'Je kunt maximaal ' . MAX_EXTRA . ' eigen winkels per product toevoegen.');
            if (!public_ips((string)parse_url($url, PHP_URL_HOST))) fail(400, 'Dit adres is niet bereikbaar of niet toegestaan.');
            $items[$idx[$id]]['extra'] = [...$ex, $url];
            $GLOBALS['fresh_extra'] = $url;
            break;
        case 'extra_remove':
            $id = (int)($in['id'] ?? 0);
            if (!isset($idx[$id])) fail(404, 'Dit product staat niet in je lijst.');
            $items[$idx[$id]]['extra'] = array_values(array_filter($items[$idx[$id]]['extra'] ?? [], fn($u) => $u !== (string)($in['url'] ?? '')));
            break;
        default:
            fail(400, 'Onbekende actie.');
    }
    $list['items'] = $items;
    return $list;
});

// A new shop link is fetched right away, so its price shows at once.
if (!empty($GLOBALS['fresh_extra']) && (read_json(extra_file($GLOBALS['fresh_extra']))['fetched'] ?? 0) < time() - FRESH_FOR) refresh_extra($GLOBALS['fresh_extra']);

echo json_encode(['items' => array_map(fn($a) => view($a), $list['items']), 'report' => $report], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
