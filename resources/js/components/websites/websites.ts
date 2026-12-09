import type { MonitorStatus } from '@/components/monitors/monitors';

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
    monitor: WebsiteMonitor | null;
};

export type WebsiteMonitorSettings = {
    canCreate: boolean;
    interval: number;
};

export type WebsiteRow = Website & {
    machineId: number;
    machineName: string;
    serviceName: string;
    serviceHref: string;
};
