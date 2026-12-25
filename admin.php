<?php
/* Administration: monitors, incidents, settings. */
declare(strict_types=1);
namespace BikodoStatus;
require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';
if (!App::installed()) { header('Location: install.php'); exit; }
App::headers(); header('Cache-Control: no-store'); App::session();
$post = $_SERVER['REQUEST_METHOD'] === 'POST';
if ($post) { App::checkCsrf(); }
$p = (string) ($_GET['p'] ?? 'monitors');
$in = fn (string $k): string => is_string($_POST[$k] ?? null) ? trim($_POST[$k]) : '';
$go = function (string $to, string $flash = ''): never { if ($flash) { $_SESSION['flash'] = $flash; } header("Location: admin.php?p=$to"); exit; };
$error = '';

if ($p === 'logout' && $post) { $_SESSION = []; session_destroy(); header('Location: index.php'); exit; }

/* ---------- sign in: 5 wrong passwords per address in 15 minutes ---------- */
if ((int) ($_SESSION['admin'] ?? 0) !== (int) App::get('admin_ver')) {
    if ($post) {
        $ip = $_SERVER['REMOTE_ADDR'] ?? '';
        $tries = (int) App::row('SELECT COUNT(*) AS n FROM {attempts} WHERE ip = ? AND at > ?', [$ip, time() - 900])['n'];
        $email = $in('email'); $pass = is_string($_POST['password'] ?? null) ? $_POST['password'] : '';
        if ($tries >= 5) { http_response_code(429); $error = 'Too many attempts. Try again in 15 minutes.'; }
        elseif (password_verify($pass, App::get('admin_pass')) && strcasecmp($email, App::get('admin_email')) === 0) {
            App::q('DELETE FROM {attempts} WHERE ip = ?', [$ip]);
            session_regenerate_id(true); $_SESSION['admin'] = (int) App::get('admin_ver'); $go('monitors');
        } else { App::q('INSERT INTO {attempts} (ip, at) VALUES (?, ?)', [$ip, time()]); $error = 'Wrong email or password.'; }
    }
    page_top('Sign in', 'login'); ?>
<main class="wrap narrow"><h1>Sign in</h1><?php if ($error): ?><p class="alert bad" role="alert"><?= e($error) ?></p><?php endif; ?>
<form method="post" class="card"><?= App::csrf() ?><label>Email<input name="email" type="email" required autocomplete="username"></label><label>Password<input name="password" type="password" required autocomplete="current-password"></label><button>Sign in</button></form>
<p><a href="index.php">Status page</a></p></main>
<?php page_end(); exit;
}

$flash = $_SESSION['flash'] ?? ''; unset($_SESSION['flash']);
$start = function (string $title, string $nav) use ($flash, &$error): void {
    page_top($title, $nav); echo '<main class="wrap"><h1>' . e($title) . '</h1>';
    if ($flash) { echo '<p class="alert ok" role="status">' . e($flash) . '</p>'; }
    if ($error) { echo '<p class="alert bad" role="alert">' . e($error) . '</p>'; }
};
$stop = function (): never { echo '</main>'; page_end(); exit; };
$check = fn (string $name, bool $on, string $text) => '<label class="check"><input type="checkbox" name="' . $name . '" value="1"' . ($on ? ' checked' : '') . '> ' . $text . '</label>';

/* ---------- one monitor ---------- */
if ($p === 'monitor') {
    $id = (int) ($_GET['id'] ?? 0);
    $m = $id ? App::row('SELECT * FROM {monitors} WHERE id = ?', [$id]) : ['name' => '', 'grp' => '', 'type' => 'http', 'target' => '', 'expect' => '200-399', 'keyword' => '', 'timeout' => 10, 'every' => 1, 'fail_after' => 2, 'is_public' => 1, 'paused' => 0, 'pos' => 0];
    if (!$m) { $go('monitors', 'This monitor does not exist any more.'); }
    if ($post && $in('do') === 'delete' && $id) {
        if ($in('sure') !== '1') { $error = 'Tick the box to delete the monitor.'; }
        else {
            App::q('DELETE FROM {notes} WHERE incident_id IN (SELECT id FROM {incidents} WHERE monitor_id = ?)', [$id]);
            foreach (['checks', 'days', 'incidents'] as $t) { App::q("DELETE FROM {{$t}} WHERE monitor_id = ?", [$id]); }
            App::q('DELETE FROM {monitors} WHERE id = ?', [$id]);
            $go('monitors', 'The monitor is deleted.');
        }
    } elseif ($post) {
        $old = $m;
        foreach (['name', 'grp', 'type', 'target', 'expect', 'keyword'] as $k) { $m[$k] = $in($k); }
        foreach (['timeout' => [1, 30], 'every' => [1, 1440], 'fail_after' => [1, 20], 'pos' => [0, 9999]] as $k => [$min, $max]) { $m[$k] = max($min, min($max, (int) $in($k))); }
        $m['is_public'] = (int) ($in('is_public') === '1'); $m['paused'] = (int) ($in('paused') === '1');
        if ($m['name'] === '' || mb_strlen($m['name']) > 120 || mb_strlen($m['grp']) > 80) { $error = 'Enter a name (up to 120 characters, the group up to 80).'; }
        elseif (!in_array($m['type'], ['http', 'tcp'], true)) { $error = 'Unknown type.'; }
        elseif ($m['type'] === 'http' && (!filter_var($m['target'], FILTER_VALIDATE_URL) || !preg_match('#^https?://#i', $m['target']) || strlen($m['target']) > 500)) { $error = 'Enter a full address that starts with https:// or http://.'; }
        elseif ($m['type'] === 'tcp' && (!preg_match('/^(\[[0-9a-f:]+\]|[\w.\-]+):(\d{1,5})$/i', $m['target'], $x) || $x[2] < 1 || $x[2] > 65535)) { $error = 'Enter the server and the port, for example mail.example.com:465.'; }
        elseif (!preg_match('/^\d{3}(-\d{3})?(\s*,\s*\d{3}(-\d{3})?)*$/', $m['expect']) || strlen($m['expect']) > 40) { $error = 'Good status codes look like 200-399 or 200,401.'; }
        elseif (mb_strlen($m['keyword']) > 200) { $error = 'The text is too long.'; }
        else {
            $cols = ['name', 'grp', 'type', 'target', 'expect', 'keyword', 'timeout', 'every', 'fail_after', 'is_public', 'paused', 'pos'];
            $vals = array_map(fn ($c) => $m[$c], $cols);
            if ($id) {
                App::q('UPDATE {monitors} SET ' . implode(' = ?, ', $cols) . ' = ? WHERE id = ?', [...$vals, $id]);
                /* another address, or paused while down: the open incident is over and the state starts anew */
                if ($old['target'] !== $m['target'] || $old['type'] !== $m['type'] || ($m['paused'] && !$old['paused'])) {
                    App::q('UPDATE {incidents} SET ended = ? WHERE monitor_id = ? AND ended IS NULL', [time(), $id]);
                    App::q("UPDATE {monitors} SET state = 'new', fails = 0, checked_at = 0, changed_at = 0, last_error = '', ssl_until = 0, ssl_warned = 0 WHERE id = ?", [$id]);
                }
                App::q('UPDATE {incidents} SET is_public = ? WHERE monitor_id = ?', [$m['is_public'], $id]);
            } else { App::q('INSERT INTO {monitors} (' . implode(', ', $cols) . ') VALUES (?' . str_repeat(', ?', count($cols) - 1) . ')', $vals); }
            $go('monitors', 'Saved. The next check runs with the cron job.');
        }
    }
    $start($id ? 'Edit monitor' : 'New monitor', 'monitors'); ?>
<form method="post" class="card"><?= App::csrf() ?>
<label>Name<input name="name" required maxlength="120" value="<?= e($m['name']) ?>"></label>
<label>Type<select name="type"><option value="http"<?= $m['type'] === 'http' ? ' selected' : '' ?>>Website or API (HTTP)</option><option value="tcp"<?= $m['type'] === 'tcp' ? ' selected' : '' ?>>Server port (TCP)</option></select></label>
<label>Address<input name="target" required maxlength="500" value="<?= e($m['target']) ?>"><small>https://example.com/health, or mail.example.com:465 for a port</small></label>
<div class="two"><label>Good status codes<input name="expect" required value="<?= e($m['expect']) ?>"><small>Only for websites</small></label><label>Text that must be on the page<input name="keyword" maxlength="200" value="<?= e($m['keyword']) ?>"><small>Optional, upper and lower case matter</small></label></div>
<div class="two"><label>Check every, minutes<input name="every" type="number" min="1" max="1440" value="<?= (int) $m['every'] ?>"></label><label>Time limit, seconds<input name="timeout" type="number" min="1" max="30" value="<?= (int) $m['timeout'] ?>"></label></div>
<div class="two"><label>Failed checks before an alert<input name="fail_after" type="number" min="1" max="20" value="<?= (int) $m['fail_after'] ?>"></label><label>Group<input name="grp" maxlength="80" value="<?= e($m['grp']) ?>"></label></div>
<label>Position in the group<input name="pos" type="number" min="0" max="9999" value="<?= (int) $m['pos'] ?>"></label>
<?= $check('is_public', (bool) $m['is_public'], 'Show on the status page'), $check('paused', (bool) $m['paused'], 'Paused') ?>
<button>Save</button></form>
<?php if ($id): ?><form method="post" class="card danger"><?= App::csrf() ?><input type="hidden" name="do" value="delete"><?= $check('sure', false, 'Delete this monitor with its history and incidents') ?><button class="bad">Delete</button></form><?php endif; $stop();
}

/* ---------- incidents ---------- */
if ($p === 'incident') {
    $id = (int) ($_GET['id'] ?? 0); $i = $id ? App::row('SELECT * FROM {incidents} WHERE id = ?', [$id]) : null;
    if ($id && !$i) { $go('incidents', 'This incident does not exist any more.'); }
    if ($post && $i && $in('do') === 'delete') {
        App::q('DELETE FROM {notes} WHERE incident_id = ?', [$id]); App::q('DELETE FROM {incidents} WHERE id = ?', [$id]); $go('incidents', 'The incident is deleted.');
    } elseif ($post) {
        $title = $in('title'); $body = $in('body');
        if ($title === '' || mb_strlen($title) > 200) { $error = 'Enter a title of up to 200 characters.'; }
        elseif (mb_strlen($body) > 5000) { $error = 'The message is too long.'; }
        else {
            if ($i) { App::q('UPDATE {incidents} SET title = ?, is_public = ?, ended = ? WHERE id = ?', [$title, (int) ($in('is_public') === '1'), $in('ended') === '1' ? ($i['ended'] ?: time()) : null, $id]); }
            else { App::q('INSERT INTO {incidents} (title, kind, is_public, started) VALUES (?, ?, ?, ?)', [$title, 'manual', (int) ($in('is_public') === '1'), time()]); $id = (int) App::db()->lastInsertId(); }
            if ($body !== '') { App::q('INSERT INTO {notes} (incident_id, at, body) VALUES (?, ?, ?)', [$id, time(), $body]); }
            $go('incidents', 'Saved.');
        }
    }
    $start($i ? 'Edit incident' : 'New incident', 'incidents'); ?>
<form method="post" class="card"><?= App::csrf() ?>
<label>Title<input name="title" required maxlength="200" value="<?= e($i['title'] ?? '') ?>"></label>
<label><?= $i ? 'New message' : 'Message' ?><textarea name="body" rows="5" maxlength="5000"></textarea><small>Visitors see it with the time. Earlier messages stay.</small></label>
<?= $check('is_public', (bool) ($i['is_public'] ?? 1), 'Show on the status page') ?><?php if ($i) { echo $check('ended', (bool) $i['ended'], 'Finished'); } ?>
<button>Save</button></form>
<?php if ($i): foreach (App::all('SELECT * FROM {notes} WHERE incident_id = ? ORDER BY at DESC, id DESC', [$id]) as $n): ?><p class="note"><time><?= e(when((int) $n['at'])) ?></time><?= nl2br(e($n['body'])) ?></p><?php endforeach; ?>
<form method="post" class="card danger"><?= App::csrf() ?><input type="hidden" name="do" value="delete"><button class="bad">Delete the incident</button></form><?php endif; $stop();
}
if ($p === 'incidents') {
    $start('Incidents', 'incidents'); ?><p><a class="btn" href="admin.php?p=incident">New incident</a></p>
<?php $all = App::all('SELECT * FROM {incidents} ORDER BY ended IS NULL DESC, started DESC LIMIT 200'); if (!$all): ?><p class="muted">No incidents yet.</p><?php endif; foreach ($all as $i): ?>
<article class="incident <?= $i['ended'] ? 'done' : 'open' ?>"><h3><a href="admin.php?p=incident&amp;id=<?= (int) $i['id'] ?>"><?= e($i['title']) ?></a></h3><p class="muted"><?= e(when((int) $i['started'])) ?><?= $i['ended'] ? ', lasted ' . span($i['ended'] - $i['started']) : ', open' ?><?= $i['is_public'] ? '' : ', hidden' ?></p></article><?php endforeach; $stop();
}

/* ---------- settings ---------- */
if ($p === 'settings') {
    $keys = ['name', 'timezone', 'url', 'alert_email', 'mail_from', 'tg_token', 'tg_chat', 'webhook']; $s = [];
    foreach ($keys as $k) { $s[$k] = App::get($k); }
    if ($post && $in('do') === 'test') {
        $r = Notify::send('test', 'Test from ' . App::get('name'), 'Alerts work.');
        if (!$r) { $error = 'No alert is set up yet.'; } elseif ($bad = array_filter($r)) { $error = implode('; ', array_map(fn ($k, $v) => "$k: $v", array_keys($bad), $bad)); }
        else { $go('settings', 'Sent: ' . implode(', ', array_keys($r)) . '. Check that it arrived.'); }
    } elseif ($post && $in('do') === 'password') {
        $new = is_string($_POST['new'] ?? null) ? $_POST['new'] : '';
        if (!password_verify(is_string($_POST['old'] ?? null) ? $_POST['old'] : '', App::get('admin_pass'))) { $error = 'The current password is wrong.'; }
        elseif (strlen($new) < 10) { $error = 'The new password needs at least 10 characters.'; }
        else {
            App::set('admin_pass', password_hash($new, PASSWORD_DEFAULT)); App::set('admin_ver', (string) ((int) App::get('admin_ver') + 1)); // signs out every other browser
            session_regenerate_id(true); $_SESSION['admin'] = (int) App::get('admin_ver'); $go('settings', 'The password is changed.');
        }
    } elseif ($post) {
        foreach ($keys as $k) { $s[$k] = $in($k); }
        if ($s['tg_token'] === '' && $in('tg_off') !== '1') { $s['tg_token'] = App::get('tg_token'); }
        if ($s['name'] === '' || mb_strlen($s['name']) > 80) { $error = 'Enter a name of up to 80 characters.'; }
        elseif (!in_array($s['timezone'], \DateTimeZone::listIdentifiers(), true)) { $error = 'Unknown time zone.'; }
        elseif (array_filter([$s['alert_email'], $s['mail_from']], fn ($a) => $a !== '' && !filter_var($a, FILTER_VALIDATE_EMAIL))) { $error = 'Enter valid email addresses.'; }
        elseif ($s['tg_token'] !== '' && !preg_match('/^\d+:[\w-]{20,}$/', $s['tg_token'])) { $error = 'This is not a Telegram bot token.'; }
        elseif (array_filter([$s['webhook'], $s['url']], fn ($a) => $a !== '' && !preg_match('#^https?://\S+$#i', $a))) { $error = 'Addresses must start with https:// or http://.'; }
        else { foreach ($s as $k => $v) { App::set($k, $v); } $go('settings', 'Saved.'); }
    }
    $start('Settings', 'settings'); if (isset($_GET['installed'])): ?><p class="alert ok">Installed. Set up the cron job below, then add your first monitor.</p><?php endif; ?>
<section class="card"><h2>Cron job</h2><p>Run it every minute:</p><pre>* * * * * php <?= e(__DIR__) ?>/cron.php</pre><p>If your hosting can only open an address, use this one and keep it private:</p><pre><?= e(rtrim(App::get('url'), '/')) ?>/cron.php?key=<?= e(App::get('cron_key')) ?></pre>
<p class="muted">Last run: <?= App::get('last_run') ? e(when((int) App::get('last_run'))) : 'never' ?></p></section>
<form method="post" class="card"><?= App::csrf() ?><h2>Status page</h2>
<label>Name<input name="name" required maxlength="80" value="<?= e($s['name']) ?>"></label>
<label>Address of this page<input name="url" value="<?= e($s['url']) ?>"><small>Used in alerts</small></label>
<label>Time zone<select name="timezone"><?php foreach (\DateTimeZone::listIdentifiers() as $z): ?><option<?= $z === $s['timezone'] ? ' selected' : '' ?>><?= $z ?></option><?php endforeach; ?></select></label>
<h2>Alerts</h2>
<div class="two"><label>Send emails to<input name="alert_email" type="email" value="<?= e($s['alert_email']) ?>"></label><label>Sender address<input name="mail_from" type="email" value="<?= e($s['mail_from']) ?>"><small>An address of your own domain</small></label></div>
<div class="two"><label>Telegram bot token<input name="tg_token" type="password" autocomplete="off" placeholder="<?= App::get('tg_token') !== '' ? 'saved, leave empty to keep it' : '' ?>"></label><label>Telegram chat ID<input name="tg_chat" value="<?= e($s['tg_chat']) ?>"></label></div>
<?php if (App::get('tg_token') !== '') { echo $check('tg_off', false, 'Remove the saved token'); } ?>
<label>Webhook<input name="webhook" value="<?= e($s['webhook']) ?>"><small>Receives a POST request with JSON</small></label>
<button>Save</button></form>
<form method="post" class="card"><?= App::csrf() ?><input type="hidden" name="do" value="test"><p>Send a test through every alert that is set up.</p><button>Send a test</button></form>
<form method="post" class="card"><?= App::csrf() ?><input type="hidden" name="do" value="password"><h2>Password</h2><div class="two"><label>Current<input name="old" type="password" required autocomplete="current-password"></label><label>New<input name="new" type="password" required minlength="10" autocomplete="new-password"></label></div><button>Change</button></form>
<?php $stop();
}

/* ---------- list ---------- */
if ($post && $in('do') === 'check') { $n = Checker::run(true); $go('monitors', $n < 0 ? 'A check is running already.' : "Checked: $n."); }
$start('Monitors', 'monitors'); $all = App::all('SELECT * FROM {monitors} ORDER BY grp, pos, name'); ?>
<div class="actions"><a class="btn" href="admin.php?p=monitor">New monitor</a><?php if ($all): ?><form method="post"><?= App::csrf() ?><input type="hidden" name="do" value="check"><button class="plain">Check all now</button></form><?php endif; ?></div>
<?php if (!$all): ?><p class="muted">Add the first website or server to watch.</p><?php endif; foreach ($all as $m): $st = $m['paused'] ? 'new' : $m['state']; ?>
<section class="monitor"><header><h3><a href="admin.php?p=monitor&amp;id=<?= (int) $m['id'] ?>"><?= e($m['name']) ?></a></h3><span class="tag <?= e($st) ?>"><?= $m['paused'] ? 'Paused' : ['up' => 'Works', 'down' => 'Not available', 'new' => 'No data'][$st] ?></span></header>
<p class="muted"><?= e($m['target']) ?><?= $m['is_public'] ? '' : ' · hidden' ?><?= $m['checked_at'] ? ' · ' . (int) $m['last_ms'] . ' ms · ' . e(when((int) $m['checked_at'])) : '' ?><?= $m['ssl_until'] ? ' · certificate until ' . e(when((int) $m['ssl_until'])) : '' ?></p>
<?php if ($m['last_error'] !== ''): ?><p class="err"><?= e($m['last_error']) ?></p><?php endif; ?></section><?php endforeach; $stop();
