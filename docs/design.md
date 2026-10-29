# SDRTrunk Web Console — Design

Status: agreed design. Nothing is implemented yet.

Repository: `ryanlovett-au/sdrtrunk-webconsole` on GitHub, next to the sdrtrunk fork `ryanlovett-au/sdrtrunk`.

## 1. Goal

Make the sdrtrunk radio console available to several operators in a browser, over the internet. sdrtrunk keeps
running on a machine with a radio as a **decode service**. It pushes call metadata and audio to this Laravel
application, which serves the console UI and relays live audio to each operator according to their own layout.

The desktop console in sdrtrunk (branch `console-ui`, `docs/console-ui-design.md` in the sdrtrunk fork) stays as it
is. The web console is a second, independent way to listen.

## 2. Decisions

| Topic | Decision |
|---|---|
| Split | sdrtrunk decodes; this app (separate repo) handles users, layouts, the talkgroup directory and live distribution. sdrtrunk keeps its desktop UI, so no headless mode is needed yet. |
| Users | Several operators, each with their own login and their own layouts. One organisation, no teams. Roles: **admin** and **operator**. |
| Exposure | Internet facing from the first release. TLS everywhere, logins required. |
| Transport | WebSockets for everything: sdrtrunk → relay, and relay → browser. No WebRTC. |
| Audio codec | Opus, encoded in sdrtrunk (Concentus, a pure-Java Opus port), decoded in the browser. The relay forwards bytes and never touches audio. |
| Mixing | In the browser. Volume, pan and mute are per operator and change instantly. |
| Relay | A long-running PHP process inside this Laravel app (`php artisan console:relay`), built like the OMS device server: ReactPHP, `ratchet/rfc6455`, `clue/redis-react`. |
| Reverb | Kept for app-level live updates (instance online/offline, directory changes, layout saved on another device). It does not carry console traffic or audio. |
| Connection direction | sdrtrunk dials out to the relay, so it can sit behind NAT with no open ports. |
| Decode filter | sdrtrunk decodes the union of every connected operator's subscribed talkgroups, plus admin "always decode" talkgroups, or everything when an admin selects that mode. |
| Hot path | Nothing per audio frame touches MySQL or Redis. The relay keeps live state in memory. |
| Recording / replay | Not planned. Audio is live only and never stored. |
| Per-user talkgroup permissions | Roadmap. In the first release every operator may hear every talkgroup. |
| Hosting | Private VPS managed by Laravel Forge: nginx, MySQL, Redis, supervisor, Horizon, Reverb. The domain is chosen at first deployment. |
| Console page | Alpine (bundled with Livewire) for UI state, plus TypeScript modules for the protocol client, audio engine and meters. No second component framework. |
| Instance registration | An admin adds an instance in the UI and copies its token into sdrtrunk's preferences. No enrolment / accept flow. |

## 3. Architecture

```
  ┌──────────────────────────────────────────┐
  │ sdrtrunk (desktop app, on the radio host) │
  │   ChannelProcessingManager                │
  │     ├─ audio segments ─┐                  │
  │     └─ decode events ──┤                  │
  │                        ▼                  │
  │   Web console service module              │
  │     · tracks calls, encodes Opus          │
  │     · publishes the alias catalog         │
  │     · applies the remote subscription set │
  │       to the traffic channel filter       │
  └──────────────────┬───────────────────────┘
                     │ wss://console.example.com/ingest   (X-Instance-Token)
                     ▼
  ┌──────────────────────────────────────────────────────────────────────┐
  │ VPS (Forge)                                                           │
  │                                                                       │
  │  nginx :443 ──┬─► PHP-FPM: Laravel (Livewire UI, HTTP API)            │
  │               ├─► 127.0.0.1:6006  console:relay (ReactPHP)            │
  │               │      · /ingest  sdrtrunk instances                    │
  │               │      · /console operators' browsers                   │
  │               └─► 127.0.0.1:6005  Reverb (app-level events)           │
  │                                                                       │
  │  Redis: relay control channel, console tickets, queues, cache         │
  │  MySQL: users, instances, talkgroup directory, layouts                │
  │  Horizon: catalog sync and other jobs dispatched by the relay         │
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
| `console:relay` | supervisor daemon | Accepts sdrtrunk instances and browsers, routes call events and audio by subscription, tells sdrtrunk what to decode |
| Reverb | supervisor daemon (Forge) | Broadcasts app-level model changes to Livewire pages |
| Horizon | supervisor daemon (Forge) | Runs jobs: catalog sync, instance status persistence |
| sdrtrunk service module | inside sdrtrunk | Client side of the ingest protocol |

### What we take from OMS

OMS (`~/Code/General/oms`) already runs this pattern for its device agents. We copy, adapting names:

- `app/Console/Commands/WebSocketServer.php`: raw ReactPHP socket server, RFC 6455 handshake via `ServerNegotiator`,
  token check during the upgrade, `MessageBuffer` frame parsing, ping/pong handling.
- Handshake rate limiting per source IP (using `X-Forwarded-For` from nginx).
- Heartbeat every 30 s and a reaper that drops connections silent for 90 s.
- Laravel → daemon commands over a Redis pub/sub channel, subscribed with a lazy `clue/redis-react` client, with the
  phpredis key prefix handled.
- Tokens stored as SHA-256 hashes, prefixed by type, sent in headers and never in URLs or logs (OMS `protocol.md` §9).
- Reconnect with exponential backoff (2 s to 60 s, ±25 % jitter).
- nginx and Forge layout from OMS `docs/deployment-modes.md`.

### Where we differ from OMS

1. **Browsers connect to the relay.** In OMS browsers only use Reverb. Here the console page connects to `/console`
   on the relay, with JSON events and binary audio on one socket so audio and metadata stay in step.
2. **No database access in the event loop's hot path.** The OMS device server runs Eloquent queries inside the loop,
   which is fine for a status message every 30 s but would stall audio for every listener. The relay keeps live
   state in memory. Low-rate writes (catalog sync, instance online/offline) are dispatched as Horizon jobs; a queue
   push is a sub-millisecond local Redis write, acceptable at that rate. Per-frame work never touches Redis or MySQL.
3. **The console page is not Livewire.** It updates many times a second and drives browser audio, so it is a
   client-side module (Alpine for UI state, TypeScript modules for the protocol, audio engine and meters) mounted in
   a Blade page. Livewire is used for everything else.
4. **Simpler instance registration.** OMS has an enrolment flow (enrolment token, pending pool, admin Accept) because
   devices are installed at scale. Here an admin adds an instance in the UI and is shown its token once, to paste
   into sdrtrunk's preferences.

## 4. Domain model

```
User (role: admin | operator)
  └── ConsoleLayout (many per user; one JSON document each)

Instance (one sdrtrunk installation)
  └── Talkgroup (directory entry, one per sdrtrunk alias that has a uuid)
```

| Table | Key columns |
|---|---|
| `users` | starter kit columns, `role`, `activated_at` (set when the invitation is accepted), `disabled_at` |
| `instances` | `id` (uuid7), `name`, `token_hash`, `decode_mode` (`subscribed` / `all`), `status` (online / offline), `last_seen_at`, `sdrtrunk_version`, `playlist_name` |
| `talkgroups` | `id` (uuid7), `instance_id`, `alias_uuid`, `alias_list`, `name`, `protocol`, `color`, `icon`, `alias_group`, `identifiers` (JSON: talkgroups and ranges as sdrtrunk reports them), `always_decode`, `removed_at` |
| `console_layouts` | `id`, `user_id`, `name`, `document` (JSON), `schema_version`, `updated_at` |

- **Talkgroups are sdrtrunk aliases.** sdrtrunk already resolves calls to aliases (including talkgroup ranges and
  patches) and the desktop console binds cards to alias UUIDs. sdrtrunk tags every call with the alias UUIDs it
  resolved to, so the relay routes by UUID and never needs to understand talkgroup ranges.
- **Removed aliases are kept** (`removed_at`) so cards that refer to them show as unlinked rather than vanishing, as on
  the desktop.
- **Layouts are one JSON document per layout**, like the desktop's `<playlist>.console.json`: groups (name, column,
  order, collapsed, muted) and cards (talkgroup id, order, volume, pan, muted, clear audio alert mode), plus settings
  (hang time, theme, mono output). Validated by a schema on save. This allows **importing a desktop layout file**,
  matching cards to talkgroups by alias UUID.
- Unaliased talkgroups are not in the directory in the first release (roadmap).

## 5. Authentication

### sdrtrunk instances

- Admin adds an instance → the app generates `instance_<random>`, stores its SHA-256 hash, shows the plaintext once.
- sdrtrunk stores the server URL and token in its preferences and sends the token in `X-Instance-Token` on the
  WebSocket upgrade. A bad token gets `401` before the upgrade.
- Admin can rotate (new token, old one rejected) or disable an instance; the relay is told over Redis and drops the
  connection.

### Operators

- Normal Laravel login (Fortify, with two-factor authentication available). Registration disabled; admins create
  users and send an invitation / password-set link.
- Browsers cannot set headers on a WebSocket, and tokens must not go in URLs. So:
  1. The console page POSTs to `/console/ticket` (session + CSRF). Laravel creates a random ticket, stores
     `console_ticket:<sha256>` → user id in Redis with a 30 s TTL, and returns the ticket.
  2. The browser opens `wss://<app host>/console`. The relay checks the `Origin` header against `APP_URL`.
  3. The first frame must be `{"type": "auth", "ticket": "…"}` within 5 s. The relay does an async `GETDEL` and
     either accepts the connection or closes it with code 4401.
- When an admin disables a user, Laravel publishes on the relay's Redis channel and the relay closes that user's
  connections.

## 6. Ingest protocol (sdrtrunk ↔ relay)

Endpoint `wss://<host>/ingest`. Headers: `X-Instance-Token`, `X-Protocol-Version: 1`. Text frames are JSON with a
`type` field; binary frames carry audio. This section becomes `docs/protocol.md` (the contract both sides implement,
as in OMS) once phase 1 starts.

### sdrtrunk → relay

| Type | When | Content |
|---|---|---|
| `hello` | first frame after connect | sdrtrunk version, playlist name, instance clock (epoch ms) |
| `heartbeat` | every 30 s | — |
| `catalog` | after `hello`, and whenever the playlist's aliases change | every alias with a uuid: `alias_uuid`, `alias_list`, `name`, `protocol`, `color`, `icon`, `group`, `identifiers` |
| `control_channel` | on change | per decoded control channel: system, site, frequency, state, NAC/colour code as available |
| `call_start` | a call is allocated (or seen but not decoded, see below) | `call_id` (u32, instance scoped), `alias_uuids` (TO alias first, then patch members), `to` (value + label), `from` (radio id + alias name), `protocol`, `site`, `frequency`, `timeslot`, `encrypted`, `decoded` (false when no traffic channel was allocated) |
| `call_update` | identifiers change | `call_id` plus changed fields (talker, encrypted, …) |
| `call_end` | call complete | `call_id`, `duration_ms` |
| audio (binary) | as decoded audio arrives | see below |

`decoded: false` calls correspond to the desktop's `NOT ON CONSOLE` events. They let operators who choose "all
traffic" in their activity log see calls that nobody is listening to.

Duplicate calls (sdrtrunk's existing duplicate call detection marks the audio segment) are not sent.

### relay → sdrtrunk

| Type | Content |
|---|---|
| `welcome` | instance id, heartbeat interval, `decode_mode` |
| `heartbeat_ack` | server time |
| `subscriptions` | the full set of `alias_uuids` to decode, and `decode_mode`. Sent after `welcome` and whenever the set changes, at most once per second. |
| `disabled` | the instance was disabled or its token rotated; sdrtrunk stops reconnecting until the user acts |

### Audio frames

sdrtrunk produces 8 kHz mono float audio in 20 ms buffers (160 samples); P25 Phase 1 delivers them nine at a time
per LDU (180 ms). Each 20 ms buffer is encoded as one Opus packet (narrowband, VOIP mode, about 12–16 kbps). The
module sends one binary message per batch it has, so a P25 Phase 1 call is about 5–6 messages per second.

```
offset size field
0      1    message type (0x01 = audio)
1      4    call_id (u32, big endian)
5      2    sequence (u16, wraps; first packet of the call is 0)
7      1    packet count n
8      …    n × (u16 length, Opus packet)
```

The relay forwards the bytes unchanged except the `call_id`, which it rewrites in place to a relay-wide id assigned
at `call_start`. Bandwidth from a busy system with ten simultaneous calls is under 200 kbps.

### Connection behaviour

- Reconnect with backoff as OMS (2 s → 60 s, ±25 %). Nothing is buffered while disconnected; the console is live.
- On reconnect sdrtrunk sends `hello` and `catalog` again; calls in progress restart with a new `call_start`.
- If no `heartbeat_ack` arrives within 2× the interval, close and reconnect.

## 7. Console protocol (browser ↔ relay)

Endpoint `wss://<host>/console`, authenticated as in §5.

### browser → relay

| Type | Content |
|---|---|
| `auth` | ticket (first frame only) |
| `subscribe` | full replacement list of `{talkgroup_id, audio: bool}` for the cards in the active layout. `audio: false` is used for muted cards: activity still shows, no audio is sent. |
| `activity_scope` | `console` or `all` (whether to receive `decoded: false` calls) |

### relay → browser

| Type | Content |
|---|---|
| `snapshot` | after auth: instances and their control channels, calls in progress, the last 200 calls for the activity log |
| `call_start` / `call_update` / `call_end` | as ingest, with relay-wide `call_id`, `instance_id` and the matched `talkgroup_ids` instead of alias UUIDs |
| `control_channel` | per instance |
| `instance_status` | online / offline |
| `catalog_changed` | the directory changed; the page refetches it over HTTP |
| audio (binary) | same layout as ingest, relay-wide `call_id` |

The layout and the directory are loaded and saved over normal HTTP, not over the relay.

### Slow clients

ReactPHP's connection `write()` returns false once its buffer is full. If a browser's outgoing buffer exceeds 256 KB
(several seconds of audio), the relay drops audio frames for it, keeping JSON events, until the `drain` event. A
client that stays over the limit for 30 s is disconnected. The relay sends a WebSocket ping every 30 s and drops
clients silent for 90 s.

## 8. Subscriptions and the decode filter

- The relay keeps, per instance, the union of all connected operators' subscribed alias UUIDs (any card, muted or
  not, because muted cards still show activity) plus talkgroups marked **always decode**. When the union changes it
  sends `subscriptions` to that instance, at most once per second.
- In sdrtrunk, `TrafficChannelManager.isConsoleAllowed()` already asks `ConsoleCardResolver.isAllowed()` before
  allocating a traffic channel. The service module extends the resolver so a call is allowed when:
  - the desktop console filter is on and the call resolves to a local card, **or**
  - the web console is connected and the call resolves to an alias in the remote set, **or**
  - the instance's decode mode is `all`.
  With neither the desktop console filter nor the web console active, behaviour is unchanged (allow everything).
- If the web console disconnects, sdrtrunk keeps the last subscription set for 5 minutes, then reverts to its local
  rules, so a short outage doesn't drop calls in progress.
- Tuner bandwidth and channel limits still apply: a subscribed call can be missed if sdrtrunk has no free channel.

## 9. Browser audio

- A **Start console** button starts the `AudioContext` (browsers block audio until a user gesture).
- **Decoding:** WebCodecs `AudioDecoder` with Opus where available; otherwise a WebAssembly Opus decoder (for example
  `opus-decoder` from the wasm-audio-decoders project, bundled by Vite). Support in Safari to be verified in phase 3.
- **Mixer:** an AudioWorklet ported from sdrtrunk's `ConsoleAudioEngine`: one voice per call, per-card gain, hard
  pan L / Both / R, mute, voices on the same side summed, soft limiter, alert tones, level meters posted to the page
  about 20 times a second. The Java classes (`ConsoleVoice`, `VoiceGain`, `SoftLimiter`, `AlertTone`) are the
  reference implementation.
- **Jitter buffer:** each call starts playing once 200 ms is buffered; if a voice's buffer passes 1 s it skips ahead.
  Calls are short, so clock drift between sdrtrunk and the browser does not accumulate.
- **Clear audio alert:** learned per card from call metadata in the browser, as on the desktop (3 consecutive
  encrypted calls, Auto / Always / Never override), and stored in the layout.
- HTTPS is required for AudioWorklet and WebCodecs; production is always TLS, and local development needs a TLS
  host too (for example Herd or Valet with `secure`), since `localhost` is the only plain-HTTP exception.

## 10. UI

- **Admin:** users (invite, role, disable), instances (add, rotate token, disable, decode mode, status), talkgroup
  directory (search, always-decode flag).
- **Operator:** console page; layout editor (groups, cards, drag to reorder, pick talkgroups from the directory);
  import a desktop `.console.json`; switch between saved layouts; per-browser preferences (theme, output device
  where the browser allows it).
- **Visual design:** the desktop's direction C (dense group columns, control channel strip, activity log) with the
  icon mute button and the L/B/R segmented control. Mockups: https://claude.ai/artifact/RbFMWcUYnqkm8DfLkdYwRV
- The console page must work on a tablet; a phone layout is roadmap.

## 11. sdrtrunk side

Lives in the sdrtrunk fork, in a new package `io.github.dsheirer.console.remote`, next to the desktop console.

- **Connection:** the JDK's built-in `java.net.http.WebSocket` (supports custom headers; no new dependency).
- **Inputs:** the same taps as the desktop console: `ChannelProcessingManager.addAudioSegmentListener` and
  `addDecodeEventListener`. Each non-duplicate `AudioSegment` becomes a call; audio buffers are read as they are
  added, encoded and sent. Linked segments keep the same `call_id`.
- **Encoder:** Concentus (`io.github.jaredmdobson:concentus:1.0.2`, BSD licence), one encoder per active call.
- **Catalog:** built from the loaded playlist's aliases (uuid, name, colour, icon, group, identifiers); resent when
  the playlist changes.
- **Filter:** extends `ConsoleCardResolver` as in §8.
- **Preferences:** enable, server URL, token. A connection status indicator in the console window header and in the
  main window.
- **Tests** must use temporary directories and never touch the user's `~/SDRTrunk` folder.

## 12. Deployment

- Forge site with Let's Encrypt. nginx adds `location /ingest` and `location /console` proxying to
  `127.0.0.1:6006` with the WebSocket upgrade headers, `X-Forwarded-For`, and a read timeout above the 30 s
  heartbeat.
- Forge daemons: `php artisan console:relay`, Horizon, Reverb.
- The deploy script restarts the relay (`php artisan console:relay:restart`, a Redis signal, or a supervisor
  restart). sdrtrunk and browsers reconnect automatically.
- One relay process holds all live state. That covers dozens of operators comfortably: ten calls to 50 operators is
  about 3,000 small messages a second. ReactPHP's default `stream_select` loop is limited to 1,024 connections;
  installing `ext-event` lifts that if ever needed. Running several relay processes is roadmap.

## 13. Testing

- **Simulator:** `php artisan console:simulate` connects to the relay as a fake sdrtrunk instance and plays calls from
  Opus fixture files on chosen talkgroups. Used for development without a radio and for load testing.
- **Pest** for the Laravel app and relay message handling (protocol handlers tested with fake connections).
- **Pest browser tests** for the console page: connect, subscribe, receive a simulated call, card lights up.
- **JUnit** in sdrtrunk for frame encoding, call tracking and the filter.
- **End to end:** sdrtrunk with a recording tuner replaying a baseband recording into a local relay.

## 14. Phases

| Phase | Scope |
|---|---|
| 0 | Repo setup: Laravel Livewire starter kit, roles, admin user management, registration disabled, Pint, Pest, CI, Forge deployment notes. |
| 1 | Relay skeleton (ported from OMS): `/ingest` with instance tokens, `hello`, heartbeat, `catalog` → directory sync job. Admin instance pages. sdrtrunk module: preferences, connect, catalog. `docs/protocol.md` written. |
| 2 | Calls and metadata: `call_*` and `control_channel` frames, `/console` with ticket auth, console page showing a layout's cards lighting up, activity log. Simulator. |
| 3 | Audio: Concentus encoding in sdrtrunk, binary frames, browser decoding, AudioWorklet mixer with gain / pan / mute, meters, jitter buffer. |
| 4 | Layout editor, desktop layout import, subscriptions → decode filter in sdrtrunk, always-decode flag, decode mode. |
| 5 | Hardening: slow client handling, rate limits, reconnect behaviour, status page (connected clients, bandwidth, active calls), load test with the simulator, first production deploy. |

## 15. Roadmap

- Per-user or per-role talkgroup permissions (the relay already filters subscriptions, so it enforces them there).
- Unaliased talkgroups in the directory, created as they are heard.
- Several instances on the same system: merged directory entries and cross-instance duplicate suppression.
- Phone layout; installable web app.
- Several relay processes (sharding by instance) if one is ever not enough.
- Headless sdrtrunk, for running the decoder on a server without a desktop session.
