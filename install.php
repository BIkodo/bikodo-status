<?php
/* First start: checks the server, creates the tables, the administrator and config.php. Does nothing once config.php exists. */
declare(strict_types=1);
namespace BikodoStatus;
require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';
if (App::installed()) { header('Location: index.php'); exit; }
App::headers(); App::session();
$need = [];
foreach (['pdo_mysql', 'curl', 'mbstring', 'openssl'] as $x) { if (!extension_loaded($x)) { $need[] = "The PHP extension $x is missing."; } }
if (!is_writable(__DIR__)) { $need[] = 'The folder ' . __DIR__ . ' is not writable, so config.php cannot be created.'; }
$v = ['host' => 'localhost', 'port' => '3306', 'dbname' => '', 'user' => '', 'pass' => '', 'prefix' => 'status_', 'name' => 'Service status', 'timezone' => 'UTC', 'email' => '', 'password' => ''];
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST' && !$need) {
    App::checkCsrf();
    foreach ($v as $k => $x) { $v[$k] = is_string($_POST[$k] ?? null) ? ($k === 'pass' || $k === 'password' ? $_POST[$k] : trim($_POST[$k])) : $x; }
    $db = ['host' => $v['host'], 'port' => (int) $v['port'], 'name' => $v['dbname'], 'user' => $v['user'], 'pass' => $v['pass'], 'prefix' => $v['prefix']];
    if (!preg_match('/^[a-z0-9_]{0,20}$/i', $v['prefix'])) { $error = 'The table prefix may contain only letters, digits and "_".'; }
    elseif (preg_match('/[;\s]/', $v['host'] . $v['dbname'])) { $error = 'The database server or name contains a character that is not allowed.'; }
    elseif (!filter_var($v['email'], FILTER_VALIDATE_EMAIL)) { $error = 'Enter a valid email address.'; }
    elseif (strlen($v['password']) < 10) { $error = 'The password needs at least 10 characters.'; }
    elseif (!in_array($v['timezone'], \DateTimeZone::listIdentifiers(), true)) { $error = 'Unknown time zone.'; }
    else {
        try {
            $pdo = App::connect($db);
            $sql = fn (string $q) => preg_replace('/\{(\w+)\}/', '`' . $db['prefix'] . '$1`', $q);
            if ($pdo->query('SHOW TABLES LIKE ' . $pdo->quote(addcslashes($db['prefix'], '_%') . 'monitors'))->fetch()) { throw new \RuntimeException('This database already contains BIKODO Status with this prefix. Choose another prefix.'); }
            foreach (App::schema() as $q) { $pdo->exec($sql($q) . ' DEFAULT CHARSET=utf8mb4'); }
            $st = $pdo->prepare($sql('INSERT INTO {settings} (k, v) VALUES (?, ?)'));
            $url = (App::secure() ? 'https://' : 'http://') . preg_replace('/[^\w.:\-\[\]]/', '', $_SERVER['HTTP_HOST'] ?? 'localhost') . rtrim(dirname($_SERVER['SCRIPT_NAME']), '/\\') . '/';
            foreach (['name' => $v['name'], 'timezone' => $v['timezone'], 'admin_email' => $v['email'], 'admin_pass' => password_hash($v['password'], PASSWORD_DEFAULT), 'admin_ver' => '1',
                'alert_email' => $v['email'], 'cron_key' => bin2hex(random_bytes(16)), 'url' => $url] as $k => $x) { $st->execute([$k, $x]); }
            $file = "<?php\nreturn " . var_export(['db' => $db], true) . ";\n";
            if (file_put_contents(__DIR__ . '/config.php', $file, LOCK_EX) !== strlen($file)) { throw new \RuntimeException('config.php could not be written.'); }
            @chmod(__DIR__ . '/config.php', 0600);
            session_regenerate_id(true); $_SESSION['admin'] = 1;
            header('Location: admin.php?p=settings&installed=1'); exit;
        } catch (\PDOException $e) { $error = 'Database: ' . $e->getMessage(); }
        catch (\RuntimeException $e) { $error = $e->getMessage(); }
    }
}
page_top('Install BIKODO Status', 'login'); ?>
<main class="wrap narrow"><h1>Install BIKODO Status</h1>
<?php foreach ($need as $n): ?><p class="alert bad" role="alert"><?= e($n) ?></p><?php endforeach; if ($error): ?><p class="alert bad" role="alert"><?= e($error) ?></p><?php endif; ?>
<form method="post" class="card"><?= App::csrf() ?>
<h2>Database (MySQL or MariaDB)</h2>
<div class="two"><label>Server<input name="host" required value="<?= e($v['host']) ?>"></label><label>Port<input name="port" type="number" required value="<?= e($v['port']) ?>"></label></div>
<label>Database<input name="dbname" required value="<?= e($v['dbname']) ?>"></label>
<div class="two"><label>User<input name="user" required autocomplete="off" value="<?= e($v['user']) ?>"></label><label>Password<input name="pass" type="password" autocomplete="off"></label></div>
<label>Table prefix<input name="prefix" value="<?= e($v['prefix']) ?>"></label>
<h2>Status page</h2>
<label>Name<input name="name" required maxlength="80" value="<?= e($v['name']) ?>"></label>
<label>Time zone<select name="timezone"><?php foreach (\DateTimeZone::listIdentifiers() as $z): ?><option<?= $z === $v['timezone'] ? ' selected' : '' ?>><?= $z ?></option><?php endforeach; ?></select></label>
<h2>Administrator</h2>
<label>Email<input name="email" type="email" required value="<?= e($v['email']) ?>"></label>
<label>Password<input name="password" type="password" required minlength="10" autocomplete="new-password"><small>At least 10 characters</small></label>
<button<?= $need ? ' disabled' : '' ?>>Install</button></form></main>
<?php page_end();
