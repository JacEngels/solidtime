<script setup lang="ts">
import { PencilIcon, PlusIcon, TrashIcon } from '@heroicons/vue/20/solid';
import DialogModal from '@/packages/ui/src/DialogModal.vue';
import SecondaryButton from '@/packages/ui/src/Buttons/SecondaryButton.vue';
import type { ActivityRule, Project, Task } from '@/packages/api/src';

const show = defineModel<boolean>('show', { default: false });

const props = defineProps<{
    rules: ActivityRule[];
    projects: Project[];
    tasks: Task[];
}>();

const emit = defineEmits<{
    create: [];
    edit: [rule: ActivityRule];
    delete: [rule: ActivityRule];
}>();

const matchLabels = { equals: 'is', contains: 'contains', starts_with: 'starts with' };

function conditions(rule: ActivityRule): string {
    const parts: string[] = [];
    if (rule.app_pattern) parts.push(`App ${matchLabels[rule.app_match]} "${rule.app_pattern}"`);
    if (rule.title_pattern)
        parts.push(`Title ${matchLabels[rule.title_match]} "${rule.title_pattern}"`);
    if (rule.url_pattern) parts.push(`URL ${matchLabels[rule.url_match]} "${rule.url_pattern}"`);
    return parts.join(' and ');
}

function target(rule: ActivityRule): { label: string; color: string } {
    const project = props.projects.find((p) => p.id === rule.project_id);
    const task = props.tasks.find((t) => t.id === rule.task_id);
    const name = project ? project.name + (task ? ` › ${task.name}` : '') : 'No project';
    return {
        label: rule.description ? `${name} · ${rule.description}` : name,
        color: project?.color ?? '#94a3b8',
    };
}
</script>

<template>
    <DialogModal closeable :show="show" @close="show = false">
        <template #title>Activity rules</template>

        <template #content>
            <p class="mb-4 text-sm">
                Rules assign matching activity to a project on the Activity page. They are personal:
                nobody else in the organization sees them. When several rules match, the one with
                the highest priority wins. What you assign by hand always goes first.
            </p>
            <ul
                v-if="rules.length"
                class="divide-y divide-default-background-separator rounded-md border border-card-border"
                data-testid="activity_rules_list">
                <li v-for="rule in rules" :key="rule.id" class="flex items-center gap-3 px-3 py-2">
                    <span
                        class="h-2.5 w-2.5 shrink-0 rounded-full"
                        :style="{ backgroundColor: target(rule).color }" />
                    <div class="min-w-0 flex-1">
                        <div class="truncate text-sm text-text-primary">
                            {{ target(rule).label }}
                        </div>
                        <div class="truncate text-xs text-text-tertiary">
                            {{ conditions(rule) }}
                            <template v-if="rule.priority !== 0">
                                · priority {{ rule.priority }}</template
                            >
                        </div>
                    </div>
                    <button
                        type="button"
                        class="rounded p-1 text-text-tertiary hover:text-text-primary"
                        :aria-label="`Edit rule ${target(rule).label}`"
                        @click="emit('edit', rule)">
                        <PencilIcon class="h-4 w-4" />
                    </button>
                    <button
                        type="button"
                        class="rounded p-1 text-text-tertiary hover:text-red-500"
                        :aria-label="`Delete rule ${target(rule).label}`"
                        @click="emit('delete', rule)">
                        <TrashIcon class="h-4 w-4" />
                    </button>
                </li>
            </ul>
            <p v-else class="text-sm text-text-tertiary">
                No rules yet. Turn on "Always assign these" when you assign an app, website or
                document, or start from scratch.
            </p>
        </template>

        <template #footer>
            <SecondaryButton :icon="PlusIcon" @click="emit('create')">New rule</SecondaryButton>
            <SecondaryButton class="ms-3" @click="show = false">Close</SecondaryButton>
        </template>
    </DialogModal>
</template>
