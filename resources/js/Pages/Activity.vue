<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, ref, watch } from 'vue';
import { Link } from '@inertiajs/vue3';
import { useQuery } from '@tanstack/vue-query';
import {
    AdjustmentsHorizontalIcon,
    CheckIcon,
    ComputerDesktopIcon,
    MagnifyingGlassIcon,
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
import { TimeEntryCreateModal, LoadingSpinner } from '@/packages/ui/src';
import { Tabs, TabsList, TabsTrigger } from '@/packages/ui/src/tabs';
import ActivityTimeline, {
    type TimelineEntry,
    type TimelineSuggestion,
} from '@/packages/ui/src/Activity/ActivityTimeline.vue';
import ActivityRuleModal, {
    type ActivityRuleDraft,
} from '@/packages/ui/src/Activity/ActivityRuleModal.vue';
import ActivityRulesModal from '@/packages/ui/src/Activity/ActivityRulesModal.vue';
import {
    buildSuggestions,
    ruleDraftForGroup,
    type Suggestion,
} from '@/packages/ui/src/Activity/activitySuggestions';
import ActivityGroupList from '@/packages/ui/src/Activity/ActivityGroupList.vue';
import {
    buildSegments,
    buildTimelineBlocks,
    clipSegments,
    filterGroups,
    groupSegments,
    mergeIntervals,
    mergeIntoSpans,
    totalSeconds,
    type ActivityGroup,
    type ActivityGroupKind,
    type Span,
} from '@/packages/ui/src/Activity/activityTimeline';
import {
    formatHumanReadableDuration,
    getDayJsInstance,
    getLocalizedDayJs,
} from '@/packages/ui/src/utils/time';
import { getUserTimezone } from '@/packages/ui/src/utils/settings';
import type {
    ActivityRule,
    ActivityRuleBody,
    Client,
    CreateClientBody,
    CreateProjectBody,
    CreateTimeEntryBody,
    Project,
} from '@/packages/api/src';
import {
    useActivitiesQuery,
    useActivityRulesQuery,
    useActivitySettingsQuery,
    useDeleteActivityRuleMutation,
    useDismissedSuggestions,
    useSaveActivityRuleMutation,
} from '@/utils/useActivity';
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

// Gaps up to this long between activity of a group still count as one block
const BLOCK_GAP_MS = 5 * 60_000;
// Gaps up to this long are bridged when highlighting a group in the timeline
const HIGHLIGHT_GAP_MS = 60_000;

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

const { settings } = useActivitySettingsQuery();
const { data: activityData, isLoading } = useActivitiesQuery(startIso, endIso);

const { data: timeEntryData } = useQuery({
    queryKey: computed(() =>
        createCalendarQueryKey(startIso.value, endIso.value, getCurrentOrganizationId())
    ),
    enabled: computed(() => !!getCurrentOrganizationId()),
    placeholderData: (previous) => previous,
    queryFn: () =>
        fetchAllCalendarEntries(
            getCurrentOrganizationId() || '',
            getCurrentMembershipId(),
            startIso.value,
            endIso.value
        ),
});

const { projects } = useProjectsQuery();
const { tasks } = useTasksQuery();
const { clients } = useClientsQuery();
const { tags } = useTagsQuery();

const idle = computed<Span[]>(() =>
    mergeIntervals(
        (activityData.value?.idle_periods ?? []).map((period) => [
            Date.parse(period.start),
            Date.parse(period.end),
        ])
    ).map(([start, end]) => ({ start, end }))
);

const segments = computed(() =>
    buildSegments(
        activityData.value?.activities ?? [],
        activityData.value?.idle_periods ?? [],
        dayStart.value,
        dayEnd.value
    )
);
const blocks = computed(() => buildTimelineBlocks(segments.value));

const entries = computed<TimelineEntry[]>(() =>
    (timeEntryData.value?.data ?? [])
        .map((entry) => {
            const project = projects.value.find((p) => p.id === entry.project_id);
            return {
                id: entry.id,
                start: Date.parse(entry.start),
                end: entry.end ? Date.parse(entry.end) : Date.now(),
                label: entry.description || project?.name || 'No description',
                color: project?.color ?? '#94a3b8',
            };
        })
        .filter((entry) => entry.end > dayStart.value && entry.start < dayEnd.value)
);

// Suggestions from the user's rules, for time without a time entry
const { data: rulesData } = useActivityRulesQuery();
const rules = computed(() => rulesData.value ?? []);
const { dismissed, dismiss } = useDismissedSuggestions();
const suggestions = computed(() =>
    buildSuggestions(segments.value, rules.value, entries.value).filter(
        (suggestion) => !dismissed.value.has(suggestion.key)
    )
);

function suggestionTarget(suggestion: Suggestion) {
    const rule = suggestion.rule;
    const project = projects.value.find((p) => p.id === rule.project_id);
    const task = tasks.value.find((t) => t.id === rule.task_id);
    const name = project ? project.name + (task ? ` › ${task.name}` : '') : 'No project';
    return {
        project,
        label: rule.description ? `${name} · ${rule.description}` : name,
        color: project?.color ?? '#94a3b8',
    };
}

const timelineSuggestions = computed<TimelineSuggestion[]>(() =>
    suggestions.value.map((suggestion) => ({
        key: suggestion.key,
        start: suggestion.start,
        end: suggestion.end,
        ...suggestionTarget(suggestion),
    }))
);

// Selection: a dragged range, a group (within the range, if any), or both
const range = ref<Span | null>(null);
const groupKind = ref<ActivityGroupKind>('app');
const selectedKey = ref<string | null>(null);
const search = ref('');

const scopeSegments = computed(() =>
    range.value ? clipSegments(segments.value, range.value) : segments.value
);
const allGroups = computed(() => groupSegments(scopeSegments.value, groupKind.value));
const groups = computed(() => filterGroups(allGroups.value, search.value));
const selectedGroup = computed<ActivityGroup | null>(
    () => allGroups.value.find((group) => group.key === selectedKey.value) ?? null
);
const highlighted = computed(() =>
    selectedGroup.value ? mergeIntoSpans(selectedGroup.value.segments, HIGHLIGHT_GAP_MS) : []
);

watch([day, groupKind], () => (selectedKey.value = null));
watch(day, () => (range.value = null));

function selectRange(span: Span) {
    range.value = span;
    selectedKey.value = null;
}

function clearSelection() {
    range.value = null;
    selectedKey.value = null;
}

function toggleGroup(group: ActivityGroup) {
    selectedKey.value = selectedKey.value === group.key ? null : group.key;
}

function onKeydown(event: KeyboardEvent) {
    const modalOpen =
        showCreateModal.value || showRules.value || showRuleModal.value || !!ruleBeingDeleted.value;
    if (event.key === 'Escape' && !modalOpen) clearSelection();
}
onMounted(() => window.addEventListener('keydown', onKeydown));
onBeforeUnmount(() => window.removeEventListener('keydown', onKeydown));

// What a new time entry would cover
const MINUTE = 60_000;
function toMinutes(span: Span): Span {
    return {
        start: Math.floor(span.start / MINUTE) * MINUTE,
        end: Math.max(
            Math.ceil(span.end / MINUTE) * MINUTE,
            Math.floor(span.start / MINUTE) * MINUTE + MINUTE
        ),
    };
}

const entrySpans = computed<Span[]>(() => {
    if (selectedGroup.value) {
        return mergeIntoSpans(selectedGroup.value.segments, BLOCK_GAP_MS).map(toMinutes);
    }
    return range.value ? [toMinutes(range.value)] : [];
});
const splitPerBlock = ref(false);
const outerSpan = computed<Span | null>(() => {
    const spans = entrySpans.value;
    if (!spans.length) return null;
    return { start: spans[0]!.start, end: spans[spans.length - 1]!.end };
});
const selectionSeconds = computed(() =>
    selectedGroup.value ? selectedGroup.value.seconds : totalSeconds(scopeSegments.value)
);

const timeFormat = computed(() => organization.value?.time_format ?? null);
function clock(ms: number): string {
    const format = timeFormat.value === '12-hours' ? 'h:mm A' : 'HH:mm';
    return getLocalizedDayJs(new Date(ms).toISOString()).format(format);
}

// Creating time entries
const showCreateModal = ref(false);
const { createTimeEntry: createTimeEntryMutation } = useTimeEntriesMutations();

// Suggestion being edited in the create modal (instead of the selection)
const modalSuggestion = ref<Suggestion | null>(null);
watch(showCreateModal, (open) => {
    if (!open) modalSuggestion.value = null;
});

function suggestionBody(suggestion: Suggestion): Omit<CreateTimeEntryBody, 'member_id'> {
    const span = toMinutes(suggestion);
    const rule = suggestion.rule;
    return {
        description: rule.description ?? '',
        project_id: rule.project_id,
        task_id: rule.task_id,
        billable: rule.billable ?? suggestionTarget(suggestion).project?.is_billable ?? false,
        tags: [],
        type: 'work',
        start: utc(span.start),
        end: utc(span.end),
    };
}

const modalSpan = computed<Span | null>(() =>
    modalSuggestion.value ? toMinutes(modalSuggestion.value) : outerSpan.value
);
const modalDefaults = computed(() => {
    const suggestion = modalSuggestion.value;
    if (suggestion) {
        return {
            description: suggestion.rule.description ?? '',
            project_id: suggestion.rule.project_id,
            task_id: suggestion.rule.task_id,
            billable:
                suggestion.rule.billable ??
                suggestionTarget(suggestion).project?.is_billable ??
                false,
        };
    }
    return selectedGroup.value ? { description: selectedGroup.value.label } : null;
});

function openSuggestion(suggestion: Suggestion) {
    modalSuggestion.value = suggestion;
    showCreateModal.value = true;
}

function openSuggestionByKey(key: string) {
    const suggestion = suggestions.value.find((s) => s.key === key);
    if (suggestion) openSuggestion(suggestion);
}

async function addSuggestion(suggestion: Suggestion) {
    await createTimeEntryMutation(suggestionBody(suggestion));
}

const addingAll = ref(false);
async function addAllSuggestions() {
    addingAll.value = true;
    try {
        for (const suggestion of [...suggestions.value]) {
            await createTimeEntryMutation(suggestionBody(suggestion));
        }
    } finally {
        addingAll.value = false;
    }
}

// Rules
const showRules = ref(false);
const showRuleModal = ref(false);
const editingRule = ref<ActivityRule | null>(null);
const ruleDraft = ref<ActivityRuleDraft | null>(null);
const ruleBeingDeleted = ref<ActivityRule | null>(null);
const saveRuleMutation = useSaveActivityRuleMutation();
const deleteRuleMutation = useDeleteActivityRuleMutation();

function newRule(draft: ActivityRuleDraft | null = null) {
    editingRule.value = null;
    ruleDraft.value = draft;
    showRules.value = false;
    showRuleModal.value = true;
}

function editRule(rule: ActivityRule) {
    editingRule.value = rule;
    ruleDraft.value = null;
    showRules.value = false;
    showRuleModal.value = true;
}

function ruleFromSelection() {
    if (selectedGroup.value) newRule(ruleDraftForGroup(selectedGroup.value));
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

const isSplit = computed(() => splitPerBlock.value && entrySpans.value.length > 1);
const splitNote = computed(() =>
    isSplit.value
        ? `Creates ${entrySpans.value.length} time entries: ` +
          entrySpans.value.map((span) => `${clock(span.start)}–${clock(span.end)}`).join(', ')
        : null
);

async function createTimeEntry(entry: Omit<CreateTimeEntryBody, 'member_id'>): Promise<void> {
    if (modalSuggestion.value) {
        await createTimeEntryMutation(entry);
        return;
    }
    if (isSplit.value) {
        for (const span of entrySpans.value) {
            await createTimeEntryMutation({ ...entry, start: utc(span.start), end: utc(span.end) });
        }
    } else {
        await createTimeEntryMutation(entry);
    }
    clearSelection();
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

// Navigation
const dayLabel = computed(() => day.value.format('ddd D MMM YYYY'));
const totalActive = computed(() => totalSeconds(segments.value));
const hasActivity = computed(() => segments.value.length > 0);

const emptyTexts: Record<ActivityGroupKind, string> = {
    app: 'No app activity.',
    website: 'No websites visited.',
    document: 'No documents or windows.',
};
</script>

<template>
    <AppLayout
        title="Activity"
        data-testid="activity_view"
        main-class="p-0 min-h-0 overflow-hidden">
        <div class="flex h-full flex-col">
            <div
                class="flex items-center justify-between border-b border-default-background-separator px-4 py-3 sm:px-6">
                <div class="flex items-center gap-4">
                    <PageTitle :icon="ComputerDesktopIcon" title="Activity" />
                    <span v-if="hasActivity" class="text-sm text-text-secondary">
                        {{ formatHumanReadableDuration(totalActive) }} active
                    </span>
                </div>
                <div class="flex items-center gap-2">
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

            <div v-else class="flex min-h-0 flex-1">
                <!-- Timeline -->
                <div class="relative flex min-w-0 flex-1 flex-col">
                    <div
                        class="flex border-b border-default-background-separator pl-16 text-xs font-medium text-text-tertiary">
                        <div class="flex-1 px-2 py-1.5">Activity</div>
                        <div class="flex-1 px-2 py-1.5">Time entries</div>
                    </div>
                    <div
                        v-if="isLoading"
                        class="absolute inset-0 z-10 flex items-center justify-center">
                        <LoadingSpinner />
                    </div>
                    <ActivityTimeline
                        class="min-h-0 flex-1"
                        :day-start="dayStart"
                        :day-end="dayEnd"
                        :blocks="blocks"
                        :idle="idle"
                        :entries="entries"
                        :suggestions="timelineSuggestions"
                        :range="range"
                        :highlighted="highlighted"
                        :time-format="timeFormat"
                        @select-range="selectRange"
                        @clear-range="clearSelection"
                        @select-suggestion="openSuggestionByKey" />
                </div>

                <!-- Selection and groups -->
                <aside
                    class="flex w-80 shrink-0 flex-col border-l border-default-background-separator xl:w-96">
                    <div
                        class="border-b border-default-background-separator p-3"
                        data-testid="activity_selection">
                        <template v-if="outerSpan">
                            <div class="flex items-start justify-between gap-2">
                                <div class="min-w-0">
                                    <div class="truncate text-sm font-medium text-text-primary">
                                        {{ selectedGroup ? selectedGroup.label : 'Selected range' }}
                                    </div>
                                    <div class="text-xs text-text-secondary">
                                        {{ clock(outerSpan.start) }}–{{ clock(outerSpan.end) }} ·
                                        {{ formatHumanReadableDuration(selectionSeconds) }} active
                                        <template v-if="entrySpans.length > 1">
                                            · {{ entrySpans.length }} blocks
                                        </template>
                                    </div>
                                </div>
                                <button
                                    type="button"
                                    class="text-text-tertiary hover:text-text-primary"
                                    aria-label="Clear selection"
                                    @click="clearSelection">
                                    <XMarkIcon class="h-4 w-4" />
                                </button>
                            </div>
                            <label
                                v-if="entrySpans.length > 1"
                                class="mt-2 flex items-center gap-2 text-xs text-text-secondary">
                                <input
                                    v-model="splitPerBlock"
                                    type="checkbox"
                                    data-testid="activity_split"
                                    class="rounded border-input-border" />
                                One time entry per block ({{ entrySpans.length }} entries)
                            </label>
                            <PrimaryButton
                                class="mt-3 w-full justify-center"
                                data-testid="activity_create_entry"
                                @click="showCreateModal = true">
                                {{
                                    isSplit
                                        ? `Create ${entrySpans.length} time entries`
                                        : 'Create time entry'
                                }}
                            </PrimaryButton>
                            <SecondaryButton
                                v-if="selectedGroup"
                                class="mt-2 w-full justify-center"
                                data-testid="activity_create_rule"
                                @click="ruleFromSelection">
                                Create rule for {{ selectedGroup.label }}
                            </SecondaryButton>
                        </template>
                        <p v-else class="text-xs text-text-tertiary">
                            Drag over the timeline to select a range, or pick an app, website or
                            document below to create a time entry from it.
                        </p>
                    </div>

                    <div
                        v-if="suggestions.length"
                        class="border-b border-default-background-separator p-3"
                        data-testid="activity_suggestions">
                        <div class="flex items-center justify-between">
                            <span class="text-xs font-semibold text-text-secondary">
                                Suggestions ({{ suggestions.length }})
                            </span>
                            <button
                                type="button"
                                class="text-xs font-medium text-accent-400 hover:underline disabled:opacity-50"
                                :disabled="addingAll"
                                @click="addAllSuggestions">
                                Add all
                            </button>
                        </div>
                        <ul class="mt-2 max-h-56 space-y-0.5 overflow-y-auto">
                            <li
                                v-for="suggestion in suggestions"
                                :key="suggestion.key"
                                data-testid="activity_suggestion"
                                class="flex items-center gap-2 rounded-md px-2 py-1.5 hover:bg-card-background-active">
                                <span
                                    class="h-2.5 w-2.5 shrink-0 rounded-full"
                                    :style="{
                                        backgroundColor: suggestionTarget(suggestion).color,
                                    }" />
                                <button
                                    type="button"
                                    class="min-w-0 flex-1 text-left"
                                    @click="openSuggestion(suggestion)">
                                    <div class="truncate text-sm text-text-primary">
                                        {{ suggestionTarget(suggestion).label }}
                                    </div>
                                    <div class="text-xs text-text-tertiary">
                                        {{ clock(suggestion.start) }}–{{ clock(suggestion.end) }}
                                        ·
                                        {{ formatHumanReadableDuration(suggestion.activeSeconds) }}
                                        active
                                    </div>
                                </button>
                                <button
                                    type="button"
                                    class="rounded p-1 text-text-tertiary hover:text-green-500"
                                    aria-label="Add suggestion"
                                    @click="addSuggestion(suggestion)">
                                    <CheckIcon class="h-4 w-4" />
                                </button>
                                <button
                                    type="button"
                                    class="rounded p-1 text-text-tertiary hover:text-text-primary"
                                    aria-label="Dismiss suggestion"
                                    @click="dismiss(suggestion.key)">
                                    <XMarkIcon class="h-4 w-4" />
                                </button>
                            </li>
                        </ul>
                    </div>

                    <div class="space-y-2 border-b border-default-background-separator p-3">
                        <Tabs v-model="groupKind">
                            <TabsList class="w-full">
                                <TabsTrigger value="app" class="flex-1">Apps</TabsTrigger>
                                <TabsTrigger value="website" class="flex-1">Websites</TabsTrigger>
                                <TabsTrigger value="document" class="flex-1">Documents</TabsTrigger>
                            </TabsList>
                        </Tabs>
                        <div class="relative">
                            <MagnifyingGlassIcon
                                class="pointer-events-none absolute left-2 top-1/2 h-4 w-4 -translate-y-1/2 text-text-tertiary" />
                            <TextInput
                                v-model="search"
                                size="sm"
                                class="w-full pl-7"
                                placeholder="Filter"
                                data-testid="activity_filter" />
                        </div>
                    </div>

                    <div class="min-h-0 flex-1 overflow-y-auto">
                        <ActivityGroupList
                            :groups="groups"
                            :selected-key="selectedKey"
                            :empty-text="
                                hasActivity ? emptyTexts[groupKind] : 'No activity on this day.'
                            "
                            @select="toggleGroup" />
                    </div>
                </aside>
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
            :start="modalSpan ? utc(modalSpan.start) : undefined"
            :end="modalSpan ? utc(modalSpan.end) : undefined"
            :defaults="modalDefaults"
            :time-range-note="modalSuggestion ? null : splitNote" />

        <ActivityRulesModal
            v-model:show="showRules"
            :rules="rules"
            :projects="projects"
            :tasks="tasks"
            @create="newRule()"
            @edit="editRule"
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
