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
$server = proc_open([PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'memory_limit=128M', '-d', "session.save_path=$copy/sessions", '-S', $address, '-t', "$copy/public"], [1 => $quiet, 2 => $quiet], $pipes);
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
// Handing over to a second super administrator.
$roleNow = fn() => value("SELECT role FROM accounts WHERE id=$id");
$promote = fn(string $current, Browser $by) => $by->send($accounts, ['action' => 'role', 'id' => $id, 'role' => 'superadmin', 'current' => $current] + $boss->hidden($accounts, 'role'));
check('support cannot become super administrator at once', str_contains($promote($password, $boss), 'Only an active admin') && $roleNow() === 'support');
$db->exec("UPDATE accounts SET role='admin',is_active=0 WHERE id=$id");
check('nor can an account that is turned off', str_contains($promote($password, $boss), 'Only an active admin') && $roleNow() === 'admin');
$db->exec("UPDATE accounts SET is_active=1 WHERE id=$id");
check('making a super administrator needs your own password', str_contains($promote('wrong password here', $boss), 'current password is not correct') && str_contains($promote('', $boss), 'current password is not correct') && $roleNow() === 'admin' && value("SELECT COUNT(*) FROM login_failures WHERE username='boss'") === 2);
$db->exec("DELETE FROM login_failures WHERE username='boss'");
$promote($password, $boss);
check('an admin can be made super administrator, and it is logged', $roleNow() === 'superadmin' && value("SELECT COUNT(*) FROM audit_log WHERE action='Role changed' AND detail LIKE '%role: Super administrator'") === 1);
$boss->send($accounts, ['action' => 'create', 'name' => 'Direct', 'username' => 'direct', 'password' => $password, 'role' => 'superadmin'] + $boss->hidden($accounts, 'create'));
check('a new account cannot start as super administrator', value("SELECT COUNT(*) FROM accounts WHERE username='direct'") === 0);
// Two super administrators demote each other at the same moment: this one waits, and loses the role while waiting.
$form = http_build_query(['action' => 'role', 'id' => $id, 'role' => 'support', 'demote' => '1'] + $boss->hidden($accounts, 'role'));
$cookies = implode('; ', array_map(fn($k, $v) => "$k=$v", array_keys($c = (fn() => $this->cookies)->call($boss)), $c));
$db->query("SELECT GET_LOCK('ims_test.write',5)")->fetchColumn();
$waiting = stream_socket_client("tcp://$address");
fwrite($waiting, "POST /$accounts HTTP/1.0\r\nHost: $address\r\nCookie: $cookies\r\nContent-Type: application/x-www-form-urlencoded\r\nContent-Length: ".strlen($form)."\r\n\r\n$form");
for ($i = 0; $i < 50 && !value("SELECT COUNT(*) FROM information_schema.processlist WHERE state='User lock'"); $i++) usleep(100000);
$db->exec("UPDATE accounts SET role='admin' WHERE username='boss'");
$db->query("SELECT RELEASE_LOCK('ims_test.write')")->fetchColumn();
$reply = stream_get_contents($waiting);
check('two super administrators cannot demote each other at once', $i < 50 && str_contains($reply, 'no longer a super administrator') && $roleNow() === 'superadmin');
$db->exec("UPDATE accounts SET role='superadmin' WHERE username='boss'");
$db->exec("UPDATE accounts SET role='support' WHERE id=$id");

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

echo 'People who left'.PHP_EOL;
require_once "$copy/backend/people.php";
$stampOf = function (int $id) use ($db): string { foreach (peopleWhoLeft($db) as $row) if ($row['id'] === $id) return $row['stamp']; return ''; };
$left = 'settings.php?tab=people';
$person = fn(string $name, string $column) => value("SELECT $column FROM employees WHERE full_name=".$db->quote($name).' ORDER BY id DESC LIMIT 1');
$leave = fn(Browser $b, array $form) => $b->send($left, $form + ['action' => 'left', 'reason' => 'AWOL', 'left_on' => $day('-10 days')] + $boss->hidden($accounts, 'create'));
foreach ([$manager, $helper] as $b) { $b->send($left); check('only a super administrator can open the page', $b->status === 403); }
$phone = add($helper, 'assets', ['asset_id' => 'W1', 'name' => 'Work phone', 'status' => 'In use', 'employee' => 'Nora Velasco', 'site' => 'Main', 'notes' => 'Ask Nora Velasco for the PIN. Not for Nora Velascote.']);
$nora = (int)$person('Nora Velasco', 'id');
$leave($manager, ['id' => $nora]);
check('nor mark somebody as left', $manager->status === 403 && $person('Nora Velasco', 'left_on') === null);
foreach (['a wrong reason' => ['reason' => 'Fired'], 'no reason' => ['reason' => ''], 'a day in the future' => ['left_on' => $day('+2 days')], 'a day that is not real' => ['left_on' => '2025-02-30']] as $what => $bad) check("$what is refused and the form stays open", (bool)preg_match('~id="left-dialog"[^>]*data-open~', $leave($boss, ['id' => $nora] + $bad)) && $person('Nora Velasco', 'left_on') === null);
$reply = $leave($boss, ['id' => $nora]);
check('a super administrator can, and sees what to get back', str_contains($reply, 'Work phone (W1)') && str_contains($reply, '<td>AWOL</td>') && $person('Nora Velasco', 'left_reason') === 'AWOL');
check('marking them twice is refused', str_contains($leave($boss, ['id' => $nora]), 'already marked as left'));
check('the name is no longer offered in forms', !str_contains($helper->send('index.php?page=assets&new=1'), '<option value="Nora Velasco">'));
check('an admin cannot show it again', str_contains($lists('employees', $manager, ['action' => 'show', 'id' => $nora]), 'Only a super administrator') && $person('Nora Velasco', 'left_on') !== null);
$seen = $manager->send('settings.php?tab=lists&list=employees').$manager->send("index.php?page=assets&view=$phone").$manager->send('backend/export.php?kind=assets').$boss->send('backend/report.php?start='.$day('-1 day').'&end='.$day('now')).$boss->send('settings.php?tab=log');
check('the reason is not in lists, records, exports, reports or the log', !str_contains($seen, 'AWOL'));
$reply = $boss->send($left, ['action' => 'change', 'id' => $nora, 'was' => $stampOf($nora), 'reason' => 'Resigned', 'left_on' => $day('-364 days')] + $boss->hidden($accounts, 'create'));
check('the reason and day can be corrected', $person('Nora Velasco', 'left_reason') === 'Resigned');
$remove = fn(int $id, array $more = []) => $boss->send($left, $more + ['action' => 'remove', 'id' => $id, 'was' => $stampOf($id)] + $boss->hidden($accounts, 'create'));
check('a name cannot be removed before one year', str_contains($remove($nora), 'can be removed from') && $person('Nora Velasco', 'id') === $nora);
$db->exec("UPDATE employees SET left_on='".$day('-1 year -1 day')."' WHERE id=$nora");
check('nor while they still have an asset', str_contains($remove($nora), 'still has 1 asset') && $person('Nora Velasco', 'id') === $nora);
$boss->send($left, ['action' => 'back', 'id' => $nora, 'was' => $stampOf($nora)] + $boss->hidden($accounts, 'create'));
check('a mistake can be undone', $person('Nora Velasco', 'left_on') === null && $person('Nora Velasco', 'left_reason') === null && $person('Nora Velasco', 'is_active') === 1);
check('and somebody who did not leave cannot be removed', str_contains($remove($nora), 'Only people who left') && $person('Nora Velasco', 'id') === $nora);

// Two people with one name, a rename, and names in notes.
$lists('employees', $manager, ['action' => 'rename', 'id' => $nora, 'name' => 'Nora Velasco', 'code' => 'N1']);
$lists('employees', $manager, ['name' => 'Nora Velasco', 'code' => 'N2']);
act($helper, 'assets', $phone, 'Return', ['detail' => 'Nora Velasco gave it back']);
act($helper, 'assets', $phone, 'Assignment', ['employee' => 'Nora Velasco (N2)']);
act($helper, 'assets', $phone, 'Return');
act($helper, 'assets', $phone, 'Assignment', ['employee' => 'Nora Velasco (N1)']);
$helper->send("index.php?page=assets&edit=$phone", ['asset_id' => 'W1', 'name' => 'Work phone', 'status' => 'In use', 'employee' => 'Nora Velasco (N2)', 'site' => 'North', 'notes' => 'Ask Nora Velasco for the PIN. Not for Nora Velascote.'] + $helper->hidden("index.php?page=assets&edit=$phone"));
$history = fn(int $asset): string => implode("\n", $db->query("SELECT detail FROM events WHERE asset_id=$asset ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$leave($boss, ['id' => $nora, 'reason' => 'Terminated', 'left_on' => $day('-2 years')]);
$others = $db->query("SELECT id,asset_id,event_type,employee_id,site_id,asset_status,account_id,actor_name,created_at FROM events ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
// The notes are shown first. Tick the one in history, and leave the one on the record.
$ticks = function (string $page): array { preg_match_all('~name="notes\[\]" value="([^"]+)".*?</label>~s', $page, $m); return array_combine($m[1], array_map(fn($x) => html_entity_decode(strip_tags($x)), $m[0])); };
$review = $remove($nora);
$found = $ticks($review);
check('notes with a shared name are shown before anything is removed', count($found) === 2 && str_contains(implode($found), 'gave it back') && $person('Nora Velasco', 'id') !== null && value("SELECT full_name FROM employees WHERE id=$nora") === 'Nora Velasco');
check('names chosen from the list are not among them', !str_contains(implode($found), '(N2)'));
preg_match('~name="after" value="([^"]+)"~', $review, $m);
$reply = $remove($nora, ['after' => $m[1], 'notes' => [array_key_last($found)]]);
$text = $history($phone);
check('only the ticked note is changed', str_contains($text, 'Removed person gave it back') && str_contains(field('assets', $phone, 'notes'), 'Ask Nora Velasco'));
check('the name is removed from the list', str_contains($reply, 'The name was removed') && value("SELECT CONCAT_WS('|',full_name,COALESCE(employee_code,'-'),COALESCE(left_reason,'-'),is_active) FROM employees WHERE id=$nora") === 'Removed person|-|-|0');
check('and from the history of what they had', !str_contains($text, 'N1') && str_contains($text, '(empty) → Removed person') && str_contains($text, 'Employee: Removed person → Nora Velasco (N2); Site: Main → North'));
check('the other person with that name is not touched', str_contains($text, 'Employee: (empty) → Nora Velasco (N2)') && str_contains($text, 'Employee: Nora Velasco (N2) → (empty)') && field('assets', $phone, 'employee') === 'Nora Velasco (N2)');
check('nothing else in history changed', $others === $db->query("SELECT id,asset_id,event_type,employee_id,site_id,asset_status,account_id,actor_name,created_at FROM events ORDER BY id")->fetchAll(PDO::FETCH_ASSOC));
check('they are gone from Lists and from this page', !preg_match('~<strong>Removed person</strong>~', $boss->send('settings.php?tab=lists&list=employees').$boss->send($left)));
check('removing them again is refused', str_contains($remove($nora), 'not found'));
$tablet = add($helper, 'assets', ['asset_id' => 'W2', 'name' => 'Tablet', 'status' => 'In use', 'employee' => 'Paolo Reyes Lim']);
act($helper, 'assets', $tablet, 'Return', ['detail' => 'paolo reyes lim left it at the desk']);
$suite = add($helper, 'licenses', ['name' => 'Suite', 'provider' => 'Type Co', 'assignments' => 'Paolo Reyes Lim, Nora']);
$stale = $helper->hidden("index.php?page=licenses&edit=$suite");
$paolo = (int)$person('Paolo Reyes Lim', 'id');
$leave($boss, ['id' => $paolo, 'left_on' => $day('-1 year')]);
$remove($paolo);
check('exactly one year is enough, and notes and license seats are cleaned too', field('licenses', $suite, 'assignments') === 'Removed person, Nora' && str_contains($history($tablet), 'Removed person left it at the desk') && !preg_match('/paolo/i', $history($tablet)));
check('an edit form opened before that cannot bring the name back', str_contains($helper->send("index.php?page=licenses&edit=$suite", ['name' => 'Suite', 'provider' => 'Type Co', 'assignments' => 'Paolo Reyes Lim'] + $stale), 'changed after you opened it') && field('licenses', $suite, 'assignments') === 'Removed person, Nora');
$refusedByDatabase = function (string $sql) use ($db): bool { try { $db->exec($sql); return false; } catch (PDOException) { return true; } };
check('history is still locked', $refusedByDatabase("UPDATE events SET detail='Removed person' LIMIT 1") && $refusedByDatabase('DELETE FROM events LIMIT 1'));
$db->exec('SET @ims_remove_person=1');
check('even for a removal, only a name can change', $refusedByDatabase("UPDATE events SET detail='x' LIMIT 1") && $refusedByDatabase("UPDATE events SET actor_name='x' LIMIT 1") && $refusedByDatabase('UPDATE events SET created_at=NOW() - INTERVAL 1 DAY LIMIT 1'));
$db->exec('SET @ims_remove_person=NULL');

// A name of one word, a nickname, a supply name, and an entry from the old version, which does not say who had it.
$pad = add($helper, 'assets', ['asset_id' => 'W4', 'name' => 'Pad', 'status' => 'In use', 'employee' => 'Jolina', 'notes' => 'Jolina has the case']);
act($helper, 'assets', $pad, 'Return', ['detail' => 'Joly gave it back']);
$badge = add($helper, 'supplies', ['sku' => 'W5', 'name' => 'Badge for Jolina', 'location' => 'Main', 'quantity' => '1']);
$oldForm = $helper->hidden("index.php?page=supplies&edit=$badge");
$import = add($helper, 'assets', ['asset_id' => 'W6', 'name' => 'Old pad']);
$db->exec("INSERT INTO events(asset_id,event_type,detail,actor_name) VALUES($import,'Assignment','Given (Employee: (empty) → Jolina; Status: In storage → In use)','Old')");
$jolina = (int)$person('Jolina', 'id');
$leave($boss, ['id' => $jolina, 'left_on' => $day('-2 years')]);
$review = $remove($jolina, ['spellings' => 'Joly']);
$found = $ticks($review);
check('a name of one word, a nickname, a supply name and old entries are all found', count($found) === 4 && preg_match('/Joly gave.*/s', implode($found)) && str_contains(implode($found), 'Badge for Jolina') && str_contains(implode($found), 'Old pad'));
preg_match('~name="after" value="([^"]+)"~', $review, $m);
$remove($jolina, ['spellings' => 'Joly', 'after' => $m[1], 'notes' => array_keys($found)]);
check('and replaced when ticked, so nothing is edited by hand', !preg_match('/jol/i', $history($pad).$history($import).field('assets', $pad, 'notes').field('supplies', $badge, 'name')) && value("SELECT full_name FROM employees WHERE id=$jolina") === 'Removed person');
check('an old form cannot bring the supply name back', str_contains($helper->send("index.php?page=supplies&edit=$badge", ['sku' => 'W5', 'name' => 'Badge for Jolina', 'location' => 'Main'] + $oldForm), 'changed after you opened it') && field('supplies', $badge, 'name') === 'Badge for Removed person');

// More notes than fit in one step.
$many = add($helper, 'assets', ['asset_id' => 'W7', 'name' => 'Busy', 'status' => 'In use', 'employee' => 'Zed']);
act($helper, 'assets', $many, 'Return');
$db->exec("INSERT INTO events(asset_id,event_type,detail,actor_name) VALUES " . implode(',', array_map(fn($n) => "($many,'Record','Zed $n','x')", range(1, NOTES_SHOWN + 1))));
$zed = (int)$person('Zed', 'id');
$leave($boss, ['id' => $zed, 'left_on' => $day('-2 years')]);
$steps = 0;
for ($more = [], $review = $remove($zed); $steps < 5 && ($found = $ticks($review)); $steps++) { preg_match('~name="after" value="([^"]+)"~', $review, $m); $review = $remove($zed, ['after' => $m[1], 'notes' => array_keys($found)]); }
check('a long list of notes is shown in steps, and all are changed', $steps === 2 && !preg_match('/\bZed\b/', $history($many)));

// Pages that are out of date.
$lists('employees', $manager, ['name' => 'Dana Uy']);
$dana = (int)$person('Dana Uy', 'id');
$leave($boss, ['id' => $dana, 'left_on' => $day('-2 years')]);
$old = $stampOf($dana);
$boss->send($left, ['action' => 'change', 'id' => $dana, 'was' => $old, 'reason' => 'Terminated', 'left_on' => $day('-3 years')] + $boss->hidden($accounts, 'create'));
$boss->send($left, ['action' => 'change', 'id' => $dana, 'was' => $old, 'reason' => 'AWOL', 'left_on' => $day('-2 years')] + $boss->hidden($accounts, 'create'));
check('an old page cannot overwrite newer leaving details', $person('Dana Uy', 'left_reason') === 'Terminated');
$old = $stampOf($dana);
$lists('employees', $manager, ['action' => 'rename', 'id' => $dana, 'name' => 'Dana Uy Go']);
check('nor remove or undo after a rename', str_contains($remove($dana, ['was' => $old]), 'changed after you opened') && $person('Dana Uy Go', 'id') === $dana && str_contains($boss->send($left, ['action' => 'back', 'id' => $dana, 'was' => $old] + $boss->hidden($accounts, 'create')), 'changed after you opened') && $person('Dana Uy Go', 'left_on') !== null);
check('the form says who can help with someone who left', str_contains($helper->send('index.php?page=assets&new=1', ['asset_id' => 'W8', 'name' => 'Z', 'employee' => 'Dana Uy Go', 'status' => 'In use'] + $helper->hidden('index.php?page=assets&new=1')), 'ask a super administrator'));
$lists('employees', $manager, ['action' => 'hide', 'id' => $dana]);
$boss->send($left, ['action' => 'back', 'id' => $dana, 'was' => $stampOf($dana)] + $boss->hidden($accounts, 'create'));
check('undo keeps a name hidden if it was hidden', $person('Dana Uy Go', 'left_on') === null && $person('Dana Uy Go', 'is_active') === 0);

// A misspelling that was merged goes too, with or without assets, and a different hidden person stays.
$mon = add($helper, 'assets', ['asset_id' => 'W9', 'name' => 'Monitor', 'status' => 'In use', 'employee' => 'Ella Tann']);
foreach (['Ella Tan', 'Elia Tan', 'Hidden Person'] as $name) $lists('employees', $manager, ['name' => $name]);
[$ella, $tann, $elia, $hidden] = array_map(fn($name) => (int)$person($name, 'id'), ['Ella Tan', 'Ella Tann', 'Elia Tan', 'Hidden Person']);
$lists('employees', $manager, ['action' => 'hide', 'id' => $hidden]);
foreach ([$tann, $elia] as $from) $lists('employees', $manager, ['action' => 'merge', 'id' => $from, 'into' => $ella]);
act($helper, 'assets', $mon, 'Return');
$leave($boss, ['id' => $ella, 'left_on' => $day('-2 years')]);
check('merged names are listed before removal', (bool)preg_match('~data-dialog="remove-dialog" data-id="'.$ella.'" data-name="Ella Tan[^"]*Elia Tan[^"]*"~', $boss->send($left)) && str_contains($boss->send($left), 'Ella Tann'));
$remove($ella);
check('and removed with the person', value("SELECT COUNT(*) FROM employees WHERE id IN ($ella,$tann,$elia) AND full_name='Removed person' AND removed_at IS NOT NULL") === 3 && !preg_match('/Tan/', $history($mon)) && $person('Hidden Person', 'id') === $hidden);

$fineId = $idOfAccount('finefine');
$fine = new Browser;
$fine->login('finefine', 'my password is green tea');
$cable = add($fine, 'assets', ['asset_id' => 'W3', 'name' => 'Cable', 'notes' => 'Checked by Fine Reyes']);
act($fine, 'assets', $cable, 'Audit', ['detail' => 'Fine Reyes counted it']);
$clear = fn(int $id, array $more = []) => $boss->send($accounts, $more + ['action' => 'remove', 'id' => $id, 'was' => $nameOf('finefine')] + $boss->hidden($accounts, 'create'));
check('an active account cannot be removed', str_contains($clear($fineId), 'Deactivate the account first'));
$boss->send($accounts, ['action' => 'deactivate', 'id' => $fineId] + $boss->hidden($accounts, 'create'));
check('nor one deactivated today', str_contains($clear($fineId), 'can be removed from') && !str_contains($boss->send($accounts), 'Remove name: '));
$db->exec("UPDATE accounts SET disabled_at=UTC_TIMESTAMP() - INTERVAL 367 DAY WHERE id=$fineId");
check('the button appears after a year', str_contains($boss->send($accounts), 'Remove name: Fine Reyes'));
check('an old page cannot remove a renamed account', str_contains($clear($fineId, ['was' => 'Fine']), 'changed after you opened') && $nameOf('finefine') === 'Fine Reyes');
$clear($fineId);
check('its name is removed from notes too', field('assets', $cable, 'notes') === 'Checked by Removed person' && str_contains($history($cable), 'Removed person counted it'));
check('then the name is gone from the account and history', value("SELECT CONCAT(display_name,is_active) FROM accounts WHERE id=$fineId") === 'Removed person0' && value("SELECT COUNT(*) FROM events WHERE account_id=$fineId AND actor_name<>'Removed person'") === 0 && value("SELECT COUNT(*) FROM events WHERE account_id=$fineId") > 0 && !str_contains($boss->send($accounts), 'finefine'));
check('and it cannot be activated again', str_contains($boss->send($accounts, ['action' => 'activate', 'id' => $fineId] + $boss->hidden($accounts, 'create')), 'Account not found'));

$visitor = new Browser;
$notice = $visitor->send('privacy.php');
check('anyone can read the privacy notice', $visitor->status === 200 && str_contains($notice, 'Data Privacy Act') && str_contains($notice, 'Failed sign-ins') && str_contains($notice, 'Error log') && str_contains($notice, 'Ask the super administrator') && str_contains($visitor->send($login), 'privacy.php') && str_contains($helper->send('settings.php'), 'privacy.php'));
file_put_contents("$copy/config.php", str_replace(');', "'privacy_contact' => 'Office <b>',);", $config = file_get_contents("$copy/config.php")));
check('it shows the contact from config.php', str_contains($visitor->send('privacy.php'), 'Contact Office &lt;b&gt;.'));
file_put_contents("$copy/config.php", $config);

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
$zero = add($boss, 'assets', ['asset_id' => 'ZERO', 'name' => 'In room zero', 'status' => 'In storage', 'site' => 'Zero site', 'room' => '0']);
$zeroRoom = 'index.php?tab=locations&site=Zero+site&room=0';
$boss->send($zeroRoom, $boss->hidden($zeroRoom, 'bulk'));
check('a room called 0 can be opened and audited', str_contains($boss->send($zeroRoom), 'In room zero') && value("SELECT COUNT(*) FROM events WHERE asset_id=$zero AND event_type='Audit'") === 1);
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
// A host that does not allow triggers still gets every table.
$db->exec("CREATE DATABASE ims_plain CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$db->exec("CREATE USER 'plain'@'%' IDENTIFIED BY 'plain'");
$db->exec("GRANT SELECT,INSERT,UPDATE,DELETE,CREATE,ALTER,INDEX,DROP,REFERENCES ON ims_plain.* TO 'plain'@'%'");
file_put_contents("$copy/config.php", '<?php return '.var_export(['host' => '127.0.0.1', 'port' => $mysqlPort, 'database' => 'ims_plain', 'username' => 'plain', 'password' => 'plain'], true).';');
$reply = command($copy, 'database/migrate.php');
check('without triggers the later updates still run', str_contains($reply, '002_protect_logs.sql failed') && str_contains($reply, 'Done: 003'));
$triggers = fn($name) => value("SELECT COUNT(*) FROM information_schema.triggers WHERE trigger_schema='$name'");
// The live server has an everyday user that cannot change tables, and a second one for setup and restores.
foreach (['ims_live', 'ims_live2'] as $name) {
    $db->exec("CREATE DATABASE $name CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    foreach (['daily' => 'SELECT,INSERT,UPDATE,DELETE,TRIGGER', 'updater' => 'ALL'] as $who => $rights) $db->exec("GRANT $rights ON $name.* TO '$who'@'%' IDENTIFIED BY '$who'");
}
$live = fn(string $name) => file_put_contents("$copy/config.php", '<?php return '.var_export(['host' => '127.0.0.1', 'port' => $mysqlPort, 'database' => $name, 'username' => 'daily', 'password' => 'daily', 'update_username' => 'updater', 'update_password' => 'updater'], true).';');
$live('ims_live');
check('setup uses the second user', str_contains(command($copy, 'database/migrate.php'), 'Done: 004'));
$createAdmin("Live Boss\nliveboss\n$password\n");
$daily = new Browser;
$daily->login('liveboss', $password);
$item = add($daily, 'assets', ['asset_id' => 'L1', 'name' => 'Laptop', 'status' => 'In use', 'employee' => 'Ann Bee']);
act($daily, 'assets', $item, 'Return', ['detail' => 'Ann Bee gave it back']);
$db->exec("UPDATE ims_live.employees SET left_on='2020-01-01',left_reason='AWOL'");
$db->exec('USE ims_live');
$annStamp = peopleWhoLeft($db)[0]['stamp'];
$db->exec('USE ims_test');
$daily->send($left, ['action' => 'remove', 'id' => 1, 'was' => $annStamp] + $daily->hidden($accounts, 'create'));
check('the everyday user can add, change and remove a name', value("SELECT GROUP_CONCAT(detail SEPARATOR ' ') FROM ims_live.events WHERE detail LIKE '%Removed person gave it back%'") !== null && value('SELECT full_name FROM ims_live.employees') === 'Removed person');
$everyday = new PDO("mysql:host=127.0.0.1;port=$mysqlPort;dbname=ims_live", 'daily', 'daily', [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$blocked = function (string $sql) use ($everyday): bool { try { $everyday->exec($sql); return false; } catch (PDOException) { return true; } };
check('but not delete or change a table', $blocked('DROP TABLE events') && $blocked('ALTER TABLE assets ADD x INT') && $blocked('TRUNCATE audit_log'));
$saved = trim(substr(command($copy, 'backend/backup.php'), 6));
$live('ims_live2');
check('its backup is complete and can be restored', str_contains(command($copy, "backend/backup.php --restore $copy/backups/$saved"), 'Restored') && $triggers('ims_live2') === 4 && value('SELECT COUNT(*) FROM ims_live2.events') === value('SELECT COUNT(*) FROM ims_live.events'));
// An update that stops halfway, and is tried again.
file_put_contents("$copy/database/migrations/005_broken.sql", "CREATE TABLE half_done(id INT);\nSELECT broken FROM nowhere;\n");
command($copy, 'database/migrate.php');
command($copy, 'database/migrate.php');
$before = glob("$copy/backups/before-update-*.sql");
$inside = array_map(fn($file) => str_contains(file_get_contents($file), 'half_done'), $before);
check('trying a failed update again keeps the backup from before it', $inside === [false, true]);
unlink("$copy/database/migrations/005_broken.sql");
$db->exec('DROP TABLE ims_live2.half_done');
touch("$copy/backups/before-update-2020-01-01-000000-000.sql");
command($copy, 'backend/backup.php');
check('copies from before an update are deleted after 14 days', glob("$copy/backups/before-update-*.sql") === $before);
$db->exec("INSERT INTO ims_live2.events(asset_id,event_type,detail,actor_name,asset_status) SELECT (SELECT MIN(id) FROM ims_live2.assets),'Transfer',CONCAT('Moved to shelf ',seq),'Live Boss (liveboss)','In storage' FROM seq_1_to_200000");
$report = $daily->send('backend/report.php?start='.gmdate('Y-m-d', time() - 86400).'&end='.gmdate('Y-m-d', time() + 86400));
check('200,000 history entries can be exported', $daily->status === 200 && substr_count($report, 'Moved to shelf') === 200000 && !str_contains($report, 'Something went wrong'));
unset($report);
$live('ims_nothing');
$down = new Browser;
$down->send($login);
check('the sign-in page fails when the database is down, so an uptime check sees it', $down->status === 500);
useDatabase($copy, 'ims_test');
$tables = $db->query('SHOW TABLES')->fetchAll(PDO::FETCH_COLUMN);
$different = array_filter($tables, function ($table) use ($db) {
    [$was, $now] = array_map(fn($name) => $db->query("SELECT * FROM $name.$table ORDER BY 1")->fetchAll(PDO::FETCH_ASSOC), ['ims_test', 'ims_restored']);
    return $was !== $now;
});
check('every restored row is identical '.implode(', ', $different), count($tables) === 14 && !$different);
check('and the logs are still protected', $triggers('ims_restored') === 4 && $triggers('ims_test') === 4);

preg_match_all('/PHP (?:Warning|Deprecated|Notice).*/', (string)@file_get_contents("$copy/logs/app.log"), $m);
check('no PHP warnings were logged', !$m[0]);
foreach (array_unique(preg_replace('/^.*?PHP/', 'PHP', $m[0])) as $line) echo "      $line".PHP_EOL;

echo PHP_EOL.($failed ? "$failed failed" : 'All passed').PHP_EOL;
exit($failed ? 1 : 0);
