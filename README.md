# URL Click Tracker

Free, self-hosted link tracking for affiliate marketers and publishers. See which page, and which spot on that page, earns the click. Plain PHP and MySQL.

![License: MIT](https://img.shields.io/badge/license-MIT-blue) ![PHP 8.1+](https://img.shields.io/badge/php-8.1%2B-777bb4)

## What you get

- **Install anywhere**: main domain, subdomain, or any folder
- **Short tracking links** such as `yoursite.com/tracker/go/blue-widget`
- **Position tracking**, so you know whether the button, the first text link, or the sidebar wins
- **Reports** by page, link, position, device, browser, and operating system
- **CSV export** of every report, plus raw clicks per link
- **Affiliate program records**: commission, cookie length, payout terms, network, and status
- **Cleaner numbers**: bot filtering, double-click removal, and rate limits
- **Your data on your server**. Visitor IP addresses are stored only as keyed hashes
- **One-page installer** and a health check screen

## Requirements

- PHP 8.1 or newer with the `pdo_mysql` and `mbstring` extensions
- MySQL 5.7+ or MariaDB 10.3+
- Apache or LiteSpeed with `.htaccess` and `mod_rewrite` enabled (typical shared hosting)
- HTTPS recommended

Tested on PHP 8.3, MySQL 8.4, and Apache 2.4.

The admin pages load Bootstrap and Chart.js from the jsDelivr CDN.

Nginx does not read `.htaccess` files. If you use it, you must recreate the rules yourself, including blocking `app/`, `migrations/`, `storage/`, and the config files.

## Install

1. Create an empty MySQL database and user.
2. Upload the contents of `tracker/` to a folder, a subdomain, or the root of an empty domain. No paths to edit.
3. Open that address in your browser right away and complete the installer.
4. Log in, then delete the `install/` folder.

**[INSTALL.md](INSTALL.md)** has exact steps for each location, plus updating, moving, and troubleshooting.

## Using your links

Add an affiliate program, then create a link with a slug and a destination URL. The examples use a folder named `tracker`; yours can have any name, or none.

```text
https://yoursite.com/tracker/go/blue-widget?pos=button_top
```

| Parameter | What it does |
|---|---|
| `pos` | Names the spot on the page, for example `inline_1`, `button_top`, or `sidebar` |
| `v`, `cta`, `sec` | Other names for the same label, handy for A/B tests, email calls to action, and page sections. Use one per link |
| `src` | Full URL of the page holding the link |

Browsers often send only the domain name when a link points to another site. If your tracker runs on a different domain than your content, add `src` so page reports show the exact page:

```html
<a href="https://go.example.com/go/blue-widget?pos=inline_1&src=https%3A%2F%2Fexample.com%2Fbest-widgets"
   rel="sponsored nofollow">Check the price</a>
```

If your server does not support rewriting, use `go/index.php?s=blue-widget`.

## Settings

Optional values you can add to the array in `config.php`:

```php
'clickguard' => [
    'dedupe_seconds' => 10,          // ignore repeat clicks inside this window
    'ip_window_seconds' => 60,       // rate limit window
    'ip_max_clicks' => 30,           // counted clicks per visitor per window
    'ip_max_clicks_per_link' => 12,  // counted clicks per visitor per link
    'log_bots' => false,             // true also records bot clicks
],
```

Visitors over a limit still reach the destination. Only the count is skipped.

If your site sits behind a proxy or CDN, configure your server to pass the real visitor address to PHP (for Apache, `mod_remoteip`). Otherwise many visitors look like one and the rate limits undercount.

## Privacy

The tracker stores the click time, source page, referrer, position, browser user agent, device details, and a keyed hash of the IP address. It does not store raw IP addresses. Check what privacy law in your region requires you to tell visitors.

## Updating

Replace the files, keep your `config.php` and `storage/` folder, then open `admin/migrate.php?key=YOUR_MIGRATE_KEY` if the release adds database changes. The key is `setup.migrate_key` in `config.php`.

## Support the project

URL Click Tracker is free. If it helps you, you can [buy me a coffee](https://buymeacoffee.com/carlstarus).

## Contributing

Bug reports and pull requests are welcome. See [CONTRIBUTING.md](CONTRIBUTING.md).

## From the same maker

URL Click Tracker is a free project from [SoftLayer Media](https://softlayermedia.com). Project home: [urlclicktracker.com](https://urlclicktracker.com/).

## License

MIT. See [LICENSE](LICENSE). Use it in anything, commercial or not.
