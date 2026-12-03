import { EnergyBarChart } from '@/components/dashboard/energy-bar-chart';
import { MultiSeriesChart } from '@/components/dashboard/multi-series-chart';
import { FlashToast } from '@/components/flash-toast';
import { FilterBar, PageHeader, PageShell, PanelSection } from '@/components/layout/page-shell';
import { Button } from '@/components/ui/button';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogTitle, DialogTrigger } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import { cn } from '@/lib/utils';
import type { BreadcrumbItem } from '@/types';
import type { HistoryPage } from '@/types/energy';
import { Head, router, usePage } from '@inertiajs/react';
import { LoaderCircle, Trash2 } from 'lucide-react';
import { useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'History', href: '/history' }];

const ranges = [
    { key: 'today', label: 'Today' },
    { key: 'yesterday', label: 'Yesterday' },
    { key: '7d', label: '7 days' },
    { key: '30d', label: '30 days' },
    { key: 'custom', label: 'Custom' },
] as const;

function rangeLabel(range: string, from: string, to: string): string {
    switch (range) {
        case 'yesterday':
            return "yesterday's history";
        case '7d':
            return 'the last 7 days of history';
        case '30d':
            return 'the last 30 days of history';
        case 'custom':
            return `history from ${from} to ${to}`;
        default:
            return "today's history";
    }
}

export default function HistoryIndex({ device, channels, channel_id: channelId, range, from, to, series }: HistoryPage) {
    const [customFrom, setCustomFrom] = useState(from);
    const [customTo, setCustomTo] = useState(to);
    const [dialogOpen, setDialogOpen] = useState(false);
    const [clearing, setClearing] = useState(false);
    const { flash } = usePage().props as {
        flash?: { success?: string | null; error?: string | null };
    };

    const navigate = (params: { range?: string; from?: string; to?: string; channel?: number | 'all' | null }) => {
        const query: Record<string, string | number> = {
            range: params.range ?? range,
        };

        if (device?.device_uuid) {
            query.device = device.device_uuid;
        }

        const nextChannel = 'channel' in params ? params.channel : channelId;
        if (nextChannel !== null && nextChannel !== undefined && nextChannel !== 'all') {
            query.channel = nextChannel;
        }

        if ((params.range ?? range) === 'custom') {
            query.from = params.from ?? customFrom;
            query.to = params.to ?? customTo;
        }

        router.get('/history', query, { preserveState: true, replace: true });
    };

    const selectRange = (next: string) => {
        if (next === 'custom') {
            navigate({ range: 'custom', from: customFrom, to: customTo });
            return;
        }

        navigate({ range: next });
    };

    const selectChannel = (value: string) => {
        navigate({ channel: value === 'all' ? 'all' : Number(value), range });
    };

    const clearHistory = () => {
        setClearing(true);

        router.delete(route('history.destroy'), {
            data: {
                range,
                from: range === 'custom' ? customFrom : from,
                to: range === 'custom' ? customTo : to,
                device: device?.device_uuid,
            },
            preserveScroll: true,
            onFinish: () => setClearing(false),
            onSuccess: () => setDialogOpen(false),
        });
    };

    const energyMode = series.energy.mode;
    const energyDescription =
        energyMode === 'hourly' ? 'Hourly kWh from energy_hourly · stacked by channel' : 'Daily kWh from energy_daily · stacked by channel';

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="History" />
            <PageShell>
                <PageHeader
                    title="Historical trends"
                    description={device ? `Readings for ${device.name}` : 'No device data available yet.'}
                    actions={
                        <Dialog open={dialogOpen} onOpenChange={setDialogOpen}>
                            <DialogTrigger asChild>
                                <Button type="button" variant="outline" size="sm" disabled={!device} className="gap-2">
                                    <Trash2 className="size-4" />
                                    Clear history
                                </Button>
                            </DialogTrigger>
                            <DialogContent>
                                <DialogTitle>Clear history?</DialogTitle>
                                <DialogDescription>
                                    This permanently deletes {rangeLabel(range, customFrom, customTo)} for {device?.name ?? 'this device'}, including
                                    measurements and energy aggregates. This cannot be undone.
                                </DialogDescription>
                                <DialogFooter>
                                    <DialogClose asChild>
                                        <Button type="button" variant="secondary">
                                            Cancel
                                        </Button>
                                    </DialogClose>
                                    <Button type="button" variant="destructive" disabled={clearing} onClick={clearHistory}>
                                        {clearing ? <LoaderCircle className="size-4 animate-spin" /> : null}
                                        Clear history
                                    </Button>
                                </DialogFooter>
                            </DialogContent>
                        </Dialog>
                    }
                />

                <FilterBar>
                    <div className="flex w-full flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                        <div className="flex flex-wrap items-center gap-2">
                            {ranges.map((item) => (
                                <Button
                                    key={item.key}
                                    type="button"
                                    size="sm"
                                    variant={range === item.key ? 'default' : 'outline'}
                                    onClick={() => selectRange(item.key)}
                                    className={cn(range === item.key && 'shadow-sm')}
                                >
                                    {item.label}
                                </Button>
                            ))}
                        </div>

                        <div className="flex flex-wrap items-center gap-2">
                            <Select
                                value={channelId !== null ? String(channelId) : 'all'}
                                onValueChange={selectChannel}
                                disabled={channels.length === 0}
                            >
                                <SelectTrigger className="w-[200px]">
                                    <SelectValue placeholder="Channel" />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="all">All channels</SelectItem>
                                    {channels.map((channel) => (
                                        <SelectItem key={channel.id} value={String(channel.id)}>
                                            <span className="flex items-center gap-2">
                                                <span
                                                    className="size-2 shrink-0 rounded-full"
                                                    style={{ backgroundColor: channel.color }}
                                                    aria-hidden
                                                />
                                                <span>{channel.name}</span>
                                                {channel.ct_input !== null ? (
                                                    <span className="text-muted-foreground text-xs">CT {channel.ct_input}</span>
                                                ) : null}
                                            </span>
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                    </div>

                    {range === 'custom' ? (
                        <div className="flex w-full flex-wrap items-center gap-2">
                            <Input type="date" value={customFrom} onChange={(event) => setCustomFrom(event.target.value)} className="w-auto" />
                            <span className="text-muted-foreground text-sm">to</span>
                            <Input type="date" value={customTo} onChange={(event) => setCustomTo(event.target.value)} className="w-auto" />
                            <Button type="button" size="sm" onClick={() => selectRange('custom')}>
                                Apply
                            </Button>
                        </div>
                    ) : null}
                </FilterBar>

                <div className="grid gap-6 lg:grid-cols-2">
                    <PanelSection title="Power" description="Watts over time by channel">
                        <MultiSeriesChart series={series.power.series} points={series.power.points} unit="W" />
                    </PanelSection>
                    <PanelSection title="Energy" description={energyDescription}>
                        <EnergyBarChart
                            series={series.energy.series}
                            points={series.energy.points}
                            mode={series.energy.mode}
                            stacked={series.energy.include_total || series.energy.series.length > 1}
                            height={320}
                        />
                    </PanelSection>
                    <PanelSection title="Voltage" description="Volts over time">
                        <MultiSeriesChart series={series.voltage.series} points={series.voltage.points} unit="V" />
                    </PanelSection>
                    <PanelSection title="Current" description="Amps over time by channel">
                        <MultiSeriesChart series={series.current.series} points={series.current.points} unit="A" />
                    </PanelSection>
                </div>
            </PageShell>

            <FlashToast key={flash?.success ?? flash?.error ?? 'none'} />
        </AppLayout>
    );
}
