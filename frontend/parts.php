<?php
// The small pieces every page is built from: icons, status labels, bars, form fields and record details.
require_once __DIR__ . '/../backend/changes.php';
require_once __DIR__ . '/../backend/todo.php';

const PAGE_TITLES = ['assets' => 'Assets', 'supplies' => 'Supplies', 'licenses' => 'Licenses'];
// How a record's fields are grouped, in its form and in its details.
const SECTIONS = [
    'assets' => ['Item' => ['asset_id', 'name', 'category', 'brand', 'model', 'serial', 'specifications'], 'Assignment' => ['status', 'employee', 'department', 'site', 'room', 'condition'], 'Purchase' => ['purchase_cost', 'supplier', 'invoice', 'warranty', 'notes']],
    'supplies' => ['Item' => ['sku', 'name', 'category'], 'Stock' => ['location', 'quantity', 'reorder'], 'Purchase' => ['supplier', 'unit_cost', 'notes']],
    'licenses' => ['Subscription' => ['name', 'provider', 'location', 'cost', 'frequency', 'renewal', 'expiry'], 'Seats' => ['seats', 'assigned', 'assignments'], 'Documents' => ['documents', 'notes']],
];
const TONES = [
    'good' => ['In storage', 'In stock', 'Active', 'Shown'], 'info' => ['In use'], 'warn' => ['Under repair', 'Low stock', 'Renews soon', 'Expires soon', 'Pending', 'Reset requested', 'Can be removed'],
    'bad' => ['Lost', 'Out of stock', 'Overdue', 'Expired'], 'off' => ['Retired', 'Deactivated', 'Hidden'],
];
const NOT_SET = '__unassigned__'; // in a link or filter, for records where the field is blank
const EVENT_ICONS = ['Record' => 'edit', 'Deleted' => 'delete', 'Restored' => 'return'];

function icon(string $name): string {
    $paths = [
        'dashboard' => '<path d="M4 11l8-7 8 7v9h-5v-6H9v6H4z"/>',
        'assets' => '<rect x="3" y="4" width="18" height="12" rx="1.5"/><path d="M8 20h8M12 16v4"/>', 'supplies' => '<path d="M21 8v8l-9 5-9-5V8l9-5zM3 8l9 5 9-5M12 13v8"/>',
        'licenses' => '<circle cx="8" cy="15" r="4"/><path d="M11 12l9-9M16 7l3 3"/>', 'activity' => '<path d="M4 7h13l-3-3M20 17H7l3 3"/>',
        'settings' => '<path d="M4 6h9M17 6h3M4 12h3M11 12h9M4 18h11M19 18h1"/><circle cx="15" cy="6" r="2"/><circle cx="9" cy="12" r="2"/><circle cx="17" cy="18" r="2"/>',
        'search' => '<circle cx="11" cy="11" r="7"/><path d="M16 16l5 5"/>', 'scan' => '<path d="M3 8V4h4M17 4h4v4M21 16v4h-4M7 20H3v-4M7 8v8M10 8v8M13 8v8M17 8v8"/>',
        'add' => '<path d="M12 5v14M5 12h14"/>', 'edit' => '<path d="M4 20l1-4L16.5 4.5a2.1 2.1 0 0 1 3 3L8 19z"/>', 'delete' => '<path d="M4 7h16M9 7V4h6v3M6 7l1 13h10l1-13M10 11v5M14 11v5"/>',
        'export' => '<path d="M12 4v11M8 11l4 4 4-4M4 20h16"/>', 'image' => '<rect x="3" y="4" width="18" height="16" rx="1.5"/><circle cx="8.5" cy="9.5" r="1.5"/><path d="M4 18l5-5 4 4 3-3 4 4"/>',
        'close' => '<path d="M6 6l12 12M18 6L6 18"/>', 'next' => '<path d="M9 5l7 7-7 7"/>', 'back' => '<path d="M15 5l-7 7 7 7"/>', 'list' => '<path d="M4 6h16M4 12h16M4 18h16"/>',
        'assign' => '<circle cx="9" cy="8" r="4"/><path d="M2 20c0-4 3-6 7-6 2 0 3.7.5 5 1.5M15 18h7M19 15l3 3-3 3"/>', 'return' => '<path d="M4 10h11a5 5 0 0 1 0 10h-4M8 6l-4 4 4 4"/>',
        'transfer' => '<path d="M3 7h13v10H3zM16 10h3l2 3v4h-5M7 20a2 2 0 1 0 0-4 2 2 0 0 0 0 4zM18 20a2 2 0 1 0 0-4 2 2 0 0 0 0 4z"/>', 'repair' => '<path d="M14 7a4 4 0 0 1 5-4l-2.5 2.5 2 2L21 5a4 4 0 0 1-5 5l-8 8a2 2 0 0 1-3-3z"/>',
        'audit' => '<rect x="5" y="4" width="14" height="17" rx="1.5"/><path d="M9 4V2.5h6V4M8.5 13l2.5 2.5 4.5-5"/>', 'receive' => '<path d="M12 3v11M8 10l4 4 4-4M4 15v5h16v-5"/>', 'issue' => '<path d="M12 14V3M8 7l4-4 4 4M4 15v5h16v-5"/>',
        'count' => '<path d="M5 4v16M9 4v16M13 4v16M17 4v16M3 16L20 8"/>', 'seats' => '<circle cx="8" cy="9" r="3"/><circle cx="17" cy="9" r="2.5"/><path d="M2 19c0-3 2.5-5 6-5s6 2 6 5M16 14c3 0 5 1.5 5 4"/>',
        'renew' => '<path d="M20 11a8 8 0 0 0-14-4L4 9M4 4v5h5M4 13a8 8 0 0 0 14 4l2-2M20 20v-5h-5"/>', 'note' => '<path d="M5 3h10l4 4v14H5zM9 10h6M9 14h6"/>', 'warranty' => '<path d="M12 3l8 3v6c0 5-3.5 8-8 9-4.5-1-8-4-8-9V6zM8.5 12l2.5 2.5 4.5-5"/>',
        'warn' => '<path d="M12 3l10 18H2zM12 10v5M12 18v.5"/>', 'pin' => '<path d="M12 21s7-6 7-12a7 7 0 0 0-14 0c0 6 7 12 7 12z"/><circle cx="12" cy="9" r="2.5"/>',
        'role' => '<circle cx="9" cy="8" r="4"/><path d="M2 20c0-4 3-6 7-6 1 0 2 .1 2.8.4M14 18l2.5 2.5L21 16"/>', 'merge' => '<path d="M6 4v4a4 4 0 0 0 4 4h8M6 20v-4a4 4 0 0 1 4-4M15 9l3 3-3 3"/>',
        'person' => '<circle cx="9" cy="8" r="4"/><path d="M2 20c0-4 3-6 7-6s7 2 7 6M17 10h5"/>',
        'power' => '<path d="M12 3v9M6.4 6.4a8 8 0 1 0 11.2 0"/>',
        'laptop' => '<rect x="4" y="5" width="16" height="10" rx="1"/><path d="M2 19h20l-2-4H4z"/>', 'printer' => '<path d="M7 9V3h10v6M7 17H4V9h16v8h-3M7 14h10v7H7z"/>',
        'network' => '<rect x="3" y="12" width="18" height="7" rx="1"/><path d="M7 15.5h.01M11 15.5h.01M8 8a6 6 0 0 1 8 0M12 12v-1"/>', 'phone' => '<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>', 'chair' => '<path d="M7 3h10v9H7zM5 12h14v3H5zM7 15v6M17 15v6"/>',
    ];
    return '<svg class="ico" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">' . $paths[$name] . '</svg>';
}
// Categories are typed by people, so the picture is guessed from the words. Unknown ones get the general picture.
function recordIcon(string $kind, array $data): string {
    if ($kind !== 'assets') return $kind;
    foreach (['laptop' => 'laptop|notebook', 'printer' => 'printer|scanner|copier', 'network' => 'router|switch|network|modem|access point', 'phone' => 'phone|tablet|mobile', 'chair' => 'chair|desk\b|table\b|furniture|cabinet'] as $name => $words) {
        if (preg_match("/\\b(?:$words)/i", $data['name'] . ' ' . $data['category'])) return $name;
    }
    return 'assets';
}

function money(string|float $amount): string { return $amount === '' ? '—' : '₱' . preg_replace('/\.00$/', '', number_format((float)$amount, 2)); }
function shown(string $value): string { return $value === '' ? '—' : esc($value); }
function csrfField(): string { return '<input type="hidden" name="csrf" value="' . esc(csrf()) . '">'; }
// Each form carries its own number, so a double click saves once.
function onceField(): string { return '<input type="hidden" name="once" value="' . bin2hex(random_bytes(16)) . '">'; }

// Shown on every page to the people who can do something about it.
function backupWarning(bool $failed, array $user): string {
    if (!$failed || !can($user, 'view_logs')) return '';
    return '<div class="notice error" role="alert">Today\'s backup could not be saved. Check that the disk is not full and that the app can write to the backups folder. The reason is in logs/app.log.</div>';
}

// Status is always a word. Color only supports it.
function badge(string $text): string {
    foreach (TONES as $tone => $words) if (in_array($text, $words, true)) break;
    return "<span class=\"badge $tone\">" . esc($text) . '</span>';
}
function stockTone(array $data): string { return ['Out of stock' => 'bad', 'Low stock' => 'warn'][statusOf('supplies', $data)] ?? 'good'; }
// The bar is the stock on hand. The small line marks the reorder level.
function stockBar(array $data): string {
    [$quantity, $reorder] = [(int)$data['quantity'], (int)$data['reorder']];
    $full = max($reorder * 3, $quantity, 1);
    $label = "$quantity on hand" . ($data['reorder'] !== '' ? ", reorder at $reorder" : '');
    return '<span class="level ' . stockTone($data) . "\" role=\"img\" aria-label=\"$label\"><i style=\"width:" . round($quantity / $full * 100) . '%"></i>' . ($data['reorder'] !== '' ? '<b style="left:' . round($reorder / $full * 100) . '%"></b>' : '') . '</span>';
}
function seatBar(array $data): string {
    [$used, $seats] = [(int)$data['assigned'], (int)$data['seats']];
    if (!$seats) return '';
    return '<span class="level ' . ($used >= $seats ? 'warn' : 'info') . "\" role=\"img\" aria-label=\"$used of $seats seats used\"><i style=\"width:" . round($used / $seats * 100) . '%"></i></span>';
}
function seatsUsed(array $data): string { return $data['assigned'] . ($data['seats'] !== '' ? " of {$data['seats']}" : ''); }

// A picture, the name, and the tag under it.
function itemCell(string $kind, array $record): string {
    $data = $record['data'];
    return "<a class=\"itemname\" href=\"index.php?page=$kind&amp;view={$record['id']}\"><span class=\"thumb\">" . icon(recordIcon($kind, $data)) . '</span><span><strong>' . esc($data['name']) . '</strong><small' . ($kind === 'licenses' ? '>' . esc($data['provider']) : ' class="mono">' . esc(tagOf($kind, $data))) . '</small></span></a>';
}
function placeOf(string $kind, array $data): string { return $kind === 'assets' ? $data['site'] : $data['location']; }

// A Code 39 barcode, which most scanners read. Tags with other characters, or very long ones, get no barcode.
function barcode(string $text): string {
    $codes = array_combine(str_split('0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. $/+%*'), ['000110100', '100100001', '001100001', '101100000', '000110001', '100110000', '001110000', '000100101', '100100100', '001100100',
        '100001001', '001001001', '101001000', '000011001', '100011000', '001011000', '000001101', '100001100', '001001100', '000011100', '100000011', '001000011', '101000010', '000010011', '100010010', '001010010', '000000111', '100000110', '001000110', '000010110',
        '110000001', '011000001', '111000000', '010010001', '110010000', '011010000', '010000101', '110000100', '011000100', '010101000', '010100010', '010001010', '000101010', '010010100']);
    $text = strtoupper($text);
    if (!preg_match('~^[0-9A-Z. $/+%-]{1,20}$~D', $text)) return '';
    [$x, $bars] = [0, ''];
    foreach (str_split("*$text*") as $letter) {
        foreach (str_split($codes[$letter]) as $i => $wide) {
            $width = $wide === '1' ? 3 : 1;
            if ($i % 2 === 0) $bars .= "<rect x=\"$x\" width=\"$width\" height=\"40\"/>";
            $x += $width;
        }
        $x++;
    }
    return '<svg class="barcode" viewBox="0 0 ' . ($x - 1) . ' 40" preserveAspectRatio="none" role="img" aria-label="Barcode ' . esc($text) . "\">$bars</svg>";
}

// The buttons for what can be done with a record now.
function activityButtons(string $kind, array $data, string $look = 'primary'): string {
    $html = '';
    foreach (ACTIVITY[$kind] as $type => $rule) {
        if (!activityFits($kind, $type, $data)) continue;
        $html .= "<button type=\"button\" class=\"button $look\" data-do=\"$type\">" . icon($rule['icon']) . "{$rule['label']}</button>";
        $look = 'secondary';
    }
    return $html;
}
// What app.js needs to know about a record to open its menu and forms.
function recordAttributes(string $kind, array $record): string {
    $data = $record['data'];
    $fits = array_filter(array_keys(ACTIVITY[$kind]), fn($type) => activityFits($kind, $type, $data));
    $about = match ($kind) {
        'assets' => $data['employee'] !== '' ? "with {$data['employee']}" : strtolower($data['status']),
        'supplies' => "{$data['quantity']} on hand at {$data['location']}",
        'licenses' => seatsUsed($data) . ' seats used',
    };
    return ' data-id="' . (int)$record['id'] . '" data-stamp="' . esc($record['version']) . '" data-name="' . esc(recordName($kind, $data)) . '" data-about="' . esc($about) . '" data-quantity="' . esc($data['quantity'] ?? '') . '" data-fits="' . implode(' ', $fits) . '"';
}

// One form field, with its label.
function fieldInput(string $kind, string $key, string $value, bool $required, string $extra = ''): string {
    $label = '<span>' . esc(FIELDS[$kind][$key]) . ($required ? '' : ' <em>(optional)</em>') . '</span>';
    $must = $required ? ' required' : '';
    if (in_array($key, LONG_FIELDS, true)) return "<label class=\"field wide\"$extra>$label<textarea name=\"$key\" rows=\"2\" maxlength=\"2000\">" . esc($value) . '</textarea></label>';
    if ($key === 'status') return "<label class=\"field\"$extra><span>Status</span><select name=\"status\">" . implode('', array_map(fn($status) => '<option' . ($status === $value ? ' selected' : '') . ">$status</option>", STATUSES)) . '</select></label>';
    $type = in_array($key, DATE_FIELDS, true) ? 'type="date"' : (in_array($key, WHOLE_FIELDS, true) ? 'type="number" min="0" step="1"' : (in_array($key, MONEY_FIELDS, true) ? 'type="number" min="0" step="0.01"' : 'maxlength="200"'));
    return "<label class=\"field\"$extra>$label<input name=\"$key\" $type" . (isset(LISTS[$key]) ? ' list="' . LISTS[$key] . '"' : '') . "$must value=\"" . esc($value) . '"></label>';
}
// The fields one activity asks for.
function activityFields(string $kind, string $type, array $typed, string $extra = ''): string {
    return implode('', array_map(fn($key) => fieldInput($kind, $key, typedText($typed, $key), !in_array($key, MAY_BE_BLANK, true), $extra), ACTIVITY[$kind][$type]['ask']));
}
// Names to suggest while typing in the fields above.
function suggestions(PDO $db, string $kind): string {
    $html = '';
    foreach (array_unique(array_intersect_key(LISTS, FIELDS[$kind])) as $list) $html .= "<datalist id=\"$list\">" . implode('', array_map(fn($name) => '<option value="' . esc($name) . '">', listNames($db, $list))) . '</datalist>';
    return $html;
}

function fieldList(string $kind, array $record, array $keys): string {
    $data = $record['data'];
    $html = '';
    foreach ($keys as $key) {
        $value = $data[$key];
        $text = match (true) { $key === 'status' => badge($value), in_array($key, MONEY_FIELDS, true) => money($value), in_array($key, DATE_FIELDS, true) => niceDate($value), default => shown($value) };
        $html .= '<div><dt>' . esc(FIELDS[$kind][$key]) . "</dt><dd>$text</dd></div>";
    }
    return "<dl class=\"fields\">$html</dl>";
}
function historyList(array $events, bool $named = false): string {
    if (!$events) return '<p class="muted pad">Nothing recorded yet.</p>';
    $html = '';
    foreach ($events as $event) {
        $label = ACTIVITY[$event['kind']][$event['type']] ?? null;
        $name = '<strong>' . esc($event['name']) . '</strong>';
        if ($named && !$event['deleted_at']) $name = "<a href=\"index.php?page={$event['kind']}&amp;view={$event['record_id']}\">$name</a>";
        $ref = $event['ref'] !== null ? ' <small class="mono">' . esc($event['ref']) . '</small>' : '';
        $change = $event['quantity_after'] === null ? 0 : $event['quantity_after'] - $event['quantity_before'];
        $html .= '<li><span class="evt">' . icon($label['icon'] ?? EVENT_ICONS[$event['type']] ?? 'edit') . '</span><div>'
            . ($named ? '<div>' . $name . $ref . ($event['deleted_at'] ? ' <span class="muted">(deleted)</span>' : '') . '</div>' : '') . '<b>' . esc($label['label'] ?? $event['type']) . ':</b> ' . esc($event['detail'])
            . '<small>' . esc($event['actor']) . ' · ' . esc(philippineTime($event['created_at'])) . '</small></div>'
            . ($event['quantity_after'] !== null ? '<span class="delta">' . ($change < 0 ? '−' : '+') . number_format(abs($change)) . '<small>' . number_format($event['quantity_after']) . ' left</small></span>' : '') . '</li>';
    }
    return "<ol class=\"history\">$html</ol>";
}

// The three tabs of the Overview. $current is the page file being shown.
function overviewTabs(string $current, int $todoCount): string {
    $html = '';
    foreach (['overview' => ['Summary', ''], 'todo' => ['To do', '?page=todo'], 'locations' => ['Locations', '?tab=locations']] as $file => [$label, $query]) {
        $html .= "<a href=\"index.php$query\"" . ($file === $current ? ' aria-current="page"' : '') . ">$label" . ($file === 'todo' && $todoCount ? " <span class=\"n\">$todoCount</span>" : '') . '</a>';
    }
    return "<nav class=\"tabs\" aria-label=\"Overview\">$html</nav>";
}

// ---- Record tables ----
function searchText(array $record): string { return mb_strtolower(implode(' ', $record['data'])); }
// The columns of each list: heading, what is shown, what it sorts by, and whether it is a number.
function columns(string $kind): array {
    $value = fn(string $key) => fn(array $r) => $r['data'][$key];
    $holder = fn(array $r) => $r['data']['employee'] ?: $r['data']['department'];
    $filled = fn(array $r) => (int)$r['data']['quantity'] / max(1, (int)$r['data']['reorder']);
    return match ($kind) {
        'assets' => [
            'name' => ['Asset', fn($r) => itemCell('assets', $r), $value('name'), false],
            'status' => ['Status', fn($r) => badge($r['data']['status']), $value('status'), false],
            'employee' => ['Assigned to', fn($r) => shown($holder($r)), $holder, false],
            'place' => ['Location', fn($r) => shown($r['data']['site']) . '<small>' . esc($r['data']['room']) . '</small>', fn($r) => $r['data']['site'] . ' ' . $r['data']['room'], false],
            'audit' => ['Last audit', fn($r) => (lastAudit($r) ? niceDate(lastAudit($r)) : 'Never') . (auditDue($r) ? '<small class="warn">Audit due</small>' : ''), lastAudit(...), false],
            'cost' => ['Cost', fn($r) => money($r['data']['purchase_cost']), $value('purchase_cost'), true],
        ],
        'supplies' => [
            'name' => ['Item', fn($r) => itemCell('supplies', $r), $value('name'), false],
            'status' => ['Status', fn($r) => badge(statusOf('supplies', $r['data'])), fn($r) => statusOf('supplies', $r['data']), false],
            'level' => ['Stock level', fn($r) => stockBar($r['data']), $filled, true],
            'quantity' => ['On hand', fn($r) => '<strong>' . number_format((int)$r['data']['quantity']) . '</strong>' . ($r['data']['reorder'] !== '' ? '<small>Reorder at ' . number_format((int)$r['data']['reorder']) . '</small>' : ''), $value('quantity'), true],
            'place' => ['Location', fn($r) => shown($r['data']['location']), $value('location'), false],
            'cost' => ['Unit cost', fn($r) => money($r['data']['unit_cost']), $value('unit_cost'), true],
        ],
        'licenses' => [
            'name' => ['License', fn($r) => itemCell('licenses', $r), $value('name'), false],
            'status' => ['Status', fn($r) => badge(statusOf('licenses', $r['data'])), fn($r) => statusOf('licenses', $r['data']), false],
            'used' => ['Seats used', fn($r) => esc(seatsUsed($r['data'])) . seatBar($r['data']), fn($r) => (int)$r['data']['assigned'] / max(1, (int)$r['data']['seats']), true],
            'renewal' => ['Renews', fn($r) => niceDate($r['data']['renewal']), $value('renewal'), false],
            'cost' => ['Cost', fn($r) => money($r['data']['cost']) . '<small>' . esc($r['data']['frequency']) . '</small>', $value('cost'), true],
        ],
    };
}
// With $tools, rows can be selected and have a menu. $open is the record shown beside the list.
function recordTable(string $kind, array $records, array $only = [], bool $tools = false, int $open = 0): string {
    $columns = $only ? array_intersect_key(columns($kind), array_flip($only)) : columns($kind);
    $right = ['cost', 'quantity'];
    $html = '<div class="tablebox"><table class="records"><thead><tr>' . ($tools ? '<th class="pick"><label><input type="checkbox" id="pick-page" aria-label="Select all on this page"></label></th>' : '');
    foreach ($columns as $key => [$label, , , $number]) $html .= "<th class=\"col-$key" . (in_array($key, $right, true) ? ' num' : '') . '"><button type="button" data-sort' . ($number ? '="number"' : '') . ">$label</button></th>";
    $html .= ($tools ? '<th class="rowtools"><span class="sr">Actions</span></th>' : '') . '</tr></thead><tbody>';
    foreach ($records as $r) {
        $d = $r['data'];
        $html .= '<tr data-row data-search="' . esc(searchText($r)) . '" data-created="' . esc($r['created_at']) . '" data-status="' . esc(statusOf($kind, $d)) . '" data-location="' . esc(placeOf($kind, $d)) . '" data-group="' . esc($d[$kind === 'licenses' ? 'provider' : 'category']) . '"' . recordAttributes($kind, $r) . ((int)$r['id'] === $open ? ' class="on"' : '') . '>';
        if ($tools) $html .= '<td class="pick"><label><input type="checkbox" aria-label="Select ' . esc($d['name']) . '"></label></td>';
        foreach ($columns as $key => [$label, $cell, $sort]) $html .= "<td class=\"col-$key" . (in_array($key, $right, true) ? ' num' : '') . "\" data-label=\"$label\" data-value=\"" . esc($sort($r)) . '"><div>' . $cell($r) . '</div></td>';
        if ($tools) $html .= '<td class="rowtools"><button type="button" class="icon-button" data-menu aria-haspopup="menu" data-tip="Actions" aria-label="Actions for ' . esc($d['name']) . '">' . icon('edit') . '</button></td>';
        $html .= '</tr>';
    }
    return $html . '</tbody></table></div>';
}
