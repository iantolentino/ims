<?php
// Runs the real app on a temporary copy, with its own temporary database server. Your own data is never touched.
//   php tests/run.php
// Uses the MariaDB programs that come with XAMPP. Set IMS_MYSQL_BIN if yours are in another folder.
if (PHP_SAPI !== 'cli') exit;
if (!extension_loaded('pdo_mysql')) { echo 'Turn on the pdo_mysql extension in php.ini first.'.PHP_EOL; exit(1); }
$programs = getenv('IMS_MYSQL_BIN') ?: 'C:/xampp/mysql/bin';
if (!is_file("$programs/mysqld.exe") || !is_file("$programs/mysql_install_db.exe")) { echo "MariaDB was not found in $programs.".PHP_EOL; exit(1); }
$root = dirname(__DIR__);
$copy = sys_get_temp_dir().'/ims-test-'.bin2hex(random_bytes(4));
foreach (['authentication', 'backend', 'database', 'frontend', 'public'] as $folder) copyFolder("$root/$folder", "$copy/$folder");
mkdir("$copy/sessions");

function copyFolder(string $from, string $to): void {
    mkdir($to, 0777, true);
    foreach (array_diff(scandir($from), ['.', '..']) as $name) {
        if (str_contains($name, '.sqlite')) continue; // never copy real data
        is_dir("$from/$name") ? copyFolder("$from/$name", "$to/$name") : copy("$from/$name", "$to/$name");
    }
}
function removeFolder(string $path): void {
    foreach (array_diff(scandir($path), ['.', '..']) as $name) is_dir("$path/$name") ? removeFolder("$path/$name") : @unlink("$path/$name");
    @rmdir($path);
}

function freePort(): int {
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)explode(':', stream_socket_get_name($socket, false))[1];
    fclose($socket);
    return $port;
}
$quiet = ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'];
for ($try = 1; $try <= 5; $try++) { // the setup program fails if another copy starts at the same moment
    $data = "$copy/mysql$try";
    $output = [];
    exec(escapeshellarg("$programs/mysql_install_db.exe").' '.escapeshellarg("--datadir=$data").' 2>&1', $output, $code);
    if ($code === 0) break;
    usleep(random_int(500000, 2000000));
}
if ($code !== 0) { echo implode(PHP_EOL, $output).PHP_EOL; removeFolder($copy); exit(1); }
$mysqlPort = freePort();
$mysql = proc_open(["$programs/mysqld.exe", '--no-defaults', "--datadir=$data", "--port=$mysqlPort", '--bind-address=127.0.0.1', '--console'], [1 => $quiet, 2 => $quiet], $pipes);
function admin(): PDO { global $mysqlPort; return new PDO("mysql:host=127.0.0.1;port=$mysqlPort", 'root', '', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); }
for ($i = 0; $i < 100; $i++) try { admin()->exec('CREATE DATABASE ims_test; CREATE DATABASE ims_restored'); break; } catch (PDOException) { usleep(200000); }
function useDatabase(string $folder, string $name): void { global $mysqlPort; file_put_contents("$folder/config.php", '<?php return '.var_export(['host' => '127.0.0.1', 'port' => $mysqlPort, 'database' => $name, 'username' => 'root', 'password' => ''], true).';'); }
function command(string $folder, string $script): string { exec(escapeshellarg(PHP_BINARY).' '.escapeshellarg("$folder/".strtok($script, ' ')).substr($script, strcspn($script, ' ')).' 2>&1', $output); return implode(PHP_EOL, $output); }
useDatabase($copy, 'ims_test');
$setup = command($copy, 'database/migrate.php');
$address = '127.0.0.1:'.freePort();
$server = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', "session.save_path=$copy/sessions", '-S', $address, '-t', "$copy/public"], [1 => $quiet, 2 => $quiet], $pipes);
register_shutdown_function(function () use ($server, $mysql, $copy) {
    proc_terminate($server);
    proc_close($server);
    $GLOBALS['db'] = null;
    try { admin()->exec('SHUTDOWN'); } catch (PDOException) { proc_terminate($mysql); }
    proc_close($mysql);
    removeFolder($copy);
});

class Browser {
    private array $cookies = [];
    public int $status = 0;
    public string $location = '';

    public function send(string $path, ?array $form = null, ?string $logo = null): string {
        global $address;
        $cookie = implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($this->cookies), $this->cookies));
        $type = 'application/x-www-form-urlencoded';
        $content = http_build_query($form ?? []);
        if ($logo !== null) { // a form with a file is sent in parts
            $type = 'multipart/form-data; boundary=part';
            $content = '';
            foreach ($form as $name => $value) $content .= "--part\r\nContent-Disposition: form-data; name=\"$name\"\r\n\r\n$value\r\n";
            $content .= "--part\r\nContent-Disposition: form-data; name=\"logo\"; filename=\"logo.png\"\r\nContent-Type: image/png\r\n\r\n$logo\r\n--part--\r\n";
        }
        $body = @file_get_contents("http://$address/$path", false, stream_context_create(['http' => [
            'method' => $form === null ? 'GET' : 'POST', 'ignore_errors' => true, 'follow_location' => 0,
            'header' => "Cookie: $cookie\r\nContent-Type: $type",
            'content' => $content,
        ]]));
        $this->status = 0;
        $this->location = '';
        foreach ($http_response_header ?? [] as $line) {
            if (preg_match('~^HTTP/\S+ (\d+)~', $line, $m)) $this->status = (int)$m[1];
            if (preg_match('~^Set-Cookie: ([^=]+)=([^;]*)~i', $line, $m)) $this->cookies[$m[1]] = $m[2];
            if (preg_match('~^Location: (.*)~i', $line, $m)) $this->location = $m[1];
        }
        return (string)$body;
    }
    // The hidden fields of the form on a page, chosen by its action (a record form has no action field).
    public function hidden(string $path, ?string $action = null): array {
        foreach (preg_split('/<form/', $this->send($path)) as $form) {
            preg_match_all('/<input type="hidden" name="([^"]+)" value="([^"]*)"/', explode('</form>', $form)[0], $m);
            $fields = array_combine($m[1], $m[2]);
            if (isset($fields['csrf']) && ($action === null ? isset($fields['kind']) && !isset($fields['action']) : ($fields['action'] ?? null) === $action)) return $fields;
        }
        throw new RuntimeException("No form on $path");
    }
    public function login(string $username, string $password): void {
        $page = 'authentication/login.php';
        $this->send($page, ['username' => $username, 'password' => $password] + $this->hidden($page, 'login'));
    }
}

$failed = 0;
function check(string $what, bool $ok): void {
    global $failed;
    echo ($ok ? 'pass  ' : 'FAIL  ').$what.PHP_EOL;
    if (!$ok) $failed++;
}
function value(string $sql): mixed { global $db; return $db->query($sql)->fetchColumn(); }
function field(string $kind, int $id, string $name): string { global $db; return loadRecords($db, $kind, 'r.id=?', [$id])[0]['data'][$name]; }
function add(Browser $b, string $kind, array $fields): int {
    $b->send("index.php?page=$kind&new=1", $fields + $b->hidden("index.php?page=$kind&new=1"));
    return preg_match('/view=(\d+)/', $b->location, $m) ? (int)$m[1] : 0; // 0 means it was refused
}
function act(Browser $b, string $kind, int $id, string $type, array $fields = []): string {
    $page = "index.php?page=$kind&view=$id";
    return $b->send($page, ['event_type' => $type] + $fields + ['detail' => 'test'] + $b->hidden($page, 'event'));
}
function move(Browser $b, int $id, string $type, string $amount): void {
    $page = "index.php?page=supplies&view=$id";
    $b->send($page, ['event_type' => $type, 'amount' => $amount, 'detail' => 'test'] + $b->hidden($page, 'event'));
}

$boss = new Browser;
for ($i = 0; $i < 50 && $boss->status === 0; $i++) { usleep(100000); $boss->send('authentication/login.php'); }
if ($boss->status !== 200) { echo 'The test server did not start.'.PHP_EOL; exit(1); }

$password = 'violet lamp seven rivers';
$login = 'authentication/login.php';
$boss->send($login, ['display_name' => 'Boss', 'username' => 'boss', 'password' => $password] + $boss->hidden($login, 'setup'));
require "$copy/database/connection.php";
require "$copy/backend/records.php";
$db = db();
check('setup creates the tables', str_contains($setup, 'Done: 001') && str_contains($setup, 'Done: 002'));
check('running setup again changes nothing', str_contains(command($copy, 'database/migrate.php'), 'up to date'));

echo 'Sign-in and roles'.PHP_EOL;
$boss->login('boss', 'wrong password here');
check('wrong password is refused', $boss->location === '');
$boss->login('boss', $password);
check('right password signs in', str_contains($boss->location, 'index.php'));
$guest = new Browser;
$guest->send('index.php?page=assets');
check('guest is sent to sign-in', str_contains($guest->location, 'login.php'));
$accounts = 'settings.php?tab=accounts';
foreach (['manager' => 'admin', 'helper' => 'support'] as $name => $role) {
    $boss->send($accounts, ['name' => $name, 'username' => $name, 'password' => $password, 'role' => $role] + $boss->hidden($accounts, 'create'));
    $$name = new Browser;
    $$name->login($name, $password);
}
$manager->send('settings.php?tab=log');
check('admin cannot open the security log', $manager->status === 403);
$helper->send($accounts);
check('support cannot open accounts', $helper->status === 403);

echo 'Delete and restore'.PHP_EOL;
$asset = add($helper, 'assets', ['asset_id' => 'A1', 'name' => 'Laptop', 'status' => 'In use', 'employee' => 'Ana', 'purchase_cost' => '1250.50', 'warranty' => '2028-02-29']);
check('support can add a record', $asset > 0);
$token = $helper->hidden("index.php?page=assets&view=$asset", 'event');
$helper->send('index.php', ['action' => 'delete'] + $token);
check('support cannot delete', value("SELECT deleted_at FROM assets WHERE id=$asset") === null);
$manager->send('index.php', $manager->hidden("index.php?page=assets&view=$asset", 'delete'));
check('admin can delete', value("SELECT deleted_at FROM assets WHERE id=$asset") !== null);
$manager->send('index.php', $manager->hidden('settings.php?tab=deleted', 'restore'));
check('admin can restore', value("SELECT deleted_at FROM assets WHERE id=$asset") === null);

echo 'Two people editing'.PHP_EOL;
$page = "index.php?page=assets&edit=$asset";
$first = $helper->hidden($page);
$second = $manager->hidden($page);
$helper->send($page, ['asset_id' => 'A1', 'name' => 'Laptop', 'employee' => 'Ana', 'status' => 'In use'] + $first);
$reply = $manager->send($page, ['asset_id' => 'A1', 'name' => 'Laptop', 'employee' => 'Ben', 'status' => 'In use', 'room' => 'Typed text'] + $second);
check('the later save does not overwrite the first', field('assets', $asset, 'employee') === 'Ana');
check('it says why and keeps what was typed', str_contains($reply, 'changed after you opened it') && str_contains($reply, 'Typed text'));
$manager->send($page, ['asset_id' => 'A1', 'name' => 'Laptop', 'employee' => 'Ben', 'status' => 'In use'] + $manager->hidden($page));
check('saving from a fresh form works', field('assets', $asset, 'employee') === 'Ben');

echo 'Stock'.PHP_EOL;
$ink = add($helper, 'supplies', ['sku' => 'S1', 'name' => 'Ink', 'location' => 'Main', 'quantity' => '7']);
$page = "index.php?page=supplies&edit=$ink";
$old = $helper->hidden($page);
move($helper, $ink, 'Receive', '10');
check('receive adds stock', field('supplies', $ink, 'quantity') === '17');
$helper->send($page, ['sku' => 'S1', 'name' => 'Black ink', 'location' => 'Main', 'quantity' => '7'] + $old);
check('an older edit form saves without changing stock', field('supplies', $ink, 'quantity') === '17' && field('supplies', $ink, 'name') === 'Black ink');
move($helper, $ink, 'Issue', '18');
check('cannot issue more than there is', field('supplies', $ink, 'quantity') === '17');
move($helper, $ink, 'Receive', '0');
check('cannot receive zero', value("SELECT COUNT(*) FROM events WHERE supply_stock_id=$ink AND event_type='Receive'") === 1);
move($helper, $ink, 'Adjustment', '-1');
check('cannot adjust below zero', field('supplies', $ink, 'quantity') === '17');
move($helper, $ink, 'Adjustment', '0');
check('can adjust to zero', field('supplies', $ink, 'quantity') === '0');

$q = $db->query("SELECT quantity_before,quantity_after FROM events WHERE supply_stock_id=$ink AND event_type='Receive'")->fetch(PDO::FETCH_NUM);
check('history keeps the quantities as numbers', $q === [7, 17]);

echo 'One item at several sites'.PHP_EOL;
$second = add($helper, 'supplies', ['sku' => 's1', 'name' => 'Black ink', 'location' => 'North', 'quantity' => '3']);
check('the same SKU can be at another site', $second > 0 && value('SELECT COUNT(*) FROM supply_items') === 1);
check('but not twice at one site', add($helper, 'supplies', ['sku' => 'S1', 'name' => 'Black ink', 'location' => 'north']) === 0);
check('nor under a different name', add($helper, 'supplies', ['sku' => 'S1', 'name' => 'Paper', 'location' => 'South']) === 0);
$page = "index.php?page=supplies&edit=$second";
$stale = $manager->hidden("index.php?page=supplies&edit=$ink");
$helper->send($page, ['sku' => 'S1', 'name' => 'Ink bottle', 'location' => 'North'] + $helper->hidden($page));
check('renaming the item renames it at every site', field('supplies', $ink, 'name') === 'Ink bottle' && field('supplies', $second, 'quantity') === '3');
check('and is in the history of every site', value("SELECT COUNT(*) FROM events WHERE supply_stock_id=$ink AND detail LIKE 'Changed from another site%'") === 1);
check('an edit form opened before that is refused', str_contains($manager->send("index.php?page=supplies&edit=$ink", ['sku' => 'S1', 'name' => 'Old', 'location' => 'Main'] + $stale), 'changed after you opened it'));

echo 'Activity updates the record'.PHP_EOL;
$desk = add($helper, 'assets', ['asset_id' => 'D1', 'name' => 'Desk phone', 'site' => 'Main', 'room' => '1']);
act($helper, 'assets', $desk, 'Assignment', ['employee' => 'Ana Peña']);
check('assignment sets the employee and status', field('assets', $desk, 'employee') === 'Ana Peña' && field('assets', $desk, 'status') === 'In use');
act($helper, 'assets', $desk, 'Transfer', ['site' => 'main']);
check('names are matched in any capitals', field('assets', $desk, 'site') === 'Main' && value("SELECT COUNT(*) FROM sites WHERE name='main'") === 1);
act($helper, 'assets', $desk, 'Transfer', ['site' => 'North', 'room' => '9']);
check('transfer sets the site and room', field('assets', $desk, 'site') === 'North' && field('assets', $desk, 'room') === '9');
act($helper, 'assets', $desk, 'Repair');
check('repair sets the status', field('assets', $desk, 'status') === 'Under repair');
act($helper, 'assets', $desk, 'Return');
check('return clears the employee', field('assets', $desk, 'employee') === '' && field('assets', $desk, 'status') === 'In storage');
check('past holders stay in the history', value("SELECT COUNT(*) FROM events e JOIN employees p ON p.id=e.employee_id WHERE e.asset_id=$desk AND p.full_name='Ana Peña'") === 4);
check('assignment needs an employee', str_contains(act($helper, 'assets', $desk, 'Assignment'), 'Employee is required') && field('assets', $desk, 'status') === 'In storage');
$plan = add($helper, 'licenses', ['name' => 'Mail', 'provider' => 'Host', 'seats' => '5', 'assigned' => '1', 'renewal' => '2027-01-01', 'expiry' => '2027-01-31']);
act($helper, 'licenses', $plan, 'Renewal', ['renewal' => '2028-01-01']);
check('renewal sets the date and keeps a blank expiry', field('licenses', $plan, 'renewal') === '2028-01-01' && field('licenses', $plan, 'expiry') === '2027-01-31');
act($helper, 'licenses', $plan, 'Assignment', ['assigned' => '4']);
check('license assignment sets the seats', field('licenses', $plan, 'assigned') === '4');
check('but not above the total', str_contains(act($helper, 'licenses', $plan, 'Assignment', ['assigned' => '6']), 'cannot exceed') && field('licenses', $plan, 'assigned') === '4');
check('names already used are suggested', str_contains($helper->send('index.php?page=assets&new=1'), '<option value="Ana Peña">'));

echo 'Status and employee agree'.PHP_EOL;
check('in storage with an employee is refused', add($helper, 'assets', ['asset_id' => 'E1', 'name' => 'x', 'status' => 'In storage', 'employee' => 'Ana']) === 0);
check('in use with nobody and nowhere is refused', add($helper, 'assets', ['asset_id' => 'E1', 'name' => 'x', 'status' => 'In use']) === 0);
check('in use by a department is allowed', add($helper, 'assets', ['asset_id' => 'E1', 'name' => 'Shared printer', 'status' => 'In use', 'department' => 'IT']) > 0);
$audits = fn() => preg_match_all('/data-group="(?:Audits|Warranties)"/', $boss->send('index.php?page=todo'));
$before = $audits();
add($helper, 'assets', ['asset_id' => 'E2', 'name' => 'Old phone', 'status' => 'Retired', 'warranty' => '2020-01-01']);
check('retired assets ask for no audit or warranty', $before > 0 && $audits() === $before);

echo 'Lists'.PHP_EOL;
$lists = fn(string $list, Browser $b, array $form) => $b->send("settings.php?tab=lists&list=$list", $form + (($form['action'] ?? '') === 'rename' ? ['was' => value('SELECT '.labelSql($list)." FROM $list WHERE id={$form['id']}")] : []) + $b->hidden("settings.php?tab=lists&list=$list", 'add'));
$idOf = fn(string $list, string $name) => value("SELECT MIN(id) FROM $list WHERE ".nameColumn($list).'='.$db->quote($name));
$helper->send('settings.php?tab=lists');
check('support cannot open lists', $helper->status === 403);
foreach (array_keys(LISTS) as $field) $boss->send('settings.php?tab=lists&list='.LISTS[$field]) && check('opens '.LISTS[$field]." ($field)", $boss->status === 200);
check('a same name needs an employee number', str_contains($lists('employees', $manager, ['name' => 'ana']), 'Give this one an employee number'));
$ana = $idOf('employees', 'Ana');
check('the first one needs a number too', str_contains($lists('employees', $manager, ['name' => 'Ana', 'code' => 'E2']), 'number first'));
$stale = $helper->hidden("index.php?page=assets&edit=$asset");
$lists('employees', $manager, ['action' => 'rename', 'id' => $idOf('employees', 'Ben'), 'name' => 'Benjamin', 'code' => '']);
check('renaming updates the record', field('assets', $asset, 'employee') === 'Benjamin');
check('an edit form opened before that is refused', str_contains($helper->send("index.php?page=assets&edit=$asset", ['asset_id' => 'A1', 'name' => 'Laptop', 'employee' => 'Ben', 'status' => 'In use'] + $stale), 'changed after you opened it') && $idOf('employees', 'Ben') === null);
$lists('employees', $manager, ['action' => 'rename', 'id' => $ana, 'name' => 'Ana', 'code' => 'E1']);
$lists('employees', $manager, ['name' => 'Ana', 'code' => 'E2']);
check('two people can now share a name', value("SELECT COUNT(*) FROM employees WHERE full_name='Ana'") === 2);
check('an employee number is used once', str_contains($lists('employees', $manager, ['name' => 'Cara', 'code' => 'e2']), 'belongs to Ana (E2)'));
check('typing only the shared name is refused', str_contains(act($helper, 'assets', $desk, 'Assignment', ['employee' => 'Ana']), 'More than one employee'));
act($helper, 'assets', $desk, 'Assignment', ['employee' => 'ana (e2)']);
check('choosing one with the number works', field('assets', $desk, 'employee') === 'Ana (E2)');
$typo = add($helper, 'assets', ['asset_id' => 'E3', 'name' => 'Tablet', 'site' => 'Nroth']);
check('a name already in the list is refused', str_contains($lists('sites', $manager, ['action' => 'rename', 'id' => $idOf('sites', 'Nroth'), 'name' => 'north']), 'use Merge'));
$lists('sites', $manager, ['action' => 'merge', 'id' => $idOf('sites', 'Nroth'), 'into' => $idOf('sites', 'North')]);
check('merging moves the records', field('assets', $typo, 'site') === 'North');
check('and hides the old name', !str_contains($helper->send('index.php?page=assets&new=1'), 'Nroth') && str_contains(act($helper, 'assets', $typo, 'Transfer', ['site' => 'Nroth']), 'is hidden'));
check('sites that stock the same item are not merged', str_contains($lists('sites', $manager, ['action' => 'merge', 'id' => $idOf('sites', 'North'), 'into' => $idOf('sites', 'Main')]), 'Both sites stock S1') && field('supplies', $second, 'location') === 'North');
check('merging into itself is refused', str_contains($lists('sites', $manager, ['action' => 'merge', 'id' => $idOf('sites', 'North'), 'into' => $idOf('sites', 'North')]), 'Choose a different name'));
$lists('sites', $manager, ['action' => 'show', 'id' => $idOf('sites', 'Nroth')]);
check('a hidden name can be shown again', str_contains($helper->send('index.php?page=assets&new=1'), 'Nroth'));
check('list changes are in the security log', value("SELECT COUNT(DISTINCT action) FROM audit_log WHERE action LIKE 'List name%'") === 4);

echo 'Bad values are refused'.PHP_EOL;
$bad = [
    ['assets', 'warranty', 'not-a-date'], ['assets', 'warranty', '2027-02-30'], ['assets', 'status', 'Hacked'],
    ['assets', 'purchase_cost', '-1'], ['assets', 'purchase_cost', '1e3'], ['assets', 'purchase_cost', '1.234'],
    ['assets', 'name', str_repeat('A', 201)], ['assets', 'notes', str_repeat('A', 2001)], ['assets', 'brand', ['x']], ['assets', 'name', ' '],
    ['supplies', 'quantity', '2.5'], ['supplies', 'reorder', '1e3'], ['licenses', 'seats', '1.5'], ['licenses', 'assigned', '9'],
];
$start = ['assets' => ['name' => 'x'], 'supplies' => ['name' => 'x', 'location' => 'Main'], 'licenses' => ['name' => 'x', 'provider' => 'y', 'seats' => '5']];
foreach ($bad as $i => [$kind, $name, $input]) check("$name: ".substr(json_encode($input), 0, 20), add($helper, $kind, [$name => $input] + ['asset_id' => "B1-$i", 'sku' => "B1-$i"] + $start[$kind]) === 0);
check('duplicate asset ID', add($helper, 'assets', ['asset_id' => 'a1', 'name' => 'x']) === 0);
check('longest allowed name with accents is saved', add($helper, 'assets', ['asset_id' => 'B2', 'name' => str_repeat('ñ', 200)]) > 0);

echo 'Odd requests'.PHP_EOL;
$token = $helper->hidden("index.php?page=assets&view=$asset", 'event');
check('unknown action is refused', str_contains($helper->send('index.php', ['action' => 'zzz'] + $token), 'Invalid action.'));
foreach (['kind', 'action', 'csrf'] as $name) {
    $reply = $helper->send('index.php', [$name => ['x']] + $token);
    check("list sent as $name gets a clear message", $helper->status === 200 && str_contains($reply, 'notice error') && !str_contains($reply, 'Something went wrong'));
}
foreach (['kind[]=x', 'kind=assets&start[]=x', 'kind=assets&start=2026-01-01&end[]=x'] as $query) { $helper->send("backend/export.php?$query"); check("export $query is refused", $helper->status === 400); }
$boss->send('backend/report.php?start[]=x&end=2026-01-01');
check('report start[]=x is refused', $boss->status === 400);

echo 'Record and history are saved together'.PHP_EOL;
$page = "index.php?page=assets&edit=$asset";
$form = $helper->hidden($page);
$db->exec("CREATE TRIGGER fail_history BEFORE INSERT ON events FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test'");
$helper->send($page, ['asset_id' => 'A1', 'name' => 'Changed'] + $form);
check('edit is undone if its history fails', field('assets', $asset, 'name') === 'Laptop');
check('new record is undone if its history fails', add($helper, 'assets', ['asset_id' => 'B3', 'name' => 'x']) === 0 && !value("SELECT COUNT(*) FROM assets WHERE asset_code='B3'"));
$db->exec('DROP TRIGGER fail_history');

echo 'Sending a form twice'.PHP_EOL;
$page = "index.php?page=supplies&view=$ink";
$form = ['event_type' => 'Receive', 'amount' => '10', 'detail' => 'one delivery'] + $helper->hidden($page, 'event');
$before = (int)field('supplies', $ink, 'quantity');
$helper->send($page, $form);
$helper->send($page, $form);
check('one delivery is counted once', (int)field('supplies', $ink, 'quantity') === $before + 10);
check('the second click still shows success', str_contains($helper->send($page), 'Receive saved for Ink bottle (S1).'));
$page = 'index.php?page=licenses&new=1';
$form = ['name' => 'Twice', 'provider' => 'x'] + $helper->hidden($page);
$helper->send($page, $form);
$helper->send($page, $form);
check('one new license is saved once', value("SELECT COUNT(*) FROM licenses WHERE name='Twice'") === 1);
$page = "index.php?page=assets&edit=$asset";
$form = ['asset_id' => 'A1', 'name' => 'Laptop', 'room' => '12'] + $helper->hidden($page);
$helper->send($page, $form);
$helper->send($page, $form);
check('saving an edit twice is not an error', str_contains($helper->location, "view=$asset"));

echo 'Refused activity keeps what was typed'.PHP_EOL;
$page = "index.php?page=supplies&view=$ink";
$reply = $helper->send($page, ['event_type' => 'Issue', 'amount' => '9999', 'detail' => 'My long note'] + $helper->hidden($page, 'event'));
check('details, type and quantity are kept', str_contains($reply, 'My long note</textarea>') && str_contains($reply, 'name="event_type" value="Issue"') && str_contains($reply, 'value="9999"'));
check('the form stays open', str_contains($reply, 'data-open="Issue"') && str_contains($reply, 'Not enough stock'));

echo 'Several records at once'.PHP_EOL;
$stamps = fn(string $kind, array $ids) => implode(',', array_map(fn($id) => findRecord($db, $kind, $id)['version'] ?? '', $ids));
$bulk = fn(Browser $b, string $kind, array $ids, string $type, array $fields = []) => $b->send("index.php?page=$kind", ['action' => 'bulk', 'event_type' => $type, 'ids' => implode(',', $ids), 'id' => ''] + $fields + ['stamps' => $stamps($kind, $ids)] + $b->hidden("index.php?page=$kind&view=$ids[0]", 'event'));
$told = fn(Browser $b, string $text) => str_contains($b->send('index.php'), $text);
$set = array_map(fn($n) => add($helper, 'assets', ['asset_id' => "M$n", 'name' => "Monitor $n", 'site' => 'Main']), [1, 2, 3]);
$of = fn(string $name) => array_map(fn($id) => field('assets', $id, $name), $set);
$bulk($helper, 'assets', array_slice($set, 0, 2), 'Assignment', ['employee' => 'Benjamin']);
check('several assets are assigned together', $told($helper, 'Assign saved for 2 assets.') && $of('employee') === ['Benjamin', 'Benjamin', ''] && $of('status') === ['In use', 'In use', 'In storage']);
$bulk($helper, 'assets', $set, 'Return');
check('records it does not fit are skipped and counted', $told($helper, 'Return saved for 2 assets. Skipped 1') && $of('status') === array_fill(0, 3, 'In storage'));
check('and nothing is saved if it fits none', str_contains($bulk($helper, 'assets', $set, 'Return'), 'does not fit any'));
$bulk($helper, 'assets', $set, 'Transfer', ['site' => 'North', 'room' => '7']);
check('several assets are moved together', $of('site') === ['North', 'North', 'North'] && $of('room') === ['7', '7', '7']);
$bulk($helper, 'assets', $set, 'Audit');
check('each one has its own history', value('SELECT COUNT(*) FROM events WHERE event_type=\'Audit\' AND asset_id IN ('.implode(',', $set).')') === 3);
$stocks = [$ink, $second];
$held = fn() => array_map(fn($id) => (int)field('supplies', $id, 'quantity'), $stocks);
$before = $held();
$form = ['action' => 'bulk', 'event_type' => 'Receive', 'ids' => implode(',', $stocks), 'amounts' => [$ink => '5', $second => '6']] + $helper->hidden("index.php?page=supplies&view=$ink", 'event');
$helper->send('index.php?page=supplies', $form);
$helper->send('index.php?page=supplies', $form);
check('each supply gets its own quantity, once', $held() === [$before[0] + 5, $before[1] + 6]);
$before = $held();
$reply = $bulk($helper, 'supplies', $stocks, 'Issue', ['amounts' => [$ink => '1', $second => '9999']]);
check('one refused quantity undoes them all and is named', $held() === $before && str_contains($reply, 'Ink bottle (S1): Not enough stock') && str_contains($reply, 'data-open="Issue"') && str_contains($reply, '9999'));
check('a missing quantity is refused', str_contains($bulk($helper, 'supplies', $stocks, 'Receive', ['amounts' => [$ink => '1']]), 'Enter a whole quantity') && $held() === $before);
$bulk($helper, 'supplies', $stocks, 'Adjustment', ['amounts' => [$ink => $before[0], $second => $before[1]], 'seen' => implode(',', $held())]);
check('several supplies are counted together', $told($helper, 'Count saved for 2 supplies.') && $held() === $before);
$bulk($helper, 'licenses', [$plan], 'Renewal', ['renewal' => '2029-01-01']);
check('licenses can be renewed from a selection', field('licenses', $plan, 'renewal') === '2029-01-01' && field('licenses', $plan, 'expiry') === '2027-01-31');
check('repairs are recorded one at a time', str_contains($bulk($helper, 'assets', $set, 'Repair'), 'Choose an activity') && $of('status') === array_fill(0, 3, 'In storage'));
$gone = fn() => value('SELECT COUNT(*) FROM assets WHERE deleted_at IS NOT NULL AND id IN ('.implode(',', $set).')');
check('support cannot delete a selection', str_contains($bulk($helper, 'assets', $set, 'Delete'), 'do not have permission') && $gone() === 0);
check('one missing record stops the whole delete', str_contains($bulk($manager, 'assets', [...$set, 99999], 'Delete'), 'nothing was saved') && $gone() === 0);
check('no more than 200 at a time', str_contains($bulk($manager, 'assets', [...$set, ...range(1000, 1200)], 'Delete'), 'up to 200') && $gone() === 0);
$form = $helper->hidden("index.php?page=assets&view=$set[0]", 'event');
foreach (['', '1;2', 'x', ['1']] as $ids) check('ids sent as '.json_encode($ids).' are refused', str_contains($helper->send('index.php', ['action' => 'bulk', 'event_type' => 'Audit', 'ids' => $ids] + $form), 'Select at least one'));
$rows = explode("\n", trim($helper->send("backend/export.php?kind=assets&ids=$set[0],$set[2]")));
check('an export of a selection has only those', count($rows) === 3 && value("SELECT COUNT(*) FROM audit_log WHERE action LIKE '%xport%' AND detail LIKE '%2 selected%'") === 1);
$helper->send('backend/export.php?kind=assets&ids=1%20OR%201');
check('an export with bad ids is refused', $helper->status === 400);
$bulk($manager, 'assets', $set, 'Delete');
check('admin can delete a selection', $gone() === 3);

echo 'Search and To do'.PHP_EOL;
$go = function (string $q) use ($helper): string { $helper->send('index.php?page=find&q='.rawurlencode($q)); return $helper->location; };
check('a tag opens its record', str_ends_with($go('d1'), "view=$desk"));
check('an item at several sites opens the list', str_contains($go('S1'), 'page=supplies') && !str_contains($go('S1'), 'view='));
check('a person opens the assets they hold', str_contains($go('Ana (E2)'), 'page=assets'));
check('search text is shown safely', !str_contains($helper->send('index.php?page=assets&q=%22%3E%3Cb%3Ehi'), '"><b>hi'));
$low = add($helper, 'supplies', ['sku' => 'T1', 'name' => 'Tape', 'location' => 'Main', 'quantity' => '1', 'reorder' => '5']);
$page = "index.php?page=todo&group=Reorder&job=supplies-$low-Reorder";
$tabs = $helper->send('index.php?page=todo');
check('To do is a tab of the Overview, not in the side menu', preg_match('~<nav aria-label="Main".*?</nav>~s', $tabs, $m) && !str_contains($m[0], 'page=todo') && preg_match('~>\d+ to do<~', $m[0]) && preg_match('~<nav class="tabs".*?</nav>~s', $tabs, $m) && str_contains($m[0], 'page=todo" aria-current'));
check('low stock is on the To do list', str_contains($helper->send($page), '1 left, reorder at 5'));
$helper->send($page, ['amount' => '20', 'detail' => ''] + $helper->hidden($page, 'event'));
check('finishing a job returns to the list without it', str_contains($helper->location, 'page=todo') && field('supplies', $low, 'quantity') === '21' && !str_contains($helper->send('index.php?page=todo&group=Reorder'), "supplies-$low-Reorder"));
check('a note is optional', value("SELECT detail FROM events WHERE supply_stock_id=$low AND event_type='Receive'") === 'Received (quantity: 1 → 21)');
check('but a license note is not', str_contains(act($helper, 'licenses', $plan, 'Note', ['detail' => ' ']), 'Write the note first'));
$helper->send('index.php?page=nothing');
check('an unknown page shows the overview', $helper->status === 200);

echo 'Accounts'.PHP_EOL;
$id = value("SELECT id FROM accounts WHERE username='helper'");
$db->exec("CREATE TRIGGER fail_log BEFORE INSERT ON audit_log FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT='test'");
$boss->send($accounts, ['id' => $id, 'role' => 'admin'] + $boss->hidden($accounts, 'role'));
$db->exec('DROP TRIGGER fail_log');
check('role change is undone if it cannot be logged', value("SELECT role FROM accounts WHERE id=$id") === 'support');
$logged = value('SELECT COUNT(*) FROM audit_log');
foreach (['reset', 'role', 'activate', 'deactivate'] as $action) {
    $reply = $boss->send($accounts, ['action' => $action, 'id' => '9999', 'password' => $password, 'role' => 'admin'] + $boss->hidden($accounts, 'reset'));
    check("$action on a missing account is refused", str_contains($reply, 'Account not found.'));
}
check('and nothing is logged', value('SELECT COUNT(*) FROM audit_log') === $logged);
$boss->send($accounts, ['name' => 'Long', 'username' => str_repeat('u', 51), 'password' => $password, 'role' => 'support'] + $boss->hidden($accounts, 'create'));
$boss->send($accounts, ['name' => str_repeat('n', 101), 'username' => 'long', 'password' => $password, 'role' => 'support'] + $boss->hidden($accounts, 'create'));
check('long names and usernames are refused', value('SELECT COUNT(*) FROM accounts') === 3);

$self = value("SELECT id FROM accounts WHERE username='boss'");
check('your own password cannot be reset without the current one', str_contains($boss->send($accounts, ['id' => $self, 'password' => $password] + $boss->hidden($accounts, 'reset')), 'under My account'));
$reply = $boss->send($accounts, ['name' => 'Typed name', 'username' => 'typed', 'password' => 'short', 'role' => 'admin'] + $boss->hidden($accounts, 'create'));
check('a refused new account keeps what was typed', str_contains($reply, 'data-open') && str_contains($reply, 'value="Typed name"') && !str_contains($reply, 'value="short"'));

$db->exec("UPDATE accounts SET role='superadmin' WHERE id=$id");
$demote = ['id' => $id, 'role' => 'support'];
$reply = $boss->send($accounts, $demote + $boss->hidden($accounts, 'role'));
check('a super administrator is not demoted without confirming', str_contains($reply, 'Tick the box') && value("SELECT role FROM accounts WHERE id=$id") === 'superadmin');
$boss->send($accounts, $demote + ['demote' => '1'] + $boss->hidden($accounts, 'role'));
check('and is demoted after confirming', value("SELECT role FROM accounts WHERE id=$id") === 'support');

echo 'Changing your own password'.PHP_EOL;
$mine = 'settings.php?tab=account';
$new = 'green window nine clouds';
$other = new Browser;
$other->login('helper', $password);
$change = fn($current, $next, $repeat) => $helper->send($mine, ['current' => $current, 'password' => $next, 'repeat' => $repeat] + $helper->hidden($mine, 'change'));
check('wrong current password is refused', str_contains($change('not my password at all', $new, $new), 'current password is not correct'));
check('different repeat is refused', str_contains($change($password, $new, "$new!"), 'do not match'));
check('weak password is refused', str_contains($change($password, 'short', 'short'), 'at least 15'));
check('same password is refused', str_contains($change($password, $password, $password), 'different from'));
check('password can be changed', str_contains($change($password, $new, $new), 'Password changed.'));
$helper->send('index.php');
check('you stay signed in here', $helper->status === 200);
$other->send('index.php');
check('other devices are signed out', str_contains($other->location, 'login.php'));
$other = new Browser;
$other->login('helper', $password);
check('the old password stops working', $other->location === '');
$other->login('helper', $new);
check('the new password works', str_contains($other->location, 'index.php'));
check('it is in the security log', value("SELECT COUNT(*) FROM audit_log WHERE action='Password changed' AND actor_name LIKE '%helper%' AND account_id=$id") === 1);
for ($i = 0; $i < 5; $i++) $change("wrong guess number $i", $password, $password);
check('guessing the current password is blocked', str_contains($change($new, $password, $password), 'Too many failed attempts'));

echo 'Account requests'.PHP_EOL;
$guest = new Browser;
$request = fn($name, $username) => $guest->send($login, ['display_name' => $name, 'username' => $username, 'password' => $password] + $guest->hidden("$login?mode=register", 'register'));
$request(str_repeat('n', 101), 'guest');
$request('Guest', str_repeat('u', 51));
check('long names and usernames are refused', value('SELECT COUNT(*) FROM accounts') === 3 && value('SELECT MAX(LENGTH(detail)) FROM audit_log') < 200);
for ($i = 0; $i < 12; $i++) $reply = $request('Guest', "guest$i");
check('only 10 requests an hour from one address', value('SELECT COUNT(*) FROM accounts') === 13 && str_contains($reply, 'Too many requests'));
$pending = value("SELECT id FROM accounts WHERE username='guest0'");
$boss->send($accounts, ['id' => $pending] + $boss->hidden($accounts, 'reject'));
check('a request can be rejected', value("SELECT COUNT(*) FROM accounts WHERE username='guest0'") === 0 && value("SELECT COUNT(*) FROM audit_log WHERE action='Account request rejected'") === 1);
check('a real account cannot', str_contains($boss->send($accounts, ['id' => $id] + $boss->hidden($accounts, 'reject')), 'Only account requests') && value('SELECT COUNT(*) FROM accounts') === 12);
$logged = value('SELECT COUNT(*) FROM audit_log');
$guest->send($login, ['username' => 'boss'] + $guest->hidden("$login?mode=forgot", 'forgot'));
check('password reset requests share that limit', value('SELECT COUNT(*) FROM audit_log') === $logged);

echo 'Security log pages and search'.PHP_EOL;
$log = 'settings.php?tab=log';
$db->exec("INSERT INTO audit_log(actor_name,action,detail,ip_address) VALUES('Test','Marker','100% oldest','127.0.0.1')");
$db->exec("INSERT INTO audit_log(actor_name,action,detail,ip_address,created_at) WITH RECURSIVE n AS (SELECT 1 AS i UNION ALL SELECT i+1 FROM n WHERE i<600) SELECT 'Test','Filler','','127.0.0.1','2020-03-04 20:00:00' FROM n");
$first = $boss->send($log);
$second = $boss->send("$log&p=2");
check('older entries are on the next page', !str_contains($first, '100% oldest') && str_contains($first, 'Older entries') && str_contains($second, '100% oldest') && str_contains($second, 'Newer entries'));
check('a page past the end shows the last one', str_contains($boss->send("$log&p=99"), '100% oldest'));
check('search finds entries on other pages', str_contains($boss->send("$log&q=100%25+OLD"), '100% oldest'));
check('search finds the date as shown', str_contains($boss->send("$log&q=mar+5,+2020"), '<span class="count">600<'));
check('search says when nothing matches', str_contains($boss->send("$log&q=zzz"), 'Nothing in the log matches'));
check('search text is shown safely', !str_contains($boss->send("$log&q=%22%3E%3Cb%3Ehi"), '"><b>hi'));

echo 'Exports and pages'.PHP_EOL;
add($helper, 'assets', ['asset_id' => 'C1', 'name' => '=1+1', 'notes' => 'say "hi", C:\\']);
$rows = array_map(fn($line) => str_getcsv($line, ',', '"', ''), explode("\n", trim($helper->send('backend/export.php?kind=assets'))));
check('export opens as a table and formulas are made safe', $rows[1][3] === "'=1+1" && $rows[1][18] === 'say "hi", C:\\');
$today = (new DateTime('now', new DateTimeZone('Asia/Manila')))->format('Y-m-d');
check('activity report downloads', str_contains($boss->send("backend/report.php?start=$today&end=$today"), 'Adjustment'));
$pages = ['index.php', 'index.php?tab=locations', 'index.php?tab=locations&site=Main', 'index.php?page=todo', 'index.php?page=assets', "index.php?page=supplies&view=$ink", 'index.php?page=licenses&new=1', 'settings.php', 'settings.php?tab=account', 'settings.php?tab=accounts', 'settings.php?tab=lists', 'settings.php?tab=deleted', 'settings.php?tab=logo', 'settings.php?tab=activity', 'settings.php?tab=activity&p=99', 'settings.php?tab=log'];
foreach ($pages as $page) { $boss->send($page); check("opens $page", $boss->status === 200); }
$overview = $boss->send('index.php');
check('overview counts every list', array_map(intval(...), preg_match_all('~<small>(?:Assets|Licenses|Units in stock)</small><strong>([\d,]+)</strong>~', $overview, $m) ? str_replace(',', '', $m[1]) : []) === array_map(fn($sql) => (int)value($sql), ['SELECT SUM(quantity) FROM supply_stocks WHERE deleted_at IS NULL', 'SELECT COUNT(*) FROM assets WHERE deleted_at IS NULL', 'SELECT COUNT(*) FROM licenses WHERE deleted_at IS NULL']));
$manager->send('settings.php?tab=activity');
check('activity is only for super administrators', $manager->status === 403 && str_contains($boss->send('settings.php'), 'tab=activity') && !str_contains($manager->send('settings.php'), 'tab=activity'));
check('Log Out is in Settings', str_contains($boss->send('settings.php?tab=log'), 'authentication/logout.php') && !str_contains($overview, 'authentication/logout.php'));
$logo = 'settings.php?tab=logo';
$picture = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
$token = $boss->hidden($logo, 'logo');
check('a logo that is not an image is refused', str_contains($boss->send($logo, $token, '<?php echo 1;'), 'Use a PNG, JPG or WebP') && str_contains($boss->send($logo, $token, '<svg xmlns="http://www.w3.org/2000/svg"/>'), 'Use a PNG, JPG or WebP') && !is_file("$copy/uploads/logo"));
check('a logo over 1 MB is refused', str_contains($boss->send($logo, $token, $picture . str_repeat('x', 1100000)), 'too large') && !is_file("$copy/uploads/logo"));
$manager->send($logo, $token, $picture);
check('only a super administrator can change the logo', $manager->status === 403 && !is_file("$copy/uploads/logo"));
$boss->send($logo, ['csrf' => 'wrong'] + $token, $picture);
check('a logo form from another site is refused', !is_file("$copy/uploads/logo"));
$boss->send($logo, $token, $picture);
$anyone = new Browser;
check('a new logo shows in the side bar and at sign-in', $anyone->send('logo.php') === $picture && str_contains($boss->send('index.php'), 'src="logo.php?v=') && str_contains($anyone->send($login), 'src="../logo.php?v='));
$boss->send($logo, ['action' => 'original'] + $token);
$anyone->send('logo.php');
check('the original logo can be put back', $anyone->status === 404 && str_contains($boss->send('index.php'), 'src="frontend/logo-dark.png"') && value("SELECT COUNT(*) FROM audit_log WHERE action LIKE 'Logo changed%'") === 2);
check('an open record shows its ID and status once', substr_count(explode('</aside>', explode('<aside class="drawer"', $boss->send("index.php?page=assets&view=$asset"))[1])[0], '>A1<') === 1 && substr_count(explode('</aside>', explode('<aside class="drawer"', $boss->send("index.php?page=assets&view=$asset"))[1])[0], 'class="badge') === 1);
check('a record that does not exist shows the list', str_contains($boss->send('index.php?page=assets&view=99999'), 'class="records"'));
check('daily backup was made', count(glob("$copy/backups/daily-*.sql")) === 1);

echo 'Findings from the project audit'.PHP_EOL;
act($helper, 'assets', $desk, 'Return');
check('a mistyped employee number is refused', str_contains(act($helper, 'assets', $desk, 'Assignment', ['employee' => 'Ana (E9)']), 'No employee matches') && value("SELECT COUNT(*) FROM employees WHERE full_name LIKE '%(E9)'") === 0);
$shared = add($helper, 'assets', ['asset_id' => 'F1', 'name' => 'Kiosk', 'status' => 'In use', 'site' => 'Main', 'room' => '5']);
check('a transfer cannot leave an asset in use with nobody and nowhere', str_contains(act($helper, 'assets', $shared, 'Transfer', ['site' => 'Main', 'room' => '']), 'needs an employee') && field('assets', $shared, 'room') === '5');
check('a merge is in the history of each record it moved', value("SELECT COUNT(*) FROM events WHERE asset_id=$typo AND detail='Names merged (Site: Nroth → North)'") === 1);
insertRow($db, 'events', ['asset_id' => $shared, 'event_type' => 'Audit', 'detail' => 'Early audit', 'actor_name' => 'Test', 'created_at' => '2020-01-01 22:00:00']);
check('times are Philippine time', str_contains($boss->send('index.php?page=todo'), 'Last audit Jan 2, 2020') && str_contains($boss->send("index.php?page=assets&view=$shared"), 'Jan 2, 2020 6:00 AM'));
add($helper, 'assets', ['asset_id' => 'F2', 'name' => 'PEÑA laptop']);
check('search text handles capital Ñ', str_contains($helper->send('index.php?page=assets'), 'peña laptop'));
$db->exec('DELETE FROM login_failures');
$stranger = new Browser;
$blocks = value("SELECT COUNT(*) FROM audit_log WHERE action='Sign-in blocked'");
$db->exec("INSERT INTO login_failures(username,ip_address) VALUES('nobody','127.0.0.1'),('nobody','127.0.0.1'),('nobody','127.0.0.1'),('nobody','127.0.0.1'),('nobody','127.0.0.1')");
for ($i = 0; $i < 4; $i++) $blocked = $stranger->send($login, ['username' => 'nobody', 'password' => 'x'] + $stranger->hidden($login, 'login'));
check('a blocked sign-in is logged once, not every try', str_contains($blocked, 'Too many failed attempts') && value("SELECT COUNT(*) FROM audit_log WHERE action='Sign-in blocked'") - $blocks <= 1 && value("SELECT COUNT(*) FROM audit_log WHERE action='Sign-in blocked'") >= 1);
$db->exec('DELETE FROM login_failures');
$weak = insertRow($db, 'accounts', ['username' => 'oldhash', 'display_name' => 'Old hash', 'password_hash' => password_hash($password, PASSWORD_BCRYPT, ['cost' => 4]), 'is_active' => 1]);
$stranger->login('oldhash', $password);
check('an older password hash is made stronger at sign-in', !password_needs_rehash(value("SELECT password_hash FROM accounts WHERE id=$weak"), PASSWORD_DEFAULT));

echo 'Findings from the redesign review'.PHP_EOL;
$lent = add($helper, 'assets', ['asset_id' => 'G1', 'name' => 'Camera', 'status' => 'In storage']);
$page = "index.php?page=assets&view=$lent";
[$one, $two] = [$helper->hidden($page, 'event'), $manager->hidden($page, 'event')];
$helper->send($page, ['event_type' => 'Assignment', 'employee' => 'Gina'] + $one);
$reply = $manager->send($page, ['event_type' => 'Assignment', 'employee' => 'Hugo'] + $two);
check('an asset someone else just assigned is not assigned again', str_contains($reply, 'its status is now In use') && field('assets', $lent, 'employee') === 'Gina');
$old = $manager->hidden($page, 'event');
act($helper, 'assets', $lent, 'Transfer', ['site' => 'Main', 'room' => '7']);
$reply = $manager->send($page, ['event_type' => 'Transfer', 'site' => 'Main', 'room' => '8'] + $old);
check('an activity from an old page is refused', str_contains($reply, 'changed after you opened it') && field('assets', $lent, 'room') === '7');
check('it works again from the latest page', $manager->send($page, ['event_type' => 'Transfer', 'site' => 'Main', 'room' => '8'] + $manager->hidden($page, 'event')) === '' && field('assets', $lent, 'room') === '8');
$old = $manager->hidden($page, 'event');
$edit = "index.php?page=assets&edit=$lent";
$helper->send($edit, ['asset_id' => 'G1', 'name' => 'Camera', 'status' => 'Retired'] + $helper->hidden($edit));
$manager->send($page, ['event_type' => 'Return'] + $old);
check('an old page cannot bring back a retired asset', field('assets', $lent, 'status') === 'Retired');
$pens = add($helper, 'supplies', ['sku' => 'G2', 'name' => 'Pens', 'location' => 'Main', 'quantity' => '5']);
$page = "index.php?page=supplies&view=$pens";
$old = $manager->hidden($page, 'event');
move($helper, $pens, 'Receive', '10');
$manager->send($page, ['event_type' => 'Issue', 'amount' => '3'] + $old);
check('stock from two people is still counted', field('supplies', $pens, 'quantity') === '12');
$plan = add($helper, 'licenses', ['name' => 'Plan', 'provider' => 'Maker', 'renewal' => '2020-01-01', 'expiry' => '2020-02-01']);
check('a license cannot be renewed to a past date', str_contains(act($helper, 'licenses', $plan, 'Renewal', ['renewal' => '2020-03-01', 'expiry' => '2099-01-01']), 'renewal date has already passed'));
check('renewing asks for a new expiry date if the old one has passed', str_contains(act($helper, 'licenses', $plan, 'Renewal', ['renewal' => '2099-01-01', 'expiry' => '']), 'Enter the new expiry date') && field('licenses', $plan, 'renewal') === '2020-01-01');
act($helper, 'licenses', $plan, 'Renewal', ['renewal' => '2099-01-01', 'expiry' => '2099-02-01']);
check('a license is renewed with both dates', field('licenses', $plan, 'expiry') === '2099-02-01');
$group = 'index.php?page=todo&group=Repairs';
$fix = add($helper, 'assets', ['asset_id' => 'G3', 'name' => 'Drill', 'status' => 'Under repair']);
$job = "$group&job=assets-$fix-Repairs";
$manager->send($job, $manager->hidden($job, 'event'));
check('a job can still be finished from To do', field('assets', $fix, 'status') === 'In storage');

echo 'Safety findings from the second audit'.PHP_EOL;
$page = "index.php?page=supplies&view=$pens"; // 12 on hand
$old = $manager->hidden($page, 'event');
move($helper, $pens, 'Issue', '2');
$reply = $manager->send($page, ['event_type' => 'Adjustment', 'amount' => '12'] + $old);
check('a count made before stock moved is refused', str_contains($reply, 'from 12 to 10') && field('supplies', $pens, 'quantity') === '10');
move($manager, $pens, 'Adjustment', '9');
check('counting again from the latest page works', field('supplies', $pens, 'quantity') === '9');
$tape = add($helper, 'supplies', ['sku' => 'S9', 'name' => 'Tape', 'location' => 'Main', 'quantity' => '4']);
$countBoth = fn($seen) => $bulk($manager, 'supplies', [$pens, $tape], 'Adjustment', ['amounts' => [$pens => '8', $tape => '3'], 'seen' => $seen]);
$reply = $countBoth('9,5');
check('one old quantity undoes a count of several supplies', str_contains($reply, 'Tape') && str_contains($reply, 'from 5 to 4') && field('supplies', $pens, 'quantity') === '9');
$countBoth('9,4');
check('and it works with the latest quantities', field('supplies', $pens, 'quantity') === '8' && field('supplies', $tape, 'quantity') === '3');

foreach (['password1234567', 'qwertyuiopasdfg', '123456789012345', 'P@ssword2026!!!', 'monkeymonkeymonkey', '1qaz2wsx3edc4rfv'] as $weak) {
    $boss->send($accounts, ['name' => 'Weak', 'username' => 'weakling', 'password' => $weak, 'role' => 'support'] + $boss->hidden($accounts, 'create'));
}
check('well-known passwords are refused', value("SELECT COUNT(*) FROM accounts WHERE username='weakling'") === 0);
$boss->send($accounts, ['name' => 'Fine', 'username' => 'finefine', 'password' => 'my password is green tea', 'role' => 'support'] + $boss->hidden($accounts, 'create'));
check('a sentence with a common word in it is allowed', value("SELECT COUNT(*) FROM accounts WHERE username='finefine'") === 1);

$db->exec('DELETE FROM login_failures');
for ($i = 1; $i <= 20; $i++) foreach (['finefine', 'manager'] as $name) insertRow($db, 'login_failures', ['username' => $name, 'ip_address' => "203.0.113.$i"]);
$stranger = new Browser;
$stranger->login('finefine', 'my password is green tea');
check('many failures from other addresses block a new address', $stranger->location === '');
$stranger->login('manager', $password);
check('but not an address where that person signed in before', str_contains($stranger->location, 'index.php'));
$db->exec('DELETE FROM login_failures');
$stranger->login('finefine', 'my password is green tea');
check('and the new address works once the failures are gone', str_contains($stranger->location, 'index.php'));

$warning = 'backup could not be saved';
check('no backup warning when the backup worked', !str_contains($boss->send('index.php'), $warning));
$log = file_get_contents("$copy/logs/app.log");
rename("$copy/backups", "$copy/backups-kept");
file_put_contents("$copy/backups", 'in the way');
check('a failed backup is shown to the super administrator', str_contains($boss->send('index.php'), $warning) && str_contains($boss->send('settings.php'), $warning));
check('but not to others', !str_contains($manager->send('index.php'), $warning));
unlink("$copy/backups");
rename("$copy/backups-kept", "$copy/backups");
file_put_contents("$copy/logs/app.log", $log); // the warnings above were on purpose
check('the warning goes away when backups work again', !str_contains($boss->send('index.php'), $warning));

$reset = function (string $username, string $typed) use ($copy): string {
    file_put_contents("$copy/typed.txt", $typed);
    return command($copy, 'backend/create-admin.php --reset '.escapeshellarg($username).' < '.escapeshellarg("$copy/typed.txt"));
};
check('the terminal reset needs a strong password', str_contains($reset('boss', "short\n"), 'at least 15'));
check('and is only for super administrators', str_contains($reset('manager', "$new\n"), 'No super administrator') && password_verify($password, value("SELECT password_hash FROM accounts WHERE username='manager'")));
check('a forgotten super administrator password can be reset', str_contains($reset('boss', "$new\n"), 'Password reset'));
$boss->send('index.php');
$signedOut = str_contains($boss->location, 'login.php');
$boss->login('boss', $new);
check('it signs out the old sessions and is in the security log', $signedOut && str_contains($boss->location, 'index.php') && value("SELECT COUNT(*) FROM audit_log WHERE action='Password reset' AND detail LIKE '%boss%terminal%'") === 1);

echo 'Findings from the third audit'.PHP_EOL;
[$first, $second] = array_map(fn($n) => add($manager, 'assets', ['asset_id' => "T$n", 'name' => "Phone $n", 'status' => 'In use', 'employee' => 'Omar', 'site' => 'Main']), [1, 2]);
$two = [$first, $second];
$old = $stamps('assets', $two);
act($manager, 'assets', $second, 'Return');
act($manager, 'assets', $second, 'Assignment', ['employee' => 'Lea']);
$reply = $bulk($manager, 'assets', $two, 'Return', ['stamps' => $old]);
check('an old page cannot return an asset given to someone else', str_contains($reply, 'Phone 2 (T2)') && field('assets', $second, 'employee') === 'Lea');
check('and the other selected assets are not changed either', field('assets', $first, 'employee') === 'Omar');
check('a form without the versions is refused', str_contains($bulk($manager, 'assets', $two, 'Return', ['stamps' => '']), 'Nothing was saved') && field('assets', $first, 'employee') === 'Omar');
$old = $stamps('assets', $two);
act($manager, 'assets', $first, 'Transfer', ['site' => 'North', 'room' => '5']);
$bulk($manager, 'assets', $two, 'Transfer', ['site' => 'South', 'stamps' => $old]);
check('an old page cannot move an asset again', field('assets', $first, 'site') === 'North' && field('assets', $second, 'site') === 'Main');
$bulk($manager, 'assets', $two, 'Return');
check('it works from the latest page', field('assets', $first, 'employee') . field('assets', $second, 'employee') === '');
$plan2 = add($manager, 'licenses', ['name' => 'Fonts', 'provider' => 'Type Co', 'renewal' => '2030-01-01']);
$old = $stamps('licenses', [$plan2]);
act($manager, 'licenses', $plan2, 'Renewal', ['renewal' => '2032-01-01']);
$bulk($manager, 'licenses', [$plan2], 'Renewal', ['renewal' => '2031-01-01', 'stamps' => $old]);
check('an old page cannot undo a renewal', field('licenses', $plan2, 'renewal') === '2032-01-01');

$day = fn(string $change) => (new DateTimeImmutable($change, new DateTimeZone('Asia/Manila')))->format('Y-m-d');
$ends = fn(string $name, array $dates) => add($manager, 'licenses', ['name' => $name, 'provider' => 'Type Co'] + $dates);
$soon = $ends('Ends soon', ['expiry' => $day('+3 days')]);
$ends('Ended already', ['expiry' => $day('-1 day')]);
$ends('Ends first', ['expiry' => $day('+5 days'), 'renewal' => $day('+400 days')]);
$ends('Ends much later', ['expiry' => $day('+400 days')]);
$ends('No dates', []);
$job = function (string $name) use (&$todo): string { return preg_match('~<a class="line"[^>]*>(?:(?!</a>).)*<strong>'.$name.'</strong>(?:(?!</a>).)*</a>~s', $todo, $m) ? $m[0] : ''; };
$todo = $manager->send('index.php?page=todo&group=Renewals');
check('a license that expires soon is in To do', str_contains($job('Ends soon'), 'Expires ') && str_contains($job('Ends soon'), 'Expires soon'));
check('so is one that expired', str_contains($job('Ended already'), 'Expired '));
check('and one that expires before it renews', $job('Ends first') !== '');
check('but not one with a later date or no date', $job('Ends much later') === '' && $job('No dates') === '');
act($manager, 'licenses', $soon, 'Renewal', ['renewal' => $day('+365 days'), 'expiry' => $day('+365 days')]);
$todo = $manager->send('index.php?page=todo&group=Renewals');
check('renewing it finishes the job', $job('Ends soon') === '');

$visitor = new Browser;
$typedIn = fn(string $page, string $name, string $value): bool => (bool)preg_match('~name="'.$name.'"[^>]*value="'.preg_quote($value, '~').'"~', $page);
$reply = $visitor->send($login, ['username' => 'nobodyhere', 'password' => 'wrong password here'] + $visitor->hidden($login, 'login'));
check('a refused sign-in keeps the username', $typedIn($reply, 'username', 'nobodyhere') && !str_contains($reply, 'wrong password here'));
$reply = $visitor->send($login, ['display_name' => 'Típo "Q"', 'username' => 'typeduser', 'password' => 'short'] + $visitor->hidden("$login?mode=register", 'register'));
check('a refused account request keeps the name and username', $typedIn($reply, 'display_name', 'Típo &quot;Q&quot;') && $typedIn($reply, 'username', 'typeduser'));
$db->exec('DELETE FROM login_failures');
$reply = $lists('sites', $manager, ['name' => 'main']);
check('a refused new name keeps its form open', (bool)preg_match('~id="add-name-dialog"[^>]*data-open~', $reply) && $typedIn($reply, 'name', 'main'));
$reply = $lists('employees', $manager, ['action' => 'rename', 'id' => $idOf('employees', 'Lea'), 'name' => 'Omar', 'code' => '']);
check('so does a refused edit', (bool)preg_match('~id="rename-dialog"[^>]*data-open~', $reply) && $typedIn($reply, 'name', 'Omar') && $typedIn($reply, 'was', 'Lea') && $typedIn($reply, 'id', (string)$idOf('employees', 'Lea')));

$gone = 'was deleted or does not exist';
check('a missing record is explained', str_contains($manager->send('index.php?page=assets&view=99999'), $gone) && str_contains($manager->send('index.php?page=assets&edit=99999'), $gone));
check('a record that is there has no such message', !str_contains($manager->send("index.php?page=assets&view=$first"), $gone) && !str_contains($manager->send('index.php?page=assets'), $gone));

$idOfAccount = fn(string $username): int => (int)value('SELECT id FROM accounts WHERE username='.$db->quote($username));
$nameOf = fn(string $username): string => value('SELECT display_name FROM accounts WHERE username='.$db->quote($username));
$fixName = fn(Browser $b, string $username, string $name, ?string $was = null): string => $b->send($accounts, ['action' => 'name', 'id' => $idOfAccount($username), 'name' => $name, 'was' => $was ?? $nameOf($username)] + $boss->hidden($accounts, 'create'));
$before = $nameOf('finefine');
$fixName($boss, 'finefine', 'Fine Reyes');
check('a super administrator can correct a name', $nameOf('finefine') === 'Fine Reyes' && value("SELECT COUNT(*) FROM audit_log WHERE action='Account name changed' AND detail LIKE '%finefine%$before%Fine Reyes%'") === 1);
check('an old page cannot undo a newer name', str_contains($fixName($boss, 'finefine', 'Older', $before), 'changed to Fine Reyes') && $nameOf('finefine') === 'Fine Reyes');
$reply = $fixName($boss, 'finefine', '');
check('an empty name is refused and the form stays open', $nameOf('finefine') === 'Fine Reyes' && (bool)preg_match('~id="name-dialog"[^>]*data-open~', $reply));
check('they can correct their own, and it shows at once', str_contains($fixName($boss, 'boss', 'Big Boss'), '<strong>Big Boss</strong><small>') && $nameOf('boss') === 'Big Boss');
$fixName($manager, 'finefine', 'Nope');
check('an admin cannot', $manager->status === 403 && $nameOf('finefine') === 'Fine Reyes');

echo 'Optional findings from the second audit'.PHP_EOL;
[$stays, $leaves] = array_map(fn($n) => add($helper, 'assets', ['asset_id' => "R$n", 'name' => 'Lamp', 'status' => 'In storage', 'site' => 'East', 'room' => '9', 'serial' => 'SAME-1']), [1, 2]);
$room = 'index.php?tab=locations&site=East&room=9';
$old = $helper->hidden($room, 'bulk');
act($manager, 'assets', $leaves, 'Transfer', ['site' => 'East', 'room' => '10']);
$helper->send($room, $old);
$audits = fn($id) => value("SELECT COUNT(*) FROM events WHERE asset_id=$id AND event_type='Audit'");
check('a room audit skips an asset that left the room', $audits($stays) === 1 && $audits($leaves) === 0 && str_contains($helper->send($room), 'Skipped 1 asset no longer in this room'));
act($manager, 'assets', $stays, 'Transfer', ['site' => 'East', 'room' => '10']);
$old['once'] = bin2hex(random_bytes(16));
check('and saves nothing if all of them left', str_contains($helper->send($room, $old), 'no longer in this room, so nothing was saved') && $audits($stays) === 1);
$plain = add($helper, 'assets', ['asset_id' => 'R3', 'name' => 'Lamp', 'status' => 'In storage']);
$nowhere = 'index.php?tab=locations&site=__unassigned__&room=__unassigned__';
$helper->send($nowhere, $helper->hidden($nowhere, 'bulk'));
check('assets with no site or room can be audited too', $audits($plain) === 1);
saveTogether($db, function () use ($db) { for ($i = 0; $i < 201; $i++) createRecord($db, 'assets', ['asset_id' => "HALL$i", 'name' => 'Seat', 'site' => 'Hall', 'room' => '1', 'status' => 'In storage'] + array_fill_keys(array_keys(FIELDS['assets']), '')); });
$room = 'index.php?tab=locations&site=Hall&room=1';
$helper->send($room, $helper->hidden($room, 'bulk'));
check('a room with more than 200 assets can be audited', value("SELECT COUNT(*) FROM events e JOIN assets a ON a.id=e.asset_id WHERE a.asset_code LIKE 'HALL%' AND e.event_type='Audit'") === 201);
$helper->send('index.php?page=find&q=SAME-1');
check('a serial number two assets share opens Assets', $helper->location === 'index.php?page=assets&q=SAME-1');
$east = $idOf('sites', 'East');
$lists('sites', $manager, ['action' => 'rename', 'id' => $east, 'name' => 'East wing']);
check('an old rename form does not undo a newer name', str_contains($lists('sites', $boss, ['action' => 'rename', 'id' => $east, 'name' => 'Eastern', 'was' => 'East']), 'changed to East wing') && $idOf('sites', 'East wing') === $east);
preg_match('~action="authentication/logout.php".*?name="csrf" value="([^"]+)"~s', $helper->send('settings.php'), $m);
$tab = clone $helper;
$tab->send('authentication/logout.php', ['csrf' => 'old']);
check('Log Out from an old page explains itself', str_contains($tab->location, 'settings.php') && str_contains($tab->send('settings.php'), 'Log out again'));
$helper->send('authentication/logout.php', ['csrf' => $m[1]]);
$tab->send('authentication/logout.php', ['csrf' => $m[1]]);
check('Log Out in a second tab goes to sign-in', $tab->status === 302 && $tab->location === 'login.php');
$tab->send('index.php');
check('and nobody is signed in', str_contains($tab->location, 'login.php'));
echo 'Test data and guide'.PHP_EOL;
check('demo data loads once', str_contains(command($copy, 'backend/seed-demo.php'), 'Added 30') && str_contains(command($copy, 'backend/seed-demo.php'), 'already added'));
$cases = command($copy, 'backend/seed-cases.php');
check('test cases load once'.(str_contains($cases, 'Added 8') ? '' : ": $cases"), str_contains($cases, 'Added 8') && str_contains(command($copy, 'backend/seed-cases.php'), 'already added'));
$asset7 = value("SELECT id FROM assets WHERE asset_code='CASE-A07' AND deleted_at IS NOT NULL");
$token = ['id' => $asset7, 'kind' => 'assets', 'action' => 'restore', 'csrf' => $boss->hidden('settings.php?tab=deleted', 'restore')['csrf']];
$boss->send('index.php', $token);
check('a deleted record whose ID is used again is not restored', value("SELECT deleted_at FROM assets WHERE id=$asset7") !== null);
check('every stock matches its last movement', value('SELECT COUNT(*) FROM supply_stocks s JOIN events e ON e.id=(SELECT MAX(id) FROM events WHERE supply_stock_id=s.id AND quantity_after IS NOT NULL) WHERE e.quantity_after<>s.quantity') === 0);
foreach (['index.php', 'index.php?page=assets', 'index.php?page=supplies', 'index.php?page=licenses', 'settings.php?tab=lists', 'settings.php?tab=accounts'] as $page) { $boss->send($page); check("opens $page with test data", $boss->status === 200); }
$guide = file_get_contents("$root/docs/database.md");
$missing = array_filter($db->query('SELECT table_name,column_name FROM information_schema.columns WHERE table_schema=DATABASE()')->fetchAll(PDO::FETCH_NUM), fn($c) => !preg_match("/^#### `$c[0]`(?:(?!^####).)*^\| `$c[1]` \|/ms", $guide));
check('the database guide covers every column '.implode(', ', array_map(fn($c) => implode('.', $c), $missing)), !$missing);

echo 'Backup and restore'.PHP_EOL;
require "$copy/backend/backup.php";
check('only calculated columns are left out of backups', isCalculated('VIRTUAL GENERATED') && isCalculated('STORED GENERATED') && !isCalculated('DEFAULT_GENERATED') && !isCalculated('DEFAULT_GENERATED on update CURRENT_TIMESTAMP'));
command($copy, 'backend/backup.php'); // also clears the year-old log entries added above
check('log entries over a year old are cleared', value("SELECT COUNT(*) FROM audit_log WHERE action='Filler'") === 0 && value("SELECT COUNT(*) FROM audit_log WHERE action='Marker'") === 1);
command($copy, 'backend/backup.php');
$backup = glob("$copy/backups/daily-*.sql")[0];
check('restoring over existing data is refused', str_contains(command($copy, 'backend/backup.php --restore '.escapeshellarg($backup)), 'already has tables'));
useDatabase($copy, 'ims_restored');
check('a backup restores into an empty database', str_contains(command($copy, 'backend/backup.php --restore '.escapeshellarg($backup)), 'Restored'));
$db->exec('CREATE DATABASE ims_new CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci');
useDatabase($copy, 'ims_new');
command($copy, 'database/migrate.php');
$createAdmin = function (string $typed) use ($copy): string {
    file_put_contents("$copy/typed.txt", $typed);
    return command($copy, 'backend/create-admin.php < '.escapeshellarg("$copy/typed.txt"));
};
check('the first administrator needs a strong password', str_contains($createAdmin("New Boss\nnewboss\nshort\n"), 'at least 15'));
check('the first administrator can be created from a terminal', str_contains($createAdmin("New Boss\nnewboss\n$password\n"), 'Super administrator created') && value("SELECT COUNT(*) FROM ims_new.accounts WHERE username='newboss' AND role='superadmin' AND is_active=1") === 1);
check('but only the first', str_contains($createAdmin("Other\nother\n$password\n"), 'already has accounts'));
useDatabase($copy, 'ims_test');
$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$different = array_filter($tables, function ($table) use ($db) {
    [$was, $now] = array_map(fn($name) => $db->query("SELECT * FROM $name.$table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC), ['ims_test', 'ims_restored']);
    return $was !== $now;
});
$triggers = fn($name) => value("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$name'");
check('every restored row is identical '.implode(', ', $different), count($tables) === 14 && !$different);
check('and the logs are still protected', $triggers('ims_restored') === 4 && $triggers('ims_test') === 4);

preg_match_all('/PHP (?:Warning|Deprecated|Notice).*/', (string)@file_get_contents("$copy/logs/app.log"), $m);
check('no PHP warnings were logged', !$m[0]);
foreach (array_unique(preg_replace('/^.*?PHP/', 'PHP', $m[0])) as $line) echo "      $line".PHP_EOL;

echo PHP_EOL.($failed ? "$failed failed" : 'All passed').PHP_EOL;
exit($failed ? 1 : 0);
