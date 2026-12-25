<?php
declare(strict_types=1);
namespace BikodoStatus;

use PDO;

/** Database, settings, session and small helpers. */
final class App
{
    public const VERSION = '1.0.0';
    private static ?PDO $pdo = null;
    private static ?array $config = null;
    private static ?array $settings = null;

    public static function root(): string { return dirname(__DIR__); }
    public static function installed(): bool { return is_file(self::root() . '/config.php'); }

    public static function config(): array
    {
        return self::$config ??= self::installed() ? (array) require self::root() . '/config.php' : [];
    }

    public static function connect(array $c): PDO
    {
        return new PDO("mysql:host={$c['host']};port={$c['port']};dbname={$c['name']};charset=utf8mb4", $c['user'], $c['pass'], [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC, PDO::ATTR_EMULATE_PREPARES => false,
        ]);
    }

    public static function db(): PDO { return self::$pdo ??= self::connect(self::config()['db']); }

    /** Run a query. "{name}" in the SQL becomes the table name with the prefix. */
    public static function q(string $sql, array $args = []): \PDOStatement
    {
        $prefix = self::config()['db']['prefix'];
        $st = self::db()->prepare((string) preg_replace('/\{(\w+)\}/', '`' . $prefix . '$1`', $sql));
        $st->execute($args);
        return $st;
    }
    public static function row(string $sql, array $args = []): ?array { return self::q($sql, $args)->fetch() ?: null; }
    public static function all(string $sql, array $args = []): array { return self::q($sql, $args)->fetchAll(); }

    public static function get(string $key, string $default = ''): string
    {
        self::$settings ??= array_column(self::all('SELECT k, v FROM {settings}'), 'v', 'k');
        return self::$settings[$key] ?? $default;
    }
    public static function set(string $key, string $value): void
    {
        self::q('REPLACE INTO {settings} (k, v) VALUES (?, ?)', [$key, $value]);
        self::$settings = null;
    }

    public static function schema(): array
    {
        return [
            'CREATE TABLE {settings} (k VARCHAR(40) PRIMARY KEY, v TEXT NOT NULL)',
            'CREATE TABLE {monitors} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, name VARCHAR(120) NOT NULL, grp VARCHAR(80) NOT NULL DEFAULT \'\',
                type VARCHAR(8) NOT NULL, target VARCHAR(500) NOT NULL, expect VARCHAR(40) NOT NULL DEFAULT \'200-399\', keyword VARCHAR(200) NOT NULL DEFAULT \'\',
                timeout TINYINT UNSIGNED NOT NULL DEFAULT 10, every SMALLINT UNSIGNED NOT NULL DEFAULT 1, fail_after TINYINT UNSIGNED NOT NULL DEFAULT 2,
                is_public TINYINT NOT NULL DEFAULT 1, paused TINYINT NOT NULL DEFAULT 0, pos INT NOT NULL DEFAULT 0, state VARCHAR(8) NOT NULL DEFAULT \'new\',
                fails INT UNSIGNED NOT NULL DEFAULT 0, checked_at INT UNSIGNED NOT NULL DEFAULT 0, changed_at INT UNSIGNED NOT NULL DEFAULT 0,
                last_ms INT UNSIGNED NOT NULL DEFAULT 0, last_error VARCHAR(250) NOT NULL DEFAULT \'\', ssl_until INT UNSIGNED NOT NULL DEFAULT 0, ssl_warned INT UNSIGNED NOT NULL DEFAULT 0)',
            'CREATE TABLE {checks} (id BIGINT UNSIGNED AUTO_INCREMENT PRIMARY KEY, monitor_id INT UNSIGNED NOT NULL, at INT UNSIGNED NOT NULL, ok TINYINT NOT NULL, ms INT UNSIGNED NOT NULL, KEY m (monitor_id, at), KEY t (at))',
            'CREATE TABLE {days} (monitor_id INT UNSIGNED NOT NULL, day DATE NOT NULL, total INT UNSIGNED NOT NULL, good INT UNSIGNED NOT NULL, ms_sum BIGINT UNSIGNED NOT NULL, PRIMARY KEY (monitor_id, day))',
            'CREATE TABLE {incidents} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, monitor_id INT UNSIGNED NULL, title VARCHAR(200) NOT NULL, kind VARCHAR(12) NOT NULL DEFAULT \'problem\',
                is_public TINYINT NOT NULL DEFAULT 1, started INT UNSIGNED NOT NULL, ended INT UNSIGNED NULL, KEY s (started), KEY m (monitor_id, ended))',
            'CREATE TABLE {notes} (id INT UNSIGNED AUTO_INCREMENT PRIMARY KEY, incident_id INT UNSIGNED NOT NULL, at INT UNSIGNED NOT NULL, body TEXT NOT NULL, KEY i (incident_id))',
            'CREATE TABLE {attempts} (ip VARCHAR(45) NOT NULL, at INT UNSIGNED NOT NULL, KEY i (ip, at))',
        ];
    }

    public static function headers(): void
    {
        header("Content-Security-Policy: default-src 'none'; style-src 'self'; img-src 'self'; form-action 'self'; frame-ancestors 'none'; base-uri 'none'");
        header('X-Content-Type-Options: nosniff');
        header('Referrer-Policy: same-origin');
    }

    public static function secure(): bool
    {
        return ($_SERVER['HTTPS'] ?? 'off') !== 'off' && ($_SERVER['HTTPS'] ?? '') !== '' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    }
    public static function session(): void
    {
        session_name('bikodo_status');
        session_set_cookie_params(['httponly' => true, 'samesite' => 'Lax', 'secure' => self::secure(), 'path' => '/']);
        session_start();
        $_SESSION['csrf'] ??= bin2hex(random_bytes(16));
    }
    public static function csrf(): string { return '<input type="hidden" name="csrf" value="' . $_SESSION['csrf'] . '">'; }
    public static function checkCsrf(): void
    {
        if (!hash_equals($_SESSION['csrf'], (string) ($_POST['csrf'] ?? ''))) { http_response_code(400); exit('This form has expired. Go back, reload the page and try again.'); }
    }
}

function e(string|int|float|null $s): string { return htmlspecialchars((string) $s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }

/** 3725 -> "1 h 2 min" */
function span(int $s): string
{
    if ($s < 60) { return 'less than a minute'; }
    $d = intdiv($s, 86400); $h = intdiv($s % 86400, 3600); $m = intdiv($s % 3600, 60);
    return implode(' ', array_slice(array_filter([$d ? "$d d" : '', $h ? "$h h" : '', $m ? "$m min" : '']), 0, 2));
}
function when(int $t): string { return (new \DateTime('@' . $t))->setTimezone(new \DateTimeZone(App::get('timezone', 'UTC')))->format('j M Y, H:i'); }

/** Uptime in percent, never rounded up to 100 while something failed. */
function percent(int $good, int $total): string
{
    if (!$total) { return 'no data'; }
    if ($good === $total) { return '100%'; }
    return number_format(floor($good / $total * 10000) / 100, 2) . '%';
}
