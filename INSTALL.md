# Installing URL Click Tracker

You can install it on a main domain, a subdomain, or in any folder. The tracker detects its own address, so there are no paths to edit.

In the examples, replace `example.com` with your domain.

## 1. Check your server

| Need | Details |
|---|---|
| PHP | 8.1 or newer |
| PHP extensions | `pdo_mysql` and `mbstring` |
| Database | MySQL 5.7+ or MariaDB 10.3+ |
| Web server | Apache or LiteSpeed that reads `.htaccess` files, with `mod_rewrite` |
| HTTPS | Strongly recommended |

Tested on PHP 8.3, MySQL 8.4, and Apache 2.4.

In cPanel, set the PHP version under **MultiPHP Manager** or **Select PHP Version**.

## 2. Choose where it goes

| You want links like | Upload the contents of `tracker/` to | cPanel example |
|---|---|---|
| `example.com/go/widget` | The web root of an **empty** domain | `public_html/` |
| `go.example.com/go/widget` | The subdomain's document root | `public_html/go.example.com/` or the folder cPanel shows for the subdomain |
| `example.com/tracker/go/widget` | A folder on your site | `public_html/tracker/` |
| `example.com/tools/clicks/go/widget` | A nested folder | `public_html/tools/clicks/` |

You can name the folder anything. Avoid spaces, and use a name your website does not already use for a page.

> **Do not upload into the root of a domain that already runs a website.** The tracker has its own `index.php` and `.htaccess`, which would overwrite yours. Use a subdomain or a folder.

A folder inside a WordPress site works. Pick a folder name that is not a WordPress page address.

## 3. Create the database

In cPanel, open **MySQL Databases**:

1. Create a database.
2. Create a database user with a strong password.
3. Add the user to the database with **All Privileges**.
4. Write down the full database name and user name. cPanel adds a prefix such as `account_`.

Use a separate, empty database for each tracker you install.

## 4. Upload the files

1. Download the release zip and extract it. You get a folder named `url-click-tracker` with `tracker/` inside.
2. Upload **everything inside** `tracker/` to the location you chose in step 2.
3. Include the hidden `.htaccess` files. There are five: in the top folder and in `app/`, `go/`, `migrations/`, and `storage/`. In cPanel File Manager, turn on **Settings, Show Hidden Files**.

Using File Manager: zip the contents of `tracker/` on your computer, upload that zip into the target folder, and extract it there.

The result should look like this:

```text
your-folder/
  .htaccess
  index.php
  config.example.php
  admin/
  app/
  go/
  install/
  migrations/
  storage/
```

PHP must be able to write to this folder and to `storage/`. On most shared hosting it already can. If not, set both folders to `755`. Do not use `777`.

## 5. Run the installer

Open your tracker address in a browser right away. Until you finish, anyone who finds it can run the installer.

| Location | Open |
|---|---|
| Main domain | `https://example.com/` |
| Subdomain | `https://go.example.com/` |
| Folder | `https://example.com/tracker/` |

You are sent to the installer. Fill in:

| Field | What to enter |
|---|---|
| App name | Anything. It shows at the top of the admin |
| Environment | `production` |
| Timezone | A PHP timezone such as `America/New_York` or `Europe/London` |
| Secret key | Keep the generated value |
| DB host | Usually `localhost`. For a custom port: `127.0.0.1;port=3307` |
| DB name, user, password | From step 3 |
| DB charset | `utf8mb4` |
| Admin email and password | Your login. The password needs at least 10 characters |

Click **Install**. The installer creates the tables, writes `config.php`, creates your login, and locks itself.

## 6. Finish

1. Log in.
2. Delete the `install/` folder.
3. Open **Health** in the menu and confirm everything shows OK.
4. Confirm that `config.php` is protected: opening `https://example.com/tracker/config.php` must show **Forbidden**. Check that `/storage/install.lock` shows Forbidden too.

If either file displays instead, your server is ignoring `.htaccess`. Fix that before using the tracker.

## 7. Make your first link

1. **Affiliate Programs**, add a program.
2. **Links**, add a link with a slug, such as `widget`, and the destination URL.
3. Use it with a position name:

```text
https://example.com/tracker/go/widget?pos=inline_1
```

4. Open the link in a normal browser, then check **Reports**. Bots and rapid repeat clicks are not counted.

## Proxies and CDNs

If links show `http://` on an HTTPS site, or show the wrong address, set the full address in `config.php`, inside the `app` section, with no trailing slash:

```php
'url' => 'https://example.com/tracker',
```

Also configure your server to pass the real visitor address to PHP (for Apache, `mod_remoteip`). Otherwise visitors can look like one person, and the rate limits skip real clicks.

Do not let a cache or CDN cache the `go/` or `admin/` addresses.

## Moving the tracker

Move the files, including `config.php` and `storage/`, to the new location. Keep the same database. If you set `url` in `config.php`, update it. Log in again.

Links already published point at the old address, so redirect the old address to the new one or update them.

## Updating

1. Back up your files and database.
2. Upload the new files over the old ones. Keep `config.php` and `storage/`. Leave out `install/`.
3. If the release adds database changes, open `.../admin/migrate.php?key=YOUR_MIGRATE_KEY` and run them. The key is `setup.migrate_key` in `config.php`.

## Manual install

Use this if you prefer not to run the installer.

1. Copy `config.example.php` to `config.php`. Fill in the database details and two different long random strings for `secret_key` and `migrate_key`.
2. Import `migrations/001_schema.sql` into your database.
3. Create a password hash:

```bash
php -r "echo password_hash(readline('Password: '), PASSWORD_DEFAULT), PHP_EOL;"
```

4. Add your login in the database:

```sql
INSERT INTO admin_users (email, password_hash) VALUES ('you@example.com', 'PASTE_THE_HASH');
```

Enter the email in lowercase. Then delete the `install/` folder.

## Troubleshooting

| Problem | Fix |
|---|---|
| Short links show 404 | Confirm `go/.htaccess` was uploaded and `mod_rewrite` is on. Meanwhile use `.../go/index.php?s=widget` |
| Error 500 right after upload | Check the PHP version first. Then check the server error log. Some hosts do not allow `Options -Indexes`; remove that line from the top `.htaccess` |
| Installer shows Not Found | It is locked. To reinstall, delete `config.php` and `storage/install.lock` and use an empty database |
| Installer says blocked | `config.php` already exists |
| Installer cannot write files | Check folder permissions from step 4 |
| Database connection failed | Check the full database name and user, including the cPanel prefix, and that the user has privileges |
| Your website's 404 page appears | The files are not in the folder you are visiting, or hidden files are missing |
| Login says temporarily locked | Wait 10 to 30 minutes |
| Forgot password | Create a new hash (manual install, step 3) and update `password_hash` in the `admin_users` table. Clear `locked_until` |
| Page reports show only a domain | Add `&src=` with the encoded page URL to your link. See the README |
| Blank page | Set `env` to `development` in `config.php` to see the error, then set it back |

## Nginx

Nginx does not read `.htaccess` files, and no Nginx configuration has been tested. If you write your own, you must block `config.php`, `config.example.php`, `app/`, `migrations/`, and `storage/`, and route `go/your-slug` to `go/index.php`.

## Uninstall

Delete the tracker folder and drop its database. Update any published links first.
