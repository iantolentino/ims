<?php
// Settings, Activity: everything recorded, newest first, with a CSV report. Super administrators only.
const EVENTS_SHOWN = 20;
$total = (int)$db->query('SELECT COUNT(*) FROM events')->fetchColumn();
$pages = max(1, (int)ceil($total / EVENTS_SHOWN));
$at = min(max(1, (int)$text('p')), $pages);
$events = loadEvents($db, 'ORDER BY e.id DESC LIMIT ' . EVENTS_SHOWN . ' OFFSET ' . ($at - 1) * EVENTS_SHOWN);
$turn = fn(int $to, string $label, string $picture): string => $to < 1 || $to > $pages ? '<span class="icon-button" aria-hidden="true">' . icon($picture) . '</span>' : "<a class=\"icon-button\" href=\"settings.php?tab=activity&amp;p=$to\" aria-label=\"$label\">" . icon($picture) . '</a>';
?>
<section class="panel">
  <div class="panelhead"><div><h2>Activity <span class="count"><?= number_format($total) ?></span></h2><p class="muted">Every change to assets, supplies and licenses.</p></div><button type="button" class="button secondary" data-dialog="report-dialog"><?= icon('export') ?>Export</button></div>
  <?= historyList($events, true) ?>
  <div class="pager"><span><?= number_format($total ? ($at - 1) * EVENTS_SHOWN + 1 : 0) ?>–<?= number_format(min($total, $at * EVENTS_SHOWN)) ?> of <?= number_format($total) ?></span><span><?= $turn($at - 1, 'Newer', 'back') . $turn($at + 1, 'Older', 'next') ?></span></div>
</section>
<dialog id="report-dialog" aria-labelledby="report-title">
  <form action="backend/report.php" class="dialog-form" data-range>
    <h2 id="report-title">Export activity</h2>
    <p class="muted">Everything recorded between two dates, as a CSV file for Excel. Deleted records are left out.</p>
    <label class="field">Start date<input type="date" name="start" required value="<?= today('first day of this month') ?>"></label>
    <label class="field">End date<input type="date" name="end" required value="<?= today() ?>"></label>
    <label class="field">List<select name="kind"><option value="all">All lists</option><?php foreach (PAGE_TITLES as $key => $name): ?><option value="<?= $key ?>"><?= $name ?></option><?php endforeach; ?></select></label>
    <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Export</button></div>
  </form>
</dialog>
