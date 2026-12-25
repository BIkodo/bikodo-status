<?php
declare(strict_types=1);
namespace BikodoStatus;

function page_top(string $title, string $nav = '', bool $refresh = false): void
{
    header('Content-Type: text/html; charset=utf-8'); ?>
<!doctype html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title><?= e($title) ?></title>
<?php if ($refresh): ?><meta http-equiv="refresh" content="60">
<?php endif; if ($nav !== ''): ?><meta name="robots" content="noindex">
<?php endif; ?>
<link rel="stylesheet" href="assets/app.css?v=<?= App::VERSION ?>">
</head>
<body>
<?php if ($nav !== '' && $nav !== 'login'): ?>
<nav class="admin"><div class="wrap">
<?php foreach (['monitors' => 'Monitors', 'incidents' => 'Incidents', 'settings' => 'Settings'] as $k => $t): ?><a href="admin.php?p=<?= $k ?>"<?= $nav === $k ? ' aria-current="page"' : '' ?>><?= $t ?></a><?php endforeach; ?>
<a class="right" href="index.php">Status page</a>
<form method="post" action="admin.php?p=logout"><?= App::csrf() ?><button class="link">Sign out</button></form>
</div></nav>
<?php endif;
}
function page_end(): void
{
    echo '<footer class="wrap">Powered by <a href="https://github.com/BIkodo/bikodo-status">BIKODO Status</a></footer></body></html>';
}
