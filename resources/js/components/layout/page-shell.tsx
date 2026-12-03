import { cn } from '@/lib/utils';
import { Link } from '@inertiajs/react';
import type { CSSProperties, ReactNode } from 'react';

export function PageShell({ children, className }: { children: ReactNode; className?: string }) {
    return (
        <div className={cn('mx-auto flex w-full min-w-0 flex-1 flex-col gap-6 px-5 py-4 sm:px-6 md:px-8 md:py-6 lg:px-10', className)}>
            {children}
        </div>
    );
}

export function PageHeader({
    title,
    description,
    actions,
    badges,
    compact = false,
}: {
    title: string;
    description?: string;
    actions?: ReactNode;
    badges?: ReactNode;
    compact?: boolean;
}) {
    return (
        <div className="flex flex-col gap-4 sm:flex-row sm:items-start sm:justify-between">
            <div className={compact ? 'space-y-1' : 'space-y-2'}>
                <h1
                    className={
                        compact
                            ? 'text-foreground text-base font-semibold'
                            : 'text-foreground font-serif text-2xl font-semibold tracking-tight text-balance md:text-[1.75rem]'
                    }
                >
                    {title}
                </h1>
                {description && <p className="text-muted-foreground max-w-2xl text-sm leading-relaxed">{description}</p>}
                {badges ? <div className="flex flex-wrap gap-2 pt-1">{badges}</div> : null}
            </div>
            {actions ? <div className="flex shrink-0 flex-wrap gap-2">{actions}</div> : null}
        </div>
    );
}

export function MetricGrid({ children, columns = 4, className }: { children: ReactNode; columns?: 3 | 4 | 5 | 6; className?: string }) {
    return (
        <div
            className={cn(
                'grid gap-3',
                columns === 3 && 'sm:grid-cols-3',
                columns === 4 && 'sm:grid-cols-2 xl:grid-cols-4',
                columns === 5 && 'sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-5',
                columns === 6 && 'grid-cols-2 sm:grid-cols-3 xl:grid-cols-6',
                className,
            )}
        >
            {children}
        </div>
    );
}

export function MetricTile({
    label,
    value,
    hint,
    href,
    icon,
    className,
    valueClassName,
    style,
}: {
    label: string;
    value: string | number;
    hint?: string;
    href?: string;
    icon?: ReactNode;
    className?: string;
    valueClassName?: string;
    style?: CSSProperties;
}) {
    const body = (
        <div
            style={style}
            className={cn(
                'group border-border/80 bg-card relative overflow-hidden rounded-xl border px-4 py-3.5 shadow-xs transition-[border-color,box-shadow,background-color]',
                'hover:border-border hover:shadow-sm',
                href && 'hover:bg-muted/30 cursor-pointer',
                className,
            )}
        >
            <div className="flex items-start justify-between gap-3">
                <p className="text-muted-foreground text-xs font-medium">{label}</p>
                {icon ? (
                    <span className="bg-primary/10 text-primary group-hover:bg-primary/15 flex size-7 shrink-0 items-center justify-center rounded-lg transition-colors [&_svg]:size-3.5">
                        {icon}
                    </span>
                ) : null}
            </div>
            <p className={cn('mt-1 text-2xl font-semibold tracking-tight', valueClassName)}>{value}</p>
            {hint ? <p className="text-muted-foreground mt-1 text-xs leading-relaxed">{hint}</p> : null}
        </div>
    );

    if (href) {
        return (
            <Link href={href} className="block">
                {body}
            </Link>
        );
    }

    return body;
}

export function PanelSection({
    title,
    description,
    actions,
    children,
    className,
    flush = false,
}: {
    title: string;
    description?: string;
    actions?: ReactNode;
    children: ReactNode;
    className?: string;
    flush?: boolean;
}) {
    return (
        <section className={cn('border-border/80 bg-card overflow-hidden rounded-xl border shadow-xs', className)}>
            <div className="border-border/70 bg-muted/25 flex flex-col gap-3 border-b px-5 py-4 sm:flex-row sm:items-start sm:justify-between">
                <div>
                    <h2 className="text-base font-semibold tracking-tight">{title}</h2>
                    {description ? <p className="text-muted-foreground mt-1 text-sm">{description}</p> : null}
                </div>
                {actions ? <div className="flex flex-wrap gap-2">{actions}</div> : null}
            </div>
            <div className={cn(flush ? 'p-0' : 'p-5')}>{children}</div>
        </section>
    );
}

export function FilterBar({ children, className }: { children: ReactNode; className?: string }) {
    return (
        <div className={cn('border-border/80 bg-card rounded-xl border p-4 shadow-xs', className)}>
            <div className="flex flex-wrap gap-2">{children}</div>
        </div>
    );
}
