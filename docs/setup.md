# Setup

From an empty server to live readings from an ESP32 multi-CT meter. There are two ways to get a meter into the app:

- **WiFi sketch (recommended).** The ESP32 joins your network and sends its readings straight to the app over HTTP. Nothing else runs next to the meter.
- **USB serial + bridge.** The meter only prints readings on USB serial, and a small Node.js program on a computer next to it uploads them. Use this for a meter without WiFi; see [`bridge/README.md`](../bridge/README.md).

## 1. App

Requirements: PHP 8.2+, Composer, MySQL 8 / PostgreSQL / SQLite, Node 20+.

```bash
composer install
cp .env.example .env
php artisan key:generate
# edit .env: DB_*, APP_URL, ADMIN_EMAIL, ADMIN_PASSWORD
php artisan migrate --force
php artisan db:seed --force          # company, site and the admin user only
npm install && npm run build
php artisan serve                    # development; use PHP-FPM or Octane in production
```

Sign in with `ADMIN_EMAIL` / `ADMIN_PASSWORD`.

Optional sample data for a demo: `php artisan db:seed --class=DemoEnergySeeder` (refused when `APP_ENV=production`). Skip it when you want the panel to show real meters only.

### Running the app for a meter on the same network

A WiFi meter is a separate device, so it cannot reach `localhost`. Start the development server on the LAN interface and give the meter the computer's LAN address (`ipconfig` on Windows, `ip addr` on Linux, `ipconfig getifaddr en0` on macOS):

```bash
php artisan serve --host=0.0.0.0 --port=8000
```

- `APP_FORCE_HTTPS` must be off for plain HTTP on a trusted LAN; with it on, the device API answers `400 https_required`.
- Allow incoming connections on port 8000 in the computer's firewall.
- In production put the app behind TLS (Caddy, Nginx, a load balancer) and set `SERVER_URL` in the sketch to the `https://` address. The sketch does not verify the server certificate, so only use HTTPS on a network you trust.

## 2. Production settings

In `.env`:

```dotenv
APP_ENV=production
APP_DEBUG=false
APP_URL=https://energy.example.com
APP_FORCE_HTTPS=true        # redirect HTTP, secure cookies, HSTS
TRUSTED_PROXIES=*           # or the proxy's IP; lets the app see the real scheme and client IP
ALLOW_REGISTRATION=false    # default; create users with the command below
ENERGY_RETENTION_DAYS=90
ENERGY_BACKUP_KEEP=7
```

- Terminate TLS in front of the app (Caddy, Nginx, a load balancer). The device API is token-authenticated; do not expose the site over plain HTTP in production.
- Create users with `php artisan energy:user:create <email> --name="…" --company="…"`. Without `--company` the user is a platform admin who can see every company.
- Keep the scheduler running: `* * * * * cd /path/to/app && php artisan schedule:run >> /dev/null 2>&1`. It runs `energy:prune` (deletes raw readings older than the retention window) and `energy:backup` (database backup in `storage/app/backups`) every night. Copy backups off the server.
- If you set `ENERGY_QUEUE_AGGREGATES=true`, run a worker: `php artisan queue:work --tries=3`.

## 3. Meter with the WiFi sketch

1. Wire the voltage sensor to GPIO4 and the CTs to the pins in the sketch's pin table (CT1 → GPIO1 … CT9 → GPIO10 by default; GPIO4 is never a CT).
2. Provision the meter and note the claim code:

   ```bash
   php artisan devices:provision --uuids=esp32-meter-0001
   ```

3. In the panel: **Devices → Add device**, enter the claim code, a name and the site.
4. Open `firmware/energy_meter/energy_meter.ino` in the Arduino IDE (install the **esp32** board package; no other libraries are needed), edit `firmware/energy_meter/config.h`:

   ```c
   #define WIFI_SSID "your-wifi-name"
   #define WIFI_PASSWORD "your-wifi-password"
   #define SERVER_URL "http://192.168.1.50:8000"   // LAN address of the computer running the app
   #define DEVICE_UUID "esp32-meter-0001"          // the id you provisioned
   #define CLAIM_CODE "ABCDEFGHJK"                 // the code the command printed
   ```

5. Select your ESP32 board and click **Upload**.
6. Open the Serial Monitor (115200 baud, **Newline** ending). The meter connects to WiFi, activates itself with the claim code, creates one channel per assigned CT and uploads a batch every reporting interval (60 s by default).

The values in `config.h` are only the starting point: `server <url>`, `claim <code>`, `uuid <id>` and `token <token>` change them from the Serial Monitor without flashing again. Type `help` for the full list, which also includes the panel's commissioning commands (`pins`, `pin`, `swap`, `pinreset`, `ctinfo`, `zero`, `calv`, `calp`, `cal`).

Settings and the device token are stored on the meter (NVS), so it survives power cuts and restarts without re-activating.

## 4. Meter with USB serial and the bridge

Flash a serial-only sketch (115200 baud, status line every ~2 s) and run the bridge on a computer with a USB cable to the meter (see [`bridge/README.md`](../bridge/README.md)):

```bash
cd bridge && npm install
node energy-bridge.mjs --api https://energy.example.com --device-uuid esp32-meter-0001 --claim-code <code> --port /dev/ttyUSB0
```

The first run activates the meter, stores its token in `~/.config/energy-monitor/bridge-<uuid>.json`, creates one channel per assigned CT and starts uploading every 60 s. Later runs do not need the claim code. Install it as a service (`bridge/energy-bridge.service`) so it survives reboots.

## 5. Check

- **Dashboard / History / Channels** show the meter's readings; the device is "online" within a minute.
- **Devices → your meter → Commissioning** shows the pin table, calibration and raw CT readings. From there you can move a CT to another GPIO, swap two CTs, zero the offsets and calibrate. Zero with the mains on and all monitored loads off.
- Rename the channels in **Channels**; readings follow the CT number, not the name.

## Troubleshooting

| Symptom | Look at |
|---------|----------|
| Serial Monitor: `Cannot reach http://…` | The app must listen on the LAN (`php artisan serve --host=0.0.0.0`), the address must be the computer's LAN IP (not `localhost`), and the firewall must allow the port. |
| Serial Monitor: `Waiting for the meter to be claimed…` | Claim it in the panel (**Devices → Add device**) with the code from `devices:provision`. |
| Serial Monitor: `The app does not know this meter` | Provision the exact `DEVICE_UUID` (`php artisan devices:provision --uuids=<uuid>`). |
| Serial Monitor: `The app rejected the claim code` | Type `claim <code>` with the current code, or regenerate it on the device page. |
| Serial Monitor: `This meter was activated before` | The claim code is single-use. Reveal the device token on the device page and type `token <token>`, or regenerate the claim code and type `claim <code>`. |
| Device stays "pending activation" (bridge) | The bridge is waiting for the device to be claimed in the panel. |
| No readings in the panel | Serial Monitor or bridge log (`--verbose`), then the server log. `php artisan energy:backup`/`energy:prune --dry-run` also confirm the database is reachable. |
| Bridge cannot open the port | Port name, cable, and on Linux membership of the `dialout` group. |
| A CT is missing | Its channel is disabled or deleted, or the CT is unassigned in the meter's pin table (Commissioning page). |

The device API is documented in [`device-api.md`](device-api.md); the sketch and the serial formats of the bridge path in [`firmware/README.md`](../firmware/README.md).
