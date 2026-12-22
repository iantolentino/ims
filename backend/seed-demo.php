<?php
// Adds fictional sample records. Existing records are kept, and the same samples are never added twice.
//   php backend/seed-demo.php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/../database/connection.php';
require_once __DIR__ . '/records.php';
$db = db();
if ($db->query("SELECT 1 FROM assets WHERE asset_code='DEMO-A001' LIMIT 1")->fetchColumn()) { echo 'Demo data already added.' . PHP_EOL; exit; }
$assetNames = ['Laptop', 'Monitor', 'Desktop PC', 'Printer', 'Network switch', 'Wireless access point', 'Keyboard', 'Mouse', 'UPS', 'Projector', 'Server', 'IP phone', 'Webcam', 'Docking station', 'Scanner'];
$staff = ['Alex Santos', 'Jamie Cruz', 'Morgan Reyes', 'Sam Garcia', 'Taylor Ramos', 'Jordan Flores'];
$sites = ['Marisol', 'San Fernando'];
$departments = ['IT', 'Operations', 'Finance', 'Human Resources', 'Admin'];
$statuses = ['In use', 'In use', 'In use', 'In storage', 'Under repair', 'Retired'];
$supplies = ['Copy paper', 'Black toner', 'Blue pens', 'USB-C cables', 'Ethernet cable', 'AA batteries', 'Shipping labels', 'Cleaning wipes', 'HDMI cables', 'Notebooks', 'Staples', 'Printer ink'];
$products = ['Microsoft 365', 'Adobe Creative Cloud', 'Zoom Workplace', 'Endpoint security', 'Cloud backup', 'Project management', 'Password manager', 'Design software', 'VPN service', 'Domain registration', 'Cloud storage', 'Help desk', 'Analytics platform', 'Email security', 'Video conferencing'];
$notes = 'DEMO DATA — fictional sample record.';
$add = function (string $kind, array $data, string $detail, string $when) use ($db, $notes): int {
    $id = createRecord($db, $kind, ['notes' => $notes] + $data + array_fill_keys(array_keys(FIELDS[$kind]), ''));
    insertRow($db, 'events', [EVENT_LINKS[$kind] => $id, 'event_type' => 'Record', 'detail' => $detail, 'actor_name' => 'Demo data', 'created_at' => gmdate('Y-m-d H:i:s', strtotime($when))]);
    return $id;
};
saveTogether($db, function () use ($db, $add, $assetNames, $staff, $sites, $departments, $statuses, $supplies, $products) {
    for ($i = 1; $i <= 30; $i++) {
        $name = $assetNames[($i - 1) % 15];
        $status = $statuses[($i - 1) % 6];
        $id = $add('assets', ['asset_id' => sprintf('DEMO-A%03d', $i), 'serial' => sprintf('DEMO-SN-%05d', $i), 'name' => $name, 'category' => in_array($name, ['Laptop', 'Desktop PC', 'Server'], true) ? 'Computer' : 'Equipment', 'brand' => ['Dell', 'HP', 'Lenovo', 'Logitech', 'APC'][($i - 1) % 5], 'model' => 'Demo model ' . (100 + $i), 'specifications' => $name === 'Laptop' ? '16 GB RAM, 512 GB SSD' : 'Sample specifications', 'employee' => $status === 'In use' ? $staff[($i - 1) % 6] : '', 'department' => $departments[($i - 1) % 5], 'site' => $sites[($i - 1) % 2], 'room' => 'Room ' . (101 + $i % 8), 'status' => $status, 'condition' => $status === 'Under repair' ? 'Needs repair' : 'Good', 'purchase_cost' => (string)(3500 + $i * 1250), 'supplier' => 'Demo supplier', 'invoice' => sprintf('DEMO-PO-%04d', $i), 'warranty' => date('Y-m-d', strtotime(($i - 10) . ' months'))], 'Demo record created.', '-10 months');
        if ($i % 4) insertRow($db, 'events', ['asset_id' => $id, 'event_type' => 'Audit', 'detail' => 'Demo physical audit recorded.', 'actor_name' => 'Demo data', 'created_at' => gmdate('Y-m-d H:i:s', strtotime('-' . ($i % 9 + 1) . ' months'))]);
    }
    for ($i = 1; $i <= 24; $i++) {
        $quantity = (string)($i * 7 % 60);
        $add('supplies', ['sku' => sprintf('DEMO-S%03d', ($i - 1) % 12 + 1), 'name' => $supplies[($i - 1) % 12], 'category' => 'Office supplies', 'location' => $sites[intdiv($i - 1, 12)], 'quantity' => $quantity, 'reorder' => '12', 'supplier' => 'Demo supplier', 'unit_cost' => (string)(40 + $i * 8)], "Demo opening stock: $quantity", '-2 months');
    }
    for ($i = 1; $i <= 15; $i++) {
        $add('licenses', ['name' => $products[$i - 1] . ' (demo)', 'provider' => ['Microsoft', 'Adobe', 'Zoom', 'Example Software', 'Example Cloud'][($i - 1) % 5], 'seats' => (string)(20 + $i * 5), 'assigned' => (string)(10 + $i * 3), 'assignments' => 'Demo assignments; no real employees.', 'cost' => (string)(1000 + $i * 375), 'frequency' => $i % 2 ? 'Annual' : 'Monthly', 'renewal' => date('Y-m-d', strtotime(($i - 4) . ' months')), 'expiry' => date('Y-m-d', strtotime(($i - 3) . ' months')), 'documents' => 'Demo reference only'], 'Demo subscription created.', '-3 months');
    }
});
echo 'Added 30 assets, 24 supply records and 15 licenses.' . PHP_EOL;
