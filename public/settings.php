<?php
require __DIR__.'/../authentication/guard.php';
require_once __DIR__.'/../backend/people.php';
require_once __DIR__.'/../frontend/parts.php';
require_once __DIR__.'/../backend/logo.php';
$tabs = ['account' => 'My account'];
$restricted = ['lists' => ['Lists', 'manage_lists'], 'accounts' => ['Accounts', 'manage_accounts'], 'people' => ['People who left', 'remove_people'], 'deleted' => ['Deleted records', 'delete_records'], 'logo' => ['Logo', 'change_logo'], 'activity' => ['Activity', 'view_logs'], 'log' => ['Security log', 'view_logs']];
foreach ($restricted as $key => [$label, $permission]) if (can($user, $permission)) $tabs[$key] = $label;
$tab = $_GET['tab'] ?? 'account';
if (is_string($tab) && isset($restricted[$tab]) && !isset($tabs[$tab])) { http_response_code(403); exit('You do not have access to this page.'); }
if (!is_string($tab) || !isset($tabs[$tab])) $tab = 'account';

$db = db();
$error = $_SESSION['flash_error'] ?? ''; unset($_SESSION['flash_error']);
$message = '';

// Wrong tries count as failed sign-ins, so a password cannot be guessed here either.
function checkOwnPassword(PDO $db, array $user, string $current): void {
    $ip = $_SERVER['REMOTE_ADDR'] ?? '';
    if (loginBlocked($db, $user['username'], $ip)) throw new Exception('Too many failed attempts. Try again in 15 minutes.');
    $q = $db->prepare('SELECT password_hash FROM accounts WHERE id=?');
    $q->execute([$user['id']]);
    if (password_verify($current, $q->fetchColumn())) return;
    $db->prepare('INSERT INTO login_failures(username,ip_address) VALUES(?,?)')->execute([$user['username'], $ip]);
    throw new Exception('Your current password is not correct.');
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'account') try {
    checkCsrf();
    [$current, $pass, $repeat] = array_map(fn($key) => is_string($_POST[$key] ?? null) ? $_POST[$key] : '', ['current', 'password', 'repeat']);
    checkOwnPassword($db, $user, $current);
    if ($pass !== $repeat) throw new Exception('The new passwords do not match.');
    if ($pass === $current) throw new Exception('Choose a password different from your current one.');
    checkPassword($pass, $user['username']);
    saveTogether($db, function () use ($db, $user, $pass) {
        $db->prepare('UPDATE accounts SET password_hash=?,reset_requested_at=NULL,session_version=session_version+1 WHERE id=?')->execute([password_hash($pass, PASSWORD_DEFAULT), $user['id']]);
        audit('Password changed');
    });
    session_regenerate_id(true);
    $_SESSION['session_version'] = (int)$user['session_version'] + 1; // stay signed in here, sign out everywhere else
    $message = 'Password changed. Any other devices were signed out.';
} catch (Throwable $e) {
    $error = userMessage($e);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'logo') try {
    // PHP drops the whole form when it is over the server's limit.
    if (!$_POST && (int)($_SERVER['CONTENT_LENGTH'] ?? 0) > 0) throw new Exception('The image is too large. Use one up to 1 MB.');
    checkCsrf();
    if (($_POST['action'] ?? '') === 'original') useOriginalLogo(); else saveLogo($_FILES['logo'] ?? null);
    $message = 'Logo changed.';
} catch (Throwable $e) {
    $error = userMessage($e);
}

$list = $_GET['list'] ?? 'employees';
if (!is_string($list) || !isset(LIST_TITLES[$list])) $list = 'employees';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'lists') try {
    checkCsrf();
    $text = fn(string $key): string => is_string($_POST[$key] ?? null) ? trim($_POST[$key]) : '';
    $id = (int)$text('id');
    $message = saveTogether($db, fn() => match ($text('action')) {
        'add' => saveListName($db, $list, 0, $text('name'), $text('code')),
        'rename' => saveListName($db, $list, $id ?: throw new Exception('That name was not found.'), $text('name'), $text('code'), $text('was')),
        'hide', 'show' => showListName($db, $list, $id, $text('action') === 'show'),
        'merge' => mergeListNames($db, $list, $id, (int)$text('into')),
        default => throw new Exception('Invalid action.'),
    });
} catch (Throwable $e) {
    $error = userMessage($e);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'people') try {
    checkCsrf();
    $text = fn(string $key): string => typedText($_POST, $key);
    $id = (int)$text('id');
    $message = saveTogether($db, fn() => match ($text('action')) {
        'left', 'change' => markLeft($db, $id, $text('reason'), $text('left_on'), $text('action') === 'change', $text('was')),
        'back' => undoLeft($db, $id, $text('was')),
        'remove' => removePerson($db, $id, $_POST),
        default => throw new Exception('Invalid action.'),
    });
} catch (Throwable $e) {
    $error = userMessage($e);
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $tab === 'accounts') try {
    checkCsrf();
    $action = $_POST['action'] ?? '';
    $id = (int)($_POST['id'] ?? 0);
    $pass = $_POST['password'] ?? '';
    $role = $_POST['role'] ?? '';
    if (!in_array($action, ['create', 'activate', 'reset', 'role', 'deactivate', 'reject', 'name', 'remove'], true)) throw new Exception('Invalid action.');
    $promote = $action === 'role' && $role === 'superadmin';
    if (in_array($action, ['create', 'role'], true) && !$promote && !in_array($role, ['support', 'admin'], true)) throw new Exception('Choose Admin or Support.');
    if ($action === 'create') {
        $name = trim($_POST['name'] ?? '');
        $username = trim($_POST['username'] ?? '');
        checkNames($name, $username);
    } else {
        $q = $db->prepare('SELECT username,role,is_active FROM accounts WHERE id=? AND removed_at IS NULL');
        $q->execute([$id]);
        [$username, $oldRole, $isActive] = $q->fetch(PDO::FETCH_NUM) ?: throw new Exception('Account not found.');
        if ($action === 'name') {
            [$name, $was] = [typedText($_POST, 'name'), typedText($_POST, 'was')];
            if ($name === '') throw new Exception('Enter a name.');
            checkNames($name, $username);
        }
        if ($action === 'role' && $oldRole === 'superadmin' && ($_POST['demote'] ?? '') !== '1') throw new Exception('Tick the box to confirm removing super administrator access.');
        if ($promote && ($oldRole !== 'admin' || !$isActive)) throw new Exception('Only an active admin can become a super administrator.');
    }
    if ($id === (int)$user['id'] && $action === 'role') throw new Exception('You cannot change your own role.');
    if ($id === (int)$user['id'] && $action === 'reset') throw new Exception('Change your own password under My account.');
    if ($id === (int)$user['id'] && $action === 'deactivate') throw new Exception('You cannot deactivate your own account.');
    if ($promote) checkOwnPassword($db, $user, is_string($_POST['current'] ?? null) ? $_POST['current'] : '');
    if ($action === 'create' || $action === 'reset') {
        checkPassword($pass, $username);
        $hash = password_hash($pass, PASSWORD_DEFAULT);
    }
    $message = saveTogether($db, function () use ($db, $user, $action, $id, $role, $username, &$name, &$was, &$hash) {
        // Nobody can change their own role, so with this check one super administrator always remains, even when two act at once.
        $q = $db->prepare("SELECT 1 FROM accounts WHERE id=? AND role='superadmin' AND is_active=1");
        $q->execute([$user['id']]);
        if (!$q->fetchColumn()) throw new Exception('You are no longer a super administrator, so nothing was saved.');
        $label = "Username: $username";
        switch ($action) {
            case 'create':
                $db->prepare('INSERT INTO accounts(username,display_name,password_hash,role,is_active) VALUES(?,?,?,?,1)')->execute([$username, $name, $hash, $role]);
                audit('Account created', "$label, role: $role");
                return 'Account created.';
            case 'activate':
                $db->prepare('UPDATE accounts SET is_active=1,disabled_at=NULL WHERE id=?')->execute([$id]);
                audit('Account activated', $label);
                return 'Account activated.';
            case 'reject':
                $q = $db->prepare('DELETE FROM accounts WHERE id=? AND is_active=0 AND disabled_at IS NULL'); // only requests nobody approved
                $q->execute([$id]);
                if (!$q->rowCount()) throw new Exception('Only account requests can be rejected. Deactivate the account instead.');
                audit('Account request rejected', $label);
                return 'Request rejected and removed.';
            case 'reset':
                $db->prepare('UPDATE accounts SET password_hash=?,reset_requested_at=NULL,session_version=session_version+1 WHERE id=?')->execute([$hash, $id]);
                audit('Password reset', $label);
                return 'Password reset.';
            case 'role':
                $db->prepare('UPDATE accounts SET role=? WHERE id=?')->execute([$role, $id]);
                audit('Role changed', "$label, role: " . ROLES[$role]);
                return 'Role changed.';
            case 'remove':
                return removeAccount($db, $id, $_POST);
            case 'name':
                $q = $db->prepare('SELECT display_name FROM accounts WHERE id=?');
                $q->execute([$id]);
                $now = (string)$q->fetchColumn();
                if ($was !== $now) throw new Exception("This name was changed to $now after you opened the page, so nothing was saved. Check it, then try again.");
                $db->prepare('UPDATE accounts SET display_name=? WHERE id=?')->execute([$name, $id]);
                audit('Account name changed', "$label, name: $now → $name");
                return 'Name saved. Earlier history keeps the old name.';
            case 'deactivate':
                $db->prepare('UPDATE accounts SET is_active=0,disabled_at=UTC_TIMESTAMP(),session_version=session_version+1 WHERE id=?')->execute([$id]);
                audit('Account deactivated', $label);
                return 'Account deactivated.';
        }
    });
    if ($action === 'name' && $id === (int)$user['id']) $user['display_name'] = $name; // shown in the side bar
} catch (Throwable $e) {
    $error = userMessage($e);
}

// Removing a name can stop to show notes that may mean this person.
$review = is_array($message) ? $message : null;
if ($review) $message = '';
$accounts = $tab === 'accounts' ? $db->query('SELECT id,username,display_name,role,is_active AS active,reset_requested_at AS reset_requested,disabled_at FROM accounts WHERE removed_at IS NULL ORDER BY id DESC')->fetchAll(PDO::FETCH_ASSOC) : [];
$names = $tab === 'lists' ? listRows($db, $list) : [];
$people = $tab === 'people' ? peopleWhoLeft($db) : [];
$deleted = $tab === 'deleted' ? deletedRecords($db) : [];
const LOG_BATCH = 500; // sent to the browser at once, which then shows as many as fit
$entries = [];
$logPage = max(1, (int)($_GET['p'] ?? 1));
$logPages = 1;
$logTotal = 0;
$logSearch = is_string($_GET['q'] ?? null) ? mb_substr(trim($_GET['q']), 0, 100) : '';
if ($tab === 'log') {
    // Searched here, not in the browser, so entries on other pages are found too.
    $where = '';
    $values = [];
    if ($logSearch !== '') {
        // Shown as "Mar 5, 2020 4:00 AM" in Philippine time, so that is what is searched.
        $where = " WHERE CONCAT_WS(' ',action,detail,actor_name,ip_address,DATE_FORMAT(created_at + INTERVAL 8 HOUR,'%b %e, %Y %l:%i %p')) LIKE ?";
        $values = ['%' . addcslashes($logSearch, '\\%_') . '%'];
    }
    $q = $db->prepare("SELECT COUNT(*) FROM audit_log$where");
    $q->execute($values);
    $logTotal = (int)$q->fetchColumn();
    $logPages = max(1, (int)ceil($logTotal / LOG_BATCH));
    $logPage = min($logPage, $logPages);
    $q = $db->prepare("SELECT * FROM audit_log$where ORDER BY id DESC LIMIT " . LOG_BATCH . ' OFFSET ' . (($logPage - 1) * LOG_BATCH));
    $q->execute($values);
    $entries = $q->fetchAll(PDO::FETCH_ASSOC);
}
$active = 'settings';
$todoCount = count(jobs(allRecords($db)));
$isList = !in_array($tab, ['account', 'logo', 'activity'], true);
// A refused form is opened again with what was typed, and the reason inside it.
$refused = $error !== '' && is_string($_POST['action'] ?? null) ? $_POST['action'] : '';
$typed = fn(string $action, string $key): string => $refused === $action && is_string($_POST[$key] ?? null) ? $_POST[$key] : '';
$reason = fn(string $action): string => $refused === $action ? '<div class="notice error">' . esc($error) . '</div>' : '';
function rowData(string $created, int $id, string ...$text): string {
    return ' data-search="' . esc(mb_strtolower(implode(' ', $text))) . '" data-created="' . esc($created) . '" data-id="' . $id . '"';
}
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= esc($tabs[$tab]) ?> | Settings | Inventory Management System</title>
<script src="frontend/theme.js"></script>
<link rel="icon" type="image/png" href="frontend/favicon.png">
<link rel="stylesheet" href="frontend/style.css">
</head>
<body>
<?php require __DIR__.'/../frontend/shell.php'; ?>
<main id="main" class="page-settings">
  <?= backupWarning($backupFailed, $user) ?>
  <header class="pagehead"><h1>Settings</h1><button type="button" class="button plain" data-dialog="logout-dialog">Log Out</button></header>
  <nav class="tabs" aria-label="Settings sections">
    <?php foreach ($tabs as $key => $label): ?>
      <a href="settings.php?tab=<?= $key ?>"<?= $tab === $key ? ' aria-current="page"' : '' ?>><?= $label ?></a>
    <?php endforeach; ?>
  </nav>
  <?php if ($error): ?><div class="notice error" role="alert"><?= esc($error) ?></div><?php endif; ?>
  <?php if ($message): ?><div class="notice" role="status"><?= esc($message) ?></div><?php endif; ?>

  <?php if ($tab === 'activity'): $text = fn(string $key): string => typedText($_GET, $key); require __DIR__.'/../frontend/pages/activity.php'; ?>

  <?php elseif ($tab === 'logo'): ?>
    <div class="panel sections">
      <section>
        <div><h2>Company logo</h2><p class="muted">Shown in the side bar and on the sign-in page, for everyone. Use a wide PNG, JPG or WebP image up to 1 MB.</p></div>
        <div class="stack">
          <div class="logo-now"><?= logoImage() ?></div>
          <form method="post" enctype="multipart/form-data" class="dialog-form">
            <?= csrfField() ?><input type="hidden" name="action" value="logo">
            <label class="field">New image<input type="file" name="logo" accept="<?= implode(',', LOGO_TYPES) ?>" required></label>
            <div><button class="button primary">Save logo</button></div>
          </form>
          <?php if (is_file(LOGO_FILE)): ?><form method="post" data-confirm="Go back to the original Strata Staff logo? The uploaded image will be removed." data-confirm-button="Use original"><?= csrfField() ?><input type="hidden" name="action" value="original"><button class="button secondary">Use original logo</button></form><?php endif; ?>
        </div>
      </section>
    </div>

  <?php elseif (!$isList): ?>
    <div class="panel sections">
      <section>
        <div><h2>Profile</h2><p class="muted">Your role is set by a super administrator.</p></div>
        <dl>
          <div><dt>Name</dt><dd><?= esc($user['display_name']) ?></dd></div>
          <div><dt>Username</dt><dd><?= esc($user['username']) ?></dd></div>
          <div><dt>Role</dt><dd><?= esc(ROLES[$user['role']] ?? $user['role']) ?></dd></div>
        </dl>
      </section>
      <section>
        <div><h2>Theme</h2><p class="muted">Saved in this browser only.</p></div>
        <div class="themes" role="radiogroup" aria-label="Theme">
          <label><input type="radio" name="theme" value="light"><span class="theme-preview light" aria-hidden="true"><i></i><b></b></span>Light</label>
          <label><input type="radio" name="theme" value="dark"><span class="theme-preview dark" aria-hidden="true"><i></i><b></b></span>Dark</label>
        </div>
      </section>
      <section>
        <div><h2>Password</h2><p class="muted">Use at least <?= MIN_PASSWORD ?> characters. A few unrelated words work well. Your other devices will be signed out.</p></div>
        <form method="post" class="dialog-form">
          <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="change">
          <input type="text" name="username" value="<?= esc($user['username']) ?>" autocomplete="username" hidden>
          <label class="field">Current password<input type="password" name="current" autocomplete="current-password" required></label>
          <label class="field">New password<input type="password" name="password" minlength="<?= MIN_PASSWORD ?>" autocomplete="new-password" required></label>
          <label class="field">Repeat new password<input type="password" name="repeat" minlength="<?= MIN_PASSWORD ?>" autocomplete="new-password" required></label>
          <div><button class="button primary">Change password</button></div>
        </form>
      </section>
      <section>
        <div><h2>Privacy</h2><p class="muted">What this system keeps about people, and for how long.</p></div>
        <div><a class="textlink" href="privacy.php">Read the privacy notice</a></div>
      </section>
    </div>

  <?php else: ?>
    <section class="panel" id="records">
      <div class="panelhead">
        <div>
          <h2><?= esc($tabs[$tab]) ?> <span class="count"><?= $tab === 'log' ? $logTotal : count(['accounts' => $accounts, 'lists' => $names, 'people' => $people, 'deleted' => $deleted][$tab]) ?></span></h2>
          <p class="muted"><?= ['accounts' => 'People who can sign in, and what they can do.', 'lists' => 'Names suggested in forms. Renaming one updates every record that uses it.', 'people' => 'Get their assets back, then remove their name one year after they left. Only super administrators can see this page.', 'deleted' => 'Deleted records are kept here and can be restored.', 'log' => 'Sign-ins, exports, and changes to accounts and lists. Record changes are under Activity.'][$tab] ?></p>
        </div>
        <div class="tools">
          <?php if ($logPage > 1): ?><a class="button secondary" href="settings.php?tab=log&amp;q=<?= urlencode($logSearch) ?>&amp;p=<?= $logPage - 1 ?>">Newer entries</a><?php endif; ?>
          <?php if ($logPage < $logPages): ?><a class="button secondary" href="settings.php?tab=log&amp;q=<?= urlencode($logSearch) ?>&amp;p=<?= $logPage + 1 ?>">Older entries</a><?php endif; ?>
          <?php if ($tab === 'log'): ?><form><input type="hidden" name="tab" value="log"><label class="search"><?= icon('search') ?><input name="q" type="search" maxlength="100" value="<?= esc($logSearch) ?>" placeholder="Search, then press Enter" aria-label="Search the whole log"></label></form>
          <?php else: ?><label class="search"><?= icon('search') ?><input id="search" type="search" placeholder="Search" aria-label="Search this list"></label><?php endif; ?>
          <?php if ($tab === 'lists'): ?><form><input type="hidden" name="tab" value="lists"><select name="list" id="list-choice" aria-label="Which list"><?php foreach (LIST_TITLES as $key => $title): ?><option value="<?= $key ?>"<?= $key === $list ? ' selected' : '' ?>><?= esc($title) ?></option><?php endforeach; ?></select><noscript><button class="button secondary">Show</button></noscript></form>
          <button type="button" class="button primary" data-dialog="add-name-dialog"><?= icon('add') ?>Add name</button><?php endif; ?>
          <?php if ($tab === 'people'): ?><button type="button" class="button primary" data-dialog="left-dialog"><?= icon('add') ?>Mark as left</button><?php endif; ?>
          <?php if ($tab === 'accounts'): ?><button type="button" class="button primary" data-dialog="create-dialog"><?= icon('add') ?>Add account</button><?php endif; ?>
        </div>
      </div>
      <div class="tablebox"><table class="records">
      <?php if ($tab === 'accounts'): ?>
        <thead><tr><th>Name / Username</th><th>Role</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($accounts as $account):
            $id = (int)$account['id']; $self = $id === (int)$user['id']; $name = esc($account['display_name']); $role = ROLES[$account['role']] ?? $account['role'];
            $status = $account['active'] ? 'Active' : ($account['disabled_at'] ? 'Deactivated' : 'Pending'); ?>
          <tr<?= rowData('', $id, $account['display_name'], $account['username'], $role, $status) ?>>
            <td class="stacked"><strong><?= $name ?></strong><span><?= esc($account['username']) ?><?= $self ? ' (you)' : '' ?></span></td>
            <td><?= esc($role) ?></td>
            <td><?= badge($status) ?><?php if ($account['reset_requested']): ?> <?= badge('Reset requested') ?><?php endif; ?></td>
            <td class="rowtools"><div class="row-actions">
              <button type="button" class="icon-button" data-dialog="name-dialog" data-id="<?= $id ?>" data-name="<?= $name ?>" data-values="<?= esc(json_encode(['name' => $account['display_name'], 'was' => $account['display_name']])) ?>" data-tip="Edit name" aria-label="Edit name: <?= $name ?>"><?= icon('edit') ?></button>
              <?php if (!$self): ?>
              <button type="button" class="icon-button" data-dialog="role-dialog" data-id="<?= $id ?>" data-name="<?= $name ?>" data-role="<?= esc($account['role']) ?>" data-role-name="<?= esc($role) ?>" data-tip="Change role" aria-label="Change role: <?= $name ?>"><?= icon('role') ?></button>
              <button type="button" class="icon-button" data-dialog="reset-dialog" data-id="<?= $id ?>" data-name="<?= $name ?>" data-tip="Reset password" aria-label="Reset password: <?= $name ?>"><?= icon('licenses') ?></button>
              <?php $next = $account['active'] ? ['deactivate', 'Deactivate', ' delete'] : ['activate', $account['disabled_at'] ? 'Reactivate' : 'Activate', '']; ?>
              <form method="post"<?= $account['active'] ? ' data-confirm="Deactivate ' . $name . '? They will be signed out." data-confirm-button="Deactivate"' : '' ?>><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="<?= $next[0] ?>"><input type="hidden" name="id" value="<?= $id ?>"><button class="icon-button<?= $next[2] ?>" data-tip="<?= $next[1] ?>" aria-label="<?= $next[1] ?>: <?= $name ?>"><?= icon('power') ?></button></form>
              <?php if ($status === 'Deactivated' && today() >= removableFrom(philippineTime($account['disabled_at'], 'Y-m-d'))): ?><button type="button" class="icon-button delete" data-dialog="remove-dialog" data-id="<?= $id ?>" data-name="<?= $name ?>" data-values="<?= esc(json_encode(['was' => $account['display_name']])) ?>" data-tip="Remove name" aria-label="Remove name: <?= $name ?>"><?= icon('person') ?></button><?php endif; ?>
              <?php if ($status === 'Pending'): ?><form method="post" data-confirm="Reject the request from <?= $name ?>? It will be removed." data-confirm-button="Reject"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="reject"><input type="hidden" name="id" value="<?= $id ?>"><button class="icon-button delete" data-tip="Reject" aria-label="Reject: <?= $name ?>"><?= icon('delete') ?></button></form><?php endif; ?>
              <?php endif; ?>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      <?php elseif ($tab === 'lists'): ?>
        <thead><tr><th>Name</th><?php if ($list === 'employees'): ?><th>Employee number</th><?php endif; ?><th>Used by</th><th>Status</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($names as $i => $row): $id = $row['id']; $label = esc($row['label']); $shown = (bool)$row['is_active']; ?>
          <tr<?= rowData('', count($names) - $i, $row['label'], $shown ? 'Shown' : 'Hidden') ?>>
            <td class="stacked"><strong><?= esc($row['name']) ?></strong></td>
            <?php if ($list === 'employees'): ?><td><?= esc($row['code'] ?? '—') ?></td><?php endif; ?>
            <td><?= $row['uses'] ?> <?= $row['uses'] === 1 ? 'record' : 'records' ?></td>
            <td><?= badge($shown ? 'Shown' : 'Hidden') ?></td>
            <td class="rowtools"><div class="row-actions">
              <button type="button" class="icon-button" data-dialog="rename-dialog" data-id="<?= $id ?>" data-name="<?= $label ?>" data-values="<?= esc(json_encode(['name' => $row['name'], 'was' => $row['label']] + ($list === 'employees' ? ['code' => (string)$row['code']] : []))) ?>" data-tip="Edit" aria-label="Edit: <?= $label ?>"><?= icon('edit') ?></button>
              <button type="button" class="icon-button" data-dialog="merge-dialog" data-id="<?= $id ?>" data-name="<?= $label ?>" data-tip="Merge into another name" aria-label="Merge into another name: <?= $label ?>"><?= icon('merge') ?></button>
              <form method="post"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="<?= $shown ? 'hide' : 'show' ?>"><input type="hidden" name="id" value="<?= $id ?>"><button class="icon-button" data-tip="<?= $shown ? 'Hide' : 'Show' ?>" aria-label="<?= $shown ? 'Hide' : 'Show' ?>: <?= $label ?>"><?= icon('power') ?></button></form>
            </div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      <?php elseif ($tab === 'people'): ?>
        <?php require __DIR__.'/../frontend/pages/people.php'; ?>
      <?php elseif ($tab === 'deleted'): ?>
        <thead><tr><th>Item name / ID</th><th>List</th><th>Deleted</th><th>Actions</th></tr></thead>
        <tbody>
        <?php foreach ($deleted as $item): $data = $item['data']; $name = $data['name']; $ref = $data['asset_id'] ?? $data['sku'] ?? $data['provider'] ?? ''; ?>
          <tr<?= rowData($item['deleted_at'], (int)$item['id'], $name, $ref, $item['kind'], philippineTime($item['deleted_at'])) ?>>
            <td class="stacked"><strong><?= esc($name) ?></strong><span><?= esc($ref !== '' ? $ref : '—') ?></span></td>
            <td><?= esc(ucfirst($item['kind'])) ?></td>
            <td><?= philippineTime($item['deleted_at']) ?></td>
            <td class="rowtools"><div class="row-actions"><form method="post" action="index.php"><input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="kind" value="<?= esc($item['kind']) ?>"><input type="hidden" name="id" value="<?= (int)$item['id'] ?>"><input type="hidden" name="action" value="restore"><button class="icon-button" data-tip="Restore" aria-label="Restore: <?= esc($name) ?>"><?= icon('return') ?></button></form></div></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      <?php else: ?>
        <thead><tr><th>Event / Details</th><th>Who</th><th>When</th><th>Address</th></tr></thead>
        <tbody>
        <?php foreach ($entries as $entry): ?>
          <tr<?= rowData($entry['created_at'], (int)$entry['id']) ?>>
            <td class="stacked"><strong><?= esc($entry['action']) ?></strong><?php if ($entry['detail'] !== ''): ?><span title="<?= esc($entry['detail']) ?>"><?= esc($entry['detail']) ?></span><?php endif; ?></td>
            <td><?= esc($entry['actor_name']) ?></td>
            <td><?= philippineTime($entry['created_at']) ?></td>
            <td><?= esc($entry['ip_address']) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      <?php endif; ?>
      </table>
      <?php if ($tab === 'lists' && !$names): ?><div class="empty">No names yet. They are added as you type them in forms.</div><?php endif; ?>
      <?php if ($tab === 'people' && !$people): ?><div class="empty">Nobody is marked as left.</div><?php endif; ?>
      <?php if ($tab === 'deleted' && !$deleted): ?><div class="empty">No deleted records.</div><?php endif; ?>
      <?php if ($tab === 'log' && !$entries): ?><div class="empty">Nothing in the log matches your search. <a class="textlink" href="settings.php?tab=log">Show all entries</a></div><?php endif; ?>
      <div id="no-results" class="empty" hidden>Nothing matches your search.</div></div>
      <div class="pager" id="pagination" hidden><span id="page-summary" aria-live="polite"></span><span><button type="button" class="icon-button" id="prev-page" aria-label="Previous page"><?= icon('back') ?></button><button type="button" class="icon-button" id="next-page" aria-label="Next page"><?= icon('next') ?></button></span></div>
    </section>
  <?php endif; ?>

  <?php if ($tab === 'lists'): $nameFields = fn(string $action): string => '<label class="field">Name<input name="name" maxlength="' . ($list === 'employees' ? 140 : 200) . '" value="' . esc($typed($action, 'name')) . '" required></label>' . ($list === 'employees' ? '<label class="field">Employee number (optional)<input name="code" maxlength="50" value="' . esc($typed($action, 'code')) . '" autocomplete="off"><small class="muted">Needed when two people have the same name.</small></label>' : ''); ?>
    <?php foreach (['add' => ['add-name-dialog', 'Add name', 'Add name'], 'rename' => ['rename-dialog', 'Edit name', 'Save']] as $action => [$dialog, $title, $button]): ?>
    <dialog id="<?= $dialog ?>" aria-labelledby="<?= $dialog ?>-title"<?= $refused === $action ? ' data-open' : '' ?>>
      <h2 id="<?= $dialog ?>-title"><?= $title ?></h2><?php if ($action === 'rename'): ?><p class="muted" data-who><?= $refused === 'rename' ? 'For ' . esc($typed('rename', 'was')) : '' ?></p><?php endif; ?>
      <?= $reason($action) ?>
      <form method="post" class="dialog-form">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="<?= $action ?>"><?php if ($action === 'rename'): ?><input type="hidden" name="id" value="<?= esc($typed('rename', 'id')) ?>"><input type="hidden" name="was" value="<?= esc($typed('rename', 'was')) ?>"><?php endif; ?>
        <?= $nameFields($action) ?>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary"><?= $button ?></button></div>
      </form>
    </dialog>
    <?php endforeach; ?>
    <dialog id="merge-dialog" aria-labelledby="merge-title">
      <h2 id="merge-title">Merge into another name</h2><p class="muted" data-who></p>
      <form method="post" class="dialog-form">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="merge"><input type="hidden" name="id" value="">
        <label class="field">Keep this name<select name="into" required><option value="" disabled selected>Choose a name</option><?php foreach (array_filter($names, fn($row) => $row['is_active']) as $row): ?><option value="<?= $row['id'] ?>"><?= esc($row['label']) ?></option><?php endforeach; ?></select></label>
        <p class="muted">Every record moves to the name you keep, and the other name is hidden. This cannot be undone.</p>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Merge</button></div>
      </form>
    </dialog>
  <?php endif; ?>
  <?php if ($tab === 'people'): foreach (['left' => ['left-dialog', 'Mark as left', 'Mark as left'], 'change' => ['change-left-dialog', 'Edit leaving details', 'Save']] as $action => [$dialog, $title, $button]): ?>
    <dialog id="<?= $dialog ?>" aria-labelledby="<?= $dialog ?>-title"<?= $refused === $action ? ' data-open' : '' ?>>
      <h2 id="<?= $dialog ?>-title"><?= $title ?></h2><?php if ($action === 'change'): ?><p class="muted" data-who><?= $refused === 'change' ? 'For ' . esc(array_column($people, 'label', 'id')[(int)$typed('change', 'id')] ?? 'this person') : '' ?></p><?php endif; ?>
      <?= $reason($action) ?>
      <form method="post" class="dialog-form">
        <?= csrfField() ?><input type="hidden" name="action" value="<?= $action ?>"><?php if ($action === 'change'): ?><input type="hidden" name="id" value="<?= esc($typed('change', 'id')) ?>"><input type="hidden" name="was" value="<?= esc($typed('change', 'was')) ?>">
        <?php else: ?><label class="field">Employee<select name="id" required><option value="">Choose a person</option><?php foreach (peopleWhoStay($db) as $row): ?><option value="<?= $row['id'] ?>"<?= $typed('left', 'id') === (string)$row['id'] ? ' selected' : '' ?>><?= esc($row['label']) ?></option><?php endforeach; ?></select></label><?php endif; ?>
        <label class="field">Reason<select name="reason" required><option value="">Choose a reason</option><?php foreach (LEFT_REASONS as $option): ?><option<?= $typed($action, 'reason') === $option ? ' selected' : '' ?>><?= $option ?></option><?php endforeach; ?></select><small class="muted">Only super administrators can see this.</small></label>
        <label class="field">Last day<input type="date" name="left_on" max="<?= today() ?>" value="<?= esc($typed($action, 'left_on')) ?>" required></label>
        <?php if ($action === 'left'): ?><p class="muted">If they sign in to this system, also deactivate their account under Accounts.</p><?php endif; ?>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary"><?= $button ?></button></div>
      </form>
    </dialog>
  <?php endforeach; endif; ?>
  <?php if (in_array($tab, ['people', 'accounts'], true)) require __DIR__.'/../frontend/pages/remove.php'; ?>
  <?php if ($tab === 'accounts'): $roleOptions = '<option value="support">Support: view, add and edit</option><option value="admin">Admin: also delete and restore</option>'; ?>
    <dialog id="create-dialog" aria-labelledby="create-title"<?= $refused === 'create' ? ' data-open' : '' ?>>
      <h2 id="create-title">Add account</h2>
      <?= $reason('create') ?>
      <form method="post" class="dialog-form">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="create">
        <label class="field">Name<input name="name" maxlength="100" value="<?= esc($typed('create', 'name')) ?>" required></label>
        <label class="field">Username<input name="username" minlength="3" maxlength="50" value="<?= esc($typed('create', 'username')) ?>" autocomplete="off" required></label>
        <label class="field">Role<select name="role"><?= $typed('create', 'role') === 'admin' ? str_replace('value="admin"', 'value="admin" selected', $roleOptions) : $roleOptions ?></select></label>
        <label class="field">Temporary password<input type="password" name="password" minlength="<?= MIN_PASSWORD ?>" autocomplete="new-password" required><small class="muted">At least <?= MIN_PASSWORD ?> characters. They can change it under My account.</small></label>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Add account</button></div>
      </form>
    </dialog>
    <dialog id="name-dialog" aria-labelledby="name-title"<?= $refused === 'name' ? ' data-open' : '' ?>>
      <h2 id="name-title">Edit name</h2><p class="muted" data-who><?= $refused === 'name' ? 'For ' . esc($typed('name', 'was')) : '' ?></p>
      <?= $reason('name') ?>
      <form method="post" class="dialog-form">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="name"><input type="hidden" name="id" value="<?= esc($typed('name', 'id')) ?>"><input type="hidden" name="was" value="<?= esc($typed('name', 'was')) ?>">
        <label class="field">Name<input name="name" maxlength="100" value="<?= esc($typed('name', 'name')) ?>" required><small class="muted">Used from now on. Earlier history keeps the old name.</small></label>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Save</button></div>
      </form>
    </dialog>
    <dialog id="role-dialog" aria-labelledby="role-title">
      <h2 id="role-title">Change role</h2><p class="muted" data-who></p>
      <form method="post" class="dialog-form">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="role"><input type="hidden" name="id" value="">
        <label class="field">New role<select name="role" required><option value="" disabled selected>Choose a role</option><?= $roleOptions ?><option value="superadmin">Super administrator: everything</option></select></label>
        <label class="field" data-promote hidden>Your own password<input type="password" name="current" autocomplete="current-password"><small class="muted">They will have full access: accounts, the security log and people who left.</small></label>
        <label class="check" data-demote hidden><input type="checkbox" name="demote" value="1">Remove super administrator access.</label>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Save role</button></div>
      </form>
    </dialog>
    <dialog id="reset-dialog" aria-labelledby="reset-title">
      <h2 id="reset-title">Reset password</h2><p class="muted" data-who></p>
      <form method="post" class="dialog-form">
        <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>"><input type="hidden" name="action" value="reset"><input type="hidden" name="id" value="">
        <label class="field">Temporary password<input type="password" name="password" minlength="<?= MIN_PASSWORD ?>" autocomplete="new-password" required><small class="muted">At least <?= MIN_PASSWORD ?> characters. They will be signed out.</small></label>
        <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Reset password</button></div>
      </form>
    </dialog>
  <?php endif; ?>
</main>
<dialog id="logout-dialog" aria-labelledby="logout-title">
  <form method="post" action="authentication/logout.php" class="dialog-form">
    <h2 id="logout-title">Log out?</h2>
    <p class="muted">You will need your password to sign in again.</p>
    <?= csrfField() ?>
    <div class="dialog-actions"><button type="button" class="button secondary" data-close>Cancel</button><button class="button primary">Log Out</button></div>
  </form>
</dialog>
<script src="frontend/app.js"></script>
</body>
</html>
