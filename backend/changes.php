<?php
// Checks and saves what people send: new records, edits, activities, deletes and restores.
// Call these inside saveTogether(), so a change and its history are saved together or not at all.
require_once __DIR__ . '/records.php';
require_once __DIR__ . '/todo.php';

const REQUIRED_FIELDS = ['assets' => ['asset_id', 'name'], 'supplies' => ['sku', 'name', 'location'], 'licenses' => ['name', 'provider']];
const LONG_FIELDS = ['notes', 'specifications', 'assignments'];
const DATE_FIELDS = ['warranty', 'renewal', 'expiry'];
const WHOLE_FIELDS = ['quantity', 'reorder', 'seats', 'assigned'];
const STATUSES = ['In storage', 'In use', 'Under repair', 'Retired', 'Lost'];

// What people can record on each list.
//   label  the button              done  the history text when no note is typed
//   ask    fields typed in the form  set   fields changed for you
//   from   asset statuses it is offered for   bulk  can be used on several records at once
const ACTIVITY = [
    'assets' => [
        'Assignment' => ['label' => 'Assign', 'icon' => 'assign', 'done' => 'Assigned', 'ask' => ['employee'], 'set' => ['status' => 'In use'], 'from' => ['In storage'], 'bulk' => true],
        'Return' => ['label' => 'Return', 'icon' => 'return', 'done' => 'Returned to storage', 'ask' => [], 'set' => ['employee' => '', 'status' => 'In storage'], 'from' => ['In use', 'Under repair'], 'bulk' => true],
        'Transfer' => ['label' => 'Transfer', 'icon' => 'transfer', 'done' => 'Moved', 'ask' => ['site', 'room'], 'set' => [], 'from' => ['In storage', 'In use', 'Under repair'], 'bulk' => true],
        'Repair' => ['label' => 'Send for repair', 'icon' => 'repair', 'done' => 'Sent for repair', 'ask' => [], 'set' => ['status' => 'Under repair'], 'from' => ['In storage', 'In use'], 'bulk' => false],
        'Audit' => ['label' => 'Record audit', 'icon' => 'audit', 'done' => 'Audit recorded', 'ask' => ['condition'], 'set' => [], 'from' => ['In storage', 'In use', 'Under repair'], 'bulk' => true],
    ],
    'supplies' => [
        'Receive' => ['label' => 'Receive', 'icon' => 'receive', 'done' => 'Received', 'ask' => [], 'bulk' => true],
        'Issue' => ['label' => 'Issue', 'icon' => 'issue', 'done' => 'Issued', 'ask' => [], 'bulk' => true],
        'Adjustment' => ['label' => 'Count', 'icon' => 'count', 'done' => 'Counted', 'ask' => [], 'bulk' => true],
    ],
    'licenses' => [
        'Assignment' => ['label' => 'Change seats used', 'icon' => 'seats', 'done' => 'Seats used changed', 'ask' => ['assigned'], 'set' => [], 'bulk' => false],
        'Renewal' => ['label' => 'Renew', 'icon' => 'renew', 'done' => 'Renewed', 'ask' => ['renewal', 'expiry'], 'set' => [], 'bulk' => true],
        'Note' => ['label' => 'Add note', 'icon' => 'note', 'done' => '', 'ask' => [], 'set' => [], 'bulk' => false],
    ],
];
const MAY_BE_BLANK = ['room', 'expiry', 'condition']; // of the fields asked for
const KEPT_IF_BLANK = ['expiry', 'condition']; // a blank one leaves the record as it was
const MAX_BULK = 200; // PHP drops form fields after the first 1,000. Audits have no field for each record, so they have no limit.

function typedText(array $input, string $key): string { $value = $input[$key] ?? ''; return is_string($value) ? trim($value) : ''; }

// Whether an activity makes sense for a record as it is now. Buttons are offered, and bulk changes made, only when it does.
function activityFits(string $kind, string $type, array $data): bool {
    if ($kind === 'assets') return in_array($data['status'], ACTIVITY[$kind][$type]['from'], true);
    return $type !== 'Issue' || (int)$data['quantity'] > 0;
}

function checkUniqueId(PDO $db, string $kind, array $data, int $id, string $message): void {
    if (idIsTaken($db, $kind, $data, $id)) throw new Exception($message . ($kind === 'supplies' ? ' at this location.' : '.'));
}
function checkSeats(array $data): void {
    if ($data['seats'] !== '' && (int)$data['assigned'] > (int)$data['seats']) throw new Exception('Assigned seats cannot exceed total seats.');
}
function checkHolder(array $data): void {
    if ($data['status'] === 'In storage' && $data['employee'] !== '') throw new Exception('An asset in storage cannot have an employee. Clear the employee, or change the status.');
    if ($data['status'] === 'In use' && $data['employee'] . $data['department'] . $data['room'] === '') throw new Exception('An asset in use needs an employee, or a department or room if it is shared.');
}
// A license that was just renewed must not still be overdue or expired.
function checkRenewed(array $data): void {
    if ($data['renewal'] < today()) throw new Exception('The renewal date has already passed. Enter the next one.');
    if ($data['expiry'] !== '' && $data['expiry'] < today()) throw new Exception('The expiry date has already passed. Enter the new expiry date too.');
}
// Refuses an activity sent from a page that is out of date, so nobody undoes what someone else just did.
// Supplies are not checked here: Receive and Issue add to the quantity there is now, and Count checks the quantity itself.
function checkUpToDate(string $kind, string $type, array $record, array $input): void {
    if ($kind === 'supplies' || !isset(ACTIVITY[$kind][$type])) return;
    if (!activityFits($kind, $type, $record['data'])) throw new Exception(ACTIVITY[$kind][$type]['label'] . " does not fit this asset, because its status is now {$record['data']['status']}. Nothing was saved.");
    if (typedText($input, 'stamp') !== (string)$record['version']) throw new Exception('This record was changed after you opened it, so nothing was saved. Check its latest details, then try again.');
}
// Checks one typed value and returns it the way the database shows it, for example 1250.5 as 1250.50.
function checkField(string $kind, string $key, string $value): string {
    $label = FIELDS[$kind][$key];
    if ($value === '') return (string)(WHEN_BLANK[$key] ?? '');
    $limit = in_array($key, LONG_FIELDS, true) ? 2000 : 200;
    if (mb_strlen($value) > $limit) throw new Exception("$label must be $limit characters or fewer.");
    if (in_array($key, DATE_FIELDS, true) && !validDate($value)) throw new Exception("$label must be a real date.");
    if ($key === 'status' && !in_array($value, STATUSES, true)) throw new Exception('Choose a status from the list.');
    if (in_array($key, WHOLE_FIELDS, true)) {
        if (!preg_match('/^\d{1,9}$/D', $value)) throw new Exception("$label must be a whole number, 0 or more.");
        return (string)(int)$value;
    }
    if (in_array($key, MONEY_FIELDS, true)) {
        if (!preg_match('/^\d{1,9}(\.\d{1,2})?$/D', $value)) throw new Exception("$label must be an amount such as 1250.50.");
        return number_format((float)$value, 2, '.', '');
    }
    return $value;
}

// Adds a record, or changes $record. Returns its id.
function saveRecord(PDO $db, string $kind, ?array $record, array $input): int {
    if ($record && typedText($input, 'stamp') !== (string)$record['version']) throw new Exception('This record was changed after you opened it, so nothing was saved. Copy anything you need, then open the record again to edit the latest version.');
    $old = $record['data'] ?? [];
    $id = (int)($record['id'] ?? 0);
    $data = [];
    foreach (FIELDS[$kind] as $key => $label) {
        if (isset($input[$key]) && !is_string($input[$key])) throw new Exception("$label is not valid.");
        $value = $record && $key === 'quantity' ? $old['quantity'] : typedText($input, $key); // stock only changes through activity
        if ($value === '' && in_array($key, REQUIRED_FIELDS[$kind], true)) throw new Exception("$label is required.");
        $data[$key] = checkField($kind, $key, $value);
    }
    if ($kind === 'licenses') checkSeats($data);
    if ($kind === 'assets') checkHolder($data);
    checkUniqueId($db, $kind, $data, $id, 'That ID already exists');
    if (!$record) {
        $id = createRecord($db, $kind, $data);
        addEvent($db, $kind, $id, 'Record', 'Created the record.');
        return $id;
    }
    if (changedFields($old, $data)) changeRecord($db, $kind, $id, changedFields($old, $data));
    $changes = changedFields($old, findRecord($db, $kind, $id)['data']);
    addEvent($db, $kind, $id, 'Record', $changes ? 'Changed ' . describeChanges($kind, $old, $changes) : 'Saved the record without field changes.');
    return $id;
}

// Records one activity and updates the record to match.
function recordActivity(PDO $db, string $kind, array $record, string $type, array $input): void {
    $rule = ACTIVITY[$kind][$type] ?? throw new Exception('Choose an activity from the list.');
    [$id, $old] = [(int)$record['id'], $record['data']];
    $detail = typedText($input, 'detail');
    if (mb_strlen($detail) > 2000) throw new Exception('The note must be 2000 characters or fewer.');
    if ($detail === '') $detail = $rule['done'] ?: throw new Exception('Write the note first.');
    if ($kind === 'supplies') {
        $amount = typedText($input, 'amount');
        if (!preg_match('/^\d{1,9}$/D', $amount) || ((int)$amount === 0 && $type !== 'Adjustment')) throw new Exception($type === 'Adjustment' ? 'Enter the quantity counted as a whole number, 0 or more.' : 'Enter a whole quantity of 1 or more.');
        $before = (int)$old['quantity'];
        // A count replaces the quantity, so stock moved since the page was opened would be lost.
        $seen = typedText($input, 'seen');
        if ($type === 'Adjustment' && $seen !== $old['quantity']) throw new Exception($seen === '' ? 'This page is out of date. Refresh and count again.' : "The stock changed from $seen to $before after you opened this page. Check the shelf again, then enter the count.");
        $after = match ($type) { 'Receive' => $before + (int)$amount, 'Issue' => $before - (int)$amount, 'Adjustment' => (int)$amount };
        if ($after < 0) throw new Exception("Not enough stock: only $before on hand.");
        if ($after > 999999999) throw new Exception('That is more stock than one record can hold.');
        updateRow($db, 'supply_stocks', $id, ['quantity' => $after]); // edit forms opened earlier still work: they do not touch stock
        addEvent($db, $kind, $id, $type, "$detail (quantity: $before → $after)", [$before, $after]);
        return;
    }
    $new = $rule['set'];
    foreach ($rule['ask'] as $key) {
        $value = typedText($input, $key);
        if ($value === '' && in_array($key, KEPT_IF_BLANK, true)) continue;
        if ($value === '' && !in_array($key, MAY_BE_BLANK, true)) throw new Exception(FIELDS[$kind][$key] . ' is required for this activity.');
        $new[$key] = checkField($kind, $key, $value);
    }
    if ($kind === 'licenses') checkSeats($new + $old);
    if ($type === 'Renewal') checkRenewed($new + $old);
    if ($new = changedFields($old, $new)) {
        if ($kind === 'assets') checkHolder($new + $old);
        changeRecord($db, $kind, $id, $new);
    }
    $changes = changedFields($old, findRecord($db, $kind, $id)['data']);
    addEvent($db, $kind, $id, $type, $detail . ($changes ? ' (' . describeChanges($kind, $old, $changes) . ')' : ''));
}

function deleteRecord(PDO $db, string $kind, int $id): void {
    $db->prepare('UPDATE ' . TABLES[$kind] . ' SET deleted_at=UTC_TIMESTAMP() WHERE id=?')->execute([$id]);
    addEvent($db, $kind, $id, 'Deleted', 'Moved this record to deleted records.');
}
function restoreRecord(PDO $db, string $kind, array $record): void {
    checkUniqueId($db, $kind, $record['data'], $record['id'], 'Cannot restore: an active record already uses this ID');
    $db->prepare('UPDATE ' . TABLES[$kind] . ' SET deleted_at=NULL WHERE id=?')->execute([$record['id']]);
    addEvent($db, $kind, $record['id'], 'Restored', 'Restored this record.');
}

// "1,2,3" as [1,2,3]. Used by bulk changes and by exports of chosen records.
function idList(string $ids): array {
    if (!preg_match('/^\d{1,18}(,\d{1,18})*$/D', $ids)) throw new Exception('Select at least one record.');
    return array_values(array_unique(array_map(intval(...), explode(',', $ids))));
}

// The same activity, or Delete, on several records. Stock changes have their own quantity for each record, in $input['amounts'].
// Records the activity does not fit are skipped. Returns the message to show.
function changeSeveral(PDO $db, string $kind, string $type, array $input): string {
    $rule = $type === 'Delete' ? ['label' => 'Delete'] : ACTIVITY[$kind][$type] ?? null;
    if (!$rule || !($rule['bulk'] ?? $type === 'Delete')) throw new Exception('Choose an activity from the list.');
    $amounts = is_array($input['amounts'] ?? null) ? $input['amounts'] : [];
    $ids = idList(typedText($input, 'ids'));
    if ($type !== 'Audit' && count($ids) > MAX_BULK) throw new Exception('Change up to ' . MAX_BULK . ' records at a time.');
    $seen = explode(',', typedText($input, 'seen')); // the quantities on the page, in the order of the ids
    $stamps = explode(',', typedText($input, 'stamps')); // and the version of each record
    $room = isset($input['in_site']) ? [typedText($input, 'in_site'), typedText($input, 'in_room')] : null; // sent by a room audit
    [$saved, $skipped, $moved] = [0, 0, 0];
    foreach ($ids as $i => $id) {
        $record = findRecord($db, $kind, $id) ?? throw new Exception('One of the selected records was deleted by someone else, so nothing was saved. Refresh and select again.');
        if ($type !== 'Delete' && !activityFits($kind, $type, $record['data'])) { $skipped++; continue; }
        if ($room && [$record['data']['site'], $record['data']['room']] !== $room) { $moved++; continue; }
        try {
            // Supplies check their own quantity, and a room audit has checked the room above.
            if ($kind !== 'supplies' && $type !== 'Delete' && !$room && ($stamps[$i] ?? '') !== (string)$record['version']) throw new Exception('This was changed after you opened the page. Check its latest details, then try again.');
            if ($type === 'Delete') deleteRecord($db, $kind, $id);
            else recordActivity($db, $kind, $record, $type, ['amount' => $amounts[$id] ?? '', 'seen' => $seen[$i] ?? ''] + $input);
        } catch (Exception $e) {
            if (get_class($e) !== Exception::class) throw $e; // not written for users
            throw new Exception(recordName($kind, $record['data']) . ': ' . $e->getMessage() . ' Nothing was saved.');
        }
        $saved++;
    }
    if (!$saved && $moved) throw new Exception('These assets are no longer in this room, so nothing was saved.');
    if (!$saved) throw new Exception("{$rule['label']} does not fit any of the selected records, so nothing was saved.");
    return ($type === 'Delete' ? 'Deleted ' : "{$rule['label']} saved for ") . counted($saved, ...KIND_NAMES[$kind]) . '.' . ($skipped ? " Skipped $skipped because of the current status." : '') . ($moved ? ' Skipped ' . counted($moved, 'asset', 'assets') . ' no longer in this room.' : '');
}
