/**
 * In-memory stand-in for the ESP32 meter. It answers the same serial commands
 * and prints the same lines as the real sketch, so the bridge can be exercised
 * without hardware:
 *
 *   node tools/fake-meter.mjs --port 7801
 *   node bridge/energy-bridge.mjs --port tcp://127.0.0.1:7801 --api http://127.0.0.1:8000 ...
 */
import net from 'node:net';

const PIN_V = 4;
const N_CT = 9;
const ALLOWED = [1, 2, 3, 5, 6, 7, 8, 9, 10];
const STRAPPING = new Set([3]);
const DEFAULT_PINS = [1, 2, 3, 5, 6, 7, 8, 9, 10];
const DEADBAND = 3;

const args = process.argv.slice(2);
const port = Number(args[args.indexOf('--port') + 1] || 7801);
const noMains = args.includes('--no-mains');
const noLoad = args.includes('--no-load');
const quiet = args.includes('--quiet');

const state = {
    pins: [...DEFAULT_PINS],
    zero: Array.from({ length: N_CT + 1 }, () => 0),
    aPerMv: Array.from({ length: N_CT + 1 }, () => 0.123),
    voltCal: 1.087,
};

const loads = [0, 1200, 85, 180, 2400, 0, 310, 0, 950, 60]; // watts per CT (index 0 unused)
const currentOf = (ct) => loads[ct] / 230;
/** CT4 and CT7 have no sensor clipped on (or are assigned to a pin with nothing on it). */
const connected = (ct) => ct !== 4 && ct !== 7;

function ctinfoLine(ct) {
    const pin = state.pins[ct - 1];
    if (!pin) {
        return null;
    }

    const ac = currentOf(ct) / state.aPerMv[ct];
    const level = 1650 + (ct % 3) * 40;
    const cov = connected(ct) ? ac * 1.732 : 0.2;

    return `CT${ct} GPIO${pin}: level ${level.toFixed(0)} mV | ac ${ac.toFixed(2)} mV | cov-zero ${cov.toFixed(2)} (noise +/-${(connected(ct) ? 0.05 : 0.01).toFixed(2)}) | ${connected(ct) ? 'connected' : 'NOT CONNECTED'} | ${loads[ct] > DEADBAND ? 'load' : 'no load'}`;
}

function statusLine() {
    const parts = [];
    const voltage = noMains ? 0.3 : 229.6 * state.voltCal / 1.087;

    if (voltage < 50) {
        parts.push(`V(GPIO${PIN_V}): ${voltage.toFixed(1)} V`);
    } else {
        parts.push(`V(GPIO${PIN_V}): ${voltage.toFixed(1)} V`);
    }

    let any = false;
    for (let ct = 1; ct <= N_CT; ct++) {
        const pin = state.pins[ct - 1];
        if (!pin || !connected(ct)) {
            continue; // unassigned or not connected
        }

        any = true;
        const watts = noLoad ? 0 : loads[ct];

        if (watts > DEADBAND) {
            parts.push(`CT${ct}(GPIO${pin}): ${currentOf(ct).toFixed(3)} A ${watts.toFixed(1)} W`);
        } else {
            parts.push(`CT${ct}(GPIO${pin}): 0.0 W (no load)`);
        }
    }

    if (!any) {
        parts.push('no CTs connected');
    }

    if (noMains) {
        parts.push('-- no mains --');
    }

    return parts.join(' | ');
}

function pinsLine() {
    const out = [];
    for (let ct = 1; ct <= N_CT; ct++) {
        const pin = state.pins[ct - 1];
        out.push(pin ? `  CT${ct} -> GPIO${pin}${STRAPPING.has(pin) ? ' [strapping pin]' : ''}` : `  CT${ct} -> UNASSIGNED`);
    }
    return out;
}

function calLine() {
    const out = [];
    for (let ct = 1; ct <= N_CT; ct++) {
        const pin = state.pins[ct - 1];
        out.push(pin ? `CT${ct} -> GPIO${pin} | A/mV ${state.aPerMv[ct].toFixed(5)} | zero ${state.zero[ct].toFixed(4)}` : `CT${ct} -> UNASSIGNED`);
    }
    return out;
}

function zeroLines() {
    const out = [];
    for (let ct = 1; ct <= N_CT; ct++) {
        const pin = state.pins[ct - 1];
        if (pin && connected(ct)) {
            state.zero[ct] = 0.0012 * ct;
            out.push(`CT${ct} GPIO${pin} zero offset saved: ${state.zero[ct].toFixed(4)}`);
        }
    }
    return out;
}

function write(socket, lines) {
    for (const line of lines) {
        socket.write(`${line}\r\n`);
        if (!quiet) {
            console.log(`<- ${line}`);
        }
    }
}

function handleCommand(socket, raw) {
    const line = raw.trim();
    if (line === '') {
        return;
    }

    if (!quiet) {
        console.log(`-> ${line}`);
    }

    const parts = line.split(/\s+/);
    const cmd = parts[0].toLowerCase();

    if (cmd === 'pins') {
        write(socket, pinsLine());
    } else if (cmd === 'cal') {
        write(socket, calLine());
    } else if (cmd === 'ctinfo') {
        for (let ct = 1; ct <= N_CT; ct++) {
            const info = ctinfoLine(ct);
            if (info) {
                write(socket, [info]);
            }
        }
    } else if (cmd === 'zero') {
        write(socket, ['Zeroing CTs...']);
        write(socket, zeroLines());
    } else if (cmd === 'pinreset') {
        state.pins = [...DEFAULT_PINS];
        write(socket, ['Pin table reset to defaults']);
        write(socket, pinsLine());
    } else if (cmd === 'pin') {
        const ct = Number(parts[1]);
        const gpio = Number(parts[2]);
        if (!(ct >= 1 && ct <= N_CT) || !ALLOWED.includes(gpio)) {
            write(socket, ['Usage: pin <ct 1-9> <gpio>']);
            return;
        }
        const other = state.pins.indexOf(gpio);
        if (other !== -1 && other !== ct - 1) {
            state.pins[other] = state.pins[ct - 1];
        }
        state.pins[ct - 1] = gpio;
        write(socket, [`CT${ct} -> GPIO${gpio}${STRAPPING.has(gpio) ? ' [strapping pin]' : ''}`]);
        write(socket, pinsLine());
    } else if (cmd === 'swap') {
        const a = Number(parts[1]);
        const b = Number(parts[2]);
        if (!(a >= 1 && a <= N_CT) || !(b >= 1 && b <= N_CT) || a === b) {
            write(socket, ['Usage: swap <ctA> <ctB>']);
            return;
        }
        const tmp = state.pins[a - 1];
        state.pins[a - 1] = state.pins[b - 1];
        state.pins[b - 1] = tmp;
        write(socket, [`Swapped CT${a} and CT${b}`]);
        write(socket, pinsLine());
    } else if (cmd === 'calv') {
        const volts = Number(parts[1]);
        if (!(volts > 0)) {
            write(socket, ['Usage: calv <real volts>']);
            return;
        }
        const measured = 229.6 * state.voltCal / 1.087;
        state.voltCal *= volts / measured;
        write(socket, [`Voltage calibration saved: ${state.voltCal.toFixed(4)}`]);
    } else if (cmd === 'calp') {
        const ct = Number(parts[1]);
        const watts = Number(parts[2]);
        if (!(ct >= 1 && ct <= N_CT) || !(watts > 0)) {
            write(socket, ['Usage: calp <ct> <real watts>']);
            return;
        }
        state.aPerMv[ct] *= watts / Math.max(1, loads[ct]);
        write(socket, [`CT${ct} calibration saved: A/mV ${state.aPerMv[ct].toFixed(5)}`]);
    } else if (cmd === 'help') {
        write(socket, ['Commands: pins | pin <ct> <gpio> | swap <a> <b> | pinreset | ctinfo | zero | calv <volts> | calp <ct> <watts> | cal | help']);
    } else if (cmd === 'v1.087' || cmd.startsWith('v4:')) {
        write(socket, ['OK']);
    } else if (cmd.startsWith('c')) {
        write(socket, ['OK']);
    } else {
        write(socket, [`Unknown command: ${line}`]);
    }
}

const server = net.createServer((socket) => {
    console.log('meter connected');

    let buffer = '';
    socket.on('data', (chunk) => {
        buffer += chunk.toString('utf8');
        const lines = buffer.split(/\r?\n/);
        buffer = lines.pop() ?? '';
        for (const line of lines) {
            handleCommand(socket, line);
        }
    });

    socket.on('close', () => console.log('meter disconnected'));

    const tick = () => {
        if (!socket.destroyed) {
            socket.write(`${statusLine()}\r\n`);
        }
    };

    tick();
    const timer = setInterval(tick, 2000);
    socket.on('close', () => clearInterval(timer));
});

server.listen(port, '127.0.0.1', () => {
    console.log(`fake meter listening on tcp://127.0.0.1:${port}`);
});
