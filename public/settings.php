<?php
require __DIR__.'/../authentication/guard.php';
$tabs = ['appearance' => 'Appearance', 'password' => 'Password'];
$restricted = ['accounts' => ['Accounts', 'manage_accounts'], 'deleted' => ['Deleted records', 'delete_records'], 'log' => ['Security log', 'view_logs']];
foreach ($restricted as $key => [$label, $permission]) if (can($user, $permission)) $tabs[$key] = $label;
$tab = $_GET['tab'] ?? 'appearance';
if (is_string($tab) && isset($restricted[$tab]) && !isset($tabs[$tab])) { http_response_code(403); exit('You do not have access to this page.'); }
if (!is_string($tab) || !isset($tabs[$tab])) $tab = 'appearance';

$db = authDb();
$error = $_SESSION['flash_error'] ?? ''; unset($_SESSION['flash_error']);
$message = '';
if (empty($_SESSION['csrf'])) $_SESSION['csrf'] = bin2hex(random_bytes(32)); // used by restore, handled in index.php

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'password') try {
    checkCsrf();
    [$current, $pass, $repeat] = array_map(fn($key) => is_string($_POST[$key] ?? null) ? $_POST[$key] : '', ['current', 'password', 'repeat']);
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (loginBlocked($db, $user['username'], $ip)) throw new Exception('Too many failed attempts. Try again in 15 minutes.');
    $q = $db->prepare('SELECT password_hash FROM accounts WHERE id=?');
    $q->execute([$user['id']]);
    if (!password_verify($current, $q->fetchColumn())) {
        $db->prepare('INSERT INTO login_failures(username,ip,failed_at) VALUES(?,?,?)')->execute([$user['username'], $ip, time()]);
        throw new Exception('Your current password is not correct.');
    }
    if ($pass !== $repeat) throw new Exception('The new passwords do not match.');
    if ($pass === $current) throw new Exception('Choose a password different from your current one.');
    checkPassword($pass, $user['username']);
    saveTogether($db, function () use ($db, $user, $pass) {
        $db->prepare('UPDATE accounts SET password_hash=?,reset_requested=0,session_version=session_version+1 WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $user['id']]);
        audit('Password changed');
    });
    session_regenerate_id(true);
    $_SESSION['session_version'] = (int)$user['session_version'] + 1; // stay signed in here, sign out everywhere else
    $message = 'Password changed. Any other devices were signed out.';
} catch (Throwable $e) {
    $error = userMessage($e);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'accounts') try {
    checkCsrf();
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $pass = $_POST['password'] ?? '';
    $role = $_POST['role'] ?? '';
    if (!in_array($action, ['create', 'activate', 'reset', 'role', 'deactivate'], true)) throw new Exception('Invalid action.');
    if (in_array($action, ['create', 'role'], true) && !in_array($role, ['support', 'admin'], true)) throw new Exception('Choose Admin or Support.');
    if ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        checkNames($name, $username);
    } else {
        $q = $db->prepare('SELECT username FROM accounts WHERE id=?');
        $q->execute([$id]);
        $username = $q->fetchColumn();
        if ($username === false) throw new Exception('Account not found.');
    }
    if ($id === (int)$user['id'] && $action === 'role') throw new Exception('You cannot change your own role.');
    if ($id === (int)$user['id'] && $action === 'deactivate') throw new Exception('You cannot deactivate your own account.'); // so one super administrator always remains
    if ($action === 'create' || $action === 'reset') {
        checkPassword($pass, $username);
        $hash = password_hash($pass, PASSWORD_DEFAULT);
    }
    $message = saveTogether($db, function () use ($db, $action, $id, $role, $username, &$name, &$hash) {
        $label = "Username: $username";
        switch ($action) {
            case 'create':
                $db->prepare('INSERT INTO accounts(username,display_name,password_hash,role,active) VALUES(?,?,?,?,1)')->execute([$username, $name, $hash, $role]);
                audit('Account created', "$label, role: $role");
                return 'Account created.';
            case 'activate':
                $db->prepare('UPDATE accounts SET active=1,disabled_at=NULL WHERE id=?')->execute([$id]);
                audit('Account activated', $label);
                return 'Account activated.';
            case 'reset':
                $db->prepare('UPDATE accounts SET password_hash=?,reset_requested=0,session_version=session_version+1 WHERE id=?')->execute([$hash, $id]);
                audit('Password reset', $label);
                return 'Password reset.';
            case 'role':
                $db->prepare('UPDATE accounts SET role=? WHERE id=?')->execute([$role, $id]);
                audit('Role changed', "$label, role: " . ROLES[$role]);
                return 'Role changed.';
            case 'deactivate':
                $db->prepare('UPDATE accounts SET active=0,disabled_at=CURRENT_TIMESTAMP,session_version=session_version+1 WHERE id=?')->execute([$id]);
                audit('Account deactivated', $label);
                return 'Account deactivated.';
        }
    });
    if ($action === 'reset' && $id === (int)$user['id']) $_SESSION['session_version'] = (int)$user['session_version'] + 1; // stay signed in here
} catch (Throwable $e) {
    $error = userMessage($e);
}

$accounts = $tab === 'accounts' ? $db->query('SELECT id,username,display_name,role,active,reset_requested,disabled_at FROM accounts ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) : [];
$deleted = [];
if ($tab === 'deleted' && $db->query("SELECT 1 FROM sqlite_master WHERE name='records'")->fetchColumn()) {
    $deleted = $db->query('SELECT * FROM records WHERE deleted_at IS NOT NULL ORDER BY deleted_at DESC')->fetchAll(PDO::FETCH_ASSOC);
}
$entries = [];
$logPage = max(1, (int)($_GET['p'] ?? 1));
$logPages = 1;
if ($tab === 'log') {
    $logPages = max(1, (int)ceil($db->query('SELECT COUNT(*) FROM audit_log')->fetchColumn() / 25));
    $logPage = min($logPage, $logPages);
    $entries = $db->query('SELECT * FROM audit_log ORDER BY id DESC LIMIT 25 OFFSET ' . (($logPage - 1) * 25))->fetchAll(PDO::FETCH_ASSOC);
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
<?php require __DIR__.'/../frontend/sidebar.php'; ?>
<main>
  <header class="settings-head">
    <h1>Settings</h1>
    <p class="muted">Manage your workspace.</p>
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

  <?php elseif ($tab === 'password'): ?>
    <section class="panel">
      <h2>Change your password</h2>
      <p class="muted">Use at least <?= MIN_PASSWORD ?> characters. A few unrelated words work well. Your other devices will be signed out.</p>
      <form method="post" class="formgrid one">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="change">
        <input type="text" name="username" value="<?= esc($user['username']) ?>" autocomplete="username" hidden>
        <label>Current password<input type="password" name="current" autocomplete="current-password" required></label>
        <label>New password<input type="password" name="password" minlength="<?= MIN_PASSWORD ?>" autocomplete="new-password" required></label>
        <label>Repeat new password<input type="password" name="repeat" minlength="<?= MIN_PASSWORD ?>" autocomplete="new-password" required></label>
        <div><button class="button primary">Change password</button></div>
      </form>
    </section>

  <?php elseif ($tab === 'accounts'): ?>
    <section class="panel">
      <h2>Accounts <span class="count"><?= count($accounts) ?></span></h2>
      <?php foreach ($accounts as $account): ?>
        <div class="accountrow">
          <div><strong><?= esc($account['display_name']) ?></strong><small><?= esc($account['username']) ?> · <?= esc(ROLES[$account['role']] ?? $account['role']) ?></small></div>
          <?php if ($account['reset_requested']): ?><span class="badge amber">Reset requested</span><?php endif; ?>
          <span class="badge <?= $account['active'] ? 'green' : 'amber' ?>"><?= $account['active'] ? 'Active' : ($account['disabled_at'] ? 'Deactivated' : 'Pending') ?></span>
          <?php if (!$account['active']): ?>
            <form method="post"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="activate"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>"><button class="button primary"><?= $account['disabled_at'] ? 'Reactivate' : 'Activate' ?></button></form>
          <?php elseif ((int)$account['id'] !== (int)$user['id']): ?>
            <form method="post" data-confirm="Deactivate this account? It will be signed out."><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="deactivate"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>"><button class="button danger">Deactivate</button></form>
          <?php endif; ?>
          <?php if ((int)$account['id'] !== (int)$user['id']): ?>
          <details class="reset">
            <summary class="button secondary">Change role</summary>
            <form method="post" class="resetform"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>"><select name="role" aria-label="Role"><option value="support"<?= $account['role'] === 'support' ? ' selected' : '' ?>>Support</option><option value="admin"<?= $account['role'] === 'admin' ? ' selected' : '' ?>>Admin</option></select><button class="button primary">Save</button></form>
          </details>
          <?php endif; ?>
          <details class="reset">
            <summary class="button secondary">Reset password</summary>
            <form method="post" class="resetform"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="<?= (int)$account['id'] ?>"><input name="password" type="password" minlength="15" placeholder="New password" autocomplete="new-password" required aria-label="New password"><button class="button primary">Save</button></form>
          </details>
        </div>
      <?php endforeach; ?>
    </section>
    <section class="panel">
      <h2>Create account</h2>
      <form method="post" class="formgrid two">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="create">
        <label>Name<input name="name" maxlength="100" required></label>
        <label>Username<input name="username" minlength="3" maxlength="50" required></label>
        <label>Temporary password<input type="password" name="password" minlength="15" autocomplete="new-password" required></label>
        <label>Role<select name="role"><option value="support">Support</option><option value="admin">Admin</option></select></label>
        <div><button class="button primary">Create account</button></div>
      </form>
    </section>

  <?php elseif ($tab === 'log'): ?>
    <section class="panel">
      <h2>Security log</h2>
      <p class="muted">Sign-ins, account changes and exports. Record changes are under Overview → View all activity.</p>
      <?php if (!$entries): ?><div class="empty">No entries yet.</div><?php endif; ?>
      <?php foreach ($entries as $entry): ?>
        <div class="accountrow">
          <div><strong><?= esc($entry['action']) ?></strong><small><?= esc($entry['actor']) ?><?= $entry['detail'] !== '' ? ' · ' . esc($entry['detail']) : '' ?></small></div>
          <small class="muted"><?= esc($entry['created_at']) ?> UTC · <?= esc($entry['ip']) ?></small>
        </div>
      <?php endforeach; ?>
      <div class="pagination"><span>Page <?= $logPage ?> of <?= $logPages ?></span><div>
        <?php if ($logPage > 1): ?><a class="button secondary" href="settings.php?tab=log&amp;p=<?= $logPage - 1 ?>">Newer</a><?php endif; ?>
        <?php if ($logPage < $logPages): ?><a class="button secondary" href="settings.php?tab=log&amp;p=<?= $logPage + 1 ?>">Older</a><?php endif; ?>
      </div></div>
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
