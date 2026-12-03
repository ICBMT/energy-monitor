# Energy Monitor

A multi-tenant energy dashboard for ESP32 meters with up to nine current-transformer (CT) channels. The meter runs a plain serial sketch; a small bridge program reads its USB serial output and uploads readings to this app.

## Start here

| Guide | What it covers |
|-------|----------------|
| [`docs/setup.md`](docs/setup.md) | Install the app, provision and claim a meter, run the bridge, production settings |
| [`bridge/README.md`](bridge/README.md) | The serial bridge: options, commissioning commands, troubleshooting |
| [`firmware/serial-protocol.md`](firmware/serial-protocol.md) | The serial lines and commands of the meter sketch |
| [`docs/device-api.md`](docs/device-api.md) | The HTTP contract between a meter (or its bridge) and the app |

## How it fits together

```
ESP32 + CTs  --USB serial-->  bridge/energy-bridge.mjs  --HTTPS-->  this app
   (sketch, unchanged)          (Node.js, one per meter)              (Laravel + Inertia)
```

- The meter prints a status line about every two seconds and accepts commands (`pins`, `pin`, `swap`, `pinreset`, `ctinfo`, `zero`, `calv`, `calp`, `cal`).
- The bridge averages the readings over the reporting interval, integrates energy, and uploads one batch per interval. `CT n` on the meter always lands in the channel whose CT input is `n`.
- The panel shows live and historical power, energy, voltage and current per channel, and a **Commissioning** page per device that queues serial commands for the bridge.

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

Without hardware, `node tools/fake-meter.mjs --port 7801` stands in for the meter; see the bridge README.
