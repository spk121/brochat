# Installing BroChat

These steps assume a fresh Ubuntu 24.04 server with a DNS name pointing
at it. BroChat runs under nginx and PHP-FPM, and keeps everything in one
SQLite file plus a directory of photos.

## Install

Copy or clone this repository onto the server, then run:

```bash
sudo SERVER_NAME=blog.example.com ./install.sh
```

The script:

1. installs nginx, PHP 8.3 (FPM, CLI, SQLite, GD, mbstring, intl) and rsync;
2. copies the application to `/var/www/brochat`;
3. creates `/var/lib/brochat` for the database, sessions and photos,
   owned by `www-data`;
4. writes `/etc/brochat/brochat.ini` from `config/brochat.example.ini`
   (only the first time: your edits are kept);
5. adds a PHP-FPM pool (`/etc/php/8.3/fpm/pool.d/brochat.conf`) with
   upload limits sized for four phone photos;
6. adds the nginx site (`/etc/nginx/sites-available/brochat`), and
7. installs a `brochat` command and runs the database migrations.

| What                  | Where                                   |
|-----------------------|-----------------------------------------|
| Application code      | `/var/www/brochat` (read-only, root)    |
| Configuration         | `/etc/brochat/brochat.ini`              |
| Database and sessions | `/var/lib/brochat`                      |
| Photos                | `/var/lib/brochat/media`                |
| PHP errors            | the PHP-FPM log, `/var/log/php8.3-fpm.log` |

`APP_DIR`, `DATA_DIR`, `CONFIG_DIR` and `PHP_VERSION` can also be set on
the command line to change these locations.

## HTTPS

```bash
sudo apt install certbot python3-certbot-nginx
sudo certbot --nginx -d blog.example.com
```

Certbot edits the nginx site to add HTTPS and renews the certificate
automatically. Re-running `install.sh` won't overwrite a site file that
certbot has changed. Make sure `base_url` in `/etc/brochat/brochat.ini`
starts with `https://`, because it's used in invite links and the feed.

## Configure

Edit `/etc/brochat/brochat.ini` to set the site title, description and
timezone. Changes take effect on the next request.

## The first author

```bash
sudo brochat add-author mike "Mike"
```

It asks for a password. Log in at `https://blog.example.com/login`. From
then on, invite friends from the **Authors** page.

## The `brochat` command

```text
brochat migrate                Create or upgrade the database.
brochat add-author <username>  Create an author account.
brochat invite [note]          Print a single-use invite link.
brochat reset-link <username>  Print a password-reset link (e.g. if everyone is locked out).
brochat authors                List authors.
brochat backup <file>          Write a consistent copy of the database.
```

## Backups

Back up two things: the database and the photos.

```bash
sudo brochat backup /var/lib/brochat/backup-$(date +%F).sqlite
sudo tar czf brochat-media-$(date +%F).tar.gz -C /var/lib/brochat media
```

`brochat backup` is safe while the site is running. Copying the `.sqlite`
file directly may catch it halfway through a write.

## Upgrading

Pull the new code and run `install.sh` again. It replaces the
application, applies any new migrations and leaves your configuration
and data alone.

## Uninstalling

```bash
sudo rm /etc/nginx/sites-enabled/brochat /etc/nginx/sites-available/brochat
sudo rm /etc/php/8.3/fpm/pool.d/brochat.conf /usr/local/bin/brochat
sudo systemctl reload nginx php8.3-fpm
sudo rm -r /var/www/brochat
# Only once you're sure you have backups:
sudo rm -r /var/lib/brochat /etc/brochat
```
