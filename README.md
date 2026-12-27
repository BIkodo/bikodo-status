# BIKODO Status

A status page for your websites and servers that runs on ordinary PHP hosting. It checks them every minute, keeps 90 days of history and tells you when something stops working.

<picture>
  <source media="(prefers-color-scheme: dark)" srcset="docs/status-dark.png">
  <img src="docs/status-light.png" alt="Status page with five services and their uptime in 90 days">
</picture>

## What it does

- **Checks websites and APIs:** status code, a text that must be on the page, a time limit
- **Checks server ports:** mail, database, SSH and anything else that listens on TCP
- **Warns about certificates** 14 days before they end
- **Sends alerts** by email, Telegram and webhook when a service goes down and when it is back
- **Avoids false alarms:** an alert is sent only after several failed checks in a row, you choose how many
- **Records incidents by itself,** and you can add your own messages or announce planned work
- **Shows response times** of the last 24 hours for every service
- **Offers the data as JSON** and as an SVG badge

No JavaScript, no Composer packages, no requests to other companies. Light and dark theme follow the visitor's system.

| One service | Administration |
|---|---|
| ![Uptime and response time of one service](docs/monitor.png) | ![List of monitors](docs/admin.png) |

## Requirements

- PHP 8.1 or newer with `pdo_mysql`, `curl`, `mbstring` and `openssl`
- MySQL 5.7+ or MariaDB 10.4+
- A cron job

Tested with PHP 8.3 and MariaDB 10.11.

## Installation

1. Download the [latest release](https://github.com/BIkodo/bikodo-status/releases/latest) and upload the files to your hosting, for example to `status.example.com`.
2. Create an empty database.
3. Open the address in a browser and fill in the form. Do it right after the upload: until then anyone who knows the address could install it.
4. Add the cron job that is shown after the installation:

   ```
   * * * * * php /path/to/status/cron.php
   ```

5. Sign in at `/admin.php` and add your first monitor.

Install it on a different server than the services it watches. If both are on one server, the page disappears together with them.

### nginx

The `.htaccess` files protect the source files on Apache. On nginx add this before the PHP location:

```nginx
location ~ ^/(src/|config\.php|\.(?!well-known)|.*\.md$) { deny all; }
```

## Alerts

| Channel | What to enter in the settings |
|---|---|
| Email | Your address and a sender address of your own domain. Messages are sent with PHP `mail()`. |
| Telegram | The token of a bot from [@BotFather](https://t.me/BotFather) and the chat ID. Write to the bot first. |
| Webhook | An address that accepts `POST` with JSON |

The webhook receives:

```json
{
  "event": "down",
  "title": "API is down",
  "text": "https://api.example.com/health\nThe server answered with status 500",
  "monitor": { "id": 3, "name": "API", "target": "https://api.example.com/health" },
  "time": 1798236000
}
```

`event` is `down`, `up`, `ssl` or `test`.

## Data for other programs

| Address | Result |
|---|---|
| `/?format=json` | State, response time and uptime of all public monitors |
| `/?badge=ID` | SVG badge of one monitor |

Monitors that are not public never appear in either of them. The checked addresses are not shown to visitors.

## Limits

- The shortest interval is one minute.
- There is one administrator.
- Checks run from one place, so a network problem of that server looks like a failure of the service.
- Results of single checks are kept for 7 days, daily totals for 400 days.

## Update

Replace all files except `config.php`. Changes that need more than that are described in the [changelog](CHANGELOG.md).

## Questions and problems

Open an [issue](https://github.com/BIkodo/bikodo-status/issues). Report security problems [privately](https://github.com/BIkodo/.github/blob/main/SECURITY.md).

## Licence

[MIT](LICENSE). Author: [Adminius](https://github.com/Estar777), [BIKODO](https://bikodo.dev), a marketplace and community for ready-to-use code.
