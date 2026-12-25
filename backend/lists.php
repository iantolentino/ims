<?php
// Changes to the shared lists: employees, sites, departments, categories and suppliers.
require_once __DIR__ . '/records.php';
const LIST_TITLES = ['employees' => 'Employees', 'sites' => 'Sites', 'departments' => 'Departments', 'categories' => 'Categories', 'suppliers' => 'Suppliers & providers'];
// Where each list is used, as [table, column]. History is left out: it keeps the name as it was chosen.
const LIST_USES = [
    'employees' => [['assets', 'employee_id']],
    'sites' => [['assets', 'site_id'], ['supply_stocks', 'site_id'], ['licenses', 'site_id']],
    'departments' => [['assets', 'department_id']],
    'categories' => [['assets', 'category_id'], ['supply_items', 'category_id']],
    'suppliers' => [['assets', 'supplier_id'], ['supply_stocks', 'supplier_id'], ['licenses', 'provider_id']],
];

function listRows(PDO $db, string $list): array {
    $uses = implode('+', array_map(fn($use) => "(SELECT COUNT(*) FROM {$use[0]} WHERE {$use[1]}=l.id" . ($use[0] === 'supply_items' ? '' : ' AND deleted_at IS NULL') . ')', LIST_USES[$list]));
    [$code, $left, $where] = $list === 'employees' ? ['employee_code', 'left_on', 'WHERE removed_at IS NULL'] : ['NULL', 'NULL', ''];
    $shown = shownSql($list);
    return $db->query('SELECT id,' . nameColumn($list) . " AS name,$code AS code," . labelSql($list) . " AS label,$shown AS is_active,$left AS left_on,$uses AS uses FROM $list l $where ORDER BY " . nameColumn($list) . ',id')->fetchAll(PDO::FETCH_ASSOC);
}
function listEntry(PDO $db, string $list, int $id): array {
    foreach (listRows($db, $list) as $row) if ($row['id'] === $id) return $row;
    throw new Exception('That name was not found.');
}
// Edit forms opened before a name changed are refused, so they cannot bring the old name back.
function raiseVersions(PDO $db, string $list, int $id): void {
    foreach (LIST_USES[$list] as [$table, $column]) {
        $where = $table === 'supply_items' ? "supply_item_id IN (SELECT id FROM supply_items WHERE $column=?)" : "$column=?";
        $db->prepare('UPDATE ' . ($table === 'supply_items' ? 'supply_stocks' : $table) . " SET row_version=row_version+1 WHERE $where")->execute([$id]);
    }
}

// Adds a name (id 0) or changes one. $was is the name on the page, so an old page cannot undo a newer change.
function saveListName(PDO $db, string $list, int $id, string $name, string $code, string $was = ''): string {
    $limit = $list === 'employees' ? 140 : 200; // leaves room for the employee number
    if ($name === '' || mb_strlen($name) > $limit) throw new Exception("Enter a name of up to $limit characters.");
    if (mb_strlen($code) > 50) throw new Exception('Employee numbers have up to 50 characters.');
    $old = $id ? listEntry($db, $list, $id) : null;
    if ($old && $was !== $old['label']) throw new Exception("This name was changed to {$old['label']} after you opened the page, so nothing was saved. Check it, then try again.");
    $others = array_filter(listRows($db, $list), fn($row) => $row['id'] !== $id);
    foreach ($others as $row) {
        if ($code !== '' && mb_strtolower((string)$row['code']) === mb_strtolower($code)) throw new Exception("That employee number belongs to {$row['label']}.");
        if (mb_strtolower($row['name']) !== mb_strtolower($name)) continue;
        if ($list !== 'employees') throw new Exception('That name is already in the list. To combine two names, use Merge.');
        if ($code === '') throw new Exception("There is already an employee named {$row['name']}. Give this one an employee number.");
        if ($row['code'] === null) throw new Exception("Give the other {$row['name']} an employee number first, so they can be told apart.");
    }
    $values = [nameColumn($list) => $name] + ($list === 'employees' ? ['employee_code' => $code === '' ? null : $code] : []);
    try {
        if ($old) updateRow($db, $list, $id, $values);
        else $id = insertRow($db, $list, $values);
    } catch (PDOException $e) { // the database also treats e and é as the same
        if ($e->getCode() !== '23000') throw $e;
        throw new Exception('A name or number that is almost the same is already in the list.');
    }
    if ($old) raiseVersions($db, $list, $id);
    $label = listEntry($db, $list, $id)['label'];
    audit($old ? 'List name changed' : 'List name added', mb_substr(LIST_TITLES[$list] . ': ' . ($old ? $old['label'] . ' → ' : '') . $label, 0, 500));
    return $old ? 'Name saved. It is updated everywhere it is used.' : 'Name added.';
}

function showListName(PDO $db, string $list, int $id, bool $show): string {
    $row = listEntry($db, $list, $id);
    if ($show && $row['left_on']) throw new Exception('Only a super administrator can show this name again, under People who left.');
    updateRow($db, $list, $id, ['is_active' => (int)$show]);
    audit($show ? 'List name shown' : 'List name hidden', mb_substr(LIST_TITLES[$list] . ': ' . $row['label'], 0, 500));
    return $show ? 'Name shown again.' : 'Name hidden. Records that use it keep it.';
}

// Moves every record from one name to another, then hides the first. It is not deleted, because history refers to it.
function mergeListNames(PDO $db, string $list, int $from, int $to): string {
    if ($from === $to) throw new Exception('Choose a different name to merge into.');
    [$old, $new] = [listEntry($db, $list, $from), listEntry($db, $list, $to)];
    if (!$new['is_active']) throw new Exception('Choose a name that is not hidden.');
    if ($list === 'sites') {
        $q = $db->prepare('SELECT i.sku FROM supply_stocks a JOIN supply_stocks b ON b.supply_item_id=a.supply_item_id AND b.site_id=? AND b.deleted_at IS NULL JOIN supply_items i ON i.id=a.supply_item_id WHERE a.site_id=? AND a.deleted_at IS NULL ORDER BY i.sku');
        $q->execute([$to, $from]);
        $both = $q->fetchAll(PDO::FETCH_COLUMN);
        if ($both) throw new Exception('Both sites stock ' . implode(', ', array_slice($both, 0, 3)) . (count($both) > 3 ? ' and ' . (count($both) - 3) . ' more' : '') . '. Move the stock to one site and delete the other supply record first.');
    }
    raiseVersions($db, $list, $from);
    foreach (LIST_USES[$list] as [$table, $column]) {
        $kind = $table === 'supply_items' ? 'supplies' : array_search($table, TABLES, true);
        $q = $db->prepare($table === 'supply_items' ? "SELECT s.id FROM supply_stocks s JOIN supply_items i ON i.id=s.supply_item_id WHERE i.$column=?" : "SELECT id FROM $table WHERE $column=?");
        $q->execute([$from]);
        $moved = $q->fetchAll(PDO::FETCH_COLUMN);
        $db->prepare("UPDATE $table SET $column=? WHERE $column=?")->execute([$to, $from]);
        $field = FIELDS[$kind][array_search($column, COLUMNS[$kind], true)];
        foreach ($moved as $id) addEvent($db, $kind, $id, 'Record', "Names merged ($field: {$old['label']} → {$new['label']})");
    }
    updateRow($db, $list, $from, ['is_active' => 0]);
    audit('List names merged', mb_substr(LIST_TITLES[$list] . ": {$old['label']} → {$new['label']}", 0, 500));
    return "Merged into {$new['label']}. The old name is hidden.";
}
