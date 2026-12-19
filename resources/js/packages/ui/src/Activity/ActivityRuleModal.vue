<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import axios from 'axios';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import PrimaryButton from '@/packages/ui/src/Buttons/PrimaryButton.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import TextInput from '@/packages/ui/src/Input/TextInput.vue';
import TimeTrackerProjectTaskDropdown from '@/packages/ui/src/TimeTracker/TimeTrackerProjectTaskDropdown.vue';
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '..';
import { formatHumanReadableDuration } from '../utils/time';
import { ruleMatches, type RuleMatch, type SuggestionRule } from './activitySuggestions';
import type { ActivitySegment } from './activityTimeline';
import type {
    ActivityRule,
    ActivityRuleBody,
    Client,
    CreateClientBody,
    CreateProjectBody,
    Project,
    Task,
} from '@/packages/api/src';

export type ActivityRuleDraft = Partial<
    Pick<
        ActivityRule,
        | 'project_id'
        | 'task_id'
        | 'description'
        | 'app_pattern'
        | 'app_match'
        | 'title_pattern'
        | 'title_match'
        | 'url_pattern'
        | 'url_match'
    >
>;

const show = defineModel<boolean>('show', { default: false });

const props = defineProps<{
    /** Rule to edit; null creates a new rule */
    rule: ActivityRule | null;
    /** Initial values of a new rule */
    draft: ActivityRuleDraft | null;
    save: (id: string | null, body: ActivityRuleBody) => Promise<unknown>;
    /** Activity of the shown day, to preview what the rule matches */
    previewSegments: ActivitySegment[];
    projects: Project[];
    tasks: Task[];
    clients: Client[];
    createProject: (project: CreateProjectBody) => Promise<Project | undefined>;
    createClient: (client: CreateClientBody) => Promise<Client | undefined>;
    canCreateProject: boolean;
    currency: string;
    organizationBillableRate: number | null;
    enableEstimatedTime: boolean;
}>();

interface Form {
    project_id: string | null;
    task_id: string | null;
    description: string;
    billable: 'default' | 'true' | 'false';
    app_pattern: string;
    app_match: RuleMatch;
    title_pattern: string;
    title_match: RuleMatch;
    url_pattern: string;
    url_match: RuleMatch;
    priority: number;
    merge_gap_minutes: number;
    min_duration_minutes: number;
}

function emptyForm(): Form {
    return {
        project_id: null,
        task_id: null,
        description: '',
        billable: 'default',
        app_pattern: '',
        app_match: 'equals',
        title_pattern: '',
        title_match: 'contains',
        url_pattern: '',
        url_match: 'contains',
        priority: 0,
        merge_gap_minutes: 5,
        min_duration_minutes: 5,
    };
}

const form = ref<Form>(emptyForm());
const errors = ref<Record<string, string>>({});
const saving = ref(false);

watch(show, (value) => {
    if (!value) return;
    errors.value = {};
    const source = props.rule ?? props.draft ?? {};
    const base = emptyForm();
    form.value = {
        ...base,
        project_id: source.project_id ?? null,
        task_id: source.task_id ?? null,
        description: source.description ?? '',
        app_pattern: source.app_pattern ?? '',
        app_match: source.app_match ?? base.app_match,
        title_pattern: source.title_pattern ?? '',
        title_match: source.title_match ?? base.title_match,
        url_pattern: source.url_pattern ?? '',
        url_match: source.url_match ?? base.url_match,
    };
    if (props.rule) {
        form.value.billable =
            props.rule.billable === null ? 'default' : props.rule.billable ? 'true' : 'false';
        form.value.priority = props.rule.priority;
        form.value.merge_gap_minutes = props.rule.merge_gap_minutes;
        form.value.min_duration_minutes = props.rule.min_duration_minutes;
    }
});

function nullable(value: string): string | null {
    return value.trim() === '' ? null : value.trim();
}

const body = computed<ActivityRuleBody>(() => ({
    project_id: form.value.project_id,
    task_id: form.value.task_id,
    description: nullable(form.value.description),
    billable: form.value.billable === 'default' ? null : form.value.billable === 'true',
    app_pattern: nullable(form.value.app_pattern),
    app_match: form.value.app_match,
    title_pattern: nullable(form.value.title_pattern),
    title_match: form.value.title_match,
    url_pattern: nullable(form.value.url_pattern),
    url_match: form.value.url_match,
    priority: Number(form.value.priority) || 0,
    merge_gap_minutes: Number(form.value.merge_gap_minutes) || 0,
    min_duration_minutes: Number(form.value.min_duration_minutes) || 0,
}));

// What the rule matches on the shown day
const previewSeconds = computed(() => {
    const rule = { ...body.value, id: 'preview' } as SuggestionRule;
    return (
        props.previewSegments
            .filter((segment) => ruleMatches(rule, segment))
            .reduce((sum, segment) => sum + (segment.end - segment.start), 0) / 1000
    );
});
const hasPattern = computed(
    () => !!(body.value.app_pattern || body.value.title_pattern || body.value.url_pattern)
);

async function submit() {
    if (saving.value) return;
    saving.value = true;
    errors.value = {};
    try {
        await props.save(props.rule?.id ?? null, body.value);
        show.value = false;
    } catch (error) {
        if (axios.isAxiosError(error) && error.response?.status === 422) {
            const fieldErrors = (error.response.data?.errors ?? {}) as Record<string, string[]>;
            errors.value = Object.fromEntries(
                Object.entries(fieldErrors).map(([field, messages]) => [field, messages[0] ?? ''])
            );
        }
    } finally {
        saving.value = false;
    }
}

const conditions = [
    { field: 'app', label: 'App', placeholder: 'e.g. Code' },
    { field: 'title', label: 'Window title', placeholder: 'e.g. acme' },
    { field: 'url', label: 'URL', placeholder: 'e.g. github.com/acme' },
] as const;

const matchLabels: Record<RuleMatch, string> = {
    equals: 'is',
    contains: 'contains',
    starts_with: 'starts with',
};
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false" @submit="submit">
        <template #title>{{ rule ? 'Edit rule' : 'New rule' }}</template>

        <template #content>
            <div class="space-y-5" data-testid="activity_rule_modal">
                <div>
                    <div class="mb-2 text-sm font-medium text-text-primary">When activity</div>
                    <div class="space-y-2">
                        <div
                            v-for="condition in conditions"
                            :key="condition.field"
                            class="flex items-center gap-2">
                            <span class="w-24 shrink-0 text-sm text-text-secondary">
                                {{ condition.label }}
                            </span>
                            <Select v-model="form[`${condition.field}_match`]">
                                <SelectTrigger class="w-32 shrink-0">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem
                                        v-for="(label, value) in matchLabels"
                                        :key="value"
                                        :value="value">
                                        {{ label }}
                                    </SelectItem>
                                </SelectContent>
                            </Select>
                            <TextInput
                                v-model="form[`${condition.field}_pattern`]"
                                class="min-w-0 flex-1"
                                :name="`${condition.field}_pattern`"
                                :aria-label="`${condition.label} pattern`"
                                :placeholder="condition.placeholder" />
                        </div>
                    </div>
                    <p class="mt-2 text-xs text-text-tertiary">
                        Fill in one or more; all filled in conditions must match (not case
                        sensitive).
                    </p>
                    <p v-if="errors.app_pattern" class="mt-1 text-xs text-red-500">
                        Fill in at least one condition.
                    </p>
                </div>

                <div>
                    <div class="mb-2 text-sm font-medium text-text-primary">
                        Suggest a time entry
                    </div>
                    <div class="space-y-2">
                        <TextInput
                            v-model="form.description"
                            class="w-full"
                            name="rule_description"
                            aria-label="Description"
                            placeholder="Description (optional)" />
                        <div class="flex items-center gap-2">
                            <div class="min-w-0 flex-1">
                                <TimeTrackerProjectTaskDropdown
                                    v-model:project="form.project_id"
                                    v-model:task="form.task_id"
                                    variant="input"
                                    size="default"
                                    :clients
                                    :create-project
                                    :create-client
                                    :can-create-project
                                    :currency
                                    :organization-billable-rate="organizationBillableRate"
                                    :projects="projects"
                                    :tasks="tasks"
                                    :enable-estimated-time="enableEstimatedTime" />
                            </div>
                            <Select v-model="form.billable">
                                <SelectTrigger class="w-40 shrink-0">
                                    <SelectValue />
                                </SelectTrigger>
                                <SelectContent>
                                    <SelectItem value="default">Project default</SelectItem>
                                    <SelectItem value="true">Billable</SelectItem>
                                    <SelectItem value="false">Non-billable</SelectItem>
                                </SelectContent>
                            </Select>
                        </div>
                        <p v-if="errors.project_id || errors.task_id" class="text-xs text-red-500">
                            {{ errors.project_id || errors.task_id }}
                        </p>
                    </div>
                </div>

                <div class="grid grid-cols-3 gap-3">
                    <label class="text-xs text-text-secondary">
                        Join gaps up to (min)
                        <TextInput
                            v-model="form.merge_gap_minutes"
                            type="number"
                            min="0"
                            max="120"
                            class="mt-1 w-full" />
                    </label>
                    <label class="text-xs text-text-secondary">
                        Minimum length (min)
                        <TextInput
                            v-model="form.min_duration_minutes"
                            type="number"
                            min="0"
                            max="480"
                            class="mt-1 w-full" />
                    </label>
                    <label class="text-xs text-text-secondary">
                        Priority
                        <TextInput
                            v-model="form.priority"
                            type="number"
                            min="-1000"
                            max="1000"
                            class="mt-1 w-full" />
                    </label>
                </div>

                <p
                    v-if="hasPattern"
                    class="rounded-md bg-tertiary/50 px-3 py-2 text-xs text-text-secondary"
                    data-testid="activity_rule_preview">
                    Matches {{ formatHumanReadableDuration(previewSeconds) }} of activity on the
                    shown day.
                </p>
            </div>
        </template>

        <template #footer>
            <SecondaryButton @click="show = false">Cancel</SecondaryButton>
            <PrimaryButton class="ms-3" :disabled="saving" @click="submit">
                {{ rule ? 'Save rule' : 'Create rule' }}
            </PrimaryButton>
        </template>
    </DialogModal>
</template>
