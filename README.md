# Energy Monitor

A multi-tenant energy dashboard for ESP32 meters with up to nine current-transformer (CT) channels. A meter either posts its readings to this app over WiFi (the sketch in [`firmware/energy_meter/`](firmware/energy_meter/)), or prints them on USB serial and a small bridge program uploads them.

## Start here

| Guide | What it covers |
|-------|----------------|
| [`docs/setup.md`](docs/setup.md) | Install the app, run it on your network, provision and claim a meter, flash the sketch |
| [`firmware/README.md`](firmware/README.md) | The WiFi meter sketch: configuration, serial commands, what it sends |
| [`bridge/README.md`](bridge/README.md) | The serial bridge for meters without WiFi: options, commissioning commands, troubleshooting |
| [`firmware/serial-protocol.md`](firmware/serial-protocol.md) | The serial lines and commands of a serial-only meter sketch |
| [`docs/device-api.md`](docs/device-api.md) | The HTTP contract between a meter (or its bridge) and the app |

## How it fits together

WiFi meter (no bridge):

```
ESP32 + CTs  --WiFi / HTTP-->  this app
  energy_meter.ino             (Laravel + Inertia)
```

Serial meter:

```
ESP32 + CTs  --USB serial-->  bridge/energy-bridge.mjs  --HTTPS-->  this app
   (sketch)                      (Node.js, one per meter)           (Laravel + Inertia)
```

- The meter measures mains voltage on GPIO4 and up to nine CTs, prints a status line about every two seconds and accepts commands (`pins`, `pin`, `swap`, `pinreset`, `ctinfo`, `zero`, `calv`, `calp`, `cal`).
- Readings are averaged over the reporting interval, energy is integrated, and one batch is uploaded per interval. `CT n` on the meter always lands in the channel whose CT input is `n`.
- The panel shows live and historical power, energy, voltage and current per channel, and a **Commissioning** page per device that queues commands the meter runs itself.

## Useful commands

```bash
php artisan energy:user:create <email> [--name= --password= --company=]   # panel user (no --company = platform admin)
php artisan devices:provision <count> | --uuids=a,b,c                     # create meters and print sticker codes
php artisan energy:prune [--days= --dry-run]                              # delete raw readings past the retention window
php artisan energy:backup [--keep=]                                       # consistent database backup
php artisan db:seed --class=DemoEnergySeeder                              # sample meter with seven days of readings (not in production)
php artisan schedule:run                                                  # runs prune and backup nightly (call every minute)
```

## Development

```bash
composer install
npm install
cp .env.example .env && php artisan key:generate
php artisan migrate --seed
npm run build
php artisan serve
```

Frontend checks: `npx tsc --noEmit -p tsconfig.json`, `npm run lint`, `npm run format`. Backend style: `vendor/bin/pint`. Tests: `php artisan test`. Bridge parser tests: `node --test bridge/lib/parse.test.mjs`.

Without hardware, `node tools/fake-meter.mjs --port 7801` stands in for a serial meter; see the bridge README.
