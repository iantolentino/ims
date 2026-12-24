<?php
// The side bar and top bar. The including page must load the auth guard, parts.php and logo.php, and set $active and $todoCount.
if (empty($user)) { http_response_code(404); exit; }
$menu = ['dashboard' => ['Overview', 'index.php']];
foreach (PAGE_TITLES as $key => $title) $menu[$key] = [$title, "index.php?page=$key"];
$menu['settings'] = ['Settings', 'settings.php'];
$initials = '';
foreach (array_slice(preg_split('/\s+/', trim($user['display_name'])), 0, 2) as $part) $initials .= mb_strtoupper(mb_substr($part, 0, 1));
?>
<a class="skip" href="#main">Skip to content</a>
<div class="side" data-idle="<?= IDLE_SECONDS ?>" data-session="<?= substr(hash('sha256', csrf()), 0, 16) ?>">
  <a class="brand" href="index.php"><?= logoImage('brandlogo') ?></a>
  <a class="who" href="settings.php"><span class="avatar" aria-hidden="true"><?= esc($initials) ?></span><span><strong><?= esc($user['display_name']) ?></strong><small><?= esc(ROLES[$user['role']] ?? $user['role']) ?></small></span></a>
  <nav aria-label="Main">
    <?php foreach ($menu as $key => [$label, $href]): ?>
      <a href="<?= $href ?>"<?= $key === $active ? ' aria-current="page"' : '' ?>><?= icon($key) ?><span><?= $label ?></span><?php if ($key === 'dashboard' && $todoCount): ?><span class="n"><?= $todoCount ?> to do</span><?php endif; ?></a>
    <?php endforeach; ?>
  </nav>
</div>
<header class="top">
  <form class="find" role="search" action="index.php">
    <input type="hidden" name="page" value="find">
    <label class="search"><?= icon('scan') ?><span class="sr">Scan or type a tag, item or person</span><input type="search" name="q" maxlength="200" autocomplete="off" required placeholder="Scan or type a tag, item or person"></label>
  </form>
</header>
<dialog id="idle-dialog" aria-labelledby="idle-title">
  <div class="dialog-form">
    <h2 id="idle-title"></h2><p role="status"></p>
    <div class="dialog-actions"><a class="button secondary" href="authentication/login.php" target="_blank" rel="noopener">Sign in</a><button type="button" class="button primary"></button></div>
  </div>
</dialog>
