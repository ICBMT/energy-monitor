# Device API contract

Base URL: `/api/device`  
Auth (after activation): `X-Device-Token: <device_token>` (or `Authorization: Bearer <device_token>`)

Customers never type a device token. Factory stickers carry a short **claim code**. The meter is activated with its **device UUID and claim code** and receives the long **device token** once.

Two clients call the endpoints below: the WiFi sketch in [`firmware/energy_meter/`](../firmware/energy_meter), which is the meter itself, and the serial bridge in [`bridge/`](../bridge) for a meter that only prints on USB serial.

All JSON error responses share this shape (unless noted):

```json
{ "ok": false, "error": "invalid_request", "message": "…" }
```

Rate limits: `/activate` 10 requests per minute per client IP (its own bucket, so a meter that is polling for commands does not block its own re-activation); every other device route 120 requests per minute per client IP. The limiter runs before the token is checked, so on a LAN every meter has its own address and its own budget.

---

## Lifecycle

1. Factory provisions devices (`php artisan devices:provision {count}` or `--uuids=…`, or the admin provision page) → unclaimed rows (`device_uuid`, claim code, device token at rest). Sticker CSV columns: `device_uuid`, `claim_code`, `qr_payload`.
2. Customer claims the device in the panel with the **sticker claim code** → device linked to company/site (`claimed_at` set, `token_delivered_at` still null).
3. The meter (or the bridge) calls `POST /activate` with `{ device_uuid, claim_code }`.
4. While unclaimed → `202 pending`. After claim, first success → `200` with `device_token` (once). Later calls → `409 already_activated`.
5. The client posts the meter's pin table to `/channels/sync` and `/commissioning`, then uploads readings to `/measurements/batch`.

---

## `POST /api/device/activate`

No device token header. Throttle: **10 requests / minute / IP**.

### Body

```json
{
  "device_uuid": "esp32-meter-0001",
  "claim_code": "K7M2QX9P4A"
}
```

`claim_code` is stripped of whitespace and upper-cased before it is compared (constant-time) with the stored hash. It proves the caller has the physical device, so a leaked UUID alone cannot fetch the token.

### Responses

| HTTP | Body | Meaning |
|------|------|---------|
| `202` | `{ "ok": true, "status": "pending" }` | Known uuid and claim code, not claimed by a customer yet |
| `200` | `{ "ok": true, "status": "claimed", "device_token": "…" }` | Claimed; token delivered **once**; sets `token_delivered_at` |
| `403` | `{ "ok": false, "error": "invalid_claim_code", "message": "…" }` | Claim code does not match this device |
| `409` | `{ "ok": false, "error": "already_activated", "status": "already_activated", "message": "…" }` | Token already delivered — never returned again |
| `404` | `{ "ok": false, "error": "not_found", "message": "Device not found." }` | Unknown uuid (generic) |
| `422` | validation_failed | Missing/invalid fields |
| `429` | too_many_requests | Throttle |

### If the token is lost

The token is shown once. If it is lost, open the device in the panel → **Regenerate token**, then type `token <new token>` in the meter's Serial Monitor (or start the bridge with `--token <new token>`). A client that still has the old token picks the rotation up by itself, see *Token rotation*.

---

## `GET /api/device/config`

Requires device token.

```json
{
  "ok": true,
  "config": {
    "device": { "id": 1, "device_uuid": "…", "name": "…", "firmware_version": "…", "status": "online" },
    "site": { "id": 1, "name": "…", "timezone": "UTC", "company": "…" },
    "channels": [
      { "id": 12, "name": "CT 1", "ct_input": 1, "type": "load", "ct_ratio": 100, "calibration_factor": 1, "enabled": true }
    ],
    "reporting": { "measurement_interval_seconds": 60, "heartbeat_interval_seconds": 30 },
    "credentials_status": "ok",
    "device_credentials": { "new_device_token": "…", "rotation_id": "…" }
  }
}
```

### `credentials_status`

| Value | Meaning |
|-------|---------|
| `ok` | Current token is fine |
| `rotation_pending` | Panel rotated the token; old token still in grace (24h) |
| `released` | Device was released (auth middleware usually returns 401 first) |

### `device_credentials` (optional)

Present **only** when a rotation is pending **and** the request authenticated with the **previous** (grace) token. The client must persist `new_device_token` and switch. The next request with the new token invalidates the old one immediately.

---

## `POST /api/device/measurements` (single reading)

One channel per request. Body: `channel_id` | `ct_input` | `channel_name`, plus optional `voltage`, `current`, `power`, `power_factor`, `energy_wh`, `min_voltage`, `max_voltage`, `min_current`, `max_current`, `recorded_at`, `wifi_rssi`, `firmware_version`.

`201 { "ok": true, "measurement_id": 123, "recorded_at": "…" }`

A device with several enabled channels must address each reading (`ct_input` is what a multi-CT meter reports).

---

## `POST /api/device/measurements/batch`

Every reading of one upload in a single, atomic, idempotent request. This is what both clients use.

### Body

```json
{
  "batch_id": "esp32-meter-0001-1793701200-1a2b3c",
  "recorded_at": "2026-12-03T14:20:00+00:00",
  "voltage": 229.6,
  "firmware_version": "esp32-9ct",
  "readings": [
    {
      "ct_input": 1,
      "voltage": 229.6,
      "current": 5.217,
      "power": 1200,
      "energy_wh": 4.005,
      "min_voltage": 228.9,
      "max_voltage": 230.2,
      "min_current": 5.1,
      "max_current": 5.3
    }
  ]
}
```

| Field | Rules |
|-------|-------|
| `batch_id` | Required, max 64 chars, `^[A-Za-z0-9._:-]+$`. Unique per device. |
| `recorded_at` | Optional. Rejected when more than `ENERGY_MAX_FUTURE_SECONDS` (300 s) ahead of the server clock or older than `ENERGY_MAX_BACKFILL_DAYS` (30 days). |
| `voltage`, `firmware_version`, `wifi_rssi` | Optional; used as the default `voltage` of each reading and to update the device's last-seen data. |
| `readings` | 1–16 items. Each must carry `channel_id`, `ct_input` or `channel_name`, and at most one reading per channel. |
| `readings.*.energy_wh` | ≥ 0. When omitted, energy is estimated from `power` and the device's reporting interval. |

### Responses

| HTTP | Body | Meaning |
|------|------|---------|
| `201` | `{ "ok": true, "duplicate": false, "batch_id": "…", "recorded_at": "…", "measurements": [{ "measurement_id": 1, "channel_id": 12, "ct_input": 1 }] }` | Stored |
| `200` | Same shape with `"duplicate": true` | This `batch_id` was already stored; the original ids are returned and nothing is written again |
| `422` | `{ "ok": false, "error": "invalid_request", "message": "…" }` | Validation failed, an unknown channel was addressed, or two readings target one channel. Nothing is stored. |
| `401` | `device_token_required` / `invalid_device_token` / `device_released` | See *Auth errors* |

Retrying after a timeout with the **same `batch_id`** is always safe: energy is never counted twice.

---

## `POST /api/device/heartbeat`

Body (all optional): `wifi_rssi`, `firmware_version`.  
`200 { "ok": true, "status": "online", "last_seen_at": "…", "server_time": "…" }`

Use it when there is nothing to upload (for example no mains voltage) so the device does not show as offline.

## `POST /api/device/register`

Body (all optional): `name`, `firmware_version`, `wifi_rssi`. Updates the device's name and firmware version.

---

## `POST /api/device/channels/sync`

Makes sure a channel exists for every CT input the meter reports. Only missing channels are created (name `CT n`, type `load`, ratio 100, calibration factor 1); existing channels are never modified.

```json
{ "ct_inputs": [1, 2, 3, 4, 5, 6, 7, 8, 9] }
```

`200 { "ok": true, "channels": [{ "id": 48, "name": "CT 1", "ct_input": 1, "type": "load", "ct_ratio": 100, "calibration_factor": 1, "enabled": true }], "created": [49, 50] }`

`channels` lists every channel of the device; `created` holds the ids of the ones this call added (empty when nothing was missing).

`ct_inputs` must be distinct and within 1–9.

---

## `POST /api/device/commissioning`

Stores what the meter reported: pin table, calibration and raw CT readings. The panel shows it on the device's commissioning page.

```json
{
  "captured_at": "2026-12-03T14:16:30+00:00",
  "clip": false,
  "mains": true,
  "firmware": { "label": "esp32-9ct", "voltage_pin": 4, "ct_count": 9, "allowed_pins": [1, 2, 3, 5, 6, 7, 8, 9, 10] },
  "pins": [{ "ct": 1, "pin": 1 }, { "ct": 5, "pin": 0 }],
  "calibration": { "voltage": 1.087, "channels": [{ "ct": 1, "pin": 1, "a_per_mv": 0.123, "zero_offset": 0.0012 }] },
  "raw": [{ "ct": 1, "pin": 1, "level_mv": 1650, "ac_mv": 24.5, "cov_zero": 42.43, "noise": 0.05, "connected": true, "load": true }]
}
```

`pins` is required (distinct `ct` 1–9, `pin` 0 = unassigned). `calibration` and `raw` are optional.  
`200 { "ok": true, "captured_at": "…" }`

---

## `GET /api/device/commands`

Returns at most one command: the oldest that is waiting, or a dispatched one the client never answered (offered again after 60 s). Commands expire 300 s after they were queued.

```json
{ "ok": true, "commands": [{ "id": 7, "type": "pin", "payload": { "ct": 5, "gpio": 8 }, "requested_at": "…", "expires_at": "…" }] }
```

| `type` | `payload` | Command the meter runs |
|--------|-----------|-------------------------------|
| `pins` | – | `pins` |
| `cal` | – | `cal` |
| `ctinfo` | – | `ctinfo` |
| `pin` | `ct`, `gpio` (0 = unassigned) | `pin <ct> <gpio>` |
| `swap` | `ct_a`, `ct_b` | `swap <ctA> <ctB>` |
| `pinreset` | – | `pinreset` |
| `zero` | – | `zero` |
| `calv` | `volts` | `calv <volts>` |
| `calp` | `ct`, `watts` | `calp <ct> <watts>` |

## `POST /api/device/commands/{command}/result`

```json
{ "status": "completed", "output": ["CT5 -> GPIO8"], "error": null }
```

`status` is `completed` or `failed`. `output` keeps up to 200 lines of 500 characters; `error` up to 1000 characters.  
`200 { "ok": true }` — `404` when the command belongs to another device, `409` when it is already finished.

---

## Auth errors (`401`)

| `error` | When |
|---------|------|
| `device_token_required` | Missing token |
| `invalid_device_token` | Unknown / expired grace token |
| `device_released` | Device was released in the panel — go back to `/activate` after a new claim |

## Channel errors (`422` `invalid_request`)

Messages end with `Valid channel_id values: …`.

## Energy accounting

`energy_wh` is preferred. When it is missing, energy is estimated:

```
kWh = (power / 1000) × (measurement_interval_seconds / 3600)
```

Readings are folded into the hourly and daily rollups in the same transaction as the insert (or through the queue when `ENERGY_QUEUE_AGGREGATES=true`).

---

## Token rotation (panel → device)

1. Owner clicks **Regenerate token** in the panel.
2. New token stored; previous kept until `previous_token_expires_at` (24h).
3. A client still using the old token receives `credentials_status: "rotation_pending"` and `device_credentials` on `/config`.
4. The client switches to `new_device_token`.
5. The first API call with the new token clears the grace token (`rotation_picked_up`).

## Claim code regenerate / release (panel)

- **Regenerate claim code**: new sticker code; clears `token_delivered_at`; the meter must `/activate` again with the new code (`claim <code>` in its Serial Monitor). The old claim code fails immediately.
- **Release device**: unlinks company/site, deletes monitoring channels (and cascaded readings), and removes the device from panel dropdowns; a client using the old token gets `401 device_released`.

## Online / offline (panel)

- `last_seen_at` is updated on measurement ingest and on heartbeat.
- Online if within `3 × measurement_interval_seconds` and the device is claimed + activated.
