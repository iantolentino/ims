<?php
// Adds fictional records for the unusual cases: shared names, long and accented names, every status,
// a full history, deleted records, low and empty stock. For development only: history cannot be removed again.
//   php backend/seed-cases.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../database/connection.php';
require_once __DIR__ . '/records.php';
if (!function_exists('actorName')) { function actorName(?array $who): string { return $who['display_name']; } } // the app's own needs a signed-in person
$db = db();
if ($db->query("SELECT 1 FROM assets WHERE asset_code='CASE-A01' LIMIT 1")->fetchColumn()) { echo 'Test cases already added.' . PHP_EOL; exit; }

$who = ['id' => null, 'display_name' => 'Test data', 'username' => 'seed'];
$add = function (string $kind, array $data) use ($db, $who): int {
    $id = createRecord($db, $kind, $data + ($kind === 'assets' ? ['status' => 'In storage'] : []) + ['notes' => 'TEST CASE: fictional record.'] + array_fill_keys(array_keys(FIELDS[$kind]), ''));
    addEvent($db, $kind, $id, 'Record', 'Created the record.', [], $who);
    return $id;
};
// One activity, saved the way the app saves it.
$act = function (string $kind, int $id, string $type, string $detail, array $changes = []) use ($db, $who): void {
    $old = findRecord($db, $kind, $id)['data'];
    if ($kind === 'supplies') {
        $after = (int)$changes['quantity'];
        updateRow($db, 'supply_stocks', $id, ['quantity' => $after]);
        addEvent($db, $kind, $id, $type, "$detail (quantity: {$old['quantity']} → $after)", [(int)$old['quantity'], $after], $who);
        return;
    }
    if ($changes) { changeRecord($db, $kind, $id, $changes); $detail .= ' (' . describeChanges($kind, $old, $changes) . ')'; }
    addEvent($db, $kind, $id, $type, $detail, [], $who);
};
$delete = function (string $kind, int $id) use ($db, $who): void {
    $db->prepare('UPDATE ' . TABLES[$kind] . ' SET deleted_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
    addEvent($db, $kind, $id, 'Deleted', 'Moved this record to deleted records.', [], $who);
};

saveTogether($db, function () use ($db, $add, $act, $delete) {
    foreach ([['Chris Villanueva', 'CASE-01'], ['Chris Villanueva', 'CASE-02'], ['Señora Peña-Ñuñez', null]] as [$name, $code]) insertRow($db, 'employees', ['full_name' => $name, 'employee_code' => $code]);
    insertRow($db, 'sites', ['name' => 'Closed branch (test)', 'is_active' => 0]);

    $laptop = $add('assets', ['asset_id' => 'CASE-A01', 'name' => 'Laptop with a full history', 'category' => 'Computer', 'site' => 'Test site A', 'room' => '101', 'purchase_cost' => '45999.75', 'warranty' => date('Y-m-d', strtotime('+30 days'))]);
    $act('assets', $laptop, 'Assignment', 'First holder', ['employee' => 'Chris Villanueva (CASE-01)', 'status' => 'In use']);
    $act('assets', $laptop, 'Repair', 'Broken screen', ['status' => 'Under repair']);
    $act('assets', $laptop, 'Return', 'Back from repair', ['employee' => '', 'status' => 'In storage']);
    $act('assets', $laptop, 'Transfer', 'Moved', ['site' => 'Test site B', 'room' => '202']);
    $act('assets', $laptop, 'Assignment', 'Second holder, same name', ['employee' => 'Chris Villanueva (CASE-02)', 'status' => 'In use']);
    $act('assets', $laptop, 'Audit', 'Seen in room 202');
    $add('assets', ['asset_id' => 'CASE-A02', 'name' => 'Shared printer', 'status' => 'In use', 'department' => 'Test department', 'warranty' => date('Y-m-d', strtotime('-1 day'))]);
    $add('assets', ['asset_id' => 'CASE-A03', 'name' => 'Tablet', 'status' => 'Lost', 'employee' => 'Señora Peña-Ñuñez']);
    $add('assets', ['asset_id' => 'CASE-A04', 'name' => 'Old monitor', 'status' => 'Retired', 'warranty' => '2020-02-29']);
    $add('assets', ['asset_id' => 'CASE-A05', 'name' => str_repeat('Very long name ', 13), 'specifications' => str_repeat('Long text. ', 180)]);
    $add('assets', ['asset_id' => 'CASE-A06', 'name' => 'Only the required fields', 'notes' => '']);
    $delete('assets', $add('assets', ['asset_id' => 'CASE-A07', 'name' => 'Deleted, and its ID used again']));
    $add('assets', ['asset_id' => 'CASE-A07', 'name' => 'Uses the ID of a deleted asset']);

    $paper = $add('supplies', ['sku' => 'CASE-S01', 'name' => 'Paper with movements', 'location' => 'Test site A', 'quantity' => '10', 'reorder' => '5', 'unit_cost' => '0.05']);
    $act('supplies', $paper, 'Receive', 'Delivery', ['quantity' => '60']);
    $act('supplies', $paper, 'Issue', 'Given out', ['quantity' => '25']);
    $act('supplies', $paper, 'Adjustment', 'Counted again', ['quantity' => '4']); // now low
    $add('supplies', ['sku' => 'CASE-S01', 'name' => 'Paper with movements', 'location' => 'Test site B', 'quantity' => '200', 'reorder' => '5']);
    $add('supplies', ['sku' => 'CASE-S02', 'name' => 'Out of stock, no reorder level', 'location' => 'Test site A', 'quantity' => '0']);
    $delete('supplies', $add('supplies', ['sku' => 'CASE-S03', 'name' => 'Deleted supply', 'location' => 'Test site A', 'quantity' => '3']));

    $plan = $add('licenses', ['name' => 'All seats taken (test)', 'provider' => 'Test provider', 'seats' => '5', 'assigned' => '4', 'cost' => '1999.99', 'frequency' => 'Annual', 'renewal' => date('Y-m-d', strtotime('-5 days'))]);
    $act('licenses', $plan, 'Assignment', 'Last seat', ['assigned' => '5']);
    $act('licenses', $plan, 'Renewal', 'Renewed for a year', ['renewal' => date('Y-m-d', strtotime('+360 days'))]);
    $act('licenses', $plan, 'Note', 'Contract filed');
    $add('licenses', ['name' => 'Overdue, seats unknown (test)', 'provider' => 'Test provider', 'renewal' => date('Y-m-d', strtotime('-40 days'))]);
    $delete('licenses', $add('licenses', ['name' => 'Deleted license (test)', 'provider' => 'Test provider']));

    // An account request to approve or reject. Nobody knows its password.
    if (!$db->query("SELECT 1 FROM accounts WHERE username='test.request'")->fetchColumn()) insertRow($db, 'accounts', ['username' => 'test.request', 'display_name' => 'Test account request', 'password_hash' => password_hash(bin2hex(random_bytes(20)), PASSWORD_DEFAULT)]);
});
echo 'Added 8 assets, 4 supply records, 3 licenses, 3 employees and 1 account request.' . PHP_EOL;
