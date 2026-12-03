# Meter firmware

The meter runs the ESP32 multi-CT sketch unchanged: it has no Wi-Fi and no HTTP client. It prints readings on USB serial at **115200 baud** and accepts newline-terminated commands on the same port.

Keep the sketch file (`.ino`) in this folder so the exact firmware that is deployed lives next to the bridge that reads it. The bridge does not need to be rebuilt when the sketch changes, as long as the serial formats below stay the same.

## What the bridge relies on

Full details, including how each line is parsed, are in [`serial-protocol.md`](serial-protocol.md). In short:

- a status line every ~2 s, starting with `V(GPIO4): <volts> V` followed by ` | CT<n>(GPIO<p>): <amps> A <watts> W` (or `0.0 W (no load)`) segments;
- the command replies `pins`, `cal`, `ctinfo`, `zero`, `pin`, `swap`, `pinreset`, `calv`, `calp`;
- the warning line `WARNING: GPIO4 ADC signal is near its limits; check voltage sensor output.`

## Checking a change

With the meter connected, record what it prints and run it through the bridge's parser tests:

```bash
node bridge/energy-bridge.mjs --port /dev/ttyUSB0 --capture /tmp/meter.log --dry-run --verbose
node --test bridge/lib/parse.test.mjs
```

`--dry-run` prints what would be uploaded without sending anything.
