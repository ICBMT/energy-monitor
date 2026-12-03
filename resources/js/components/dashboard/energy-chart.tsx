import {
    Area,
    AreaChart,
    CartesianGrid,
    ResponsiveContainer,
    Tooltip,
    XAxis,
    YAxis,
} from 'recharts';
import { cn } from '@/lib/utils';

export type ChartPoint = {
    t: string;
    v: number | null;
};

type EnergyChartProps = {
    data: ChartPoint[];
    unit: string;
    color?: string;
    gradientId?: string;
    height?: number;
    className?: string;
    valueFormatter?: (value: number) => string;
    tickFormatter?: (value: string) => string;
};

function defaultTick(iso: string): string {
    const date = new Date(iso);

    if (Number.isNaN(date.getTime())) {
        return iso;
    }

    // Date-only strings (YYYY-MM-DD)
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

    if (unit === 'W' || unit === 'kW') {
        if (unit === 'W' && value >= 1000) {
            return `${(value / 1000).toFixed(2)} kW`;
        }

        return `${value.toFixed(unit === 'kW' ? 2 : 0)} ${unit}`;
    }

    return `${value.toFixed(2)} ${unit}`;
}

/**
 * Pad the Y domain tightly around actual data so small kWh values remain readable
 * instead of collapsing against a large default axis.
 */
export function computeYDomain(values: number[], unit: string): [number, number] {
    if (values.length === 0) {
        return [0, 1];
    }

    const min = Math.min(...values);
    const max = Math.max(...values);
    const span = max - min;

    if (span === 0) {
        const magnitude = Math.abs(max);
        const cushion =
            unit === 'kWh'
                ? Math.max(magnitude * 0.35, 0.005)
                : Math.max(magnitude * 0.2, unit === 'A' ? 0.05 : 1);

        return [Math.max(0, max - cushion), max + cushion];
    }

    const pad =
        unit === 'kWh'
            ? Math.max(span * 0.15, 0.001)
            : Math.max(span * 0.1, unit === 'A' ? 0.01 : span * 0.05);

    const lower = min >= 0 ? Math.max(0, min - pad) : min - pad;

    return [lower, max + pad];
}

function formatAxisTick(value: number, unit: string): string {
    if (unit === 'kWh') {
        if (Math.abs(value) < 0.01) {
            return value.toFixed(3);
        }

        return value.toFixed(2);
    }

    if (unit === 'W' && value >= 1000) {
        return `${(value / 1000).toFixed(1)}k`;
    }

    if (unit === 'A') {
        return value.toFixed(2);
    }

    return Number.isInteger(value) ? String(value) : value.toFixed(1);
}

export function EnergyChart({
    data,
    unit,
    color = '#0ea5e9',
    gradientId = 'energyFill',
    height = 280,
    className,
    valueFormatter,
    tickFormatter = defaultTick,
}: EnergyChartProps) {
    const chartData = data
        .filter((point) => point.v !== null)
        .map((point) => ({
            t: point.t,
            v: point.v as number,
        }));

    if (chartData.length === 0) {
        return (
            <div
                className={cn(
                    'flex h-[280px] items-center justify-center rounded-lg border border-dashed border-border/70 text-sm text-muted-foreground',
                    className,
                )}
            >
                No readings in this range yet.
            </div>
        );
    }

    const yDomain = computeYDomain(
        chartData.map((point) => point.v),
        unit,
    );

    return (
        <div className={cn('w-full', className)} style={{ height }}>
            <ResponsiveContainer width="100%" height="100%">
                <AreaChart data={chartData} margin={{ top: 8, right: 8, left: 0, bottom: 0 }}>
                    <defs>
                        <linearGradient id={gradientId} x1="0" y1="0" x2="0" y2="1">
                            <stop offset="0%" stopColor={color} stopOpacity={0.35} />
                            <stop offset="100%" stopColor={color} stopOpacity={0.02} />
                        </linearGradient>
                    </defs>
                    <CartesianGrid strokeDasharray="3 3" vertical={false} className="stroke-border/60" />
                    <XAxis
                        dataKey="t"
                        tickFormatter={tickFormatter}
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
                        contentStyle={{
                            borderRadius: 12,
                            border: '1px solid hsl(var(--border))',
                            background: 'hsl(var(--card))',
                            color: 'hsl(var(--card-foreground))',
                            boxShadow: '0 8px 24px rgba(0,0,0,0.08)',
                        }}
                        labelFormatter={(label) => tickFormatter(String(label))}
                        formatter={(value) => [
                            valueFormatter
                                ? valueFormatter(Number(value))
                                : defaultValue(Number(value), unit),
                            unit,
                        ]}
                    />
                    <Area
                        type="monotone"
                        dataKey="v"
                        stroke={color}
                        strokeWidth={2.25}
                        fill={`url(#${gradientId})`}
                        dot={chartData.length === 1}
                        activeDot={{ r: 4, strokeWidth: 0 }}
                    />
                </AreaChart>
            </ResponsiveContainer>
        </div>
    );
}
