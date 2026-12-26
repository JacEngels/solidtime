import { useQuery, useQueryClient } from '@tanstack/vue-query';
import { computed, onScopeDispose, ref, type Ref } from 'vue';
import {
    api,
    type ActivityAssignment,
    type ActivityLine,
    type ActivityRule,
    type ActivityRuleBody,
    type Project,
    type TimeEntry,
    type UpdateActivityLineBody,
} from '@/packages/api/src';
import {
    assignSelection,
    buildDayLines,
    classifySegments,
    diffEntries,
    lineKeyOf,
    planEntries,
    type AssignTarget,
    type DayEntry,
    type DayLine,
    type DaySegment,
    type EntryMode,
} from '@/packages/ui/src/Activity/activityDay';
import type { ruleDraftForGroup } from '@/packages/ui/src/Activity/activityRules';
import type { ActivitySegment, Span } from '@/packages/ui/src/Activity/activityTimeline';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import { errorMessage, rulesKey } from '@/utils/useActivity';
import { useNotificationsStore } from '@/utils/notification';
import { getCurrentMembershipId, getCurrentOrganizationId } from '@/utils/useUser';

/** Delay before a typed description is saved */
const SAVE_DELAY_MS = 800;

type RuleDraft = ReturnType<typeof ruleDraftForGroup>;

/** The last assignment, shown with an undo button */
export interface AssignResult {
    seconds: number;
    target: AssignTarget;
    /** Rules that were saved in the same step */
    rules: number;
    undo: () => Promise<void>;
}

/**
 * A day of activity with the project of each segment and the work per project, and the
 * actions on it: assigning activity, describing the work and turning it into time entries.
 */
export function useActivityDay(options: {
    /** Day in the timezone of the user (Y-m-d) */
    date: Ref<string>;
    day: Ref<Span>;
    startIso: Ref<string>;
    endIso: Ref<string>;
    segments: Ref<ActivitySegment[]>;
    rules: Ref<ActivityRule[]>;
    timeEntries: Ref<TimeEntry[]>;
    projects: Ref<Project[]>;
    /** Used for lines without a choice of their own */
    defaultMode: Ref<EntryMode>;
}) {
    const queryClient = useQueryClient();
    const { addNotification } = useNotificationsStore();
    const organization = getCurrentOrganizationId()!;
    const params = { organization };

    const assignmentsKey = computed(() => [
        'activity',
        'assignments',
        organization,
        options.startIso.value,
        options.endIso.value,
    ]);
    const linesKeyOf = (date: string) => ['activity', 'lines', organization, date];

    const assignmentsQuery = useQuery({
        queryKey: assignmentsKey,
        queryFn: async () =>
            (
                await api.getMyActivityAssignments({
                    params,
                    queries: { start: options.startIso.value, end: options.endIso.value },
                })
            ).data,
    });
    const linesQuery = useQuery({
        queryKey: computed(() => linesKeyOf(options.date.value)),
        queryFn: async () =>
            (await api.getMyActivityLines({ params, queries: { date: options.date.value } })).data,
    });
    const assignments = computed(() => assignmentsQuery.data.value ?? []);
    const lines = computed(() => linesQuery.data.value ?? []);
    const isReady = computed(
        () => !assignmentsQuery.isPending.value && !linesQuery.isPending.value
    );

    const entries = computed<DayEntry[]>(() =>
        options.timeEntries.value
            .map((entry) => ({
                id: entry.id,
                projectId: entry.project_id,
                description: entry.description ?? '',
                isBreak: entry.type === 'break',
                isRunning: entry.end === null,
                start: Date.parse(entry.start),
                end: entry.end ? Date.parse(entry.end) : Date.now(),
            }))
            .filter(
                (entry) =>
                    entry.end > options.day.value.start && entry.start < options.day.value.end
            )
    );
    // Time entries that were made from activity stand for a day total, not for the time they
    // are at; only the others tell what the activity at that time was
    const manualEntries = computed(() => {
        const linked = new Set(lines.value.flatMap((line) => line.time_entry_ids));
        return entries.value.filter((entry) => !linked.has(entry.id));
    });

    const daySegments = computed<DaySegment[]>(() =>
        isReady.value
            ? classifySegments(options.segments.value, {
                  assignments: assignments.value,
                  rules: options.rules.value,
                  lines: lines.value,
                  entries: manualEntries.value,
              })
            : []
    );
    const dayLines = computed(() => buildDayLines(daySegments.value, lines.value, entries.value));

    // Saving happens one request at a time, so an undo or a second change can't overtake
    // the first, and a default line is created only once
    let queue: Promise<unknown> = Promise.resolve();
    function enqueue<T>(task: () => Promise<T>): Promise<T> {
        const result = queue.then(task);
        queue = result.catch(() => undefined);
        return result;
    }

    function reportError(title: string, error: unknown) {
        addNotification('error', title, errorMessage(error));
    }

    // Assignments
    /** Shows the new assignments at once and saves them */
    async function replaceAssignments(activityIds: string[], next: ActivityAssignment[]) {
        const key = assignmentsKey.value;
        await queryClient.cancelQueries({ queryKey: key });
        const ids = new Set(activityIds);
        queryClient.setQueryData<ActivityAssignment[]>(key, (current) => [
            ...(current ?? []).filter((assignment) => !ids.has(assignment.activity_id)),
            ...next,
        ]);
        try {
            await enqueue(() =>
                api.replaceMyActivityAssignments(
                    { activity_ids: activityIds, assignments: next },
                    { params }
                )
            );
        } catch (error) {
            await queryClient.invalidateQueries({ queryKey: key });
            throw error;
        }
    }

    /** Saves a rule per draft; a rule with the same conditions gets the new project */
    async function saveRules(drafts: RuleDraft[], projectId: string): Promise<() => Promise<void>> {
        const undos: (() => Promise<unknown>)[] = [];
        const undo = async () => {
            for (const step of undos.reverse()) await step();
            await queryClient.invalidateQueries({ queryKey: rulesKey(organization) });
        };
        const same = (a: string | null, b: string | null) =>
            (a ?? '').toLowerCase() === (b ?? '').toLowerCase();
        try {
            for (const draft of drafts) {
                const existing = options.rules.value.find(
                    (rule) =>
                        same(rule.app_pattern, draft.app_pattern) &&
                        same(rule.title_pattern, draft.title_pattern) &&
                        same(rule.url_pattern, draft.url_pattern)
                );
                if (existing) {
                    const ruleParams = { ...params, activityRule: existing.id };
                    const changed = existing.project_id !== projectId;
                    const body: ActivityRuleBody = {
                        ...existing,
                        project_id: projectId,
                        // The task and description belong to the previous project
                        ...(changed ? { task_id: null, description: null } : {}),
                    };
                    await api.updateMyActivityRule(body, { params: ruleParams });
                    undos.push(() => api.updateMyActivityRule(existing, { params: ruleParams }));
                } else {
                    const { data } = await api.createMyActivityRule(
                        { ...draft, project_id: projectId },
                        { params }
                    );
                    undos.push(() =>
                        api.deleteMyActivityRule(undefined, {
                            params: { ...params, activityRule: data.id },
                        })
                    );
                }
            }
        } catch (error) {
            await undo();
            throw error;
        }
        await queryClient.invalidateQueries({ queryKey: rulesKey(organization) });
        return undo;
    }

    /**
     * Gives the selected activity a project (or marks it as not work). With separateLine it
     * goes to a new line of the project, with its own description and time entry.
     */
    async function assign(
        selection: DaySegment[],
        target: AssignTarget,
        extra: { separateLine?: boolean; rules?: RuleDraft[]; seconds: number }
    ): Promise<AssignResult | null> {
        const undos: (() => Promise<unknown>)[] = [];
        const undo = async () => {
            try {
                for (const step of [...undos].reverse()) await step();
            } catch (error) {
                reportError('Failed to undo', error);
                await queryClient.invalidateQueries({ queryKey: ['activity'] });
            }
        };
        const date = options.date.value;
        try {
            const finalTarget = { ...target };
            if (extra.separateLine && target.project_id) {
                const line = await addLine(target.project_id);
                if (!line) return null;
                finalTarget.activity_line_id = line.id;
                undos.push(() => removeLine(line.id, date));
            }
            if (extra.rules?.length && target.project_id) {
                undos.push(await saveRules(extra.rules, target.project_id));
            }
            const change = assignSelection(
                selection,
                options.segments.value,
                assignments.value,
                finalTarget
            );
            const ids = new Set(change.activity_ids);
            const previous = assignments.value.filter((item) => ids.has(item.activity_id));
            await replaceAssignments(change.activity_ids, change.assignments);
            undos.push(() => replaceAssignments(change.activity_ids, previous));
            return {
                seconds: extra.seconds,
                target: finalTarget,
                rules: extra.rules?.length ?? 0,
                undo,
            };
        } catch (error) {
            reportError('Failed to assign activity', error);
            await undo();
            return null;
        }
    }

    // Lines
    function storeLine(date: string, line: ActivityLine) {
        queryClient.setQueryData<ActivityLine[]>(linesKeyOf(date), (current) => {
            const list = current ?? [];
            return list.some((item) => item.id === line.id)
                ? list.map((item) => (item.id === line.id ? line : item))
                : [...list, line];
        });
    }

    /** Changes a line; a default line that isn't stored yet is created */
    function saveLine(
        target: Pick<DayLine, 'key' | 'projectId' | 'taskId'>,
        changes: UpdateActivityLineBody,
        date = options.date.value
    ): Promise<ActivityLine> {
        return enqueue(async () => {
            const key = linesKeyOf(date);
            await queryClient.cancelQueries({ queryKey: key });
            let line = (queryClient.getQueryData<ActivityLine[]>(key) ?? []).find(
                (item) => lineKeyOf(item) === target.key
            );
            if (!line) {
                line = (
                    await api.createMyActivityLine(
                        {
                            project_id: target.projectId,
                            task_id: target.taskId,
                            date,
                            is_default: true,
                        },
                        { params }
                    )
                ).data;
            }
            const { data } = await api.updateMyActivityLine(changes, {
                params: { ...params, activityLine: line.id },
            });
            storeLine(date, data);
            return data;
        });
    }

    async function addLine(projectId: string): Promise<ActivityLine | null> {
        const date = options.date.value;
        try {
            const { data } = await enqueue(() =>
                api.createMyActivityLine(
                    { project_id: projectId, date, is_default: false },
                    { params }
                )
            );
            storeLine(date, data);
            return data;
        } catch (error) {
            reportError('Failed to add an entry', error);
            return null;
        }
    }

    /** Deletes a line; its activity goes back to the default line of the project */
    async function removeLine(id: string, date = options.date.value) {
        try {
            await enqueue(() =>
                api.deleteMyActivityLine(undefined, { params: { ...params, activityLine: id } })
            );
            queryClient.setQueryData<ActivityLine[]>(linesKeyOf(date), (current) =>
                (current ?? []).filter((line) => line.id !== id)
            );
            await queryClient.invalidateQueries({ queryKey: ['activity', 'assignments'] });
        } catch (error) {
            reportError('Failed to remove the entry', error);
        }
    }

    // Descriptions are kept here while typing and saved shortly after
    const drafts = ref(new Map<string, string>());
    const pending = new Map<string, { timer: number; save: () => Promise<void> }>();
    const draftKey = (key: string) => `${options.date.value}|${key}`;

    function descriptionOf(line: DayLine): string {
        return (
            drafts.value.get(draftKey(line.key)) ??
            line.line?.description ??
            line.rule?.description ??
            ''
        );
    }

    function setDescription(line: DayLine, value: string) {
        const key = draftKey(line.key);
        const date = options.date.value;
        drafts.value.set(key, value);
        const waiting = pending.get(key);
        if (waiting) window.clearTimeout(waiting.timer);
        const save = async () => {
            pending.delete(key);
            try {
                await saveLine(line, { description: value }, date);
                if (drafts.value.get(key) === value) drafts.value.delete(key);
            } catch (error) {
                // The text stays in the field, so nothing is lost
                reportError('Failed to save the description', error);
                throw error;
            }
        };
        const timer = window.setTimeout(() => save().catch(() => undefined), SAVE_DELAY_MS);
        pending.set(key, { timer, save });
    }

    async function flushDescription(key: string) {
        const waiting = pending.get(key);
        if (!waiting) return;
        window.clearTimeout(waiting.timer);
        await waiting.save();
    }
    onScopeDispose(() => {
        for (const key of [...pending.keys()]) flushDescription(key).catch(() => undefined);
    });

    async function setMode(line: DayLine, mode: EntryMode) {
        try {
            await saveLine(line, { entry_mode: mode });
        } catch (error) {
            reportError('Failed to save the choice', error);
        }
    }
    const modeOf = (line: DayLine): EntryMode => line.line?.entry_mode ?? options.defaultMode.value;

    // Logging
    /** Lines that can be logged or updated now, with the time entries they would get */
    const plan = computed(() => {
        const day = options.day.value;
        const ready = dayLines.value
            .filter(
                (line) => line.status !== 'logged' && line.seconds > 0 && descriptionOf(line).trim()
            )
            .sort((a, b) => a.segments[0]!.start - b.segments[0]!.start);
        let taken: (Span & { id?: string })[] = entries.value.map((entry) => ({
            ...entry,
            // A running timer takes the rest of the day
            end: entry.isRunning ? day.end : entry.end,
        }));
        const result = new Map<string, Span[]>();
        for (const line of ready) {
            const own = new Set(line.entries.map((entry) => entry.id));
            taken = taken.filter((span) => !span.id || !own.has(span.id));
            const spans = planLine(line, taken, day);
            taken.push(...spans);
            result.set(line.key, spans);
        }
        return result;
    });

    function planLine(line: DayLine, taken: Span[], day: Span): Span[] {
        const mode = modeOf(line);
        const [entry] = line.entries;
        if (mode === 'total' && entry && line.entries.length === 1) {
            // An entry that is updated stays where it is when there is room
            const span = { start: entry.start, end: entry.start + line.seconds * 1000 };
            if (
                span.end <= day.end &&
                !taken.some((other) => other.start < span.end && other.end > span.start)
            ) {
                return [span];
            }
        }
        return planEntries(line.segments, line.seconds, mode, taken, day);
    }

    const utc = (ms: number) => getDayJsInstance().utc(ms).format();
    const busyLines = ref(new Set<string>());

    async function refreshTimeEntries() {
        await Promise.all([
            queryClient.invalidateQueries({ queryKey: ['timeEntries'] }),
            queryClient.invalidateQueries({ queryKey: ['goals'] }),
        ]);
    }

    /** What to log, as it was when the user clicked: the page can change while requests run */
    interface LogItem {
        line: DayLine;
        spans: Span[];
        description: string;
        date: string;
        draft: string;
        /** Current time entries of the line */
        timeEntries: TimeEntry[];
    }

    /** Creates the time entries of a line, or updates them when it was logged before */
    async function writeEntries({ line, spans, description, date, draft, timeEntries }: LogItem) {
        await flushDescription(draft);
        const project = options.projects.value.find((p) => p.id === line.projectId);
        const { update, create, remove } = diffEntries(line.entries, spans);
        const created: string[] = [];
        const entryParams = (id: string) => ({ params: { ...params, timeEntry: id } });
        try {
            for (const id of remove) await api.deleteTimeEntry(undefined, entryParams(id));
            for (const { id, span } of update) {
                const entry = timeEntries.find((item) => item.id === id)!;
                await api.updateTimeEntry(
                    { ...entry, description, start: utc(span.start), end: utc(span.end) },
                    entryParams(id)
                );
            }
            for (const span of create) {
                const { data } = await api.createTimeEntry(
                    {
                        member_id: getCurrentMembershipId()!,
                        project_id: line.projectId,
                        task_id: line.taskId,
                        description,
                        billable: line.rule?.billable ?? project?.is_billable ?? false,
                        tags: [],
                        type: 'work',
                        start: utc(span.start),
                        end: utc(span.end),
                    },
                    { params }
                );
                created.push(data.id);
            }
            await saveLine(
                line,
                {
                    description,
                    time_entry_ids: [...update.map(({ id }) => id), ...created],
                    logged_seconds: line.seconds,
                },
                date
            );
        } catch (error) {
            // Without the link to the line the entries would be logged again next time
            for (const id of created) {
                await api.deleteTimeEntry(undefined, entryParams(id)).catch(() => undefined);
            }
            throw error;
        }
    }

    async function whileBusy(keys: string[], title: string, task: () => Promise<void>) {
        if (keys.some((key) => busyLines.value.has(key))) return false;
        busyLines.value = new Set([...busyLines.value, ...keys]);
        try {
            await task();
            return true;
        } catch (error) {
            reportError(title, error);
            await queryClient.invalidateQueries({ queryKey: ['activity', 'lines'] });
            return false;
        } finally {
            await refreshTimeEntries();
            busyLines.value = new Set([...busyLines.value].filter((key) => !keys.includes(key)));
        }
    }

    /** Logs (or updates) the given lines as planned */
    function log(keys: string[]): Promise<boolean> {
        const planned = plan.value;
        const items = dayLines.value
            .filter((line) => keys.includes(line.key) && planned.get(line.key)?.length)
            .map((line): LogItem => ({
                line,
                spans: planned.get(line.key)!,
                description: descriptionOf(line).trim(),
                date: options.date.value,
                draft: draftKey(line.key),
                timeEntries: options.timeEntries.value,
            }));
        return whileBusy(
            items.map(({ line }) => line.key),
            'Failed to log time',
            async () => {
                for (const item of items) await writeEntries(item);
            }
        );
    }

    /** Deletes the time entries of a line, so it can be logged again */
    function undoLog(line: DayLine): Promise<boolean> {
        const date = options.date.value;
        return whileBusy([line.key], 'Failed to undo', async () => {
            for (const id of line.line?.time_entry_ids ?? []) {
                await api.deleteTimeEntry(undefined, { params: { ...params, timeEntry: id } });
            }
            await saveLine(line, { time_entry_ids: [], logged_seconds: null }, date);
        });
    }

    return {
        isReady,
        daySegments,
        dayLines,
        entries,
        manualEntries,
        assign,
        addLine,
        removeLine,
        descriptionOf,
        setDescription,
        modeOf,
        setMode,
        plan,
        busyLines,
        log,
        undoLog,
    };
}
