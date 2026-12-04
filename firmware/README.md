# Meter firmware

Two sketches live here. Both measure the same way (mains voltage on GPIO4, up to nine CTs on GPIO 1, 2, 3, 5, 6, 7, 8, 9, 10) and accept the same commissioning commands.

| Sketch | How readings reach the app |
|--------|---------------------------|
| [`energy_meter/energy_meter.ino`](energy_meter/energy_meter.ino) | **WiFi, direct.** The ESP32 posts to the app over HTTP. Nothing else has to run next to the meter. |
| A serial-only sketch (the one the bridge was written for) | USB serial at 115200 baud; [`bridge/energy-bridge.mjs`](../bridge/energy-bridge.mjs) reads the lines and uploads them. The formats are in [`serial-protocol.md`](serial-protocol.md). |

## WiFi sketch (`energy_meter/`)

Files: `energy_meter.ino` and `config.h`. Libraries: only the ones that ship with the **esp32** board package (`WiFi`, `WiFiClientSecure`, `HTTPClient`, `Preferences`).

1. Edit `config.h`: WiFi name and password, `SERVER_URL` (the LAN address of the computer running the app, for example `http://192.168.1.50:8000`), `DEVICE_UUID` and `CLAIM_CODE`. `php artisan devices:provision --uuids=<uuid>` prints the claim code; the same code is used once in the panel (**Devices → Add device**).
2. Open `energy_meter.ino` in the Arduino IDE, select your ESP32 board, **Upload**.
3. Serial Monitor at 115200 baud with **Newline** ending.

What it does after booting:

- connects to WiFi (it keeps measuring and retrying if the network or the app is down);
- activates once with the claim code and keeps the device token in NVS (`Preferences`, namespace `energy`);
- creates a channel for every CT that has a pin assigned (`POST /api/device/channels/sync`);
- reads the channel list and the reporting interval from the app every minute (`GET /api/device/config`), including a rotated device token when the panel issues one;
- uploads one batch per reporting interval (`POST /api/device/measurements/batch`) with the average voltage, current and power per CT and the energy measured since the previous upload. A batch the app has not accepted is kept and sent again unchanged; energy is only deducted once the app has stored it;
- sends a heartbeat when there is nothing to report (for example no mains voltage);
- runs the commands queued on the device's **Commissioning** page (`GET /api/device/commands`, `POST /api/device/commands/{id}/result`) and reports what the meter printed, then uploads a fresh snapshot (`POST /api/device/commissioning`).

Serial commands (the same ones the panel can queue, plus the settings):

```
help  status  pins  pin <ct> <gpio>  swap <ctA> <ctB>  pinreset  ctinfo  zero
calv <volts>  calp <ct> <watts>  cal  sync
server <url>  claim <code>  uuid <id>  token <token>  reclaim  factory  reboot
```

Manual calibration values are also accepted: `v1.087` (voltage), `c1:0.123` … `c9:0.123` (amps per mV), and the legacy `c0.123` / `d0.123` for CT1 / CT2.

Stored settings (NVS namespace `energy`): `tok`, `intv`, `pin1`…`pin9`, `aCt1`…`aCt9`, `z1`…`z9`, `vCal2`, `srv`, `uuid`, `claim`, `boot`. `factory` erases all of them; `reclaim` only forgets the device token.

The device API is documented in [`../docs/device-api.md`](../docs/device-api.md).

## Serial sketch (bridge path)

The bridge does not need to be rebuilt when the sketch changes, as long as the serial formats stay the same. It relies on:

- a status line every ~2 s, starting with `V(GPIO4): <volts> V` followed by ` | CT<n>(GPIO<p>): <amps> A <watts> W` (or `0.0 W (no load)`) segments;
- the command replies `pins`, `cal`, `ctinfo`, `zero`, `pin`, `swap`, `pinreset`, `calv`, `calp`;
- the warning line `WARNING: GPIO4 ADC signal is near its limits; check voltage sensor output.`

## Checking a change

With a serial meter connected, record what it prints and run it through the bridge's parser tests:

```bash
node bridge/energy-bridge.mjs --port /dev/ttyUSB0 --capture /tmp/meter.log --dry-run --verbose
node --test bridge/lib/parse.test.mjs
```

`--dry-run` prints what would be uploaded without sending anything.
