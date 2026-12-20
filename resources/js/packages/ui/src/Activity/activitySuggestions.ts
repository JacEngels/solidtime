/**
 * Turns activity into suggested time entries with the user's activity rules.
 * Time that already has a time entry is never suggested again.
 */
import {
    mergeIntervals,
    mergeIntoSpans,
    subtractIntervals,
    type ActivitySegment,
    type Span,
} from './activityTimeline';

export type RuleMatch = 'equals' | 'contains' | 'starts_with';

export interface SuggestionRule {
    id: string;
    project_id: string | null;
    task_id: string | null;
    description: string | null;
    billable: boolean | null;
    app_pattern: string | null;
    app_match: RuleMatch;
    title_pattern: string | null;
    title_match: RuleMatch;
    url_pattern: string | null;
    url_match: RuleMatch;
    priority: number;
    merge_gap_minutes: number;
    min_duration_minutes: number;
}

export interface Suggestion {
    /** Stable for the same rule and time span, used to dismiss it */
    key: string;
    rule: SuggestionRule;
    start: number;
    end: number;
    /** Active time inside the span (gaps and idle time not counted) */
    activeSeconds: number;
}

function matches(value: string | null, pattern: string | null, mode: RuleMatch): boolean {
    if (pattern === null || pattern.trim() === '') return true;
    if (value === null) return false;
    const haystack = value.toLowerCase();
    const needle = pattern.trim().toLowerCase();
    if (mode === 'equals') return haystack === needle;
    if (mode === 'starts_with') return haystack.startsWith(needle);
    return haystack.includes(needle);
}

/** Whether the rule matches the segment: every pattern that is set must match */
export function ruleMatches(rule: SuggestionRule, segment: ActivitySegment): boolean {
    const hasPattern = [rule.app_pattern, rule.title_pattern, rule.url_pattern].some(
        (pattern) => pattern !== null && pattern.trim() !== ''
    );
    return (
        hasPattern &&
        matches(segment.appName, rule.app_pattern, rule.app_match) &&
        // The cleaned title too, so a rule made from a document in the lists matches
        (matches(segment.rawTitle, rule.title_pattern, rule.title_match) ||
            matches(segment.title, rule.title_pattern, rule.title_match)) &&
        matches(segment.url, rule.url_pattern, rule.url_match)
    );
}

/** Highest priority first; the order of the list breaks ties */
function byPriority(rules: SuggestionRule[]): SuggestionRule[] {
    return rules
        .map((rule, index) => ({ rule, index }))
        .sort((a, b) => b.rule.priority - a.rule.priority || a.index - b.index)
        .map(({ rule }) => rule);
}

/** Segments that a rule matches; each segment counts for its highest priority rule only */
export function assignSegments(
    segments: ActivitySegment[],
    rules: SuggestionRule[]
): Map<string, ActivitySegment[]> {
    const ordered = byPriority(rules);
    const assigned = new Map<string, ActivitySegment[]>();
    for (const segment of segments) {
        const rule = ordered.find((candidate) => ruleMatches(candidate, segment));
        if (!rule) continue;
        const list = assigned.get(rule.id) ?? [];
        list.push(segment);
        assigned.set(rule.id, list);
    }
    return assigned;
}

/**
 * Suggested time entries: per rule, its activity outside existing time entries joined
 * into spans (gaps up to merge_gap_minutes bridged), at least min_duration_minutes long.
 */
export function buildSuggestions(
    segments: ActivitySegment[],
    rules: SuggestionRule[],
    entries: Span[]
): Suggestion[] {
    const covered = mergeIntervals(entries.map((entry) => [entry.start, entry.end]));
    const uncovered = (span: { start: number; end: number }) =>
        subtractIntervals(span.start, span.end, covered).map(([start, end]) => ({ start, end }));

    const free = segments.flatMap((segment) =>
        uncovered(segment).map((part) => ({ ...segment, ...part }))
    );
    const assigned = assignSegments(free, rules);
    const suggestions: Suggestion[] = [];

    for (const rule of rules) {
        const ruleSegments = assigned.get(rule.id);
        if (!ruleSegments) continue;
        const spans = mergeIntoSpans(ruleSegments, rule.merge_gap_minutes * 60_000)
            // A bridged gap may run over an existing time entry
            .flatMap(uncovered);
        for (const span of spans) {
            if (span.end - span.start < rule.min_duration_minutes * 60_000) continue;
            const activeSeconds =
                ruleSegments.reduce(
                    (sum, segment) =>
                        sum +
                        Math.max(
                            0,
                            Math.min(segment.end, span.end) - Math.max(segment.start, span.start)
                        ),
                    0
                ) / 1000;
            if (activeSeconds <= 0) continue;
            suggestions.push({
                key: `${rule.id}:${span.start}:${span.end}`,
                rule,
                start: span.start,
                end: span.end,
                activeSeconds,
            });
        }
    }
    return suggestions.sort((a, b) => a.start - b.start);
}

/** Rule fields prefilled from a selected group of activity */
export function ruleDraftForGroup(group: {
    kind: 'app' | 'website' | 'document';
    label: string;
    appName: string;
    domain?: string | null;
}): Pick<
    SuggestionRule,
    'app_pattern' | 'app_match' | 'title_pattern' | 'title_match' | 'url_pattern' | 'url_match'
> {
    const empty = {
        app_pattern: null,
        app_match: 'equals' as RuleMatch,
        title_pattern: null,
        title_match: 'contains' as RuleMatch,
        url_pattern: null,
        url_match: 'contains' as RuleMatch,
    };
    if (group.kind === 'app') return { ...empty, app_pattern: group.appName };
    if (group.kind === 'website') return { ...empty, url_pattern: group.domain ?? group.label };
    return { ...empty, app_pattern: group.appName, title_pattern: group.label };
}
