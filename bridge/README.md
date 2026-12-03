# Serial bridge

The ESP32 meter runs its stock sketch: USB serial only, no Wi-Fi. This program runs on a computer next to the meter (a Raspberry Pi, a Linux box, a Windows PC, a Mac), reads that serial output and uploads it to the Energy Monitor app. It also runs the commissioning commands you queue in the panel.

One bridge process serves one meter.

## Requirements

- Node.js 18.17 or newer (developed and tested on Node 22)
- a USB serial connection to the meter
- network access to the app

## Install

```bash
cd bridge
npm install          # installs serialport; the app's own package-lock.json is not touched
```

## First run (activates the meter)

Provision the meter in the app (`php artisan devices:provision --uuids=<uuid>` prints the claim code), claim it in the panel (Devices → Add device), then:

```bash
node energy-bridge.mjs \
    --api https://energy.example.com \
    --device-uuid esp32-meter-0001 \
    --claim-code K7M2QX9P4A \
    --port /dev/ttyUSB0
```

What happens:

1. The bridge activates the device and stores the device token in its state file (`~/.config/energy-monitor/bridge-<uuid>.json`, mode 0600). The claim code is not needed again.
2. It asks the meter for its pin table (`pins`), calibration (`cal`) and raw readings (`ctinfo`), and uploads them.
3. It creates a channel for every assigned CT on the server (named `CT n`). Rename the channels in the panel; readings are matched by CT number, not by name.
4. Every reporting interval (60 s by default, set per device in the panel) it uploads one averaged reading per CT with the energy measured since the previous upload.

If the device is not claimed in the panel yet, the bridge waits and says so.

## Later runs

```bash
node energy-bridge.mjs --api https://energy.example.com --device-uuid esp32-meter-0001 --port /dev/ttyUSB0
```

Run it as a service so it starts with the computer and restarts after a crash: see `energy-bridge.service` for systemd (Linux). On Windows, register `node energy-bridge.mjs …` with Task Scheduler ("At log on", restart on failure) or NSSM.

## Options

| Option | Default | Purpose |
|--------|---------|---------|
| `--api <url>` | `http://127.0.0.1:8000` | Base URL of the app |
| `--device-uuid <uuid>` | – | Required. The meter's `device_uuid` |
| `--claim-code <code>` | – | Sticker code; only for the first activation |
| `--token <token>` | – | Use this device token instead of activating |
| `--port <port>` | `auto` | `/dev/ttyUSB0`, `COM3`, `tcp://host:port`, `stdin://`, or `auto` (first USB serial port that opens) |
| `--baud <rate>` | `115200` | Must match the sketch |
| `--interval <s>` | from the panel | Override the reporting interval |
| `--sync-channels <mode>` | `assigned` | `assigned`: create channels for CTs with a pin; `all`: for CT 1–9; `none`: never create channels |
| `--state <file>` | `~/.config/energy-monitor/bridge-<uuid>.json` | Token, queued readings and energy not yet accepted by the server |
| `--capture <file>` | – | Append every serial line to a file (troubleshooting) |
| `--once` | – | Read the meter once, upload, exit |
| `--sample-seconds <n>` | `15` | With `--once`: how long to collect readings before uploading |
| `--dry-run` | – | Print what would be uploaded; send nothing |
| `--verbose` / `--quiet` | `info` | Log level |
| `--config <file>` | `bridge/bridge.config.json` if present | JSON config; see `bridge.config.example.json` |

The connection and identity options also have an environment variable, so the token and claim code can stay out of the process list: `ENERGY_API_URL`, `ENERGY_PORT`, `ENERGY_BAUD`, `ENERGY_DEVICE_UUID`, `ENERGY_CLAIM_CODE`, `ENERGY_DEVICE_TOKEN`, `ENERGY_STATE_FILE`, `ENERGY_SYNC_CHANNELS`, `ENERGY_INTERVAL`, `ENERGY_LOG_LEVEL`, `ENERGY_BRIDGE_CONFIG`. The command line wins over the environment, which wins over the config file.

## Commissioning from the panel

Open the device in the panel → **Commissioning**. The page shows the pin table, calibration and raw CT readings, and lets you queue commands:

| Panel action | Serial command |
|--------------|----------------|
| Move a CT to another GPIO | `pin <ct> <gpio>` |
| Swap two CTs | `swap <ctA> <ctB>` |
| Reset the pin table | `pinreset` |
| Zero offsets | `zero` |
| Calibrate voltage | `calv <volts>` |
| Calibrate a CT | `calp <ct> <watts>` |
| Read pin table / calibration / raw values | `pins` / `cal` / `ctinfo` |

The bridge polls for a queued command every 5 s, runs it on the serial link, reads the tables again, uploads them and reports the meter's answer. The result appears in the command log on the page. A command that is never picked up expires after 5 minutes.

Zero the offsets with the mains on and every monitored load off, then calibrate against a known load. Calibration lives in the meter, not in the app.

## How readings are handled

- **Averaging:** samples are collected for the reporting interval. Each upload carries the average voltage, current and power per CT, the minimum and maximum voltage and current of the interval, and the energy since the previous upload.
- **Energy:** integrated from power between consecutive samples, kept per CT in the state file, and only removed once the server has accepted the upload. A gap longer than 10 s (the meter was unplugged) is not integrated.
- **Retries:** an upload that fails is retried with the same `batch_id`, so the server never stores it twice. While the network is down the readings stay queued (one window); the bridge backs off instead of hammering the API.
- **No mains / no CTs:** nothing is uploaded except a heartbeat, so the device stays "online" in the panel.
- **Reversed CTs:** negative power is uploaded as measured. Energy is sent as a non-negative value and a negative balance is carried forward, so a reversed CT reduces the next interval's energy instead of being rejected.
- **Token rotation:** when the token is regenerated in the panel, the bridge picks up the new one from `/api/device/config` within a minute. If the token is rejected entirely, regenerate it in the panel and restart the bridge with `--token`.
- **Released device:** the bridge stops uploading and logs why.

## Testing without hardware

`tools/fake-meter.mjs` answers the same commands and prints the same lines as the sketch over TCP:

```bash
node tools/fake-meter.mjs --port 7801                      # add --no-mains or --no-load to simulate faults
node bridge/energy-bridge.mjs --port tcp://127.0.0.1:7801 --api http://127.0.0.1:8000 --device-uuid … --claim-code … --verbose
node --test bridge/lib/parse.test.mjs                      # parser tests
```

## Troubleshooting

| Symptom | What to check |
|---------|---------------|
| `No serial port found` / `cannot open …` | Cable and port name. On Linux: `ls /dev/serial/by-id`, and add your user to the `dialout` group (`sudo usermod -aG dialout $USER`, then log out and in). On Windows: Device Manager → Ports (COM & LPT). |
| `The meter did not answer the "pins" command` | Wrong port or baud rate, or another program (Arduino Serial Monitor) is holding the port. |
| `The device is not claimed in the panel yet` | Claim it under Devices → Add device. |
| `The claim code does not match this device` | The code belongs to another device, or it was regenerated. |
| `This device was already activated` | The token was delivered before. Regenerate the token in the panel and start the bridge with `--token`. |
| Readings stop, `The server rejected the device token` | Regenerate the token in the panel; the bridge retries within a minute. |
| A CT's readings are missing | The channel is disabled or deleted in the panel, or the CT is unassigned in the meter's pin table. Run `--verbose` and check the pin table line. |
| Something is parsed wrongly | Run with `--capture /tmp/meter.log --verbose` and compare the log with `firmware/serial-protocol.md`. |
