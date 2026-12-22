# Console protocol

How the console page in a browser talks to the relay (`php artisan console:relay`). The other side of the relay, its
connection to sdrtrunk, uses sdrtrunk's own API and is described in [design.md §6](design.md#6-what-the-relay-uses-from-sdrtrunk).

| Part | Code |
|---|---|
| Relay | `App\Relay\ConsoleServer` (connections), `App\Relay\Switchboard` (what is sent to whom) |
| Browser | `resources/js/console/connection.ts`, message types in `types.ts`, audio in `audio.ts` |

## Connecting

1. The page POSTs to `/console/ticket` with its session and CSRF token, and gets `{"ticket": "…"}`. A ticket works
   once, within 30 seconds. Redis only holds its SHA-256 hash.
2. The page opens a WebSocket to `/console` on the app's address, where nginx passes it to the relay. In development
   `RELAY_PUBLIC_URL` points straight at the relay.
3. The relay refuses the request before it becomes a WebSocket when the `Origin` isn't the app (403), the path is
   another one (404), or the address made more than 60 attempts in a minute (429).
4. The first message has to be `auth`, within 5 seconds. The relay answers with `ready`. Until then the page sends
   nothing else: the relay drops a connection that sends more than 8 KB before it has signed in.
5. The page sends `subscribe`. The relay answers with `calls`, and from then on sends each change.

After losing the connection the page starts again with a new ticket, waiting 1 second at first and up to 30.

The relay also drops a connection that sends more than 300 WebSocket frames in 10 seconds, or one message in more than
100 frames. It takes 800 connections, of which 200 may be waiting to sign in, and 20 of one address (or IPv6 /64).

Messages are JSON text with a `type`, except for audio, which is binary. Both sides ignore types they don't know.

## Browser → relay

| Type | Content |
|---|---|
| `auth` | `ticket` |
| `subscribe` | `talkgroups`: a list of `{id, audio}`, one for each card. `calls`: `cards` for the calls of those talkgroups, or `all` for every call. Replaces the previous subscription. When only `audio` changed, the relay doesn't send `calls` again. |
| `ping` | Sent every 25 seconds. When nothing at all arrives before the next one, the page treats the connection as dead. |

`audio` says whether to send the talkgroup's audio. The page asks for it while its sound is on and the card isn't muted.

## Relay → browser

| Type | Content |
|---|---|
| `ready` | `instances`: every sdrtrunk, see below |
| `calls` | `calls`: active calls and recent ones that match the subscription, oldest first. Replaces what the page had. |
| `call` | `call`: a call that is new or changed. It has the same `id` until it ends, with `active` false in its last message. |
| `call_removed` | `id`: forget this call. It was a duplicate, or turned out to be for a talkgroup the page didn't ask for. |
| `instance` | `instance`: new or changed |
| `instance_removed` | `instance_id` |
| `directory_changed` | `instance_id`: the talkgroups changed. The page loads its layout again over HTTP. |
| `pong` | answer to `ping` |

### Call

```json
{
    "id": 42,
    "instance_id": "01a2…",
    "instance_ids": ["01a2…", "01b7…"],
    "talkgroup_ids": ["01a2…", "01c3…"],
    "active": true,
    "started_at": 1797849194547,
    "duration_ms": 5696,
    "encrypted": false,
    "clear_alert": false,
    "to": {"value": 101, "label": "00101", "alias": "Fire Dispatch"},
    "patched": [],
    "from": {"value": 5550001, "label": "5550001", "alias": "Engine 1"},
    "protocol": "APCO25",
    "system": "Demo",
    "site": "Site 1",
    "frequency": 155025000
}
```

`id` is unique while the relay runs. `talkgroup_ids` has several entries when talkgroups are patched together, and none
when the talkgroup isn't in the directory. `started_at` is in milliseconds, on the clock of the machine with sdrtrunk.

sdrtrunks with the same radio system listen to different sites of it. A call that one of them hears is for the
talkgroups of each of them, so `talkgroup_ids` has those of every site. A call that several of them hear is one call:
`instance_ids` are the sdrtrunks that heard it, and `instance_id` is the one that reported it first. It goes on until
none of them hears it, and its audio comes from one of them at a time.

`encrypted` calls have no audio. sdrtrunk only tells that such a call goes on, so the relay ends it when it hasn't heard
of it for 3 seconds.

`clear_alert` is a call in the clear on a talkgroup that is normally encrypted: an encryption slip. The relay learns
which talkgroups are normally encrypted from the calls that end: after 3 encrypted calls in a row, until 5 calls in a
row are in the clear.

The relay keeps the last 200 calls in memory. When it loses an sdrtrunk, it ends that sdrtrunk's calls, because it
won't hear how they end.

### Instance

```json
{
    "id": "01a2…",
    "name": "Home",
    "online": true,
    "channels": [{"key": "1", "name": "Control", "system": "Demo", "site": "Site 1", "frequency": 413312500, "decoder": "P25_PHASE1", "state": "CONTROL"}]
}
```

`channels` are those set up in sdrtrunk. The traffic channels it opens for each call are left out.

## Audio

One binary message has up to 50 consecutive Opus packets of one call. Each packet is 20 ms, 8 kHz mono, exactly as
sdrtrunk encoded it. Numbers are big endian.

```
offset size field
0      1    message type (0x01 = audio)
1      4    call id
5      2    number of the first packet within the call, from 0 (wraps after 65,535)
7      1    packet count n
8      …    n × (2 bytes length, Opus packet)
```

- The relay collects packets for up to 40 ms, and sends one message to every browser that listens to a talkgroup of
  the call. With several patched talkgroups it is still sent once.
- `call` always comes before the call's audio. The last audio can come up to half a second after `active` became false.
- A gap in the packet numbers means that audio was lost on the way.
- A browser that falls behind gets no audio until it has caught up. It still gets everything else.
- The relay asks sdrtrunk for audio only while someone listens, because sdrtrunk only encodes it then.

## Keeping connections healthy

The relay sends a WebSocket ping every 30 seconds. It drops a browser that has been silent for 90 seconds, and one
that hasn't kept up with what it is sent for 30 seconds.

| Close code | Meaning | What the page does |
|---|---|---|
| 1001 | The relay is restarting | connects again |
| 4401 | No valid ticket | connects again with a new one |
| 4403 | The user was disabled or has a new password | reloads, which leads to the login page unless its session still counts |
| 4408 | The browser didn't keep up | connects again |
| 4429 | The user already has 20 consoles open | connects again |
