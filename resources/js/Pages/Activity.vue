<script setup lang="ts">
import { computed, nextTick, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useQuery } from '@tanstack/vue-query';
import { useStorage } from '@vueuse/core';
import {
    AdjustmentsHorizontalIcon,
    CheckCircleIcon,
    CheckIcon,
    ChevronDownIcon,
    ComputerDesktopIcon,
    MagnifyingGlassIcon,
    MinusIcon,
    PlusIcon,
    XMarkIcon,
} from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import DateRangeNavigator from '@/packages/ui/src/Input/DateRangeNavigator.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import DangerButton from '@/packages/ui/src/Buttons/DangerButton.vue';
import ConfirmationModal from '@/Components/ConfirmationModal.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import ProjectCreateModal from '@/packages/ui/src/Project/ProjectCreateModal.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuSeparator,
    DropdownMenuTrigger,
    LoadingSpinner,
    Popover,
    PopoverContent,
    PopoverTrigger,
    TimeEntryCreateModal,
    TimeEntryEditModal,
} from '@/packages/ui/src';
import ActivityContextMenu from '@/packages/ui/src/Activity/ActivityContextMenu.vue';
import ActivityProjectCard, {
    type CardLine,
} from '@/packages/ui/src/Activity/ActivityProjectCard.vue';
import ActivityProjectPicker, {
    type PickedProject,
    type PickerProject,
} from '@/packages/ui/src/Activity/ActivityProjectPicker.vue';
import ActivityTimeline, {
    type TimelineEntry,
} from '@/packages/ui/src/Activity/ActivityTimeline.vue';
import ActivityRuleModal, {
    type ActivityRuleDraft,
} from '@/packages/ui/src/Activity/ActivityRuleModal.vue';
import ActivityRulesModal from '@/packages/ui/src/Activity/ActivityRulesModal.vue';
import ActivityTree from '@/packages/ui/src/Activity/ActivityTree.vue';
import { ruleDraftForGroup } from '@/packages/ui/src/Activity/activityRules';
import {
    BLOCK_GAP_MS,
    buildStrip,
    defaultLineKey,
    workBlocks,
    type AssignTarget,
    type DayEntry,
    type DayLine,
    type DaySegment,
    type EntryMode,
    type SegmentTarget,
} from '@/packages/ui/src/Activity/activityDay';
import {
    buildActivityTree,
    buildSegments,
    buildTimelineBlocks,
    clipSegments,
    filterActivityTree,
    indexActivityTree,
    longDuration,
    mergeIntervals,
    mergeIntoSpans,
    shortDuration,
    subtractIntervals,
    unionSeconds,
    uniqueSegments,
    type ActivityNode,
    type Span,
    type TimelineBlock,
} from '@/packages/ui/src/Activity/activityTimeline';
import { getDayJsInstance, getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import { getUserTimezone } from '@/packages/ui/src/utils/settings';
import type {
    ActivityRule,
    ActivityRuleBody,
    Client,
    CreateClientBody,
    CreateProjectBody,
    CreateTimeEntryBody,
    Project,
    TimeEntry,
} from '@/packages/api/src';
import {
    useActivitiesQuery,
    useActivityIconsQuery,
    useActivityRulesQuery,
    useActivitySettingsQuery,
    useDeleteActivityRuleMutation,
    useFetchMissingFavicons,
    useSaveActivityRuleMutation,
} from '@/utils/useActivity';
import { useActivityDay, type AssignResult } from '@/utils/useActivityDay';
import {
    createCalendarQueryKey,
    fetchAllCalendarEntries,
} from '@/utils/useTimeEntriesCalendarQuery';
import { useTimeEntriesMutations } from '@/utils/useTimeEntriesMutations';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useTasksQuery } from '@/utils/useTasksQuery';
import { useClientsQuery } from '@/utils/useClientsQuery';
import { useTagsQuery } from '@/utils/useTagsQuery';
import { useTagsStore } from '@/utils/useTags';
import { useProjectsStore } from '@/utils/useProjects';
import { useClientsStore } from '@/utils/useClients';
import { getCurrentMembershipId, getCurrentOrganizationId } from '@/utils/useUser';
import { isAllowedToPerformPremiumAction } from '@/utils/billing';
import { getOrganizationCurrencyString } from '@/utils/money';
import { canCreateProjects } from '@/utils/permissions';
import { useOrganizationQuery } from '@/utils/useOrganizationQuery';

// Gaps up to this long are bridged when highlighting the selection in the timeline
const HIGHLIGHT_GAP_MS = 60_000;
const NO_PROJECT_COLOR = '#94a3b8';

const { organization } = useOrganizationQuery(getCurrentOrganizationId()!);

// The shown day, as the start of that day in the user's timezone
const initialDate = new URLSearchParams(window.location.search).get('date');
const day = ref(
    (initialDate
        ? getDayJsInstance().tz(`${initialDate}T00:00:00`, getUserTimezone())
        : getLocalizedDayJs()
    ).startOf('day')
);
function utc(ms: number): string {
    return getDayJsInstance().utc(ms).format();
}

const dayStart = computed(() => day.value.valueOf());
const dayEnd = computed(() => day.value.add(1, 'day').valueOf());
// The API wants UTC without milliseconds (Y-m-d\TH:i:s\Z)
const startIso = computed(() => utc(dayStart.value));
const endIso = computed(() => utc(dayEnd.value));
const isToday = computed(() => day.value.isSame(getLocalizedDayJs(), 'day'));

const { settings } = useActivitySettingsQuery();
const { data: activityData, isLoading } = useActivitiesQuery(startIso, endIso);

const { data: timeEntryData, isPending: entriesPending } = useQuery({
    queryKey: computed(() =>
        createCalendarQueryKey(startIso.value, endIso.value, getCurrentOrganizationId())
    ),
    enabled: computed(() => !!getCurrentOrganizationId()),
    queryFn: () =>
        fetchAllCalendarEntries(
            getCurrentOrganizationId() || '',
            getCurrentMembershipId(),
            startIso.value,
            endIso.value
        ),
});
const timeEntries = computed<TimeEntry[]>(() => timeEntryData.value?.data ?? []);

const { projects } = useProjectsQuery();
const { tasks } = useTasksQuery();
const { clients } = useClientsQuery();
const { tags } = useTagsQuery();
const { data: rulesData } = useActivityRulesQuery();
const rules = computed(() => rulesData.value ?? []);

const segments = computed(() =>
    buildSegments(
        activityData.value?.activities ?? [],
        activityData.value?.idle_periods ?? [],
        dayStart.value,
        dayEnd.value
    )
);

const { data: iconsData, isSuccess: iconsLoaded } = useActivityIconsQuery();
const icons = computed(() => iconsData.value ?? {});

// Websites without a favicon get one fetched by the server
const fetchMissingFavicons = useFetchMissingFavicons();
watch(
    [segments, iconsLoaded],
    () => {
        if (!iconsLoaded.value) return;
        const domains = segments.value
            .map((segment) => segment.domain)
            .filter((domain): domain is string => !!domain);
        void fetchMissingFavicons(domains, icons.value);
    },
    { immediate: true }
);

// Preferences, kept in this browser
const ZOOM_LEVELS = [0.5, 1, 2, 4];
const zoom = useStorage('solidtime.activity.zoom', 2);
const defaultMode = useStorage<EntryMode>('solidtime.activity.entry-mode', 'total');
const recentProjectIds = useStorage<string[]>(
    `solidtime.activity.recent-projects.${getCurrentOrganizationId()}`,
    []
);

function changeZoom(step: number) {
    const index = ZOOM_LEVELS.indexOf(zoom.value);
    const next = ZOOM_LEVELS[(index === -1 ? 2 : index) + step];
    if (next) zoom.value = next;
}

const {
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
} = useActivityDay({
    date: computed(() => day.value.format('YYYY-MM-DD')),
    day: computed(() => ({ start: dayStart.value, end: dayEnd.value })),
    startIso,
    endIso,
    segments,
    rules,
    timeEntries,
    projects,
    defaultMode,
});
const loading = computed(() => isLoading.value || !isReady.value || entriesPending.value);

// Projects
const projectsById = computed(
    () => new Map(projects.value.map((project) => [project.id, project]))
);
const clientNames = computed(
    () => new Map(clients.value.map((client) => [client.id, client.name]))
);

function projectInfo(id: string | null) {
    const project = id ? projectsById.value.get(id) : undefined;
    return {
        name: project?.name ?? (id ? 'Unknown project' : 'No project'),
        clientName: project?.client_id ? (clientNames.value.get(project.client_id) ?? null) : null,
        color: project?.color ?? NO_PROJECT_COLOR,
    };
}

function describeTarget(target: SegmentTarget): { label: string; color: string | null } {
    if (target.kind === 'unassigned') return { label: 'Unassigned', color: null };
    if (target.kind === 'not_work') return { label: 'Not work', color: null };
    const { name, clientName, color } = projectInfo(target.projectId);
    return { label: clientName ? `${name} · ${clientName}` : name, color };
}

// Devices. The filter only changes what is shown; totals per project are of all devices
const deviceId = ref<string | null>(null);
const deviceNames = computed(() =>
    Object.fromEntries(
        (activityData.value?.devices ?? []).map((device) => [device.id, device.name])
    )
);
const devices = computed(() =>
    [...new Set(segments.value.map((segment) => segment.deviceId))]
        .map((id) => ({
            id,
            name: deviceNames.value[id] ?? 'Unknown device',
            seconds: unionSeconds(segments.value.filter((segment) => segment.deviceId === id)),
        }))
        .sort((a, b) => b.seconds - a.seconds)
);
watch(devices, (list) => {
    if (deviceId.value && !list.some((device) => device.id === deviceId.value)) {
        deviceId.value = null;
    }
});
const shownSegments = computed(() =>
    deviceId.value
        ? daySegments.value.filter((segment) => segment.deviceId === deviceId.value)
        : daySegments.value
);

// Timeline
const blocks = computed(() => buildTimelineBlocks(shownSegments.value, 30 / zoom.value));
const strip = computed(() => buildStrip(shownSegments.value));
const idle = computed<Span[]>(() => {
    const active = mergeIntervals(shownSegments.value.map(({ start, end }) => [start, end]));
    return mergeIntervals(
        (activityData.value?.idle_periods ?? [])
            .filter((period) => !deviceId.value || period.device_id === deviceId.value)
            .map((period) => [
                Math.max(Date.parse(period.start), dayStart.value),
                Math.min(Date.parse(period.end), dayEnd.value),
            ])
    )
        .flatMap(([start, end]) => subtractIntervals(start, end, active))
        .filter(([start, end]) => end - start >= 60_000)
        .map(([start, end]) => ({ start, end }));
});
const timelineEntries = computed<TimelineEntry[]>(() =>
    entries.value.map((entry) => {
        const { name, color } = projectInfo(entry.projectId);
        return {
            id: entry.id,
            start: entry.start,
            end: entry.end,
            label: entry.description || (entry.projectId ? name : 'No description'),
            color,
        };
    })
);
const plannedEntries = computed<TimelineEntry[]>(() =>
    dayLines.value
        // Lines with changes already show their current time entries
        .filter((line) => line.status === 'open')
        .flatMap((line) =>
            (plan.value.get(line.key) ?? []).map((span) => ({
                ...span,
                id: `${line.key}:${span.start}`,
                label: descriptionOf(line),
                color: projectInfo(line.projectId).color,
            }))
        )
);

// Lists: what is not assigned yet, or everything; within the dragged range
const tab = ref<'unassigned' | 'all'>('unassigned');
const range = ref<Span | null>(null);
const selectedKeys = ref(new Set<string>());
const selectedBlockKeys = ref(new Set<string>());
const search = ref('');

const rangeSegments = computed(() =>
    range.value ? clipSegments(shownSegments.value, range.value) : shownSegments.value
);
const isUnassigned = (segment: DaySegment) => segment.target.kind === 'unassigned';
const unassignedSeconds = computed(() => unionSeconds(rangeSegments.value.filter(isUnassigned)));
const allSeconds = computed(() => unionSeconds(rangeSegments.value));
const scopeSegments = computed(() =>
    tab.value === 'unassigned' ? rangeSegments.value.filter(isUnassigned) : rangeSegments.value
);
const tree = computed(() => buildActivityTree(scopeSegments.value));
const visibleTree = computed(() => filterActivityTree(tree.value, search.value));
const nodeIndex = computed(() => indexActivityTree(tree.value));

function projectOfNode(node: ActivityNode): { name: string; color: string } | null {
    let found: SegmentTarget | null = null;
    for (const { target } of node.segments as DaySegment[]) {
        if (target.kind !== 'line' && target.kind !== 'entry') return null;
        if (found && 'projectId' in found && found.projectId !== target.projectId) return null;
        found = target;
    }
    return found && 'projectId' in found ? projectInfo(found.projectId) : null;
}

// Selection: apps, websites and documents from the list and blocks from the timeline (several
// at once with Cmd, Ctrl or Shift), or else the dragged range. Only what the list shows counts:
// in the unassigned list, activity that already has a project stays where it is.
const selectedNodes = computed(() =>
    [...selectedKeys.value]
        .map((key) => nodeIndex.value.get(key))
        .filter((node) => node !== undefined)
);
const selectedBlocks = computed(() =>
    blocks.value.filter((block) => selectedBlockKeys.value.has(block.key))
);
const hasItemSelection = computed(
    () => selectedNodes.value.length > 0 || selectedBlocks.value.length > 0
);
const selectedSegments = computed<DaySegment[]>(() => {
    if (hasItemSelection.value) {
        return uniqueSegments([
            ...selectedNodes.value.map((node) => node.segments),
            ...selectedBlocks.value.map((block) => clipSegments(scopeSegments.value, block)),
        ]);
    }
    return range.value ? scopeSegments.value : [];
});
/** Activity in a time entry that was made by hand is already logged */
const assignableSegments = computed(() =>
    selectedSegments.value.filter((segment) => segment.target.kind !== 'entry')
);
const hasSelection = computed(() => hasItemSelection.value || range.value !== null);
const selectionSeconds = computed(() => unionSeconds(selectedSegments.value));
const selectionCount = computed(() => selectedNodes.value.length + selectedBlocks.value.length);
const selectionLabel = computed(() => {
    if (!hasItemSelection.value) return `${shortDuration(selectionSeconds.value)} in range`;
    const what =
        selectionCount.value > 1
            ? `${selectionCount.value} items`
            : (selectedNodes.value[0]?.address ??
              selectedNodes.value[0]?.label ??
              selectedBlocks.value[0]!.items[0]!.label);
    return `${what} · ${shortDuration(selectionSeconds.value)}`;
});
const highlighted = computed(() =>
    hasItemSelection.value ? mergeIntoSpans(selectedSegments.value, HIGHLIGHT_GAP_MS) : []
);

function clearItems() {
    selectedKeys.value = new Set();
    selectedBlockKeys.value = new Set();
}
function clearSelection() {
    range.value = null;
    clearItems();
}
watch(day, () => {
    clearSelection();
    result.value = null;
});
watch([tab, deviceId, zoom], clearItems);

function selectRange(span: Span) {
    clearItems();
    range.value = span;
}

function toggled(set: Set<string>, key: string): Set<string> {
    const next = new Set(set);
    if (!next.delete(key)) next.add(key);
    return next;
}

function selectNode(node: ActivityNode, additive: boolean) {
    if (additive) {
        selectedKeys.value = toggled(selectedKeys.value, node.key);
        return;
    }
    const onlyThis = selectionCount.value === 1 && selectedKeys.value.has(node.key);
    clearItems();
    if (!onlyThis) selectedKeys.value = new Set([node.key]);
}

function selectBlock(block: TimelineBlock, additive: boolean) {
    range.value = null;
    if (additive) {
        selectedBlockKeys.value = toggled(selectedBlockKeys.value, block.key);
        return;
    }
    const onlyThis = selectionCount.value === 1 && selectedBlockKeys.value.has(block.key);
    clearItems();
    if (!onlyThis) selectedBlockKeys.value = new Set([block.key]);
}

// Right-click works on the selection, or on the item itself when it isn't selected
function onNodeMenu(node: ActivityNode) {
    if (!selectedKeys.value.has(node.key)) {
        clearItems();
        selectedKeys.value = new Set([node.key]);
    }
}
function onBlockMenu(block: TimelineBlock) {
    if (!selectedBlockKeys.value.has(block.key)) {
        range.value = null;
        clearItems();
        selectedBlockKeys.value = new Set([block.key]);
    }
}
/** Between the rows there is nothing to open a menu for */
function onListMenu(event: MouseEvent) {
    if (!(event.target as HTMLElement).closest('[data-testid=activity_app]')) {
        event.preventDefault();
    }
}
const menuLabel = computed(() => (selectionCount.value > 1 ? `${selectionCount.value} items` : ''));
const canUnassign = computed(() => assignableSegments.value.some((item) => !isUnassigned(item)));

// Assigning
const result = ref<AssignResult | null>(null);
const assignOpen = ref(false);
let resultTimer = 0;

const pickerProjects = computed<PickerProject[]>(() =>
    projects.value
        .filter((project) => !project.is_archived)
        .map((project) => ({
            id: project.id,
            ...projectInfo(project.id),
            lines: dayLines.value
                .filter(
                    (line) =>
                        line.projectId === project.id &&
                        // Time of a task comes from a rule, not from this menu
                        (!line.taskId || line.line?.is_default === false)
                )
                .map((line, index) => ({
                    id: line.line?.is_default === false ? line.line.id : null,
                    label: descriptionOf(line).trim() || `Entry ${index + 1}, no description yet`,
                })),
        }))
        .sort((a, b) => a.name.localeCompare(b.name))
);
/** Rules can be made from apps, websites, URLs and documents, not from times */
const ruleDrafts = computed(() =>
    selectedNodes.value.length && !selectedBlocks.value.length && !range.value
        ? selectedNodes.value.map((node) => ruleDraftForGroup(node))
        : []
);

const cards = ref<Record<string, InstanceType<typeof ActivityProjectCard> | null>>({});

async function assignTo(
    target: AssignTarget,
    extra: { separateLine?: boolean; always?: boolean } = {}
) {
    const selection = assignableSegments.value;
    if (!selection.length) return;
    const drafts = extra.always ? ruleDrafts.value : [];
    assignOpen.value = false;
    if (target.project_id) {
        recentProjectIds.value = [
            target.project_id,
            ...recentProjectIds.value.filter((id) => id !== target.project_id),
        ].slice(0, 5);
    }
    const seconds = unionSeconds(selection);
    clearSelection();
    const assigned = await assign(selection, target, {
        separateLine: extra.separateLine,
        rules: drafts,
        seconds,
    });
    window.clearTimeout(resultTimer);
    result.value = assigned;
    if (!assigned) return;
    resultTimer = window.setTimeout(() => (result.value = null), 12_000);
    if (target.project_id) {
        const lineId = assigned.target.activity_line_id;
        await nextTick();
        // The closing menu gives the focus back first
        window.setTimeout(() => {
            // Don't interrupt someone who is already busy with the next thing
            const isTyping = document.activeElement?.matches('input, textarea');
            if (hasSelection.value || isTyping) return;
            cards.value[target.project_id!]?.focusLine(
                lineId ? `line:${lineId}` : defaultLineKey(target.project_id!, null)
            );
        }, 50);
    }
}

function pickProject(picked: PickedProject) {
    return assignTo(
        { type: 'project', project_id: picked.projectId, activity_line_id: picked.lineId },
        picked
    );
}
const markNotWork = () => assignTo({ type: 'not_work', project_id: null, activity_line_id: null });
const unassign = () => assignTo({ type: 'unassigned', project_id: null, activity_line_id: null });

async function undoAssign() {
    const current = result.value;
    result.value = null;
    await current?.undo();
}
const resultText = computed(() => {
    if (!result.value) return '';
    const { target, seconds } = result.value;
    const time = shortDuration(seconds);
    if (target.type === 'project') return `${time} to ${projectInfo(target.project_id).name}`;
    return target.type === 'not_work' ? `${time} marked as not work` : `${time} unassigned`;
});

// Creating a project from the search text, and assigning to it
const newProject = ref<{ name: string; always: boolean } | null>(null);
function openNewProject(name: string, always: boolean) {
    assignOpen.value = false;
    newProject.value = { name, always };
}
async function createProjectAndAssign(body: CreateProjectBody): Promise<Project | undefined> {
    const always = newProject.value?.always ?? false;
    const project = await createProject(body);
    if (project) {
        await assignTo(
            { type: 'project', project_id: project.id, activity_line_id: null },
            { always }
        );
    }
    return project;
}

// Work per project
interface ProjectCard {
    projectId: string | null;
    name: string;
    clientName: string | null;
    color: string;
    seconds: number;
    lines: CardLine[];
    entries: DayEntry[];
    isDone: boolean;
}

function cardLine(line: DayLine): CardLine {
    return {
        line,
        description: descriptionOf(line),
        mode: modeOf(line),
        blocks: workBlocks(line.segments),
        taskName: line.taskId
            ? (tasks.value.find((task) => task.id === line.taskId)?.name ?? null)
            : null,
        isBusy: busyLines.value.has(line.key),
    };
}

const projectCards = computed<ProjectCard[]>(() => {
    const workEntries = manualEntries.value.filter((entry) => !entry.isBreak);
    const ids = new Set([
        ...dayLines.value.map((line) => line.projectId),
        ...workEntries.map((entry) => entry.projectId),
    ]);
    return (
        [...ids]
            .map((projectId) => {
                const lines = dayLines.value.filter((line) => line.projectId === projectId);
                const own = workEntries.filter((entry) => entry.projectId === projectId);
                return {
                    projectId,
                    ...projectInfo(projectId),
                    seconds: lines.reduce((sum, line) => sum + line.seconds, 0) + unionSeconds(own),
                    lines: lines.map(cardLine),
                    entries: own,
                    isDone: lines.every((line) => line.status === 'logged'),
                };
            })
            // What still needs attention first
            .sort((a, b) => Number(a.isDone) - Number(b.isDone) || b.seconds - a.seconds)
    );
});

const progress = computed(() => {
    const seconds = new Map<string, { seconds: Span[]; color: string | null; label: string }>();
    for (const segment of daySegments.value) {
        const { target } = segment;
        const key = 'projectId' in target ? `project:${target.projectId}` : target.kind;
        const part = seconds.get(key) ?? { seconds: [], ...describeTarget(target) };
        part.seconds.push(segment);
        seconds.set(key, part);
    }
    const order = (key: string) => (key === 'unassigned' ? 1 : key === 'not_work' ? 2 : 0);
    return [...seconds.entries()]
        .map(([key, part]) => ({ ...part, key, seconds: unionSeconds(part.seconds) }))
        .sort((a, b) => order(a.key) - order(b.key) || b.seconds - a.seconds);
});
const totalActive = computed(() => unionSeconds(segments.value));
const progressText = computed(() => {
    const assigned = unionSeconds(daySegments.value.filter(({ target }) => 'projectId' in target));
    const notWork = progress.value.find((part) => part.key === 'not_work')?.seconds ?? 0;
    const open = progress.value.some((part) => part.key === 'unassigned');
    return [
        open
            ? `${longDuration(assigned)} of ${longDuration(totalActive.value)} assigned`
            : `${longDuration(assigned)} assigned`,
        ...(notWork ? [`${shortDuration(notWork)} not work`] : []),
    ].join(' · ');
});

async function addProjectLine(projectId: string) {
    const line = await addLine(projectId);
    if (line) cards.value[projectId]?.focusLine(`line:${line.id}`);
}
function moveSelection(line: DayLine) {
    return assignTo({
        type: 'project',
        project_id: line.projectId,
        activity_line_id: line.line?.is_default === false ? line.line.id : null,
    });
}

// Logging everything that is ready
const readyLines = computed(() => dayLines.value.filter((line) => plan.value.has(line.key)));
const readySeconds = computed(() => readyLines.value.reduce((sum, line) => sum + line.seconds, 0));
const undescribed = computed(() =>
    dayLines.value.filter(
        (line) => line.status !== 'logged' && line.seconds > 0 && !plan.value.has(line.key)
    )
);
const undescribedText = computed(() => {
    const count = undescribed.value.length;
    if (!count) return '';
    return count === 1
        ? `${projectInfo(undescribed.value[0]!.projectId).name} still needs a description.`
        : `${count} entries still need a description.`;
});
const loggedSeconds = computed(() => unionSeconds(entries.value.filter((entry) => !entry.isBreak)));
const logAll = () => log(readyLines.value.map((line) => line.key));

const modeLabels: Record<EntryMode, { label: string; note: string }> = {
    total: { label: 'One entry per project', note: 'Exact day total, placed in free time' },
    blocks: { label: 'One entry per work block', note: 'Follows when you worked on it' },
};

function onKeydown(event: KeyboardEvent) {
    const modalOpen =
        showCreateModal.value ||
        showEditModal.value ||
        showRules.value ||
        showRuleModal.value ||
        assignOpen.value ||
        !!newProject.value ||
        !!ruleBeingDeleted.value;
    // Menus handle Escape themselves and keep the selection
    if (event.key === 'Escape' && !modalOpen && !event.defaultPrevented) clearSelection();
}
onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => {
    window.removeEventListener('keydown', onKeydown);
    window.clearTimeout(resultTimer);
});

const timeFormat = computed(() => organization.value?.time_format ?? null);
function clock(ms: number): string {
    const format = timeFormat.value === '12-hours' ? 'h:mm A' : 'HH:mm';
    return getLocalizedDayJs(new Date(ms).toISOString()).format(format);
}

// Creating a time entry by hand from the selection
const showCreateModal = ref(false);
const {
    createTimeEntry: createTimeEntryMutation,
    updateTimeEntry,
    deleteTimeEntry,
} = useTimeEntriesMutations();

const MINUTE = 60_000;
const entrySpans = computed<Span[]>(() => {
    if (hasItemSelection.value) {
        return mergeIntoSpans(selectedSegments.value, BLOCK_GAP_MS).map((span) => ({
            start: Math.floor(span.start / MINUTE) * MINUTE,
            end: Math.ceil(span.end / MINUTE) * MINUTE,
        }));
    }
    return range.value ? [range.value] : [];
});
const splitPerBlock = ref(false);
const outerSpan = computed<Span | null>(() => {
    const spans = entrySpans.value;
    if (!spans.length) return null;
    return { start: spans[0]!.start, end: spans[spans.length - 1]!.end };
});
const isSplit = computed(() => splitPerBlock.value && entrySpans.value.length > 1);
const splitNote = computed(() =>
    isSplit.value
        ? `Creates ${entrySpans.value.length} time entries: ` +
          entrySpans.value.map((span) => `${clock(span.start)}–${clock(span.end)}`).join(', ')
        : null
);

async function createTimeEntry(entry: Omit<CreateTimeEntryBody, 'member_id'>): Promise<void> {
    if (isSplit.value) {
        for (const span of [...entrySpans.value]) {
            await createTimeEntryMutation({ ...entry, start: utc(span.start), end: utc(span.end) });
        }
    } else {
        await createTimeEntryMutation(entry);
    }
    clearSelection();
}

// Editing a time entry
const showEditModal = ref(false);
const editedEntry = ref<TimeEntry | null>(null);
function editEntry(id: string) {
    const entry = timeEntries.value.find((item) => item.id === id);
    // A running timer is changed in the timer itself
    if (!entry || entry.end === null) return;
    editedEntry.value = entry;
    showEditModal.value = true;
}

// Rules
const showRules = ref(false);
const showRuleModal = ref(false);
const editingRule = ref<ActivityRule | null>(null);
const ruleDraft = ref<ActivityRuleDraft | null>(null);
const ruleBeingDeleted = ref<ActivityRule | null>(null);
const saveRuleMutation = useSaveActivityRuleMutation();
const deleteRuleMutation = useDeleteActivityRuleMutation();

function openRule(rule: ActivityRule | null) {
    editingRule.value = rule;
    ruleDraft.value = null;
    showRules.value = false;
    showRuleModal.value = true;
}

async function saveRule(id: string | null, body: ActivityRuleBody) {
    return await saveRuleMutation.mutateAsync({ id, body });
}

async function deleteRule() {
    if (!ruleBeingDeleted.value) return;
    try {
        await deleteRuleMutation.mutateAsync(ruleBeingDeleted.value.id);
    } finally {
        ruleBeingDeleted.value = null;
    }
}

async function createTag(name: string) {
    return await useTagsStore().createTag(name);
}
async function createProject(project: CreateProjectBody): Promise<Project | undefined> {
    return await useProjectsStore().createProject(project);
}
async function createClient(body: CreateClientBody): Promise<Client | undefined> {
    return await useClientsStore().createClient(body);
}

const dayLabel = computed(() => day.value.format('ddd D MMM YYYY'));
const hasActivity = computed(() => segments.value.length > 0);
</script>

<template>
    <AppLayout
        title="Activity"
        data-testid="activity_view"
        main-class="p-0 min-h-0 overflow-hidden">
        <div class="flex h-full flex-col">
            <div
                class="flex flex-wrap items-center justify-between gap-2 border-b border-default-background-separator px-4 py-3 sm:px-6">
                <div class="flex items-center gap-4">
                    <PageTitle :icon="ComputerDesktopIcon" title="Activity" />
                    <span v-if="hasActivity" class="text-sm text-text-secondary">
                        {{ longDuration(totalActive) }} active
                    </span>
                </div>
                <div class="flex items-center gap-2">
                    <DropdownMenu v-if="devices.length > 1">
                        <DropdownMenuTrigger as-child>
                            <SecondaryButton
                                :icon="ComputerDesktopIcon"
                                data-testid="activity_devices">
                                <span class="flex items-center gap-1.5">
                                    {{ deviceId ? deviceNames[deviceId] : 'All devices' }}
                                    <ChevronDownIcon class="h-4 w-4 text-text-tertiary" />
                                </span>
                            </SecondaryButton>
                        </DropdownMenuTrigger>
                        <DropdownMenuContent align="end" class="w-64">
                            <DropdownMenuItem @select="deviceId = null">
                                <span class="flex-1">All devices</span>
                                <CheckIcon v-if="!deviceId" />
                            </DropdownMenuItem>
                            <DropdownMenuSeparator />
                            <DropdownMenuItem
                                v-for="device in devices"
                                :key="device.id"
                                @select="deviceId = device.id">
                                <ComputerDesktopIcon class="text-text-tertiary" />
                                <span class="min-w-0 flex-1 truncate">{{ device.name }}</span>
                                <span class="text-xs tabular-nums text-text-tertiary">
                                    {{ longDuration(device.seconds) }}
                                </span>
                                <CheckIcon v-if="deviceId === device.id" />
                            </DropdownMenuItem>
                        </DropdownMenuContent>
                    </DropdownMenu>
                    <SecondaryButton
                        :icon="AdjustmentsHorizontalIcon"
                        data-testid="activity_rules_button"
                        @click="showRules = true">
                        Rules
                    </SecondaryButton>
                    <DateRangeNavigator
                        :label="dayLabel"
                        trigger-test-id="activity_day"
                        trigger-aria-label="today"
                        @previous="day = day.subtract(1, 'day')"
                        @next="day = day.add(1, 'day')"
                        @select="day = getLocalizedDayJs().startOf('day')" />
                </div>
            </div>

            <div
                v-if="settings && !settings.enabled && !hasActivity && !isLoading"
                class="m-6 max-w-xl rounded-lg border border-card-border bg-card-background p-6"
                data-testid="activity_disabled">
                <h3 class="font-semibold text-text-primary">Activity tracking is off</h3>
                <p class="mt-2 text-sm text-text-secondary">
                    Turn it on in your profile, then connect the solidtime desktop app. It uploads
                    which apps, windows and websites you use, so you can turn your day into time
                    entries here. Only you can see your activity.
                </p>
                <Link
                    :href="route('profile.show') + '#activity-tracking'"
                    class="mt-4 inline-block text-sm font-medium text-accent-400 hover:underline">
                    Go to activity settings
                </Link>
            </div>

            <div v-else class="flex min-h-0 flex-1 overflow-x-auto">
                <!-- When: timeline -->
                <div class="relative flex min-w-[380px] flex-1 flex-col">
                    <div
                        class="flex h-9 shrink-0 items-center border-b border-default-background-separator pl-14 text-xs font-medium text-text-secondary">
                        <div class="flex-1 px-1">Activity</div>
                        <div
                            class="flex flex-1 items-center justify-between whitespace-nowrap pl-2 pr-1.5">
                            Time entries
                            <div class="flex items-center tabular-nums">
                                <button
                                    type="button"
                                    class="rounded p-1 hover:text-text-primary disabled:opacity-30"
                                    aria-label="Zoom out"
                                    :disabled="zoom <= ZOOM_LEVELS[0]!"
                                    @click="changeZoom(-1)">
                                    <MinusIcon class="h-3.5 w-3.5" />
                                </button>
                                <span class="w-9 text-center" data-testid="activity_zoom">
                                    {{ zoom * 100 }}%
                                </span>
                                <button
                                    type="button"
                                    class="rounded p-1 hover:text-text-primary disabled:opacity-30"
                                    aria-label="Zoom in"
                                    :disabled="zoom >= ZOOM_LEVELS[ZOOM_LEVELS.length - 1]!"
                                    @click="changeZoom(1)">
                                    <PlusIcon class="h-3.5 w-3.5" />
                                </button>
                            </div>
                        </div>
                    </div>
                    <div
                        v-if="loading"
                        class="absolute inset-0 z-10 flex items-center justify-center">
                        <LoadingSpinner />
                    </div>
                    <ActivityContextMenu
                        :label="menuLabel"
                        :can-assign="assignableSegments.length > 0"
                        :can-unassign="canUnassign"
                        @create-entry="showCreateModal = true"
                        @not-work="markNotWork"
                        @unassign="unassign">
                        <div class="flex min-h-0 flex-1 flex-col">
                            <ActivityTimeline
                                class="min-h-0 flex-1"
                                :day-start="dayStart"
                                :day-end="dayEnd"
                                :zoom="zoom"
                                :blocks="blocks"
                                :strip="strip"
                                :segments="shownSegments"
                                :idle="idle"
                                :entries="timelineEntries"
                                :planned="plannedEntries"
                                :describe-target="describeTarget"
                                :device-names="deviceNames"
                                :range="range"
                                :highlighted="highlighted"
                                :selected-blocks="selectedBlockKeys"
                                :icons="icons"
                                :time-format="timeFormat"
                                @select-range="selectRange"
                                @clear-range="clearSelection"
                                @select-block="selectBlock"
                                @select-entry="editEntry"
                                @menu="onBlockMenu" />
                        </div>
                        <template #picker="{ close }">
                            <ActivityProjectPicker
                                :projects="pickerProjects"
                                :recent-ids="recentProjectIds"
                                :rule-count="ruleDrafts.length"
                                :can-create-project="canCreateProjects()"
                                @pick="(picked) => (pickProject(picked), close())"
                                @create="
                                    (name, always) => (openNewProject(name, always), close())
                                " />
                        </template>
                    </ActivityContextMenu>
                </div>

                <!-- What: apps, websites and documents -->
                <section
                    class="relative flex w-[300px] shrink-0 flex-col border-l border-default-background-separator 2xl:w-[340px]"
                    aria-label="Apps, websites and documents">
                    <div class="space-y-3 border-b border-default-background-separator p-3">
                        <div class="flex gap-1" role="tablist">
                            <button
                                v-for="option in [
                                    {
                                        value: 'unassigned' as const,
                                        label: 'Unassigned',
                                        seconds: unassignedSeconds,
                                    },
                                    { value: 'all' as const, label: 'All', seconds: allSeconds },
                                ]"
                                :key="option.value"
                                type="button"
                                role="tab"
                                :aria-selected="tab === option.value"
                                :data-testid="`activity_tab_${option.value}`"
                                class="flex-auto whitespace-nowrap rounded-md px-2 py-1.5 text-xs font-medium transition focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                :class="
                                    tab === option.value
                                        ? 'bg-quaternary text-text-primary'
                                        : 'text-text-secondary hover:text-text-primary'
                                "
                                @click="tab = option.value">
                                {{ option.label }}
                                <span class="ml-1 font-semibold tabular-nums">
                                    {{ longDuration(option.seconds) }}
                                </span>
                            </button>
                        </div>
                        <div class="relative">
                            <MagnifyingGlassIcon
                                class="pointer-events-none absolute left-2 top-1/2 h-4 w-4 -translate-y-1/2 text-text-tertiary" />
                            <TextInput
                                v-model="search"
                                size="sm"
                                class="w-full pl-7"
                                placeholder="Filter apps, websites, URLs and documents"
                                aria-label="Filter apps, websites, URLs and documents"
                                data-testid="activity_filter" />
                        </div>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto pb-24">
                        <ActivityContextMenu
                            v-if="visibleTree.length"
                            :label="menuLabel"
                            :can-assign="assignableSegments.length > 0"
                            :can-unassign="canUnassign"
                            @create-entry="showCreateModal = true"
                            @not-work="markNotWork"
                            @unassign="unassign">
                            <div @contextmenu="onListMenu">
                                <ActivityTree
                                    :tree="visibleTree"
                                    :selected-keys="selectedKeys"
                                    :icons="icons"
                                    :project-of="projectOfNode"
                                    :expand-all="search.trim() !== ''"
                                    @select="selectNode"
                                    @menu="onNodeMenu" />
                            </div>
                            <template #picker="{ close }">
                                <ActivityProjectPicker
                                    :projects="pickerProjects"
                                    :recent-ids="recentProjectIds"
                                    :rule-count="ruleDrafts.length"
                                    :can-create-project="canCreateProjects()"
                                    @pick="(picked) => (pickProject(picked), close())"
                                    @create="
                                        (name, always) => (openNewProject(name, always), close())
                                    " />
                            </template>
                        </ActivityContextMenu>

                        <div
                            v-else-if="!loading"
                            class="flex flex-col items-center px-8 py-20 text-center text-sm"
                            data-testid="activity_empty">
                            <template v-if="search.trim() && tree.length">
                                <p class="text-text-tertiary">Nothing matches the filter.</p>
                            </template>
                            <template v-else-if="!hasActivity">
                                <ComputerDesktopIcon class="h-6 w-6 text-text-tertiary" />
                                <p class="mt-2 font-medium text-text-primary">
                                    No activity on this day
                                </p>
                                <p class="mt-1 text-xs text-text-tertiary">
                                    Activity appears here once the desktop app has uploaded it.
                                </p>
                                <Link
                                    :href="route('profile.show') + '#activity-tracking'"
                                    class="mt-3 text-xs font-medium text-accent-400 hover:underline">
                                    Activity settings
                                </Link>
                            </template>
                            <template v-else-if="!allSeconds">
                                <p class="text-text-tertiary">No activity in this range.</p>
                            </template>
                            <template v-else>
                                <CheckCircleIcon class="h-7 w-7 text-green-500" />
                                <p class="mt-2 font-medium text-text-primary">
                                    Everything {{ range ? 'in this range ' : '' }}is assigned
                                </p>
                                <p v-if="isToday && !range" class="mt-1 text-xs text-text-tertiary">
                                    New activity appears here as the day goes on.
                                </p>
                            </template>
                        </div>
                    </div>

                    <!-- Actions on the selection, or the result of the last assignment -->
                    <div
                        v-if="hasSelection"
                        class="absolute inset-x-3 bottom-3 rounded-lg border border-card-border bg-popover p-2.5 shadow-lg"
                        data-testid="activity_selection">
                        <div class="flex items-center gap-2">
                            <span
                                class="min-w-0 flex-1 truncate text-xs font-medium text-text-primary"
                                data-testid="activity_selection_label"
                                :title="selectionLabel">
                                {{ selectionLabel }}
                            </span>
                            <button
                                type="button"
                                class="text-text-tertiary hover:text-text-primary"
                                aria-label="Clear selection"
                                @click="clearSelection">
                                <XMarkIcon class="h-4 w-4" />
                            </button>
                        </div>
                        <div class="mt-2 flex items-center justify-end gap-2">
                            <SecondaryButton
                                size="small"
                                data-testid="activity_create_entry"
                                @click="showCreateModal = true">
                                Create entry
                            </SecondaryButton>
                            <Popover v-model:open="assignOpen">
                                <PopoverTrigger as-child>
                                    <PrimaryButton
                                        type="button"
                                        class="!h-[30px] !px-2.5 !text-xs"
                                        :class="{ 'opacity-40': !assignableSegments.length }"
                                        :disabled="!assignableSegments.length"
                                        :title="
                                            assignableSegments.length || !selectedSegments.length
                                                ? undefined
                                                : 'Already in a time entry'
                                        "
                                        data-testid="activity_assign">
                                        Assign
                                    </PrimaryButton>
                                </PopoverTrigger>
                                <PopoverContent align="end" side="top" class="p-0">
                                    <ActivityProjectPicker
                                        :projects="pickerProjects"
                                        :recent-ids="recentProjectIds"
                                        :rule-count="ruleDrafts.length"
                                        :can-create-project="canCreateProjects()"
                                        @pick="pickProject"
                                        @create="openNewProject" />
                                </PopoverContent>
                            </Popover>
                        </div>
                        <label
                            v-if="entrySpans.length > 1"
                            class="mt-2 flex items-center gap-2 text-xs text-text-tertiary">
                            <input
                                v-model="splitPerBlock"
                                type="checkbox"
                                data-testid="activity_split"
                                class="rounded border-input-border bg-transparent" />
                            Create one entry per block ({{ entrySpans.length }})
                        </label>
                    </div>
                    <div
                        v-else-if="result"
                        role="status"
                        class="absolute inset-x-3 bottom-3 flex items-center gap-2.5 rounded-lg border border-card-border bg-popover p-3 shadow-lg"
                        data-testid="activity_result">
                        <CheckCircleIcon class="h-5 w-5 shrink-0 text-green-500" />
                        <div class="min-w-0 flex-1">
                            <div
                                class="line-clamp-2 break-words text-sm font-medium text-text-primary">
                                {{ resultText }}
                            </div>
                            <div v-if="result.rules" class="text-xs text-text-tertiary">
                                {{ result.rules === 1 ? 'Rule' : `${result.rules} rules` }} saved
                            </div>
                        </div>
                        <SecondaryButton size="small" @click="undoAssign">Undo</SecondaryButton>
                    </div>
                </section>

                <!-- For which project -->
                <section
                    class="flex w-[340px] shrink-0 flex-col border-l border-default-background-separator 2xl:w-[400px]"
                    aria-label="Projects"
                    data-testid="activity_projects">
                    <div class="p-3 pb-2">
                        <div class="flex items-baseline justify-between gap-2">
                            <h2 class="shrink-0 text-sm font-semibold text-text-primary">
                                Projects {{ isToday ? 'today' : 'this day' }}
                            </h2>
                            <span
                                v-if="hasActivity"
                                class="truncate text-xs tabular-nums text-text-secondary"
                                data-testid="activity_progress">
                                {{ progressText }}
                            </span>
                        </div>
                        <div v-if="progress.length" class="mt-2 flex h-2 gap-0.5">
                            <span
                                v-for="part in progress"
                                :key="part.key"
                                class="min-w-1 rounded-sm"
                                :class="{
                                    'bg-text-quaternary': part.key === 'unassigned',
                                    'border border-border-secondary': part.key === 'not_work',
                                }"
                                :title="`${part.label}: ${longDuration(part.seconds)}`"
                                :style="{
                                    flex: `${part.seconds} 1 0`,
                                    backgroundColor: part.color ?? undefined,
                                }" />
                        </div>
                    </div>

                    <div class="min-h-0 flex-1 space-y-2 overflow-y-auto px-3 pb-3">
                        <ActivityProjectCard
                            v-for="card in projectCards"
                            :key="card.projectId ?? 'none'"
                            :ref="
                                (element) =>
                                    (cards[card.projectId ?? 'none'] = element as InstanceType<
                                        typeof ActivityProjectCard
                                    > | null)
                            "
                            :project-id="card.projectId"
                            :name="card.name"
                            :client-name="card.clientName"
                            :color="card.color"
                            :seconds="card.seconds"
                            :lines="card.lines"
                            :entries="card.entries"
                            :can-move-selection="assignableSegments.length > 0"
                            :clock="clock"
                            @describe="setDescription"
                            @mode="setMode"
                            @log="(line) => log([line.key])"
                            @undo="undoLog"
                            @add-line="addProjectLine(card.projectId!)"
                            @remove-line="(line) => removeLine(line.line!.id)"
                            @move-selection="moveSelection"
                            @edit-entry="editEntry" />
                        <p
                            v-if="!projectCards.length && hasActivity && !loading"
                            class="px-4 py-12 text-center text-sm text-text-tertiary">
                            Right-click an app, website or document to assign it to a project. The
                            time per project appears here.
                        </p>
                    </div>

                    <div
                        v-if="readyLines.length || undescribed.length"
                        class="space-y-2 border-t border-default-background-separator p-3">
                        <div class="flex items-center justify-between text-xs text-text-tertiary">
                            Log as
                            <DropdownMenu>
                                <DropdownMenuTrigger
                                    class="flex items-center gap-1 rounded font-medium text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                    data-testid="activity_mode">
                                    {{ modeLabels[defaultMode].label }}
                                    <ChevronDownIcon class="h-4 w-4 text-text-tertiary" />
                                </DropdownMenuTrigger>
                                <DropdownMenuContent align="end" class="w-72">
                                    <DropdownMenuItem
                                        v-for="(option, value) in modeLabels"
                                        :key="value"
                                        @select="defaultMode = value">
                                        <span class="flex-1">
                                            <span class="block font-medium">
                                                {{ option.label }}
                                            </span>
                                            <span class="block text-xs text-text-tertiary">
                                                {{ option.note }}
                                            </span>
                                        </span>
                                        <CheckIcon v-if="defaultMode === value" />
                                    </DropdownMenuItem>
                                </DropdownMenuContent>
                            </DropdownMenu>
                        </div>
                        <PrimaryButton
                            type="button"
                            class="w-full justify-center disabled:opacity-40"
                            :disabled="!readyLines.length || busyLines.size > 0"
                            data-testid="activity_log_all"
                            @click="logAll">
                            {{
                                readyLines.length
                                    ? `Log ${readyLines.length} ${readyLines.length === 1 ? 'entry' : 'entries'} · ${longDuration(readySeconds)}`
                                    : 'Nothing ready to log'
                            }}
                        </PrimaryButton>
                        <p v-if="undescribedText" class="text-xs text-text-tertiary">
                            {{ undescribedText }}
                        </p>
                    </div>
                    <div
                        v-else-if="loggedSeconds"
                        class="flex items-center gap-2 border-t border-default-background-separator p-3 text-sm text-text-primary"
                        data-testid="activity_logged">
                        <CheckCircleIcon class="h-5 w-5 text-green-500" />
                        <span class="flex-1">{{ longDuration(loggedSeconds) }} logged</span>
                        <Link
                            :href="route('time')"
                            class="text-xs font-medium text-accent-400 hover:underline">
                            View in Time
                        </Link>
                    </div>
                </section>
            </div>
        </div>

        <TimeEntryCreateModal
            v-model:show="showCreateModal"
            :enable-estimated-time="isAllowedToPerformPremiumAction()"
            :create-time-entry="createTimeEntry"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag"
            :currency="getOrganizationCurrencyString()"
            :can-create-project="canCreateProjects()"
            :organization-billable-rate="organization?.billable_rate ?? null"
            :tags="tags"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :start="outerSpan ? utc(outerSpan.start) : undefined"
            :end="outerSpan ? utc(outerSpan.end) : undefined"
            :time-range-note="splitNote" />

        <TimeEntryEditModal
            v-model:show="showEditModal"
            :time-entry="editedEntry"
            :enable-estimated-time="isAllowedToPerformPremiumAction()"
            :update-time-entry="async (entry) => void (await updateTimeEntry(entry))"
            :delete-time-entry="async (id) => void (await deleteTimeEntry(id))"
            :create-client="createClient"
            :create-project="createProject"
            :create-tag="createTag"
            :tags="tags"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :currency="getOrganizationCurrencyString()"
            :organization-billable-rate="organization?.billable_rate ?? null"
            :can-create-project="canCreateProjects()" />

        <ProjectCreateModal
            v-if="newProject"
            :show="true"
            :initial-project-name="newProject.name"
            :clients="clients"
            :create-project="createProjectAndAssign"
            :create-client="createClient"
            :currency="getOrganizationCurrencyString()"
            :enable-estimated-time="isAllowedToPerformPremiumAction()"
            :organization-billable-rate="organization?.billable_rate ?? null"
            @update:show="(open: unknown) => open || (newProject = null)" />

        <ActivityRulesModal
            v-model:show="showRules"
            :rules="rules"
            :projects="projects"
            :tasks="tasks"
            @create="openRule(null)"
            @edit="openRule"
            @delete="(rule) => (ruleBeingDeleted = rule)" />

        <ActivityRuleModal
            v-model:show="showRuleModal"
            :rule="editingRule"
            :draft="ruleDraft"
            :save="saveRule"
            :preview-segments="segments"
            :projects="projects"
            :tasks="tasks"
            :clients="clients"
            :create-project="createProject"
            :create-client="createClient"
            :can-create-project="canCreateProjects()"
            :currency="getOrganizationCurrencyString()"
            :organization-billable-rate="organization?.billable_rate ?? null"
            :enable-estimated-time="isAllowedToPerformPremiumAction()" />

        <ConfirmationModal :show="ruleBeingDeleted !== null" @close="ruleBeingDeleted = null">
            <template #title>Delete rule</template>
            <template #content>
                Delete this rule? Time entries you already created stay as they are.
            </template>
            <template #footer>
                <SecondaryButton @click="ruleBeingDeleted = null">Cancel</SecondaryButton>
                <DangerButton
                    class="ms-3"
                    :disabled="deleteRuleMutation.isPending.value"
                    @click="deleteRule">
                    Delete
                </DangerButton>
            </template>
        </ConfirmationModal>
    </AppLayout>
</template>
