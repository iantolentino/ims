<?php
// Every page except sign-in and Settings. Saves what was sent, loads the records, then shows one page from frontend/pages.
require __DIR__ . '/../authentication/guard.php';
require_once __DIR__ . '/../frontend/parts.php';
require_once __DIR__ . '/../backend/logo.php';
$db = db();
$text = fn(string $key): string => typedText($_GET, $key);
$page = $text('page');
if (!in_array($page, ['dashboard', 'todo', 'find', ...array_keys(FIELDS)], true)) $page = 'dashboard';
$kind = isset(FIELDS[$page]) ? $page : null;
$posted = fn(string $key): string => typedText($_POST, $key);

// Where a form in To do or Locations goes back to. Only these pages, so a link cannot send people elsewhere.
function pageAfter(string $page, callable $text, string $record): string {
    if ($page === 'todo') return 'index.php?' . http_build_query(['page' => 'todo', 'group' => isset(JOB_GROUPS[$text('group')]) ? $text('group') : '']);
    if ($page === 'dashboard' && $text('tab') === 'locations') return 'index.php?' . http_build_query(['tab' => 'locations', 'site' => $text('site'), 'room' => $text('room')]);
    return $record;
}

$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') try {
    if (!hash_equals(csrf(), $posted('csrf'))) throw new Exception('Your session expired. Refresh and try again.');
    $k = $posted('kind');
    if (!isset(FIELDS[$k])) throw new Exception('Invalid list.');
    $id = (int)$posted('id');
    $action = isset($_POST['action']) ? $posted('action') : 'save';
    $type = $posted('event_type');
    if (!in_array($action, ['save', 'event', 'bulk', 'delete', 'restore'], true)) throw new Exception('Invalid action.');
    if ((in_array($action, ['delete', 'restore'], true) || $type === 'Delete') && !can($user, 'delete_records')) throw new Exception('You do not have permission to delete or restore records.');
    // A second click repeats the first answer instead of saving again.
    $once = $posted('once');
    if (in_array($action, ['save', 'event', 'bulk'], true)) {
        if (isset($_SESSION['sent'][$once])) { header('Location: ' . $_SESSION['sent'][$once]); exit; }
        if (!preg_match('/^[0-9a-f]{32}$/D', $once)) throw new Exception('This form is out of date. Refresh and try again.');
    }
    [$flash, $next] = saveTogether($db, function () use ($db, $k, $id, $action, $type, $page, $text): array {
        $list = "index.php?page=$k";
        if ($action === 'bulk') return [changeSeveral($db, $k, $type, $_POST), pageAfter($page, $text, $list)];
        $record = $id ? findRecord($db, $k, $id, $action === 'restore') : null;
        if (!$record && ($id || $action !== 'save')) throw new Exception('Record not found.');
        switch ($action) {
            case 'delete':
                deleteRecord($db, $k, $id);
                return ['Record deleted. It can be restored under Settings, Deleted records.', $list];
            case 'restore':
                restoreRecord($db, $k, $record);
                return ['Record restored.', "$list&view=$id"];
            case 'event':
                checkUpToDate($k, $type, $record, $_POST);
                recordActivity($db, $k, $record, $type, $_POST);
                return [ACTIVITY[$k][$type]['label'] . ' saved for ' . recordName($k, $record['data']) . '.', pageAfter($page, $text, "$list&view=$id")];
        }
        return ['Record saved.', "$list&view=" . saveRecord($db, $k, $record, $_POST)];
    });
    if ($once !== '') $_SESSION['sent'] = array_slice(($_SESSION['sent'] ?? []) + [$once => $next], -50, null, true);
    $_SESSION['flash'] = $flash;
    header("Location: $next");
    exit;
} catch (Throwable $e) {
    $error = userMessage($e);
    if ($posted('action') === 'restore') { $_SESSION['flash_error'] = $error; header('Location: settings.php?tab=deleted'); exit; }
}

$records = allRecords($db);
if ($page === 'find') {
    $query = $text('q');
    $wanted = mb_strtolower($query);
    $exact = $similar = [];
    foreach ($records as $k => $list) foreach ($list as $r) {
        if ($wanted !== '' && in_array($wanted, array_map(mb_strtolower(...), [tagOf($k, $r['data']), $r['data']['serial'] ?? '']), true)) $exact[] = ['page' => $k, 'view' => $r['id']];
        elseif (str_contains(searchText($r), $wanted)) $similar[$k] = true;
    }
    // One exact tag opens the record. Otherwise the first list with a match is searched.
    header('Location: index.php?' . http_build_query(count($exact) === 1 ? $exact[0] : ['page' => $exact[0]['page'] ?? array_key_first($similar) ?? 'assets', 'q' => $query]));
    exit;
}
$jobs = jobs($records);
$todoCount = count($jobs);

$view = $edit = null;
if ($kind) {
    $view = (int)$text('view') ? findRecord($db, $kind, (int)$text('view')) : null;
    $edit = (int)$text('edit') ? findRecord($db, $kind, (int)$text('edit')) : null;
}
$missing = $kind && $error === '' && (($text('view') !== '' && !$view) || ($text('edit') !== '' && !$edit));
$isForm = $kind && ($edit || isset($_GET['new']));
$file = $isForm ? 'form' : ($kind ? 'list' : ($page === 'dashboard' ? ($text('tab') === 'locations' ? 'locations' : 'overview') : $page));
$title = $kind ? PAGE_TITLES[$kind] : ['dashboard' => 'Overview', 'todo' => 'To do'][$page];
$active = $page === 'todo' ? 'dashboard' : $page; // To do is a tab of the Overview
$flash = $_SESSION['flash'] ?? '';
unset($_SESSION['flash']);
// A refused form is shown again with what was typed, and the reason inside it.
$refused = $error !== '' && in_array($posted('action'), ['event', 'bulk'], true) && $posted('kind') === $kind && isset(ACTIVITY[$kind][$posted('event_type')]) ? $_POST : null;
?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width,initial-scale=1">
<title><?= $title ?> | Inventory Management System</title>
<script src="frontend/theme.js"></script>
<link rel="icon" type="image/png" href="frontend/favicon.png">
<link rel="stylesheet" href="frontend/style.css">
</head>
<body>
<?php require __DIR__ . '/../frontend/shell.php'; ?>
<main id="main" class="page-<?= $file ?>">
  <?= backupWarning($backupFailed, $user) ?>
  <?php if ($error && !$refused): ?><div class="notice error" role="alert"><?= esc($error) ?></div><?php endif; ?>
  <?php if ($missing): ?><div class="notice error" role="alert">This record was deleted or does not exist.</div><?php endif; ?>
  <?php require __DIR__ . "/../frontend/pages/$file.php"; ?>
</main>
<?php if ($flash): ?><div class="toast" role="status"><?= esc($flash) ?></div><?php endif; ?>
<script src="frontend/app.js"></script>
</body>
</html>
