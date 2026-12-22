# SDRTrunk Web Console

A radio console in the browser for [sdrtrunk](https://github.com/DSheirer/sdrtrunk), for several operators at once.
Each operator signs in with their own account, arranges talkgroups the way they like, and hears live calls from an
unmodified sdrtrunk running on a radio machine somewhere else.

![The console: talkgroup cards in groups, the channels sdrtrunk is running and the activity log](docs/images/console.jpg)

The app talks to sdrtrunk only through its web API, so sdrtrunk needs no changes or plugins. sdrtrunk does the decoding
and encodes each call's audio as Opus. A relay process passes the calls and audio on to every console that wants them.

## Features

### For operators

- A card for each talkgroup with its state (receiving, hang time, encrypted), who is talking, and recent talkers.
- Volume, mute and left / both / right speaker for each card, and for a whole group at once.
- Several calls play at the same time, mixed in the browser.
- A beep when a talkgroup that is normally encrypted carries a call in the clear.
- An activity log of the calls on the console, or of all traffic.
- The channels sdrtrunk is running, and whether they have a signal.
- Layouts of their own, made by dragging groups and talkgroups around. Settings are kept in the account, so they
  follow the operator to another computer.

![The layout editor](docs/images/layout-editor.jpg)

### On a phone

<img src="docs/images/phone.jpg" alt="The console on a phone" width="300" align="right">

The console works on a phone too, as a compact view for listening:

- One chip for each sdrtrunk with a single status dot, instead of every channel.
- A layout picker. Layouts are edited on a computer.
- Settings of their own. All of an operator's phones share one set and all of their computers another, so card
  volumes, sides, mutes and collapsed groups can differ between the two. A phone starts with the computers' settings.
- The sound asks to keep playing when the screen locks. On an iPhone that needs iOS 17.5 or later, and it pauses other
  apps' audio while the console plays.

<br clear="right">

### For admins

- Users, invited by email, with the admin or operator role. Passkeys and two-factor authentication are built in.
- The sdrtrunk installations to listen to, with a connection test and live status.
- A talkgroup editor that works like a spreadsheet: type, copy and paste with Excel or Google Sheets, fill down,
  undo, then save to sdrtrunk.
- Talkgroups imported from a table copied from [RadioReference](https://www.radioreference.com).
- A configuration exported from the desktop Radio Console, sent to a remote sdrtrunk.

![The talkgroup editor with imported talkgroups waiting to be saved](docs/images/talkgroup-editor.jpg)

![Importing talkgroups from RadioReference](docs/images/radioreference-import.jpg)

### Several sdrtrunks

One console can listen to several sdrtrunks. Those that listen to different sites of the same radio system are given
the same **radio system**. Their talkgroups then appear once, and a call that more than one site hears plays once.
If the site it is playing from loses the call, another site carries on from the same point. sdrtrunks of different
radio systems are kept apart and labelled with their system.

![Two sdrtrunks listening to sites of one radio system](docs/images/sdrtrunk-admin.jpg)

## How it works

```
radio machine                       server                                browsers
┌──────────────┐  web API over a   ┌─────────────────────────────────┐   ┌──────────────┐
│   sdrtrunk   │◄──private link────┤ relay (console:relay)           ├──►│ console page │
│ (unmodified) │  calls, events,   │   one connection per sdrtrunk   │   │ console page │
└──────────────┘  Opus audio       │ Laravel app: accounts, layouts, │   │      …       │
                                   │   admin pages, talkgroups       │   └──────────────┘
                                   └─────────────────────────────────┘
```

- The **Laravel app** serves the pages, keeps users, layouts and a copy of sdrtrunk's aliases, and runs background
  jobs with Horizon.
- The **relay** is a long-running PHP process (ReactPHP). It holds one WebSocket connection to each sdrtrunk, works
  out which talkgroups each call is for, and sends each browser only the calls and audio of its own cards.
- The **browser** decodes Opus in WebAssembly and mixes the calls with the Web Audio API. Nothing is recorded on the
  server.

More detail is in [docs/design.md](docs/design.md) (architecture and decisions), [docs/protocol.md](docs/protocol.md)
(messages between the page and the relay) and [docs/deployment.md](docs/deployment.md) (hosting).

## Requirements

- **sdrtrunk** with its web API: a nightly build newer than version 1.1.0. Give this app its own sdrtrunk account
  with the **Operator** role and an API token with `playlist.read`, `playlist.write`, `events.read` and
  `audio.listen`. Without `playlist.write`, everything works except editing talkgroups.
- A **private link** between the server and the radio machine, such as WireGuard, ZeroTier or an SSH tunnel.
  **Never open sdrtrunk's web server to the internet.**
- **Server:** PHP 8.4, MySQL 8 and Redis 6.2 or newer, served over HTTPS (browsers only allow the audio features the
  console needs on secure pages). Node is only needed to build the assets.
- **Browsers:** a current Chrome, Edge, Firefox or Safari, on a computer or a phone.

## Quick start

To run it locally without a radio:

```bash
composer setup                     # install, .env, key, migrate, build assets
php artisan migrate:fresh --seed   # creates admin@example.com and operator@example.com
composer dev                       # the web server, queue and Vite
```

Then, each in its own terminal:

```bash
php artisan console:simulate   # a stand-in for sdrtrunk that plays recorded calls
php artisan console:relay      # the process between sdrtrunk and the console pages
```

Sign in as `admin@example.com` with the password `password`. Under **Administration → sdrtrunk**, add the address
`http://127.0.0.1:8091` with the token `simulator`, then open **Console** and turn the sound on.

`composer test` runs the same checks as CI: Pint, PHPStan, the TypeScript tests and Pest.

## Deployment

The app runs on an ordinary Laravel host: nginx, PHP-FPM, MySQL and Redis, with the relay and Horizon kept running by
supervisor. [docs/deployment.md](docs/deployment.md) covers the environment, the deploy script, nginx for the relay's
WebSocket, and the private link to sdrtrunk.

## License

Copyright (C) 2026 Ryan Lovett.

This program is free software: you can redistribute it and/or modify it under the terms of the GNU General Public
License as published by the Free Software Foundation, either version 3 of the License, or (at your option) any later
version. It is distributed in the hope that it will be useful, but WITHOUT ANY WARRANTY; without even the implied
warranty of MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE. See [LICENSE](LICENSE) for the full text.

## Credits

The logo and icons (`public/favicon.ico`, `public/favicon-32.png`, `public/apple-touch-icon.png` and
`public/images/sdrtrunk-icon-*.png`) are sdrtrunk's, by Dennis Sheirer, taken from
[sdrtrunk](https://github.com/DSheirer/sdrtrunk) (`src/main/resources/images/sdrtrunk`), which is licensed under the
GNU General Public License v3.0. This project is not part of sdrtrunk.

The screenshots show the simulator's made-up demo data.
