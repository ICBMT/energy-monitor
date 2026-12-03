import { FlashToast } from '@/components/flash-toast';
import { PageHeader, PageShell, PanelSection } from '@/components/layout/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem } from '@/types';
import { CT_INPUTS, ctColor, formatRelativeTime } from '@/types/energy';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { AlertTriangle, ArrowLeft, LoaderCircle, RefreshCw } from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

type PinRow = { ct: number; pin: number };

type CalibrationRow = {
    ct: number;
    pin?: number | null;
    a_per_mv?: number | null;
    zero_offset?: number | null;
};

type RawRow = {
    ct: number;
    pin?: number | null;
    level_mv?: number | null;
    ac_mv?: number | null;
    cov_zero?: number | null;
    noise?: number | null;
    connected?: boolean | null;
    load?: boolean | null;
};

type Snapshot = {
    captured_at?: string | null;
    clip?: boolean;
    mains?: boolean | null;
    firmware?: {
        label?: string | null;
        voltage_pin?: number | null;
        ct_count?: number | null;
        allowed_pins?: number[] | null;
    } | null;
    pins?: PinRow[];
    calibration?: { voltage?: number | null; channels?: CalibrationRow[] } | null;
    raw?: RawRow[];
} | null;

type CommandRow = {
    id: number;
    type: string;
    payload: Record<string, number> | null;
    status: 'pending' | 'dispatched' | 'completed' | 'failed' | 'expired';
    output: string[] | null;
    error: string | null;
    user: string | null;
    requested_at: string;
    completed_at: string | null;
    expires_at: string;
};

type DeviceInfo = {
    id: number;
    name: string | null;
    device_uuid: string;
    status: string;
    bridge_connected: boolean;
    last_seen_at: string | null;
    measurement_interval_seconds: number;
    site: { id: number; name: string; company: string | null } | null;
};

type Props = {
    device: DeviceInfo;
    snapshot: Snapshot;
    snapshotAt: string | null;
    allowedPins: number[];
    voltagePin: number;
    maxCtInputs: number;
    commands: CommandRow[];
};

const COMMAND_LABELS: Record<string, string> = {
    pins: 'Read pin table',
    cal: 'Read calibration',
    ctinfo: 'Read raw values',
    pin: 'Move CT',
    swap: 'Swap CTs',
    pinreset: 'Reset pin table',
    zero: 'Zero offsets',
    calv: 'Calibrate voltage',
    calp: 'Calibrate CT power',
};

const STATUS_STYLES: Record<CommandRow['status'], string> = {
    pending: 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300',
    dispatched: 'border-sky-500/40 bg-sky-500/10 text-sky-700 dark:text-sky-300',
    completed: 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
    failed: 'border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300',
    expired: 'border-border bg-muted text-muted-foreground',
};

function number(value: number | null | undefined, digits = 2): string {
    return typeof value === 'number' && Number.isFinite(value) ? value.toFixed(digits) : '—';
}

export default function DeviceCommissioning({ device, snapshot, snapshotAt, allowedPins, voltagePin, maxCtInputs, commands }: Props) {
    const { errors } = usePage().props as { errors?: Record<string, string> };
    const errorMessages = useMemo(() => Object.values(errors ?? {}), [errors]);

    const [moveTargets, setMoveTargets] = useState<Record<number, string>>({});
    const [swapA, setSwapA] = useState('1');
    const [swapB, setSwapB] = useState('2');
    const [calCt, setCalCt] = useState('1');
    const [busy, setBusy] = useState(false);

    const reporting = useForm<{ measurement_interval_seconds: string }>({
        measurement_interval_seconds: String(device.measurement_interval_seconds),
    });

    const pinByCt = useMemo(() => {
        const map = new Map<number, number>();
        (snapshot?.pins ?? []).forEach((row) => map.set(row.ct, row.pin));
        return map;
    }, [snapshot]);

    const calibrationByCt = useMemo(() => {
        const map = new Map<number, CalibrationRow>();
        (snapshot?.calibration?.channels ?? []).forEach((row) => map.set(row.ct, row));
        return map;
    }, [snapshot]);

    const hasOpenCommands = commands.some((command) => command.status === 'pending' || command.status === 'dispatched');

    // While a command is waiting for the bridge, refresh the log and the snapshot.
    useEffect(() => {
        if (!hasOpenCommands) {
            return;
        }

        const timer = window.setInterval(() => {
            router.reload({ only: ['commands', 'snapshot', 'snapshotAt', 'device'], preserveUrl: true });
        }, 3000);

        return () => window.clearInterval(timer);
    }, [hasOpenCommands]);

    const sendCommand = (type: string, payload: Record<string, string | number> = {}) => {
        setBusy(true);
        router.post(
            `/devices/${device.id}/commands`,
            { type, ...payload },
            {
                preserveScroll: true,
                onFinish: () => setBusy(false),
            },
        );
    };

    const cancelCommand = (commandId: number) => {
        router.delete(`/devices/${device.id}/commands/${commandId}`, { preserveScroll: true });
    };

    const saveReporting = (event: React.FormEvent) => {
        event.preventDefault();
        reporting.patch(`/devices/${device.id}/reporting`, { preserveScroll: true });
    };

    const ctList = CT_INPUTS.slice(0, maxCtInputs);
    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Devices', href: '/devices' },
        { title: device.name ?? device.device_uuid, href: `/devices/${device.id}` },
        { title: 'Commissioning', href: `/devices/${device.id}/commissioning` },
    ];

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={`Commissioning · ${device.name ?? device.device_uuid}`} />
            <PageShell>
                <PageHeader
                    title="Commissioning"
                    description="Pin table, calibration and raw readings of this meter. Commands are queued here and run by the bridge on the meter's serial link."
                    badges={
                        <div className="flex flex-wrap gap-2">
                            <Badge
                                variant="outline"
                                className={cn(
                                    device.bridge_connected
                                        ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                        : 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300',
                                )}
                            >
                                {device.bridge_connected ? 'Bridge reporting' : 'Bridge not reporting'}
                            </Badge>
                            <Badge variant="outline">Last seen {formatRelativeTime(device.last_seen_at)}</Badge>
                            <Badge variant="outline">Snapshot {formatRelativeTime(snapshotAt)}</Badge>
                        </div>
                    }
                    actions={
                        <>
                            <Button variant="outline" size="sm" className="gap-2" onClick={() => router.reload({ preserveUrl: true })}>
                                <RefreshCw className="size-4" /> Refresh
                            </Button>
                            <Button variant="outline" size="sm" className="gap-2" asChild>
                                <Link href={`/devices/${device.id}`}>
                                    <ArrowLeft className="size-4" /> Device
                                </Link>
                            </Button>
                        </>
                    }
                />

                {errorMessages.length > 0 ? (
                    <div className="border-destructive/40 bg-destructive/10 text-destructive rounded-xl border px-4 py-3 text-sm">
                        {errorMessages.map((message, index) => (
                            <p key={index}>{message}</p>
                        ))}
                    </div>
                ) : null}

                {snapshot?.clip ? (
                    <div className="flex items-start gap-2 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-800 dark:text-amber-200">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                        <p>The voltage input on GPIO{voltagePin} is near the ADC limits. Check the voltage sensor output and wiring.</p>
                    </div>
                ) : null}

                {snapshot?.mains === false ? (
                    <div className="flex items-start gap-2 rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-800 dark:text-amber-200">
                        <AlertTriangle className="mt-0.5 size-4 shrink-0" />
                        <p>No mains voltage was detected on GPIO{voltagePin} at the last reading.</p>
                    </div>
                ) : null}

                {!snapshot ? (
                    <PanelSection title="No commissioning data yet" description="The bridge has not reported this meter's pin table.">
                        <div className="flex flex-col gap-3 text-sm sm:flex-row sm:items-center sm:justify-between">
                            <p className="text-muted-foreground max-w-2xl">
                                Start the bridge for this meter. It reads the pin table and calibration over the serial link and sends them here. You
                                can also request a reading now; the bridge picks the command up on its next poll.
                            </p>
                            <Button size="sm" disabled={busy} onClick={() => sendCommand('pins')}>
                                Read pin table
                            </Button>
                        </div>
                    </PanelSection>
                ) : null}

                <div className="grid gap-6 xl:grid-cols-2">
                    <PanelSection
                        title="Pin table"
                        description={`Voltage is fixed on GPIO${voltagePin}. CT channels may use GPIO ${allowedPins.join(', ')}.`}
                    >
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[420px] text-left text-sm">
                                <thead className="border-border/70 text-muted-foreground border-b text-xs tracking-wide uppercase">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">Channel</th>
                                        <th className="px-3 py-2 font-medium">GPIO</th>
                                        <th className="py-2 pl-3 font-medium">Move to</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-border/60 divide-y">
                                    {ctList.map((ct) => {
                                        const currentPin = pinByCt.get(ct);
                                        const selected = moveTargets[ct] ?? (currentPin === undefined ? '' : String(currentPin));
                                        const changed = selected !== (currentPin === undefined ? '' : String(currentPin));

                                        return (
                                            <tr key={ct}>
                                                <td className="py-2 pr-3">
                                                    <span className="flex items-center gap-2 font-medium">
                                                        <span
                                                            className="size-2 shrink-0 rounded-full"
                                                            style={{ backgroundColor: ctColor(ct) ?? undefined }}
                                                            aria-hidden
                                                        />
                                                        CT {ct}
                                                    </span>
                                                </td>
                                                <td className="px-3 py-2 whitespace-nowrap tabular-nums">
                                                    {currentPin === undefined ? (
                                                        <span className="text-muted-foreground">unknown</span>
                                                    ) : currentPin === 0 ? (
                                                        <span className="text-muted-foreground">unassigned</span>
                                                    ) : (
                                                        <span>
                                                            GPIO {currentPin}
                                                            {currentPin === 3 ? (
                                                                <span className="text-muted-foreground ml-1 text-xs">(strapping pin)</span>
                                                            ) : null}
                                                        </span>
                                                    )}
                                                </td>
                                                <td className="py-2 pl-3">
                                                    <div className="flex items-center gap-2">
                                                        <Select
                                                            value={selected || 'none'}
                                                            onValueChange={(value) =>
                                                                setMoveTargets((previous) => ({ ...previous, [ct]: value === 'none' ? '0' : value }))
                                                            }
                                                        >
                                                            <SelectTrigger className="h-8 w-[150px]" aria-label={`Move CT ${ct}`}>
                                                                <SelectValue placeholder="Choose GPIO" />
                                                            </SelectTrigger>
                                                            <SelectContent>
                                                                <SelectItem value="none">Unassigned</SelectItem>
                                                                {allowedPins.map((pin) => {
                                                                    const owner = [...pinByCt.entries()].find(
                                                                        ([otherCt, otherPin]) => otherPin === pin && otherCt !== ct,
                                                                    );

                                                                    return (
                                                                        <SelectItem key={pin} value={String(pin)}>
                                                                            GPIO {pin}
                                                                            {owner ? ` · CT ${owner[0]}` : ''}
                                                                        </SelectItem>
                                                                    );
                                                                })}
                                                            </SelectContent>
                                                        </Select>
                                                        <Button
                                                            size="sm"
                                                            variant="outline"
                                                            disabled={busy || !changed}
                                                            onClick={() => sendCommand('pin', { ct, gpio: Number(selected || 0) })}
                                                        >
                                                            Apply
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>

                        <div className="border-border/70 mt-4 flex flex-wrap items-end gap-3 border-t pt-4">
                            <div className="space-y-1">
                                <Label className="text-xs">Swap</Label>
                                <div className="flex items-center gap-2">
                                    <Select value={swapA} onValueChange={setSwapA}>
                                        <SelectTrigger className="h-8 w-[104px] shrink-0" aria-label="First channel to swap">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {ctList.map((ct) => (
                                                <SelectItem key={ct} value={String(ct)}>
                                                    CT {ct}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <span className="text-muted-foreground text-xs">with</span>
                                    <Select value={swapB} onValueChange={setSwapB}>
                                        <SelectTrigger className="h-8 w-[104px] shrink-0" aria-label="Second channel to swap">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {ctList.map((ct) => (
                                                <SelectItem key={ct} value={String(ct)}>
                                                    CT {ct}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <Button
                                        size="sm"
                                        variant="outline"
                                        disabled={busy || swapA === swapB}
                                        onClick={() => sendCommand('swap', { ct_a: Number(swapA), ct_b: Number(swapB) })}
                                    >
                                        Swap pins
                                    </Button>
                                </div>
                            </div>
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => {
                                    if (confirm('Reset the channel to pin table to the firmware defaults?')) {
                                        sendCommand('pinreset');
                                    }
                                }}
                            >
                                Reset to defaults
                            </Button>
                            <Button size="sm" variant="ghost" disabled={busy} onClick={() => sendCommand('pins')}>
                                Read pin table
                            </Button>
                        </div>
                    </PanelSection>

                    <PanelSection title="Calibration" description="Stored in the meter. Zero first, then calibrate against a known load.">
                        <dl className="grid gap-3 sm:grid-cols-3">
                            <div className="border-border/70 bg-muted/20 rounded-lg border px-3 py-2">
                                <dt className="text-muted-foreground text-[11px] font-medium tracking-wide uppercase">Voltage factor</dt>
                                <dd className="mt-0.5 text-sm font-semibold tabular-nums">{number(snapshot?.calibration?.voltage, 4)}</dd>
                            </div>
                            <div className="border-border/70 bg-muted/20 rounded-lg border px-3 py-2">
                                <dt className="text-muted-foreground text-[11px] font-medium tracking-wide uppercase">Firmware</dt>
                                <dd className="mt-0.5 truncate text-sm font-semibold">{snapshot?.firmware?.label ?? '—'}</dd>
                            </div>
                            <div className="border-border/70 bg-muted/20 rounded-lg border px-3 py-2">
                                <dt className="text-muted-foreground text-[11px] font-medium tracking-wide uppercase">Mains</dt>
                                <dd className="mt-0.5 text-sm font-semibold">
                                    {snapshot?.mains === undefined || snapshot?.mains === null ? '—' : snapshot.mains ? 'Detected' : 'Not detected'}
                                </dd>
                            </div>
                        </dl>

                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[360px] text-left text-sm">
                                <thead className="border-border/70 text-muted-foreground border-b text-xs tracking-wide uppercase">
                                    <tr>
                                        <th className="py-2 pr-3 font-medium">Channel</th>
                                        <th className="px-3 py-2 font-medium">GPIO</th>
                                        <th className="px-3 py-2 font-medium">A / mV</th>
                                        <th className="py-2 pl-3 font-medium">Zero offset</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-border/60 divide-y">
                                    {ctList.map((ct) => {
                                        const row = calibrationByCt.get(ct);

                                        return (
                                            <tr key={ct}>
                                                <td className="py-2 pr-3 font-medium">CT {ct}</td>
                                                <td className="text-muted-foreground px-3 py-2 tabular-nums">{row?.pin ? `GPIO ${row.pin}` : '—'}</td>
                                                <td className="px-3 py-2 tabular-nums">{number(row?.a_per_mv, 5)}</td>
                                                <td className="py-2 pl-3 tabular-nums">{number(row?.zero_offset, 4)}</td>
                                            </tr>
                                        );
                                    })}
                                </tbody>
                            </table>
                        </div>

                        <div className="border-border/70 mt-4 space-y-4 border-t pt-4">
                            <form
                                className="space-y-2"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    const volts = Number(new FormData(event.currentTarget).get('volts'));
                                    sendCommand('calv', { volts });
                                }}
                            >
                                <Label htmlFor="calv-volts" className="text-xs">
                                    Calibrate voltage (real volts from a multimeter)
                                </Label>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Input
                                        id="calv-volts"
                                        name="volts"
                                        type="number"
                                        min={50}
                                        max={400}
                                        step="0.1"
                                        defaultValue={230}
                                        className="h-8 w-28"
                                    />
                                    <Button size="sm" variant="outline" type="submit" disabled={busy}>
                                        Calibrate
                                    </Button>
                                </div>
                            </form>

                            <form
                                className="space-y-2"
                                onSubmit={(event) => {
                                    event.preventDefault();
                                    const watts = Number(new FormData(event.currentTarget).get('watts'));
                                    sendCommand('calp', { ct: Number(calCt), watts });
                                }}
                            >
                                <Label htmlFor="calp-watts" className="text-xs">
                                    Calibrate a CT against the load that is on now
                                </Label>
                                <div className="flex flex-wrap items-center gap-2">
                                    <Select value={calCt} onValueChange={setCalCt}>
                                        <SelectTrigger className="h-8 w-[104px] shrink-0" aria-label="Channel to calibrate">
                                            <SelectValue />
                                        </SelectTrigger>
                                        <SelectContent>
                                            {ctList.map((ct) => (
                                                <SelectItem key={ct} value={String(ct)}>
                                                    CT {ct}
                                                </SelectItem>
                                            ))}
                                        </SelectContent>
                                    </Select>
                                    <Input
                                        id="calp-watts"
                                        name="watts"
                                        type="number"
                                        min={5}
                                        max={20000}
                                        step="0.1"
                                        placeholder="watts"
                                        className="h-8 w-28"
                                    />
                                    <Button size="sm" variant="outline" type="submit" disabled={busy}>
                                        Calibrate
                                    </Button>
                                </div>
                            </form>
                        </div>

                        <div className="mt-4 flex flex-wrap gap-2">
                            <Button
                                size="sm"
                                variant="outline"
                                disabled={busy}
                                onClick={() => {
                                    if (
                                        confirm(
                                            'Zero the offsets of every connected CT? Keep the mains on and switch every monitored load off first.',
                                        )
                                    ) {
                                        sendCommand('zero');
                                    }
                                }}
                            >
                                Zero offsets
                            </Button>
                            <Button size="sm" variant="ghost" disabled={busy} onClick={() => sendCommand('cal')}>
                                Read calibration
                            </Button>
                        </div>
                    </PanelSection>

                    <PanelSection title="Raw CT readings" description="What the meter sees on each assigned pin before calibration.">
                        {snapshot?.raw && snapshot.raw.length > 0 ? (
                            <div className="overflow-x-auto">
                                <table className="w-full min-w-[520px] text-left text-sm">
                                    <thead className="border-border/70 text-muted-foreground border-b text-xs tracking-wide uppercase">
                                        <tr>
                                            <th className="py-2 pr-3 font-medium">Channel</th>
                                            <th className="px-3 py-2 font-medium">Level mV</th>
                                            <th className="px-3 py-2 font-medium">AC mV</th>
                                            <th className="px-3 py-2 font-medium">cov − zero</th>
                                            <th className="px-3 py-2 font-medium">Noise</th>
                                            <th className="py-2 pl-3 font-medium">State</th>
                                        </tr>
                                    </thead>
                                    <tbody className="divide-border/60 divide-y">
                                        {snapshot.raw.map((row) => (
                                            <tr key={row.ct}>
                                                <td className="py-2 pr-3 font-medium whitespace-nowrap">
                                                    CT {row.ct}
                                                    {row.pin ? <span className="text-muted-foreground ml-1 text-xs">GPIO {row.pin}</span> : null}
                                                </td>
                                                <td className="px-3 py-2 tabular-nums">{number(row.level_mv, 0)}</td>
                                                <td className="px-3 py-2 tabular-nums">{number(row.ac_mv, 2)}</td>
                                                <td className="px-3 py-2 tabular-nums">{number(row.cov_zero, 2)}</td>
                                                <td className="px-3 py-2 tabular-nums">±{number(row.noise, 2)}</td>
                                                <td className="py-2 pl-3">
                                                    {row.connected === false ? (
                                                        <Badge
                                                            variant="outline"
                                                            className="border-red-500/40 bg-red-500/10 text-red-700 dark:text-red-300"
                                                        >
                                                            not connected
                                                        </Badge>
                                                    ) : row.load ? (
                                                        <Badge
                                                            variant="outline"
                                                            className="border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                                        >
                                                            load
                                                        </Badge>
                                                    ) : (
                                                        <Badge variant="outline">no load</Badge>
                                                    )}
                                                </td>
                                            </tr>
                                        ))}
                                    </tbody>
                                </table>
                            </div>
                        ) : (
                            <p className="text-muted-foreground text-sm">
                                No raw readings yet. Request a reading; the meter measures for about two seconds before answering.
                            </p>
                        )}
                        <div className="mt-4">
                            <Button size="sm" variant="outline" disabled={busy} onClick={() => sendCommand('ctinfo')}>
                                Read raw values
                            </Button>
                        </div>
                    </PanelSection>

                    <PanelSection title="Reporting" description="How often the bridge uploads a reading for every channel.">
                        <form className="flex flex-wrap items-end gap-3" onSubmit={saveReporting}>
                            <div className="space-y-1">
                                <Label htmlFor="reporting-interval" className="text-xs">
                                    Interval (seconds)
                                </Label>
                                <Input
                                    id="reporting-interval"
                                    type="number"
                                    min={10}
                                    max={3600}
                                    className="h-8 w-28"
                                    value={reporting.data.measurement_interval_seconds}
                                    onChange={(event) => reporting.setData('measurement_interval_seconds', event.target.value)}
                                />
                            </div>
                            <Button size="sm" type="submit" disabled={reporting.processing}>
                                Save
                            </Button>
                            <p className="text-muted-foreground text-xs">
                                The meter is shown as offline after three missed intervals. The bridge picks the new value up on its next config
                                fetch.
                            </p>
                        </form>
                        {reporting.errors.measurement_interval_seconds ? (
                            <p className="text-destructive mt-2 text-sm">{reporting.errors.measurement_interval_seconds}</p>
                        ) : null}
                    </PanelSection>
                </div>

                <PanelSection
                    title="Command log"
                    description="The most recent commands for this meter, newest first."
                    actions={hasOpenCommands ? <LoaderCircle className="text-muted-foreground size-4 animate-spin" /> : null}
                >
                    {commands.length === 0 ? (
                        <p className="text-muted-foreground text-sm">No commands yet.</p>
                    ) : (
                        <ul className="divide-border/60 divide-y">
                            {commands.map((command) => (
                                <li key={command.id} className="py-3 first:pt-0 last:pb-0">
                                    <div className="flex flex-wrap items-center gap-2">
                                        <Badge variant="outline" className={STATUS_STYLES[command.status]}>
                                            {command.status}
                                        </Badge>
                                        <span className="text-sm font-medium">{COMMAND_LABELS[command.type] ?? command.type}</span>
                                        {command.payload ? (
                                            <span className="text-muted-foreground text-xs">
                                                {Object.entries(command.payload)
                                                    .map(([key, value]) => `${key}=${value}`)
                                                    .join(' · ')}
                                            </span>
                                        ) : null}
                                        <span className="text-muted-foreground ml-auto text-xs">
                                            {formatRelativeTime(command.requested_at)}
                                            {command.user ? ` · ${command.user}` : ''}
                                        </span>
                                        {command.status === 'pending' || command.status === 'dispatched' ? (
                                            <Button size="sm" variant="ghost" onClick={() => cancelCommand(command.id)}>
                                                Cancel
                                            </Button>
                                        ) : null}
                                    </div>
                                    {command.error ? <p className="text-destructive mt-1 text-sm">{command.error}</p> : null}
                                    {command.output && command.output.length > 0 ? (
                                        <pre className="border-border/70 bg-muted/30 text-muted-foreground mt-2 max-h-48 overflow-auto rounded-lg border p-3 font-mono text-xs whitespace-pre-wrap">
                                            {command.output.join('\n')}
                                        </pre>
                                    ) : null}
                                </li>
                            ))}
                        </ul>
                    )}
                </PanelSection>
            </PageShell>

            <FlashToast key={`${commands[0]?.id ?? 'none'}-${errorMessages.length}`} />
        </AppLayout>
    );
}
