# Deployment

The production target is a private VPS managed by Laravel Forge: nginx, PHP-FPM, MySQL, Redis and supervisor.
Every push to `main` is deployed, so whoever can push to it can run code on the server.

## Server

- Forge server with PHP 8.4, MySQL 8 and Redis 6.2 or newer (the relay uses `GETDEL`).
- One Forge site for the app, with a Let's Encrypt certificate. The app must be served over HTTPS: browsers only
  allow the audio APIs the console needs on secure pages.
- Repository: `ryanlovett-au/sdrtrunk-webconsole`, branch `main`.

## Environment

Start from `.env.example` and set at least:

| Variable | Production value |
|---|---|
| `APP_NAME` | `"SDRTrunk Web Console"` |
| `APP_ENV` | `production` |
| `APP_DEBUG` | `false` |
| `APP_URL` | `https://<your domain>` |
| `DB_CONNECTION` | `mysql`, with `DB_HOST`, `DB_DATABASE`, `DB_USERNAME`, `DB_PASSWORD` from the Forge database |
| `LOG_LEVEL` | `warning` |
| `CSP_ENFORCED` | `false` at first: browsers only mention in their console what the Content-Security-Policy would block. `true` once nothing is mentioned any more. |
| `SESSION_DRIVER` | `redis` |
| `SESSION_SECURE_COOKIE` | `true` |
| `CACHE_STORE` | `redis` |
| `QUEUE_CONNECTION` | `redis` |
| `REDIS_CLIENT` | `phpredis` |
| `RELAY_PUBLIC_URL` | empty, so that browsers use `/console` on `APP_URL` (see nginx below) |
| `RELAY_LISTEN` | `127.0.0.1:6006` unless another app on the server uses that port. Any free port will do; use the same one in nginx. |
| `MAIL_MAILER` | `resend` |
| `RESEND_API_KEY` | a sending-access API key from the Resend dashboard |
| `MAIL_FROM_ADDRESS` | an address on a domain verified in Resend, e.g. `noreply@<your domain>` |

`APP_URL` must be the exact public `https://` address: passkeys are bound to its host name, links in invitation and
password-reset emails are built from it, and the relay only accepts consoles from it. The app refuses requests that name
any other host.

In production the app requires strong passwords (12+ characters, mixed case, numbers, symbols, not found in known
breaches). See `AppServiceProvider::configureDefaults()`.

## Mail

Invitations and password resets are the only mail the app sends, through [Resend](https://resend.com) using the
`resend/resend-laravel` package. In Resend, add and verify the sending domain (it gives you the DNS records to add),
then create an API key with sending access. To check delivery after deploying:

```bash
php artisan tinker --execute="Mail::raw('Test from SDRTrunk Web Console', fn (\$m) => \$m->to('you@example.com')->subject('Mail test'));"
```

The package's webhook route is turned off (`RESEND_ROUTES` defaults to `false` in `config/resend.php`); nothing in
the app consumes delivery events.

## Deploy script

Forge's default Laravel deploy script with asset building, roughly:

```bash
cd $FORGE_SITE_PATH
git pull origin $FORGE_SITE_BRANCH

$FORGE_COMPOSER install --no-dev --no-interaction --prefer-dist --optimize-autoloader

npm ci
npm run build

$FORGE_PHP artisan migrate --force
$FORGE_PHP artisan optimize

# Forge starts these again with the new code
$FORGE_PHP artisan horizon:terminate
$FORGE_PHP artisan console:relay-restart

( flock -w 10 9 || exit 1
    echo 'Restarting FPM...'; sudo -S service $FORGE_PHP_FPM reload ) 9>/tmp/fpmlock
```

Node is used only to build the front-end assets during deployment. Nothing on the server runs on Node.

## First administrator

Registration is disabled. After the first deploy, create the first admin on the server:

```bash
php artisan users:create-admin
```

Further users are invited from **Administration → Users**. Invitation links last 7 days; an admin can resend one.

## Background processes

| Process | Command |
|---|---|
| Scheduler | Forge scheduler (`php artisan schedule:run` every minute). Collects Horizon's graphs, and deletes uploaded files that were left behind. |
| Horizon | Forge daemon: `php artisan horizon`. Runs the queued jobs, among them the password-reset emails; admins can see it at `/horizon`. |
| Relay | Forge daemon: `php artisan console:relay`. Without it the consoles stay on "Connecting…". |

Reverb is not needed: nothing uses it yet.

## nginx

The relay listens on `127.0.0.1:6006`, or on what `RELAY_LISTEN` says, and nginx terminates TLS for it. Add to the site's
nginx configuration:

```nginx
# Operator consoles
location = /console {
    proxy_http_version 1.1;
    proxy_set_header Host $host;
    proxy_set_header Upgrade $http_upgrade;
    proxy_set_header Connection "upgrade";
    proxy_set_header X-Real-IP $remote_addr;
    proxy_set_header X-Forwarded-For $proxy_add_x_forwarded_for;
    proxy_set_header Scheme $scheme;
    proxy_read_timeout 3600;
    proxy_connect_timeout 60;
    proxy_send_timeout 3600;
    proxy_pass http://127.0.0.1:6006;
}
```

To check it, open https://&lt;your domain&gt;/console in a browser. The relay's empty answer (403) is right; a 404 page of
the app means that nginx doesn't pass the path on, 502 that the relay isn't running, and 401 that another app
has the port.

## Link to sdrtrunk

The relay connects out to sdrtrunk's web server, so nginx is not involved. The VPS needs a private link to the radio
machine, such as WireGuard, ZeroTier or an SSH reverse tunnel. Never open sdrtrunk's web server to the internet. See
[design.md §5](design.md#5-connecting-to-sdrtrunk).

## Local development

```bash
composer setup                    # install, .env, key, migrate, build assets
php artisan migrate:fresh --seed  # admin@example.com and operator@example.com, password "password"
composer dev                      # local development servers
composer test                     # Pint, PHPStan and Pest, as CI runs them
```

Mail goes to the log (`storage/logs/laravel.log`) by default, which is where to find invitation links locally.
