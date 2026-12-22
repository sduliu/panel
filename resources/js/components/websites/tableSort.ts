/**
 * Pure, i18n-free sorting helpers for the Website directory and Tailscale tables.
 * Kept separate from Vue files so the sort rules can be verified directly with node --test.
 */

export type SortDir = 'asc' | 'desc';

export type SortState<K extends string> = {
    key: K;
    dir: SortDir;
};

export type WebsiteSortKey = 'name' | 'machine' | 'url' | 'source' | 'status';

export type TailscaleDeviceSortKey =
    | 'name'
    | 'address'
    | 'version'
    | 'lastSeen';

export type TailscaleCheckSortKey =
    | 'name'
    | 'target'
    | 'status'
    | 'response'
    | 'checked';

export function nextSortState<K extends string>(
    current: SortState<K> | null,
    key: K,
    naturalDir: (column: K) => SortDir,
): SortState<K> {
    if (current?.key === key) {
        return { key, dir: current.dir === 'asc' ? 'desc' : 'asc' };
    }

    return { key, dir: naturalDir(key) };
}

export function compareSortValues(
    a: number | string | null,
    b: number | string | null,
    dir: SortDir,
): number {
    if (a === null && b === null) return 0;
    if (a === null) return 1;
    if (b === null) return -1;

    const order =
        typeof a === 'number' && typeof b === 'number'
            ? a - b
            : String(a).localeCompare(String(b), undefined, {
                  numeric: true,
                  sensitivity: 'base',
              });

    return dir === 'asc' ? order : -order;
}

export function sortItems<T>(
    items: T[],
    value: (item: T) => number | string | null,
    tieBreak: (item: T) => string,
    dir: SortDir,
): T[] {
    return [...items].sort((a, b) => {
        const order = compareSortValues(value(a), value(b), dir);
        if (order !== 0) return order;

        return tieBreak(a).localeCompare(tieBreak(b), undefined, {
            numeric: true,
            sensitivity: 'base',
        });
    });
}

/**
 * Monitor urgency order: down -> checking/pending -> up -> paused.
 * Unmonitored rows return null so they always sort last regardless of direction.
 */
export function monitorStatusRank(
    status: string | null | undefined,
): number | null {
    switch (status) {
        case 'down':
            return 0;
        case 'pending':
            return 1;
        case 'up':
            return 2;
        case 'paused':
            return 3;
        default:
            return null;
    }
}

export function websiteNaturalDir(_key: WebsiteSortKey): SortDir {
    return 'asc';
}

export function tailscaleDeviceNaturalDir(
    key: TailscaleDeviceSortKey,
): SortDir {
    return key === 'version' || key === 'lastSeen' ? 'desc' : 'asc';
}

export function tailscaleCheckNaturalDir(key: TailscaleCheckSortKey): SortDir {
    return key === 'response' || key === 'checked' ? 'desc' : 'asc';
}

export type SortableWebsiteGroup = {
    row: {
        name: string;
        machineName: string;
        url: string;
        source: 'discovered' | 'manual';
        via?: 'docker' | 'cloudflare' | 'tailscale';
    };
    group: Array<{
        monitor: { status: string } | null;
    }>;
};

export function websiteGroupSortValue(
    item: SortableWebsiteGroup,
    key: WebsiteSortKey,
): number | string | null {
    switch (key) {
        case 'name':
            return item.row.name.toLocaleLowerCase();
        case 'machine':
            return item.row.machineName.toLocaleLowerCase();
        case 'url':
            return item.row.url.toLocaleLowerCase();
        case 'source':
            return (item.row.via ?? item.row.source).toLocaleLowerCase();
        case 'status': {
            const ranks = item.group
                .map((member) => monitorStatusRank(member.monitor?.status))
                .filter((rank): rank is number => rank !== null);

            return ranks.length ? Math.min(...ranks) : null;
        }
    }
}

export type SortableTailscaleDevice = {
    name: string;
    ips: string[];
    dns: string | null;
    version: string | null;
    online: boolean;
    lastSeen: string | null;
};

export function tailscaleDeviceSortValue(
    device: SortableTailscaleDevice,
    key: TailscaleDeviceSortKey,
): number | string | null {
    switch (key) {
        case 'name':
            return device.name.toLocaleLowerCase();
        case 'address':
            return device.ips[0] ?? device.dns ?? null;
        case 'version':
            return device.version || null;
        case 'lastSeen': {
            if (device.online) return Number.MAX_SAFE_INTEGER;
            if (!device.lastSeen) return null;
            const parsed = Date.parse(device.lastSeen);

            return Number.isNaN(parsed) ? null : parsed;
        }
    }
}

export type SortableTailscaleCheck = {
    name: string;
    machineName: string;
    monitor: {
        status: string;
        paused: boolean;
        lastResponseMs: number | null;
    } | null;
    checked: string | null;
};

export function tailscaleCheckSortValue(
    row: SortableTailscaleCheck,
    key: TailscaleCheckSortKey,
): number | string | null {
    switch (key) {
        case 'name':
            return row.name.toLocaleLowerCase();
        case 'target':
            return row.machineName.toLocaleLowerCase();
        case 'status':
            return monitorStatusRank(row.monitor?.status);
        case 'response':
            return row.monitor && !row.monitor.paused
                ? row.monitor.lastResponseMs
                : null;
        case 'checked': {
            if (!row.checked) return null;
            const parsed = Date.parse(row.checked);

            return Number.isNaN(parsed) ? null : parsed;
        }
    }
}
