/**
 * Pure helpers for the activity timeline: turns uploaded window activity into
 * segments for one day, groups them (apps, websites, documents) and merges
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

export type ActivityGroupKind = 'app' | 'website' | 'document';

export interface ActivityGroup {
    kind: ActivityGroupKind;
    key: string;
    label: string;
    /** Secondary text, e.g. the app of a document */
    detail: string | null;
    /** App the colour of the group is based on */
    appName: string;
    seconds: number;
    segments: ActivitySegment[];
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

function groupIdentity(
    segment: ActivitySegment,
    kind: ActivityGroupKind
): { key: string; label: string; detail: string | null } | null {
    if (kind === 'app') {
        return { key: segment.appName.toLowerCase(), label: segment.appName, detail: null };
    }
    if (kind === 'website') {
        if (!segment.domain) return null;
        return { key: segment.domain, label: segment.domain, detail: null };
    }
    const title = segment.title || segment.appName;
    return {
        key: `${segment.appName.toLowerCase()}\u0000${title}`,
        label: title,
        detail: segment.appName,
    };
}

/** Segments grouped by app, website (domain) or document (app + window title), largest first */
export function groupSegments(
    segments: ActivitySegment[],
    kind: ActivityGroupKind
): ActivityGroup[] {
    const groups = new Map<string, ActivityGroup>();
    for (const segment of segments) {
        const identity = groupIdentity(segment, kind);
        if (!identity) continue;
        let group = groups.get(identity.key);
        if (!group) {
            group = {
                kind,
                ...identity,
                appName: segment.appName,
                seconds: 0,
                segments: [],
            };
            groups.set(identity.key, group);
        }
        group.seconds += (segment.end - segment.start) / 1000;
        group.segments.push(segment);
    }
    return [...groups.values()].sort((a, b) => b.seconds - a.seconds);
}

/** Groups whose label or detail contains the query (case-insensitive) */
export function filterGroups(groups: ActivityGroup[], query: string): ActivityGroup[] {
    const needle = query.trim().toLowerCase();
    if (!needle) return groups;
    return groups.filter(
        (group) =>
            group.label.toLowerCase().includes(needle) ||
            (group.detail ?? '').toLowerCase().includes(needle)
    );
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
