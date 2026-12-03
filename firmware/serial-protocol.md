# Serial protocol of the ESP32 multi-CT sketch

This is the contract between the meter firmware and the serial bridge (`bridge/energy-bridge.mjs`, parsers in `bridge/lib/parse.mjs`).

- **Port:** USB serial, 115200 baud, 8N1, newline-terminated lines (`\n` or `\r\n`). The bridge trims whitespace.
- **Direction:** the meter prints a status line about every 2 s. The bridge sends commands as plain text lines; the sketch may echo them (the bridge ignores the echo).
- Lines that are not recognised are ignored, so extra boot banners or debug output are harmless.

## Status line

```
V(GPIO4): 229.6 V | CT1(GPIO1): 5.217 A 1200.0 W | CT2(GPIO2): 0.0 W (no load) | CT9(GPIO10): 0.261 A 60.0 W
```

| Part | Meaning |
|------|---------|
| `V(GPIO4): 229.6 V` | Mains voltage measured on the fixed voltage pin |
| `CT<n>(GPIO<p>): <amps> A <watts> W` | A CT that is assigned and connected, with a load above the 3 W deadband |
| `CT<n>(GPIO<p>): 0.0 W (no load)` | Assigned and connected, but below the deadband |
| ` | -- no mains --` | Voltage below 50 V; the bridge uploads no readings and only sends a heartbeat |
| ` | no CTs connected` | No CT is assigned and connected |

Only assigned **and** connected CTs appear. Negative watts (a reversed CT) are accepted.

### Warning line (separate line)

```
WARNING: GPIO4 ADC signal is near its limits; check voltage sensor output.
```

The bridge forwards this to the panel as `clip: true` on the commissioning snapshot and shows it as a banner on the device's commissioning page.

## Commands and replies

| Command | Reply | Used for |
|---------|--------|----------|
| `pins` | `  CT1 -> GPIO1` … `  CT9 -> GPIO10`, or `  CT5 -> UNASSIGNED`; a strapping pin is marked ` [strapping pin]` | Pin table (9 lines) |
| `pin <ct> <gpio>` | One line such as `CT5 -> GPIO8`, optionally followed by the table | Move a CT to another pin |
| `swap <ctA> <ctB>` | One line, optionally followed by the table | Exchange the pins of two CTs |
| `pinreset` | One line, optionally followed by the table | Restore the default pin table |
| `ctinfo` | One line per assigned CT | Raw readings (see below) |
| `zero` | One line per CT that was zeroed | Store zero offsets; keep the mains on and every monitored load off |
| `calv <volts>` | One line | Calibrate the voltage factor against a multimeter reading |
| `calp <ct> <watts>` | One line | Calibrate one CT against a known load |
| `cal` | `CT1 -> GPIO1 | A/mV 0.12300 | zero 0.0012` …, or `CT5 -> UNASSIGNED` | Calibration table (9 lines) |

### `ctinfo` line

```
CT1 GPIO1: level 1650 mV | ac 24.50 mV | cov-zero 42.43 (noise +/-0.05) | connected | load
```

`connected` or `NOT CONNECTED`; `load` or `no load`.

### `zero` line

```
CT1 GPIO1 zero offset saved: 0.0012
```

## Constants of the sketch

| Constant | Value |
|----------|-------|
| Voltage pin | GPIO4 |
| CT channels | 9 |
| Allowed CT pins | GPIO 1, 2, 3, 5, 6, 7, 8, 9, 10 (0 = unassigned) |
| Default CT → pin | CT1→1, CT2→2, CT3→3, CT4→5, CT5→6, CT6→7, CT7→8, CT8→9, CT9→10 |
| Amps per mV | 0.123 |
| Voltage factor | 1.087 |
| Deadband | 3 W |
| Minimum mains voltage | 50 V |
| A CT counts as connected when its DC level is | 1300–2000 mV |

These values are also the defaults of the bridge's `meter` settings (`bridge/bridge.config.example.json`), which it sends with every commissioning snapshot.

## How the bridge turns this into readings

1. Each status line is parsed into a voltage and per-CT current and power.
2. Samples are collected for the reporting interval (60 s by default) and averaged per CT; the minimum and maximum voltage and current of the interval are kept.
3. Energy is integrated between consecutive samples (`power × time`), accumulated per CT, and sent as `energy_wh` with the next upload. It survives restarts and failed uploads, so no energy is lost while the network is down and none is counted twice when an upload is retried.
4. A reading is addressed by `ct_input`, so `CT3` always ends up in the channel whose CT input is 3.
