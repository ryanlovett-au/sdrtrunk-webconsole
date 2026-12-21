# SDRTrunk Web Console

A multi-operator, browser-based radio console for [sdrtrunk](https://github.com/DSheirer/sdrtrunk). This
Laravel application connects to the web API of an unmodified sdrtrunk, and relays its calls and Opus audio live to
each operator according to their own console layout.

Status: phase 1. The app connects to sdrtrunk, stays connected and copies its talkgroups. The console itself (live
calls, then audio) comes in phases 2 and 3.

| Topic | Doc |
|---|---|
| Architecture, protocols and phases | [docs/design.md](docs/design.md) |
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
php artisan console:relay      # the process that stays connected to sdrtrunk
php artisan queue:work
```

Then add an sdrtrunk under **Administration → sdrtrunk** with the address `http://127.0.0.1:8091` and the token
`simulator`. A real sdrtrunk needs a build with the web API, which is newer than version 1.1.0.
