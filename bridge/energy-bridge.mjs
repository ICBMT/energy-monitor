#!/usr/bin/env node
/**
 * Energy Monitor serial bridge.
 *
 * The ESP32 meter runs its stock sketch: it only talks over USB serial. This
 * program reads that serial output, uploads the readings to the Energy Monitor
 * device API, and runs the commissioning commands the panel queues (pin table,
 * zero, calibration).
 *
 *   node bridge/energy-bridge.mjs \
 *       --api https://energy.example.com \
 *       --device-uuid esp32-meter-0001 \
 *       --claim-code ABCD1234 \
 *       --port /dev/ttyUSB0
 *
 * Everything it needs to resume after a restart (device token, energy that was
 * measured but not yet accepted by the server) is kept in a state file.
 */
import fs from 'node:fs';
import net from 'node:net';
import os from 'node:os';
import path from 'node:path';
import { fileURLToPath, pathToFileURL } from 'node:url';

import { buildSerialCommand, isTableCommand, parseCalibration, parseCtInfo, parsePins, parseStatusLine, parseWarning } from './lib/parse.mjs';

const VERSION = '1.0.0';
const SCRIPT_DIR = path.dirname(fileURLToPath(import.meta.url));

/** The device API allows 120 requests a minute; stay below it. */
const MAX_REQUESTS_PER_MINUTE = 100;
/** Gaps longer than this are not integrated into energy (the link was down). */
const MAX_INTEGRATION_GAP_MS = 10_000;
const NO_LINE_WARNING_MS = 15_000;
const NO_LINE_REOPEN_MS = 45_000;
const HEARTBEAT_AFTER_MS = 30_000;
const CONFIG_REFRESH_MS = 60_000;
const COMMAND_POLL_MS = 5_000;
const RESYNC_CHANNELS_MS = 10 * 60_000;
const STATE_SAVE_MS = 30_000;

const DEFAULT_METER = {
    label: 'esp32-9ct',
    voltage_pin: 4,
    ct_count: 9,
    allowed_pins: [1, 2, 3, 5, 6, 7, 8, 9, 10],
};

// ---------------------------------------------------------------------------
// Configuration
// ---------------------------------------------------------------------------

function parseArgs(argv) {
    const out = {};

    for (let i = 0; i < argv.length; i++) {
        const arg = argv[i];

        if (!arg.startsWith('--')) {
            continue;
        }

        const eq = arg.indexOf('=');

        if (eq !== -1) {
            out[arg.slice(2, eq)] = arg.slice(eq + 1);
            continue;
        }

        const key = arg.slice(2);
        const next = argv[i + 1];

        if (next === undefined || next.startsWith('--')) {
            out[key] = true;
        } else {
            out[key] = next;
            i++;
        }
    }

    return out;
}

function defaultStateFile(deviceUuid) {
    const base = process.platform === 'win32' ? process.env.APPDATA ?? os.homedir() : path.join(os.homedir(), '.config');
    const safe = deviceUuid.replace(/[^A-Za-z0-9._-]/g, '_');

    return path.join(base, 'energy-monitor', `bridge-${safe}.json`);
}

function loadConfig(argv) {
    const args = parseArgs(argv);

    if (args.help) {
        printHelp();
        process.exit(0);
    }

    const configPath = args.config ?? process.env.ENERGY_BRIDGE_CONFIG ?? path.join(SCRIPT_DIR, 'bridge.config.json');
    let file = {};

    if (fs.existsSync(configPath)) {
        try {
            file = JSON.parse(fs.readFileSync(configPath, 'utf8'));
        } catch (error) {
            throw new Error(`Could not read ${configPath}: ${error.message}`);
        }
    }

    const env = process.env;
    const pick = (cli, envValue, fileValue, fallback) => cli ?? envValue ?? fileValue ?? fallback;
    const deviceUuid = pick(args['device-uuid'], env.ENERGY_DEVICE_UUID, file.device_uuid, null);

    if (typeof deviceUuid !== 'string' || deviceUuid === '') {
        throw new Error('Missing --device-uuid (or ENERGY_DEVICE_UUID, or device_uuid in bridge.config.json).');
    }

    const meter = { ...DEFAULT_METER, ...(file.meter ?? {}) };
    const syncChannels = pick(args['sync-channels'], env.ENERGY_SYNC_CHANNELS, file.sync_channels, 'assigned');

    if (!['assigned', 'all', 'none'].includes(syncChannels)) {
        throw new Error('--sync-channels must be assigned, all or none.');
    }

    const intervalOverride = pick(args.interval, env.ENERGY_INTERVAL, file.interval_seconds, null);

    if (intervalOverride !== null && !Number.isFinite(Number(intervalOverride))) {
        throw new Error('--interval must be a number of seconds.');
    }

    if (args.capture !== undefined && typeof args.capture !== 'string') {
        throw new Error('--capture needs a file name.');
    }

    return {
        apiUrl: String(pick(args.api, env.ENERGY_API_URL, file.api_url, 'http://127.0.0.1:8000')).replace(/\/+$/, ''),
        port: String(pick(args.port, env.ENERGY_PORT, file.port, 'auto')),
        baudRate: Number(pick(args.baud, env.ENERGY_BAUD, file.baud_rate, 115200)),
        deviceUuid,
        claimCode: pick(args['claim-code'], env.ENERGY_CLAIM_CODE, file.claim_code, null),
        token: pick(args.token, env.ENERGY_DEVICE_TOKEN, file.token, null),
        stateFile: pick(args.state, env.ENERGY_STATE_FILE, file.state_file, null) ?? defaultStateFile(deviceUuid),
        captureFile: pick(args.capture, null, file.capture_file, null),
        meter,
        syncChannels,
        intervalSeconds: intervalOverride === null ? null : Math.min(3600, Math.max(10, Number(intervalOverride) || 60)),
        sampleSeconds: Number(args['sample-seconds'] ?? 15),
        once: args.once === true,
        dryRun: args['dry-run'] === true,
        logLevel: args.verbose === true ? 'debug' : args.quiet === true ? 'warn' : String(pick(null, env.ENERGY_LOG_LEVEL, file.log_level, 'info')),
        configPath: fs.existsSync(configPath) ? configPath : null,
    };
}

function printHelp() {
    console.log(`Energy Monitor serial bridge ${VERSION}

Usage: node bridge/energy-bridge.mjs --device-uuid <uuid> [options]

Required:
  --device-uuid <uuid>     The meter's device_uuid as provisioned in the panel
  --claim-code <code>      Sticker claim code; only needed the first time, to fetch the device token
  --token <token>          Use this device token instead of activating

Connection:
  --api <url>              Base URL of the app (default http://127.0.0.1:8000)
  --port <port>            Serial port (/dev/ttyUSB0, COM3), tcp://host:port, stdin://, or auto (default)
  --baud <rate>            Baud rate (default 115200)

Behaviour:
  --interval <seconds>     Override the reporting interval from the panel
  --sync-channels <mode>   assigned (default), all, or none: which CT channels the server should create
  --state <file>           State file (default ~/.config/energy-monitor/bridge-<uuid>.json)
  --capture <file>         Append every serial line to this file (for troubleshooting)
  --once                   Read the meter once, upload, and exit
  --sample-seconds <n>     With --once: how long to collect before uploading (default 15)
  --dry-run                Print what would be uploaded; send nothing
  --verbose / --quiet      Log level
  --config <file>          JSON config file (default bridge/bridge.config.json when it exists)

Every option can also be set in the config file or through the environment
(ENERGY_API_URL, ENERGY_PORT, ENERGY_DEVICE_UUID, ENERGY_CLAIM_CODE,
ENERGY_DEVICE_TOKEN, ENERGY_STATE_FILE, ENERGY_SYNC_CHANNELS, ENERGY_LOG_LEVEL).
`);
}

// ---------------------------------------------------------------------------
// Logging
// ---------------------------------------------------------------------------

const LEVELS = { debug: 10, info: 20, warn: 30, error: 40 };

function createLogger(level) {
    const min = LEVELS[level] ?? LEVELS.info;
    const write = (name, stream) => (message, detail) => {
        if (LEVELS[name] < min) {
            return;
        }

        const suffix = detail === undefined || detail === '' ? '' : ` ${typeof detail === 'string' ? detail : JSON.stringify(detail)}`;
        stream(`${new Date().toISOString()} ${name.toUpperCase().padEnd(5)} ${message}${suffix}`);
    };

    return {
        debug: write('debug', console.log),
        info: write('info', console.log),
        warn: write('warn', console.error),
        error: write('error', console.error),
    };
}

const sleep = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

function round(value, digits) {
    const factor = 10 ** digits;
    return Math.round(value * factor) / factor;
}

// ---------------------------------------------------------------------------
// State
// ---------------------------------------------------------------------------

class StateStore {
    constructor(file, log) {
        this.file = file;
        this.log = log;
        this.dirty = false;
        this.data = {
            device_uuid: null,
            device_token: null,
            energy_wh: {},
            pending_batch: null,
            synced_ct_inputs: null,
        };
    }

    load() {
        try {
            if (fs.existsSync(this.file)) {
                const parsed = JSON.parse(fs.readFileSync(this.file, 'utf8'));
                this.data = { ...this.data, ...parsed };
            }
        } catch (error) {
            this.log.warn(`Could not read the state file ${this.file}: ${error.message}. Starting with empty state.`);
        }
    }

    save() {
        try {
            fs.mkdirSync(path.dirname(this.file), { recursive: true, mode: 0o700 });
            const temp = `${this.file}.tmp`;
            fs.writeFileSync(temp, `${JSON.stringify(this.data, null, 2)}\n`, { mode: 0o600 });
            fs.renameSync(temp, this.file);
            this.dirty = false;
        } catch (error) {
            this.log.warn(`Could not write the state file ${this.file}: ${error.message}`);
        }
    }
}

// ---------------------------------------------------------------------------
// Device API client
// ---------------------------------------------------------------------------

class ApiError extends Error {
    constructor(status, code, message, data = null) {
        super(message);
        this.name = 'ApiError';
        this.status = status;
        this.code = code;
        this.data = data;
    }
}

class RateLimiter {
    constructor(maxPerMinute) {
        this.max = maxPerMinute;
        this.hits = [];
    }

    async take() {
        const now = Date.now();
        this.hits = this.hits.filter((time) => now - time < 60_000);

        if (this.hits.length >= this.max) {
            await sleep(60_000 - (now - this.hits[0]) + 50);
            return this.take();
        }

        this.hits.push(now);
    }
}

class ApiClient {
    constructor({ baseUrl, getToken, log, dryRun, timeoutMs = 10_000 }) {
        this.baseUrl = baseUrl;
        this.getToken = getToken;
        this.log = log;
        this.dryRun = dryRun;
        this.timeoutMs = timeoutMs;
        this.limiter = new RateLimiter(MAX_REQUESTS_PER_MINUTE);
    }

    async request(method, endpoint, { body, auth = true } = {}) {
        if (this.dryRun) {
            this.log.info(`[dry-run] ${method} ${endpoint}`, body === undefined ? '' : body);
            return { ok: true, dry_run: true };
        }

        await this.limiter.take();

        const headers = { Accept: 'application/json' };

        if (body !== undefined) {
            headers['Content-Type'] = 'application/json';
        }

        if (auth) {
            const token = this.getToken();

            if (!token) {
                throw new ApiError(401, 'no_token', 'No device token is stored yet.');
            }

            headers['X-Device-Token'] = token;
        }

        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), this.timeoutMs);
        let response;

        try {
            response = await fetch(`${this.baseUrl}${endpoint}`, {
                method,
                headers,
                body: body === undefined ? undefined : JSON.stringify(body),
                signal: controller.signal,
            });
        } catch (error) {
            throw new ApiError(0, 'network', `${method} ${endpoint} failed: ${error.message}`);
        } finally {
            clearTimeout(timer);
        }

        const text = await response.text();
        let data = null;

        try {
            data = text === '' ? null : JSON.parse(text);
        } catch {
            data = { message: text.slice(0, 300) };
        }

        if (!response.ok) {
            throw new ApiError(
                response.status,
                data?.error ?? 'http_error',
                data?.message ?? `${method} ${endpoint} returned ${response.status}.`,
                data,
            );
        }

        return data;
    }

    get(endpoint) {
        return this.request('GET', endpoint);
    }

    post(endpoint, body) {
        return this.request('POST', endpoint, { body });
    }
}

// ---------------------------------------------------------------------------
// Serial transports
// ---------------------------------------------------------------------------

function createLineReader(onLine) {
    let buffer = '';

    return (chunk) => {
        buffer += chunk.toString('utf8');
        const parts = buffer.split(/\r?\n/);
        buffer = parts.pop() ?? '';

        if (buffer.length > 8192) {
            buffer = ''; // a partial line this long is noise
        }

        for (const part of parts) {
            const line = part.trim();

            if (line !== '') {
                onLine(line);
            }
        }
    };
}

async function openSerial(portPath, baudRate) {
    let SerialPort;

    try {
        ({ SerialPort } = await import('serialport'));
    } catch {
        throw new Error('The "serialport" package is not installed. Run "npm install" inside the bridge/ directory.');
    }

    const port = new SerialPort({ path: portPath, baudRate, autoOpen: false });
    await new Promise((resolve, reject) => {
        port.open((error) => (error ? reject(error) : resolve()));
    });

    return {
        describe: `${portPath} at ${baudRate} baud`,
        write: (text) => {
            port.write(text, (error) => {
                if (error) {
                    console.error(`Could not write to ${portPath}: ${error.message}`);
                }
            });
        },
        close: () => new Promise((resolve) => port.close(() => resolve())),
        on: (event, handler) => port.on(event, handler),
    };
}

function openTcp(target) {
    const separator = target.lastIndexOf(':');
    const host = separator === -1 ? '127.0.0.1' : target.slice(0, separator);
    const port = Number(separator === -1 ? target : target.slice(separator + 1));

    return new Promise((resolve, reject) => {
        const socket = net.createConnection({ host, port });
        const onError = (error) => reject(error);

        socket.once('error', onError);
        socket.once('connect', () => {
            socket.off('error', onError);
            resolve({
                describe: `tcp://${host}:${port}`,
                write: (text) => socket.write(text),
                close: () =>
                    new Promise((done) => {
                        socket.end();
                        socket.once('close', () => done());
                        setTimeout(done, 500);
                    }),
                on: (event, handler) => {
                    if (event === 'data') {
                        socket.on('data', handler);
                    } else {
                        socket.on(event, handler);
                    }
                },
            });
        });
    });
}

function openStdin() {
    return Promise.resolve({
        describe: 'stdin (read only)',
        write: () => {},
        close: () => Promise.resolve(),
        on: (event, handler) => {
            if (event === 'data') {
                process.stdin.on('data', handler);
            }
        },
    });
}

function listSerialCandidates() {
    const candidates = [];

    try {
        for (const entry of fs.readdirSync('/dev/serial/by-id')) {
            candidates.push(path.join('/dev/serial/by-id', entry));
        }
    } catch {
        // no by-id directory
    }

    try {
        for (const entry of fs.readdirSync('/dev')) {
            if (/^(ttyUSB|ttyACM|cu\.usb|tty\.usb)/.test(entry)) {
                candidates.push(path.join('/dev', entry));
            }
        }
    } catch {
        // no /dev
    }

    return candidates;
}

async function openTransport(spec, baudRate, log) {
    if (spec.startsWith('tcp://')) {
        return openTcp(spec.slice('tcp://'.length));
    }

    if (spec === 'stdin://') {
        return openStdin();
    }

    if (spec !== 'auto') {
        return openSerial(spec, baudRate);
    }

    if (process.platform === 'win32') {
        throw new Error('Automatic port detection is not available on Windows. Pass --port COM3 (check Device Manager).');
    }

    const candidates = listSerialCandidates();

    if (candidates.length === 0) {
        throw new Error('No serial port found. Connect the meter and pass --port /dev/ttyUSB0.');
    }

    const opened = [];
    let lastError = null;

    for (const candidate of candidates) {
        try {
            opened.push({ candidate, transport: await openSerial(candidate, baudRate) });
        } catch (error) {
            lastError = error;
            log.debug(`Cannot open ${candidate}: ${error.message}`);
        }
    }

    if (opened.length === 0) {
        throw new Error(
            `Found ${candidates.length} serial port(s) but none could be opened (${lastError?.message ?? 'unknown error'}). ` +
                'On Linux add your user to the dialout group and log in again.',
        );
    }

    if (opened.length > 1) {
        log.warn(`Several serial ports answered (${opened.map((entry) => entry.candidate).join(', ')}). Using ${opened[0].candidate}; pass --port to choose another.`);
    }

    for (const entry of opened.slice(1)) {
        await entry.transport.close();
    }

    return opened[0].transport;
}

// ---------------------------------------------------------------------------
// Bridge
// ---------------------------------------------------------------------------

class Bridge {
    constructor({ config, log, state, api }) {
        this.config = config;
        this.log = log;
        this.state = state;
        this.api = api;

        this.running = false;
        this.transport = null;
        this.connected = false;
        this.lastLineAt = 0;
        this.lastOutputAt = 0;
        this.capture = null;
        this.lock = Promise.resolve();

        this.window = this.newWindow();
        this.lastSampleAt = new Map();
        this.energyWh = state.data.energy_wh;
        this.knownCtInputs = new Set();
        this.intervalSeconds = config.intervalSeconds ?? 60;

        this.pins = null;
        this.calibration = null;
        this.raw = null;
        this.clip = false;
        this.mains = null;

        this.uploading = false;
        this.uploadBlockedUntil = 0;
        this.uploadFailures = 0;
        this.lastContactAt = 0;
        this.lastBatchAt = 0;
        this.commandBusy = false;
        this.lastResyncAt = 0;
        this.released = false;
        this.batchSeq = 0;
        this.shortId = config.deviceUuid.replace(/[^A-Za-z0-9._-]/g, '').slice(0, 24) || 'meter';
        this.timers = [];
        this.stopped = null;
        this.uploadTask = null;
        this.everConnected = false;
        this.firstRead = new Promise((resolve) => {
            this.firstReadDone = resolve;
        });
    }

    newWindow() {
        return {
            startedAt: 0,
            samples: 0,
            voltage: { sum: 0, n: 0, min: Infinity, max: -Infinity },
            cts: new Map(),
        };
    }

    // -- lifecycle ---------------------------------------------------------

    async start() {
        this.running = true;

        this.timers.push(setInterval(() => this.tick(), 1000));
        this.timers.push(setInterval(() => this.pollCommands(), COMMAND_POLL_MS));
        this.timers.push(setInterval(() => this.refreshConfig(), CONFIG_REFRESH_MS));

        this.refreshConfig().catch(() => {});
        const link = this.connectLoop();

        if (this.config.once) {
            const deadline = Date.now() + 30_000;

            while (this.running && !this.everConnected && Date.now() < deadline) {
                await sleep(250);
            }

            if (!this.everConnected) {
                this.log.error('No meter answered on the serial port.');
                process.exitCode = 1;
            } else {
                // Let the pin table and the channel sync finish before the one upload.
                await Promise.race([this.firstRead, sleep(30_000)]);
                await sleep(Math.max(5, this.config.sampleSeconds) * 1000);
                await this.flush(true);
                await this.runExclusive(() => this.uploadSnapshot());
            }

            await this.stop();
        }

        await link;
    }

    async stop() {
        if (this.stopped) {
            return this.stopped;
        }

        this.stopped = (async () => {
            this.running = false;

            for (const timer of this.timers) {
                clearInterval(timer);
            }

            if (this.transport) {
                await this.transport.close().catch(() => {});
            }

            if (this.state.dirty) {
                this.state.save();
            }
        })();

        return this.stopped;
    }

    async connectLoop() {
        let attempt = 0;

        while (this.running) {
            try {
                const transport = await openTransport(this.config.port, this.config.baudRate, this.log);
                attempt = 0;
                await this.useTransport(transport);
            } catch (error) {
                if (this.running) {
                    this.log.warn(`Serial link unavailable: ${error.message}`);
                }
            }

            if (!this.running) {
                break;
            }

            attempt++;
            await sleep(Math.min(30_000, 2000 * attempt));
        }
    }

    async useTransport(transport) {
        this.transport = transport;
        this.connected = true;
        this.lastLineAt = Date.now();
        this.log.info(`Meter connected on ${transport.describe}`);

        const closed = new Promise((resolve) => {
            const finish = () => {
                if (this.transport === transport) {
                    this.connected = false;
                    this.transport = null;
                    this.capture?.finish('disconnected');
                }

                resolve();
            };

            transport.on('close', finish);
            transport.on('error', (error) => {
                this.log.warn(`Serial link error: ${error.message}`);
                finish();
            });
            transport.on('data', createLineReader((line) => this.onLine(line)));
        });

        // Give the meter a moment to boot (opening a port can reset it), then read its tables.
        await sleep(1500);

        this.everConnected = true;

        if (this.connected) {
            await this.initialRead().catch((error) => this.log.warn(`Could not read the meter tables: ${error.message}`));
        }

        this.firstReadDone();

        await closed;
        this.log.warn('Meter disconnected');
    }

    // -- serial input ------------------------------------------------------

    onLine(line) {
        this.lastLineAt = Date.now();

        if (this.config.captureFile) {
            try {
                fs.appendFileSync(this.config.captureFile, `${new Date().toISOString()} ${line}\n`);
            } catch {
                // capturing is best effort
            }
        }

        const status = parseStatusLine(line);

        if (status !== null) {
            this.log.debug(`status ${line}`);
            this.handleStatus(status);
            return;
        }

        const warningPin = parseWarning(line);

        if (warningPin !== null) {
            if (!this.clip) {
                this.log.warn(`The meter reports that the voltage input on GPIO${warningPin} is near its ADC limits. Check the voltage sensor.`);
                this.clip = true;
                this.scheduleSnapshot();
            }
            return;
        }

        this.lastOutputAt = Date.now();
        const capture = this.capture;

        if (capture && !capture.done) {
            if (line.toLowerCase() === capture.text.toLowerCase()) {
                return; // the sketch echoes what was typed
            }

            capture.push(line);
            return;
        }

        this.log.debug(`meter: ${line}`);
    }

    handleStatus(status) {
        const now = Date.now();
        this.mains = status.mains;

        if (!status.mains) {
            return; // without mains voltage the CT readings are meaningless
        }

        const window = this.window;

        if (window.samples === 0) {
            window.startedAt = now;
        }

        window.samples++;
        window.voltage.sum += status.voltage;
        window.voltage.n++;
        window.voltage.min = Math.min(window.voltage.min, status.voltage);
        window.voltage.max = Math.max(window.voltage.max, status.voltage);

        for (const reading of status.readings) {
            let accumulator = window.cts.get(reading.ct);

            if (!accumulator) {
                accumulator = { sumPower: 0, sumCurrent: 0, n: 0, minCurrent: Infinity, maxCurrent: -Infinity };
                window.cts.set(reading.ct, accumulator);
            }

            accumulator.sumPower += reading.power;
            accumulator.sumCurrent += reading.current;
            accumulator.n++;
            accumulator.minCurrent = Math.min(accumulator.minCurrent, reading.current);
            accumulator.maxCurrent = Math.max(accumulator.maxCurrent, reading.current);

            const last = this.lastSampleAt.get(reading.ct);
            const gap = last === undefined ? 0 : now - last;

            if (gap > 0 && gap <= MAX_INTEGRATION_GAP_MS) {
                this.energyWh[reading.ct] = (this.energyWh[reading.ct] ?? 0) + (reading.power * gap) / 3_600_000;
                this.state.dirty = true;
            }

            this.lastSampleAt.set(reading.ct, now);
        }
    }

    // -- serial commands ---------------------------------------------------

    runExclusive(task) {
        const previous = this.lock;
        let release;
        this.lock = new Promise((resolve) => {
            release = resolve;
        });

        return previous.then(task).finally(() => release());
    }

    /**
     * Wait until the meter has stopped talking, so the tail of an earlier
     * answer cannot be mistaken for the answer to the next command.
     */
    drain(quietMs = 200, maxMs = 1500) {
        const started = Date.now();

        return new Promise((resolve) => {
            const check = () => {
                const now = Date.now();

                if (!this.running || !this.connected || now - this.lastOutputAt >= quietMs || now - started >= maxMs) {
                    resolve();
                } else {
                    setTimeout(check, 40);
                }
            };

            check();
        });
    }

    async serialCommand(text, { expected = 1, idleMs = 800, timeoutMs = 8000 } = {}) {
        await this.drain();

        if (!this.connected || !this.transport) {
            throw new Error('The meter is not connected.');
        }

        return new Promise((resolve) => {
            const capture = {
                text,
                lines: [],
                done: false,
                idleMs,
                idleTimer: null,
                timeoutTimer: null,
                finish: (reason) => {
                    if (capture.done) {
                        return;
                    }

                    capture.done = true;
                    clearTimeout(capture.idleTimer);
                    clearTimeout(capture.timeoutTimer);

                    if (this.capture === capture) {
                        this.capture = null;
                    }

                    resolve({ lines: capture.lines, reason });
                },
                push: (line) => {
                    capture.lines.push(line);
                    clearTimeout(capture.idleTimer);

                    if (capture.lines.length >= expected) {
                        capture.finish('complete');
                    } else {
                        capture.idleTimer = setTimeout(() => capture.finish('idle'), idleMs);
                    }
                },
            };

            this.capture = capture;
            capture.timeoutTimer = setTimeout(() => capture.finish('timeout'), timeoutMs);
            // Before the first line arrives, wait longer: some commands measure first.
            capture.idleTimer = setTimeout(() => capture.finish('idle'), Math.min(timeoutMs, Math.max(idleMs, 5000)));
            this.log.debug(`> ${text}`);
            this.transport.write(`${text}\n`);
        });
    }

    assignedCts() {
        return (this.pins ?? []).filter((row) => row.pin > 0).map((row) => row.ct);
    }

    async readTable(type) {
        const expected = type === 'ctinfo' ? Math.max(1, this.assignedCts().length) : this.config.meter.ct_count;
        const timeoutMs = type === 'ctinfo' ? 15_000 : 8000;
        const result = await this.serialCommand(type, { expected, timeoutMs });

        if (result.lines.length === 0) {
            return false;
        }

        return this.applyTable(type, result.lines, expected);
    }

    /**
     * Keep a table the meter printed. An incomplete table is refused so the
     * panel never shows a half-read pin table as the current one.
     */
    applyTable(type, lines, expected) {
        const maxCt = this.config.meter.ct_count;
        const inRange = (rows) => rows.filter((row) => row.ct >= 1 && row.ct <= maxCt);
        const parsed =
            type === 'pins' ? inRange(parsePins(lines)) : type === 'cal' ? inRange(parseCalibration(lines).channels) : inRange(parseCtInfo(lines));

        if (parsed.length < expected) {
            this.log.warn(`The meter answered "${type}" with ${parsed.length} of ${expected} lines; the previous table is kept.`);
            return false;
        }

        if (type === 'pins') {
            this.pins = parsed;
        } else if (type === 'cal') {
            const calibration = parseCalibration(lines);
            calibration.channels = parsed;
            this.calibration = calibration;
        } else {
            this.raw = parsed;
        }

        return true;
    }

    async initialRead() {
        await this.runExclusive(async () => {
            if (!(await this.readTable('pins'))) {
                this.log.warn('The meter did not answer the "pins" command. Check that the right serial port is connected.');
                return;
            }

            this.log.info(`Pin table: ${this.pins.map((row) => `CT${row.ct}→${row.pin === 0 ? '—' : `GPIO${row.pin}`}`).join(' ')}`);
            await this.syncChannels(true);
            await this.readTable('cal');
            await this.readTable('ctinfo');
            await this.uploadSnapshot();
        });
    }

    scheduleSnapshot() {
        setTimeout(() => {
            if (this.running) {
                this.uploadSnapshot().catch(() => {});
            }
        }, 2000);
    }

    async uploadSnapshot() {
        if (this.pins === null) {
            return;
        }

        const snapshot = {
            captured_at: new Date().toISOString(),
            clip: this.clip,
            mains: this.mains,
            firmware: {
                label: this.config.meter.label,
                voltage_pin: this.config.meter.voltage_pin,
                ct_count: this.config.meter.ct_count,
                allowed_pins: this.config.meter.allowed_pins,
            },
            pins: this.pins,
            calibration: this.calibration,
            raw: this.raw,
        };

        try {
            await this.api.post('/api/device/commissioning', snapshot);
            this.clip = false;
        } catch (error) {
            this.log.warn(`Could not upload the commissioning snapshot: ${error.message}`);
        }
    }

    async syncChannels(force = false) {
        if (this.config.syncChannels === 'none' || this.pins === null) {
            return;
        }

        const ctInputs =
            this.config.syncChannels === 'all'
                ? Array.from({ length: this.config.meter.ct_count }, (_, index) => index + 1)
                : this.assignedCts();

        if (ctInputs.length === 0) {
            return;
        }

        const key = ctInputs.join(',');
        const due = Date.now() - this.lastResyncAt > RESYNC_CHANNELS_MS;

        if (!force && !due && key === this.state.data.synced_ct_inputs) {
            return;
        }

        try {
            const result = await this.api.post('/api/device/channels/sync', { ct_inputs: ctInputs });
            this.lastResyncAt = Date.now();

            if (key !== this.state.data.synced_ct_inputs || result.created > 0) {
                this.log.info(`Channels on the server: ${result.channels?.length ?? '?'} (${result.created ?? 0} created) for CT ${key}`);
            }

            this.state.data.synced_ct_inputs = key;
            this.state.save();
        } catch (error) {
            this.log.warn(`Could not sync channels: ${error.message}`);
        }

        await this.refreshConfig();
    }

    // -- panel commands ----------------------------------------------------

    async pollCommands() {
        if (!this.running || this.commandBusy || !this.connected || this.released) {
            return;
        }

        let result;

        try {
            result = await this.api.get('/api/device/commands');
        } catch (error) {
            this.log.debug(`Command poll failed: ${error.message}`);
            return;
        }

        const command = result?.commands?.[0];

        if (!command || new Date(command.expires_at).getTime() <= Date.now()) {
            return;
        }

        this.commandBusy = true;

        try {
            await this.executeCommand(command);
        } catch (error) {
            this.log.warn(`Command ${command.type} failed: ${error.message}`);
        } finally {
            this.commandBusy = false;
        }
    }

    async executeCommand(command) {
        const spec = buildSerialCommand(command, this.config.meter, this.assignedCts().length);

        if (spec === null) {
            await this.reportCommand(command, 'failed', [], `The bridge cannot run "${command.type}" with payload ${JSON.stringify(command.payload ?? {})}.`);
            return;
        }

        const output = [];
        let status = 'completed';
        let error = null;

        try {
            const result = await this.serialCommand(spec.text, {
                expected: spec.expected,
                idleMs: spec.idle_ms,
                timeoutMs: spec.timeout_ms,
            });

            output.push(...result.lines);

            const rejection = result.lines.find((line) => /^\s*(usage\s*:|unknown command)/i.test(line));

            if (result.lines.length === 0) {
                status = 'failed';
                error = 'The meter did not answer.';
            } else if (result.reason === 'timeout') {
                status = 'failed';
                error = 'The meter did not finish answering in time.';
            } else if (rejection !== undefined) {
                status = 'failed';
                error = `The meter rejected the command: ${rejection.trim()}`;
            }

            if (isTableCommand(spec.text)) {
                const applied = this.applyTable(spec.text, result.lines, spec.expected);

                if (!applied && status === 'completed') {
                    status = 'failed';
                    error = `The meter answered "${spec.text}" with an incomplete table.`;
                }
            }

            for (const refresh of spec.refresh) {
                const refreshed = await this.serialCommand(refresh, {
                    expected: this.config.meter.ct_count,
                    idleMs: 800,
                    timeoutMs: 8000,
                });

                // The refreshed tables are not added to the command log: the panel
                // shows them in the pin and calibration tables above.
                if (refreshed.lines.length > 0 && !this.applyTable(refresh, refreshed.lines, this.config.meter.ct_count) && status === 'completed') {
                    status = 'failed';
                    error = `The meter answered "${refresh}" with an incomplete table.`;
                }
            }
        } catch (caught) {
            status = 'failed';
            error = caught.message;
        }

        if (spec.refresh.includes('pins')) {
            this.log.info(`Pin table: ${(this.pins ?? []).map((row) => `CT${row.ct}→${row.pin === 0 ? '—' : `GPIO${row.pin}`}`).join(' ')}`);
            await this.syncChannels(true);
        }

        await this.uploadSnapshot();
        await this.reportCommand(command, status, output, error);
    }

    async reportCommand(command, status, output, error) {
        try {
            await this.api.post(`/api/device/commands/${command.id}/result`, {
                status,
                output: output.slice(0, 200),
                error,
            });
            this.log.info(`Command ${command.type} ${status}`);
        } catch (caught) {
            this.log.warn(`Could not report the result of command ${command.id}: ${caught.message}`);
        }
    }

    // -- uploads -----------------------------------------------------------

    tick() {
        if (!this.running) {
            return;
        }

        const now = Date.now();

        if (this.connected && now - this.lastLineAt > NO_LINE_REOPEN_MS) {
            this.log.warn('No data from the meter for 45 s; reopening the serial port.');
            this.transport?.close();
            return;
        }

        if (this.connected && now - this.lastLineAt > NO_LINE_WARNING_MS && now - this.lastLineAt < NO_LINE_WARNING_MS + 1000) {
            this.log.warn('The meter has not sent a status line for 15 s.');
        }

        if (this.state.dirty && now - (this.lastStateSaveAt ?? 0) > STATE_SAVE_MS) {
            this.lastStateSaveAt = now;
            this.state.save();
        }

        this.flush(false).catch((error) => this.log.warn(`Upload failed: ${error.message}`));

        if (this.connected && !this.uploading && now - this.lastContactAt > HEARTBEAT_AFTER_MS) {
            this.heartbeat().catch(() => {});
        }
    }

    buildBatch(now) {
        const window = this.window;
        const voltage = window.voltage;
        const averageVoltage = round(voltage.sum / voltage.n, 2);
        const readings = [];

        for (const [ct, accumulator] of window.cts) {
            if (!this.knownCtInputs.has(ct)) {
                this.log.warn(`CT ${ct} has no enabled channel on the server; its readings were skipped.`);
                this.missingChannel = true;
                continue;
            }

            const energy = this.energyWh[ct] ?? 0;

            readings.push({
                ct_input: ct,
                voltage: averageVoltage,
                current: round(accumulator.sumCurrent / accumulator.n, 3),
                power: round(accumulator.sumPower / accumulator.n, 2),
                // The API only accepts non-negative energy; a negative balance
                // (a reversed CT) is carried forward to the next upload.
                energy_wh: round(Math.max(0, energy), 4),
                min_voltage: round(voltage.min, 2),
                max_voltage: round(voltage.max, 2),
                min_current: round(accumulator.minCurrent, 3),
                max_current: round(accumulator.maxCurrent, 3),
            });
        }

        if (readings.length === 0) {
            return null;
        }

        this.batchSeq++;

        return {
            batch_id: `${this.shortId}-${Math.floor(now / 1000)}-${this.batchSeq}${Math.random().toString(36).slice(2, 6)}`,
            recorded_at: new Date(now).toISOString(),
            voltage: averageVoltage,
            firmware_version: this.config.meter.label,
            readings,
        };
    }

    settleEnergy(payload) {
        for (const reading of payload.readings) {
            const remaining = (this.energyWh[reading.ct_input] ?? 0) - reading.energy_wh;
            this.energyWh[reading.ct_input] = Math.abs(remaining) < 1e-9 ? 0 : remaining;
        }
    }

    async flush(force) {
        if (this.uploading || this.released || Date.now() < this.uploadBlockedUntil) {
            return;
        }

        const now = Date.now();
        let payload = this.state.data.pending_batch;

        if (!payload) {
            if (this.window.samples === 0 || (!force && now - this.window.startedAt < this.intervalSeconds * 1000)) {
                return;
            }

            payload = this.buildBatch(now);

            if (payload === null) {
                this.window = this.newWindow();

                if (this.missingChannel) {
                    this.missingChannel = false;
                    await this.syncChannels(true);
                }

                return;
            }

            this.state.data.pending_batch = payload;
            this.state.save();
            this.window = this.newWindow();
        }

        this.uploading = true;
        this.uploadTask = this.sendBatch(payload).finally(() => {
            this.uploading = false;
            this.uploadTask = null;
        });

        await this.uploadTask;
    }

    /** Wait for an upload that is already in flight (used on shutdown). */
    async settle() {
        if (this.uploadTask) {
            await Promise.race([this.uploadTask, sleep(15_000)]);
        }
    }

    async sendBatch(payload) {
        const attempts = 5;
        let refreshed = false;

        for (let attempt = 1; attempt <= attempts; attempt++) {
            try {
                const result = await this.api.post('/api/device/measurements/batch', payload);
                this.settleEnergy(payload);
                this.state.data.pending_batch = null;
                this.state.save();
                this.lastContactAt = Date.now();
                this.lastBatchAt = this.lastContactAt;
                this.uploadFailures = 0;
                this.uploadBlockedUntil = 0;
                this.log.info(
                    `Uploaded ${payload.readings.length} reading(s): ` +
                        payload.readings.map((reading) => `CT${reading.ct_input} ${reading.power} W`).join(', ') +
                        (result?.duplicate ? ' (already stored)' : ''),
                );
                return;
            } catch (error) {
                if (error instanceof ApiError && error.status === 401) {
                    if (error.code === 'device_released') {
                        this.released = true;
                        this.log.error('The device was released in the panel. The bridge stops uploading until it is claimed and activated again.');
                        return;
                    }

                    if (!refreshed && (await this.tryRefreshToken())) {
                        refreshed = true;
                        attempt--;
                        continue;
                    }

                    // Keep the readings: the token may be fixed in the panel.
                    this.uploadBlockedUntil = Date.now() + 60_000;
                    this.log.error(
                        'The server rejected the device token. Regenerate the token in the panel (Devices → device → Regenerate token); ' +
                            'the bridge picks the new token up by itself within a minute.',
                    );
                    return;
                }

                const rejected = error instanceof ApiError && error.status >= 400 && error.status < 500 && error.status !== 408 && error.status !== 429;

                if (rejected) {
                    this.log.error(`The server rejected the readings (${error.status}): ${error.message}. They were dropped.`);
                    this.settleEnergy(payload);
                    this.state.data.pending_batch = null;
                    this.state.save();
                    return;
                }

                this.log.warn(`Upload attempt ${attempt}/${attempts} failed: ${error.message}`);

                if (attempt < attempts) {
                    await sleep(2000 * 2 ** (attempt - 1));
                }
            }
        }

        this.uploadFailures++;
        this.uploadBlockedUntil = Date.now() + Math.min(60_000, 5000 * this.uploadFailures);
        this.log.warn('Upload still failing. The readings stay queued and are retried with the same batch id.');
    }

    async heartbeat() {
        try {
            await this.api.post('/api/device/heartbeat', { firmware_version: this.config.meter.label });
            this.lastContactAt = Date.now();
        } catch (error) {
            this.log.debug(`Heartbeat failed: ${error.message}`);

            if (error instanceof ApiError && error.status === 401 && error.code !== 'device_released') {
                await this.tryRefreshToken();
            }
        }
    }

    async refreshConfig() {
        if (this.released) {
            return;
        }

        try {
            const data = await this.api.get('/api/device/config');
            this.applyConfig(data?.config);
            this.lastContactAt = this.lastContactAt || Date.now();
        } catch (error) {
            this.log.debug(`Config fetch failed: ${error.message}`);

            if (error instanceof ApiError && error.status === 401) {
                await this.tryRefreshToken();
            }
        }
    }

    applyConfig(config) {
        if (!config) {
            return;
        }

        const interval = Number(config.reporting?.measurement_interval_seconds);

        if (this.config.intervalSeconds === null && Number.isFinite(interval) && interval >= 10) {
            if (interval !== this.intervalSeconds) {
                this.intervalSeconds = interval;
                this.log.info(`Reporting interval: ${interval} s`);
            }
        }

        const known = new Set(
            (config.channels ?? []).filter((channel) => channel.enabled && channel.ct_input !== null).map((channel) => Number(channel.ct_input)),
        );

        if (known.size !== this.knownCtInputs.size || [...known].some((ct) => !this.knownCtInputs.has(ct))) {
            this.knownCtInputs = known;
            this.log.debug(`Channels with a CT input: ${[...known].sort((a, b) => a - b).join(', ') || 'none'}`);
        }

        const rotated = config.device_credentials?.new_device_token;

        if (typeof rotated === 'string' && rotated !== '' && rotated !== this.state.data.device_token) {
            this.state.data.device_token = rotated;
            this.state.save();
            this.log.info('The device token was rotated in the panel; the bridge now uses the new token.');
        }
    }

    /** After a 401: ask for the config with the current token; it may carry a rotated token. */
    async tryRefreshToken() {
        try {
            const data = await this.api.get('/api/device/config');
            const rotated = data?.config?.device_credentials?.new_device_token;

            if (typeof rotated === 'string' && rotated !== '') {
                this.state.data.device_token = rotated;
                this.state.save();
                this.log.info('The device token was rotated in the panel; the bridge now uses the new token.');
                return true;
            }
        } catch {
            // fall through
        }

        return false;
    }
}

// ---------------------------------------------------------------------------
// Start-up
// ---------------------------------------------------------------------------

async function ensureToken({ config, log, state, api }) {
    if (typeof config.token === 'string' && config.token !== '') {
        state.data.device_token = config.token;
        state.save();
    }

    if (state.data.device_token) {
        return;
    }

    if (!config.claimCode) {
        throw new Error('No device token yet. Pass --claim-code <sticker code> the first time, or --token <device token>.');
    }

    if (config.dryRun) {
        log.info('[dry-run] Would activate the device with the claim code.');
        return;
    }

    const deadline = Date.now() + (config.once ? 90_000 : Number.POSITIVE_INFINITY);
    let waitingLogged = false;

    while (Date.now() < deadline) {
        try {
            const result = await api.request('POST', '/api/device/activate', {
                auth: false,
                body: { device_uuid: config.deviceUuid, claim_code: config.claimCode },
            });

            if (result.status === 'claimed' && typeof result.device_token === 'string') {
                state.data.device_token = result.device_token;
                state.save();
                log.info('Device activated. The device token was stored in the state file.');
                return;
            }

            if (result.status === 'pending') {
                if (!waitingLogged) {
                    log.warn('The device is not claimed in the panel yet. Claim it under Devices → Claim; the bridge keeps waiting.');
                    waitingLogged = true;
                }

                await sleep(10_000);
                continue;
            }

            throw new Error(`Unexpected activation response: ${JSON.stringify(result)}`);
        } catch (error) {
            if (!(error instanceof ApiError)) {
                throw error;
            }

            if (error.status === 403) {
                throw new Error('The claim code does not match this device. Check the sticker and the device UUID.');
            }

            if (error.status === 404) {
                throw new Error(`No device with UUID ${config.deviceUuid} exists. Provision it first (php artisan devices:provision --uuids=...).`);
            }

            if (error.status === 409) {
                throw new Error(
                    'This device was already activated and its token cannot be fetched again. ' +
                        'In the panel open the device, regenerate the token, and start the bridge with --token <new token>.',
                );
            }

            if (error.status === 422) {
                throw new Error(`Activation request rejected: ${error.message}`);
            }

            log.warn(`Activation failed: ${error.message}. Retrying in 10 s.`);
            await sleep(10_000);
        }
    }

    throw new Error('The device is still not claimed in the panel.');
}

async function main() {
    const config = loadConfig(process.argv.slice(2));
    const log = createLogger(config.logLevel);

    if (typeof fetch !== 'function') {
        throw new Error('Node.js 18 or newer is required (global fetch).');
    }

    const state = new StateStore(config.stateFile, log);
    state.load();

    if (state.data.device_uuid && state.data.device_uuid !== config.deviceUuid) {
        log.warn(`The state file ${config.stateFile} belongs to ${state.data.device_uuid}, not ${config.deviceUuid}.`);
    }

    state.data.device_uuid = config.deviceUuid;

    const api = new ApiClient({
        baseUrl: config.apiUrl,
        getToken: () => state.data.device_token,
        log,
        dryRun: config.dryRun,
    });

    log.info(`Energy Monitor bridge ${VERSION}`);
    log.info(`API ${config.apiUrl} · device ${config.deviceUuid} · state ${config.stateFile}`);

    await ensureToken({ config, log, state, api });

    const bridge = new Bridge({ config, log, state, api });

    if (config.once) {
        await bridge.refreshConfig();
    }

    const shutdown = (signal) => {
        log.info(`${signal} received; flushing and stopping.`);
        bridge
            .settle()
            .then(() => bridge.flush(true))
            .catch(() => {})
            .then(() => bridge.stop())
            .then(() => process.exit(0));
    };

    process.on('SIGINT', () => shutdown('SIGINT'));
    process.on('SIGTERM', () => shutdown('SIGTERM'));
    process.on('unhandledRejection', (reason) => log.error('Unhandled rejection', reason instanceof Error ? reason.stack ?? reason.message : String(reason)));
    process.on('uncaughtException', (error) => {
        log.error('Uncaught exception; exiting so the service manager can restart the bridge.', error.stack ?? error.message);
        process.exit(1);
    });

    await bridge.start();
}

function isMainModule() {
    try {
        return process.argv[1] !== undefined && import.meta.url === pathToFileURL(fs.realpathSync(process.argv[1])).href;
    } catch {
        return false;
    }
}

const invokedDirectly = isMainModule();

if (invokedDirectly) {
    main().catch((error) => {
        console.error(`${new Date().toISOString()} ERROR ${error.message}`);
        process.exit(1);
    });
}
