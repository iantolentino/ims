<?php
// People who left the company: why and when, what they still have, and replacing their name a year later.
// Super administrators only. The reason is sensitive, so it is never written to history, exports or the security log.
require_once __DIR__ . '/lists.php';
require_once __DIR__ . '/todo.php';
const LEFT_REASONS = ['Resigned', 'AWOL', 'Terminated'];
const REMOVED_NAME = 'Removed person';
// Text people type, where a name can also appear, as [table, column, label]. History is last, so that notes written
// while a super administrator is looking at the earlier ones are still shown.
const NOTE_FIELDS = [
    ['assets', 'name', 'Item name'], ['assets', 'specifications', 'Specifications'], ['assets', 'room', 'Room'], ['assets', 'item_condition', 'Condition'], ['assets', 'notes', 'Notes'],
    ['supply_items', 'name', 'Item name'], ['supply_stocks', 'notes', 'Notes'],
    ['licenses', 'name', 'License name'], ['licenses', 'assignment_notes', 'Assignments'], ['licenses', 'document_reference', 'Document reference'], ['licenses', 'notes', 'Notes'],
    ['events', 'detail', 'History'],
];
const NOTES_SHOWN = 200; // in one step

// The first day a name may be removed: one year after the person left, or after the account was turned off.
function removableFrom(string $date): string { return (new DateTimeImmutable($date))->modify('+1 year')->format('Y-m-d'); }

function peopleWhoLeft(PDO $db): array {
    $people = $db->query('SELECT id,' . labelSql('employees') . ' AS label,full_name,left_on,left_reason FROM employees WHERE left_on IS NOT NULL AND removed_at IS NULL ORDER BY left_on,id')->fetchAll(PDO::FETCH_ASSOC);
    $q = $db->prepare('SELECT id,name,asset_code FROM assets WHERE employee_id=? AND deleted_at IS NULL ORDER BY name,id');
    $account = $db->prepare('SELECT username FROM accounts WHERE is_active=1 AND display_name=? ORDER BY id LIMIT 1');
    foreach ($people as &$person) {
        $q->execute([$person['id']]);
        $person['assets'] = $q->fetchAll(PDO::FETCH_ASSOC);
        $account->execute([$person['full_name']]);
        $person['account'] = (string)$account->fetchColumn(); // the same name, so probably theirs
        $person['removable_from'] = removableFrom($person['left_on']);
        $person['merged'] = mergedInto($db, $person['id'], $person['label']);
        $person['stamp'] = personStamp($person);
    }
    return $people;
}
// For the form: everyone who is not marked as left yet, hidden names too.
function peopleWhoStay(PDO $db): array {
    return $db->query('SELECT id,' . labelSql('employees') . ' AS label FROM employees WHERE left_on IS NULL AND removed_at IS NULL ORDER BY full_name,id')->fetchAll(PDO::FETCH_ASSOC);
}

// Other spellings of this person that were merged into this name, as [id => name]. History says so when they had assets.
// Otherwise the security log does, for a year. A name that is shown again or used again is somebody else.
function mergedInto(PDO $db, int $id, string $label, array $seen = []): array {
    $found = [];
    $seen[] = $id;
    $q = $db->prepare("SELECT l.id," . labelSql('employees') . " AS label FROM employees l WHERE is_active=0 AND left_on IS NULL AND removed_at IS NULL AND NOT EXISTS(SELECT 1 FROM assets WHERE employee_id=l.id AND deleted_at IS NULL)
        AND (l.id IN (SELECT (SELECT p.employee_id FROM events p WHERE p.asset_id=e.asset_id AND p.id<e.id ORDER BY p.id DESC LIMIT 1) FROM events e WHERE e.employee_id=? AND e.event_type='Record' AND e.detail LIKE 'Names merged (Employee: %')
        OR EXISTS(SELECT 1 FROM audit_log WHERE action='List names merged' AND detail=LEFT(CONCAT('Employees: '," . labelSql('employees') . ",' → ',?),500)))");
    $q->execute([$id, $label]);
    foreach ($q->fetchAll(PDO::FETCH_KEY_PAIR) as $other => $name) if (!in_array($other, $seen, true)) $found += [$other => $name] + mergedInto($db, $other, $name, [...$seen, ...array_keys($found)]);
    return $found;
}
// What the page showed about someone, so an old page cannot undo or remove what was changed since.
function personStamp(array $person): string { return hash('sha256', json_encode([$person['label'], $person['left_on'], $person['left_reason'], $person['merged']])); }
function checkStamp(array $person, string $was): void {
    if ($was !== $person['stamp']) throw new Exception('This was changed after you opened the page, so nothing was saved. Close any open form, check the latest details, then try again.');
}
function personWhoLeft(PDO $db, int $id): array {
    $person = listEntry($db, 'employees', $id);
    if (!$person['left_on']) throw new Exception('Only people who left can be changed or removed here. Refresh and check.');
    foreach (peopleWhoLeft($db) as $row) if ($row['id'] === $id) return $row + $person;
}

// Marks someone as left, or with $again corrects the reason and date.
function markLeft(PDO $db, int $id, string $reason, string $date, bool $again, string $was = ''): string {
    $person = $again ? personWhoLeft($db, $id) : listEntry($db, 'employees', $id);
    if ($again) checkStamp($person, $was);
    if (!$again && $person['left_on']) throw new Exception("{$person['label']} is already marked as left.");
    if (!in_array($reason, LEFT_REASONS, true)) throw new Exception('Choose Resigned, AWOL or Terminated.');
    if (!validDate($date)) throw new Exception('Enter the last day as a real date.');
    if ($date > today()) throw new Exception('The last day cannot be in the future. Mark them as left once they have gone.');
    if ($date < '1950-01-01') throw new Exception('Check the year of the last day.');
    updateRow($db, 'employees', $id, ['left_on' => $date, 'left_reason' => $reason]);
    audit($again ? 'Leaving details changed' : 'Person marked as left', "Employee record $id");
    return $again ? 'Saved.' : "{$person['label']} is marked as left and no longer offered in forms.";
}
function undoLeft(PDO $db, int $id, string $was): string {
    $person = personWhoLeft($db, $id);
    checkStamp($person, $was);
    updateRow($db, 'employees', $id, ['left_on' => null, 'left_reason' => null]);
    audit('Person no longer marked as left', "Employee record $id");
    return "{$person['label']} is no longer marked as left.";
}

// The database refuses changes to history, except this one. See migration 004.
function changingNames(PDO $db, callable $work): mixed {
    $db->exec('SET @ims_remove_person=1');
    try { return $work(); } finally { $db->exec('SET @ims_remove_person=NULL'); }
}

// Replaces a person's name in the list, in history and in notes. Cannot be undone.
// Returns a message, or the notes a super administrator must look at first. See cleanNotes().
function removePerson(PDO $db, int $id, array $input): string|array {
    $person = personWhoLeft($db, $id);
    checkStamp($person, typedText($input, 'was'));
    if (today() < removableFrom($person['left_on'])) throw new Exception('This name can be removed from ' . niceDate(removableFrom($person['left_on'])) . ', one year after they left.');
    if ($person['uses']) throw new Exception($person['label'] . ' still has ' . counted($person['uses'], 'asset', 'assets') . '. Return or reassign them first.');
    $ids = [$id, ...array_keys($person['merged'])];
    return changingNames($db, function () use ($db, $id, $person, $ids, $input) {
        $names = namesInHistory($db, $ids, false);
        foreach ($ids as $each) { $row = listEntry($db, 'employees', $each); array_push($names, $row['label'], $row['name']); }
        $notes = cleanNotes($db, $names, $ids, [], $input, "Employee record $id");
        if ($notes) return ['id' => $id, 'name' => $person['label'], 'was' => $person['stamp']] + $notes;
        namesInHistory($db, $ids, true);
        foreach ($ids as $each) {
            updateRow($db, 'employees', $each, ['full_name' => REMOVED_NAME, 'employee_code' => null, 'left_on' => null, 'left_reason' => null, 'is_active' => 0, 'removed_at' => gmdate('Y-m-d H:i:s')]);
            raiseVersions($db, 'employees', $each);
            audit('Person removed', "Employee record $each");
        }
        return 'The name was removed.';
    });
}

// The same for someone who signed in to this system, one year after their account was turned off.
function removeAccount(PDO $db, int $id, array $input): string|array {
    $q = $db->prepare('SELECT username,display_name,is_active,disabled_at FROM accounts WHERE id=? AND removed_at IS NULL');
    $q->execute([$id]);
    $account = $q->fetch(PDO::FETCH_ASSOC) ?: throw new Exception('Account not found.');
    if ($account['is_active'] || !$account['disabled_at']) throw new Exception('Deactivate the account first.');
    $from = removableFrom(philippineTime($account['disabled_at'], 'Y-m-d'));
    if (today() < $from) throw new Exception('This name can be removed from ' . niceDate($from) . ', one year after the account was deactivated.');
    if (typedText($input, 'was') !== $account['display_name']) throw new Exception('This account was changed after you opened the page, so nothing was removed. Check it, then try again.');
    return changingNames($db, function () use ($db, $id, $account, $input) {
        // Earlier names are only in history. Old entries have no account, only the name as it was.
        $theirs = 'account_id=? OR (account_id IS NULL AND actor_name=?)';
        $q = $db->prepare("SELECT DISTINCT actor_name FROM events WHERE $theirs");
        $q->execute([$id, actorName($account)]);
        $names = [$account['display_name'], actorName($account)];
        foreach ($q->fetchAll(PDO::FETCH_COLUMN) as $name) array_push($names, $name, preg_replace('/ \([^()]*\)$/', '', $name));
        $notes = cleanNotes($db, $names, [], [$id], $input, "Account record $id");
        if ($notes) return ['id' => $id, 'name' => $account['display_name'], 'was' => $account['display_name']] + $notes;
        $db->prepare("UPDATE events SET actor_name=? WHERE $theirs")->execute([REMOVED_NAME, $id, actorName($account)]);
        $db->prepare('UPDATE accounts SET username=?,display_name=?,password_hash=?,reset_requested_at=NULL,session_version=session_version+1,removed_at=UTC_TIMESTAMP() WHERE id=?')
            ->execute(["removed-$id-" . bin2hex(random_bytes(4)), REMOVED_NAME, password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $id]);
        audit('Account name removed', "Account record $id");
        return 'The name was removed from the account and from history.';
    });
}

// An asset event as [text, old holder, arrow, new holder, text], or null when the holder did not change.
function holderParts(array $event): ?array {
    if ($event['asset_id'] === null || !preg_match('~^(.*\bEmployee: )(.*?)( → )(.*)$~su', $event['detail'], $part)) return null;
    [, $start, $old, $arrow, $new] = $part;
    // The new name ends at the next changed field, or at the end. Only an edit has no bracket around the changes.
    $end = '';
    $labels = implode('|', array_map(fn($label) => preg_quote($label, '~'), FIELDS['assets']));
    if (preg_match("~^(.*?)(; (?:$labels): .*)$~su", $new, $m)) [, $new, $end] = $m;
    elseif ((!str_starts_with($start, 'Changed ') || $event['event_type'] !== 'Record') && str_ends_with($new, ')')) [$new, $end] = [substr($new, 0, -1), ')'];
    return [$start, $old, $arrow, $new, $end];
}
// History says "Employee: Ana → Ben". The holder saved with each event tells whose name that is, even when two people
// share it or it was spelled differently then. Returns the names that were found, and replaces them with $save.
function namesInHistory(PDO $db, array $ids, bool $save): array {
    $marks = implode(',', array_fill(0, count($ids), '?'));
    $q = $db->prepare("SELECT e.id,e.asset_id,e.event_type,e.employee_id,e.detail,w.before_id
        FROM (SELECT id,LAG(employee_id) OVER (PARTITION BY asset_id ORDER BY id) AS before_id FROM events WHERE asset_id IN (SELECT asset_id FROM events WHERE employee_id IN ($marks))) w
        JOIN events e ON e.id=w.id WHERE e.detail LIKE '%Employee: %' AND (e.employee_id IN ($marks) OR w.before_id IN ($marks)) ORDER BY e.id");
    $q->execute([...$ids, ...$ids, ...$ids]);
    $update = $db->prepare('UPDATE events SET detail=? WHERE id=?');
    $names = [];
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $event) {
        $parts = holderParts($event);
        if (!$parts) continue;
        foreach ([1 => $event['before_id'], 3 => $event['employee_id']] as $i => $who) if (in_array($who, $ids, true) && !in_array($parts[$i], ['(empty)', REMOVED_NAME], true)) { $names[] = $parts[$i]; $parts[$i] = REMOVED_NAME; }
        if ($save && implode($parts) !== $event['detail']) $update->execute([implode($parts), $event['id']]);
    }
    return $names;
}

// A full name that cannot mean anybody else, so it is safe to replace wherever it is written.
function isOnlyTheirs(PDO $db, string $name, array $employees, array $accounts): bool {
    if (!str_contains(trim(preg_replace('/\([^()]*\)$/', '', $name)), ' ')) return false;
    foreach ([['employees', 'full_name', $employees], ['accounts', 'display_name', $accounts]] as [$table, $column, $own])
        foreach ($db->query("SELECT id,$column AS name FROM $table")->fetchAll(PDO::FETCH_ASSOC) as $row) if (!in_array($row['id'], $own, true) && mb_stripos($row['name'], $name) !== false) return false;
    return true;
}
function namePattern(array $names): string {
    usort($names, fn($a, $b) => mb_strlen($b) <=> mb_strlen($a)); // "Ana Cruz (E1)" before "Ana Cruz"
    return '~(?<![\p{L}\p{N}])(?:' . implode('|', array_map(fn($name) => preg_quote($name, '~'), $names)) . ')(?![\p{L}\p{N}])~iu';
}

// Replaces names in the text people typed. A name that can only be theirs is replaced everywhere. One that may mean
// somebody else, and any other spelling, is shown first, because history cannot be corrected afterwards.
// Works in steps: replaces the notes ticked in the last step, then returns the next ones, or null when none are left.
function cleanNotes(PDO $db, array $names, array $employees, array $accounts, array $input, string $record): ?array {
    $names = array_values(array_unique($names));
    $safe = array_values(array_filter($names, fn($name) => isOnlyTheirs($db, $name, $employees, $accounts)));
    $spellings = array_values(array_filter(array_map(trim(...), explode(',', typedText($input, 'spellings'))), fn($name) => $name !== ''));
    if (count($spellings) > 10) throw new Exception('Enter up to 10 other spellings.');
    foreach ($spellings as $name) if (mb_strlen($name) < 2 || mb_strlen($name) > 200 || mb_stripos(REMOVED_NAME, $name) !== false) throw new Exception("\"$name\" cannot be searched for. Enter a name of 2 to 200 characters.");
    $unsure = array_values(array_unique([...array_diff($names, $safe), ...array_diff($spellings, $safe)]));
    $all = namePattern([...$safe, ...$unsure]);
    if ($unsure) {
        $changed = 0;
        foreach (is_array($input['notes'] ?? null) ? $input['notes'] : [] as $key) if (is_string($key) && preg_match('/^(\d{1,2})-(\d{1,18})$/D', $key, $m) && isset(NOTE_FIELDS[$m[1]])) $changed += (int)replaceInNote($db, (int)$m[1], (int)$m[2], $all, false);
        if ($changed) audit('Name removed from notes', "$record, " . counted($changed, 'note', 'notes'));
        $after = preg_match('/^(\d{1,2})-(\d{1,18})$/D', typedText($input, 'after'), $m) ? [(int)$m[1], (int)$m[2]] : [0, 0];
        $notes = findNotes($db, $unsure, $safe, $after, NOTES_SHOWN + 1);
        if ($notes) {
            $more = count($notes) > NOTES_SHOWN;
            $notes = array_slice($notes, 0, NOTES_SHOWN);
            return ['spellings' => implode(', ', $spellings), 'after' => end($notes)['key'], 'more' => $more, 'notes' => array_map(fn($note) => $note + noteTitle($db, $note), $notes)];
        }
    }
    if ($safe) foreach (NOTE_FIELDS as $field => $_) foreach (notesLike($db, $field, $safe, 0) as $row) replaceInNote($db, $field, $row['id'], namePattern($safe), true);
    return null;
}
// Rows that may contain one of the names. The caller checks for whole words.
function notesLike(PDO $db, int $field, array $names, int $after): iterable {
    [$table, $column] = NOTE_FIELDS[$field];
    $q = $db->prepare("SELECT id,$column AS text FROM $table WHERE id>? AND (" . implode(' OR ', array_fill(0, count($names), "$column LIKE ?")) . ') ORDER BY id');
    $q->execute([$after, ...array_map(fn($name) => '%' . addcslashes($name, '\\%_') . '%', $names)]);
    return $q;
}
function findNotes(PDO $db, array $names, array $safe, array $after, int $limit): array {
    $found = [];
    foreach (NOTE_FIELDS as $field => $_) if ($field >= $after[0]) foreach (notesLike($db, $field, $names, $field === $after[0] ? $after[1] : 0) as $row) {
        $text = implode(' ', array_column(array_filter(noteParts($db, $field, $row['id'], $row['text']), fn($part) => $part[1]), 0));
        if ($safe) $text = preg_replace(namePattern($safe), REMOVED_NAME, $text); // replaced anyway
        if (!preg_match(namePattern($names), $text)) continue;
        if (mb_strlen($text) > 300 && preg_match_all(str_replace(['~(?<!', '~iu'], ['~.{0,60}(?<!', '.{0,60}~isu'], namePattern($names)), $text, $m)) $text = '…' . implode('… ', array_slice($m[0], 0, 5)) . '…';
        $found[] = ['key' => "$field-{$row['id']}", 'field' => $field, 'row' => $row['id'], 'text' => $text];
        if (count($found) === $limit) return $found;
    }
    return $found;
}
// The text in parts, as [text, whether somebody typed it]. Holders in history are not typed: they are replaced by person.
// The exception is an entry from the old version, which does not say who the person was.
function noteParts(PDO $db, int $field, int $id, string $text): array {
    if (NOTE_FIELDS[$field][0] !== 'events') return [[$text, true]];
    $q = $db->prepare('SELECT asset_id,event_type,employee_id,detail,(SELECT p.employee_id FROM events p WHERE p.asset_id=e.asset_id AND p.id<e.id ORDER BY p.id DESC LIMIT 1) AS before_id FROM events e WHERE id=?');
    $q->execute([$id]);
    $event = $q->fetch(PDO::FETCH_ASSOC);
    $parts = holderParts($event);
    if (!$parts) return [[$text, true]];
    return [[$parts[0], true], [$parts[1], $event['before_id'] === null && $parts[1] !== '(empty)'], [$parts[2], false], [$parts[3], $event['employee_id'] === null && $parts[3] !== '(empty)'], [$parts[4], true]];
}
function replaceInNote(PDO $db, int $field, int $id, string $pattern, bool $everywhere): bool {
    [$table, $column] = NOTE_FIELDS[$field];
    $q = $db->prepare("SELECT $column FROM $table WHERE id=?");
    $q->execute([$id]);
    $text = (string)$q->fetchColumn();
    $clean = '';
    if ($text !== '') foreach ($everywhere ? [[$text, true]] : noteParts($db, $field, $id, $text) as [$part, $typed]) $clean .= $typed ? preg_replace($pattern, REMOVED_NAME, $part) : $part;
    if ($clean === $text) return false;
    if ($table !== 'events' && mb_strlen($clean) > (in_array($column, ['specifications', 'notes', 'assignment_notes'], true) ? 2000 : 200)) throw new Exception('The text "' . mb_substr($text, 0, 60) . '…" is too long to change. Shorten it, but keep the name in it, then try again.');
    updateRow($db, $table, $id, [$column => $clean]);
    // Edit forms opened before this would bring the name back.
    if ($table !== 'events') $db->prepare($table === 'supply_items' ? 'UPDATE supply_stocks SET row_version=row_version+1 WHERE supply_item_id=?' : "UPDATE $table SET row_version=row_version+1 WHERE id=?")->execute([$id]);
    return true;
}
// Which record a note belongs to, and where it is.
function noteTitle(PDO $db, array $note): array {
    [$table, , $label] = NOTE_FIELDS[$note['field']];
    if ($table === 'events') {
        $event = loadEvents($db, 'WHERE e.id=?', [$note['row']])[0];
        return ['title' => $event['name'], 'place' => 'History, ' . philippineTime($event['created_at'], 'M j, Y')];
    }
    $q = $db->prepare($table === 'supply_stocks' ? 'SELECT i.name FROM supply_stocks s JOIN supply_items i ON i.id=s.supply_item_id WHERE s.id=?' : "SELECT name FROM $table WHERE id=?");
    $q->execute([$note['row']]);
    return ['title' => $q->fetchColumn(), 'place' => $label];
}
