<?php
declare(strict_types=1);
if (PHP_VERSION_ID < 80100) { http_response_code(500); exit('BIKODO Status needs PHP 8.1 or newer.'); }
date_default_timezone_set('UTC');
ini_set('display_errors', '0');
require __DIR__ . '/App.php';
require __DIR__ . '/Notify.php';
require __DIR__ . '/Checker.php';
