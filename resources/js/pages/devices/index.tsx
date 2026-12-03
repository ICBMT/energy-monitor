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
import { formatRelativeTime } from '@/types/energy';
import { Head, Link, useForm, usePage } from '@inertiajs/react';
import { ChevronRight, Plus } from 'lucide-react';
import { FormEvent, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Devices', href: '/devices' }];

type SiteOption = {
    id: number;
    name: string;
    company: string | null;
};

type DeviceRow = {
    id: number;
    name: string | null;
    device_uuid: string;
    status: string;
    status_label: string;
    rotation_status: 'waiting' | 'ok';
    last_seen_at: string | null;
    site: {
        id: number;
        name: string;
        company: string | null;
    } | null;
};

type Props = {
    devices: DeviceRow[];
    sites: SiteOption[];
};

export default function DevicesIndex({ devices, sites }: Props) {
    const { flash } = usePage().props as {
        flash?: { success?: string | null; error?: string | null };
    };
    const [showClaim, setShowClaim] = useState(false);
    const form = useForm({
        claim_code: '',
        name: '',
        site_id: sites[0] ? String(sites[0].id) : '',
    });

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => ({
            claim_code: data.claim_code,
            name: data.name,
            site_id: Number(data.site_id),
        }));
        form.post('/devices/claim', {
            preserveScroll: true,
            onSuccess: () => {
                setShowClaim(false);
                form.reset();
                if (sites[0]) {
                    form.setData('site_id', String(sites[0].id));
                }
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Devices" />
            <PageShell>
                <PageHeader
                    title="Devices"
                    description="Claim a meter with the code on the box sticker. The ESP fetches its API token during activation — you never type a device token."
                    actions={
                        <Button type="button" size="sm" onClick={() => setShowClaim(true)} disabled={sites.length === 0}>
                            <Plus className="size-3.5" />
                            Add device
                        </Button>
                    }
                />

                {showClaim ? (
                    <PanelSection title="Claim device">
                        <form onSubmit={submit} className="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-3">
                            <div className="space-y-2">
                                <Label htmlFor="claim-code">Claim code</Label>
                                <Input
                                    id="claim-code"
                                    value={form.data.claim_code}
                                    onChange={(event) => form.setData('claim_code', event.target.value.toUpperCase())}
                                    placeholder="e.g. K7F29QABCD"
                                    autoFocus
                                    className="font-mono uppercase"
                                />
                                {form.errors.claim_code ? <p className="text-destructive text-sm">{form.errors.claim_code}</p> : null}
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="device-name">Device name</Label>
                                <Input
                                    id="device-name"
                                    value={form.data.name}
                                    onChange={(event) => form.setData('name', event.target.value)}
                                    placeholder="e.g. Workshop meter"
                                />
                                {form.errors.name ? <p className="text-destructive text-sm">{form.errors.name}</p> : null}
                            </div>

                            <div className="space-y-2">
                                <Label>Site</Label>
                                <Select value={form.data.site_id || undefined} onValueChange={(value) => form.setData('site_id', value)}>
                                    <SelectTrigger>
                                        <SelectValue placeholder="Select a site" />
                                    </SelectTrigger>
                                    <SelectContent>
                                        {sites.map((site) => (
                                            <SelectItem key={site.id} value={String(site.id)}>
                                                {site.company ? `${site.name} · ${site.company}` : site.name}
                                            </SelectItem>
                                        ))}
                                    </SelectContent>
                                </Select>
                                {form.errors.site_id ? <p className="text-destructive text-sm">{form.errors.site_id}</p> : null}
                            </div>

                            <div className="flex items-end gap-2 sm:col-span-2 lg:col-span-3">
                                <Button type="submit" size="sm" disabled={form.processing}>
                                    Claim device
                                </Button>
                                <Button type="button" size="sm" variant="ghost" onClick={() => setShowClaim(false)}>
                                    Cancel
                                </Button>
                            </div>
                        </form>
                    </PanelSection>
                ) : null}

                <PanelSection title="Claimed devices" flush>
                    <div className="divide-border/70 divide-y">
                        {devices.length === 0 ? (
                            <p className="text-muted-foreground p-5 text-sm">
                                No claimed devices yet. Enter the claim code from the device sticker to add one.
                            </p>
                        ) : (
                            devices.map((device) => (
                                <Link
                                    key={device.id}
                                    href={`/devices/${device.id}`}
                                    className="group hover:bg-muted/25 flex flex-col gap-2 px-5 py-4 transition-colors sm:flex-row sm:items-center sm:justify-between"
                                >
                                    <div className="min-w-0 space-y-1">
                                        <div className="flex flex-wrap items-center gap-2">
                                            <h3 className="text-base font-semibold">{device.name ?? 'Unnamed device'}</h3>
                                            <StatusBadge status={device.status} label={device.status_label} />
                                            {device.rotation_status === 'waiting' ? (
                                                <Badge variant="outline" className="border-sky-500/40 bg-sky-500/10 text-sky-700 dark:text-sky-300">
                                                    Waiting for device to pick up new token
                                                </Badge>
                                            ) : null}
                                        </div>
                                        <p className="text-muted-foreground font-mono text-xs break-all">{device.device_uuid}</p>
                                        <p className="text-muted-foreground text-xs">
                                            {device.site ? `${device.site.name}${device.site.company ? ` · ${device.site.company}` : ''}` : 'No site'}{' '}
                                            · Last seen {formatRelativeTime(device.last_seen_at)}
                                        </p>
                                    </div>
                                    <ChevronRight
                                        className="text-muted-foreground/60 group-hover:text-foreground hidden size-4 shrink-0 transition-transform group-hover:translate-x-0.5 sm:block"
                                        aria-hidden
                                    />
                                </Link>
                            ))
                        )}
                    </div>
                </PanelSection>
            </PageShell>

            <FlashToast key={flash?.success ?? flash?.error ?? 'none'} />
        </AppLayout>
    );
}

function StatusBadge({ status, label }: { status: string; label: string }) {
    const online = status === 'active';
    const pending = status === 'pending';

    return (
        <Badge
            variant="outline"
            className={cn(
                'gap-1.5',
                online && 'border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300',
                pending && 'border-sky-500/40 bg-sky-500/10 text-sky-700 dark:text-sky-300',
                !online && !pending && 'border-amber-500/40 bg-amber-500/10 text-amber-700 dark:text-amber-300',
            )}
        >
            <span
                className={cn('size-1.5 rounded-full', online && 'bg-emerald-500', pending && 'bg-sky-500', !online && !pending && 'bg-amber-500')}
            />
            {label}
        </Badge>
    );
}
