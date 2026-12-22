<?php
// The side menu and top bar. The including page must load the auth guard and parts.php, and set $active and $todoCount.
if (empty($user)) { http_response_code(404); exit; }
$menu = ['dashboard' => ['Overview', 'index.php']];
foreach (PAGE_TITLES as $key => $title) $menu[$key] = [$title, "index.php?page=$key"];
if (can($user, 'view_logs')) $menu['activity'] = ['Activity', 'index.php?page=activity'];
$menu['settings'] = ['Settings', 'settings.php'];
$initials = '';
foreach (array_slice(preg_split('/\s+/', trim($user['display_name'])), 0, 2) as $part) $initials .= mb_strtoupper(mb_substr($part, 0, 1));
?>
<a class="skip" href="#main">Skip to content</a>
<nav class="side" aria-label="Main">
  <a class="brand" href="index.php" aria-label="Inventory, overview"><img src="frontend/mark.png" alt="" width="26" height="28"><span>Inventory</span></a>
  <?php foreach ($menu as $key => [$label, $href]): ?>
    <a href="<?= $href ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= icon($key) ?><span><?= $label ?></span><?php if ($key === 'dashboard' && $todoCount): ?><span class="n"><?= $todoCount ?> to do</span><?php endif; ?></a>
  <?php endforeach; ?>
</nav>
<header class="top">
  <form class="find" role="search" action="index.php">
    <input type="hidden" name="page" value="find">
    <label class="search"><?= icon('scan') ?><span class="sr">Scan or type a tag, item or person</span><input type="search" name="q" maxlength="200" autocomplete="off" required placeholder="Scan or type a tag, item or person"></label>
  </form>
  <div class="who">
    <a href="settings.php"><span class="avatar" aria-hidden="true"><?= esc($initials) ?></span><span><strong><?= esc($user['display_name']) ?></strong><small><?= esc(ROLES[$user['role']] ?? $user['role']) ?></small></span></a>
    <button type="button" class="icon-button" data-dialog="logout-dialog" data-tip="Log out" aria-label="Log out"><?= icon('logout') ?></button>
  </div>
</header>
<dialog id="logout-dialog" aria-labelledby="logout-title">
  <form method="post" action="authentication/logout.php" class="dialog-form">
    <h2 id="logout-title">Log out?</h2>
    <p class="muted">You will need your password to sign in again.</p>
    <?= csrfField() ?>
    <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Log out</button></div>
  </form>
</dialog>
