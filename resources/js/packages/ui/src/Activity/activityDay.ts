/**
 * Pure helpers that turn a day of activity into work per project: which segment belongs to
 * which project (assignments, rules and existing time entries), the totals per line, and
 * where the time entries of a line go in the day.
 */
import { byPriority, ruleMatches, type MatchRule } from './activityRules';
import {
    clipSegments,
    mergeIntervals,
    mergeIntoSpans,
    subtractIntervals,
    unionSeconds,
    type ActivitySegment,
    type Span,
} from './activityTimeline';

const MINUTE = 60_000;
/** Pauses up to this long don't split a block of work */
export const BLOCK_GAP_MS = 5 * MINUTE;

export type EntryMode = 'total' | 'blocks';

/** Assignment of (a part of) an activity; null start or end means that of the activity */
export type AssignmentData = {
    activity_id: string;
    start: string | null;
    end: string | null;
    type: 'project' | 'not_work' | 'unassigned';
    project_id: string | null;
    activity_line_id: string | null;
};

/** Work on a project on one day; a project can have several lines */
export interface LineData {
    id: string;
    project_id: string;
    task_id: string | null;
    is_default: boolean;
    description: string | null;
    entry_mode: EntryMode | null;
    logged_seconds: number | null;
    time_entry_ids: string[];
}

export interface DayEntry extends Span {
    id: string;
    projectId: string | null;
    description: string;
    isBreak: boolean;
    isRunning: boolean;
}

export type SegmentTarget =
    | { kind: 'unassigned' }
    | { kind: 'not_work' }
    /** Already in a time entry that was not made from activity */
    | { kind: 'entry'; entryId: string; projectId: string | null }
    | {
          kind: 'line';
          lineKey: string;
          projectId: string;
          taskId: string | null;
          rule: MatchRule | null;
      };

export interface DaySegment extends ActivitySegment {
    target: SegmentTarget;
}

/** Key of the line with the activity of a project that isn't in a specific line */
export function defaultLineKey(projectId: string, taskId: string | null): string {
    return `default:${projectId}:${taskId ?? ''}`;
}

export function lineKeyOf(line: LineData): string {
    return line.is_default ? defaultLineKey(line.project_id, line.task_id) : `line:${line.id}`;
}

function edge(time: string | null, fallback: number): number {
    return time === null ? fallback : Date.parse(time);
}

/**
 * Splits the segments where their project changes and adds the project. Time entries that
 * were not made from activity win, then assignments by hand, then rules.
 */
export function classifySegments(
    segments: ActivitySegment[],
    context: {
        assignments: AssignmentData[];
        rules: MatchRule[];
        lines: LineData[];
        /** Time entries of the day that were not made from activity */
        entries: DayEntry[];
    }
): DaySegment[] {
    const assignmentsByActivity = new Map<string, AssignmentData[]>();
    for (const assignment of context.assignments) {
        const list = assignmentsByActivity.get(assignment.activity_id) ?? [];
        list.push(assignment);
        assignmentsByActivity.set(assignment.activity_id, list);
    }
    const linesById = new Map(context.lines.map((line) => [line.id, line]));
    const rules = byPriority(context.rules.filter((rule) => rule.project_id !== null));
    const result: DaySegment[] = [];

    function targetOf(assignment: AssignmentData): SegmentTarget {
        if (assignment.type === 'not_work') return { kind: 'not_work' };
        if (assignment.type === 'unassigned' || !assignment.project_id) {
            return { kind: 'unassigned' };
        }
        const line = assignment.activity_line_id
            ? linesById.get(assignment.activity_line_id)
            : undefined;
        return {
            kind: 'line',
            lineKey: line ? lineKeyOf(line) : defaultLineKey(assignment.project_id, null),
            projectId: assignment.project_id,
            taskId: line?.task_id ?? null,
            rule: null,
        };
    }

    for (const segment of segments) {
        let open: Span[] = [{ start: segment.start, end: segment.end }];
        /** Gives the part of the segment that is still open within the span this target */
        const take = (span: Span, target: SegmentTarget) => {
            for (const part of clipSegments(open, span)) {
                result.push({ ...segment, ...part, target });
            }
            open = open.flatMap((part) =>
                subtractIntervals(part.start, part.end, [[span.start, span.end]]).map(
                    ([start, end]) => ({ start, end })
                )
            );
        };
        for (const entry of context.entries) {
            if (entry.start >= segment.end || entry.end <= segment.start) continue;
            take(
                entry,
                entry.isBreak
                    ? { kind: 'not_work' }
                    : { kind: 'entry', entryId: entry.id, projectId: entry.projectId }
            );
        }
        for (const assignment of assignmentsByActivity.get(segment.activityId) ?? []) {
            take(
                {
                    start: edge(assignment.start, -Infinity),
                    end: edge(assignment.end, Infinity),
                },
                targetOf(assignment)
            );
        }
        if (!open.length) continue;
        const rule = rules.find((candidate) => ruleMatches(candidate, segment));
        take(
            segment,
            rule
                ? {
                      kind: 'line',
                      lineKey: defaultLineKey(rule.project_id!, rule.task_id),
                      projectId: rule.project_id!,
                      taskId: rule.task_id,
                      rule,
                  }
                : { kind: 'unassigned' }
        );
    }
    return result.sort((a, b) => a.start - b.start);
}

export type AssignTarget = Pick<AssignmentData, 'type' | 'project_id' | 'activity_line_id'>;

function toIso(ms: number): string | null {
    return Number.isFinite(ms) ? new Date(ms).toISOString().replace(/\.\d+Z$/, 'Z') : null;
}

/**
 * New assignments for the activities of the selection: the selected time gets the target,
 * other parts keep their assignment. Activity that is selected from its start (or until its
 * end) stays assigned when it still grows.
 */
export function assignSelection(
    selection: (Span & { activityId: string })[],
    /** All segments of the day */
    segments: (Span & { activityId: string })[],
    current: AssignmentData[],
    target: AssignTarget
): { activity_ids: string[]; assignments: AssignmentData[] } {
    const selectedByActivity = groupBy(selection);
    const allByActivity = groupBy(segments);
    const currentByActivity = groupBy(
        current.map((assignment) => ({ ...assignment, activityId: assignment.activity_id }))
    );
    const assignments: AssignmentData[] = [];

    for (const [activityId, parts] of selectedByActivity) {
        const all = allByActivity.get(activityId) ?? parts;
        const first = Math.min(...all.map((part) => part.start));
        const last = Math.max(...all.map((part) => part.end));
        const spans: [number, number][] = [];
        for (const [start, end] of mergeIntervals(parts.map((part) => [part.start, part.end]))) {
            const previous = spans[spans.length - 1];
            // Only idle time in between: one assignment
            if (previous && !all.some((part) => part.start < start && part.end > previous[1])) {
                previous[1] = end;
            } else {
                spans.push([start, end]);
            }
        }
        const open = spans.map(([start, end]): [number, number] => [
            start <= first ? -Infinity : start,
            end >= last ? Infinity : end,
        ]);
        for (const assignment of currentByActivity.get(activityId) ?? []) {
            const kept = subtractIntervals(
                edge(assignment.start, -Infinity),
                edge(assignment.end, Infinity),
                open
            );
            for (const [start, end] of kept) {
                const { activityId: _, ...data } = assignment;
                assignments.push({ ...data, start: toIso(start), end: toIso(end) });
            }
        }
        for (const [start, end] of open) {
            assignments.push({
                activity_id: activityId,
                start: toIso(start),
                end: toIso(end),
                ...target,
            });
        }
    }
    return { activity_ids: [...selectedByActivity.keys()], assignments };
}

function groupBy<T extends { activityId: string }>(items: T[]): Map<string, T[]> {
    const groups = new Map<string, T[]>();
    for (const item of items) {
        const group = groups.get(item.activityId);
        if (group) group.push(item);
        else groups.set(item.activityId, [item]);
    }
    return groups;
}

/** Whole minutes, so what is shown is what is logged; at least one minute */
export function roundToMinute(seconds: number): number {
    return seconds > 0 ? Math.max(60, Math.round(seconds / 60) * 60) : 0;
}

export type LineStatus = 'open' | 'logged' | 'changed';

export interface DayLine {
    key: string;
    projectId: string;
    taskId: string | null;
    /** The stored line; a default line is stored when something is filled in */
    line: LineData | null;
    /** Activity in whole minutes */
    seconds: number;
    segments: DaySegment[];
    /** Rule with a description or billable setting for this line */
    rule: MatchRule | null;
    /** Time entries made from this line */
    entries: DayEntry[];
    status: LineStatus;
}

/** Lines with activity, plus stored lines that were added by hand or have time entries */
export function buildDayLines(
    segments: DaySegment[],
    lines: LineData[],
    entries: DayEntry[]
): DayLine[] {
    const result = new Map<string, DayLine>();
    const entriesById = new Map(entries.map((entry) => [entry.id, entry]));
    const stored = new Map(lines.map((line) => [lineKeyOf(line), line]));

    function lineFor(key: string, projectId: string, taskId: string | null): DayLine {
        let dayLine = result.get(key);
        if (!dayLine) {
            const line = stored.get(key) ?? null;
            dayLine = {
                key,
                projectId,
                taskId,
                line,
                seconds: 0,
                segments: [],
                rule: null,
                entries: (line?.time_entry_ids ?? [])
                    .map((id) => entriesById.get(id))
                    .filter((entry): entry is DayEntry => entry !== undefined)
                    .sort((a, b) => a.start - b.start),
                status: 'open',
            };
            result.set(key, dayLine);
        }
        return dayLine;
    }

    for (const line of lines) {
        if (!line.is_default || line.time_entry_ids.length) {
            lineFor(lineKeyOf(line), line.project_id, line.task_id);
        }
    }
    for (const segment of segments) {
        const target = segment.target;
        if (target.kind !== 'line') continue;
        const dayLine = lineFor(target.lineKey, target.projectId, target.taskId);
        dayLine.segments.push(segment);
        if (!dayLine.rule && target.rule && target.rule.description) dayLine.rule = target.rule;
    }
    for (const dayLine of result.values()) {
        dayLine.seconds = roundToMinute(unionSeconds(dayLine.segments));
        dayLine.rule ??= dayLine.segments.reduce<MatchRule | null>(
            (rule, { target }) => rule ?? (target.kind === 'line' ? target.rule : null),
            null
        );
        if (dayLine.line?.time_entry_ids.length) {
            dayLine.status = dayLine.line.logged_seconds === dayLine.seconds ? 'logged' : 'changed';
        }
    }
    // The first entry of a project stays first; extra ones follow in the order they were added
    const isExtra = (dayLine: DayLine) => Number(dayLine.line?.is_default === false);
    return [...result.values()].sort((a, b) => isExtra(a) - isExtra(b));
}

/** Blocks of work of a line in whole minutes, not overlapping each other */
export function workBlocks(segments: Span[]): Span[] {
    const blocks = mergeIntoSpans(segments, BLOCK_GAP_MS).map((span) => ({
        start: Math.floor(span.start / MINUTE) * MINUTE,
        end: Math.ceil(span.end / MINUTE) * MINUTE,
    }));
    return mergeIntoSpans(blocks);
}

/**
 * Time entries for a line. "total" gives one entry with the exact day total in the first
 * free time from the first activity on; "blocks" follows when the work was done, leaving
 * out time that is taken.
 */
export function planEntries(
    segments: Span[],
    seconds: number,
    mode: EntryMode,
    taken: Span[],
    day: Span
): Span[] {
    if (!segments.length || seconds <= 0) return [];
    const holes = mergeIntervals(taken.map((span) => [span.start, span.end]));
    const blocks = workBlocks(segments);
    if (mode === 'blocks') {
        return blocks
            .flatMap((block) => subtractIntervals(block.start, block.end, holes))
            .filter(([start, end]) => end - start >= MINUTE)
            .map(([start, end]) => ({ start, end }));
    }
    const duration = seconds * 1000;
    const from = blocks[0]!.start;
    const fits = ([start, end]: [number, number]) => end - start >= duration;
    const after = subtractIntervals(from, day.end, holes).find(fits);
    if (after) return [{ start: after[0], end: after[0] + duration }];
    // No room later on the day: as close as possible before the first activity
    const before = subtractIntervals(day.start, from, holes).reverse().find(fits);
    if (before) return [{ start: before[1] - duration, end: before[1] }];
    const start = Math.max(day.start, Math.min(from, day.end - duration));
    return [{ start, end: start + duration }];
}

/**
 * How to turn the current time entries of a line into the planned ones, reusing entries so
 * their tags and other changes by the user are kept.
 */
export function diffEntries(
    current: (Span & { id: string })[],
    planned: Span[]
): { update: { id: string; span: Span }[]; create: Span[]; remove: string[] } {
    const left = [...current];
    const update: { id: string; span: Span }[] = [];
    let open: Span[] = [];
    for (const span of planned) {
        const index = left.findIndex((entry) => entry.start < span.end && entry.end > span.start);
        if (index === -1) open.push(span);
        else update.push({ id: left.splice(index, 1)[0]!.id, span });
    }
    open = open.filter((span) => {
        const entry = left.shift();
        if (entry) update.push({ id: entry.id, span });
        return !entry;
    });
    return { update, create: open, remove: left.map((entry) => entry.id) };
}

export interface StripRun extends Span {
    /** What it belongs to: a project, not work or nothing */
    target: SegmentTarget;
    deviceId: string;
    /** Column of the device where several devices were active at the same time */
    column: number;
    columns: number;
}

function targetKey(target: SegmentTarget): string {
    return target.kind === 'line' || target.kind === 'entry'
        ? `project:${target.projectId ?? ''}`
        : target.kind;
}

/** Runs of activity with the same project per device, for the colour strip */
export function buildStrip(segments: DaySegment[], maxGapMs = 30_000): StripRun[] {
    const devices = [...new Set(segments.map((segment) => segment.deviceId))].sort();
    const runs: StripRun[] = [];
    const lastOfDevice = new Map<string, StripRun>();
    for (const segment of segments) {
        const last = lastOfDevice.get(segment.deviceId);
        if (
            last &&
            segment.start - last.end <= maxGapMs &&
            targetKey(last.target) === targetKey(segment.target)
        ) {
            last.end = Math.max(last.end, segment.end);
            continue;
        }
        const run: StripRun = {
            start: segment.start,
            end: segment.end,
            target: segment.target,
            deviceId: segment.deviceId,
            column: 0,
            columns: 1,
        };
        runs.push(run);
        lastOfDevice.set(segment.deviceId, run);
    }
    if (devices.length < 2) return runs;
    return runs.map((run) =>
        runs.some(
            (other) =>
                other.deviceId !== run.deviceId && other.start < run.end && other.end > run.start
        )
            ? { ...run, column: devices.indexOf(run.deviceId), columns: devices.length }
            : run
    );
}
