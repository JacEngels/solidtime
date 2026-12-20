/**
 * Pure helpers for the activity timeline: turns uploaded window activity into
 * segments for one day, builds a tree of apps with their websites and documents, and merges
 * segments into contiguous spans for drawing and for creating time entries.
 */

export interface RawActivity {
    id: string;
    device_id: string;
    start: string;
    end: string;
    app_name: string;
    window_title: string | null;
    url: string | null;
    domain: string | null;
}

export interface RawInterval {
    start: string;
    end: string;
}

/** A piece of activity within the visible range, idle time removed (ms timestamps) */
export interface ActivitySegment {
    activityId: string;
    start: number;
    end: number;
    appName: string;
    title: string;
    /** Window title as uploaded, for matching rules */
    rawTitle: string;
    domain: string | null;
    url: string | null;
}

export type ActivityNodeKind = 'app' | 'website' | 'document';

/** An app, or a website or document within an app */
export interface ActivityNode {
    kind: ActivityNodeKind;
    /** Unique within the tree */
    key: string;
    label: string;
    appName: string;
    /** Domain of a website */
    domain: string | null;
    seconds: number;
    segments: ActivitySegment[];
}

export interface ActivityAppNode extends ActivityNode {
    kind: 'app';
    /** Websites and documents used in the app, largest first */
    items: ActivityNode[];
}

export interface Span {
    start: number;
    end: number;
}

type Interval = [number, number];

/** Sorted, non-overlapping intervals */
export function mergeIntervals(intervals: Interval[]): Interval[] {
    const sorted = intervals.filter(([s, e]) => e > s).sort((a, b) => a[0] - b[0]);
    const merged: Interval[] = [];
    for (const [start, end] of sorted) {
        const last = merged[merged.length - 1];
        if (last && start <= last[1]) last[1] = Math.max(last[1], end);
        else merged.push([start, end]);
    }
    return merged;
}

/** Parts of [start, end) not covered by the (merged, sorted) holes */
export function subtractIntervals(start: number, end: number, holes: Interval[]): Interval[] {
    const parts: Interval[] = [];
    let cursor = start;
    for (const [holeStart, holeEnd] of holes) {
        if (holeEnd <= cursor) continue;
        if (holeStart >= end) break;
        if (holeStart > cursor) parts.push([cursor, holeStart]);
        cursor = Math.max(cursor, holeEnd);
        if (cursor >= end) break;
    }
    if (cursor < end) parts.push([cursor, end]);
    return parts;
}

/** Title without a trailing " - App" / " — App" (or part of the app name), which most apps add to every window */
export function cleanTitle(title: string | null, appName: string): string {
    const trimmed = (title ?? '').trim();
    if (!trimmed) return '';
    const parts = trimmed.split(/\s+[-–—|]\s+/);
    const app = appName.trim().toLowerCase();
    // "Excel" in "Microsoft Excel", "Google Chrome" in "Google Chrome Helper"
    const isAppName = (part: string) => {
        const name = part.trim().toLowerCase();
        return name === app || (name.length >= 3 && (app.includes(name) || name.includes(app)));
    };
    while (parts.length > 1 && isAppName(parts[parts.length - 1]!)) {
        parts.pop();
    }
    return parts.join(' - ');
}

/**
 * Activity clipped to [rangeStart, rangeEnd) with idle time cut out. Activity
 * from several devices at the same time is kept, so totals can exceed wall time.
 */
export function buildSegments(
    activities: RawActivity[],
    idlePeriods: RawInterval[],
    rangeStart: number,
    rangeEnd: number
): ActivitySegment[] {
    const idle = mergeIntervals(
        idlePeriods.map((period) => [Date.parse(period.start), Date.parse(period.end)])
    );
    const segments: ActivitySegment[] = [];
    for (const activity of activities) {
        const start = Math.max(Date.parse(activity.start), rangeStart);
        const end = Math.min(Date.parse(activity.end), rangeEnd);
        if (!(end > start)) continue;
        const title = cleanTitle(activity.window_title, activity.app_name);
        for (const [partStart, partEnd] of subtractIntervals(start, end, idle)) {
            segments.push({
                activityId: activity.id,
                start: partStart,
                end: partEnd,
                appName: activity.app_name,
                title,
                rawTitle: activity.window_title ?? '',
                domain: activity.domain,
                url: activity.url,
            });
        }
    }
    return segments.sort((a, b) => a.start - b.start);
}

/** Segments overlapping a span, clipped to it */
export function clipSegments(segments: ActivitySegment[], span: Span): ActivitySegment[] {
    return segments
        .filter((segment) => segment.start < span.end && segment.end > span.start)
        .map((segment) => ({
            ...segment,
            start: Math.max(segment.start, span.start),
            end: Math.min(segment.end, span.end),
        }));
}

export function totalSeconds(segments: ActivitySegment[]): number {
    return segments.reduce((sum, segment) => sum + (segment.end - segment.start), 0) / 1000;
}

function sortBySeconds<T extends { seconds: number }>(nodes: T[]): T[] {
    return nodes.sort((a, b) => b.seconds - a.seconds);
}

/**
 * Activity as a tree: apps (case-insensitive) with the websites (by domain) and
 * documents (by window title) used in them, largest first.
 */
export function buildActivityTree(segments: ActivitySegment[]): ActivityAppNode[] {
    const apps = new Map<string, ActivityAppNode & { itemMap: Map<string, ActivityNode> }>();
    for (const segment of segments) {
        const seconds = (segment.end - segment.start) / 1000;
        const appKey = 'app:' + segment.appName.toLowerCase();
        let app = apps.get(appKey);
        if (!app) {
            app = {
                kind: 'app',
                key: appKey,
                label: segment.appName,
                appName: segment.appName,
                domain: null,
                seconds: 0,
                segments: [],
                items: [],
                itemMap: new Map(),
            };
            apps.set(appKey, app);
        }
        app.seconds += seconds;
        app.segments.push(segment);

        const isWebsite = !!segment.domain;
        const label = isWebsite ? segment.domain! : segment.title || segment.appName;
        const itemKey = `${appKey}\u0000${isWebsite ? 'w' : 'd'}:${label}`;
        let item = app.itemMap.get(itemKey);
        if (!item) {
            item = {
                kind: isWebsite ? 'website' : 'document',
                key: itemKey,
                label,
                appName: app.appName,
                domain: segment.domain,
                seconds: 0,
                segments: [],
            };
            app.itemMap.set(itemKey, item);
        }
        item.seconds += seconds;
        item.segments.push(segment);
    }
    return sortBySeconds(
        [...apps.values()].map(({ itemMap, ...app }) => ({
            ...app,
            items: sortBySeconds([...itemMap.values()]),
        }))
    );
}

/**
 * Apps whose name contains the query keep all their items; other apps keep only
 * the items that contain it (case-insensitive).
 */
export function filterActivityTree(tree: ActivityAppNode[], query: string): ActivityAppNode[] {
    const needle = query.trim().toLowerCase();
    if (!needle) return tree;
    const result: ActivityAppNode[] = [];
    for (const app of tree) {
        if (app.label.toLowerCase().includes(needle)) {
            result.push(app);
            continue;
        }
        const items = app.items.filter((item) => item.label.toLowerCase().includes(needle));
        if (items.length) result.push({ ...app, items });
    }
    return result;
}

/** All nodes of the tree (apps and their items) by key */
export function indexActivityTree(tree: ActivityAppNode[]): Map<string, ActivityNode> {
    const index = new Map<string, ActivityNode>();
    for (const app of tree) {
        index.set(app.key, app);
        for (const item of app.items) index.set(item.key, item);
    }
    return index;
}

/** Segments of several nodes, each segment once, in time order */
export function uniqueSegments(groups: ActivitySegment[][]): ActivitySegment[] {
    const seen = new Set<ActivitySegment>();
    for (const segments of groups) {
        for (const segment of segments) seen.add(segment);
    }
    return [...seen].sort((a, b) => a.start - b.start);
}

/** Key of an uploaded icon: the icon of an app, or the favicon of a domain */
export function iconKey(kind: 'app' | 'domain', name: string): string {
    return `${kind}:${name.trim().toLowerCase()}`;
}

/** Icon of a node: the favicon of a website, otherwise the icon of its app */
export function nodeIconKey(node: Pick<ActivityNode, 'appName' | 'domain'>): string {
    return node.domain ? iconKey('domain', node.domain) : iconKey('app', node.appName);
}

/** Segments merged into spans; gaps up to maxGapMs are bridged */
export function mergeIntoSpans(segments: { start: number; end: number }[], maxGapMs = 0): Span[] {
    const sorted = [...segments].sort((a, b) => a.start - b.start);
    const spans: Span[] = [];
    for (const segment of sorted) {
        const last = spans[spans.length - 1];
        if (last && segment.start - last.end <= maxGapMs) {
            last.end = Math.max(last.end, segment.end);
        } else {
            spans.push({ start: segment.start, end: segment.end });
        }
    }
    return spans;
}

export interface TimelineBlock {
    start: number;
    end: number;
    appName: string;
    /** Activity of this block, largest first, for its tooltip */
    items: { title: string; seconds: number }[];
}

/**
 * Blocks for the activity lane: consecutive segments of the same app joined
 * (gaps up to maxGapMs bridged), so the lane shows app changes, not every
 * window switch.
 */
export function buildTimelineBlocks(
    segments: ActivitySegment[],
    maxGapMs = 60_000
): TimelineBlock[] {
    const blocks: (TimelineBlock & { totals: Map<string, number> })[] = [];
    for (const segment of [...segments].sort((a, b) => a.start - b.start)) {
        const last = blocks[blocks.length - 1];
        const seconds = (segment.end - segment.start) / 1000;
        const title = segment.title || segment.appName;
        if (last && last.appName === segment.appName && segment.start - last.end <= maxGapMs) {
            last.end = Math.max(last.end, segment.end);
            last.totals.set(title, (last.totals.get(title) ?? 0) + seconds);
        } else {
            blocks.push({
                start: segment.start,
                end: segment.end,
                appName: segment.appName,
                items: [],
                totals: new Map([[title, seconds]]),
            });
        }
    }
    return blocks.map(({ totals, ...block }) => ({
        ...block,
        items: [...totals.entries()]
            .map(([title, seconds]) => ({ title, seconds }))
            .sort((a, b) => b.seconds - a.seconds),
    }));
}

const APP_COLORS = [
    '#3b82f6',
    '#10b981',
    '#f59e0b',
    '#ef4444',
    '#8b5cf6',
    '#ec4899',
    '#14b8a6',
    '#f97316',
    '#6366f1',
    '#84cc16',
    '#06b6d4',
    '#d946ef',
];

/** Stable colour per app name */
export function appColor(appName: string): string {
    let hash = 0;
    for (const char of appName.toLowerCase()) {
        hash = (hash * 31 + char.charCodeAt(0)) | 0;
    }
    return APP_COLORS[Math.abs(hash) % APP_COLORS.length]!;
}

/** Identifies a block of the activity lane within a day */
export function blockKey(block: Pick<TimelineBlock, 'start' | 'appName'>): string {
    return `${block.start}|${block.appName}`;
}

/** The segments a block of the activity lane was built from */
export function segmentsInBlock(
    segments: ActivitySegment[],
    block: Pick<TimelineBlock, 'start' | 'end' | 'appName'>
): ActivitySegment[] {
    return segments.filter(
        (segment) =>
            segment.appName === block.appName &&
            segment.start >= block.start &&
            segment.end <= block.end
    );
}
