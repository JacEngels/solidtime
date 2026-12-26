<script setup lang="ts">
import { computed, nextTick, ref, watch } from 'vue';
import { CheckCircleIcon, ChevronDownIcon, PlusIcon, XMarkIcon } from '@heroicons/vue/20/solid';
import SecondaryButton from '../Buttons/SecondaryButton.vue';
import PrimaryButton from '../Buttons/PrimaryButton.vue';
import {
    DropdownMenu,
    DropdownMenuContent,
    DropdownMenuItem,
    DropdownMenuTrigger,
} from '../dropdown-menu';
import type { DayEntry, DayLine, EntryMode } from './activityDay';
import { longDuration, shortDuration, type Span } from './activityTimeline';

export interface CardLine {
    line: DayLine;
    description: string;
    mode: EntryMode;
    /** Number of entries and the times when logged per block of work */
    blocks: Span[];
    taskName: string | null;
    isBusy: boolean;
}

const props = defineProps<{
    projectId: string | null;
    name: string;
    clientName: string | null;
    color: string;
    seconds: number;
    lines: CardLine[];
    /** Time entries of the project that were not made from activity */
    entries: DayEntry[];
    /** Whether there is a selection that can be moved to a line */
    canMoveSelection: boolean;
    clock: (ms: number) => string;
}>();

const emit = defineEmits<{
    describe: [line: DayLine, description: string];
    mode: [line: DayLine, mode: EntryMode];
    log: [line: DayLine];
    undo: [line: DayLine];
    'add-line': [];
    'remove-line': [line: DayLine];
    'move-selection': [line: DayLine];
    'edit-entry': [id: string];
}>();

const root = ref<HTMLElement | null>(null);

/** Puts the cursor in the description of a line, unless it already has one */
async function focusLine(key: string) {
    await nextTick();
    const field = [...(root.value?.querySelectorAll('textarea') ?? [])].find(
        (textarea) => textarea.dataset.lineKey === key
    );
    if (field && !field.value) {
        field.focus({ preventScroll: true });
        field.scrollIntoView({ block: 'nearest' });
    }
}
defineExpose({ focusLine });

function span(spans: Span[]): string {
    if (!spans.length) return '';
    return `${props.clock(spans[0]!.start)}–${props.clock(spans[spans.length - 1]!.end)}`;
}

function loggedText(line: DayLine): string {
    const count = line.line?.time_entry_ids.length ?? 0;
    const times = span(line.entries);
    return [count > 1 ? `${count} entries` : 'Logged', times].filter(Boolean).join(' · ');
}

function changeText(line: DayLine): string {
    const difference = line.seconds - (line.line?.logged_seconds ?? 0);
    return `${shortDuration(Math.abs(difference))} ${difference > 0 ? 'added' : 'less'} since logging`;
}

// Logging without a description points at the empty field instead
const missing = ref<string | null>(null);
watch(
    () => props.lines.map((item) => item.description),
    () => (missing.value = null)
);
function log(item: CardLine) {
    if (item.description.trim()) emit('log', item.line);
    else {
        missing.value = item.line.key;
        focusLine(item.line.key);
    }
}

const isMultiple = computed(() => props.lines.length > 1);
const modes: { value: EntryMode; label: string; note: string }[] = [
    { value: 'total', label: 'One entry', note: 'Exact day total, placed in free time' },
    { value: 'blocks', label: 'One entry per work block', note: 'Follows when you worked on it' },
];
</script>

<template>
    <section
        ref="root"
        class="rounded-lg border border-card-border bg-card-background p-3"
        data-testid="activity_project_card"
        :aria-label="name">
        <div class="flex items-center gap-2">
            <span class="h-2.5 w-2.5 shrink-0 rounded-full" :style="{ backgroundColor: color }" />
            <span class="min-w-0 truncate text-sm font-semibold text-text-primary">{{ name }}</span>
            <span class="min-w-0 flex-1 truncate text-xs text-text-tertiary">{{ clientName }}</span>
            <span class="shrink-0 text-[15px] font-semibold tabular-nums text-text-primary">
                {{ longDuration(seconds) }}
            </span>
        </div>

        <div
            v-for="(item, index) in lines"
            :key="item.line.key"
            data-testid="activity_line"
            :class="[
                index ? 'mt-3 border-t border-default-background-separator pt-3' : 'mt-2.5',
                { 'opacity-60': item.isBusy },
            ]">
            <div
                v-if="isMultiple || item.taskName"
                class="mb-1.5 flex items-center gap-2 text-xs text-text-tertiary">
                <span class="min-w-0 flex-1 truncate">
                    {{ item.taskName ?? `Entry ${index + 1}` }}
                </span>
                <span class="tabular-nums text-text-secondary">
                    {{ longDuration(item.line.seconds) }}
                </span>
                <button
                    v-if="
                        item.line.line && !item.line.line.is_default && item.line.status === 'open'
                    "
                    type="button"
                    class="rounded p-0.5 hover:text-text-primary"
                    aria-label="Remove this entry"
                    title="Remove; its activity goes back to the first entry"
                    @click="emit('remove-line', item.line)">
                    <XMarkIcon class="h-3.5 w-3.5" />
                </button>
            </div>

            <template v-if="item.line.status === 'logged'">
                <p class="whitespace-pre-wrap break-words text-sm text-text-secondary">
                    {{ item.description }}
                </p>
                <div class="mt-2 flex items-center gap-1.5 text-xs text-text-tertiary">
                    <CheckCircleIcon class="h-4 w-4 text-green-500" />
                    <span class="min-w-0 flex-1 truncate">{{ loggedText(item.line) }}</span>
                    <button
                        type="button"
                        class="font-medium text-accent-400 hover:underline"
                        :disabled="item.isBusy"
                        title="Deletes the time entries, so you can log again"
                        @click="emit('undo', item.line)">
                        Undo
                    </button>
                </div>
            </template>

            <template v-else>
                <textarea
                    :value="item.description"
                    :data-line-key="item.line.key"
                    rows="2"
                    :disabled="item.isBusy"
                    maxlength="5000"
                    placeholder="What did you work on?"
                    :aria-label="`Description for ${name}`"
                    :aria-invalid="missing === item.line.key"
                    class="block w-full resize-none rounded-md border-input-border bg-input-background px-2.5 py-2 text-sm text-text-primary shadow-sm [field-sizing:content] placeholder:text-text-tertiary focus:border-transparent focus:ring-ring"
                    @input="
                        emit('describe', item.line, ($event.target as HTMLTextAreaElement).value)
                    "
                    @keydown.meta.enter.prevent="log(item)"
                    @keydown.ctrl.enter.prevent="log(item)" />

                <div class="mt-2 flex min-h-[30px] items-center gap-2 text-xs text-text-tertiary">
                    <template v-if="!item.line.seconds && item.line.status === 'open'">
                        <span class="flex-1">
                            {{
                                canMoveSelection
                                    ? 'Add the selected activity to this entry'
                                    : 'Select activity for this entry'
                            }}
                        </span>
                        <SecondaryButton
                            v-if="canMoveSelection"
                            size="small"
                            @click="emit('move-selection', item.line)">
                            Move here
                        </SecondaryButton>
                    </template>
                    <template v-else>
                        <span
                            v-if="item.line.status === 'changed'"
                            class="flex-1 text-amber-500"
                            data-testid="activity_line_changed">
                            {{ changeText(item.line) }}
                        </span>
                        <DropdownMenu v-else>
                            <DropdownMenuTrigger
                                class="flex min-w-0 flex-1 items-center gap-1 rounded text-left hover:text-text-primary focus-visible:outline-none focus-visible:ring-2 focus-visible:ring-ring"
                                data-testid="activity_line_mode">
                                <span class="truncate">
                                    {{
                                        item.mode === 'total'
                                            ? 'One entry'
                                            : item.blocks.length === 1
                                              ? '1 block'
                                              : `${item.blocks.length} blocks`
                                    }}
                                    · {{ span(item.blocks) }}
                                </span>
                                <ChevronDownIcon class="h-3.5 w-3.5 shrink-0" />
                            </DropdownMenuTrigger>
                            <DropdownMenuContent align="start" class="w-64">
                                <DropdownMenuItem
                                    v-for="option in modes"
                                    :key="option.value"
                                    :class="{ 'bg-accent/60': option.value === item.mode }"
                                    @select="emit('mode', item.line, option.value)">
                                    <span>
                                        <span class="block font-medium">
                                            {{ option.label }}
                                            <template v-if="option.value === 'blocks'">
                                                ({{ item.blocks.length }})
                                            </template>
                                        </span>
                                        <span class="block text-xs text-text-tertiary">
                                            {{ option.note }}
                                        </span>
                                    </span>
                                </DropdownMenuItem>
                            </DropdownMenuContent>
                        </DropdownMenu>
                        <button
                            v-if="item.line.status === 'changed' && !item.line.seconds"
                            type="button"
                            class="font-medium text-accent-400 hover:underline"
                            @click="emit('undo', item.line)">
                            Remove entry
                        </button>
                        <component
                            :is="item.description.trim() ? PrimaryButton : SecondaryButton"
                            v-else
                            type="button"
                            class="!h-[30px] !px-2.5 !text-xs"
                            :class="{ 'opacity-60': !item.description.trim() }"
                            :loading="item.isBusy"
                            data-testid="activity_log_line"
                            @click="log(item)">
                            {{
                                item.line.status === 'changed'
                                    ? 'Update entry'
                                    : `Log ${longDuration(item.line.seconds)}`
                            }}
                        </component>
                    </template>
                </div>
                <p v-if="missing === item.line.key" class="mt-1 text-xs text-red-500" role="alert">
                    Add a description to log this time.
                </p>
            </template>
        </div>

        <div
            v-for="(entry, index) in entries"
            :key="entry.id"
            data-testid="activity_card_entry"
            :class="
                index || lines.length
                    ? 'mt-3 border-t border-default-background-separator pt-3'
                    : 'mt-2.5'
            ">
            <p class="break-words text-sm text-text-secondary">
                {{ entry.description || 'No description' }}
            </p>
            <div class="mt-1.5 flex items-center gap-1.5 text-xs text-text-tertiary">
                <CheckCircleIcon class="h-4 w-4 text-green-500" />
                <span class="flex-1 truncate">
                    {{ entry.isRunning ? 'Timer running' : 'Time entry' }} · {{ span([entry]) }}
                </span>
                <button
                    v-if="!entry.isRunning"
                    type="button"
                    class="font-medium text-accent-400 hover:underline"
                    @click="emit('edit-entry', entry.id)">
                    Edit
                </button>
            </div>
        </div>

        <button
            v-if="projectId && lines.length"
            type="button"
            class="mt-2 flex items-center gap-1 text-xs text-text-tertiary hover:text-text-primary"
            data-testid="activity_add_line"
            @click="emit('add-line')">
            <PlusIcon class="h-3.5 w-3.5" />
            Add another entry
        </button>
    </section>
</template>
