import { describe, expect, it } from 'vitest';
import { buildSegments, type RawActivity } from './activityTimeline';
import {
    buildSuggestions,
    ruleDraftForGroup,
    ruleMatches,
    type SuggestionRule,
} from './activitySuggestions';

const at = (minutes: number) => new Date(Date.UTC(2026, 0, 5, 9, minutes)).toISOString();
const ms = (minutes: number) => Date.UTC(2026, 0, 5, 9, minutes);

function activity(
    id: string,
    from: number,
    to: number,
    app: string,
    title: string | null = null,
    url: string | null = null
): RawActivity {
    return {
        id,
        device_id: 'device',
        start: at(from),
        end: at(to),
        app_name: app,
        window_title: title,
        url,
        domain: url ? new URL(url).hostname : null,
    };
}

function rule(overrides: Partial<SuggestionRule>): SuggestionRule {
    return {
        id: 'rule',
        project_id: 'project',
        task_id: null,
        description: null,
        billable: null,
        app_pattern: null,
        app_match: 'equals',
        title_pattern: null,
        title_match: 'contains',
        url_pattern: null,
        url_match: 'contains',
        priority: 0,
        merge_gap_minutes: 5,
        min_duration_minutes: 5,
        ...overrides,
    };
}

const segments = buildSegments(
    [
        activity('a', 0, 20, 'Code', 'invoice.ts — acme — Code'),
        activity('b', 20, 23, 'Slack', 'general'),
        activity('c', 23, 40, 'Code', 'invoice.ts — acme — Code'),
        activity('d', 40, 50, 'Chrome', 'PR - Chrome', 'https://github.com/acme/app/pull/1'),
        activity('e', 50, 52, 'Code', 'notes.md — private — Code'),
    ],
    [],
    ms(0),
    ms(120)
);

describe('ruleMatches', () => {
    it('requires every set pattern to match, case-insensitively', () => {
        const codeAcme = rule({ app_pattern: 'code', title_pattern: 'ACME' });
        expect(ruleMatches(codeAcme, segments[0]!)).toBe(true);
        expect(ruleMatches(codeAcme, segments[4]!)).toBe(false);
    });

    it('supports equals, contains and starts with', () => {
        expect(ruleMatches(rule({ app_pattern: 'Cod', app_match: 'equals' }), segments[0]!)).toBe(
            false
        );
        expect(
            ruleMatches(rule({ app_pattern: 'Cod', app_match: 'starts_with' }), segments[0]!)
        ).toBe(true);
        expect(ruleMatches(rule({ url_pattern: 'github.com/acme' }), segments[3]!)).toBe(true);
    });

    it('matches the cleaned title as shown in the lists', () => {
        expect(ruleMatches(rule({ title_pattern: 'invoice.ts - acme' }), segments[0]!)).toBe(true);
    });

    it('never matches a rule without patterns', () => {
        expect(ruleMatches(rule({}), segments[0]!)).toBe(false);
    });
});

describe('buildSuggestions', () => {
    it('joins activity of a rule across short gaps', () => {
        const suggestions = buildSuggestions(segments, [rule({ app_pattern: 'Code' })], []);
        expect(suggestions.map((s) => [s.start, s.end, s.activeSeconds])).toEqual([
            [ms(0), ms(40), 37 * 60],
        ]);
    });

    it('leaves out spans shorter than the minimum duration', () => {
        const suggestions = buildSuggestions(
            segments,
            [rule({ app_pattern: 'Code', merge_gap_minutes: 0, min_duration_minutes: 18 })],
            []
        );
        expect(suggestions.map((s) => [s.start, s.end])).toEqual([[ms(0), ms(20)]]);
    });

    it('gives activity to the rule with the highest priority', () => {
        const general = rule({ id: 'general', app_pattern: 'Code' });
        const acme = rule({ id: 'acme', title_pattern: 'acme', priority: 10 });
        const suggestions = buildSuggestions(segments, [general, acme], []);
        expect(suggestions.map((s) => s.rule.id)).toEqual(['acme']);
    });

    it('does not suggest time that already has a time entry', () => {
        const suggestions = buildSuggestions(
            segments,
            [rule({ app_pattern: 'Code', merge_gap_minutes: 30 })],
            [{ start: ms(10), end: ms(30) }]
        );
        expect(suggestions.map((s) => [s.start, s.end])).toEqual([
            [ms(0), ms(10)],
            [ms(30), ms(52)],
        ]);
    });
});

describe('ruleDraftForGroup', () => {
    it('prefills patterns for each kind of group', () => {
        expect(ruleDraftForGroup({ kind: 'app', label: 'Code', appName: 'Code' }).app_pattern).toBe(
            'Code'
        );
        expect(
            ruleDraftForGroup({ kind: 'website', label: 'github.com', appName: 'Chrome' })
                .url_pattern
        ).toBe('github.com');
        const document = ruleDraftForGroup({
            kind: 'document',
            label: 'invoice.ts - acme',
            appName: 'Code',
        });
        expect([document.app_pattern, document.title_pattern]).toEqual([
            'Code',
            'invoice.ts - acme',
        ]);
    });
});
