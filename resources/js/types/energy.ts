export type SeriesPoint = {
    t: string;
    v: number | null;
};

export type MetricsPoint = {
    t: string;
    power: number | null;
    voltage: number | null;
    current: number | null;
    energy: number | null;
};

export type DeviceOption = {
    id: number;
    name: string;
    device_uuid: string;
    status: 'online' | 'offline';
    status_label: string;
};

export type DeviceSummary = {
    id: number;
    name: string;
    device_uuid: string;
    status: 'online' | 'offline';
    status_label: string;
    firmware_version: string | null;
    last_seen_at: string | null;
    wifi_rssi: number | null;
    measurement_interval_seconds: number;
    offline_after_seconds: number;
    site: {
        id: number;
        name: string;
        timezone: string;
        company: {
            id: number;
            name: string;
        } | null;
    } | null;
} | null;

export type ChannelSeriesMeta = {
    id: number | null;
    name: string;
    key: string;
    color: string;
};

export type MultiSeriesPoint = {
    t: string;
    [key: string]: string | number | null;
};

export type MultiSeriesChart = {
    series: ChannelSeriesMeta[];
    points: MultiSeriesPoint[];
    include_total: boolean;
};

export type EnergyBarChart = MultiSeriesChart & {
    mode: 'hourly' | 'daily';
};

export type ChannelCard = {
    id: number;
    name: string;
    ct_input: number | null;
    color: string;
    power_w: number | null;
    current_a: number | null;
    today_energy_kwh: number;
    percent_of_total: number | null;
    status: 'online' | 'offline';
    status_label: string;
    recorded_at: string | null;
};

export type DashboardTotals = {
    power_w: number | null;
    today_energy_kwh: number;
    peak_power_today_w: number | null;
    voltage_v: number | null;
    include_total: boolean;
} | null;

export type DashboardPage = {
    device: DeviceSummary;
    devices: DeviceOption[];
    channel_cards: ChannelCard[];
    totals: DashboardTotals;
    power_chart: MultiSeriesChart;
};

export type HistoryChannelOption = {
    id: number;
    name: string;
    ct_input: number | null;
    color: string;
};

export type HistoryPage = {
    device: DeviceSummary;
    channels: HistoryChannelOption[];
    channel_id: number | null;
    range: string;
    from: string;
    to: string;
    series: {
        power: MultiSeriesChart;
        energy: EnergyBarChart;
        voltage: MultiSeriesChart;
        current: MultiSeriesChart;
    };
};

export type ChannelRow = {
    id: number;
    name: string;
    ct_input: number | null;
    color: string;
    type: string;
    type_label: string;
    ct_ratio: number;
    calibration_factor: number;
    enabled: boolean;
    live: {
        power_w: number | null;
        voltage_v: number | null;
        current_a: number | null;
        power_factor: number | null;
        recorded_at: string | null;
    };
};

/**
 * Maximum number of physical CT inputs a device can expose.
 * Mirrors App\Models\MonitoringChannel::MAX_CT_INPUTS.
 */
export const MAX_CT_INPUTS = 9;

export const CT_INPUTS: number[] = Array.from({ length: MAX_CT_INPUTS }, (_, index) => index + 1);

/**
 * One color per physical CT input (index 0 = CT 1). Mirrors
 * App\Services\Dashboards\BuildsEnergyDashboard::CHANNEL_COLORS so the Channels
 * page can preview a CT color before the channel exists.
 */
export const CT_COLORS: string[] = [
    '#0ea5e9', // CT 1 - sky
    '#10b981', // CT 2 - emerald
    '#f59e0b', // CT 3 - amber
    '#8b5cf6', // CT 4 - violet
    '#ef4444', // CT 5 - red
    '#14b8a6', // CT 6 - teal
    '#ec4899', // CT 7 - pink
    '#6366f1', // CT 8 - indigo
    '#f97316', // CT 9 - orange
];

export const TOTAL_COLOR = '#64748b';

export function ctColor(ctInput: number | null | undefined): string | null {
    if (ctInput === null || ctInput === undefined) {
        return null;
    }

    return CT_COLORS[(Math.max(1, ctInput) - 1) % CT_COLORS.length];
}

export function ctInputLabel(ctInput: number | null | undefined): string {
    if (ctInput === null || ctInput === undefined) {
        return 'No CT';
    }

    return `CT ${ctInput}`;
}

export function formatPower(watts: number | null | undefined): string {
    if (watts === null || watts === undefined) {
        return '—';
    }

    if (watts >= 1000) {
        return `${(watts / 1000).toFixed(2)} kW`;
    }

    return `${watts.toFixed(0)} W`;
}

export function formatEnergy(kwh: number | null | undefined): string {
    if (kwh === null || kwh === undefined) {
        return '—';
    }

    if (Math.abs(kwh) < 0.01) {
        return `${kwh.toFixed(4)} kWh`;
    }

    return `${kwh.toFixed(3)} kWh`;
}

export function formatVoltage(volts: number | null | undefined): string {
    if (volts === null || volts === undefined) {
        return '—';
    }

    return `${volts.toFixed(1)} V`;
}

export function formatCurrent(amps: number | null | undefined): string {
    if (amps === null || amps === undefined) {
        return '—';
    }

    return `${amps.toFixed(2)} A`;
}

export function formatRssi(rssi: number | null | undefined): string {
    if (rssi === null || rssi === undefined) {
        return '—';
    }

    return `${rssi} dBm`;
}

export function formatRelativeTime(iso: string | null | undefined): string {
    if (!iso) {
        return 'Never';
    }

    const date = new Date(iso);
    const diffMs = Date.now() - date.getTime();
    const minutes = Math.floor(diffMs / 60000);

    if (minutes < 1) {
        return 'Just now';
    }

    if (minutes < 60) {
        return `${minutes}m ago`;
    }

    const hours = Math.floor(minutes / 60);

    if (hours < 24) {
        return `${hours}h ago`;
    }

    return date.toLocaleString();
}
