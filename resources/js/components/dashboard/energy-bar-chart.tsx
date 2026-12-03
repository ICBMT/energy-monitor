import { ChartLegend, ChartTooltip, useHiddenSeries } from '@/components/dashboard/chart-primitives';
import { computeYDomain } from '@/components/dashboard/energy-chart';
import { cn } from '@/lib/utils';
import { formatEnergy, TOTAL_COLOR, type ChannelSeriesMeta, type MultiSeriesPoint } from '@/types/energy';
import { Bar, BarChart, CartesianGrid, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type EnergyBarChartProps = {
    series: ChannelSeriesMeta[];
    points: MultiSeriesPoint[];
    mode: 'hourly' | 'daily';
    stacked?: boolean;
    height?: number;
    className?: string;
};

function tickLabel(iso: string, mode: 'hourly' | 'daily'): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    if (mode === 'daily' || /^\d{4}-\d{2}-\d{2}$/.test(iso)) {
        return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    }

    return date.toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });
}

export function EnergyBarChart({ series, points, mode, stacked = true, height = 280, className }: EnergyBarChartProps) {
    const { hidden, toggle, isHidden, visibleSeries } = useHiddenSeries(series);

    const channelSeries = series.filter((meta) => meta.key !== 'total');
    const totalSeries = series.find((meta) => meta.key === 'total');
    const visibleChannels = visibleSeries.filter((meta) => meta.key !== 'total');
    const showTotalBar = Boolean(totalSeries && !stacked && !isHidden('total'));

    if (points.length === 0 || channelSeries.length === 0) {
        return (
            <div
                className={cn(
                    'border-border/70 bg-muted/10 text-muted-foreground flex h-[280px] items-center justify-center rounded-lg border border-dashed text-sm',
                    className,
                )}
                style={{ height }}
            >
                No energy data in this range yet.
            </div>
        );
    }

    const numericValues = points.flatMap((point) =>
        visibleChannels.map((meta) => point[meta.key]).filter((value): value is number => typeof value === 'number' && Number.isFinite(value)),
    );

    const isStacked = stacked && channelSeries.length > 1;

    // For stacked bars, domain should cover per-bucket totals.
    const domainValues = isStacked
        ? points.map((point) =>
              visibleChannels.reduce((sum, meta) => {
                  const value = point[meta.key];
                  return sum + (typeof value === 'number' ? value : 0);
              }, 0),
          )
        : numericValues;

    const yDomain = computeYDomain(domainValues, 'kWh');

    // Only the top-most segment of a stack gets rounded corners.
    const topKey = isStacked ? visibleChannels[visibleChannels.length - 1]?.key : null;

    // The total is only drawn as its own bar when the chart is not stacked.
    const legendSeries = showTotalBar && totalSeries ? [...channelSeries, totalSeries] : channelSeries;

    return (
        <div className={cn('flex w-full flex-col', className)} style={{ height }}>
            <ChartLegend series={legendSeries} hidden={hidden} onToggle={toggle} />
            <div className="min-h-0 flex-1">
                <ResponsiveContainer width="100%" height="100%">
                    <BarChart data={points} margin={{ top: 8, right: 12, left: 0, bottom: 0 }} barGap={2}>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} className="stroke-border/60" />
                        <XAxis
                            dataKey="t"
                            tickFormatter={(value) => tickLabel(String(value), mode)}
                            tickLine={false}
                            axisLine={false}
                            minTickGap={28}
                            tick={{ fontSize: 11, fill: 'currentColor' }}
                            className="text-muted-foreground"
                        />
                        <YAxis
                            domain={yDomain}
                            allowDataOverflow
                            tickLine={false}
                            axisLine={false}
                            width={56}
                            tick={{ fontSize: 11, fill: 'currentColor' }}
                            className="text-muted-foreground"
                            tickFormatter={(value: number) => (Math.abs(value) < 0.01 ? value.toFixed(3) : value.toFixed(2))}
                        />
                        <Tooltip
                            cursor={{ fill: 'var(--muted)', opacity: 0.5 }}
                            content={
                                <ChartTooltip
                                    labelFormatter={(label) => tickLabel(label, mode)}
                                    valueFormatter={(value) => formatEnergy(value)}
                                    showSum={isStacked}
                                    sumColor={totalSeries?.color ?? TOTAL_COLOR}
                                />
                            }
                        />
                        {channelSeries.map((meta) => (
                            <Bar
                                key={meta.key}
                                dataKey={meta.key}
                                name={meta.name}
                                fill={meta.color}
                                stackId={isStacked ? 'energy' : undefined}
                                radius={isStacked ? (meta.key === topKey ? [4, 4, 0, 0] : [0, 0, 0, 0]) : [4, 4, 0, 0]}
                                maxBarSize={channelSeries.length > 1 && !isStacked ? 28 : 40}
                                hide={isHidden(meta.key)}
                                isAnimationActive={false}
                            />
                        ))}
                        {showTotalBar && totalSeries ? (
                            <Bar
                                key="total"
                                dataKey="total"
                                name={totalSeries.name}
                                fill={totalSeries.color}
                                radius={[4, 4, 0, 0]}
                                maxBarSize={28}
                                isAnimationActive={false}
                            />
                        ) : null}
                    </BarChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}
