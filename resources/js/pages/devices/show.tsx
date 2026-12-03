import { Head, router, usePage } from '@inertiajs/react';
import { Check, Copy, Eye, KeyRound, RefreshCw, Trash2 } from 'lucide-react';
import { useEffect, useState } from 'react';
import {
    PageHeader,
    PageShell,
    PanelSection,
} from '@/components/layout/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { formatRelativeTime } from '@/types/energy';
import { cn } from '@/lib/utils';

type DeviceDetail = {
    id: number;
    name: string | null;
    device_uuid: string;
    status: string;
    status_label: string;
    credentials_status: string;
    rotation_status: 'waiting' | 'updated';
    rotation_id: string | null;
    last_seen_at: string | null;
    token_rotated_at: string | null;
    token_delivered_at: string | null;
    claimed_at: string | null;
    previous_token_expires_at: string | null;
    measurement_interval_seconds: number;
    claim_code_masked: string;
    device_token_masked: string;
    site: {
        id: number;
        name: string;
        company: string | null;
    } | null;
};

type AuditRow = {
    id: number;
    action: string;
    user: string | null;
    ip_address: string | null;
    meta: Record<string, unknown> | null;
    created_at: string | null;
};

type RevealedSecret = {
    type: 'claim_code' | 'device_token';
    device_id: number;
    value: string;
    warning?: string;
} | null;

type Props = {
    device: DeviceDetail;
    audits: AuditRow[];
};

export default function DeviceShow({ device, audits }: Props) {
    const { flash } = usePage().props as {
        flash?: {
            success?: string | null;
            revealed_secret?: RevealedSecret;
        };
    };

    const [revealed, setRevealed] = useState<RevealedSecret>(null);
    const [copied, setCopied] = useState(false);

    useEffect(() => {
        if (flash?.revealed_secret) {
            setRevealed(flash.revealed_secret);
        }
    }, [flash?.revealed_secret]);

    const breadcrumbs: BreadcrumbItem[] = [
        { title: 'Devices', href: '/devices' },
        { title: device.name ?? device.device_uuid, href: `/devices/${device.id}` },
    ];

    const copyValue = async (value: string) => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            window.setTimeout(() => setCopied(false), 2000);
        } catch {
            // ignore
        }
    };

    const postAction = (path: string, confirmMessage?: string) => {
        if (confirmMessage && !confirm(confirmMessage)) {
            return;
        }

        router.post(path, {}, { preserveScroll: true });
    };

    const deleteAction = (path: string, confirmMessage: string) => {
        if (!confirm(confirmMessage)) {
            return;
        }

        router.delete(path, { preserveScroll: true });
    };

    const revealedClaim =
        revealed?.type === 'claim_code' && revealed.device_id === device.id
            ? revealed.value
            : null;
    const revealedToken =
        revealed?.type === 'device_token' && revealed.device_id === device.id
            ? revealed.value
            : null;

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title={device.name ?? 'Device'} />
            <PageShell>
                <PageHeader
                    title={device.name ?? 'Device'}
                    description={device.device_uuid}
                    badges={
                        <div className="flex flex-wrap gap-2">
                            <Badge variant="outline">{device.status_label}</Badge>
                            {device.rotation_status === 'waiting' ? (
                                <Badge
                                    variant="outline"
                                    className="border-sky-500/40 bg-sky-500/10 text-sky-700 dark:text-sky-300"
                                >
                                    Waiting for device to pick up new token
                                </Badge>
                            ) : (
                                <Badge
                                    variant="outline"
                                    className="border-emerald-500/40 bg-emerald-500/10 text-emerald-700 dark:text-emerald-300"
                                >
                                    Device updated
                                </Badge>
                            )}
                        </div>
                    }
                />

                {flash?.success ? (
                    <p className="text-sm text-emerald-700 dark:text-emerald-300">{flash.success}</p>
                ) : null}

                {revealed?.warning ? (
                    <div className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-900 dark:text-amber-100">
                        {revealed.warning}
                    </div>
                ) : null}

                <div className="grid gap-6 lg:grid-cols-2">
                    <PanelSection title="Claim code" description="Printed on the device sticker">
                        <div className="space-y-3 p-5">
                            <code className="block rounded-md border border-border/70 bg-muted/30 px-3 py-2 font-mono text-sm break-all">
                                {revealedClaim ?? device.claim_code_masked}
                            </code>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        postAction(`/devices/${device.id}/reveal-claim-code`)
                                    }
                                >
                                    <Eye className="size-3.5" />
                                    Reveal
                                </Button>
                                {revealedClaim ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => copyValue(revealedClaim)}
                                    >
                                        {copied ? (
                                            <Check className="size-3.5" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                        Copy
                                    </Button>
                                ) : null}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        postAction(
                                            `/devices/${device.id}/regenerate-claim-code`,
                                            'Regenerate claim code? The old sticker code will stop working and the device must activate again.',
                                        )
                                    }
                                >
                                    <RefreshCw className="size-3.5" />
                                    Regenerate claim code
                                </Button>
                            </div>
                        </div>
                    </PanelSection>

                    <PanelSection
                        title="Device token"
                        description="Used by the ESP for API auth — delivered during activation"
                    >
                        <div className="space-y-3 p-5">
                            <code className="block rounded-md border border-border/70 bg-muted/30 px-3 py-2 font-mono text-sm break-all">
                                {revealedToken ?? device.device_token_masked}
                            </code>
                            <div className="flex flex-wrap gap-2">
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        postAction(`/devices/${device.id}/reveal-token`)
                                    }
                                >
                                    <Eye className="size-3.5" />
                                    Reveal
                                </Button>
                                {revealedToken ? (
                                    <Button
                                        type="button"
                                        size="sm"
                                        variant="ghost"
                                        onClick={() => copyValue(revealedToken)}
                                    >
                                        {copied ? (
                                            <Check className="size-3.5" />
                                        ) : (
                                            <Copy className="size-3.5" />
                                        )}
                                        Copy
                                    </Button>
                                ) : null}
                                <Button
                                    type="button"
                                    size="sm"
                                    variant="outline"
                                    onClick={() =>
                                        postAction(
                                            `/devices/${device.id}/regenerate-token`,
                                            'Regenerate device token? The old token stays valid for 24 hours until the device picks up the new one via config.',
                                        )
                                    }
                                >
                                    <KeyRound className="size-3.5" />
                                    Regenerate token
                                </Button>
                            </div>
                            <p className="text-xs text-muted-foreground">
                                Last rotated{' '}
                                {device.token_rotated_at
                                    ? formatRelativeTime(device.token_rotated_at)
                                    : 'never'}
                                {device.previous_token_expires_at
                                    ? ` · grace until ${new Date(device.previous_token_expires_at).toLocaleString()}`
                                    : ''}
                            </p>
                        </div>
                    </PanelSection>
                </div>

                <PanelSection title="Status">
                    <div className="grid gap-3 p-5 sm:grid-cols-2 lg:grid-cols-4">
                        <Meta label="Pairing" value={device.status_label} />
                        <Meta
                            label="Last seen"
                            value={formatRelativeTime(device.last_seen_at)}
                        />
                        <Meta
                            label="Site"
                            value={
                                device.site
                                    ? `${device.site.name}${device.site.company ? ` · ${device.site.company}` : ''}`
                                    : '—'
                            }
                        />
                        <Meta
                            label="Report interval"
                            value={`${device.measurement_interval_seconds}s`}
                        />
                    </div>
                </PanelSection>

                <PanelSection
                    title="Delete data"
                    description="Removes all readings and energy history for this device. Channels, credentials, and device settings are not changed."
                >
                    <div className="p-5">
                        <Button
                            type="button"
                            variant="destructive"
                            size="sm"
                            onClick={() =>
                                deleteAction(
                                    `/devices/${device.id}/data`,
                                    'Delete all readings and history for this device? Channels and device settings will not be changed.',
                                )
                            }
                        >
                            <Trash2 className="size-3.5" />
                            Delete data
                        </Button>
                    </div>
                </PanelSection>

                <PanelSection
                    title="Release device"
                    description="Unlinks this meter from your company. The ESP will receive device_released and must re-activate after a new claim."
                >
                    <div className="p-5">
                        <Button
                            type="button"
                            variant="destructive"
                            size="sm"
                            onClick={() =>
                                postAction(
                                    `/devices/${device.id}/release`,
                                    'Release this device? It will leave your company and the current token will stop working for normal use.',
                                )
                            }
                        >
                            <Trash2 className="size-3.5" />
                            Release device
                        </Button>
                    </div>
                </PanelSection>

                <PanelSection title="Audit log" flush>
                    <div className="divide-y divide-border/70">
                        {audits.length === 0 ? (
                            <p className="p-5 text-sm text-muted-foreground">No events yet.</p>
                        ) : (
                            audits.map((audit) => (
                                <div key={audit.id} className="px-5 py-3 text-sm">
                                    <div className="flex flex-wrap items-center justify-between gap-2">
                                        <p className="font-medium">{audit.action}</p>
                                        <p className="text-xs text-muted-foreground">
                                            {audit.created_at
                                                ? new Date(audit.created_at).toLocaleString()
                                                : '—'}
                                        </p>
                                    </div>
                                    <p className="text-xs text-muted-foreground">
                                        {audit.user ?? 'System'}
                                        {audit.ip_address ? ` · ${audit.ip_address}` : ''}
                                    </p>
                                </div>
                            ))
                        )}
                    </div>
                </PanelSection>
            </PageShell>
        </AppLayout>
    );
}

function Meta({ label, value }: { label: string; value: string }) {
    return (
        <div className={cn('rounded-lg border border-border/70 bg-muted/20 px-3 py-2')}>
            <p className="text-[11px] font-medium tracking-wide text-muted-foreground uppercase">
                {label}
            </p>
            <p className="mt-0.5 text-sm font-medium">{value}</p>
        </div>
    );
}
