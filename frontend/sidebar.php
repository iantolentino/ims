<?php
// Shared sidebar. The including page must load the auth guard and set $active.
if (empty($user)) { http_response_code(404); exit; }

function navIcon(string $name): string {
    $paths = [
        'dashboard' => '<rect x="3" y="3" width="7" height="9" rx="1.5"/><rect x="14" y="3" width="7" height="5" rx="1.5"/><rect x="14" y="12" width="7" height="9" rx="1.5"/><rect x="3" y="16" width="7" height="5" rx="1.5"/>',
        'assets' => '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M8 20h8M12 16v4"/>',
        'supplies' => '<path d="M21 8v8l-9 5-9-5V8l9-5 9 5z"/><path d="M3 8l9 5 9-5M12 13v8"/>',
        'licenses' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>',
        'settings' => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/>',
        'view' => '<path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12z"/><circle cx="12" cy="12" r="3"/>',
        'edit' => '<path d="M4 20l1-4L16.5 4.5a2.1 2.1 0 0 1 3 3L8 19l-4 1zM14.5 6.5l3 3"/>',
        'delete' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/>',
        'role' => '<circle cx="9" cy="8" r="4"/><path d="M2 20c0-4 3-6 7-6 1 0 2 .1 2.8.4M14 18l2.5 2.5L21 16"/>',
        'merge' => '<path d="M6 4v4a4 4 0 0 0 4 4h8M6 20v-4a4 4 0 0 1 4-4M15 9l3 3-3 3"/>',
        'power' => '<path d="M12 3v9M6.4 6.4a8 8 0 1 0 11.2 0"/>',
        'restore' => '<path d="M4 10h10a5 5 0 0 1 0 10h-3M8 6l-4 4 4 4"/>',
        'logout' => '<path d="M10 4H5a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h5M16 8l4 4-4 4M20 12H9"/>',
    ];
    return '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}
function navLink(string $key, string $label, string $href, string $active): void {
    $current = $key === $active;
    echo '<a href="' . $href . '"' . ($current ? ' class="active" aria-current="page"' : '') . '>' . navIcon($key) . '<span>' . $label . '</span></a>';
}
$initials = '';
foreach (array_slice(preg_split('/\s+/', trim($user['display_name'])), 0, 2) as $part) {
    preg_match('/^./u', $part, $first);
    $initials .= strtoupper($first[0] ?? '');
}
?>
<aside class="appnav">
  <a class="appnav-brand" href="index.php"><img class="brandmark" src="frontend/mark.png" alt="" width="173" height="185"><span>Inventory<small>Management System</small></span></a>
  <nav aria-label="Main">
    <p>Workspace</p>
    <?php
    navLink('dashboard', 'Overview', 'index.php?page=dashboard', $active);
    navLink('assets', 'Assets', 'index.php?page=assets', $active);
    navLink('supplies', 'Supplies', 'index.php?page=supplies', $active);
    navLink('licenses', 'Licenses', 'index.php?page=licenses', $active);
    ?>
    <p>System</p>
    <?php navLink('settings', 'Settings', 'settings.php', $active); ?>
  </nav>
  <div class="appnav-user">
    <span class="avatar" aria-hidden="true"><?= esc($initials) ?></span>
    <span class="who"><strong><?= esc($user['display_name']) ?></strong><small><?= esc(ROLES[$user['role']] ?? $user['role']) ?></small></span>
    <button type="button" id="logout-open" aria-label="Log out" title="Log out"><?= navIcon('logout') ?></button>
  </div>
</aside>
<dialog id="logout-dialog" class="report-dialog" aria-labelledby="logout-title">
  <h2 id="logout-title">Log out?</h2>
  <p class="muted">Are you sure you want to log out?</p>
  <form method="post" action="authentication/logout.php" class="dialog-actions">
    <input type="hidden" name="csrf" value="<?= esc(csrf()) ?>">
    <button class="button primary">Log out</button>
    <button type="button" class="button secondary" id="logout-cancel">Cancel</button>
  </form>
</dialog>
