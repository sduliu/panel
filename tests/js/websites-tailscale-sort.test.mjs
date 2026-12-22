import assert from 'node:assert/strict';
import test from 'node:test';
import {
    monitorStatusRank,
    nextSortState,
    sortItems,
    tailscaleCheckNaturalDir,
    tailscaleCheckSortValue,
    tailscaleDeviceNaturalDir,
    tailscaleDeviceSortValue,
    websiteGroupSortValue,
    websiteNaturalDir,
} from '../../resources/js/components/websites/tableSort.ts';

await test('nextSortState starts in natural direction and flips when clicking active column', () => {
    assert.deepEqual(nextSortState(null, 'status', websiteNaturalDir), {
        key: 'status',
        dir: 'asc',
    });
    assert.deepEqual(
        nextSortState(
            { key: 'status', dir: 'asc' },
            'status',
            websiteNaturalDir,
        ),
        { key: 'status', dir: 'desc' },
    );
    assert.deepEqual(
        nextSortState(
            { key: 'name', dir: 'asc' },
            'lastSeen',
            tailscaleDeviceNaturalDir,
        ),
        { key: 'lastSeen', dir: 'desc' },
    );
});

await test('website groups sort by worst monitor status with unmonitored always last', () => {
    const groups = [
        {
            row: {
                name: 'Unmonitored',
                machineName: 'web-1',
                url: 'https://unmonitored.test',
                source: 'discovered',
            },
            group: [{ monitor: null }],
        },
        {
            row: {
                name: 'Healthy',
                machineName: 'web-2',
                url: 'https://healthy.test',
                source: 'manual',
            },
            group: [{ monitor: { status: 'up' } }],
        },
        {
            row: {
                name: 'Mixed',
                machineName: 'web-1',
                url: 'https://mixed.test',
                source: 'discovered',
                via: 'cloudflare',
            },
            group: [
                { monitor: { status: 'up' } },
                { monitor: { status: 'down' } },
            ],
        },
    ];

    assert.deepEqual(
        sortItems(
            groups,
            (item) => websiteGroupSortValue(item, 'status'),
            (item) => item.row.name,
            'asc',
        ).map((item) => item.row.name),
        ['Mixed', 'Healthy', 'Unmonitored'],
    );
    assert.deepEqual(
        sortItems(
            groups,
            (item) => websiteGroupSortValue(item, 'status'),
            (item) => item.row.name,
            'desc',
        ).map((item) => item.row.name),
        ['Healthy', 'Mixed', 'Unmonitored'],
    );
});

await test('tailscale devices sort connected first, then recent lastSeen, then unknown last', () => {
    const devices = [
        {
            name: 'unknown-node',
            ips: [],
            dns: null,
            version: null,
            online: false,
            lastSeen: null,
        },
        {
            name: 'older-node',
            ips: ['100.64.0.10'],
            dns: 'older.ts.net',
            version: '1.80.1',
            online: false,
            lastSeen: '2026-12-20T08:00:00Z',
        },
        {
            name: 'online-node',
            ips: ['100.64.0.2'],
            dns: 'online.ts.net',
            version: '1.82.0',
            online: true,
            lastSeen: '2026-12-19T00:00:00Z',
        },
        {
            name: 'newer-offline',
            ips: ['100.64.0.3'],
            dns: 'newer.ts.net',
            version: '1.81.0',
            online: false,
            lastSeen: '2026-12-21T09:00:00Z',
        },
    ];

    assert.deepEqual(
        sortItems(
            devices,
            (d) => tailscaleDeviceSortValue(d, 'lastSeen'),
            (d) => d.name,
            'desc',
        ).map((d) => d.name),
        ['online-node', 'newer-offline', 'older-node', 'unknown-node'],
    );

    assert.deepEqual(
        sortItems(
            devices,
            (d) => tailscaleDeviceSortValue(d, 'version'),
            (d) => d.name,
            'desc',
        ).map((d) => d.name),
        ['online-node', 'newer-offline', 'older-node', 'unknown-node'],
    );

    assert.deepEqual(
        sortItems(
            devices,
            (d) => tailscaleDeviceSortValue(d, 'address'),
            (d) => d.name,
            'asc',
        ).map((d) => d.name),
        ['online-node', 'newer-offline', 'older-node', 'unknown-node'],
    );
});

await test('tailscale cross-node checks sort status, response time, and last check with blanks last', () => {
    const checks = [
        {
            name: 'Unmonitored',
            machineName: 'node-b',
            monitor: null,
            checked: null,
        },
        {
            name: 'Slow',
            machineName: 'node-a',
            monitor: { status: 'up', paused: false, lastResponseMs: 320 },
            checked: '2026-12-22T10:00:00Z',
        },
        {
            name: 'Fast',
            machineName: 'node-c',
            monitor: { status: 'up', paused: false, lastResponseMs: 45 },
            checked: '2026-12-22T12:00:00Z',
        },
        {
            name: 'Broken',
            machineName: 'node-a',
            monitor: { status: 'down', paused: false, lastResponseMs: null },
            checked: '2026-12-22T11:00:00Z',
        },
        {
            name: 'Paused',
            machineName: 'node-b',
            monitor: { status: 'paused', paused: true, lastResponseMs: 120 },
            checked: '2026-12-22T09:00:00Z',
        },
    ];

    assert.equal(monitorStatusRank('down'), 0);
    assert.equal(monitorStatusRank('pending'), 1);
    assert.equal(monitorStatusRank('up'), 2);
    assert.equal(monitorStatusRank('paused'), 3);
    assert.equal(monitorStatusRank(null), null);

    assert.deepEqual(
        sortItems(
            checks,
            (c) => tailscaleCheckSortValue(c, 'status'),
            (c) => c.name,
            tailscaleCheckNaturalDir('status'),
        ).map((c) => c.name),
        ['Broken', 'Fast', 'Slow', 'Paused', 'Unmonitored'],
    );

    assert.deepEqual(
        sortItems(
            checks,
            (c) => tailscaleCheckSortValue(c, 'response'),
            (c) => c.name,
            tailscaleCheckNaturalDir('response'),
        ).map((c) => c.name),
        ['Slow', 'Fast', 'Broken', 'Paused', 'Unmonitored'],
    );

    assert.deepEqual(
        sortItems(
            checks,
            (c) => tailscaleCheckSortValue(c, 'checked'),
            (c) => c.name,
            tailscaleCheckNaturalDir('checked'),
        ).map((c) => c.name),
        ['Fast', 'Broken', 'Slow', 'Paused', 'Unmonitored'],
    );
});
