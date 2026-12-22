<?php
require __DIR__.'/authentication/guard.php';
$isAdmin = $user['role'] === 'superadmin';
$tabs = ['appearance' => 'Appearance'];
if ($isAdmin) $tabs += ['accounts' => 'Accounts', 'deleted' => 'Deleted records'];
$tab = $_GET['tab'] ?? 'appearance';
if (in_array($tab, ['accounts', 'deleted'], true) && !$isAdmin) { http_response_code(403); exit('Super administrator access required.'); }
if (!isset($tabs[$tab])) $tab = 'appearance';

$db = authDb();
$error = $_SESSION['flash_error'] ?? ''; unset($_SESSION['flash_error']);
$message = '';
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); // used by restore, handled in index.php

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'accounts') try {
    checkCsrf();
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    if ($action === 'create') {
        $name = trim($_POST['name'] ?? ''); $username = trim($_POST['username'] ?? ''); $pass = $_POST['password'] ?? ''; $role = $_POST['role'] ?? 'staff';
        if (!$name || strlen($username) < 3 || strlen($pass) < 10 || !in_array($role, ['staff', 'superadmin'], true)) throw new Exception('Enter a name, username of at least 3 characters, and password of at least 10 characters.');
        $db->prepare('INSERT INTO accounts(username,display_name,password_hash,role,active) VALUES(?,?,?,?,1)')->execute([$username, $name, password_hash($pass, PASSWORD_DEFAULT), $role]);
        $message = 'Account created.';
    } elseif ($action === 'activate') {
        $db->prepare('UPDATE accounts SET active=1 WHERE id=?')->execute([$id]);
        $message = 'Account activated.';
    } elseif ($action === 'reset') {
        $pass = $_POST['password'] ?? '';
        if (strlen($pass) < 10) throw new Exception('Password must have at least 10 characters.');
        $db->prepare('UPDATE accounts SET password_hash=?,reset_requested=0 WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $id]);
        $message = 'Password reset.';
    }
} catch (Throwable $e) {
    $error = $e instanceof PDOException ? 'That username is unavailable.' : $e->getMessage();
}

$accounts = $tab === 'accounts' ? $db->query('SELECT id,username,display_name,role,active,reset_requested FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) : [];
$deleted = [];
if ($tab === 'deleted' && $db->query("SELECT 1 FROM sqlite_master WHERE name='records'")->fetchColumn()) {
    $deleted = $db->query('SELECT * FROM records WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC')->fetchAll(PDO::FETCH_ASSOC);
}
$active = 'settings';
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title>Settings | Inventory Management System</title>
<link rel="stylesheet" href="frontend/style.css">
</head>
<body>
<?php require __DIR__.'/frontend/sidebar.php'; ?>
<main>
  <header class="settings-head">
    <h1>Settings</h1>
    <p class="muted">Manage how the workspace looks<?= $isAdmin ? ', who can sign in, and removed records' : '' ?>.</p>
  </header>
  <nav class="tabs" aria-label="Settings sections">
    <?php foreach ($tabs as $key => $label): ?>
      <a href="settings.php?tab=<?= $key ?>"<?= $tab === $key ? ' class="active" aria-current="page"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if ($error): ?><div class="notice error"><?= esc($error) ?></div><?php endif; ?>
  <?php if ($message): ?><div class="notice" role="status"><?= esc($message) ?></div><?php endif; ?>

  <?php if ($tab === 'appearance'): ?>
    <section class="panel">
      <h2>Appearance</h2>
      <div class="setting">
        <div><strong>Dark mode</strong><small class="muted">Saved in this browser.</small></div>
        <span class="switch"><input id="theme-toggle" type="checkbox" aria-label="Dark mode"><span></span></span>
      </div>
    </section>

  <?php elseif ($tab === 'accounts'): ?>
    <section class="panel">
      <h2>Accounts <span class="count"><?= count($accounts) ?></span></h2>
      <?php foreach ($accounts as $account): ?>
        <div class="accountrow">
          <div><strong><?= esc($account['display_name']) ?></strong><small><?= esc($account['username']) ?> · <?= $account['role'] === 'superadmin' ? 'Super administrator' : 'Staff' ?></small></div>
          <?php if ($account['reset_requested']): ?><span class="badge amber">Reset requested</span><?php endif; ?>
          <span class="badge <?= $account['active'] ? 'green' : 'amber' ?>"><?= $account['active'] ? 'Active' : 'Pending' ?></span>
          <?php if (!$account['active']): ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>"><button class="button primary">Activate</button></form>
          <?php endif; ?>
          <details class="reset">
            <summary class="button secondary">Reset password</summary>
            <form method="post" class="resetform"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>"><input name="password" type="password" minlength="10" placeholder="New password" autocomplete="new-password" required aria-label="New password"><button class="button primary">Save</button></form>
          </details>
        </div>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <h2>Create account</h2>
      <form method="post" class="formgrid two">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="create">
        <label>Name<input name="name" required></label>
        <label>Username<input name="username" minlength="3" required></label>
        <label>Temporary password<input type="password" name="password" minlength="10" autocomplete="new-password" required></label>
        <label>Role<select name="role"><option value="staff">Staff</option><option value="superadmin">Super administrator</option></select></label>
        <div><button class="button primary">Create account</button></div>
      </form>
    </section>

  <?php else: ?>
    <section class="panel">
      <h2>Deleted records <span class="count"><?= count($deleted) ?></span></h2>
      <p class="muted">Deleted records are kept and can be restored.</p>
      <?php if (!$deleted): ?><div class="empty">No deleted records.</div><?php endif; ?>
      <?php foreach ($deleted as $item): $data = json_decode($item['data'], true) ?: []; ?>
        <div class="accountrow">
          <div><strong><?= esc($data['name'] ?? 'Record') ?></strong><small><?= esc(ucfirst($item['kind'])) ?> · Deleted <?= esc($item['deleted_at']) ?> UTC</small></div>
          <form method="post" action="index.php"><input type="hidden" name="csrf" value="<?= esc($_SESSION['csrf']) ?>"><input type="hidden" name="kind" value="<?= esc($item['kind']) ?>"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="action" value="restore"><button class="button secondary">Restore</button></form>
        </div>
      <?php endforeach; ?>
    </section>
  <?php endif; ?>
</main>
<script src="frontend/app.js"></script>
</body>
</html>
