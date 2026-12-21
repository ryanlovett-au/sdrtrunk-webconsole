# SDRTrunk Web Console — Design

Status: phases 0 and 1 are built. Revised 2026-12-21 to run on an **unmodified sdrtrunk**, using the web API that upstream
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

OMS (`~/Code/General/oms`) already runs this kind of daemon for its device agents. We copy, adapting names:

- `app/Console/Commands/WebSocketServer.php`: raw ReactPHP socket server, RFC 6455 handshake via `ServerNegotiator`,
  `MessageBuffer` frame parsing, ping/pong handling. Used for `/console`.
- Handshake rate limiting per source IP (using `X-Forwarded-For` from nginx).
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
| `instances` | `id` (uuid7), `name`, `url`, `api_token` (encrypted), `enabled`, `status` (online / offline / rejected), `status_detail`, `last_seen_at`, `sdrtrunk_version` |
| `talkgroups` | `id` (uuid7), `instance_id`, `alias_id` (sdrtrunk's alias id), `alias_list`, `name`, `alias_group`, `color`, `icon`, `identifiers` (JSON: the alias's talkgroups and ranges as sdrtrunk sends them), `numbers` (the same as text), `removed_at` |
| `console_layouts` | `id`, `user_id`, `name`, `document` (JSON), `schema_version`, `updated_at` |

- **Talkgroups are sdrtrunk aliases.** The directory is a copy of what `GET /api/v1/aliases` returns. sdrtrunk stores
  the alias id in the playlist, so it survives restarts.
- **Removed aliases are kept** (`removed_at`) so cards that refer to them show as unlinked rather than vanishing. If
  an alias comes back under a new id, for example after loading another playlist, it is matched again by alias list,
  name and talkgroup. An alias with a known id but both another name and other talkgroups is a different alias, from
  another playlist, and gets its own entry.
- **Layouts are one JSON document per layout:** groups (name, column, order, collapsed, muted) and cards (talkgroup
  id, order, volume, pan, muted, clear audio alert mode), plus settings (hang time, theme, mono output). Validated by
  a schema on save.
- **Desktop console layouts can be imported.** Each card in a `.console.json` file carries a signature (alias list,
  alias name, protocol, talkgroup), which is matched to the directory. Its alias UUID is not used, because stock
  sdrtrunk does not have one.
- Talkgroups without an alias are not in the directory in the first release (roadmap).

## 5. Connecting to sdrtrunk

### Setting it up

1. In sdrtrunk, turn on the web server (Settings, or start it with `--web`).
2. Create an account with the **Listener** role for this app. Sign in to sdrtrunk's web page as it once and set its
   password: sdrtrunk refuses the account's tokens until its temporary password is replaced. Then create an API token
   for it, limited to `playlist.read`, `events.read` and `audio.listen`. The relay can then listen but cannot change
   anything.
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
| `channels.status` | state of every channel: frequency, decoder and state (for example `CONTROL`, `CALL`, `ENCRYPTED`) |
| `playlist` | alias changes, and `playlist.reloaded` after a large change; triggers a directory sync |

- A call carries `callKey`, `protocol`, `system`, `site`, `frequency`, `timeslot`, `to` and `from` (number, formatted
  text, alias name), `patchedTalkgroups`, `aliasList`, `talkerAlias`, `encrypted` and `duplicate`.
- `audio.end` can arrive before `call.ended`.
- `callKey` is only unique while sdrtrunk keeps running, so the relay gives each call its own id.
- sdrtrunk leaves out duplicate calls unless asked, which is what we want.
- An audio frame is a 20-byte little-endian header (version, kind, subscription id, `callKey`, sequence) followed by
  one 20 ms Opus packet, 8 kHz mono, 16 kbps.
- The relay subscribes to `audio.live` only while at least one operator is listening. sdrtrunk does not encode audio
  when nobody is subscribed.
- sdrtrunk closes a client that falls too far behind with code 4008, and one whose token is no longer valid with
  4001. The relay reconnects after the first and marks the instance rejected after the second.

### Finding the talkgroup of a call

Calls carry the alias **name** and list but not the alias id. The relay therefore keeps an index of the directory in
memory, by alias list, protocol and talkgroup value, including ranges, and looks up the `to` number and each patched
talkgroup. The order is the same as sdrtrunk's own: a fully qualified address only matches a fully qualified alias;
otherwise a DMR alias limited to the call's timeslot, then an exact value, then a range. A call can match several
talkgroups when talkgroups are patched together.

### Keeping up with upstream

The web API is new and may change. To keep that contained:

- All knowledge of it lives in one namespace, `App\Sdrtrunk`, which turns its messages into our own objects.
- Unknown message types and fields are ignored.
- Real messages captured from sdrtrunk are kept for the tests and the simulator. Capturing them again from a newer version shows
  what changed.

## 7. Console protocol (browser ↔ relay)

Endpoint `wss://<host>/console`. This protocol is ours, so changes in sdrtrunk's API do not reach the browser code.
It is written up in `docs/protocol.md` when it is built.

### Signing in

Browsers cannot set headers on a WebSocket, and tokens must not go in URLs. So:

1. The console page POSTs to `/console/ticket` (session + CSRF). Laravel creates a random ticket, stores
   `console_ticket:<sha256>` → user id in Redis with a 30 s TTL, and returns the ticket.
2. The browser opens the WebSocket. The relay checks the `Origin` header against `APP_URL`.
3. The first frame must be `{"type": "auth", "ticket": "…"}` within 5 s. The relay does an async `GETDEL` and either
   accepts the connection or closes it with code 4401.

When an admin disables a user, Laravel publishes on the relay's Redis channel and the relay closes that user's
connections.

### browser → relay

| Type | Content |
|---|---|
| `auth` | ticket (first frame only) |
| `subscribe` | full replacement list of `{talkgroup_id, audio: bool}` for the cards in the active layout. `audio: false` is used for muted cards: activity still shows, no audio is sent. |
| `activity_scope` | `console` (only talkgroups on this layout) or `all` |

### relay → browser

| Type | Content |
|---|---|
| `snapshot` | after auth: instances and their channels, calls in progress, the last 200 calls for the activity log |
| `call_start` / `call_update` / `call_end` | relay-wide `call_id`, `instance_id`, matched `talkgroup_ids`, and the call details from §6 |
| `channel_status` | control channel and channel state, per instance |
| `instance_status` | online / offline |
| `catalog_changed` | the directory changed; the page refetches it over HTTP |
| audio (binary) | see below |

The layout and the directory are loaded and saved over normal HTTP, not over the relay.

### Audio frames

sdrtrunk sends one message per 20 ms packet: 50 a second for each call. Passing each one on separately to every
listener would be the relay's biggest cost, so it collects the packets of a call for up to 40 ms and sends them
together. P25 Phase 1 audio arrives nine packets at a time, so a call becomes about 6 messages a second.

```
offset size field
0      1    message type (0x01 = audio)
1      4    call_id (u32, big endian)
5      2    sequence of the first packet (u16, wraps; first packet of the call is 0)
7      1    packet count n
8      …    n × (u16 length, Opus packet)
```

The message is built once per call and sent unchanged to every listener.

### Slow clients

ReactPHP's connection `write()` returns false once its buffer is full. If a browser's outgoing buffer exceeds 256 KB
(several seconds of audio), the relay drops audio frames for it, keeping JSON events, until the `drain` event. A
client that stays over the limit for 30 s is disconnected. The relay sends a WebSocket ping every 30 s and drops
clients silent for 90 s.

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

- A **Start console** button starts the `AudioContext` (browsers block audio until a user gesture).
- **Decoding:** WebCodecs `AudioDecoder` with Opus where available, as sdrtrunk's own web page does; otherwise a
  WebAssembly Opus decoder (for example `opus-decoder` from the wasm-audio-decoders project, bundled by Vite).
  Support in Safari to be verified in phase 3.
- **Mixer:** an AudioWorklet with one voice per call, per-card gain, hard pan L / Both / R, mute, voices on the same
  side summed, soft limiter, alert tones, and level meters posted to the page about 20 times a second. The desktop
  console's Java classes (`ConsoleAudioEngine`, `ConsoleVoice`, `VoiceGain`, `SoftLimiter`, `AlertTone`) are the
  reference.
- **Jitter buffer:** each call starts playing once 400 ms is buffered; if a voice's buffer passes 1.5 s it skips ahead.
  Measured with NBFM from a recording, sdrtrunk delivers audio in bursts about 310 to 340 ms apart, so a shorter buffer
  would run dry. To be measured again with P25 from a real tuner in phase 3.
  Calls are short, so clock drift between sdrtrunk and the browser does not accumulate.
- **Clear audio alert:** learned per card from call metadata in the browser (3 consecutive encrypted calls, with an
  Auto / Always / Never override), and stored in the layout.
- HTTPS is required for AudioWorklet and WebCodecs; production is always TLS, and local development needs a TLS
  host too (for example Herd or Valet with `secure`), since `localhost` is the only plain-HTTP exception.

## 10. UI

- **Admin:** users (invite, role, disable), sdrtrunk instances (add, test, replace token, disable, status), talkgroup
  directory (search, sync now).
- **Operator:** console page; layout editor (groups, cards, drag to reorder, pick talkgroups from the directory);
  import a desktop `.console.json`; switch between saved layouts; per-browser preferences (theme, output device
  where the browser allows it).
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
- **Pest browser tests** for the console page: connect, subscribe, receive a simulated call, card lights up.
- **End to end:** a stock sdrtrunk nightly build with its own data folder, playing a recording into a local relay.

## 13. Phases

| Phase | Scope |
|---|---|
| 0 | Done. Laravel Livewire starter kit, roles, admin user management, registration disabled, Pint, Pest, CI, Forge deployment notes. |
| 1 | Done. Connect to sdrtrunk: capture messages from a real one, `App\Sdrtrunk` client, admin instance pages with connection test, relay that stays connected and reconnects, directory sync, simulator. |
| 2 | Calls and metadata: talkgroup lookup, `/console` with ticket auth, console page showing a layout's cards lighting up, activity log, channel strip. `docs/protocol.md`. |
| 3 | Audio: packet batching, browser decoding, AudioWorklet mixer with gain / pan / mute, meters, jitter buffer. |
| 4 | Layout editor and desktop layout import. |
| 5 | Hardening: slow client handling, rate limits, reconnect behaviour, status page (connected clients, bandwidth, active calls), load test with the simulator, first production deploy. |

## 14. Roadmap

- Per-user or per-role talkgroup permissions (the relay already routes by subscription, so it enforces them there).
- Managing sdrtrunk's Do Not Follow setting from this app (§8).
- Talkgroups without an alias in the directory, created as they are heard.
- Several instances on the same system: merged directory entries and cross-instance duplicate suppression.
- Phone layout; installable web app.
- Several relay processes (sharding by instance) if one is ever not enough.
