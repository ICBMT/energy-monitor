# Device API contract (ESP32)

Base URL: `/api/device`  
Auth (after activation): `X-Device-Token: <device_token>` (or `Authorization: Bearer <device_token>`)

Customers never type a device token. Factory stickers carry a short **claim code** (ownership proof in the panel). The ESP only needs its **device UUID**; it receives the long **device token** via `POST /activate` after a customer claims the device.

All JSON error responses share this shape (unless noted):

```json
{ "ok": false, "error": "invalid_request", "message": "…" }
```

---

## Lifecycle

1. Factory provisions devices (`php artisan devices:provision {count}` or `--uuids=…`, or the admin provision page) → unclaimed rows (`device_uuid`, claim code, device token at rest). Sticker CSV columns: `device_uuid`, `claim_code`, `qr_payload`.
2. Customer sets Wi‑Fi on the device, then claims in the panel with the **sticker claim code** → device linked to company/site (`claimed_at` set, `token_delivered_at` still null).
3. ESP calls `POST /activate` with `{ device_uuid }` only (no auth header, no claim code).
4. While unclaimed → `202 pending`. After claim, first success → `200` with `device_token` (once). Later calls → `409 already_activated`.
5. Customer names channels in the panel. ESP uses the token for `/config`, `/measurements`, `/heartbeat`.

---

## `POST /api/device/activate`

No device token header. Throttle: **10 requests / minute / IP**.

Ownership is established only by the panel claim (sticker claim code). Activate does **not** accept a claim code — the device proves identity by UUID alone and receives the token once after claim.

### Body

```json
{
  "device_uuid": "esp32-demo-0001"
}
```

### Responses

| HTTP | Body | Meaning |
|------|------|---------|
| `202` | `{ "ok": true, "status": "pending" }` | Known uuid, not claimed by a customer yet |
| `200` | `{ "ok": true, "status": "claimed", "device_token": "…" }` | Claimed; token delivered **once**; sets `token_delivered_at` |
| `409` | `{ "ok": false, "error": "already_activated", "status": "already_activated", "message": "…" }` | Token already delivered — never returned again |
| `404` | `{ "ok": false, "error": "not_found", "message": "Device not found." }` | Unknown uuid (generic) |
| `422` | validation_failed | Missing/invalid fields |
| `429` | too_many_requests | Throttle |

### Race note

Anyone who knows a provisioned `device_uuid` can poll `/activate`. After the customer claims in the panel, the **first** successful activate receives the token; further calls get `409`. Mitigations: one-time delivery, IP throttle, treat UUIDs as semi-secret until activation completes, and prefer the legitimate ESP activating immediately after claim.

---

## `GET /api/device/config`

Requires device token. Existing fields are unchanged; new fields:

```json
{
  "ok": true,
  "config": {
    "device": { "id": 1, "device_uuid": "…", "name": "…", "firmware_version": "…", "status": "online" },
    "site": { "id": 1, "name": "…", "timezone": "UTC", "company": "…" },
    "channels": [
      {
        "id": 12,
        "name": "Bulb",
        "ct_input": 1,
        "type": "load",
        "ct_ratio": 100,
        "calibration_factor": 1
      }
    ],
    "reporting": {
      "measurement_interval_seconds": 60,
      "heartbeat_interval_seconds": 30
    },
    "credentials_status": "ok",
    "device_credentials": {
      "new_device_token": "…",
      "rotation_id": "…"
    }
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

Present **only** when:

- a rotation is pending, **and**
- the request authenticated with the **previous** (grace) token.

Firmware must persist `new_device_token` and switch. The next request with the new token invalidates the old one immediately.

---

## `POST /api/device/measurements` / `POST /api/device/heartbeat` / `POST /api/device/register`

Contracts unchanged. Auth still uses `X-Device-Token`.

### Auth errors (`401`)

| `error` | When |
|---------|------|
| `device_token_required` | Missing token |
| `invalid_device_token` | Unknown / expired grace token |
| `device_released` | Device was released in the panel — go back to `/activate` after a new claim |

### Channel errors on measurements (`422` `invalid_request`)

Unchanged: messages end with `Valid channel_id values: …`.

### Energy accounting

Unchanged: `energy_wh` preferred; else  
`kWh = (power / 1000) × (measurement_interval_seconds / 3600)`.

---

## Token rotation (panel → device)

1. Owner clicks **Regenerate token** in the panel.
2. New token stored; previous kept until `previous_token_expires_at` (24h).
3. Device still using old token receives `credentials_status: "rotation_pending"` and `device_credentials` on `/config`.
4. Device switches to `new_device_token`.
5. First API call with the new token clears the grace token (`rotation_picked_up`).

---

## Claim code regenerate / release (panel)

- **Regenerate claim code**: new sticker code; clears `token_delivered_at`; device must `/activate` again. Old claim code fails immediately.
- **Release device**: unlinks company/site, deletes monitoring channels (and cascaded readings), and removes the device from panel dropdowns; ESP using the old token gets `401 device_released`.

---

## Online / offline (panel)

- `last_seen_at` updated on measurement ingest and heartbeat.
- Online if within `3 × measurement_interval_seconds` and the device is claimed + activated.
