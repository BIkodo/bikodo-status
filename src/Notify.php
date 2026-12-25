<?php
declare(strict_types=1);
namespace BikodoStatus;

/** Alerts by email, Telegram and webhook. A failed alert never stops the monitoring. */
final class Notify
{
    /** @return array<string, string> channel => '' or the error */
    public static function send(string $event, string $title, string $text, array $monitor = []): array
    {
        $done = [];
        if (($to = App::get('alert_email')) !== '') {
            $from = App::get('mail_from') ?: $to;
            $ok = @mail($to, '=?UTF-8?B?' . base64_encode($title) . '?=', $text . "\n\n" . App::get('url') . "\n", "From: $from\r\nMIME-Version: 1.0\r\nContent-Type: text/plain; charset=UTF-8\r\nContent-Transfer-Encoding: 8bit");
            $done['email'] = $ok ? '' : 'PHP mail() refused the message';
        }
        if (App::get('tg_token') !== '' && App::get('tg_chat') !== '') {
            $done['telegram'] = self::post(App::get('tg_api', 'https://api.telegram.org') . '/bot' . App::get('tg_token') . '/sendMessage',
                ['chat_id' => App::get('tg_chat'), 'text' => $title . "\n" . $text, 'disable_web_page_preview' => true]);
        }
        if (($hook = App::get('webhook')) !== '') {
            $done['webhook'] = self::post($hook, ['event' => $event, 'title' => $title, 'text' => $text, 'monitor' => $monitor ? ['id' => (int) $monitor['id'], 'name' => $monitor['name'], 'target' => $monitor['target']] : null, 'time' => time()]);
        }
        foreach (array_filter($done) as $channel => $error) { error_log("BIKODO Status: $channel alert failed: $error"); }
        return $done;
    }

    private static function post(string $url, array $data): string
    {
        $h = curl_init($url);
        curl_setopt_array($h, [CURLOPT_POST => true, CURLOPT_POSTFIELDS => json_encode($data, JSON_UNESCAPED_UNICODE), CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS]);
        curl_exec($h); $code = (int) curl_getinfo($h, CURLINFO_RESPONSE_CODE);
        return $code >= 200 && $code < 300 ? '' : (curl_error($h) ?: "status $code");
    }
}
