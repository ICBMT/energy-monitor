import { Head, router, useForm, usePage } from '@inertiajs/react';
import { Check, Copy, Download, Eye, Plus, RefreshCw } from 'lucide-react';
import { FormEvent, useEffect, useState } from 'react';
import {
    PageHeader,
    PageShell,
    PanelSection,
} from '@/components/layout/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import { formatRelativeTime } from '@/types/energy';
import { cn } from '@/lib/utils';

const breadcrumbs: BreadcrumbItem[] = [
    { title: 'Devices', href: '/devices' },
    { title: 'Provision', href: '/devices/provision' },
];

type DeviceRow = {
    id: number;
    device_uuid: string;
    status: string;
    status_label: string;
    claim_code_masked: string;
    created_at: string | null;
};

type RevealedSecret = {
    type: 'claim_code' | 'device_token';
    device_id: number;
    value: string;
    warning?: string;
} | null;

type StickerCsv = {
    filename: string;
    content: string;
} | null;

type ProvisionMode = 'single' | 'count' | 'uuids';

type Props = {
    devices: DeviceRow[];
};

function downloadCsv(filename: string, content: string) {
    const blob = new Blob([content], { type: 'text/csv;charset=utf-8' });
    const url = URL.createObjectURL(blob);
    const anchor = document.createElement('a');
    anchor.href = url;
    anchor.download = filename;
    anchor.click();
    URL.revokeObjectURL(url);
}

export default function DevicesProvision({ devices }: Props) {
    const { flash } = usePage().props as {
        flash?: {
            success?: string | null;
            revealed_secret?: RevealedSecret;
            sticker_csv?: StickerCsv;
        };
    };

    const form = useForm({
        mode: 'single' as ProvisionMode,
        device_uuid: '',
        count: '10',
        prefix: '',
        device_uuids: '',
    });

    const [revealed, setRevealed] = useState<RevealedSecret>(null);
    const [stickerCsv, setStickerCsv] = useState<StickerCsv>(null);
    const [copied, setCopied] = useState(false);
    const [copiedFor, setCopiedFor] = useState<number | null>(null);

    useEffect(() => {
        if (flash?.revealed_secret) {
            setRevealed(flash.revealed_secret);
        }
    }, [flash?.revealed_secret]);

    useEffect(() => {
        if (flash?.sticker_csv) {
            setStickerCsv(flash.sticker_csv);
            downloadCsv(flash.sticker_csv.filename, flash.sticker_csv.content);
        }
    }, [flash?.sticker_csv]);

    const submit = (event: FormEvent) => {
        event.preventDefault();
        form.transform((data) => {
            if (data.mode === 'single') {
                return { mode: 'single', device_uuid: data.device_uuid };
            }
            if (data.mode === 'count') {
                return {
                    mode: 'count',
                    count: Number(data.count),
                    prefix: data.prefix || null,
                };
            }
            return { mode: 'uuids', device_uuids: data.device_uuids };
        });
        form.post('/devices/provision', {
            preserveScroll: true,
            onSuccess: () => {
                if (form.data.mode === 'single') {
                    form.reset('device_uuid');
                }
            },
        });
    };

    const copyValue = async (value: string, deviceId?: number) => {
        try {
            await navigator.clipboard.writeText(value);
            setCopied(true);
            setCopiedFor(deviceId ?? null);
            window.setTimeout(() => {
                setCopied(false);
                setCopiedFor(null);
            }, 2000);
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

    const revealedClaimFor = (deviceId: number) =>
        revealed?.type === 'claim_code' && revealed.device_id === deviceId
            ? revealed.value
            : null;

    const setMode = (mode: ProvisionMode) => form.setData('mode', mode);

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Provision devices" />
            <PageShell>
                <PageHeader
                    title="Provision devices"
                    description="Create unclaimed inventory. Customers claim with the sticker code; the ESP activates with device UUID only."
                />

                {flash?.success ? (
                    <p className="text-sm text-emerald-700 dark:text-emerald-300">{flash.success}</p>
                ) : null}

                {revealed?.warning ? (
                    <div className="rounded-xl border border-amber-500/40 bg-amber-500/10 px-4 py-3 text-sm text-amber-900 dark:text-amber-100">
                        {revealed.warning}
                    </div>
                ) : null}

                {stickerCsv ? (
                    <div className="flex flex-wrap items-center gap-3 rounded-xl border border-border/70 bg-muted/20 px-4 py-3 text-sm">
                        <span>Sticker CSV ready ({stickerCsv.filename}).</span>
                        <Button
                            type="button"
                            size="sm"
                            variant="outline"
                            onClick={() => downloadCsv(stickerCsv.filename, stickerCsv.content)}
                        >
                            <Download className="size-3.5" />
                            Download CSV again
                        </Button>
                    </div>
                ) : null}

                <PanelSection
                    title="New device(s)"
                    description="Single UUID, generate a batch, or paste a list — bulk modes download a CSV (uuid, claim code, QR payload)"
                >
                    <form onSubmit={submit} className="space-y-4 p-5">
                        <div className="flex flex-wrap gap-2">
                            {(
                                [
                                    ['single', 'Single UUID'],
                                    ['count', 'Create N'],
                                    ['uuids', 'Paste UUIDs'],
                                ] as const
                            ).map(([mode, label]) => (
                                <Button
                                    key={mode}
                                    type="button"
                                    size="sm"
                                    variant={form.data.mode === mode ? 'default' : 'outline'}
                                    onClick={() => setMode(mode)}
                                >
                                    {label}
                                </Button>
                            ))}
                        </div>

                        {form.data.mode === 'single' ? (
                            <div className="space-y-2">
                                <Label htmlFor="device_uuid">Device UUID</Label>
                                <Input
                                    id="device_uuid"
                                    value={form.data.device_uuid}
                                    onChange={(event) =>
                                        form.setData('device_uuid', event.target.value)
                                    }
                                    placeholder="esp32-a4cb8fd9a204"
                                    autoComplete="off"
                                    className="font-mono"
                                />
                                {form.errors.device_uuid ? (
                                    <p className="text-sm text-destructive">{form.errors.device_uuid}</p>
                                ) : null}
                            </div>
                        ) : null}

                        {form.data.mode === 'count' ? (
                            <div className="grid gap-4 sm:grid-cols-2">
                                <div className="space-y-2">
                                    <Label htmlFor="count">How many</Label>
                                    <Input
                                        id="count"
                                        type="number"
                                        min={1}
                                        max={200}
                                        value={form.data.count}
                                        onChange={(event) =>
                                            form.setData('count', event.target.value)
                                        }
                                    />
                                    {form.errors.count ? (
                                        <p className="text-sm text-destructive">{form.errors.count}</p>
                                    ) : null}
                                </div>
                                <div className="space-y-2">
                                    <Label htmlFor="prefix">UUID prefix (optional)</Label>
                                    <Input
                                        id="prefix"
                                        value={form.data.prefix}
                                        onChange={(event) =>
                                            form.setData('prefix', event.target.value)
                                        }
                                        placeholder="esp32"
                                        autoComplete="off"
                                        className="font-mono"
                                    />
                                    {form.errors.prefix ? (
                                        <p className="text-sm text-destructive">{form.errors.prefix}</p>
                                    ) : null}
                                </div>
                            </div>
                        ) : null}

                        {form.data.mode === 'uuids' ? (
                            <div className="space-y-2">
                                <Label htmlFor="device_uuids">Device UUIDs</Label>
                                <textarea
                                    id="device_uuids"
                                    value={form.data.device_uuids}
                                    onChange={(event) =>
                                        form.setData('device_uuids', event.target.value)
                                    }
                                    placeholder={'esp32-board-001\nesp32-board-002\nesp32-board-003'}
                                    rows={8}
                                    className={cn(
                                        'border-input placeholder:text-muted-foreground focus-visible:border-ring focus-visible:ring-ring/50',
                                        'flex w-full rounded-md border bg-transparent px-3 py-2 font-mono text-sm shadow-xs',
                                        'outline-none focus-visible:ring-[3px] disabled:cursor-not-allowed disabled:opacity-50',
                                    )}
                                />
                                {form.errors.device_uuids ? (
                                    <p className="text-sm text-destructive">{form.errors.device_uuids}</p>
                                ) : null}
                                {form.errors.mode ? (
                                    <p className="text-sm text-destructive">{form.errors.mode}</p>
                                ) : null}
                            </div>
                        ) : null}

                        <Button type="submit" size="sm" disabled={form.processing}>
                            {form.data.mode === 'single' ? (
                                <>
                                    <Plus className="size-3.5" />
                                    Provision device
                                </>
                            ) : (
                                <>
                                    <Download className="size-3.5" />
                                    Provision &amp; download CSV
                                </>
                            )}
                        </Button>
                    </form>
                </PanelSection>

                {revealedClaimFor(revealed?.device_id ?? -1) ? (
                    <PanelSection
                        title="Claim code"
                        description="Copy this now — it is only shown in this flash until you reveal again"
                    >
                        <div className="flex flex-wrap items-center gap-3 p-5">
                            <code className="rounded-md border border-border/70 bg-muted/30 px-3 py-2 font-mono text-sm break-all">
                                {revealed!.value}
                            </code>
                            <Button
                                type="button"
                                size="sm"
                                variant="outline"
                                onClick={() => copyValue(revealed!.value, revealed!.device_id)}
                            >
                                {copied && copiedFor === revealed!.device_id ? (
                                    <Check className="size-3.5" />
                                ) : (
                                    <Copy className="size-3.5" />
                                )}
                                Copy
                            </Button>
                        </div>
                    </PanelSection>
                ) : null}

                <PanelSection
                    title="Unclaimed inventory"
                    description="Devices waiting to be claimed by a company"
                >
                    <div className="overflow-x-auto">
                        <table className="w-full min-w-[640px] text-left text-sm">
                            <thead className="border-b border-border/70 bg-muted/30 text-xs uppercase tracking-wide text-muted-foreground">
                                <tr>
                                    <th className="px-4 py-3 font-medium">UUID</th>
                                    <th className="px-4 py-3 font-medium">Claim code</th>
                                    <th className="px-4 py-3 font-medium">Created</th>
                                    <th className="px-4 py-3 font-medium">Status</th>
                                    <th className="px-4 py-3 font-medium">Actions</th>
                                </tr>
                            </thead>
                            <tbody>
                                {devices.length === 0 ? (
                                    <tr>
                                        <td
                                            colSpan={5}
                                            className="px-4 py-8 text-center text-muted-foreground"
                                        >
                                            No unclaimed devices yet.
                                        </td>
                                    </tr>
                                ) : (
                                    devices.map((device) => {
                                        const claim =
                                            revealedClaimFor(device.id) ?? device.claim_code_masked;

                                        return (
                                            <tr
                                                key={device.id}
                                                className="border-b border-border/50 last:border-0"
                                            >
                                                <td className="px-4 py-3 font-mono text-xs">
                                                    {device.device_uuid}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <code
                                                        className={cn(
                                                            'rounded px-1.5 py-0.5 font-mono text-xs',
                                                            revealedClaimFor(device.id)
                                                                ? 'bg-emerald-500/10 text-emerald-800 dark:text-emerald-200'
                                                                : 'bg-muted/40',
                                                        )}
                                                    >
                                                        {claim}
                                                    </code>
                                                </td>
                                                <td className="px-4 py-3 text-muted-foreground">
                                                    {formatRelativeTime(device.created_at)}
                                                </td>
                                                <td className="px-4 py-3">
                                                    <Badge variant="outline">{device.status_label}</Badge>
                                                </td>
                                                <td className="px-4 py-3">
                                                    <div className="flex flex-wrap gap-2">
                                                        <Button
                                                            type="button"
                                                            size="sm"
                                                            variant="outline"
                                                            onClick={() =>
                                                                postAction(
                                                                    `/devices/${device.id}/reveal-claim-code`,
                                                                )
                                                            }
                                                        >
                                                            <Eye className="size-3.5" />
                                                            Show claim code
                                                        </Button>
                                                        {revealedClaimFor(device.id) ? (
                                                            <Button
                                                                type="button"
                                                                size="sm"
                                                                variant="ghost"
                                                                onClick={() =>
                                                                    copyValue(
                                                                        revealedClaimFor(device.id)!,
                                                                        device.id,
                                                                    )
                                                                }
                                                            >
                                                                {copied && copiedFor === device.id ? (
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
                                                                    'Regenerate claim code? The previous code will stop working.',
                                                                )
                                                            }
                                                        >
                                                            <RefreshCw className="size-3.5" />
                                                            Regenerate claim code
                                                        </Button>
                                                    </div>
                                                </td>
                                            </tr>
                                        );
                                    })
                                )}
                            </tbody>
                        </table>
                    </div>
                </PanelSection>
            </PageShell>
        </AppLayout>
    );
}
