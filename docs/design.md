# SDRTrunk Web Console — Design

Status: phases 0 to 4 are built, except for the clear audio alert. Revised 2026-12-21 to run on an **unmodified sdrtrunk**, using the web API that upstream
added in December 2026. The earlier design needed a custom module inside sdrtrunk.

Repository: `ryanlovett-au/sdrtrunk-webconsole` on GitHub.

## 1. Goal

Give several operators a dispatch-style radio console in a browser, over the internet. sdrtrunk runs on a machine
with a radio and does what it already does. This Laravel application connects to sdrtrunk's own web API, serves the
console UI, and relays live calls and audio to each operator according to their own layout.

Nothing is added to or changed in sdrtrunk. Setting it up means turning on its web server and creating an API token.

## 2. Decisions

| Topic | Decision |
|---|---|
| Split | sdrtrunk decodes and encodes audio; this app handles users, layouts, the talkgroup directory and live distribution. |
| sdrtrunk changes | **None.** The app is an ordinary client of sdrtrunk's web API. No fork, plugin or extra program on the radio machine. |
| Users | Several operators, each with their own login and their own layouts. One organisation, no teams. Roles: **admin** and **operator**. |
| Exposure | This app is internet facing from the first release, with TLS and logins. sdrtrunk itself is never exposed to the internet. |
| Connection direction | The relay connects to sdrtrunk over a private link (§5). The radio machine needs no open internet ports. |
| Transport | WebSockets: sdrtrunk ↔ relay, and relay ↔ browser. No WebRTC. |
| Audio codec | Opus, encoded by sdrtrunk and decoded in the browser. The relay forwards packets and never touches audio. |
| Mixing | In the browser. Volume, pan and mute are per operator and change instantly. |
| Relay | A long-running PHP process inside this Laravel app (`php artisan console:relay`), built like the OMS device server on ReactPHP. |
| Reverb | Kept for app-level live updates (sdrtrunk online/offline, directory changes, layout saved on another device). It does not carry console traffic or audio. |
| What gets decoded | sdrtrunk decides, using its own settings (§8). Operators' layouts do not change what it decodes. |
| Hot path | Nothing per audio frame touches MySQL or Redis. The relay keeps live state in memory. |
| Recording / replay | Not planned here. Audio is live only and never stored by this app. |
| Per-user talkgroup permissions | Roadmap. In the first release every operator may hear every talkgroup. |
| Hosting | Private VPS managed by Laravel Forge: nginx, MySQL, Redis, supervisor, Horizon, Reverb. The domain is chosen at first deployment. |
| Console page | Alpine (bundled with Livewire) for UI state, plus TypeScript modules for the protocol client, audio engine and meters. |

## 3. Architecture

```
  ┌───────────────────────────────────────────┐
  │ Radio machine                              │
  │   sdrtrunk (stock), web server turned on   │
  │     · /api/v1/ws   calls, live Opus audio  │
  │     · /api/v1/…    aliases, channels       │
  └──────────────────▲────────────────────────┘
                     │ private link (WireGuard, ZeroTier or an SSH reverse tunnel)
                     │ Authorization: Bearer <sdrtrunk API token>
  ┌──────────────────┴───────────────────────────────────────────────────┐
  │ VPS (Forge)                                                           │
  │                                                                       │
  │  nginx :443 ──┬─► PHP-FPM: Laravel (Livewire UI, HTTP API)            │
  │               ├─► 127.0.0.1:6006  console:relay (ReactPHP)            │
  │               │      · /console   operators' browsers                 │
  │               │      · client of each sdrtrunk's /api/v1/ws           │
  │               └─► 127.0.0.1:6005  Reverb (app-level events)           │
  │                                                                       │
  │  Redis: relay control channel, console tickets, queues, cache         │
  │  MySQL: users, sdrtrunk connections, talkgroup directory, layouts     │
  │  Horizon: directory sync and other jobs dispatched by the relay       │
  └──────────────────────────────────────────────────────────────────────┘
                     ▲
                     │ wss://console.example.com/console  (one-time ticket)
  ┌──────────────────┴───────────────────────┐
  │ Operator's browser                        │
  │   Console page (Blade + Alpine + TS)      │
  │     · protocol client                     │
  │     · Opus decode (WebCodecs / WASM)      │
  │     · AudioWorklet mixer: gain, pan, mute │
  │   Layout and directory over HTTP          │
  └──────────────────────────────────────────┘
```

### Components

| Component | Runs as | Purpose |
|---|---|---|
| Laravel app | PHP-FPM | Login (Fortify, 2FA), admin pages, layout editor, talkgroup directory, console ticket endpoint |
| `console:relay` | supervisor daemon | Connects to each sdrtrunk, accepts browsers, routes call events and audio by talkgroup |
| Reverb | supervisor daemon (Forge) | Broadcasts app-level model changes to Livewire pages |
| Horizon | supervisor daemon (Forge) | Runs jobs: directory sync, connection status persistence |

### Why keep a relay

A browser could talk to sdrtrunk directly, but then every operator would need a path to the radio machine and an
account in sdrtrunk, and each listener would use its upload bandwidth. The relay takes each call once and distributes
it from the VPS. It also gives the console what sdrtrunk's own web pages do not have: talkgroup cards, layouts per
operator, and several calls mixed at the same time.

### What we take from OMS

OMS, another app of the same author, already runs this kind of daemon for its device agents. We copy, adapting names:

- `app/Console/Commands/WebSocketServer.php`: raw ReactPHP socket server, RFC 6455 handshake via `ServerNegotiator`,
  `MessageBuffer` frame parsing, ping/pong handling. Used for `/console`.
- Handshake rate limiting per source IP, using the `X-Real-IP` that nginx sets. A browser can add its own entries to
  `X-Forwarded-For`, but can't choose this one.
- Heartbeat every 30 s and a reaper that drops connections silent for 90 s.
- Laravel → daemon commands over a Redis pub/sub channel, subscribed with a lazy `clue/redis-react` client, with the
  phpredis key prefix handled.
- Reconnect with exponential backoff (2 s to 60 s, ±25 % jitter), here for the connections to sdrtrunk.
- nginx and Forge layout from OMS `docs/deployment-modes.md`.

### Where we differ from OMS

1. **Browsers connect to the relay.** In OMS browsers only use Reverb. Here the console page connects to `/console`
   on the relay, with JSON events and binary audio on one socket so audio and metadata stay in step.
2. **The relay is also a WebSocket client**, of sdrtrunk (`ratchet/pawl` on the same event loop).
3. **No database access in the event loop's hot path.** The OMS device server runs Eloquent queries inside the loop,
   which is fine for a status message every 30 s but would stall audio for every listener. The relay keeps live
   state in memory. Low-rate writes (directory sync, online/offline) are dispatched as Horizon jobs; a queue push is
   a short local Redis write, acceptable at that rate. Per-frame work never touches Redis or MySQL.
4. **The console page is not Livewire.** It updates many times a second and drives browser audio, so it is a
   client-side module mounted in a Blade page. Livewire is used for everything else.

## 4. Domain model

```
User (role: admin | operator)
  └── ConsoleLayout (many per user; one JSON document each)

Instance (one sdrtrunk to connect to)
  └── Talkgroup (directory entry, one per sdrtrunk alias that has a talkgroup)
```

| Table | Key columns |
|---|---|
| `users` | starter kit columns, `role`, `activated_at` (set when the invitation is accepted), `disabled_at` |
| `invitation_tokens` | like Laravel's `password_reset_tokens`, but apart from it: accepting an invitation signs in at once, so a password reset token must not work there, nor an invitation for an account that is in use |
| `instances` | `id` (uuid7), `name`, `radio_system` (the same for the sdrtrunks that listen to sites of one radio system), `url`, `api_token` (encrypted), `enabled`, `status` (online / offline / rejected), `status_detail`, `last_seen_at`, `sdrtrunk_version` |
| `talkgroups` | `id` (uuid7), `instance_id`, `alias_id` (sdrtrunk's alias id), `alias_list`, `name`, `alias_group`, `color`, `icon`, `identifiers` (JSON: the alias's talkgroups and ranges as sdrtrunk sends them), `numbers` (the same as text), `removed_at`, `normally_encrypted`, `encrypted_streak`, `clear_streak`, `encryption_observed_at` (what the relay learned for the clear audio alert) |
| `console_layouts` | `id`, `user_id`, `name`, `columns` (JSON: width of each column, in cards), `groups` (JSON: id, name, column, talkgroup ids) |

- **Talkgroups are sdrtrunk aliases.** The directory is a copy of what `GET /api/v1/aliases` returns. sdrtrunk stores
  the alias id in the playlist, so it survives restarts.
- **Removed aliases are kept** (`removed_at`) so cards that refer to them show as unlinked rather than vanishing. If
  an alias comes back under a new id, for example after loading another playlist, it is matched again by alias list,
  name and talkgroup. An alias with a known id but both another name and other talkgroups is a different alias, from
  another playlist, and gets its own entry.
- **A layout has columns of groups of cards.** A talkgroup is on it once. Without a layout of their own, operators get
  the standard one: every talkgroup, in groups that fit themselves to the screen. A talkgroup that sdrtrunk no longer
  has keeps its place in the layout, but isn't shown.
- **How an operator set the cards is kept apart from the layouts** (`users.console_settings`: volume, side and mute of
  each card, muted and collapsed groups, the layout in use), so it is the same in every layout and browser. Phones have
  their own (`users.console_phone_settings`), shared by all of the operator's phones, as the rest is by all of their
  computers. A phone is a browser that says `Mobi` in its user agent, so tablets count as computers. A phone starts
  with the computers' settings and keeps its own from its first change. A phone picks a layout but doesn't edit one. A group's
  L/B/R buttons set the side of all of its cards at once, and show which side when they all agree. Its speaker button
  opens its mute and its volume (`groupVolumes`), which turns each of its cards down by that much, so at 100% nothing
  changes and a card is never louder than its group. The page
  sends only what changed, so that two browsers don't undo each other's, and reads it again when the operator comes
  back to the page. The sound button, overall volume and the activity log stay with the browser.
- **Desktop console layouts can be imported.** Each card in a `.console.json` file carries a signature (alias list,
  alias name, protocol, talkgroup), which is matched to the directory. Its alias UUID is not used, because stock
  sdrtrunk does not have one.
- **Importing a configuration:** an admin can upload the zip that the Radio Console build of sdrtrunk exports. The
  playlist is added to the remote sdrtrunk under a new name through its web API and made active, the tuner settings
  go to the one tuner of the same type (never its frequency correction or bias-T), and the console layout is kept with
  the instance (`console_layout`). The next sync links its cards to talkgroups by their signatures. Preferences in the
  zip belong to the other computer and are ignored.
- **Changing sdrtrunk needs an admin token,** which is typed in for each import and never stored. The stored token can
  listen and edit the active playlist, for the Talkgroups page. A break-in at the public server would therefore also
  give control over the playlist, which includes aliases that run a program of the radio machine. A token without
  `playlist.write` avoids that, at the cost of the Talkgroups page being read only.
- Talkgroups without an alias are not in the directory in the first release (roadmap).

## 5. Connecting to sdrtrunk

### Setting it up

1. In sdrtrunk, turn on the web server (Settings, or start it with `--web`).
2. Create an account with the **Operator** role for this app. Sign in to sdrtrunk's web page as it once and set its
   password: sdrtrunk refuses the account's tokens until its temporary password is replaced. Then create an API token
   for it, limited to `playlist.read`, `playlist.write`, `events.read` and `audio.listen`: enough to listen and to edit
   aliases on the Talkgroups page, but not to manage sdrtrunk's users or settings. Without `playlist.write` (for example
   with the **Listener** role) everything works except that the Talkgroups page is read only.
3. Make the web server reachable from the VPS over a private link.
4. In this app, an admin adds it under **Administration → sdrtrunk** with the address and token. The app tests the
   connection before saving.

sdrtrunk can also run without its desktop window (`--headless`), so the radio machine does not need a screen.

### Private link

sdrtrunk's web server listens on `127.0.0.1:8080` by default. It must not be opened to the internet. Options:

| Option | sdrtrunk listens on | Notes |
|---|---|---|
| WireGuard, ZeroTier or similar | the private network address | Recommended. Works behind NAT and reconnects by itself. |
| SSH reverse tunnel (`ssh -R`) kept alive as a service | `127.0.0.1` (default) | Nothing to install on either side, and sdrtrunk's setting stays at its default. |
| Same network | the LAN address, with sdrtrunk's TLS turned on | When this app is hosted next to the radio. |

The first two encrypt the traffic themselves, so plain HTTP inside them is acceptable. sdrtrunk logs a warning when
it listens on a network address without TLS.

### Credentials

The API token has to be sent to sdrtrunk, so it is stored encrypted (Laravel's `encrypted` cast) rather than hashed.
It is never shown again after saving and never logged. An admin replaces it by pasting a new one. When sdrtrunk
rejects a token, the instance shows **Token refused** with the reason. The relay then tries only every 5 minutes, in
case it is put right in sdrtrunk, and at once when an admin saves a new token.

## 6. What the relay uses from sdrtrunk

Checked against upstream sdrtrunk `d7fb6111` (2026-12-20). Everything here is sdrtrunk's published `/api/v1`, which
also documents itself at `/api` on a running sdrtrunk.

The web API was merged after version 1.1.0 was tagged, so until the next release it needs a **nightly build**.

### HTTP (called from Horizon jobs)

| Request | Used for |
|---|---|
| `GET /api/v1/system` | connection test, sdrtrunk version |
| `GET /api/v1/aliases` | directory sync, 500 per page |

### WebSocket `/api/v1/ws` (held open by the relay)

Opened with `Authorization: Bearer <token>`. The relay sends `{"op": "subscribe", "sub": n, "topic": …, "params": {…}}`.
One connection per instance is enough.

| Topic | Gives |
|---|---|
| `calls` | a snapshot of active calls, then `call.started`, `call.updated`, `call.ended`, `call.removed` |
| `audio.live` | `audio.start` and `audio.end` for each call, with binary Opus frames between them |
| `events` | every decode event. Only encrypted calls are used, see below |
| `channels.status` | state of every channel: frequency, decoder and state (for example `CONTROL`, `CALL`, `ENCRYPTED`) |
| `playlist` | alias changes, and `playlist.reloaded` after a large change; triggers a directory sync |

- A call carries `callKey`, `protocol`, `system`, `site`, `frequency`, `timeslot`, `to` and `from` (number, formatted
  text, alias name), `patchedTalkgroups`, `aliasList`, `talkerAlias`, `encrypted` and `duplicate`.
- **Encrypted calls come from `events`.** On P25 phase 1 and others, sdrtrunk only reports what it can turn into audio
  as a call. An event has no end: it stops being updated, after which the relay ends the call. Where sdrtrunk reports an
  encrypted call both ways, the one from `calls` is used. Events don't always say which alias list applies; then the
  number has to belong to one talkgroup only.
- `audio.end` can arrive before `call.ended`.
- `callKey` is only unique while sdrtrunk keeps running, so the relay gives each call its own id.
- sdrtrunk leaves out duplicate calls unless asked, which is what we want.
- An audio frame is a 20-byte little-endian header (version, kind, subscription id, `callKey`, sequence) followed by
  one 20 ms Opus packet, 8 kHz mono, 16 kbps.
- The relay subscribes to `audio.live` only while at least one operator is listening. sdrtrunk does not encode audio
  when nobody is subscribed.
- Nothing that one sdrtrunk sends may end the relay, which serves all of them. An error while reading what arrived ends
  only that connection, as does a message over 512 KB or more than 4 MB in 10 seconds; it is then tried again like any
  lost connection. Texts and times are cut to what is reasonable, and an sdrtrunk has at most 500 calls going on.
- sdrtrunk closes a client that falls too far behind with code 4008, and one whose token is no longer valid with
  4001. The relay reconnects after the first and marks the instance rejected after the second.

### Finding the talkgroup of a call

Calls carry the alias **name** and list but not the alias id. The relay therefore keeps an index of the directory in
memory, by alias list, protocol and talkgroup value, including ranges, and looks up the `to` number and each patched
talkgroup. The order is the same as sdrtrunk's own: a fully qualified address only matches a fully qualified alias;
otherwise a DMR alias limited to the call's timeslot, then an exact value, then a range. A call can match several
talkgroups when talkgroups are patched together.

### Several sites of one radio system

sdrtrunks that are given the same radio system listen to different sites of it, and each has its own directory. On one
radio system a talkgroup is the same everywhere, so:

- A call that one of them hears is also looked up in the directories of the others, in any alias list, and is for the
  talkgroups it finds there too. A card for the talkgroup of either site shows it.
- A talkgroup that their directories have with the same talkgroups is one talkgroup on the console: the default layout
  and the layout editor show one of them, from the sdrtrunk that comes first by name.
- A talkgroup has one call at a time, so a call that another of them reports to the same talkgroup, starting within 2
  seconds of the call (or while it goes on), is the same call when the radio that talks isn't a different one. It is
  shown once, and lasts until no site hears it any more.
- Its audio comes from the site that sent some first. When that site is quiet for half a second, another site takes
  over from where the audio got to. Where it got to is reckoned from when each sdrtrunk says the call started and the
  number of each 20 ms packet, so the clocks of the radio machines have to be right (NTP).

sdrtrunks without a radio system, or with different ones, are kept apart: their talkgroups and calls are their own.
Talkgroups are still edited in the directory of each sdrtrunk.

### Keeping up with upstream

The web API is new and may change. To keep that contained:

- All knowledge of it lives in one namespace, `App\Sdrtrunk`, which turns its messages into our own objects.
- Unknown message types and fields are ignored.
- Real messages captured from sdrtrunk are kept for the tests and the simulator. Capturing them again from a newer version shows
  what changed.

## 7. Console protocol (browser ↔ relay)

Endpoint `wss://<host>/console`, JSON messages plus binary audio on one WebSocket. This protocol is ours, so changes in
sdrtrunk's API do not reach the browser code. It is described in [protocol.md](protocol.md): connecting with a one-time
ticket, subscribing to the talkgroups on the layout, and what the relay sends. The layout and the directory are loaded
and saved over normal HTTP, not over the relay.

sdrtrunk sends one message per 20 ms packet: 50 a second for each call. Passing each one on separately to every
listener would be the relay's biggest cost, so it collects the packets of a call for up to 40 ms and sends them
together. The message is built once per call and sent unchanged to every listener.

## 8. What sdrtrunk decodes

Unmodified sdrtrunk follows every call it can. The earlier design had the relay tell sdrtrunk which talkgroups
operators were listening to, so that it skipped the rest. That needs a change inside sdrtrunk, so it is dropped.

What this means:

- **Better for operators.** All activity is visible, and adding a card or unmuting one takes effect immediately, even
  in the middle of a call.
- **More work for the radio machine.** On a busy system it can run out of traffic channels and miss calls, including
  ones someone wanted.
- **sdrtrunk's own settings are the control.** In sdrtrunk, set an alias to **Do Not Follow** to stop it using a
  channel. Talkgroups with no alias are always followed.
- **Do Not Monitor silences the web console too.** sdrtrunk sends no live audio for aliases with that priority.

If missed calls turn out to be a problem, the relay could set Do Not Follow through sdrtrunk's API (roadmap). That
still needs no change to sdrtrunk, but it needs a token that can edit the playlist.

## 9. Browser audio

- **Turn sound on:** browsers block audio until the operator clicks or types something on the page. When the sound was
  on during the last visit, the first click or key anywhere turns it on again.
- **Decoding:** WebCodecs `AudioDecoder` where the browser has it for Opus; otherwise the WebAssembly `opus-decoder`,
  which is only downloaded then. One decoder per call.
- **Mixer** (`mixer.ts`, run by an AudioWorklet): one voice per call, per-card volume, L / Both / R, mute, voices on the
  same side added up, soft limiter, and level meters about 20 times a second. Its rules are those of the desktop
  console's `ConsoleVoice`, `VoiceGain` and `SoftLimiter`.
- **Jitter buffer:** each call starts playing once 800 ms is buffered, and again after it ran dry. With more than 3 s
  waiting it skips ahead. Measured with NBFM from a recording, sdrtrunk delivers audio in bursts about 310 to 340 ms
  apart. P25 adds to that, as it comes in blocks of 180 ms, and so does the network: with 400 ms, real calls broke up.
- **Fades:** the sound fades in and out over 5 ms wherever it starts or stops, because a cut is heard as a click.
- **Gaps:** the activity log says how many times the sound of a call was interrupted in this browser. Without gaps, bad
  sound comes from further back: the radio signal, or sdrtrunk's decoding.
- **Patches:** a call to patched talkgroups plays once, with the settings of the first of its cards that isn't muted.
- **Clear audio alert:** a call in the clear on a talkgroup that is normally encrypted plays two rising tones (880 then
  1320 Hz, 120 ms each, as on the desktop) once, on the speakers of its card even when the card is muted, and its card
  gets a red border and a CLEAR status. The relay learns which talkgroups are normally encrypted, as the desktop console
  does (3 encrypted calls in a row, forgotten after 5 in the clear), so that every browser agrees and nothing is lost
  while no browser is open; a queued job keeps it in `talkgroups`. There is no Always / Never override yet.
- **Phones:** a phone stops the sound of a page when its screen locks, unless the page plays as media would. The page
  asks for a playback audio session (Safari's `navigator.audioSession`, which also keeps the silent switch from muting
  it), and on a touch screen sends the mix through an `<audio>` element, which shows on the lock screen with a pause
  button. When the page is back in front, sound that the phone stopped starts again. On a phone the channels are one
  row with each sdrtrunk's name and state (receiving when any of its channels is), and layouts are edited on a bigger
  screen.
- HTTPS is required for AudioWorklet and WebCodecs; production is always TLS. `localhost` is the only plain-HTTP
  exception.

## 10. UI

- **Admin:** users (invite, role, disable), sdrtrunk instances (add, test, replace token, radio system, disable, status).
- **Talkgroup editor** (admins, Administration → Talkgroups): sdrtrunk's aliases as a spreadsheet, as in the desktop
  console's alias sheet: alias list, group, name, protocol, talkgroups, colour, icon, listen, record and stream. Arrow
  keys, typing over a cell, copy and paste with Excel and Google Sheets (pasting past the last row adds aliases), fill
  down, delete, undo and redo. Nothing changes in sdrtrunk until Save, which sends each alias only the columns that
  changed, with the version it was read at, so that edits made elsewhere aren't undone; what sdrtrunk refuses is
  explained on its row. Identifiers without a column (radio ids, other kinds of talkgroup) and alias actions are kept.
  Rows are read from sdrtrunk whenever the page opens, and only the rows in sight are drawn, so long playlists stay
  quick.
- **Importing from RadioReference:** a talkgroup table copied from RadioReference.com, pasted into the sheet or into
  the import dialog, is read as the desktop console reads it (header rows, category headings, or rows recognised by
  decimal, hex and mode) and previewed: alias list, protocol, name from the description or alpha tag, group from the
  tag or category, existing talkgroups skipped or updated, encrypted ones (E) imported, imported as Do not monitor or
  skipped. The result goes into the sheet as one step that undo takes back, and to sdrtrunk on Save. The tag becomes
  the alias group, which is also the console group of the standard layout.
- **Standard layout:** everyone starts with the same one: a card for every talkgroup, grouped by the alias
  groups in sdrtrunk. The groups of an imported desktop console come first. Each operator can collapse groups, which then list only their busy talkgroups, as the desktop console does.
- **Layout editor:** on the console page itself, while calls go on. It shows the columns as the console does: they wrap the same
  way, and a column never grows by a whole card, so its width in cards is what it shows. Groups are dragged by their
  title bar into a column or under another group (**Add column** makes an empty one); nothing moves until the group is
  let go, and a line shows where it will go. Talkgroups are dragged between groups, one or several at a time. For
  the keyboard, a group's handle takes the arrow keys, and selected talkgroups have a "Move to" list.
- **Visual design:** the desktop console's direction C (dense group columns, channel strip, activity log) with the
  icon mute button and the L/B/R segmented control. Mockups: https://claude.ai/artifact/RbFMWcUYnqkm8DfLkdYwRV
- **Channel strip:** shows what `channels.status` gives: name, system, site, frequency and state. The extra detail in
  the desktop console, such as NAC and decoded site, is not in sdrtrunk's channel status.
- The console page must work on a tablet; a phone layout is roadmap.

## 11. Deployment

- Forge site with Let's Encrypt. nginx adds `location /console` proxying to `127.0.0.1:6006` with the WebSocket
  upgrade headers, `X-Forwarded-For`, and a read timeout above the 30 s heartbeat. The ticket endpoint
  `/console/ticket` stays with PHP-FPM, so the location must match `/console` exactly, and the console page itself is
  served from another path.
- Forge daemons: `php artisan console:relay`, Horizon, Reverb.
- The private link to the radio machine (§5) is set up on the VPS outside Forge.
- The deploy script restarts the relay. It and the browsers reconnect automatically.
- One relay process holds all live state. Ten calls at once to 50 operators is about 3,000 small messages a second,
  to be confirmed by the load test in phase 5. ReactPHP's default `stream_select` loop is limited to 1,024
  connections; installing `ext-event` lifts that if ever needed.

## 12. Testing

- **Simulator:** `php artisan console:simulate` runs a stand-in for sdrtrunk's web API: it answers the requests in §6
  and plays calls and audio captured from a real sdrtrunk (`resources/simulator/recording.json`, all names made up). The relay connects to it as it would to sdrtrunk. Used for development
  without a radio and for load testing.
- **Capturing again:** no radio is needed. A stock sdrtrunk started with its own `user.home` and preference store can
  play a generated FM recording as a tuner, which produces real calls and real Opus audio.
- **Pest** for the Laravel app and relay message handling (handlers tested with fake connections).
- **Vitest** for the parts of the console page that don't need a browser: what a call does to the cards and the log,
  the audio mixer, and that text stays readable on the cards in every state and for every talkgroup colour in the log. `npm test` also checks the types.
- **Pest browser tests** for the console page: connect, subscribe, receive a simulated call, card lights up. To be
  added with the layout editor in phase 4.
- **End to end:** a stock sdrtrunk nightly build with its own data folder, playing a recording into a local relay.

## 13. Phases

| Phase | Scope |
|---|---|
| 0 | Done. Laravel Livewire starter kit, roles, admin user management, registration disabled, Pint, Pest, CI, Forge deployment notes. |
| 1 | Done. Connect to sdrtrunk: capture messages from a real one, `App\Sdrtrunk` client, admin instance pages with connection test, relay that stays connected and reconnects, directory sync, simulator. |
| 2 | Done. Calls and metadata: talkgroup lookup, `/console` with ticket auth, console page showing a layout's cards lighting up, activity log, channel strip. `docs/protocol.md`. |
| 3 | Done. Audio: packet batching, browser decoding, AudioWorklet mixer with gain / pan / mute, meters, jitter buffer. |
| 4 | Done: clear audio alert, layout editor, settings saved in the account, encrypted calls, desktop layout import. |
| 5 | Hardening: slow client handling, rate limits, reconnect behaviour, status page (connected clients, bandwidth, active calls), load test with the simulator, first production deploy. |

## 14. Roadmap

- Per-user or per-role talkgroup permissions (the relay already routes by subscription, so it enforces them there).
- Managing sdrtrunk's Do Not Follow setting from this app (§8).
- Talkgroups without an alias in the directory, created as they are heard.
- Phone layout; installable web app.
- Several relay processes (sharding by instance) if one is ever not enough.
