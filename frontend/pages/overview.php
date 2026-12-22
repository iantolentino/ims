<?php
// Overview, Summary: the main figures, stock at every site, assets by category and status, and the most urgent jobs.
$value = fn(array $list, callable $amount) => array_sum(array_map(fn($r) => $amount($r['data']), $list));
$inService = array_filter($records['assets'], fn($r) => !in_array($r['data']['status'], NO_REMINDERS, true));
$figures = [
    ['Units in stock', number_format($value($records['supplies'], fn($d) => (int)$d['quantity'])), 'supplies'],
    ['Stock value', money(round($value($records['supplies'], fn($d) => (int)$d['quantity'] * (float)$d['unit_cost']))), 'supplies'],
    ['Assets', number_format(count($records['assets'])), 'assets'],
    ['Asset value', money(round($value($inService, fn($d) => (float)$d['purchase_cost']))), 'assets'],
    ['Licenses', number_format(count($records['licenses'])), 'licenses'],
];
$sites = $items = $grid = [];
foreach ($records['supplies'] as $r) {
    $d = $r['data'];
    $sites[$d['location']] = true;
    $items[$d['sku']][$d['location']] = $r;
}
uksort($sites, strnatcasecmp(...));
$sites = array_map(strval(...), array_keys($sites));
const ITEMS_SHOWN = 12;
$filled = fn(array $bySite) => min(array_map(fn($r) => $r['data']['reorder'] === '' ? INF : (int)$r['data']['quantity'] / max(1, (int)$r['data']['reorder']), $bySite));
uasort($items, fn($a, $b) => $filled($a) <=> $filled($b));
foreach ($records['assets'] as $r) $grid[$r['data']['category']][$r['data']['status']] = ($grid[$r['data']['category']][$r['data']['status']] ?? 0) + 1;
ksort($grid);
$most = $grid ? max(array_map(max(...), $grid)) : 1;
?>
<h1 class="sr">Overview</h1>
<?= overviewTabs('overview', $todoCount) ?>
<section class="strip" aria-label="Totals"><?php foreach ($figures as [$label, $figure, $to]): ?><a href="index.php?page=<?= $to ?>"><small><?= $label ?></small><strong><?= $figure ?></strong></a><?php endforeach; ?></section>
<div class="board">
  <div>
    <section class="panel">
      <div class="panelhead"><h2>To do first</h2><a href="index.php?page=todo">See all</a></div>
      <?php if (!$jobs): ?><div class="empty"><strong>Nothing to do</strong></div><?php endif; ?>
      <?php foreach (array_slice($jobs, 0, 6) as $job): $type = JOB_GROUPS[$job['group']][2]; ?>
        <div class="alert"><?= itemCell($job['kind'], $job['record']) ?><small><?= esc($job['why']) ?></small><a class="button secondary small" href="index.php?page=todo&amp;job=<?= $job['key'] ?>"><?= $type ? ACTIVITY[$job['kind']][$type]['label'] : 'Check' ?></a></div>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <div class="panelhead"><h2>Assets by category and status</h2><a href="index.php?page=assets">All assets</a></div>
      <?php if ($grid): ?>
      <div class="tablebox"><table class="matrix heat"><thead><tr><th>Category</th><?php foreach (STATUSES as $status): ?><th><?= $status ?></th><?php endforeach; ?></tr></thead><tbody>
        <?php foreach ($grid as $category => $counts): $name = (string)$category === '' ? 'No category' : (string)$category; ?>
          <tr><th scope="row"><?= esc($name) ?></th><?php foreach (STATUSES as $status): $n = $counts[$status] ?? 0; ?><td><?php if ($n): ?><a class="heatcell<?= $n / $most > .55 ? ' deep' : '' ?>" style="--h:<?= round(12 + $n / $most * 88) ?>%" href="index.php?<?= esc(http_build_query(['page' => 'assets', 'category' => (string)$category === '' ? NOT_SET : $category, 'status' => $status])) ?>" aria-label="<?= esc("$n in $name, $status") ?>"><?= $n ?></a><?php else: ?><span class="muted">0</span><?php endif; ?></td><?php endforeach; ?></tr>
        <?php endforeach; ?>
      </tbody></table></div>
      <?php else: ?><div class="empty"><strong>No assets yet</strong><a class="button secondary" href="index.php?page=assets&amp;new=1"><?= icon('add') ?>Add asset</a></div><?php endif; ?>
    </section>
  </div>
  <section class="panel">
    <div class="panelhead"><div><h2>Stock by site</h2><small>Lowest first. The line marks the reorder level.</small></div><a href="index.php?page=supplies">All supplies</a></div>
    <?php if ($items): ?>
    <div class="tablebox"><table class="matrix"><thead><tr><th>Item</th><?php foreach ($sites as $site): ?><th><?= esc($site) ?></th><?php endforeach; ?><th class="num">Total</th></tr></thead><tbody>
      <?php foreach (array_slice($items, 0, ITEMS_SHOWN, true) as $bySite): $first = reset($bySite); ?>
        <tr><th scope="row"><?= esc($first['data']['name']) ?></th>
          <?php foreach ($sites as $site): $r = $bySite[$site] ?? null; ?>
            <td><?php if ($r): $d = $r['data']; ?><a class="cell <?= stockTone($d) ?>" href="index.php?page=supplies&amp;view=<?= $r['id'] ?>&amp;do=Receive" title="Receive stock" aria-label="<?= esc("{$d['name']} at $site: {$d['quantity']} on hand, " . statusOf('supplies', $d)) ?>. Receive stock"><strong><?= number_format((int)$d['quantity']) ?></strong><?= stockBar($d) ?></a><?php else: ?><span class="muted">—</span><?php endif; ?></td>
          <?php endforeach; ?>
          <td class="num"><strong><?= number_format(array_sum(array_map(fn($r) => (int)$r['data']['quantity'], $bySite))) ?></strong></td></tr>
      <?php endforeach; ?>
    </tbody></table></div>
    <?php if (count($items) > ITEMS_SHOWN): ?><p class="muted pad">Showing <?= ITEMS_SHOWN ?> of <?= count($items) ?> items.</p><?php endif; ?>
    <?php else: ?><div class="empty"><strong>No supplies yet</strong><a class="button secondary" href="index.php?page=supplies&amp;new=1"><?= icon('add') ?>Add supply</a></div><?php endif; ?>
  </section>
</div>
