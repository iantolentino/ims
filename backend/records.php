<?php
// Reads and saves assets, supplies and licenses. Pages use the field names below; this file knows the tables.
const FIELDS = [
    'assets' => ['asset_id' => 'Asset ID', 'serial' => 'Serial number', 'name' => 'Item name', 'category' => 'Category', 'brand' => 'Brand', 'model' => 'Model', 'specifications' => 'Specifications', 'employee' => 'Employee', 'department' => 'Department', 'site' => 'Site', 'room' => 'Room', 'status' => 'Status', 'condition' => 'Condition', 'purchase_cost' => 'Purchase cost', 'supplier' => 'Supplier', 'invoice' => 'Invoice / PO', 'warranty' => 'Warranty expiry', 'notes' => 'Notes'],
    'supplies' => ['sku' => 'Item ID / SKU', 'name' => 'Item name', 'category' => 'Category', 'location' => 'Location', 'quantity' => 'Quantity on hand', 'reorder' => 'Reorder level', 'supplier' => 'Supplier', 'unit_cost' => 'Unit cost', 'notes' => 'Notes'],
    'licenses' => ['name' => 'License / subscription', 'provider' => 'Provider', 'location' => 'Location / site', 'seats' => 'Total seats', 'assigned' => 'Assigned seats', 'assignments' => 'Assignments', 'cost' => 'Cost', 'frequency' => 'Billing frequency', 'renewal' => 'Renewal date', 'expiry' => 'Expiry date', 'documents' => 'Document reference', 'notes' => 'Notes'],
];
const COLUMNS = [
    'assets' => ['asset_id' => 'asset_code', 'serial' => 'serial_number', 'name' => 'name', 'category' => 'category_id', 'brand' => 'brand', 'model' => 'model', 'specifications' => 'specifications', 'employee' => 'employee_id', 'department' => 'department_id', 'site' => 'site_id', 'room' => 'room', 'status' => 'status', 'condition' => 'item_condition', 'purchase_cost' => 'purchase_cost', 'supplier' => 'supplier_id', 'invoice' => 'invoice_number', 'warranty' => 'warranty_expires_on', 'notes' => 'notes'],
    'supplies' => ['sku' => 'sku', 'name' => 'name', 'category' => 'category_id', 'location' => 'site_id', 'quantity' => 'quantity', 'reorder' => 'reorder_level', 'supplier' => 'supplier_id', 'unit_cost' => 'unit_cost', 'notes' => 'notes'],
    'licenses' => ['name' => 'name', 'provider' => 'provider_id', 'location' => 'site_id', 'seats' => 'seats_total', 'assigned' => 'seats_assigned', 'assignments' => 'assignment_notes', 'cost' => 'cost', 'frequency' => 'billing_frequency', 'renewal' => 'renews_on', 'expiry' => 'expires_on', 'documents' => 'document_reference', 'notes' => 'notes'],
];
const TABLES = ['assets' => 'assets', 'supplies' => 'supply_stocks', 'licenses' => 'licenses'];
const KIND_NAMES = ['assets' => ['asset', 'assets'], 'supplies' => ['supply', 'supplies'], 'licenses' => ['license', 'licenses']];
const EVENT_LINKS = ['assets' => 'asset_id', 'supplies' => 'supply_stock_id', 'licenses' => 'license_id'];
const ITEM_FIELDS = ['sku', 'name', 'category']; // of a supply: these describe the item, so all its sites share them
const LISTS = ['category' => 'categories', 'department' => 'departments', 'site' => 'sites', 'location' => 'sites', 'supplier' => 'suppliers', 'provider' => 'suppliers', 'employee' => 'employees'];
const MONEY_FIELDS = ['unit_cost', 'purchase_cost', 'cost'];
const WHEN_BLANK = ['quantity' => 0, 'assigned' => 0, 'status' => 'In storage']; // other blank fields are saved as NULL

function counted(int $n, string $one, string $many): string { return number_format($n) . ' ' . ($n === 1 ? $one : $many); }
// The number on the label: asset ID or SKU. Licenses have none.
function tagOf(string $kind, array $data): string { return match ($kind) { 'assets' => $data['asset_id'], 'supplies' => $data['sku'], 'licenses' => '' }; }
function recordName(string $kind, array $data): string { $tag = tagOf($kind, $data); return $data['name'] . ($tag !== '' ? " ($tag)" : ''); }

function nameColumn(string $list): string { return $list === 'employees' ? 'full_name' : 'name'; }
// The name as shown. Employees with a number get it added, for example: Ana Santos (E-012).
function labelSql(string $list): string { return $list === 'employees' ? "CONCAT(full_name,COALESCE(CONCAT(' (',employee_code,')'),''))" : 'name'; }
// Whether a name is offered in forms. People who left are not.
function shownSql(string $list): string { return $list === 'employees' ? '(is_active=1 AND left_on IS NULL)' : 'is_active'; }

function loadRecords(PDO $db, string $kind, string $where, array $values = []): array {
    $select = [];
    foreach (COLUMNS[$kind] as $field => $column) {
        $column = ($kind === 'supplies' && in_array($field, ITEM_FIELDS, true) ? 'i.' : 'r.') . $column;
        $list = LISTS[$field] ?? null;
        if ($list) $column = '(SELECT ' . labelSql($list) . " FROM $list WHERE id=$column)";
        elseif (in_array($field, MONEY_FIELDS, true)) $column = "CAST($column AS DECIMAL(19,2))";
        $select[] = "$column AS `$field`";
    }
    $lastAudit = $kind === 'assets' ? "(SELECT MAX(created_at) FROM events WHERE asset_id=r.id AND event_type='Audit')" : 'NULL';
    $q = $db->prepare("SELECT r.id AS _id,r.created_at AS _created,r.deleted_at AS _deleted,r.row_version AS _version,$lastAudit AS _audit," . implode(',', $select)
        . ' FROM ' . TABLES[$kind] . ' r' . ($kind === 'supplies' ? ' JOIN supply_items i ON i.id=r.supply_item_id' : '') . " WHERE $where ORDER BY r.id DESC");
    $q->execute($values);
    return array_map(fn($row) => [
        'id' => $row['_id'], 'kind' => $kind, 'created_at' => $row['_created'], 'deleted_at' => $row['_deleted'], 'version' => $row['_version'], 'last_audit' => $row['_audit'],
        'data' => array_map(strval(...), array_intersect_key($row, FIELDS[$kind])),
    ], $q->fetchAll(PDO::FETCH_ASSOC));
}
function activeRecords(PDO $db, string $kind): array { return loadRecords($db, $kind, 'r.deleted_at IS NULL'); }
function deletedRecords(PDO $db): array {
    $all = array_merge(...array_map(fn($kind) => loadRecords($db, $kind, 'r.deleted_at IS NOT NULL'), array_keys(FIELDS)));
    usort($all, fn($a, $b) => $b['deleted_at'] <=> $a['deleted_at']);
    return $all;
}
function findRecord(PDO $db, string $kind, int $id, bool $deleted = false): ?array {
    return loadRecords($db, $kind, 'r.id=? AND r.deleted_at IS ' . ($deleted ? 'NOT NULL' : 'NULL'), [$id])[0] ?? null;
}

// Names to suggest while typing.
function listNames(PDO $db, string $list): array {
    return $db->query('SELECT ' . labelSql($list) . " FROM $list WHERE " . shownSql($list) . ' ORDER BY ' . nameColumn($list))->fetchAll(PDO::FETCH_COLUMN);
}
// The id behind a typed name. A new name is added to its list.
function listId(PDO $db, string $list, string $name): int {
    $column = nameColumn($list);
    $find = function (string $what) use ($db, $list, $name): array {
        // Capital letters never matter. For people, accents do: Pena and Peña are different names.
        $q = $db->prepare("SELECT id," . shownSql($list) . ' AS is_active,' . ($list === 'employees' ? 'left_on' : 'NULL') . " AS left_on FROM $list WHERE " . ($list === 'employees' ? "LOWER($what) COLLATE utf8mb4_bin=LOWER(?)" : "$what=?"));
        $q->execute([$name]);
        return $q->fetchAll(PDO::FETCH_ASSOC);
    };
    $found = $find($column) ?: ($list === 'employees' ? $find(labelSql($list)) : []);
    // Brackets hold the employee number, so a mistyped number must not become a new person.
    if (!$found && $list === 'employees' && preg_match('/\([^()]*\)$/', $name)) throw new Exception("No employee matches \"$name\". Choose one from the suggestions, or ask an admin to add them under Settings, Lists.");
    if (!$found) return insertRow($db, $list, [$column => $name]);
    $shown = array_values(array_filter($found, fn($row) => $row['is_active']));
    if (!$shown) throw new Exception("\"$name\" is hidden. Choose another name, or ask " . ($found[0]['left_on'] ? 'a super administrator to show it again.' : 'an admin to show it again under Settings, Lists.'));
    if (count($shown) > 1) throw new Exception("More than one employee is named $name. Choose one from the suggestions, with the employee number.");
    return $shown[0]['id'];
}
function columnValues(PDO $db, string $kind, array $data): array {
    $values = [];
    foreach ($data as $field => $value) $values[COLUMNS[$kind][$field]] = $value === '' ? (WHEN_BLANK[$field] ?? null) : (isset(LISTS[$field]) ? listId($db, LISTS[$field], $value) : $value);
    return $values;
}
function insertRow(PDO $db, string $table, array $values): int {
    $db->prepare("INSERT INTO $table(" . implode(',', array_keys($values)) . ') VALUES(' . implode(',', array_fill(0, count($values), '?')) . ')')->execute(array_values($values));
    return (int)$db->lastInsertId();
}
function updateRow(PDO $db, string $table, int $id, array $values): void {
    if ($values) $db->prepare("UPDATE $table SET " . implode(',', array_map(fn($column) => "$column=?", array_keys($values))) . ' WHERE id=?')->execute([...array_values($values), $id]);
}

// Another active record with the same asset ID, or the same SKU at the same site.
function idIsTaken(PDO $db, string $kind, array $data, int $id): bool {
    if ($kind === 'licenses') return false;
    [$where, $values] = $kind === 'assets' ? ['r.asset_code=?', [$data['asset_id']]] : ['i.sku=? AND r.site_id=(SELECT id FROM sites WHERE name=?)', [$data['sku'], $data['location']]];
    return (bool)loadRecords($db, $kind, "$where AND r.deleted_at IS NULL AND r.id<>?", [...$values, $id]);
}

function createRecord(PDO $db, string $kind, array $data): int {
    if ($kind !== 'supplies') return insertRow($db, TABLES[$kind], columnValues($db, $kind, $data));
    $item = array_intersect_key($data, array_flip(ITEM_FIELDS));
    $stock = columnValues($db, $kind, array_diff_key($data, $item));
    $q = $db->prepare('SELECT i.id,i.name,(SELECT name FROM categories WHERE id=i.category_id) AS category,EXISTS(SELECT 1 FROM supply_stocks WHERE supply_item_id=i.id AND deleted_at IS NULL) AS in_use FROM supply_items i WHERE i.sku=?');
    $q->execute([$item['sku']]);
    $known = $q->fetch(PDO::FETCH_ASSOC);
    if (!$known) $itemId = insertRow($db, 'supply_items', columnValues($db, $kind, $item));
    else {
        $itemId = $known['id'];
        if (!$known['in_use']) updateRow($db, 'supply_items', $itemId, columnValues($db, $kind, $item));
        elseif (mb_strtolower($known['name']) !== mb_strtolower($item['name'])) throw new Exception("This SKU is already used for \"{$known['name']}\" at another site. Use the same name, or a different SKU.");
        elseif ($item['category'] !== '' && mb_strtolower((string)$known['category']) !== mb_strtolower($item['category'])) throw new Exception('This SKU already has the category "' . ($known['category'] ?? 'none') . '" at another site. Leave the category blank, or edit it there first.');
    }
    return insertRow($db, 'supply_stocks', ['supply_item_id' => $itemId] + $stock);
}

// Saves only the fields given. Raises the version, so older edit forms are refused.
function changeRecord(PDO $db, string $kind, int $id, array $changes): void {
    $item = $kind === 'supplies' ? array_intersect_key($changes, array_flip(ITEM_FIELDS)) : [];
    updateRow($db, TABLES[$kind], $id, columnValues($db, $kind, array_diff_key($changes, $item)));
    if ($item) {
        $q = $db->prepare('SELECT supply_item_id FROM supply_stocks WHERE id=?');
        $q->execute([$id]);
        $itemId = (int)$q->fetchColumn();
        if (isset($item['sku'])) {
            $q = $db->prepare('SELECT 1 FROM supply_items WHERE sku=? AND id<>?');
            $q->execute([$item['sku'], $itemId]);
            if ($q->fetchColumn()) throw new Exception('That SKU already belongs to another item, which may be in deleted records.');
        }
        updateRow($db, 'supply_items', $itemId, columnValues($db, $kind, $item));
        $q = $db->prepare('SELECT id FROM supply_stocks WHERE supply_item_id=? AND id<>? AND deleted_at IS NULL');
        $q->execute([$itemId, $id]);
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $other) {
            $db->prepare('UPDATE supply_stocks SET row_version=row_version+1 WHERE id=?')->execute([$other]);
            addEvent($db, $kind, $other, 'Record', 'Changed from another site: ' . implode('; ', array_map(fn($field, $value) => FIELDS[$kind][$field] . ' → ' . ($value !== '' ? $value : '(empty)'), array_keys($item), $item)));
        }
    }
    $db->prepare('UPDATE ' . TABLES[$kind] . ' SET row_version=row_version+1 WHERE id=?')->execute([$id]);
}
function changedFields(array $old, array $new): array { return array_filter($new, fn($value, $field) => $value !== ($old[$field] ?? null), ARRAY_FILTER_USE_BOTH); }
function describeChanges(string $kind, array $old, array $changes): string {
    return implode('; ', array_map(fn($field, $value) => FIELDS[$kind][$field] . ': ' . ($old[$field] !== '' ? $old[$field] : '(empty)') . ' → ' . ($value !== '' ? $value : '(empty)'), array_keys($changes), $changes));
}

// Asset events also keep who had it, where, and its status afterwards. Stock events keep the quantities.
function addEvent(PDO $db, string $kind, int $id, string $type, string $detail, array $quantities = [], ?array $who = null): int {
    $event = [EVENT_LINKS[$kind] => $id, 'event_type' => $type, 'detail' => $detail, 'account_id' => ($who ?? $GLOBALS['user'] ?? null)['id'] ?? null, 'actor_name' => actorName($who)];
    if ($quantities) [$event['quantity_before'], $event['quantity_after']] = $quantities;
    if ($kind === 'assets') {
        $q = $db->prepare('SELECT employee_id,site_id,status AS asset_status FROM assets WHERE id=?');
        $q->execute([$id]);
        $event += $q->fetch(PDO::FETCH_ASSOC);
    }
    return insertRow($db, 'events', $event);
}

// Every event with the record it belongs to. Add WHERE, ORDER BY and LIMIT.
const EVENT_SQL = "SELECT e.id,e.event_type AS type,e.detail,e.actor_name AS actor,e.created_at,e.quantity_before,e.quantity_after,
    CASE WHEN e.asset_id IS NOT NULL THEN 'assets' WHEN e.supply_stock_id IS NOT NULL THEN 'supplies' ELSE 'licenses' END AS kind,
    COALESCE(e.asset_id,e.supply_stock_id,e.license_id) AS record_id, COALESCE(a.name,i.name,l.name) AS name, COALESCE(a.asset_code,i.sku,p.name) AS ref,
    COALESCE(a.deleted_at,s.deleted_at,l.deleted_at) AS deleted_at
    FROM events e LEFT JOIN assets a ON a.id=e.asset_id LEFT JOIN supply_stocks s ON s.id=e.supply_stock_id LEFT JOIN supply_items i ON i.id=s.supply_item_id
    LEFT JOIN licenses l ON l.id=e.license_id LEFT JOIN suppliers p ON p.id=l.provider_id";
function findEvents(PDO $db, string $rest, array $values = []): PDOStatement {
    $q = $db->prepare(EVENT_SQL . ' ' . $rest);
    $q->setFetchMode(PDO::FETCH_ASSOC);
    $q->execute($values);
    return $q;
}
function loadEvents(PDO $db, string $rest, array $values = []): array { return findEvents($db, $rest, $values)->fetchAll(); }
