/** Matches activity with the user's activity rules, which assign it to projects. */
import type { ActivitySegment } from './activityTimeline';

export type RuleMatch = 'equals' | 'contains' | 'starts_with';

export interface MatchRule {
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
export function ruleMatches(rule: MatchRule, segment: ActivitySegment): boolean {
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
export function byPriority<T extends { priority: number }>(rules: T[]): T[] {
    return rules
        .map((rule, index) => ({ rule, index }))
        .sort((a, b) => b.rule.priority - a.rule.priority || a.index - b.index)
        .map(({ rule }) => rule);
}

/** Rule fields prefilled from a selected group of activity */
export function ruleDraftForGroup(group: {
    kind: 'app' | 'website' | 'page' | 'document';
    label: string;
    appName: string;
    domain?: string | null;
    address?: string;
    segments?: Pick<ActivitySegment, 'url'>[];
}): Pick<
    MatchRule,
    | 'app_pattern'
    | 'app_match'
    | 'title_pattern'
    | 'title_match'
    | 'url_pattern'
    | 'url_match'
    | 'priority'
> {
    const empty = {
        app_pattern: null,
        app_match: 'equals' as RuleMatch,
        title_pattern: null,
        title_match: 'contains' as RuleMatch,
        url_pattern: null,
        url_match: 'contains' as RuleMatch,
        priority: 0,
    };
    // Specific rules win: a document or website of an app can go to another project than the app
    if (group.kind === 'app') return { ...empty, app_pattern: group.appName };
    if (group.kind === 'website') {
        return { ...empty, url_pattern: group.domain ?? group.label, priority: 10 };
    }
    if (group.kind === 'page') {
        const address = group.address ?? group.label;
        // The home page is part of every URL of the site, so it has to match exactly
        const url = group.label === '/' ? group.segments?.[0]?.url : null;
        return {
            ...empty,
            url_pattern: (url ?? address).slice(0, 500),
            url_match: url ? 'equals' : 'contains',
            priority: 20,
        };
    }
    // A window without a title is listed under the name of its app
    if (group.label === group.appName) return { ...empty, app_pattern: group.appName };
    return { ...empty, app_pattern: group.appName, title_pattern: group.label, priority: 20 };
}
