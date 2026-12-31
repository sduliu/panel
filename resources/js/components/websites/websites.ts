import type { MonitorStatus } from '@/components/monitors/monitors';
import { sendJson } from '@/components/integrations/cloudflare';
import { workspacePath } from '@/lib/workspaceRoute';

export type WebsiteMonitor = {
    id: number;
    name: string;
    status: MonitorStatus;
    paused: boolean;
    lastResponseMs: number | null;
    machineId: number | null;
    href: string;
};

export type Website = {
    url: string;
    host: string;
    source: 'discovered' | 'manual';
    canMonitor: boolean;
    localCheck?: boolean;
    monitor: WebsiteMonitor | null;
};

export type WebsiteMonitorSettings = {
    canCreate: boolean;
    interval: number;
};

export type WebsiteRow = Website & {
    via?: 'docker' | 'cloudflare' | 'tailscale';
    isApi: boolean;
    domainGroup: string | null;
    iconUrl: string | null;
    iconPending: boolean;
    machineId: number;
    machineName: string;
    name: string;
    customName: string | null;
    note: string | null;
    standalone: boolean;
    serviceName: string | null;
    serviceHref: string | null;
};

export type WebsiteMachine = { id: number; name: string; online: boolean };

export const websiteKey = (row: WebsiteRow) => row.machineId + ':' + row.url;

export const canAddMonitor = (row: Website) =>
    !row.monitor && (row.canMonitor || !!row.localCheck);

export function groupWebsites(rows: WebsiteRow[]) {
    const groups = new Map<string, WebsiteRow[]>();
    for (const row of rows) {
        const key = row.domainGroup ?? websiteKey(row);
        const group = groups.get(key);
        if (group) group.push(row);
        else groups.set(key, [row]);
    }
    for (const group of groups.values()) {
        group.sort((a, b) => Number(b.canMonitor) - Number(a.canMonitor));
    }
    return groups;
}

export function addWebsiteMonitor(
    website: Website,
    name: string,
    machineId: number | null,
    interval: number,
    probeId?: number,
) {
    return sendJson<{ monitor: WebsiteMonitor }>(
        'POST',
        workspacePath('/monitors'),
        {
            name: Array.from(name || website.host)
                .slice(0, 80)
                .join(''),
            machine_id: machineId,
            type: 'http',
            url: website.url.split('#')[0],
            local: !!website.localCheck,
            probe_id: probeId,
            interval: website.localCheck ? 300 : interval,
            timeout: website.localCheck ? 5 : 10,
            alerts: true,
        },
    );
}
