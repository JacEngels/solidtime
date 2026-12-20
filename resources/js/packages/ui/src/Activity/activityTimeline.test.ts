import { describe, expect, it } from 'vitest';
import {
    buildSegments,
    buildTimelineBlocks,
    cleanTitle,
    clipSegments,
    blockKey,
    buildActivityTree,
    filterActivityTree,
    iconKey,
    indexActivityTree,
    nodeIconKey,
    segmentsInBlock,
    uniqueSegments,
    mergeIntoSpans,
    subtractIntervals,
    totalSeconds,
    type RawActivity,
} from './activityTimeline';

const at = (minutes: number) => new Date(Date.UTC(2026, 0, 5, 9, minutes)).toISOString();
const ms = (minutes: number) => Date.UTC(2026, 0, 5, 9, minutes);

function activity(
    id: string,
    from: number,
    to: number,
    app: string,
    title: string | null = null,
    domain: string | null = null
): RawActivity {
    return {
        id,
        device_id: 'device',
        start: at(from),
        end: at(to),
        app_name: app,
        window_title: title,
        url: domain ? `https://${domain}/` : null,
        domain,
    };
}

describe('cleanTitle', () => {
    it('removes the app name at the end of the title', () => {
        expect(cleanTitle('Inbox - Google Chrome', 'Google Chrome')).toBe('Inbox');
        expect(cleanTitle('main.ts — solidtime — Code', 'code')).toBe('main.ts - solidtime');
        expect(cleanTitle('Offerte.xlsx - Excel', 'Microsoft Excel')).toBe('Offerte.xlsx');
    });

    it('keeps titles that are only the app name or empty', () => {
        expect(cleanTitle('Slack', 'Slack')).toBe('Slack');
        expect(cleanTitle(null, 'Slack')).toBe('');
    });
});

describe('subtractIntervals', () => {
    it('cuts holes out of a range', () => {
        expect(
            subtractIntervals(0, 100, [
                [10, 20],
                [50, 120],
            ])
        ).toEqual([
            [0, 10],
            [20, 50],
        ]);
    });
});

describe('buildSegments', () => {
    it('clips activity to the range and removes idle time', () => {
        const segments = buildSegments(
            [activity('a', -10, 30, 'Code', 'x.ts - Code')],
            [{ start: at(10), end: at(20) }],
            ms(0),
            ms(60)
        );

        expect(segments.map((s) => [s.start, s.end])).toEqual([
            [ms(0), ms(10)],
            [ms(20), ms(30)],
        ]);
        expect(segments[0]!.title).toBe('x.ts');
        expect(totalSeconds(segments)).toBe(20 * 60);
    });
});

describe('buildActivityTree', () => {
    const segments = buildSegments(
        [
            activity('a', 0, 30, 'Chrome', 'Docs - Chrome', 'docs.example.com'),
            activity('b', 30, 40, 'Code', 'x.ts - Code'),
            activity('c', 40, 50, 'chrome', 'Docs - chrome', 'docs.example.com'),
            activity('d', 50, 55, 'Chrome', 'New Tab - Chrome'),
        ],
        [],
        ms(0),
        ms(60)
    );
    const tree = buildActivityTree(segments);

    it('groups by app case-insensitively, largest first', () => {
        expect(tree.map((app) => [app.label, app.seconds])).toEqual([
            ['Chrome', 45 * 60],
            ['Code', 10 * 60],
        ]);
        expect(tree[0]!.segments).toHaveLength(3);
    });

    it('nests websites (by domain) and documents (by title) under their app', () => {
        expect(tree[0]!.items.map((item) => [item.kind, item.label, item.seconds])).toEqual([
            ['website', 'docs.example.com', 40 * 60],
            ['document', 'New Tab', 5 * 60],
        ]);
        expect(tree[1]!.items.map((item) => [item.kind, item.label])).toEqual([
            ['document', 'x.ts'],
        ]);
    });

    it('keeps whole apps that match a filter and only matching items of other apps', () => {
        expect(filterActivityTree(tree, 'code').map((app) => app.items.length)).toEqual([1]);
        const filtered = filterActivityTree(tree, 'example');
        expect(filtered.map((app) => app.label)).toEqual(['Chrome']);
        expect(filtered[0]!.items.map((item) => item.label)).toEqual(['docs.example.com']);
        expect(filterActivityTree(tree, '  ')).toBe(tree);
    });

    it('indexes nodes by key and joins their segments once', () => {
        const index = indexActivityTree(tree);
        const chrome = index.get(tree[0]!.key)!;
        const website = index.get(tree[0]!.items[0]!.key)!;
        expect(uniqueSegments([chrome.segments, website.segments])).toHaveLength(3);
    });

    it('uses the favicon for websites and the app icon otherwise', () => {
        expect(nodeIconKey(tree[0]!.items[0]!)).toBe(iconKey('domain', 'docs.example.com'));
        expect(nodeIconKey(tree[1]!)).toBe('app:code');
    });

    it('clips segments to a selected span', () => {
        const clipped = clipSegments(segments, { start: ms(20), end: ms(35) });
        expect(totalSeconds(clipped)).toBe(15 * 60);
    });
});

describe('mergeIntoSpans', () => {
    it('joins segments within the allowed gap', () => {
        const spans = mergeIntoSpans(
            [
                { start: ms(0), end: ms(10) },
                { start: ms(12), end: ms(20) },
                { start: ms(40), end: ms(50) },
            ],
            5 * 60_000
        );
        expect(spans).toEqual([
            { start: ms(0), end: ms(20) },
            { start: ms(40), end: ms(50) },
        ]);
    });
});

describe('buildTimelineBlocks', () => {
    it('joins consecutive activity of the same app and summarises titles', () => {
        const segments = buildSegments(
            [
                activity('a', 0, 10, 'Code', 'a.ts'),
                activity('b', 10, 30, 'Code', 'b.ts'),
                activity('c', 30, 35, 'Slack', 'general'),
                activity('d', 35, 40, 'Code', 'a.ts'),
            ],
            [],
            ms(0),
            ms(60)
        );
        const blocks = buildTimelineBlocks(segments);
        expect(blocks.map((b) => [b.appName, b.start, b.end])).toEqual([
            ['Code', ms(0), ms(30)],
            ['Slack', ms(30), ms(35)],
            ['Code', ms(35), ms(40)],
        ]);
        expect(blocks[0]!.items.map((i) => i.title)).toEqual(['b.ts', 'a.ts']);
    });
});

describe('segmentsInBlock', () => {
    it('returns the segments of the block app within the block', () => {
        const segments = buildSegments(
            [
                activity('a', 0, 10, 'Code'),
                activity('b', 10, 20, 'Slack'),
                activity('c', 20, 30, 'Code'),
            ],
            [],
            ms(0),
            ms(60)
        );
        const block = { start: ms(0), end: ms(10), appName: 'Code' };
        expect(segmentsInBlock(segments, block).map((s) => s.activityId)).toEqual(['a']);
        expect(blockKey(block)).toBe(`${ms(0)}|Code`);
    });
});
