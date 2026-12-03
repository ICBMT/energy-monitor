import assert from 'node:assert/strict';
import { test } from 'node:test';

import { buildSerialCommand, parseCalibration, parseCtInfo, parsePins, parseStatusLine, parseWarning } from './parse.mjs';

const METER = { ct_count: 9 };

test('status line with loaded and idle CTs', () => {
    const status = parseStatusLine(
        'V(GPIO4): 229.6 V | CT1(GPIO1): 5.217 A 1200.0 W | CT2(GPIO2): 0.0 W (no load) | CT9(GPIO10): 0.261 A 60.0 W',
    );

    assert.equal(status.voltage_pin, 4);
    assert.equal(status.voltage, 229.6);
    assert.equal(status.mains, true);
    assert.equal(status.no_cts, false);
    assert.deepEqual(status.readings, [
        { ct: 1, pin: 1, current: 5.217, power: 1200, no_load: false },
        { ct: 2, pin: 2, current: 0, power: 0, no_load: true },
        { ct: 9, pin: 10, current: 0.261, power: 60, no_load: false },
    ]);
});

test('status line without mains', () => {
    const status = parseStatusLine('V(GPIO4): 0.3 V | -- no mains --');

    assert.equal(status.mains, false);
    assert.deepEqual(status.readings, []);
});

test('status line with no CTs connected', () => {
    const status = parseStatusLine('V(GPIO4): 230.1 V | no CTs connected');

    assert.equal(status.mains, true);
    assert.equal(status.no_cts, true);
    assert.deepEqual(status.readings, []);
});

test('status line with voltage only', () => {
    const status = parseStatusLine('V(GPIO4): 231.0 V');

    assert.equal(status.voltage, 231);
    assert.deepEqual(status.readings, []);
});

test('idle CT under the deadband keeps the printed watts', () => {
    const status = parseStatusLine('V(GPIO4): 230.0 V | CT3(GPIO3): 2.4 W (no load)');

    assert.deepEqual(status.readings, [{ ct: 3, pin: 3, current: 0, power: 2.4, no_load: true }]);
});

test('negative power (reversed CT) is kept', () => {
    const status = parseStatusLine('V(GPIO4): 230.0 V | CT8(GPIO9): 1.000 A -230.0 W');

    assert.equal(status.readings[0].power, -230);
});

test('non-status lines are not status lines', () => {
    assert.equal(parseStatusLine('CT1 GPIO1: level 1650 mV | ac 24.50 mV | cov-zero 42.43 (noise +/-0.05) | connected | load'), null);
    assert.equal(parseStatusLine('  CT1 -> GPIO1'), null);
    assert.equal(parseStatusLine('WARNING: GPIO4 ADC signal is near its limits; check voltage sensor output.'), null);
});

test('clipping warning', () => {
    assert.equal(parseWarning('WARNING: GPIO4 ADC signal is near its limits; check voltage sensor output.'), 4);
    assert.equal(parseWarning('V(GPIO4): 230.0 V'), null);
});

test('pin table', () => {
    const pins = parsePins([
        '  CT1 -> GPIO1',
        '  CT2 -> GPIO2',
        '  CT3 -> GPIO3 [strapping pin]',
        '  CT4 -> GPIO5',
        '  CT5 -> UNASSIGNED',
        '  CT6 -> GPIO7',
        '  CT7 -> GPIO8',
        '  CT8 -> GPIO9',
        '  CT9 -> GPIO10',
    ]);

    assert.equal(pins.length, 9);
    assert.deepEqual(pins[2], { ct: 3, pin: 3 });
    assert.deepEqual(pins[4], { ct: 5, pin: 0 });
    assert.deepEqual(pins[8], { ct: 9, pin: 10 });
});

test('calibration table', () => {
    const calibration = parseCalibration([
        'CT1 -> GPIO1 | A/mV 0.12300 | zero 0.0012',
        'CT5 -> UNASSIGNED',
        'CT9 -> GPIO10 | A/mV 0.11870 | zero -0.0021',
    ]);

    assert.equal(calibration.voltage, null);
    assert.deepEqual(calibration.channels, [
        { ct: 1, pin: 1, a_per_mv: 0.123, zero_offset: 0.0012 },
        { ct: 5, pin: null, a_per_mv: null, zero_offset: null },
        { ct: 9, pin: 10, a_per_mv: 0.1187, zero_offset: -0.0021 },
    ]);
});

test('calibration picks up a voltage factor line when the sketch prints one', () => {
    const calibration = parseCalibration(['Voltage calibration: 1.0870', 'CT1 -> GPIO1 | A/mV 0.12300 | zero 0.0012']);

    assert.equal(calibration.voltage, 1.087);
    assert.equal(calibration.channels.length, 1);
});

test('raw CT readings', () => {
    const raw = parseCtInfo([
        'CT1 GPIO1: level 1650 mV | ac 24.50 mV | cov-zero 42.43 (noise +/-0.05) | connected | load',
        'CT2 GPIO2: level 1690 mV | ac 0.31 mV | cov-zero 0.54 (noise +/-0.01) | connected | no load',
        'CT4 GPIO5: level 12 mV | ac 0.02 mV | cov-zero 0.03 (noise +/-0.00) | NOT CONNECTED | no load',
    ]);

    assert.equal(raw.length, 3);
    assert.deepEqual(raw[0], { ct: 1, pin: 1, level_mv: 1650, ac_mv: 24.5, cov_zero: 42.43, noise: 0.05, connected: true, load: true });
    assert.equal(raw[1].load, false);
    assert.equal(raw[2].connected, false);
});

test('panel commands map to serial commands', () => {
    assert.deepEqual(buildSerialCommand({ type: 'pins' }, METER, 9), { text: 'pins', expected: 9, idle_ms: 800, timeout_ms: 8000, refresh: [] });
    assert.equal(buildSerialCommand({ type: 'pin', payload: { ct: 3, gpio: 5 } }, METER, 9).text, 'pin 3 5');
    assert.equal(buildSerialCommand({ type: 'pin', payload: { ct: 3, gpio: 0 } }, METER, 9).text, 'pin 3 0');
    assert.equal(buildSerialCommand({ type: 'swap', payload: { ct_a: 1, ct_b: 2 } }, METER, 9).text, 'swap 1 2');
    assert.equal(buildSerialCommand({ type: 'pinreset' }, METER, 9).text, 'pinreset');
    assert.equal(buildSerialCommand({ type: 'zero' }, METER, 7).expected, 7);
    assert.equal(buildSerialCommand({ type: 'calv', payload: { volts: 229.8 } }, METER, 9).text, 'calv 229.8');
    assert.equal(buildSerialCommand({ type: 'calp', payload: { ct: 2, watts: 85.5 } }, METER, 9).text, 'calp 2 85.5');
    assert.deepEqual(buildSerialCommand({ type: 'pin', payload: { ct: 3, gpio: 5 } }, METER, 9).refresh, ['pins', 'cal']);
});

test('unusable commands are refused', () => {
    assert.equal(buildSerialCommand({ type: 'reboot' }, METER, 9), null);
    assert.equal(buildSerialCommand({ type: 'pin', payload: { ct: 'x', gpio: 5 } }, METER, 9), null);
    assert.equal(buildSerialCommand({ type: 'calp', payload: { ct: 2 } }, METER, 9), null);
});
