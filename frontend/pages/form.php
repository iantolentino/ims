<?php
// Add or edit one record.
$data = $error ? array_filter($_POST, is_string(...)) : ($edit['data'] ?? []);
$one = KIND_NAMES[$kind][0];
$back = "index.php?page=$kind" . ($edit ? "&amp;view={$edit['id']}" : '');
?>
<nav class="crumbs" aria-label="Breadcrumb"><a href="index.php?page=<?= $kind ?>"><?= PAGE_TITLES[$kind] ?></a><?= icon('next') ?><span><?= $edit ? esc(recordName($kind, $edit['data'])) : "New $one" ?></span></nav>
<header class="pagehead"><h1><?= $edit ? 'Edit' : 'Add' ?> <?= $one ?></h1></header>
<form method="post" class="panel recordform">
  <?= csrfField() . onceField() ?><input type="hidden" name="kind" value="<?= $kind ?>"><input type="hidden" name="id" value="<?= (int)($edit['id'] ?? 0) ?>">
  <?php if ($edit): ?><input type="hidden" name="stamp" value="<?= esc($error ? $posted('stamp') : $edit['version']) ?>"><?php endif; ?>
  <?php foreach (SECTIONS[$kind] as $section => $keys): ?>
    <fieldset><legend><?= $section ?></legend><div>
      <?php foreach ($keys as $key): ?>
        <?php if ($edit && $key === 'quantity'): ?><div class="field"><span>Quantity on hand</span><p class="fixed"><?= esc($edit['data']['quantity']) ?> <small>Change it with Receive, Issue or Count.</small></p></div>
        <?php else: ?><?= fieldInput($kind, $key, (string)($data[$key] ?? ''), in_array($key, REQUIRED_FIELDS[$kind], true)) ?><?php endif; ?>
      <?php endforeach; ?>
    </div></fieldset>
  <?php endforeach; ?>
  <div class="formactions"><a class="button secondary" href="<?= $back ?>">Cancel</a><button class="button primary">Save <?= $one ?></button></div>
</form>
<?= suggestions($db, $kind) ?>
