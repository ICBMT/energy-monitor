import { ChartLegend, ChartTooltip, useHiddenSeries } from '@/components/dashboard/chart-primitives';
import { computeYDomain } from '@/components/dashboard/energy-chart';
import { cn } from '@/lib/utils';
import type { ChannelSeriesMeta, MultiSeriesPoint } from '@/types/energy';
import { useId } from 'react';
import { Area, CartesianGrid, ComposedChart, Line, ResponsiveContainer, Tooltip, XAxis, YAxis } from 'recharts';

type MultiSeriesChartProps = {
    series: ChannelSeriesMeta[];
    points: MultiSeriesPoint[];
    unit: string;
    height?: number;
    className?: string;
    valueFormatter?: (value: number) => string;
};

function defaultTick(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    if (/^\d{4}-\d{2}-\d{2}$/.test(iso)) {
        return date.toLocaleDateString(undefined, { month: 'short', day: 'numeric' });
    }

    return date.toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });
}

function defaultValue(value: number, unit: string): string {
    if (unit === 'kWh') {
        if (Math.abs(value) < 0.01) {
            return `${value.toFixed(4)} ${unit}`;
        }

        return `${value.toFixed(3)} ${unit}`;
    }

    if (unit === 'W' && value >= 1000) {
        return `${(value / 1000).toFixed(2)} kW`;
    }

    if (unit === 'A' || unit === 'V') {
        return `${value.toFixed(2)} ${unit}`;
    }

    return `${value.toFixed(0)} ${unit}`;
}

function formatAxisTick(value: number, unit: string): string {
    if (unit === 'kWh') {
        return Math.abs(value) < 0.01 ? value.toFixed(3) : value.toFixed(2);
    }

    if (unit === 'W' && value >= 1000) {
        return `${(value / 1000).toFixed(1)}k`;
    }

    if (unit === 'A') {
        return value.toFixed(2);
    }

    return Number.isInteger(value) ? String(value) : value.toFixed(1);
}

export function MultiSeriesChart({ series, points, unit, height = 320, className, valueFormatter }: MultiSeriesChartProps) {
    const gradientId = `line-fill-${useId().replace(/[^a-zA-Z0-9_-]/g, '')}`;
    const { hidden, toggle, isHidden, visibleSeries } = useHiddenSeries(series);

    const hasData = points.some((point) =>
        series.some((meta) => {
            const value = point[meta.key];
            return typeof value === 'number' && Number.isFinite(value);
        }),
    );

    if (!hasData) {
        return (
            <div
                className={cn(
                    'border-border/70 bg-muted/10 text-muted-foreground flex h-[280px] items-center justify-center rounded-lg border border-dashed text-sm',
                    className,
                )}
                style={{ height }}
            >
                No readings in this range yet.
            </div>
        );
    }

    const numericValues = points.flatMap((point) =>
        visibleSeries.map((meta) => point[meta.key]).filter((value): value is number => typeof value === 'number' && Number.isFinite(value)),
    );

    const yDomain = computeYDomain(numericValues, unit);

    // A single visible series gets a soft gradient fill so it reads as a filled area.
    const filledSeries = visibleSeries.length === 1 && visibleSeries[0].key !== 'total' ? visibleSeries[0] : null;

    return (
        <div className={cn('flex w-full flex-col', className)} style={{ height }}>
            <ChartLegend series={series} hidden={hidden} onToggle={toggle} />
            <div className="min-h-0 flex-1">
                <ResponsiveContainer width="100%" height="100%">
                    <ComposedChart data={points} margin={{ top: 8, right: 12, left: 0, bottom: 0 }}>
                        <defs>
                            {filledSeries ? (
                                <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                                    <stop offset="5%" stopColor={filledSeries.color} stopOpacity={0.28} />
                                    <stop offset="95%" stopColor={filledSeries.color} stopOpacity={0} />
                                </linearGradient>
                            ) : null}
                        </defs>
                        <CartesianGrid strokeDasharray="3 3" vertical={false} className="stroke-border/60" />
                        <XAxis
                            dataKey="t"
                            tickFormatter={defaultTick}
                            tickLine={false}
                            axisLine={false}
                            minTickGap={32}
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
                            tickFormatter={(value: number) => formatAxisTick(value, unit)}
                        />
                        <Tooltip
                            cursor={{ stroke: 'var(--border)', strokeWidth: 1 }}
                            content={
                                <ChartTooltip
                                    labelFormatter={defaultTick}
                                    valueFormatter={(value) => (valueFormatter ? valueFormatter(value) : defaultValue(value, unit))}
                                />
                            }
                        />
                        {filledSeries ? (
                            <Area
                                type="monotone"
                                dataKey={filledSeries.key}
                                stroke="none"
                                fill={`url(#${gradientId})`}
                                connectNulls
                                isAnimationActive={false}
                                activeDot={false}
                                legendType="none"
                                tooltipType="none"
                            />
                        ) : null}
                        {series.map((meta) => (
                            <Line
                                key={meta.key}
                                type="monotone"
                                dataKey={meta.key}
                                name={meta.name}
                                stroke={meta.color}
                                strokeWidth={meta.key === 'total' ? 2 : 2.25}
                                strokeDasharray={meta.key === 'total' ? '6 4' : undefined}
                                strokeLinecap="round"
                                strokeLinejoin="round"
                                dot={false}
                                activeDot={{ r: 4, strokeWidth: 2, stroke: 'var(--card)', fill: meta.color }}
                                connectNulls
                                hide={isHidden(meta.key)}
                                isAnimationActive={false}
                            />
                        ))}
                    </ComposedChart>
                </ResponsiveContainer>
            </div>
        </div>
    );
}
