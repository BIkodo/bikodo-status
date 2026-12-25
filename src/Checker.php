<?php
declare(strict_types=1);
namespace BikodoStatus;

/** Checks the monitors, stores the results, opens and closes incidents. */
final class Checker
{
    private const MAX_BODY = 1048576;
    private const PARALLEL = 20;

    /** One round. Returns the number of checked monitors, or -1 when another round is still running. */
    public static function run(bool $all = false): int
    {
        $lock = substr('bikodo_status_' . md5(App::config()['db']['name'] . App::config()['db']['prefix']), 0, 60);
        if (!(int) App::q('SELECT GET_LOCK(?, 0) AS l', [$lock])->fetch()['l']) { return -1; }
        try {
            $now = time();
            /* 20 seconds of slack: cron never starts at exactly the same second */
            $due = array_filter(App::all('SELECT * FROM {monitors} WHERE paused = 0 ORDER BY id'), fn ($m) => $all || $now - $m['checked_at'] >= $m['every'] * 60 - 20);
            foreach (array_chunk($due, self::PARALLEL) as $part) {
                $http = self::http(array_filter($part, fn ($m) => $m['type'] === 'http'));
                foreach ($part as $m) { self::store($m, $http[$m['id']] ?? self::tcp($m)); }
            }
            App::set('last_run', (string) time());
            if ((int) App::get('last_clean', '0') < $now - 86400) {
                App::q('DELETE FROM {checks} WHERE at < ?', [$now - 7 * 86400]);
                App::q('DELETE FROM {days} WHERE day < ?', [gmdate('Y-m-d', $now - 400 * 86400)]);
                App::q('DELETE FROM {attempts} WHERE at < ?', [$now - 86400]);
                App::set('last_clean', (string) $now);
            }
            return count($due);
        } finally {
            App::q('SELECT RELEASE_LOCK(?)', [$lock]);
        }
    }

    /** @return array<int, array{ok:bool, ms:int, error:string, ssl:int}> */
    private static function http(array $monitors): array
    {
        $multi = curl_multi_init(); $handles = []; $bodies = []; $out = [];
        foreach ($monitors as $m) {
            $id = (int) $m['id']; $bodies[$id] = '';
            $h = curl_init($m['target']);
            curl_setopt_array($h, [
                CURLOPT_FOLLOWLOCATION => true, CURLOPT_MAXREDIRS => 5, CURLOPT_TIMEOUT => (int) $m['timeout'], CURLOPT_CONNECTTIMEOUT => (int) $m['timeout'],
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS, CURLOPT_CERTINFO => true,
                CURLOPT_USERAGENT => 'BIKODO-Status/' . App::VERSION, CURLOPT_ENCODING => '', CURLOPT_NOSIGNAL => true,
                /* the page is read to the end, but only the first megabyte is kept for the keyword */
                CURLOPT_WRITEFUNCTION => function ($h, string $data) use (&$bodies, $id): int {
                    if (strlen($bodies[$id]) < self::MAX_BODY) { $bodies[$id] .= $data; }
                    return strlen($data);
                },
            ]);
            curl_multi_add_handle($multi, $h); $handles[$id] = [$h, $m];
        }
        $errors = [];
        do {
            curl_multi_exec($multi, $running);
            while ($info = curl_multi_info_read($multi)) { $errors[spl_object_id($info['handle'])] = $info['result']; }
            if ($running) { curl_multi_select($multi, 1.0); }
        } while ($running);
        foreach ($handles as $id => [$h, $m]) {
            $code = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE); $err = $errors[spl_object_id($h)] ?? 0; $error = '';
            if ($err) { $error = curl_error($h) ?: (string) curl_strerror($err); }
            elseif (!self::expected($code, $m['expect'])) { $error = "The server answered with status $code"; }
            elseif ($m['keyword'] !== '' && !str_contains($bodies[$id], $m['keyword'])) { $error = 'The text "' . $m['keyword'] . '" is missing on the page'; }
            $ssl = 0;
            foreach (array_slice((array) curl_getinfo($h, CURLINFO_CERTINFO), 0, 1) as $cert) { $ssl = (int) strtotime($cert['Expire date'] ?? ''); }
            $out[$id] = ['ok' => $error === '', 'ms' => (int) round(curl_getinfo($h, CURLINFO_TOTAL_TIME) * 1000), 'error' => $error, 'ssl' => $ssl];
            curl_multi_remove_handle($multi, $h);
        }
        curl_multi_close($multi);
        return $out;
    }

    private static function tcp(array $m): array
    {
        $start = microtime(true);
        $s = @stream_socket_client('tcp://' . $m['target'], $code, $error, (float) $m['timeout']);
        if ($s) { fclose($s); }
        return ['ok' => (bool) $s, 'ms' => (int) round((microtime(true) - $start) * 1000), 'error' => $s ? '' : ($error ?: 'No connection'), 'ssl' => 0];
    }

    /** "200-399,401": is the status code in the list? */
    public static function expected(int $code, string $list): bool
    {
        foreach (explode(',', $list) as $part) {
            $r = array_map('intval', explode('-', trim($part)));
            if ($code >= $r[0] && $code <= ($r[1] ?? $r[0])) { return true; }
        }
        return false;
    }

    private static function store(array $m, array $r): void
    {
        $now = time(); $id = (int) $m['id']; $ok = (int) $r['ok'];
        App::q('INSERT INTO {checks} (monitor_id, at, ok, ms) VALUES (?, ?, ?, ?)', [$id, $now, $ok, $r['ms']]);
        /* only good answers count for the response time */
        $ms = $ok ? $r['ms'] : 0;
        App::q('INSERT INTO {days} (monitor_id, day, total, good, ms_sum) VALUES (?, ?, 1, ?, ?) ON DUPLICATE KEY UPDATE total = total + 1, good = good + ?, ms_sum = ms_sum + ?',
            [$id, gmdate('Y-m-d', $now), $ok, $ms, $ok, $ms]);
        $fails = $ok ? 0 : (int) $m['fails'] + 1;
        $state = $ok ? 'up' : ($fails >= $m['fail_after'] ? 'down' : $m['state']);
        App::q('UPDATE {monitors} SET state = ?, fails = ?, checked_at = ?, changed_at = ?, last_ms = ?, last_error = ?, ssl_until = ? WHERE id = ?',
            [$state, $fails, $now, $state !== $m['state'] ? $now : $m['changed_at'], $r['ms'], mb_substr($r['error'], 0, 250), $r['ssl'] ?: $m['ssl_until'], $id]);

        if ($state === 'down' && $m['state'] !== 'down') {
            App::q('INSERT INTO {incidents} (monitor_id, title, is_public, started) VALUES (?, ?, ?, ?)', [$id, $m['name'] . ' is not available', $m['is_public'], $now]);
            Notify::send('down', $m['name'] . ' is down', "{$m['target']}\n{$r['error']}", $m);
        } elseif ($state === 'up' && $m['state'] === 'down') {
            $open = App::row('SELECT started FROM {incidents} WHERE monitor_id = ? AND ended IS NULL ORDER BY id DESC LIMIT 1', [$id]);
            App::q('UPDATE {incidents} SET ended = ? WHERE monitor_id = ? AND ended IS NULL', [$now, $id]);
            Notify::send('up', $m['name'] . ' works again', $m['target'] . ($open ? "\nIt was down for " . span($now - $open['started']) . '.' : ''), $m);
        }
        /* one warning per certificate */
        if ($r['ssl'] && $r['ssl'] - $now < 14 * 86400 && (int) $m['ssl_warned'] !== $r['ssl']) {
            App::q('UPDATE {monitors} SET ssl_warned = ? WHERE id = ?', [$r['ssl'], $id]);
            Notify::send('ssl', 'The certificate of ' . $m['name'] . ' ends soon', "{$m['target']}\nValid until " . when($r['ssl']) . '.', $m);
        }
    }
}
