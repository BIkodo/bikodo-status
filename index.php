<?php
/* Public status page.  ?m=ID one monitor · ?format=json · ?badge=ID SVG badge · ?history=1 older incidents */
declare(strict_types=1);
namespace BikodoStatus;
require __DIR__ . '/src/bootstrap.php';
require __DIR__ . '/src/layout.php';
if (!App::installed()) { header('Location: install.php'); exit; }
App::headers();
$now = time();
$monitors = App::all('SELECT * FROM {monitors} WHERE is_public = 1 AND paused = 0 ORDER BY grp, pos, name');
$byId = array_column($monitors, null, 'id');
$down = count(array_filter($monitors, fn ($m) => $m['state'] === 'down'));
$last = (int) App::get('last_run', '0');
$stale = $monitors && $now - $last > 900;           // cron stopped: do not claim that everything works
$known = array_filter($monitors, fn ($m) => $m['state'] !== 'new');

if (isset($_GET['badge'])) {
    $m = $byId[(int) $_GET['badge']] ?? null;
    [$text, $color] = !$m || $stale || $m['state'] === 'new' ? ['unknown', '#6b7280'] : ($m['state'] === 'up' ? ['up', '#15803d'] : ['down', '#b91c1c']);
    header('Content-Type: image/svg+xml'); header('Cache-Control: max-age=60');
    $w = 12 + strlen($text) * 7;
    echo '<svg xmlns="http://www.w3.org/2000/svg" width="' . (52 + $w) . '" height="20" role="img" aria-label="status: ' . $text . '"><rect width="' . (52 + $w) . '" height="20" rx="4" fill="#374151"/><path d="M52 0h' . ($w - 4) . 'a4 4 0 0 1 4 4v12a4 4 0 0 1-4 4H52z" fill="' . $color . '"/><g fill="#fff" font-family="Verdana,sans-serif" font-size="11"><text x="8" y="14">status</text><text x="58" y="14">' . $text . '</text></g></svg>';
    exit;
}

$from = gmdate('Y-m-d', $now - 89 * 86400);
$days = [];
foreach (App::all('SELECT * FROM {days} WHERE day >= ?', [$from]) as $d) { $days[$d['monitor_id']][$d['day']] = $d; }
$uptime = fn (int $id): string => percent((int) array_sum(array_column($days[$id] ?? [], 'good')), (int) array_sum(array_column($days[$id] ?? [], 'total')));

if (($_GET['format'] ?? '') === 'json') {
    header('Content-Type: application/json'); header('Access-Control-Allow-Origin: *');
    echo json_encode([
        'status' => $stale || !$known ? 'unknown' : ($down ? 'down' : 'up'), 'checked_at' => $last,
        'monitors' => array_map(fn ($m) => ['id' => (int) $m['id'], 'name' => $m['name'], 'group' => $m['grp'], 'status' => $stale || $m['state'] === 'new' ? 'unknown' : $m['state'],
            'since' => (int) $m['changed_at'], 'response_ms' => (int) $m['last_ms'], 'uptime_90d' => $uptime((int) $m['id'])], $monitors),
    ], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);
    exit;
}

$name = App::get('name', 'Status');

/* ---------- one monitor ---------- */
if (isset($_GET['m'])) {
    $m = $byId[(int) $_GET['m']] ?? null;
    if (!$m) { http_response_code(404); page_top('Not found'); echo '<main class="wrap"><h1>Not found</h1><p><a href="index.php">Back to the status page</a></p></main>'; page_end(); exit; }
    $points = App::all('SELECT at, ok, ms FROM {checks} WHERE monitor_id = ? AND at > ? ORDER BY at', [$m['id'], $now - 86400]);
    /* at most 96 points: one per 15 minutes */
    $slots = [];
    foreach ($points as $p) { if ($p['ok']) { $slots[intdiv((int) $p['at'], 900)][] = (int) $p['ms']; } }
    $avg = array_map(fn ($a) => (int) round(array_sum($a) / count($a)), $slots);
    page_top($m['name'] . ' · ' . $name, '', true); ?>
<main class="wrap">
<p class="crumb"><a href="index.php"><?= e($name) ?></a></p>
<h1><?= e($m['name']) ?></h1>
<p class="state <?= $stale ? 'new' : e($m['state']) ?>"><?= $stale ? 'No fresh data' : ['up' => 'Works', 'down' => 'Not available', 'new' => 'Waiting for the first check'][$m['state']] ?><?php if ($m['changed_at'] && !$stale): ?> <span>for <?= span($now - $m['changed_at']) ?></span><?php endif; ?></p>
<dl class="facts"><?php foreach ([1 => 'Today', 7 => '7 days', 30 => '30 days', 90 => '90 days'] as $n => $t): $lim = gmdate('Y-m-d', $now - ($n - 1) * 86400); $x = array_filter($days[$m['id']] ?? [], fn ($d) => $d['day'] >= $lim); ?>
<div><dt><?= $t ?></dt><dd><?= percent((int) array_sum(array_column($x, 'good')), (int) array_sum(array_column($x, 'total'))) ?></dd></div><?php endforeach; ?></dl>
<h2>Response time, last 24 hours</h2>
<?php if (count($avg) < 2): ?><p class="muted">Not enough data yet.</p><?php else:
    $max = max($avg); $nice = max(10, (int) (ceil($max / 10 ** floor(log10($max ?: 1))) * 10 ** floor(log10($max ?: 1)))); $first = intdiv($now - 86400, 900);
    $x = fn (int $s) => round(50 + ($s - $first) / 96 * 740, 1); $y = fn (int $v) => round(170 - $v / $nice * 150, 1); $path = ''; $prev = null;
    foreach ($avg as $s => $v) { $path .= ($prev !== null && $s - $prev <= 4 ? 'L' : 'M') . $x($s) . ' ' . $y($v); $prev = $s; } ?>
<svg class="chart" viewBox="0 0 800 200" role="img" aria-label="Response time from <?= min($avg) ?> to <?= $max ?> ms">
<?php foreach ([0, .5, 1] as $g): $v = (int) ($nice * $g); ?><line class="grid" x1="50" x2="790" y1="<?= $y($v) ?>" y2="<?= $y($v) ?>"/><text x="42" y="<?= $y($v) + 4 ?>" text-anchor="end"><?= $v ?></text><?php endforeach; ?>
<text x="50" y="192">24 hours ago</text><text x="790" y="192" text-anchor="end">now</text>
<path class="line" d="<?= $path ?>"/>
<?php foreach ($avg as $s => $v): ?><circle cx="<?= $x($s) ?>" cy="<?= $y($v) ?>" r="8"><title><?= e(when($s * 900)) ?>: <?= $v ?> ms</title></circle><?php endforeach; ?>
</svg>
<p class="muted">Average <?= (int) round(array_sum($avg) / count($avg)) ?> ms, fastest <?= min($avg) ?> ms, slowest <?= $max ?> ms (averages of 15 minutes).</p>
<?php endif; ?>
</main>
<?php page_end(); exit;
}

/* ---------- all monitors ---------- */
$history = isset($_GET['history']);
$incidents = App::all('SELECT * FROM {incidents} WHERE is_public = 1 AND (ended IS NULL OR started > ?) ORDER BY ended IS NULL DESC, started DESC LIMIT 200', [$now - ($history ? 400 : 14) * 86400]);
$notes = [];
if ($incidents) { foreach (App::all('SELECT * FROM {notes} WHERE incident_id IN (' . implode(',', array_column($incidents, 'id')) . ') ORDER BY at DESC, id DESC') as $n) { $notes[$n['incident_id']][] = $n; } }
[$cls, $head] = !$known ? ['new', 'Waiting for the first check'] : ($stale ? ['new', 'No fresh data'] : ($down === 0 ? ['up', 'All systems work'] : ($down === count($monitors) ? ['down', 'Nothing is available'] : ['down', $down === 1 ? '1 service is not available' : "$down services are not available"])));
page_top($name, '', true); ?>
<main class="wrap">
<h1><?= e($name) ?></h1>
<section class="hero <?= $cls ?>"><strong><?= $head ?></strong><span><?= $last ? 'Last check: ' . e(when($last)) : 'Set up the cron job to start' ?></span></section>
<?php $list = function (array $items) use ($notes, $now): void { foreach ($items as $i): ?>
<article class="incident <?= $i['ended'] ? 'done' : 'open' ?>"><h3><?= e($i['title']) ?></h3>
<p class="muted"><?= e(when((int) $i['started'])) ?><?= $i['ended'] ? ', lasted ' . span($i['ended'] - $i['started']) : ', not finished yet (' . span($now - $i['started']) . ')' ?></p>
<?php foreach ($notes[$i['id']] ?? [] as $n): ?><p class="note"><time><?= e(when((int) $n['at'])) ?></time><?= nl2br(e($n['body'])) ?></p><?php endforeach; ?></article>
<?php endforeach; };
$open = array_filter($incidents, fn ($i) => !$i['ended']); if ($open): ?><section><h2>Now</h2><?php $list($open); ?></section><?php endif; ?>
<?php $grp = null; foreach ($monitors as $m): if ($m['grp'] !== $grp): $grp = $m['grp']; if ($grp !== ''): ?><h2><?= e($grp) ?></h2><?php endif; endif; $st = $stale ? 'new' : $m['state']; ?>
<section class="monitor"><header><h3><a href="?m=<?= (int) $m['id'] ?>"><?= e($m['name']) ?></a></h3><span class="tag <?= e($st) ?>"><?= ['up' => 'Works', 'down' => 'Not available', 'new' => 'No data'][$st] ?></span></header>
<div class="bars" role="img" aria-label="Uptime in 90 days: <?= $uptime((int) $m['id']) ?>"><?php for ($i = 89; $i >= 0; $i--): $day = gmdate('Y-m-d', $now - $i * 86400); $d = $days[$m['id']][$day] ?? null;
    $share = $d ? $d['good'] / $d['total'] : null; ?><i class="<?= $share === null ? 'none' : ($share == 1 ? 'good' : ($share >= .95 ? 'some' : 'bad')) ?>" title="<?= $day ?>: <?= $d ? percent((int) $d['good'], (int) $d['total']) : 'no data' ?>"></i><?php endfor; ?></div>
<p class="under"><span class="d90">90 days ago</span><span class="d30">30 days ago</span><b><?= $uptime((int) $m["id"]) ?> in 90 days</b><span>today</span></p></section>
<?php endforeach; if (!$monitors): ?><p class="muted">Nothing is monitored yet. <a href="admin.php">Add a monitor</a></p><?php endif; ?>
<section><h2>Incidents</h2><?php $past = array_filter($incidents, fn ($i) => $i['ended']); if ($past) { $list($past); } else { echo '<p class="muted">None in the last ' . ($history ? '12 months' : '14 days') . '.</p>'; } ?>
<?php if (!$history): ?><p><a href="?history=1">Older incidents</a></p><?php endif; ?></section>
</main>
<?php page_end();
