import { cn } from '@/lib/utils';
import type { ChannelSeriesMeta } from '@/types/energy';
import { useCallback, useMemo, useState } from 'react';

type TooltipEntry = {
    dataKey?: string | number;
    name?: string | number;
    value?: number | string | null;
    color?: string;
    stroke?: string;
    fill?: string;
};

/**
 * Tracks which series the user has toggled off through the legend.
 */
export function useHiddenSeries(series: ChannelSeriesMeta[]) {
    const [hidden, setHidden] = useState<string[]>([]);

    const toggle = useCallback((key: string) => {
        setHidden((current) => (current.includes(key) ? current.filter((item) => item !== key) : [...current, key]));
    }, []);

    const isHidden = useCallback((key: string) => hidden.includes(key), [hidden]);

    // Drop keys that no longer exist (device or channel selection changed).
    const keys = useMemo(() => new Set(series.map((meta) => meta.key)), [series]);
    const activeHidden = useMemo(() => hidden.filter((key) => keys.has(key)), [hidden, keys]);

    const visibleSeries = useMemo(() => series.filter((meta) => !activeHidden.includes(meta.key)), [series, activeHidden]);

    return { hidden: activeHidden, toggle, isHidden, visibleSeries };
}

/**
 * Interactive legend: click an entry to hide or show that series.
 * Rendered above the plot, right-aligned, where the static legend used to be.
 */
export function ChartLegend({
    series,
    hidden,
    onToggle,
    className,
}: {
    series: ChannelSeriesMeta[];
    hidden: string[];
    onToggle: (key: string) => void;
    className?: string;
}) {
    if (series.length <= 1) {
        return null;
    }

    return (
        <div className={cn('flex flex-wrap items-center justify-end gap-x-1 gap-y-1 pb-2', className)} role="group" aria-label="Toggle chart series">
            {series.map((meta) => {
                const isHidden = hidden.includes(meta.key);
                const isTotal = meta.key === 'total';

                return (
                    <button
                        key={meta.key}
                        type="button"
                        onClick={() => onToggle(meta.key)}
                        aria-pressed={!isHidden}
                        title={isHidden ? `Show ${meta.name}` : `Hide ${meta.name}`}
                        className={cn(
                            'inline-flex items-center gap-1.5 rounded-md px-1.5 py-1 text-xs transition-colors',
                            'hover:bg-muted focus-visible:ring-ring focus-visible:ring-2 focus-visible:ring-offset-1 focus-visible:outline-none',
                            isHidden ? 'text-muted-foreground/60 line-through' : 'text-muted-foreground hover:text-foreground',
                        )}
                    >
                        {isTotal ? (
                            <span className="h-0 w-3.5 border-t-2 border-dashed" style={{ borderColor: meta.color }} aria-hidden />
                        ) : (
                            <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: meta.color }} aria-hidden />
                        )}
                        {meta.name}
                    </button>
                );
            })}
        </div>
    );
}

export function ChartTooltip({
    active,
    payload,
    label,
    labelFormatter,
    valueFormatter,
    showSum = false,
    sumLabel = 'Total',
    sumColor,
}: {
    active?: boolean;
    payload?: TooltipEntry[];
    label?: string | number;
    labelFormatter?: (label: string) => string;
    valueFormatter?: (value: number, entry: TooltipEntry) => string;
    showSum?: boolean;
    sumLabel?: string;
    sumColor?: string;
}) {
    if (!active || !payload || payload.length === 0) {
        return null;
    }

    const rows = payload
        .filter((entry) => entry.value !== null && entry.value !== undefined)
        .map((entry) => ({
            key: String(entry.dataKey ?? entry.name ?? ''),
            name: String(entry.name ?? entry.dataKey ?? ''),
            value: Number(entry.value),
            color: entry.color ?? entry.stroke ?? entry.fill ?? 'currentColor',
        }))
        .sort((left, right) => {
            if (left.key === 'total') {
                return 1;
            }

            if (right.key === 'total') {
                return -1;
            }

            return right.value - left.value;
        });

    if (rows.length === 0) {
        return null;
    }

    const format = (value: number, entry: TooltipEntry) => (valueFormatter ? valueFormatter(value, entry) : String(value));

    const sum = rows.filter((row) => row.key !== 'total').reduce((total, row) => total + row.value, 0);

    return (
        <div className="border-border/80 bg-popover/95 text-popover-foreground min-w-[11rem] rounded-lg border p-2.5 shadow-md backdrop-blur-sm">
            <p className="text-muted-foreground mb-1.5 text-[11px] font-medium tracking-wide uppercase">
                {labelFormatter ? labelFormatter(String(label ?? '')) : String(label ?? '')}
            </p>
            <div className="grid gap-1">
                {rows.map((row) => (
                    <div key={row.key} className="flex items-center justify-between gap-4 text-xs">
                        <span className="flex min-w-0 items-center gap-1.5">
                            <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: row.color }} aria-hidden />
                            <span className="truncate">{row.name}</span>
                        </span>
                        <span className="shrink-0 font-medium tabular-nums">{format(row.value, row)}</span>
                    </div>
                ))}
                {showSum && rows.length > 1 ? (
                    <div className="border-border/70 mt-0.5 flex items-center justify-between gap-4 border-t pt-1 text-xs">
                        <span className="flex min-w-0 items-center gap-1.5">
                            <span
                                className="h-0 w-2 shrink-0 border-t-2 border-dashed"
                                style={{ borderColor: sumColor ?? 'currentColor' }}
                                aria-hidden
                            />
                            <span className="truncate font-medium">{sumLabel}</span>
                        </span>
                        <span className="shrink-0 font-semibold tabular-nums">{format(sum, { dataKey: 'total', name: sumLabel })}</span>
                    </div>
                ) : null}
            </div>
        </div>
    );
}
