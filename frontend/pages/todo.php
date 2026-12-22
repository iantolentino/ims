<?php
// To do: groups of jobs, the jobs in one group, and a form that finishes the chosen job.
$group = isset(JOB_GROUPS[$text('group')]) ? $text('group') : '';
$list = array_values(array_filter($jobs, fn($job) => $group === '' || $job['group'] === $group));
$job = array_values(array_filter($list, fn($job) => $job['key'] === $text('job')))[0] ?? $list[0] ?? null;
$link = fn(string $group, string $job = ''): string => 'index.php?' . esc(http_build_query(array_filter(['page' => 'todo', 'group' => $group, 'job' => $job])));
$q = $db->prepare("SELECT COUNT(*) FROM events WHERE account_id=? AND created_at>=? AND event_type NOT IN ('Record','Deleted','Restored')");
$q->execute([$user['id'], (new DateTimeImmutable(today(), new DateTimeZone('Asia/Manila')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s')]);
$done = (int)$q->fetchColumn();
$perGroup = array_count_values(array_column($jobs, 'group'));
?>
<h1 class="sr">To do</h1>
<?= overviewTabs('todo', $todoCount) ?>
<div class="three">
  <nav class="groups" aria-label="Job groups">
    <a href="<?= $link('') ?>"<?= $group === '' ? ' aria-current="true"' : '' ?>><?= icon('list') ?><span>All jobs</span><b><?= count($jobs) ?></b></a>
    <?php foreach (JOB_GROUPS as $key => [$label, $picture]): ?><a href="<?= $link($key) ?>"<?= $group === $key ? ' aria-current="true"' : '' ?>><?= icon($picture) ?><span><?= $label ?></span><b><?= $perGroup[$key] ?? 0 ?></b></a><?php endforeach; ?>
    <div class="done"><small>Recorded by you today</small><strong><?= $done ?></strong></div>
  </nav>
  <section class="lines" aria-label="Jobs">
    <?php foreach ($list as $item): $r = $item['record']; ?>
      <a class="line" data-group="<?= $item['group'] ?>" href="<?= $link($group, $item['key']) ?>"<?= $item === $job ? ' aria-current="true"' : '' ?>><span class="thumb"><?= icon(recordIcon($item['kind'], $r['data'])) ?></span><span><strong><?= esc($r['data']['name']) ?></strong><small><?= esc($item['why'] . (placeOf($item['kind'], $r['data']) !== '' ? ' · ' . placeOf($item['kind'], $r['data']) : '')) ?></small></span><?= badge(statusOf($item['kind'], $r['data'])) ?></a>
    <?php endforeach; ?>
    <?php if (!$list): ?><div class="empty"><strong>All done</strong><span>Nothing is waiting here.</span></div><?php endif; ?>
  </section>
  <section class="pane" aria-label="Chosen job">
    <?php if ($job): [$k, $r] = [$job['kind'], $job['record']]; $d = $r['data']; $type = JOB_GROUPS[$job['group']][2]; $typed = $error !== '' && (int)$posted('id') === (int)$r['id'] ? $_POST : []; ?>
      <header class="panehead"><div><small class="mono"><?= esc(tagOf($k, $d)) ?></small><h2><?= esc($d['name']) ?></h2></div><a class="button secondary" href="index.php?page=<?= $k ?>&amp;view=<?= $r['id'] ?>">Open record</a></header>
      <div class="job">
        <p class="why"><?= icon('warn') ?><?= esc($job['why']) ?></p>
        <?php if ($type): $rule = ACTIVITY[$k][$type]; ?>
          <form method="post" action="<?= $link($group, $job['key']) ?>" class="stack">
            <?= csrfField() . onceField() ?><input type="hidden" name="kind" value="<?= $k ?>"><input type="hidden" name="id" value="<?= $r['id'] ?>"><input type="hidden" name="stamp" value="<?= esc($r['version']) ?>"><input type="hidden" name="action" value="event"><input type="hidden" name="event_type" value="<?= $type ?>">
            <?php if ($type === 'Receive'): ?><label class="field"><span>Quantity received</span><input name="amount" type="number" min="1" step="1" required value="<?= esc(typedText($typed, 'amount')) ?>"></label><?php endif; ?>
            <?php if ($type === 'Return'): ?><p>Use this when the repair is finished. The asset goes back to storage.</p><?php endif; ?>
            <?= activityFields($k, $type, $typed) ?>
            <label class="field"><span>Note <em>(optional)</em></span><textarea name="detail" rows="2" maxlength="2000"><?= esc(typedText($typed, 'detail')) ?></textarea></label>
            <button class="button primary"><?= icon($rule['icon']) ?><?= $type === 'Return' ? 'Return to storage' : $rule['label'] ?></button>
          </form>
        <?php else: ?>
          <p>Renew the warranty and enter its new end date, or mark the asset as retired.</p>
          <a class="button primary" href="index.php?page=<?= $k ?>&amp;edit=<?= $r['id'] ?>"><?= icon('edit') ?>Edit asset</a>
        <?php endif; ?>
      </div>
      <div class="pad"><h3>Details</h3><?= fieldList($k, $r, SECTIONS[$k][['assets' => 'Assignment', 'supplies' => 'Stock', 'licenses' => 'Subscription'][$k]]) ?><h3>Latest activity</h3></div>
      <?= historyList(loadEvents($db, 'WHERE e.' . EVENT_LINKS[$k] . '=? ORDER BY e.id DESC LIMIT 4', [$r['id']])) ?>
      <?= suggestions($db, $k) ?>
    <?php else: ?><div class="empty"><strong>Nothing to do</strong><span>Jobs appear when stock runs low, or an audit or renewal is due.</span></div><?php endif; ?>
  </section>
</div>
