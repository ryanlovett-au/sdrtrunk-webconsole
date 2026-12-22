# SDRTrunk Web Console

A multi-operator, browser-based radio console for [sdrtrunk](https://github.com/DSheirer/sdrtrunk). This
Laravel application connects to the web API of an unmodified sdrtrunk, and relays its calls and Opus audio live to
each operator according to their own console layout.

Status: phase 4. The console plays live calls, with a card for every talkgroup that has its own volume, speaker and
mute, an activity log and the state of sdrtrunk's channels. Encrypted calls are shown too. Operators arrange the cards in
layouts of their own. An admin can set up a remote sdrtrunk with a configuration exported from the desktop Radio Console.

| Topic | Doc |
|---|---|
| Architecture, protocols and phases | [docs/design.md](docs/design.md) |
| Messages between the console page and the relay | [docs/protocol.md](docs/protocol.md) |
| Forge deployment and local development | [docs/deployment.md](docs/deployment.md) |

## Quick start

```bash
composer setup
php artisan migrate:fresh --seed
composer dev
```

Sign in as `admin@example.com` with password `password`. Run `composer test` for the same checks CI runs.

To work without a radio, run these as well, each in its own terminal:

```bash
php artisan console:simulate   # a stand-in for sdrtrunk that plays recorded calls
php artisan console:relay      # the process between sdrtrunk and the console pages
php artisan queue:work
```

Then add an sdrtrunk under **Administration → sdrtrunk** with the address `http://127.0.0.1:8091` and the token
`simulator`. A real sdrtrunk needs a build with the web API, which is newer than version 1.1.0.

## Credits

The logo and icons (`public/favicon.ico`, `public/favicon-32.png`, `public/apple-touch-icon.png` and
`public/images/sdrtrunk-icon-*.png`) are sdrtrunk's, by Dennis Sheirer, taken from
[sdrtrunk](https://github.com/DSheirer/sdrtrunk) (`src/main/resources/images/sdrtrunk`), which is licensed under the
GNU General Public License v3.0. This project is not part of sdrtrunk.
