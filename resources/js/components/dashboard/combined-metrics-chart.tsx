import {
    CartesianGrid,
    Legend,
    Line,
    LineChart,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { cn } from '@/lib/utils';
import {
    formatCurrent,
    formatEnergy,
    formatPower,
    formatVoltage,
    type MetricsPoint,
} from '@/types/energy';

const SERIES = [
    { key: 'power', label: 'Power', color: '#0ea5e9', format: formatPower },
    { key: 'voltage', label: 'Voltage', color: '#8b5cf6', format: formatVoltage },
    { key: 'current', label: 'Current', color: '#f59e0b', format: formatCurrent },
    { key: 'energy', label: 'Energy', color: '#10b981', format: formatEnergy },
] as const;

type SeriesKey = (typeof SERIES)[number]['key'];

type CombinedMetricsChartProps = {
    data: MetricsPoint[];
    height?: number;
    className?: string;
};

function tickLabel(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    return date.toLocaleTimeString(undefined, {
        hour: '2-digit',
        minute: '2-digit',
    });
}

/**
 * Normalize each series independently to 0–100 so Power (~100 W), Voltage (~230 V),
 * Current (~0.5 A), and Energy (~0.06 kWh) can share one chart without crushing small lines.
 */
function normalizeSeries(data: MetricsPoint[]): Array<
    MetricsPoint & {
        powerN: number | null;
        voltageN: number | null;
        currentN: number | null;
        energyN: number | null;
    }
> {
    const ranges = SERIES.reduce(
        (acc, series) => {
            const values = data
                .map((point) => point[series.key])
                .filter((value): value is number => value !== null && Number.isFinite(value));

            if (values.length === 0) {
                acc[series.key] = { min: 0, max: 1 };

                return acc;
            }

            const min = Math.min(...values);
            const max = Math.max(...values);
            acc[series.key] = {
                min,
                max: max === min ? min + (Math.abs(min) || 1) * 0.01 : max,
            };

            return acc;
        },
        {} as Record<SeriesKey, { min: number; max: number }>,
    );

    return data.map((point) => {
        const normalized = { ...point } as MetricsPoint & Record<`${SeriesKey}N`, number | null>;

        for (const series of SERIES) {
            const raw = point[series.key];
            const { min, max } = ranges[series.key];

            normalized[`${series.key}N`] =
                raw === null || !Number.isFinite(raw)
                    ? null
                    : ((raw - min) / (max - min)) * 100;
        }

        return normalized;
    });
}

function CombinedTooltip({
    active,
    label,
    payload,
}: {
    active?: boolean;
    label?: string;
    payload?: Array<{ dataKey?: string | number; payload?: MetricsPoint }>;
}) {
    if (!active || !payload?.length) {
        return null;
    }

    const point = payload[0]?.payload;

    if (!point) {
        return null;
    }

    return (
        <div className="min-w-[180px] rounded-xl border border-border/80 bg-card px-3.5 py-3 text-card-foreground shadow-lg">
            <p className="mb-2 text-xs font-medium text-muted-foreground">
                {label ? tickLabel(String(label)) : ''}
            </p>
            <ul className="space-y-1.5">
                {SERIES.map((series) => (
                    <li key={series.key} className="flex items-center justify-between gap-4 text-sm">
                        <span className="flex items-center gap-2 text-muted-foreground">
                            <span
                                className="size-2 shrink-0 rounded-full"
                                style={{ backgroundColor: series.color }}
                            />
                            {series.label}
                        </span>
                        <span className="font-medium tabular-nums text-foreground">
                            {series.format(point[series.key])}
                        </span>
                    </li>
                ))}
            </ul>
        </div>
    );
}

export function CombinedMetricsChart({
    data,
    height = 340,
    className,
}: CombinedMetricsChartProps) {
    if (data.length === 0) {
        return (
            <div
                className={cn(
                    'flex h-[340px] items-center justify-center rounded-lg border border-dashed border-border/70 text-sm text-muted-foreground',
                    className,
                )}
            >
                No readings in this window yet.
            </div>
        );
    }

    const chartData = normalizeSeries(data);

    return (
        <div className={cn('w-full', className)} style={{ height }}>
            <ResponsiveContainer width="100%" height="100%">
                <LineChart data={chartData} margin={{ top: 8, right: 12, left: 0, bottom: 0 }}>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} className="stroke-border/60" />
                    <XAxis
                        dataKey="t"
                        tickFormatter={tickLabel}
                        tickLine={false}
                        axisLine={false}
                        minTickGap={36}
                        tick={{ fontSize: 11, fill: 'currentColor' }}
                        className="text-muted-foreground"
                    />
                    <YAxis
                        domain={[0, 100]}
                        tickLine={false}
                        axisLine={false}
                        width={40}
                        tick={{ fontSize: 11, fill: 'currentColor' }}
                        className="text-muted-foreground"
                        tickFormatter={(value: number) => `${value}%`}
                    />
                    <Tooltip
                        content={<CombinedTooltip />}
                        cursor={{ stroke: 'hsl(var(--border))', strokeDasharray: '4 4' }}
                    />
                    <Legend
                        verticalAlign="top"
                        align="right"
                        iconType="circle"
                        iconSize={8}
                        wrapperStyle={{ paddingBottom: 12, fontSize: 12 }}
                    />
                    {SERIES.map((series) => (
                        <Line
                            key={series.key}
                            type="monotone"
                            dataKey={`${series.key}N`}
                            name={series.label}
                            stroke={series.color}
                            strokeWidth={2.25}
                            dot={false}
                            activeDot={{ r: 4, strokeWidth: 0, fill: series.color }}
                            connectNulls
                            isAnimationActive={false}
                        />
                    ))}
                </LineChart>
            </ResponsiveContainer>
        </div>
    );
}
