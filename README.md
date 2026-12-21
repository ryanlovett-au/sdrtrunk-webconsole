# SDRTrunk Web Console

A multi-operator, browser-based radio console for [sdrtrunk](https://github.com/DSheirer/sdrtrunk). This
Laravel application connects to the web API of an unmodified sdrtrunk, and relays its calls and Opus audio live to
each operator according to their own console layout.

Status: phase 0 (application skeleton: sign-in, admin and operator roles, invitations).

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
