import { MultiSeriesChart } from '@/components/dashboard/multi-series-chart';
import { FilterBar, MetricGrid, MetricTile, PageHeader, PageShell, PanelSection } from '@/components/layout/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem } from '@/types';
import {
    ctInputLabel,
    formatCurrent,
    formatEnergy,
    formatPower,
    formatRelativeTime,
    formatRssi,
    formatVoltage,
    type ChannelCard,
    type DashboardPage,
    type DashboardTotals,
    type DeviceOption,
    type DeviceSummary,
    type MultiSeriesChart as MultiSeriesChartData,
} from '@/types/energy';
import { Head, router } from '@inertiajs/react';
import {
    Activity,
    ArrowDown,
    ArrowUp,
    ArrowUpDown,
    BatteryCharging,
    Cpu,
    Gauge,
    Radio,
    RefreshCw,
    Search,
    Signal,
    TrendingUp,
    Wifi,
    Zap,
} from 'lucide-react';
import { useEffect, useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Dashboard', href: '/dashboard' }];

type SortKey = 'name' | 'power_w' | 'current_a' | 'today_energy_kwh' | 'percent_of_total' | 'status';

type SortDir = 'asc' | 'desc';

export default function DashboardIndex({
    device: initialDevice,
    devices: initialDevices,
    channel_cards: initialCards,
    totals: initialTotals,
    power_chart: initialPowerChart,
}: DashboardPage) {
    const [device, setDevice] = useState<DeviceSummary>(initialDevice);
    const [devices, setDevices] = useState<DeviceOption[]>(initialDevices ?? []);
    const [channelCards, setChannelCards] = useState<ChannelCard[]>(initialCards ?? []);
    const [totals, setTotals] = useState<DashboardTotals>(initialTotals);
    const [powerChart, setPowerChart] = useState<MultiSeriesChartData>(initialPowerChart ?? { series: [], points: [], include_total: false });
    const [channelQuery, setChannelQuery] = useState('');
    const [sortKey, setSortKey] = useState<SortKey>('power_w');
    const [sortDir, setSortDir] = useState<SortDir>('desc');
    const [refreshing, setRefreshing] = useState(false);
    const [lastUpdated, setLastUpdated] = useState<Date>(() => new Date());

    const selectedUuid = device?.device_uuid ?? devices[0]?.device_uuid ?? '';

    useEffect(() => {
        setDevice(initialDevice);
        setDevices(initialDevices ?? []);
        setChannelCards(initialCards ?? []);
        setTotals(initialTotals);
        setPowerChart(initialPowerChart ?? { series: [], points: [], include_total: false });
        setLastUpdated(new Date());
    }, [initialDevice, initialDevices, initialCards, initialTotals, initialPowerChart]);

    useEffect(() => {
        if (!selectedUuid) {
            return;
        }

        const url = new URL(window.location.href);

        if (url.searchParams.get('device') === selectedUuid) {
            return;
        }

        url.searchParams.set('device', selectedUuid);
        window.history.replaceState({}, '', url.toString());
    }, [selectedUuid]);

    useEffect(() => {
        if (!selectedUuid) {
            return;
        }

        const timer = window.setInterval(async () => {
            try {
                const response = await fetch(`/dashboard/live?device=${encodeURIComponent(selectedUuid)}`, {
                    headers: {
                        Accept: 'application/json',
                        'X-Requested-With': 'XMLHttpRequest',
                    },
                    credentials: 'same-origin',
                });

                if (!response.ok) {
                    return;
                }

                const payload = (await response.json()) as DashboardPage;
                setDevice(payload.device);
                setDevices(payload.devices ?? []);
                setChannelCards(payload.channel_cards ?? []);
                setTotals(payload.totals);
                setPowerChart(payload.power_chart ?? { series: [], points: [], include_total: false });
                setLastUpdated(new Date());
            } catch {
                // Keep last good snapshot if polling fails.
            }
        }, 12000);

        return () => window.clearInterval(timer);
    }, [selectedUuid]);

    const refresh = () => {
        setRefreshing(true);
        router.reload({
            only: ['channel_cards', 'totals', 'power_chart', 'device', 'devices'],
            onFinish: () => setRefreshing(false),
        });
    };

    const selectDevice = (deviceUuid: string) => {
        router.get('/dashboard', { device: deviceUuid }, { preserveState: false, replace: true });
    };

    const toggleSort = (key: SortKey) => {
        if (sortKey === key) {
            setSortDir((current) => (current === 'asc' ? 'desc' : 'asc'));
            return;
        }

        setSortKey(key);
        setSortDir(key === 'name' || key === 'status' ? 'asc' : 'desc');
    };

    const visibleChannels = useMemo(() => {
        const normalized = channelQuery.trim().toLowerCase();

        const filtered = channelCards.filter((card) => {
            if (normalized === '') {
                return true;
            }

            return card.name.toLowerCase().includes(normalized);
        });

        const direction = sortDir === 'asc' ? 1 : -1;

        return [...filtered].sort((left, right) => {
            const leftValue = sortValue(left, sortKey);
            const rightValue = sortValue(right, sortKey);

            if (leftValue === rightValue) {
                return left.name.localeCompare(right.name);
            }

            if (leftValue === null || leftValue === undefined) {
                return 1;
            }

            if (rightValue === null || rightValue === undefined) {
                return -1;
            }

            if (typeof leftValue === 'string' && typeof rightValue === 'string') {
                return leftValue.localeCompare(rightValue) * direction;
            }

            return ((leftValue as number) - (rightValue as number)) * direction;
        });
    }, [channelCards, channelQuery, sortDir, sortKey]);

    const online = device?.status === 'online';

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Dashboard" />
            <PageShell>
                <FilterBar>
                    <div className="flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">Device</p>
                            <Select value={selectedUuid || undefined} onValueChange={selectDevice} disabled={devices.length === 0}>
                                <SelectTrigger className="w-full sm:w-[280px]">
                                    <SelectValue placeholder="Select a device" />
                                </SelectTrigger>
                                <SelectContent>
                                    {devices.map((option) => (
                                        <SelectItem key={option.device_uuid} value={option.device_uuid}>
                                            {`${option.name ?? option.device_uuid} · ${option.status_label}`}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        {device ? <p className="text-muted-foreground text-xs sm:text-right">{device.device_uuid}</p> : null}
                    </div>
                </FilterBar>

                <PageHeader
                    title="Energy overview"
                    description={device ? `${device.site?.company?.name ?? 'Site'} · ${device.name}` : 'Provision a device to start monitoring.'}
                    badges={
                        device ? (
                            <Badge
                                variant="outline"
                                className={cn(
                                    'gap-1.5',
                                    online
                                        ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                        : 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300',
                                )}
                            >
                                <span className={cn('size-1.5 rounded-full', online ? 'bg-emerald-500' : 'bg-amber-500')} />
                                {device.status_label}
                            </Badge>
                        ) : null
                    }
                    actions={
                        <Button type="button" variant="outline" size="sm" onClick={refresh} disabled={refreshing}>
                            <RefreshCw className={cn('size-4', refreshing && 'animate-spin')} />
                            Refresh
                        </Button>
                    }
                />

                <MetricGrid columns={4}>
                    <MetricTile
                        label="Total power"
                        value={formatPower(totals?.power_w)}
                        hint={
                            channelCards.length > 0
                                ? `Sum of ${channelCards.length} channel${channelCards.length === 1 ? '' : 's'} · live`
                                : 'No enabled channels'
                        }
                        valueClassName="tabular-nums"
                        icon={<Zap />}
                    />
                    <MetricTile
                        label="Energy today"
                        value={formatEnergy(totals?.today_energy_kwh)}
                        hint="Sum across all channels"
                        valueClassName="tabular-nums"
                        icon={<BatteryCharging />}
                    />
                    <MetricTile
                        label="Peak power today"
                        value={formatPower(totals?.peak_power_today_w)}
                        hint="Highest total instantaneous draw"
                        valueClassName="tabular-nums"
                        icon={<TrendingUp />}
                    />
                    <MetricTile
                        label="Voltage"
                        value={formatVoltage(totals?.voltage_v)}
                        hint="Shared line voltage"
                        valueClassName="tabular-nums"
                        icon={<Gauge />}
                    />
                </MetricGrid>

                <PanelSection
                    title="Live power"
                    description={`${
                        powerChart.series.length > 1 ? 'Last 6 hours · one line per channel' : 'Last 6 hours'
                    } · polls every 12 seconds · updated ${lastUpdated.toLocaleTimeString()}`}
                >
                    <MultiSeriesChart series={powerChart.series} points={powerChart.points} unit="W" height={320} />
                </PanelSection>

                <PanelSection
                    title="Channels"
                    description={
                        channelCards.length === 0
                            ? 'No enabled channels on this device'
                            : `${channelCards.length} channel${channelCards.length === 1 ? '' : 's'} · live values update every 12 seconds`
                    }
                    actions={
                        channelCards.length > 0 ? (
                            <div className="relative w-full sm:w-64">
                                <Search className="text-muted-foreground pointer-events-none absolute top-1/2 left-3 size-3.5 -translate-y-1/2" />
                                <Input
                                    value={channelQuery}
                                    onChange={(event) => setChannelQuery(event.target.value)}
                                    placeholder="Search channels…"
                                    className="pl-9"
                                    aria-label="Search channels"
                                />
                            </div>
                        ) : null
                    }
                    flush
                >
                    {channelCards.length === 0 ? (
                        <p className="text-muted-foreground p-5 text-sm">Enable or create a channel to see live power and energy.</p>
                    ) : (
                        <div className="overflow-x-auto">
                            <table className="w-full min-w-[720px] text-left text-sm">
                                <thead className="border-border/70 bg-muted/40 text-muted-foreground border-b text-xs tracking-wide uppercase">
                                    <tr>
                                        <SortableHeader
                                            label="Channel"
                                            active={sortKey === 'name'}
                                            direction={sortDir}
                                            onClick={() => toggleSort('name')}
                                        />
                                        <SortableHeader
                                            label="Power"
                                            active={sortKey === 'power_w'}
                                            direction={sortDir}
                                            onClick={() => toggleSort('power_w')}
                                            align="right"
                                        />
                                        <SortableHeader
                                            label="Current"
                                            active={sortKey === 'current_a'}
                                            direction={sortDir}
                                            onClick={() => toggleSort('current_a')}
                                            align="right"
                                        />
                                        <SortableHeader
                                            label="Today energy"
                                            active={sortKey === 'today_energy_kwh'}
                                            direction={sortDir}
                                            onClick={() => toggleSort('today_energy_kwh')}
                                            align="right"
                                        />
                                        <SortableHeader
                                            label="% of total"
                                            active={sortKey === 'percent_of_total'}
                                            direction={sortDir}
                                            onClick={() => toggleSort('percent_of_total')}
                                            align="right"
                                        />
                                        <SortableHeader
                                            label="Status"
                                            active={sortKey === 'status'}
                                            direction={sortDir}
                                            onClick={() => toggleSort('status')}
                                        />
                                    </tr>
                                </thead>
                                <tbody>
                                    {visibleChannels.length === 0 ? (
                                        <tr>
                                            <td colSpan={6} className="text-muted-foreground px-4 py-8 text-center">
                                                No channels match “{channelQuery.trim()}”.
                                            </td>
                                        </tr>
                                    ) : (
                                        visibleChannels.map((card) => {
                                            const channelOnline = card.status === 'online';

                                            return (
                                                <tr
                                                    key={card.id}
                                                    className="border-border/50 hover:bg-muted/25 border-b transition-colors last:border-0"
                                                >
                                                    <td className="px-4 py-3">
                                                        <div className="flex min-w-0 items-center gap-2">
                                                            <span
                                                                className="ring-border/50 size-2.5 shrink-0 rounded-full ring-2"
                                                                style={{ backgroundColor: card.color }}
                                                                aria-hidden
                                                            />
                                                            <span className="truncate font-medium">{card.name}</span>
                                                            {card.ct_input !== null ? (
                                                                <span className="bg-muted text-muted-foreground shrink-0 rounded px-1.5 py-0.5 text-[10px] font-medium tracking-wide uppercase">
                                                                    {ctInputLabel(card.ct_input)}
                                                                </span>
                                                            ) : null}
                                                        </div>
                                                    </td>
                                                    <td className="px-4 py-3 text-right tabular-nums">{formatPower(card.power_w)}</td>
                                                    <td className="px-4 py-3 text-right tabular-nums">{formatCurrent(card.current_a)}</td>
                                                    <td className="px-4 py-3 text-right tabular-nums">{formatEnergy(card.today_energy_kwh)}</td>
                                                    <td className="text-muted-foreground px-4 py-3 text-right tabular-nums">
                                                        {card.percent_of_total !== null ? (
                                                            <div className="flex items-center justify-end gap-2">
                                                                <span
                                                                    className="bg-muted hidden h-1.5 w-16 overflow-hidden rounded-full sm:block"
                                                                    aria-hidden
                                                                >
                                                                    <span
                                                                        className="block h-full rounded-full"
                                                                        style={{
                                                                            width: `${Math.min(100, Math.max(0, card.percent_of_total))}%`,
                                                                            backgroundColor: card.color,
                                                                        }}
                                                                    />
                                                                </span>
                                                                <span className="w-12">{card.percent_of_total.toFixed(1)}%</span>
                                                            </div>
                                                        ) : (
                                                            '—'
                                                        )}
                                                    </td>
                                                    <td className="px-4 py-3">
                                                        <div className="flex flex-col gap-0.5">
                                                            <Badge
                                                                variant="outline"
                                                                className={cn(
                                                                    'w-fit gap-1.5',
                                                                    channelOnline
                                                                        ? 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300'
                                                                        : 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300',
                                                                )}
                                                            >
                                                                <span
                                                                    className={cn(
                                                                        'size-1.5 rounded-full',
                                                                        channelOnline ? 'bg-emerald-500' : 'bg-amber-500',
                                                                    )}
                                                                />
                                                                {card.status_label}
                                                            </Badge>
                                                            <span className="text-muted-foreground text-xs">
                                                                {card.recorded_at ? formatRelativeTime(card.recorded_at) : 'No data yet'}
                                                            </span>
                                                        </div>
                                                    </td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>
                    )}
                </PanelSection>

                <PanelSection
                    title="Device status"
                    description={
                        device
                            ? `Offline after ${device.offline_after_seconds}s without data (3× ${device.measurement_interval_seconds}s interval)`
                            : 'ESP32 meter health'
                    }
                >
                    {device ? (
                        <div className="grid gap-4 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5">
                            <StatusRow
                                icon={<Radio className="size-4" />}
                                label="Status"
                                value={device.status_label}
                                tone={online ? 'good' : 'warn'}
                            />
                            <StatusRow icon={<Activity className="size-4" />} label="Last seen" value={formatRelativeTime(device.last_seen_at)} />
                            <StatusRow icon={<Signal className="size-4" />} label="Signal" value={formatRssi(device.wifi_rssi)} />
                            <StatusRow icon={<Zap className="size-4" />} label="Report every" value={`${device.measurement_interval_seconds}s`} />
                            <StatusRow icon={<Cpu className="size-4" />} label="Firmware" value={device.firmware_version ?? '—'} />
                            <StatusRow icon={<Wifi className="size-4" />} label="Device UUID" value={device.device_uuid} />
                        </div>
                    ) : (
                        <p className="text-muted-foreground text-sm">No device configured.</p>
                    )}
                </PanelSection>
            </PageShell>
        </AppLayout>
    );
}

function sortValue(card: ChannelCard, key: SortKey): string | number | null {
    switch (key) {
        case 'name':
            return card.name.toLowerCase();
        case 'power_w':
            return card.power_w;
        case 'current_a':
            return card.current_a;
        case 'today_energy_kwh':
            return card.today_energy_kwh;
        case 'percent_of_total':
            return card.percent_of_total;
        case 'status':
            return card.status;
    }
}

function SortableHeader({
    label,
    active,
    direction,
    onClick,
    align = 'left',
}: {
    label: string;
    active: boolean;
    direction: SortDir;
    onClick: () => void;
    align?: 'left' | 'right';
}) {
    const Icon = !active ? ArrowUpDown : direction === 'asc' ? ArrowUp : ArrowDown;

    return (
        <th className={cn('px-4 py-3 font-medium', align === 'right' && 'text-right')}>
            <button
                type="button"
                onClick={onClick}
                className={cn(
                    'hover:text-foreground inline-flex items-center gap-1.5 transition-colors',
                    align === 'right' && 'flex-row-reverse',
                    active ? 'text-foreground' : 'text-muted-foreground',
                )}
            >
                {label}
                <Icon className="size-3.5 opacity-70" />
            </button>
        </th>
    );
}

function StatusRow({
    icon,
    label,
    value,
    tone = 'neutral',
}: {
    icon: React.ReactNode;
    label: string;
    value: string;
    tone?: 'neutral' | 'good' | 'warn';
}) {
    return (
        <div className="border-border/70 bg-muted/20 flex items-start gap-3 rounded-lg border p-3">
            <div className="bg-primary/10 text-primary mt-0.5 rounded-md p-2">{icon}</div>
            <div className="min-w-0">
                <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">{label}</p>
                <p
                    className={cn(
                        'mt-0.5 truncate text-sm font-medium',
                        tone === 'good' && 'text-emerald-600 dark:text-emerald-400',
                        tone === 'warn' && 'text-amber-600 dark:text-amber-400',
                    )}
                >
                    {value}
                </p>
            </div>
        </div>
    );
}
