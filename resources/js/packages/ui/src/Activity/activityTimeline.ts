/**
 * Pure helpers for the activity timeline: turns uploaded window activity into
 * segments for one day, builds a tree of apps with their websites (and URLs) and documents, and merges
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
    /** Without a device, the interval applies to every device */
    device_id?: string;
    start: string;
    end: string;
}

/** A piece of activity within the visible range, idle time removed (ms timestamps) */
export interface ActivitySegment {
    activityId: string;
    deviceId: string;
    start: number;
    end: number;
    appName: string;
    title: string;
    /** Window title as uploaded, for matching rules */
    rawTitle: string;
    domain: string | null;
    url: string | null;
}

export type ActivityNodeKind = 'app' | 'website' | 'page' | 'document';

/** An app, a website or document within an app, or a page (URL) of a website */
export interface ActivityNode<S extends ActivitySegment = ActivitySegment> {
    kind: ActivityNodeKind;
    /** Unique within the tree */
    key: string;
    label: string;
    appName: string;
    /** Domain of a website */
    domain: string | null;
    seconds: number;
    segments: S[];
    /** URL without scheme and "www.", pages only */
    address?: string;
    /** Pages of a website, largest first */
    items?: ActivityNode<S>[];
}

export interface ActivityAppNode<
    S extends ActivitySegment = ActivitySegment,
> extends ActivityNode<S> {
    kind: 'app';
    /** Websites and documents used in the app, largest first */
    items: ActivityNode<S>[];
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
 * Activity clipped to [rangeStart, rangeEnd) with the idle time of its device cut out.
 * Activity from several devices at the same time is kept; use unionSeconds for totals.
 */
export function buildSegments(
    activities: RawActivity[],
    idlePeriods: RawInterval[],
    rangeStart: number,
    rangeEnd: number
): ActivitySegment[] {
    const idleByDevice = new Map<string, Interval[]>();
    function idleOf(deviceId: string): Interval[] {
        let idle = idleByDevice.get(deviceId);
        if (!idle) {
            idle = mergeIntervals(
                idlePeriods
                    .filter((period) => !period.device_id || period.device_id === deviceId)
                    .map((period) => [Date.parse(period.start), Date.parse(period.end)])
            );
            idleByDevice.set(deviceId, idle);
        }
        return idle;
    }
    const segments: ActivitySegment[] = [];
    for (const activity of activities) {
        const start = Math.max(Date.parse(activity.start), rangeStart);
        const end = Math.min(Date.parse(activity.end), rangeEnd);
        if (!(end > start)) continue;
        const title = cleanTitle(activity.window_title, activity.app_name);
        for (const [partStart, partEnd] of subtractIntervals(
            start,
            end,
            idleOf(activity.device_id)
        )) {
            segments.push({
                activityId: activity.id,
                deviceId: activity.device_id,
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
export function clipSegments<T extends Span>(segments: T[], span: Span): T[] {
    return segments
        .filter((segment) => segment.start < span.end && segment.end > span.start)
        .map((segment) => ({
            ...segment,
            start: Math.max(segment.start, span.start),
            end: Math.min(segment.end, span.end),
        }));
}

/** Seconds covered by the spans; time covered twice (two devices at once) counts once */
export function unionSeconds(spans: Span[]): number {
    return (
        mergeIntervals(spans.map((span) => [span.start, span.end])).reduce(
            (sum, [start, end]) => sum + (end - start),
            0
        ) / 1000
    );
}

function sortBySeconds<T extends { seconds: number }>(nodes: T[]): T[] {
    return nodes.sort((a, b) => b.seconds - a.seconds);
}

/**
 * A URL without scheme, "www." and trailing slash (address), and the part of it after the
 * host (path). Query and hash are kept, as they often are what tells pages apart.
 */
function splitUrl(url: string): { address: string; path: string } {
    const address = url
        .replace(/^[a-z][a-z0-9+.-]*:\/\//i, '')
        .replace(/^www\./i, '')
        .replace(/\/$/, '');
    const hostEnd = address.search(/[/?#]/);
    const rest = hostEnd === -1 ? '' : address.slice(hostEnd);
    return { address, path: rest.startsWith('/') ? rest : '/' + rest };
}

function withSeconds<S extends ActivitySegment>(
    nodes: Iterable<ActivityNode<S>>
): ActivityNode<S>[] {
    return sortBySeconds(
        [...nodes].map((node) => ({ ...node, seconds: unionSeconds(node.segments) }))
    );
}

/**
 * Activity as a tree: apps (case-insensitive) with the websites (by domain) and
 * documents (by window title) used in them, and the pages (by URL) of each website,
 * largest first.
 */
export function buildActivityTree<S extends ActivitySegment>(segments: S[]): ActivityAppNode<S>[] {
    const apps = new Map<string, ActivityAppNode<S> & { itemMap: Map<string, ActivityNode<S>> }>();
    const pageMaps = new Map<string, Map<string, ActivityNode<S>>>();
    for (const segment of segments) {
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
        item.segments.push(segment);

        if (!isWebsite || !segment.url) continue;
        const { address, path } = splitUrl(segment.url);
        const pageKey = `${itemKey}\u0000${address}`;
        let pages = pageMaps.get(itemKey);
        if (!pages) pageMaps.set(itemKey, (pages = new Map()));
        let page = pages.get(pageKey);
        if (!page) {
            page = {
                kind: 'page',
                key: pageKey,
                label: path,
                address,
                appName: app.appName,
                domain: segment.domain,
                seconds: 0,
                segments: [],
            };
            pages.set(pageKey, page);
        }
        page.segments.push(segment);
    }
    return sortBySeconds(
        [...apps.values()].map(({ itemMap, ...app }) => ({
            ...app,
            seconds: unionSeconds(app.segments),
            items: withSeconds(
                [...itemMap.values()].map((item) => {
                    const pages = pageMaps.get(item.key);
                    return pages ? { ...item, items: withSeconds(pages.values()) } : item;
                })
            ),
        }))
    );
}

/**
 * Apps and websites whose name contains the query keep everything in them; others keep
 * only the items and pages that contain it (case-insensitive).
 */
export function filterActivityTree<S extends ActivitySegment>(
    tree: ActivityAppNode<S>[],
    query: string
): ActivityAppNode<S>[] {
    const needle = query.trim().toLowerCase();
    if (!needle) return tree;
    const matches = (node: ActivityNode<S>) =>
        (node.address ?? node.label).toLowerCase().includes(needle);
    const result: ActivityAppNode<S>[] = [];
    for (const app of tree) {
        if (app.label.toLowerCase().includes(needle)) {
            result.push(app);
            continue;
        }
        const items: ActivityNode<S>[] = [];
        for (const item of app.items) {
            const pages = item.items?.filter(matches) ?? [];
            if (matches(item)) items.push(item);
            else if (pages.length) items.push({ ...item, items: pages });
        }
        if (items.length) result.push({ ...app, items });
    }
    return result;
}

/** All nodes of the tree (apps, their items and pages) by key */
export function indexActivityTree<S extends ActivitySegment>(
    tree: ActivityAppNode<S>[]
): Map<string, ActivityNode<S>> {
    const index = new Map<string, ActivityNode<S>>();
    for (const app of tree) {
        index.set(app.key, app);
        for (const item of app.items) {
            index.set(item.key, item);
            for (const page of item.items ?? []) index.set(page.key, page);
        }
    }
    return index;
}

/** Segments of several groups in time order; a segment (or part) in several groups is kept once */
export function uniqueSegments<S extends ActivitySegment>(groups: S[][]): S[] {
    const unique = new Map<string, S>();
    for (const segments of groups) {
        for (const segment of segments) {
            unique.set(`${segment.activityId}|${segment.start}|${segment.end}`, segment);
        }
    }
    return [...unique.values()].sort((a, b) => a.start - b.start);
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

/** Name of the website or document of a segment, as in the tree */
export function segmentLabel(segment: Pick<ActivitySegment, 'domain' | 'title' | 'appName'>) {
    return segment.domain ?? (segment.title || segment.appName);
}

export interface TimelineBlock extends Span {
    key: string;
    /** Active time in the block */
    seconds: number;
    /** What was used in the block, largest first */
    items: { label: string; appName: string; domain: string | null; seconds: number }[];
}

/** Pauses longer than this start a new block */
const SESSION_GAP_MS = 5 * 60_000;

function summarize(segments: ActivitySegment[]): TimelineBlock['items'] {
    const items = new Map<string, TimelineBlock['items'][0]>();
    for (const segment of segments) {
        const label = segmentLabel(segment);
        const key = `${segment.appName.toLowerCase()}|${label}`;
        const item = items.get(key) ?? {
            label,
            appName: segment.appName,
            domain: segment.domain,
            seconds: 0,
        };
        item.seconds += (segment.end - segment.start) / 1000;
        items.set(key, item);
    }
    return sortBySeconds([...items.values()]);
}

/**
 * Calm blocks for the timeline. Work without long pauses is cut into windows; windows with
 * the same main website or document are joined. A block shows what it was mostly about,
 * not every window switch.
 */
export function buildTimelineBlocks(
    segments: ActivitySegment[],
    windowMinutes: number
): TimelineBlock[] {
    const windowMs = windowMinutes * 60_000;
    const blocks: TimelineBlock[] = [];
    for (const session of mergeIntoSpans(segments, SESSION_GAP_MS)) {
        const count = Math.max(1, Math.round((session.end - session.start) / windowMs));
        let current: (Span & { main: string }) | null = null;
        const spans: (Span & { main: string })[] = [];
        for (let i = 0; i < count; i++) {
            const start = session.start + i * windowMs;
            const end = i === count - 1 ? session.end : start + windowMs;
            const top = summarize(clipSegments(segments, { start, end }))[0];
            const main = top ? `${top.appName.toLowerCase()}|${top.label}` : null;
            // A window without activity (a short pause) belongs to the block before it
            if (current && (main === null || main === current.main)) current.end = end;
            else spans.push((current = { start, end, main: main ?? '' }));
        }
        for (const { start, end } of spans) {
            const parts = clipSegments(segments, { start, end });
            blocks.push({
                key: String(start),
                start,
                end,
                seconds: unionSeconds(parts),
                items: summarize(parts),
            });
        }
    }
    return blocks;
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

/** "11min" or "1h 08min", for places with little room */
export function shortDuration(seconds: number): string {
    const minutes = Math.round(seconds / 60);
    if (seconds > 0 && minutes === 0) return '<1min';
    if (minutes < 60) return `${minutes}min`;
    return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}min`;
}

/** "0h 08min": like the time format of the app, but rounded instead of cut off */
export function longDuration(seconds: number): string {
    const minutes = Math.round(seconds / 60);
    return `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}min`;
}
