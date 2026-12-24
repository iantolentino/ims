<?php
// Assets, Supplies or Licenses: filters, the table, and the open record beside it.
[$one, $many] = KIND_NAMES[$kind];
$list = $records[$kind];
$mayDelete = can($user, 'delete_records');
$groupLabel = $kind === 'licenses' ? 'Provider' : 'Category';
$count = function (callable $value) use ($list): array {
    $counts = array_count_values(array_map(fn($r) => $value($r['data']), $list));
    ksort($counts, SORT_NATURAL | SORT_FLAG_CASE);
    return $counts;
};
$filters = [
    'status' => ['Status', $count(fn($d) => statusOf($kind, $d))],
    'location' => ['Location', $count(fn($d) => placeOf($kind, $d))],
    'category' => [$groupLabel, $count(fn($d) => $d[$kind === 'licenses' ? 'provider' : 'category'])],
];
$bulk = array_filter(ACTIVITY[$kind], fn($rule) => $rule['bulk']);
$do = isset(ACTIVITY[$kind][$text('do')]) ? $text('do') : '';
?>
<div class="listgrid" data-kind="<?= $kind ?>">
  <details class="filters" open>
    <summary>Filters</summary>
    <button type="button" class="button plain small" id="clear-filters" hidden>Clear</button>
    <?php foreach ($filters as $key => [$label, $counts]): ?>
      <fieldset><legend><?= $label ?></legend><?php foreach ($counts as $value => $n): ?><button type="button" data-filter="<?= $key ?>" data-value="<?= esc((string)$value === '' ? NOT_SET : $value) ?>" aria-pressed="false"><span><?= (string)$value === '' ? 'Not set' : esc($value) ?></span><span class="n"><?= $n ?></span></button><?php endforeach; ?></fieldset>
    <?php endforeach; ?>
  </details>
  <div>
    <header class="pagehead"><h1><?= PAGE_TITLES[$kind] ?></h1>
      <div class="tools"><label class="search"><?= icon('search') ?><span class="sr">Search <?= $many ?></span><input id="search" type="search" placeholder="Search <?= $many ?>"></label>
        <button type="button" class="button secondary" data-dialog="export-dialog"><?= icon('export') ?>Export</button><a class="button primary" href="index.php?page=<?= $kind ?>&amp;new=1"><?= icon('add') ?>Add <?= $one ?></a></div>
    </header>
    <div class="chips" id="chips" role="group" aria-label="Active filters" hidden></div>
    <section class="panel" id="records">
      <div class="bulk" id="bulk" hidden><strong role="status"></strong>
        <?php foreach ($bulk as $type => $rule): ?><button type="button" class="button secondary" data-bulk="<?= $type ?>"><?= icon($rule['icon']) ?><?= $rule['label'] ?></button><?php endforeach; ?>
        <?php if ($mayDelete): ?><button type="button" class="button secondary" data-bulk="Delete"><?= icon('delete') ?>Delete</button><?php endif; ?>
        <button type="button" class="button secondary" data-bulk="Export"><?= icon('export') ?>Export</button>
        <button type="button" class="button plain" id="pick-all">Select all</button><button type="button" class="button plain" id="pick-none">Clear selection</button>
      </div>
      <?= recordTable($kind, $list, $view ? ['assets' => ['name', 'status', 'employee'], 'supplies' => ['name', 'status', 'quantity', 'place'], 'licenses' => ['name', 'status', 'renewal']][$kind] : [], true, (int)($view['id'] ?? 0)) ?>
      <?php if (!$list): ?><div class="empty"><strong>No <?= $many ?> yet</strong><a class="button primary" href="index.php?page=<?= $kind ?>&amp;new=1"><?= icon('add') ?>Add <?= $one ?></a></div><?php endif; ?>
      <div class="empty" id="no-results" hidden><strong>No <?= $many ?> match</strong><span>Try a different search or clear the filters.</span></div>
      <div class="pager" id="pagination" hidden><span id="page-summary" aria-live="polite"></span><span><button type="button" class="icon-button" id="prev-page" aria-label="Previous page"><?= icon('back') ?></button><button type="button" class="icon-button" id="next-page" aria-label="Next page"><?= icon('next') ?></button></span></div>
    </section>
  </div>
</div>

<?php if ($view): $d = $view['data']; ?>
<aside class="drawer" aria-label="<?= esc($d['name']) ?>"<?= recordAttributes($kind, $view) ?>>
  <header><div><h2><?= esc($d['name']) ?></h2><div class="facts"><?php if (tagOf($kind, $d) !== ''): ?><span class="mono" data-fact="<?= $kind === 'supplies' ? 'Item ID / SKU' : 'Asset ID' ?>"><?= esc(tagOf($kind, $d)) ?></span><?php endif; ?><span data-fact="Status"><?= badge(statusOf($kind, $d)) ?></span></div></div>
    <div><button type="button" class="icon-button" data-menu aria-haspopup="menu" data-tip="Actions" aria-label="Actions for <?= esc($d['name']) ?>"><?= icon('edit') ?></button><button type="button" class="icon-button" id="save-image" data-tip="Save as image" aria-label="Save as image"><?= icon('image') ?></button><a class="icon-button" href="index.php?page=<?= $kind ?>" id="close-record" data-tip="Close" aria-label="Close"><?= icon('close') ?></a></div>
  </header>
  <div class="pad">
    <div class="tools"><?= activityButtons($kind, $d) ?></div>
    <?php if ($bars = barcode(tagOf($kind, $d))): ?><div class="taglabel"><?= $bars ?></div><?php endif; ?>
    <?php foreach (SECTIONS[$kind] as $section => $keys): ?><h3><?= $section ?></h3><?= fieldList($kind, $view, array_diff($keys, ['asset_id', 'sku', 'name', 'status'])) // shown at the top ?><?php endforeach; ?>
    <h3>History</h3><small>Added <?= esc(philippineTime($view['created_at'])) ?></small>
  </div>
  <?= historyList(loadEvents($db, 'WHERE e.' . EVENT_LINKS[$kind] . '=? ORDER BY e.id DESC', [$view['id']])) ?>
</aside>
<?php endif; ?>

<div id="menu" popover role="menu" aria-label="Actions">
  <a role="menuitem" href="index.php?page=<?= $kind ?>&amp;new=1"><?= icon('add') ?>New <?= $one ?></a>
  <?php foreach (ACTIVITY[$kind] as $type => $rule): ?><button type="button" role="menuitem" data-do="<?= $type ?>"><?= icon($rule['icon']) ?><?= $rule['label'] ?></button><?php endforeach; ?>
  <hr>
  <a role="menuitem" data-link="index.php?page=<?= $kind ?>&amp;edit="><?= icon('edit') ?>Edit</a>
  <?php if ($mayDelete): ?><button type="button" role="menuitem" class="bad" data-do="Delete"><?= icon('delete') ?>Delete</button><?php endif; ?>
  <a role="menuitem" data-link="backend/export.php?kind=<?= $kind ?>&amp;ids="><?= icon('export') ?>Export</a>
  <hr>
  <button type="button" role="menuitem" data-select><?= icon('audit') ?><span>Select this <?= $one ?></span></button>
</div>

<?php $typed = $refused ?? []; $type = $refused ? $posted('event_type') : $do; $openId = $refused ? (int)$posted('id') : (int)($view['id'] ?? 0); ?>
<dialog id="action-dialog" aria-labelledby="action-title" data-one="<?= $one ?>" data-many="<?= $many ?>"<?= $refused || ($do && $view) ? ' data-open="' . $type . '"' : '' ?><?= $refused && $posted('action') === 'bulk' ? ' data-ids="' . esc($posted('ids')) . '" data-amounts="' . esc(json_encode((object)($_POST['amounts'] ?? []))) . '"' : '' ?>>
  <form method="post" class="dialog-form">
    <h2 id="action-title"></h2><p class="muted" data-who></p>
    <?php if ($refused): ?><div class="notice error" role="alert"><?= esc($error) ?></div><?php endif; ?>
    <?= csrfField() . onceField() ?><input type="hidden" name="kind" value="<?= $kind ?>"><input type="hidden" name="id" value="<?= $openId ?>"><input type="hidden" name="stamp" value="<?= esc($view['version'] ?? '') ?>"><input type="hidden" name="seen" value="<?= esc($view['data']['quantity'] ?? '') ?>"><input type="hidden" name="ids" value=""><input type="hidden" name="stamps" value=""><input type="hidden" name="action" value="event"><input type="hidden" name="event_type" value="<?= $type ?>">
    <?php if ($kind === 'supplies'): ?><label class="field" id="amount"><span></span><input name="amount" type="number" min="1" step="1" required value="<?= esc(typedText($typed, 'amount')) ?>"></label><div id="amounts" class="stack"></div><?php endif; ?>
    <?php foreach (array_keys(ACTIVITY[$kind]) as $option) echo activityFields($kind, $option, $typed, " data-for=\"$option\""); ?>
    <label class="field"><span>Note <em>(optional)</em></span><textarea name="detail" rows="2" maxlength="2000"><?= esc(typedText($typed, 'detail')) ?></textarea></label>
    <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary"></button></div>
  </form>
</dialog>
<?php if ($mayDelete): ?><form method="post" id="delete-form" data-confirm-button="Delete" hidden><?= csrfField() . onceField() ?><input type="hidden" name="kind" value="<?= $kind ?>"><input type="hidden" name="id" value="<?= (int)($view['id'] ?? 0) ?>"><input type="hidden" name="ids" value=""><input type="hidden" name="action" value="delete"><input type="hidden" name="event_type" value="Delete"></form><?php endif; ?>
<dialog id="export-dialog" aria-labelledby="export-title">
  <form action="backend/export.php" class="dialog-form" data-range>
    <h2 id="export-title">Export <?= $many ?></h2>
    <p class="muted">A CSV file for Excel, with the current details of each record. Choose when the records were added, or export everything.</p>
    <input type="hidden" name="kind" value="<?= $kind ?>">
    <label class="field">Added from<input type="date" name="start" required value="<?= today('first day of this month') ?>"></label>
    <label class="field">Added until<input type="date" name="end" required value="<?= today() ?>"></label>
    <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><a class="button secondary" href="backend/export.php?kind=<?= $kind ?>">Export everything</a><button class="button primary">Export dates</button></div>
  </form>
</dialog>
<?= suggestions($db, $kind) ?>
