<?php
// Copies everything from the old SQLite prototype into an empty new database. The old file is only read.
//   php backend/import-prototype.php database/prototype.sqlite
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../database/connection.php';
require_once __DIR__ . '/records.php';
$file = $argv[1] ?? '';
if (!is_file($file)) { echo 'Give the path of the old database file.' . PHP_EOL; exit(1); }
$old = new PDO("sqlite:$file", null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::SQLITE_ATTR_OPEN_FLAGS => PDO::SQLITE_OPEN_READONLY]);
$rows = fn(string $sql) => $old->query($sql)->fetchAll(PDO::FETCH_ASSOC);
$db = db();
foreach (['accounts', 'assets', 'supply_stocks', 'licenses', 'events'] as $table) {
    if ($db->query("SELECT 1 FROM $table LIMIT 1")->fetchColumn()) { echo "The new database is not empty ($table). Nothing was copied." . PHP_EOL; exit(1); }
}
$notices = [];
$counts = saveTogether($db, function () use ($db, $rows, &$notices) {
    $people = [];
    foreach ($rows('SELECT * FROM accounts ORDER BY id') as $a) {
        insertRow($db, 'accounts', ['id' => $a['id'], 'username' => $a['username'], 'display_name' => $a['display_name'], 'password_hash' => $a['password_hash'], 'role' => $a['role'] === 'staff' ? 'support' : $a['role'], 'is_active' => $a['active'], 'session_version' => $a['session_version'], 'reset_requested_at' => $a['reset_requested'] ? gmdate('Y-m-d H:i:s') : null, 'disabled_at' => $a['disabled_at'], 'created_at' => $a['created_at']]);
        $people[$a['display_name'] . ' (' . $a['username'] . ')'] = $a['id'];
    }
    $map = [];
    $items = [];
    foreach ($rows('SELECT * FROM records ORDER BY deleted_at IS NOT NULL,id') as $r) { // active first, so they decide a shared item's name
        $kind = $r['kind'];
        $data = array_map(strval(...), array_intersect_key(json_decode($r['data'], true, 512, JSON_THROW_ON_ERROR) + array_fill_keys(array_keys(FIELDS[$kind]), ''), FIELDS[$kind]));
        $times = ['created_at' => $r['created_at'], 'updated_at' => $r['updated_at'], 'deleted_at' => $r['deleted_at']];
        try {
            if ($kind === 'supplies') {
                $item = array_intersect_key($data, array_flip(ITEM_FIELDS));
                $sku = mb_strtolower($item['sku']);
                if (!isset($items[$sku])) $items[$sku] = [insertRow($db, 'supply_items', columnValues($db, $kind, $item)), $item];
                elseif ($items[$sku][1] != $item) $notices[] = "SKU {$item['sku']}: \"{$item['name']}\" now shares the name and category of \"{$items[$sku][1]['name']}\".";
                $id = insertRow($db, 'supply_stocks', ['supply_item_id' => $items[$sku][0]] + columnValues($db, $kind, array_diff_key($data, $item)) + $times);
            } else $id = insertRow($db, TABLES[$kind], columnValues($db, $kind, $data) + $times);
        } catch (PDOException $e) {
            throw new RuntimeException("Old record {$r['id']} ($kind, {$data['name']}) does not fit: " . $e->getMessage());
        }
        $map[$r['id']] = [$kind, $id];
    }
    foreach ($rows('SELECT * FROM events ORDER BY id') as $e) {
        [$kind, $id] = $map[$e['record_id']];
        $event = [EVENT_LINKS[$kind] => $id, 'event_type' => $e['type'], 'detail' => $e['detail'], 'account_id' => $people[$e['actor'] ?? ''] ?? null, 'actor_name' => $e['actor'] ?? 'Not recorded', 'created_at' => $e['created_at']];
        if (in_array($e['type'], ['Receive', 'Issue', 'Adjustment'], true)) {
            if (preg_match('/\(quantity: (\d+) → (\d+)\)$/u', $e['detail'], $m)) [, $event['quantity_before'], $event['quantity_after']] = $m;
            else { $event['event_type'] = 'Note'; $event['detail'] = "{$e['type']}: {$e['detail']}"; $notices[] = "Old event {$e['id']} has no quantities, so it was kept as a note."; }
        }
        insertRow($db, 'events', $event);
    }
    $log = $rows('SELECT * FROM audit_log ORDER BY id');
    foreach ($log as $l) insertRow($db, 'audit_log', ['account_id' => $people[$l['actor']] ?? null, 'actor_name' => $l['actor'], 'action' => $l['action'], 'detail' => $l['detail'], 'ip_address' => $l['ip'], 'created_at' => $l['created_at']]);
    return [count($people), count($map), count($rows('SELECT id FROM events')), count($log)];
});
foreach ($notices as $notice) echo "Note: $notice" . PHP_EOL;
vprintf('Copied %d accounts, %d records, %d history entries and %d security log entries.' . PHP_EOL, $counts);
