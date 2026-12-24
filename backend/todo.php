<?php
// Works out the status of each record and what needs doing. Dates are Philippine dates.
require_once __DIR__ . '/records.php';
const RENEWAL_DAYS = 90; // how early renewals and warranties are shown
const NO_REMINDERS = ['Retired', 'Lost']; // assets nobody audits or repairs any more

// Each group of jobs: its title, icon, and the activity that finishes the job.
const JOB_GROUPS = [
    'Reorder' => ['Reorder stock', 'supplies', 'Receive'],
    'Renewals' => ['Renew licenses', 'renew', 'Renewal'],
    'Repairs' => ['Close repairs', 'repair', 'Return'],
    'Warranties' => ['Check warranties', 'warranty', null], // finished by editing the warranty date
    'Audits' => ['Audit assets', 'audit', 'Audit'],
];

function today(string $change = 'now'): string { return (new DateTimeImmutable($change, new DateTimeZone('Asia/Manila')))->format('Y-m-d'); }
function niceDate(string $date): string { return $date === '' ? '—' : (new DateTimeImmutable($date))->format('M j, Y'); }

function statusOf(string $kind, array $data): string {
    if ($kind === 'assets') return $data['status'];
    if ($kind === 'supplies') return (int)$data['quantity'] === 0 ? 'Out of stock' : (isLow($data) ? 'Low stock' : 'In stock');
    if ($data['renewal'] !== '' && $data['renewal'] < today()) return 'Overdue';
    if ($data['expiry'] !== '' && $data['expiry'] < today()) return 'Expired';
    [$date, $expires] = nextDate($data);
    if ($date === '' || $date > today('+' . RENEWAL_DAYS . ' days')) return 'Active';
    return $expires ? 'Expires soon' : 'Renews soon';
}
// The date a license needs attention, and whether it is the expiry date: the renewal date, unless it expires sooner or has only an expiry date.
function nextDate(array $data): array {
    $expires = $data['expiry'] !== '' && ($data['renewal'] === '' || $data['expiry'] < $data['renewal']);
    return [$expires ? $data['expiry'] : $data['renewal'], $expires];
}
function isLow(array $data): bool { return $data['reorder'] !== '' && (int)$data['quantity'] <= (int)$data['reorder']; }
function lastAudit(array $record): string { return $record['last_audit'] ? philippineTime($record['last_audit'], 'Y-m-d') : ''; }
function auditDue(array $record): bool { return !in_array($record['data']['status'], NO_REMINDERS, true) && lastAudit($record) <= today('-6 months'); }

// "Due in 3 days" or "3 days overdue".
function dueText(string $date): string {
    $days = (int)(new DateTimeImmutable(today()))->diff(new DateTimeImmutable($date))->format('%r%a');
    return $days < 0 ? counted(-$days, 'day', 'days') . ' overdue' : ($days === 0 ? 'Due today' : 'Due in ' . counted($days, 'day', 'days'));
}

// Everything that needs attention. Out of stock and overdue renewals come first, then the groups in order.
function jobs(array $records): array {
    $jobs = [];
    $add = function (string $group, string $kind, array $record, string $why, string|int $order, bool $urgent = false) use (&$jobs) {
        $jobs[] = ['group' => $group, 'kind' => $kind, 'record' => $record, 'why' => $why, 'key' => "$kind-{$record['id']}-$group",
            'rank' => [$urgent ? 0 : 1, array_search($group, array_keys(JOB_GROUPS), true), $order]];
    };
    foreach ($records['supplies'] as $r) {
        $d = $r['data'];
        if (isLow($d)) $add('Reorder', 'supplies', $r, (int)$d['quantity'] === 0 ? 'None left' : "{$d['quantity']} left, reorder at {$d['reorder']}", (int)$d['quantity'] - (int)$d['reorder'], (int)$d['quantity'] === 0);
    }
    foreach ($records['licenses'] as $r) {
        [$date, $expires] = nextDate($r['data']);
        if ($date !== '' && $date <= today('+' . RENEWAL_DAYS . ' days')) $add('Renewals', 'licenses', $r, $expires ? ($date < today() ? 'Expired ' : 'Expires ') . niceDate($date) : dueText($date), $date, $date < today());
    }
    foreach ($records['assets'] as $r) {
        $d = $r['data'];
        if ($d['status'] === 'Under repair') $add('Repairs', 'assets', $r, 'Under repair', $d['name']);
        if ($d['warranty'] !== '' && !in_array($d['status'], NO_REMINDERS, true) && $d['warranty'] <= today('+' . RENEWAL_DAYS . ' days')) $add('Warranties', 'assets', $r, 'Warranty ' . ($d['warranty'] < today() ? 'ended ' : 'ends ') . niceDate($d['warranty']), $d['warranty']);
        if (auditDue($r)) $add('Audits', 'assets', $r, lastAudit($r) ? 'Last audit ' . niceDate(lastAudit($r)) : 'Never audited', lastAudit($r));
    }
    usort($jobs, fn($a, $b) => $a['rank'] <=> $b['rank']);
    return $jobs;
}
function allRecords(PDO $db): array { return array_combine(array_keys(FIELDS), array_map(fn($kind) => activeRecords($db, $kind), array_keys(FIELDS))); }
