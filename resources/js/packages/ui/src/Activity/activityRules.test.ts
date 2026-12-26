import { describe, expect, it } from 'vitest';
import { buildSegments, type RawActivity } from './activityTimeline';
import { byPriority, ruleDraftForGroup, ruleMatches, type MatchRule } from './activityRules';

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

function rule(overrides: Partial<MatchRule>): MatchRule {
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

describe('byPriority', () => {
    it('sorts by priority and keeps the order of equal rules', () => {
        const rules = [rule({ id: 'a' }), rule({ id: 'b', priority: 10 }), rule({ id: 'c' })];
        expect(byPriority(rules).map((r) => r.id)).toEqual(['b', 'a', 'c']);
    });
});

describe('ruleDraftForGroup', () => {
    it('matches a page on its URL, and the home page exactly', () => {
        const page = { kind: 'page' as const, appName: 'Chrome', domain: 'example.com' };
        expect(
            ruleDraftForGroup({ ...page, label: '/docs', address: 'example.com/docs' })
        ).toMatchObject({ url_pattern: 'example.com/docs', url_match: 'contains', priority: 20 });
        expect(
            ruleDraftForGroup({
                ...page,
                label: '/',
                address: 'example.com',
                segments: [{ url: 'https://example.com/' }],
            })
        ).toMatchObject({ url_pattern: 'https://example.com/', url_match: 'equals' });
    });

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
        // Specific rules win from the rule of the whole app
        expect(document.priority).toBeGreaterThan(0);
    });

    it('uses only the app for windows without a title', () => {
        const draft = ruleDraftForGroup({ kind: 'document', label: 'Slack', appName: 'Slack' });
        expect([draft.app_pattern, draft.title_pattern]).toEqual(['Slack', null]);
    });
});
