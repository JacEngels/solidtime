import { describe, expect, it } from 'vitest';
import {
    assignSelection,
    buildDayLines,
    buildStrip,
    classifySegments,
    defaultLineKey,
    diffEntries,
    planEntries,
    type AssignmentData,
    type DayEntry,
    type LineData,
} from './activityDay';
import type { MatchRule } from './activityRules';
import { buildSegments, unionSeconds } from './activityTimeline';

const iso = (minutes: number) =>
    new Date(Date.UTC(2026, 0, 5, 9, minutes)).toISOString().replace('.000Z', 'Z');
const ms = (minutes: number) => Date.UTC(2026, 0, 5, 9, minutes);
const span = (from: number, to: number) => ({ start: ms(from), end: ms(to) });
const day = { start: Date.UTC(2026, 0, 5), end: Date.UTC(2026, 0, 6) };

function activity(id: string, from: number, to: number, app: string, device = 'mac') {
    return {
        id,
        device_id: device,
        start: iso(from),
        end: iso(to),
        app_name: app,
        window_title: null,
        url: null,
        domain: null,
    };
}

function assignment(overrides: Partial<AssignmentData>): AssignmentData {
    return {
        activity_id: 'a',
        start: null,
        end: null,
        type: 'project',
        project_id: 'p1',
        activity_line_id: null,
        ...overrides,
    };
}

function line(overrides: Partial<LineData>): LineData {
    return {
        id: 'l1',
        project_id: 'p1',
        task_id: null,
        is_default: false,
        description: null,
        entry_mode: null,
        logged_seconds: null,
        time_entry_ids: [],
        ...overrides,
    };
}

function entry(id: string, from: number, to: number): DayEntry {
    return {
        id,
        ...span(from, to),
        projectId: 'timer',
        description: '',
        isBreak: false,
        isRunning: false,
    };
}

const codeRule: MatchRule = {
    id: 'r1',
    project_id: 'p2',
    task_id: null,
    description: 'Development',
    billable: null,
    app_pattern: 'Code',
    app_match: 'equals',
    title_pattern: null,
    title_match: 'contains',
    url_pattern: null,
    url_match: 'contains',
    priority: 0,
    merge_gap_minutes: 5,
    min_duration_minutes: 5,
};

const segments = buildSegments(
    [activity('a', 0, 40, 'Code'), activity('b', 40, 60, 'Slack')],
    [],
    day.start,
    day.end
);
const empty = { assignments: [], rules: [], lines: [], entries: [] };

describe('classifySegments', () => {
    it('leaves activity unassigned by default', () => {
        const result = classifySegments(segments, empty);
        expect(result.map((s) => s.target.kind)).toEqual(['unassigned', 'unassigned']);
    });

    it('prefers time entries over assignments over rules, and splits where they change', () => {
        const result = classifySegments(segments, {
            assignments: [assignment({ start: null, end: iso(20) })],
            rules: [codeRule],
            lines: [],
            entries: [entry('e', 0, 10)],
        });
        expect(result.map((s) => [s.start, s.end, s.target.kind])).toEqual([
            [ms(0), ms(10), 'entry'],
            [ms(10), ms(20), 'line'],
            [ms(20), ms(40), 'line'],
            [ms(40), ms(60), 'unassigned'],
        ]);
        expect(result[1]!.target).toMatchObject({ projectId: 'p1' });
        expect(result[2]!.target).toMatchObject({ projectId: 'p2', rule: { id: 'r1' } });
    });

    it('keeps a rule from assigning activity that was explicitly unassigned', () => {
        const result = classifySegments(segments, {
            ...empty,
            rules: [codeRule],
            assignments: [assignment({ type: 'unassigned', project_id: null })],
        });
        expect(result[0]!.target.kind).toBe('unassigned');
    });

    it('uses the default line when a line no longer exists', () => {
        const result = classifySegments(segments, {
            ...empty,
            assignments: [assignment({ activity_line_id: 'deleted' })],
        });
        expect(result[0]!.target).toMatchObject({ lineKey: defaultLineKey('p1', null) });
    });
});

describe('assignSelection', () => {
    const target = { type: 'project', project_id: 'p1', activity_line_id: null } as const;

    it('assigns whole activities without times, so they can still grow', () => {
        expect(assignSelection(segments, segments, [], target)).toEqual({
            activity_ids: ['a', 'b'],
            assignments: [assignment({ activity_id: 'a' }), assignment({ activity_id: 'b' })],
        });
    });

    it('splits an activity and keeps the assignment of the rest', () => {
        const current = [assignment({ type: 'not_work', project_id: null })];
        const result = assignSelection(
            [{ activityId: 'a', ...span(10, 20) }],
            segments,
            current,
            target
        );
        expect(result.assignments).toEqual([
            assignment({ type: 'not_work', project_id: null, end: iso(10) }),
            assignment({ type: 'not_work', project_id: null, start: iso(20) }),
            assignment({ start: iso(10), end: iso(20) }),
        ]);
    });

    it('sees activity with idle time in it as one', () => {
        const withIdle = buildSegments(
            [activity('a', 0, 40, 'Code')],
            [{ start: iso(10), end: iso(20) }],
            day.start,
            day.end
        );
        expect(withIdle).toHaveLength(2);
        expect(assignSelection(withIdle, withIdle, [], target).assignments).toEqual([
            assignment({}),
        ]);
    });
});

describe('buildDayLines', () => {
    it('totals each line of a project and counts simultaneous devices once', () => {
        const twoDevices = buildSegments(
            [
                activity('a', 0, 40, 'Code'),
                activity('b', 20, 60, 'Code', 'mini'),
                activity('c', 60, 70, 'Code'),
            ],
            [],
            day.start,
            day.end
        );
        const lines = [line({ id: 'l1' })];
        const classified = classifySegments(twoDevices, {
            ...empty,
            lines,
            assignments: [
                assignment({ activity_id: 'a' }),
                assignment({ activity_id: 'b' }),
                assignment({ activity_id: 'c', activity_line_id: 'l1' }),
            ],
        });
        const result = buildDayLines(classified, lines, []);
        // The extra line is stored and the default line isn't, but the default line goes first
        expect(result.map((l) => [l.key, l.seconds])).toEqual([
            [defaultLineKey('p1', null), 60 * 60],
            ['line:l1', 10 * 60],
        ]);
    });

    it('notices activity that was added after logging', () => {
        const classified = classifySegments(segments, {
            ...empty,
            assignments: [assignment({})],
        });
        const logged = (seconds: number) =>
            buildDayLines(
                classified,
                [line({ is_default: true, logged_seconds: seconds, time_entry_ids: ['e'] })],
                [entry('e', 0, 40)]
            )[0]!;
        expect(logged(40 * 60).status).toBe('logged');
        expect(logged(28 * 60).status).toBe('changed');
        expect(logged(40 * 60).entries).toHaveLength(1);
    });
});

describe('planEntries', () => {
    const work = [span(0, 20), span(22, 40), span(60, 80)];
    const seconds = unionSeconds(work);

    it('puts the day total in the first free time that fits', () => {
        expect(planEntries(work, seconds, 'total', [], day)).toEqual([span(0, 58)]);
        expect(planEntries(work, seconds, 'total', [span(10, 30)], day)).toEqual([span(30, 88)]);
    });

    it('goes before the first activity when the rest of the day is full', () => {
        const taken = [{ start: ms(10), end: day.end }];
        expect(planEntries(work, seconds, 'total', taken, day)).toEqual([span(-58, 0)]);
    });

    it('follows the work blocks and leaves out taken time', () => {
        expect(planEntries(work, seconds, 'blocks', [span(10, 15)], day)).toEqual([
            span(0, 10),
            span(15, 40),
            span(60, 80),
        ]);
    });
});

describe('diffEntries', () => {
    it('reuses overlapping entries, creates new ones and removes the rest', () => {
        const current = [
            { id: 'x', ...span(0, 20) },
            { id: 'y', ...span(60, 80) },
        ];
        expect(diffEntries(current, [span(0, 25), span(30, 40), span(60, 80)])).toEqual({
            update: [
                { id: 'x', span: span(0, 25) },
                { id: 'y', span: span(60, 80) },
            ],
            create: [span(30, 40)],
            remove: [],
        });
        expect(diffEntries(current, [span(0, 40)]).remove).toEqual(['y']);
        // Moved to another time: still the same entry
        expect(diffEntries([current[0]!], [span(90, 95)])).toEqual({
            update: [{ id: 'x', span: span(90, 95) }],
            create: [],
            remove: [],
        });
    });
});

describe('buildStrip', () => {
    it('joins activity of the same project and splits the strip for simultaneous devices', () => {
        const strip = buildStrip(
            classifySegments(
                buildSegments(
                    [
                        activity('a', 0, 10, 'Code'),
                        activity('b', 10, 20, 'Slack'),
                        activity('c', 15, 18, 'Mail', 'mini'),
                        activity('d', 30, 40, 'Mail', 'mini'),
                    ],
                    [],
                    day.start,
                    day.end
                ),
                empty
            )
        );
        expect(strip.map((run) => [run.start, run.end, run.column, run.columns])).toEqual([
            [ms(0), ms(20), 0, 2],
            [ms(15), ms(18), 1, 2],
            [ms(30), ms(40), 0, 1],
        ]);
    });
});
