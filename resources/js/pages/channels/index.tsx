import { FlashToast } from '@/components/flash-toast';
import { FilterBar, PageHeader, PageShell, PanelSection } from '@/components/layout/page-shell';
import { Badge } from '@/components/ui/badge';
import { Button } from '@/components/ui/button';
import { Checkbox } from '@/components/ui/checkbox';
import { Dialog, DialogClose, DialogContent, DialogDescription, DialogFooter, DialogTitle } from '@/components/ui/dialog';
import { Input } from '@/components/ui/input';
import { Label } from '@/components/ui/label';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select';
import AppLayout from '@/layouts/app-layout';
import type { BreadcrumbItem } from '@/types';
import {
    CT_INPUTS,
    MAX_CT_INPUTS,
    ctColor,
    ctInputLabel,
    formatCurrent,
    formatPower,
    formatRelativeTime,
    formatVoltage,
    type ChannelRow,
    type DeviceOption,
} from '@/types/energy';
import { Head, router, useForm, usePage } from '@inertiajs/react';
import { LoaderCircle, Pencil, Plus, Trash2 } from 'lucide-react';
import { FormEvent, useMemo, useState } from 'react';

const breadcrumbs: BreadcrumbItem[] = [{ title: 'Channels', href: '/channels' }];

type DeviceSummary = Pick<DeviceOption, 'id' | 'name' | 'device_uuid' | 'status' | 'status_label'>;

type Props = {
    device: DeviceSummary | null;
    devices: DeviceOption[];
    channels: ChannelRow[];
};

type ChannelFormData = {
    name: string;
    ct_input: string;
    enabled: boolean;
};

type CreateChannelFormData = ChannelFormData & {
    device_id: number;
};

const emptyForm = (): ChannelFormData => ({
    name: '',
    ct_input: '',
    enabled: true,
});

export default function ChannelsIndex({ device, devices, channels }: Props) {
    const { flash } = usePage().props as {
        flash?: { success?: string | null; error?: string | null };
    };
    const [editingId, setEditingId] = useState<number | null>(null);
    const [showCreate, setShowCreate] = useState(false);
    const [deleting, setDeleting] = useState<ChannelRow | null>(null);
    const [deletingBusy, setDeletingBusy] = useState(false);

    const createForm = useForm<CreateChannelFormData>({
        device_id: device?.id ?? 0,
        name: '',
        ct_input: '',
        enabled: true,
    });

    const editForm = useForm(emptyForm());

    const assignedCtInputs = useMemo(() => channels.map((channel) => channel.ct_input).filter((ct): ct is number => ct !== null), [channels]);

    // CT inputs already used by another channel on this device.
    const takenCtInputs = (exceptChannelId: number | null) =>
        new Set(
            channels.filter((channel) => channel.id !== exceptChannelId && channel.ct_input !== null).map((channel) => channel.ct_input as number),
        );

    const selectDevice = (uuid: string) => {
        router.get('/channels', { device: uuid }, { preserveState: true, replace: true });
    };

    const startCreate = () => {
        setEditingId(null);
        setShowCreate(true);
        createForm.setData({
            device_id: device?.id ?? 0,
            name: '',
            ct_input: '',
            enabled: true,
        });
        createForm.clearErrors();
    };

    const startEdit = (channel: ChannelRow) => {
        setShowCreate(false);
        setEditingId(channel.id);
        editForm.setData({
            name: channel.name,
            ct_input: channel.ct_input !== null ? String(channel.ct_input) : '',
            enabled: channel.enabled,
        });
        editForm.clearErrors();
    };

    const submitCreate = (event: FormEvent) => {
        event.preventDefault();
        createForm.transform((data) => ({
            device_id: data.device_id,
            name: data.name,
            ct_input: data.ct_input === '' ? null : Number(data.ct_input),
            enabled: data.enabled,
        }));
        createForm.post('/channels', {
            preserveScroll: true,
            onSuccess: () => {
                setShowCreate(false);
                createForm.reset();
            },
        });
    };

    const submitEdit = (event: FormEvent, channelId: number) => {
        event.preventDefault();
        editForm.transform((data) => ({
            name: data.name,
            ct_input: data.ct_input === '' ? null : Number(data.ct_input),
            enabled: data.enabled,
        }));
        editForm.patch(`/channels/${channelId}`, {
            preserveScroll: true,
            onSuccess: () => setEditingId(null),
        });
    };

    const deleteChannel = () => {
        if (!deleting) {
            return;
        }

        setDeletingBusy(true);
        router.delete(`/channels/${deleting.id}`, {
            preserveScroll: true,
            onFinish: () => setDeletingBusy(false),
            onSuccess: () => {
                if (editingId === deleting.id) {
                    setEditingId(null);
                }
                setDeleting(null);
            },
        });
    };

    return (
        <AppLayout breadcrumbs={breadcrumbs}>
            <Head title="Channels" />
            <PageShell>
                <FilterBar>
                    <div className="flex w-full flex-col gap-2 sm:flex-row sm:items-center sm:justify-between">
                        <div className="space-y-1">
                            <p className="text-muted-foreground text-xs font-medium tracking-wide uppercase">Device</p>
                            <Select value={device?.device_uuid || undefined} onValueChange={selectDevice} disabled={devices.length === 0}>
                                <SelectTrigger className="w-full sm:w-[280px]">
                                    <SelectValue placeholder="Select a device" />
                                </SelectTrigger>
                                <SelectContent>
                                    {devices.map((option) => (
                                        <SelectItem key={option.device_uuid} value={option.device_uuid}>
                                            {`${option.name ?? option.device_uuid} · ${option.status_label}`}
                                        </SelectItem>
                                    ))}
                                </SelectContent>
                            </Select>
                        </div>
                        {device ? <p className="text-muted-foreground font-mono text-xs sm:text-right">{device.device_uuid}</p> : null}
                    </div>
                </FilterBar>

                <PageHeader
                    title="Monitoring channels"
                    description="Map panel labels to physical CT inputs. The ESP fetches this mapping from device config."
                    badges={
                        device ? (
                            <Badge variant="outline" className="gap-1.5 font-normal">
                                <span className="bg-primary size-1.5 rounded-full" aria-hidden />
                                {assignedCtInputs.length} of {MAX_CT_INPUTS} CT inputs assigned
                            </Badge>
                        ) : null
                    }
                    actions={
                        <Button type="button" size="sm" onClick={startCreate} disabled={!device}>
                            <Plus className="size-3.5" />
                            Add channel
                        </Button>
                    }
                />

                {showCreate && device ? (
                    <PanelSection title="New channel">
                        <form onSubmit={submitCreate} className="grid gap-4 p-5 sm:grid-cols-2 lg:grid-cols-4">
                            <div className="space-y-2 sm:col-span-2 lg:col-span-1">
                                <Label htmlFor="create-name">Name</Label>
                                <Input
                                    id="create-name"
                                    value={createForm.data.name}
                                    onChange={(event) => createForm.setData('name', event.target.value)}
                                    placeholder="e.g. My room AC"
                                    autoFocus
                                />
                                {createForm.errors.name ? <p className="text-destructive text-sm">{createForm.errors.name}</p> : null}
                            </div>

                            <div className="space-y-2">
                                <Label htmlFor="create-ct-input">CT input</Label>
                                <CtInputSelect
                                    id="create-ct-input"
                                    value={createForm.data.ct_input}
                                    onChange={(value) => createForm.setData('ct_input', value)}
                                    taken={takenCtInputs(null)}
                                />
                                {createForm.errors.ct_input ? <p className="text-destructive text-sm">{createForm.errors.ct_input}</p> : null}
                            </div>

                            <div className="flex items-end gap-2 pb-2">
                                <Checkbox
                                    id="create-enabled"
                                    checked={createForm.data.enabled}
                                    onCheckedChange={(checked) => createForm.setData('enabled', checked === true)}
                                />
                                <Label htmlFor="create-enabled">Enabled</Label>
                            </div>

                            <div className="flex items-end gap-2">
                                <Button type="submit" size="sm" disabled={createForm.processing}>
                                    {createForm.processing ? <LoaderCircle className="size-3.5 animate-spin" /> : null}
                                    Create
                                </Button>
                                <Button type="button" size="sm" variant="ghost" onClick={() => setShowCreate(false)}>
                                    Cancel
                                </Button>
                            </div>
                        </form>
                    </PanelSection>
                ) : null}

                <PanelSection title="Channels" flush>
                    <div className="divide-border/70 divide-y">
                        {channels.length === 0 ? (
                            <p className="text-muted-foreground p-5 text-sm">
                                No channels yet. Add one and assign it to any CT input from CT 1 to CT {MAX_CT_INPUTS}.
                            </p>
                        ) : (
                            channels.map((channel) => {
                                const channelCtColor = ctColor(channel.ct_input);

                                return (
                                    <div
                                        key={channel.id}
                                        className="hover:bg-muted/20 flex flex-col gap-4 px-5 py-4 transition-colors lg:flex-row lg:items-center lg:justify-between"
                                    >
                                        <div className="min-w-0 space-y-2">
                                            {editingId === channel.id ? (
                                                <form
                                                    onSubmit={(event) => submitEdit(event, channel.id)}
                                                    className="grid max-w-xl gap-3 sm:grid-cols-2"
                                                >
                                                    <div className="space-y-2 sm:col-span-2">
                                                        <Label htmlFor={`edit-name-${channel.id}`}>Name</Label>
                                                        <Input
                                                            id={`edit-name-${channel.id}`}
                                                            value={editForm.data.name}
                                                            onChange={(event) => editForm.setData('name', event.target.value)}
                                                            autoFocus
                                                        />
                                                        {editForm.errors.name ? (
                                                            <p className="text-destructive text-sm">{editForm.errors.name}</p>
                                                        ) : null}
                                                    </div>

                                                    <div className="space-y-2">
                                                        <Label htmlFor={`edit-ct-input-${channel.id}`}>CT input</Label>
                                                        <CtInputSelect
                                                            id={`edit-ct-input-${channel.id}`}
                                                            value={editForm.data.ct_input}
                                                            onChange={(value) => editForm.setData('ct_input', value)}
                                                            taken={takenCtInputs(channel.id)}
                                                        />
                                                        {editForm.errors.ct_input ? (
                                                            <p className="text-destructive text-sm">{editForm.errors.ct_input}</p>
                                                        ) : null}
                                                    </div>

                                                    <div className="flex items-end gap-2 pb-2">
                                                        <Checkbox
                                                            id={`edit-enabled-${channel.id}`}
                                                            checked={editForm.data.enabled}
                                                            onCheckedChange={(checked) => editForm.setData('enabled', checked === true)}
                                                        />
                                                        <Label htmlFor={`edit-enabled-${channel.id}`}>Enabled</Label>
                                                    </div>

                                                    <div className="flex flex-wrap items-center gap-2 sm:col-span-2">
                                                        <Button type="submit" size="sm" disabled={editForm.processing}>
                                                            {editForm.processing ? <LoaderCircle className="size-3.5 animate-spin" /> : null}
                                                            Save
                                                        </Button>
                                                        <Button type="button" size="sm" variant="ghost" onClick={() => setEditingId(null)}>
                                                            Cancel
                                                        </Button>
                                                    </div>
                                                </form>
                                            ) : (
                                                <div className="flex flex-wrap items-center gap-2">
                                                    <span
                                                        className="ring-border/50 size-2.5 shrink-0 rounded-full ring-2"
                                                        style={{ backgroundColor: channel.color }}
                                                        aria-hidden
                                                    />
                                                    <h3 className="text-base font-semibold">{channel.name}</h3>
                                                    <Badge variant="outline" className="gap-1.5">
                                                        {channelCtColor ? (
                                                            <span
                                                                className="size-1.5 rounded-full"
                                                                style={{
                                                                    backgroundColor: channelCtColor,
                                                                }}
                                                                aria-hidden
                                                            />
                                                        ) : null}
                                                        {ctInputLabel(channel.ct_input)}
                                                    </Badge>
                                                    <Badge variant="outline">{channel.type_label}</Badge>
                                                    {!channel.enabled ? <Badge variant="secondary">Disabled</Badge> : null}
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        className="h-8 px-2"
                                                        onClick={() => startEdit(channel)}
                                                    >
                                                        <Pencil className="size-3.5" />
                                                        <span className="sr-only">Edit</span>
                                                    </Button>
                                                    <Button
                                                        type="button"
                                                        size="sm"
                                                        variant="ghost"
                                                        className="text-destructive hover:bg-destructive/10 hover:text-destructive h-8 px-2"
                                                        onClick={() => setDeleting(channel)}
                                                    >
                                                        <Trash2 className="size-3.5" />
                                                        <span className="sr-only">Delete</span>
                                                    </Button>
                                                </div>
                                            )}
                                            <p className="text-muted-foreground text-xs">
                                                CT ratio {channel.ct_ratio}:1 · cal {channel.calibration_factor} ·{' '}
                                                {formatRelativeTime(channel.live.recorded_at)}
                                            </p>
                                        </div>

                                        <div className="grid grid-cols-2 gap-3 sm:grid-cols-4">
                                            <LiveStat label="Power" value={formatPower(channel.live.power_w)} />
                                            <LiveStat label="Voltage" value={formatVoltage(channel.live.voltage_v)} />
                                            <LiveStat label="Current" value={formatCurrent(channel.live.current_a)} />
                                            <LiveStat
                                                label="PF"
                                                value={channel.live.power_factor !== null ? channel.live.power_factor.toFixed(2) : '—'}
                                            />
                                        </div>
                                    </div>
                                );
                            })
                        )}
                    </div>
                </PanelSection>
            </PageShell>

            <Dialog
                open={deleting !== null}
                onOpenChange={(open) => {
                    if (!open && !deletingBusy) {
                        setDeleting(null);
                    }
                }}
            >
                <DialogContent>
                    <DialogTitle>Delete channel?</DialogTitle>
                    <DialogDescription>
                        “{deleting?.name}” will be removed from this device. Measurements for it will also be removed. This cannot be undone.
                    </DialogDescription>
                    <DialogFooter>
                        <DialogClose asChild>
                            <Button type="button" variant="secondary" disabled={deletingBusy}>
                                Cancel
                            </Button>
                        </DialogClose>
                        <Button type="button" variant="destructive" disabled={deletingBusy} onClick={deleteChannel}>
                            {deletingBusy ? <LoaderCircle className="size-3.5 animate-spin" /> : <Trash2 className="size-3.5" />}
                            Delete channel
                        </Button>
                    </DialogFooter>
                </DialogContent>
            </Dialog>

            <FlashToast key={flash?.success ?? flash?.error ?? 'none'} />
        </AppLayout>
    );
}

function CtInputSelect({ id, value, onChange, taken }: { id: string; value: string; onChange: (value: string) => void; taken: Set<number> }) {
    return (
        <Select value={value || 'none'} onValueChange={(next) => onChange(next === 'none' ? '' : next)}>
            <SelectTrigger id={id}>
                <SelectValue placeholder="None" />
            </SelectTrigger>
            <SelectContent>
                <SelectItem value="none">None</SelectItem>
                {CT_INPUTS.map((ctInput) => (
                    <SelectItem key={ctInput} value={String(ctInput)} disabled={taken.has(ctInput)}>
                        <span className="flex items-center gap-2">
                            <span className="size-2 shrink-0 rounded-full" style={{ backgroundColor: ctColor(ctInput) ?? undefined }} aria-hidden />
                            <span>CT {ctInput}</span>
                            {taken.has(ctInput) ? <span className="text-muted-foreground text-xs">in use</span> : null}
                        </span>
                    </SelectItem>
                ))}
            </SelectContent>
        </Select>
    );
}

function LiveStat({ label, value }: { label: string; value: string }) {
    return (
        <div className="border-border/70 bg-muted/20 rounded-lg border px-3 py-2">
            <p className="text-muted-foreground text-[11px] font-medium tracking-wide uppercase">{label}</p>
            <p className="mt-0.5 text-sm font-semibold tabular-nums">{value}</p>
        </div>
    );
}
