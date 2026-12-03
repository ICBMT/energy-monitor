/**
 * Parsers for the ESP32 multi-CT meter sketch's serial output.
 *
 * The formats below are the ones the sketch prints. Anything that does not
 * match is left alone (the bridge logs it at debug level), so a firmware tweak
 * never takes the bridge down.
 */

const NUMBER = '(-?\\d+(?:\\.\\d+)?)';

const STATUS_START = new RegExp(`^V\\s*\\(\\s*GPIO\\s*(\\d+)\\s*\\)\\s*:\\s*${NUMBER}\\s*V\\s*(.*)$`, 'i');
const CT_LOADED = new RegExp(`^CT\\s*(\\d+)\\s*\\(\\s*GPIO\\s*(\\d+)\\s*\\)\\s*:\\s*${NUMBER}\\s*A\\s+${NUMBER}\\s*W$`, 'i');
const CT_IDLE = new RegExp(`^CT\\s*(\\d+)\\s*\\(\\s*GPIO\\s*(\\d+)\\s*\\)\\s*:\\s*${NUMBER}\\s*W\\s*\\(\\s*no load\\s*\\)$`, 'i');
const NO_MAINS = /^--\s*no mains\s*--$/i;
const NO_CTS = /^no CTs connected$/i;
const WARNING = /^WARNING:\s*GPIO\s*(\d+)\s+ADC signal is near its limits/i;

const PIN_LINE = /^\s*CT\s*(\d+)\s*->\s*(?:GPIO\s*(\d+)|UNASSIGNED)/i;
const CAL_LINE = new RegExp(
    `^\\s*CT\\s*(\\d+)\\s*->\\s*(?:GPIO\\s*(\\d+)|UNASSIGNED)(?:\\s*\\|\\s*A\\s*\\/\\s*mV\\s*${NUMBER})?(?:\\s*\\|\\s*zero\\s*${NUMBER})?`,
    'i',
);
const VOLTAGE_CAL_LINE = new RegExp(`volt[^0-9-]*${NUMBER}`, 'i');
const CT_INFO_LINE = new RegExp(
    `^\\s*CT\\s*(\\d+)\\s+GPIO\\s*(\\d+)\\s*:\\s*level\\s*${NUMBER}\\s*mV\\s*\\|\\s*ac\\s*${NUMBER}\\s*mV\\s*\\|\\s*cov-zero\\s*${NUMBER}` +
        `\\s*\\(\\s*noise\\s*\\+\\/-?\\s*${NUMBER}\\s*\\)\\s*\\|\\s*(connected|NOT CONNECTED)\\s*\\|\\s*(load|no load)`,
    'i',
);

/**
 * The status line the meter prints about every two seconds.
 *
 *   V(GPIO4): 229.6 V | CT1(GPIO1): 5.217 A 1200.0 W | CT2(GPIO2): 0.0 W (no load)
 *   V(GPIO4): 0.3 V | -- no mains --
 *   V(GPIO4): 229.6 V | no CTs connected
 *
 * @returns {{voltage_pin: number, voltage: number, mains: boolean, no_cts: boolean,
 *   readings: Array<{ct: number, pin: number, current: number, power: number, no_load: boolean}>}|null}
 */
export function parseStatusLine(line) {
    const match = STATUS_START.exec(line);

    if (match === null) {
        return null;
    }

    const voltage = Number(match[2]);
    const rest = match[3] ?? '';
    const readings = [];
    let noCts = false;
    let mains = voltage >= 50;

    if (rest.startsWith('|')) {
        for (const raw of rest.slice(1).split('|')) {
            const segment = raw.trim();

            if (segment === '') {
                continue;
            }

            if (NO_MAINS.test(segment)) {
                mains = false;
                continue;
            }

            if (NO_CTS.test(segment)) {
                noCts = true;
                continue;
            }

            const loaded = CT_LOADED.exec(segment);

            if (loaded !== null) {
                readings.push({
                    ct: Number(loaded[1]),
                    pin: Number(loaded[2]),
                    current: Number(loaded[3]),
                    power: Number(loaded[4]),
                    no_load: false,
                });
                continue;
            }

            const idle = CT_IDLE.exec(segment);

            if (idle !== null) {
                readings.push({
                    ct: Number(idle[1]),
                    pin: Number(idle[2]),
                    current: 0,
                    power: Number(idle[3]),
                    no_load: true,
                });
            }
        }
    }

    return {
        voltage_pin: Number(match[1]),
        voltage,
        mains,
        no_cts: noCts,
        readings,
    };
}

/** The clipping warning the meter prints on its own line. Returns the GPIO or null. */
export function parseWarning(line) {
    const match = WARNING.exec(line);
    return match === null ? null : Number(match[1]);
}

/**
 * Output of `pins`:
 *
 *     CT1 -> GPIO1
 *     CT3 -> GPIO3 [strapping pin]
 *     CT5 -> UNASSIGNED
 *
 * @returns {Array<{ct: number, pin: number}>} one entry per CT that appeared, sorted by CT
 */
export function parsePins(lines) {
    const byCt = new Map();

    for (const line of lines) {
        const match = PIN_LINE.exec(line);

        if (match === null) {
            continue;
        }

        byCt.set(Number(match[1]), { ct: Number(match[1]), pin: match[2] === undefined ? 0 : Number(match[2]) });
    }

    return [...byCt.values()].sort((a, b) => a.ct - b.ct);
}

/**
 * Output of `cal`:
 *
 *     CT1 -> GPIO1 | A/mV 0.12300 | zero 0.0012
 *     CT5 -> UNASSIGNED
 *
 * A line that mentions the voltage factor is picked up when the sketch prints one.
 *
 * @returns {{voltage: number|null, channels: Array<{ct: number, pin: number|null, a_per_mv: number|null, zero_offset: number|null}>}}
 */
export function parseCalibration(lines) {
    const byCt = new Map();
    let voltage = null;

    for (const line of lines) {
        const match = CAL_LINE.exec(line);

        if (match !== null) {
            byCt.set(Number(match[1]), {
                ct: Number(match[1]),
                pin: match[2] === undefined ? null : Number(match[2]),
                a_per_mv: match[3] === undefined ? null : Number(match[3]),
                zero_offset: match[4] === undefined ? null : Number(match[4]),
            });
            continue;
        }

        const voltageMatch = VOLTAGE_CAL_LINE.exec(line);

        if (voltageMatch !== null) {
            voltage = Number(voltageMatch[1]);
        }
    }

    return { voltage, channels: [...byCt.values()].sort((a, b) => a.ct - b.ct) };
}

/**
 * Output of `ctinfo`:
 *
 *     CT1 GPIO1: level 1650 mV | ac 24.50 mV | cov-zero 42.43 (noise +/-0.05) | connected | load
 *
 * @returns {Array<{ct: number, pin: number, level_mv: number, ac_mv: number, cov_zero: number, noise: number, connected: boolean, load: boolean}>}
 */
export function parseCtInfo(lines) {
    const byCt = new Map();

    for (const line of lines) {
        const match = CT_INFO_LINE.exec(line);

        if (match === null) {
            continue;
        }

        byCt.set(Number(match[1]), {
            ct: Number(match[1]),
            pin: Number(match[2]),
            level_mv: Number(match[3]),
            ac_mv: Number(match[4]),
            cov_zero: Number(match[5]),
            noise: Number(match[6]),
            connected: match[7].toLowerCase() === 'connected',
            load: match[8].toLowerCase() === 'load',
        });
    }

    return [...byCt.values()].sort((a, b) => a.ct - b.ct);
}

/**
 * Translate a command queued in the panel into the serial command the sketch
 * understands.
 *
 * @param {{type: string, payload?: Record<string, unknown>}} command
 * @param {{ct_count: number}} meter
 * @param {number} assignedCount CTs with a GPIO assigned
 * @returns {{text: string, expected: number, idle_ms: number, timeout_ms: number, refresh: string[]}|null}
 *   null when the command type or its payload is not usable
 */
export function buildSerialCommand(command, meter, assignedCount) {
    const payload = command?.payload ?? {};
    const number = (key) => {
        const value = Number(payload[key]);
        return Number.isFinite(value) ? value : null;
    };
    const read = (text, expected) => ({ text, expected, idle_ms: 800, timeout_ms: 8000, refresh: [] });
    const write = (text, refresh, idleMs = 1500, timeoutMs = 10000) => ({
        text,
        expected: 1,
        idle_ms: idleMs,
        timeout_ms: timeoutMs,
        refresh,
    });

    switch (command?.type) {
        case 'pins':
            return read('pins', meter.ct_count);
        case 'cal':
            return read('cal', meter.ct_count);
        case 'ctinfo':
            return { text: 'ctinfo', expected: Math.max(1, assignedCount), idle_ms: 800, timeout_ms: 15000, refresh: [] };
        case 'pin': {
            const ct = number('ct');
            const gpio = number('gpio');

            return ct === null || gpio === null ? null : write(`pin ${ct} ${gpio}`, ['pins', 'cal']);
        }
        case 'swap': {
            const a = number('ct_a');
            const b = number('ct_b');

            return a === null || b === null ? null : write(`swap ${a} ${b}`, ['pins', 'cal']);
        }
        case 'pinreset':
            return write('pinreset', ['pins', 'cal']);
        case 'zero':
            return { text: 'zero', expected: Math.max(1, assignedCount), idle_ms: 3000, timeout_ms: 45000, refresh: ['cal'] };
        case 'calv': {
            const volts = number('volts');

            return volts === null ? null : write(`calv ${volts}`, ['cal'], 2500, 15000);
        }
        case 'calp': {
            const ct = number('ct');
            const watts = number('watts');

            return ct === null || watts === null ? null : write(`calp ${ct} ${watts}`, ['cal'], 2500, 15000);
        }
        default:
            return null;
    }
}

/** The commands whose output is a full table the bridge keeps as state. */
export function isTableCommand(type) {
    return type === 'pins' || type === 'cal' || type === 'ctinfo';
}
