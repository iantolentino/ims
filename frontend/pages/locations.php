<?php
// Overview, Locations: every site and its rooms, or what is inside one room.
$site = $text('site');
$room = $text('room');
$blank = fn(string $name, string $label): string => $name === '' || $name === NOT_SET ? $label : $name;
$link = fn(string $site, string $room = ''): string => 'index.php?' . esc(http_build_query(array_filter(['tab' => 'locations', 'site' => $site, 'room' => $room], fn($v) => $v !== '')));
$places = [];
$key = fn(string $name): string => $name === '' ? NOT_SET : $name; // a room can be called 0
foreach ($records['assets'] as $r) $places[$key($r['data']['site'])]['rooms'][$key($r['data']['room'])][] = $r;
foreach ($records['supplies'] as $r) $places[$r['data']['location']]['supplies'][] = $r;
uksort($places, fn($a, $b) => [$a === NOT_SET, 0] <=> [$b === NOT_SET, 0] ?: strnatcasecmp($a, $b));
if ($site !== '') $places = array_intersect_key($places, [$site => true]);
$here = $places[$site]['rooms'][$room] ?? null;
$siteName = $blank($site, 'No site');
$roomName = $blank($room, 'No room');
?>
<?= overviewTabs('locations', $todoCount) ?>
<?php if ($site !== ''): ?><nav class="crumbs" aria-label="Location"><a href="<?= $link('') ?>">All locations</a><?= icon('next') ?><?php if ($room !== ''): ?><a href="<?= $link($site) ?>"><?= esc($siteName) ?></a><?= icon('next') ?><span><?= esc($roomName) ?></span><?php else: ?><span><?= esc($siteName) ?></span><?php endif; ?></nav><?php endif; ?>
<?php if ($room !== '' && $here): $toAudit = array_filter($here, fn($r) => activityFits('assets', 'Audit', $r['data'])); ?>
  <header class="pagehead"><div><h1><?= esc($roomName) ?></h1><small><?= esc($siteName) ?></small></div>
    <?php if ($toAudit): ?><form method="post" data-confirm="Record an audit for <?= counted(count($toAudit), 'asset', 'assets') ?> in <?= esc($roomName) ?>? Do this after seeing them all." data-confirm-button="Record audit">
      <?= csrfField() . onceField() ?><input type="hidden" name="kind" value="assets"><input type="hidden" name="action" value="bulk"><input type="hidden" name="event_type" value="Audit"><input type="hidden" name="ids" value="<?= implode(',', array_column($toAudit, 'id')) ?>"><input type="hidden" name="in_site" value="<?= esc($site === NOT_SET ? '' : $site) ?>"><input type="hidden" name="in_room" value="<?= esc($room === NOT_SET ? '' : $room) ?>"><input type="hidden" name="detail" value="Seen in <?= esc($roomName) ?>">
      <button class="button primary"><?= icon('audit') ?>Record audit for this room</button></form><?php endif; ?>
  </header>
  <section class="panel"><div class="panelhead"><h2><?= counted(count($here), 'asset', 'assets') ?></h2></div><?= recordTable('assets', $here, ['name', 'status', 'employee', 'audit']) ?></section>
<?php else: ?>
  <header class="pagehead"><h1><?= esc($site === '' ? 'All locations' : $siteName) ?></h1></header>
  <?php if (!$places): ?><section class="panel"><div class="empty"><strong>Nothing here yet</strong><span>Sites appear when an asset or supply is added to them.</span></div></section><?php endif; ?>
  <?php foreach ($places as $name => $place):
      $name = (string)$name;
      $supplies = $place['supplies'] ?? [];
      $rooms = $place['rooms'] ?? [];
      uksort($rooms, fn($a, $b) => [$a === NOT_SET, 0] <=> [$b === NOT_SET, 0] ?: strnatcasecmp((string)$a, (string)$b));
      $units = array_sum(array_map(fn($r) => (int)$r['data']['quantity'], $supplies));
      $worth = array_sum(array_map(fn($r) => (int)$r['data']['quantity'] * (float)$r['data']['unit_cost'], $supplies));
      $low = count(array_filter($supplies, fn($r) => isLow($r['data']))); ?>
    <section class="site">
      <header><h2><?= icon('pin') ?><a href="<?= $link($name) ?>"><?= esc($blank($name, 'No site')) ?></a></h2><span><?= counted(array_sum(array_map(count(...), $rooms)), 'asset', 'assets') ?> · <?= number_format($units) ?> units in stock · <?= money(round($worth)) ?> stock value</span></header>
      <div>
        <?php if ($supplies): ?><a class="room" href="index.php?<?= esc(http_build_query(['page' => 'supplies', 'location' => $name])) ?>"><strong>Supplies</strong><small><?= counted(count($supplies), 'item', 'items') ?></small><span class="things"><span><?= icon('supplies') ?><?= number_format($units) ?></span></span><span class="flags"><?= $low ? "<span class=\"badge warn\">$low low stock</span>" : '<span class="badge good">Stock is fine</span>' ?></span></a><?php endif; ?>
        <?php foreach ($rooms as $roomKey => $list):
            $due = count(array_filter($list, auditDue(...)));
            $things = array_count_values(array_map(fn($r) => recordIcon('assets', $r['data']), $list)); ?>
          <a class="room" href="<?= $link($name, (string)$roomKey) ?>"><strong><?= esc($blank((string)$roomKey, 'No room')) ?></strong><small><?= counted(count($list), 'asset', 'assets') ?></small><span class="things"><?php foreach ($things as $picture => $n): ?><span><?= icon($picture) ?><?= $n ?></span><?php endforeach; ?></span><span class="flags"><?= $due ? '<span class="badge warn">' . counted($due, 'audit', 'audits') . ' due</span>' : '<span class="badge good">Up to date</span>' ?></span></a>
        <?php endforeach; ?>
      </div>
    </section>
  <?php endforeach; ?>
<?php endif; ?>
