<?php
// Change your list. POST JSON with the header "X-Prijsalerts: 1" (another site cannot send that header):
//   {"action":"add", "items":[{"ref":"https://tweakers.net/pricewatch/1234567/naam.html", "target":199, "name":"..."}]}
//   {"action":"target", "id":1234567, "target":179.5}     (target null removes it)
//   {"action":"remove", "id":1234567}
//   {"action":"order", "ids":[1234567, 7654321, ...]}       (your own order, from dragging)
// Answers with the whole list, as list.php does.
declare(strict_types=1);
require __DIR__ . '/_tw.php';
start_api('POST');
if (($_SERVER['HTTP_X_PRIJSALERTS'] ?? '') !== '1') fail(403, 'Niet toegestaan.');

$in = json_decode((string)file_get_contents('php://input', false, null, 0, 200000), true);
if (!is_array($in)) fail(400, 'Ongeldige aanvraag.');

function target_of(mixed $v): ?float {
    if ($v === null || $v === '') return null;
    $p = parse_price($v);
    return $p !== null && $p < 1e6 ? round($p, 2) : null;
}

$report = ['added' => 0, 'known' => 0, 'invalid' => 0];
$list = with_alerts(function (array $list) use ($in, &$report) {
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
        default:
            fail(400, 'Onbekende actie.');
    }
    $list['items'] = $items;
    return $list;
});

echo json_encode(['items' => array_map(fn($a) => view($a), $list['items']), 'report' => $report], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
