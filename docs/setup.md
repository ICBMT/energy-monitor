# Setup

From an empty server to live readings from an ESP32 multi-CT meter. The meter runs its sketch unchanged; a small bridge program on a computer next to it reads the USB serial output and uploads it.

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

Optional sample data for a demo: `php artisan db:seed --class=DemoEnergySeeder` (refused when `APP_ENV=production`).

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

## 3. Meter

1. Flash the ESP32 sketch as it is (115200 baud, status line every ~2 s). Wire the voltage sensor to GPIO4 and the CTs to the pins in the sketch's pin table.
2. Provision the meter and note the claim code:

   ```bash
   php artisan devices:provision --uuids=esp32-meter-0001
   ```

3. In the panel: **Devices → Add device**, enter the claim code, a name and the site.

## 4. Bridge

On a computer with a USB cable to the meter (see [`bridge/README.md`](../bridge/README.md)):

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
| Device stays "pending activation" | The bridge is waiting for the device to be claimed in the panel. |
| No readings in the panel | Bridge log (`--verbose`), then the server log. `php artisan energy:backup`/`energy:prune --dry-run` also confirm the database is reachable. |
| Bridge cannot open the port | Port name, cable, and on Linux membership of the `dialout` group. |
| A CT is missing | Its channel is disabled or deleted, or the CT is unassigned in the meter's pin table (Commissioning page). |

The device API is documented in [`device-api.md`](device-api.md); the meter's serial formats in [`firmware/serial-protocol.md`](../firmware/serial-protocol.md).
