<script setup lang="ts">
import { computed, nextTick, onMounted, ref, useId } from 'vue';
import { MagnifyingGlassIcon, PlusIcon } from '@heroicons/vue/20/solid';
import { Switch } from '../switch';

export interface PickerProject {
    id: string;
    name: string;
    clientName: string | null;
    color: string;
    /** Lines of the project on the shown day; empty when there is no work on it yet */
    lines: { id: string | null; label: string }[];
}

export interface PickedProject {
    projectId: string;
    /** Line to add the activity to; null for the default line */
    lineId: string | null;
    /** Make a new line with its own description and time entry */
    separateLine: boolean;
    always: boolean;
}

const props = defineProps<{
    projects: PickerProject[];
    /** Projects used last, shown first */
    recentIds: string[];
    /** What "Always assign these" saves rules for; 0 when no rule can be made */
    ruleCount: number;
    canCreateProject: boolean;
}>();

const emit = defineEmits<{
    pick: [picked: PickedProject];
    /** Create a project with this name first */
    create: [name: string, always: boolean];
}>();

const search = ref('');
const always = ref(false);
const active = ref(0);
const input = ref<HTMLInputElement | null>(null);
const list = ref<HTMLElement | null>(null);
const listId = useId();

onMounted(async () => {
    await nextTick();
    input.value?.focus({ preventScroll: true });
});

const query = computed(() => search.value.trim());

const sections = computed(() => {
    const needle = query.value.toLowerCase();
    if (needle) {
        const matching = props.projects.filter((project) =>
            `${project.name} ${project.clientName ?? ''}`.toLowerCase().includes(needle)
        );
        // Projects that start with the text first
        const starts = (project: PickerProject) =>
            project.name.toLowerCase().startsWith(needle) ? 0 : 1;
        return [{ title: null, projects: matching.sort((a, b) => starts(a) - starts(b)) }];
    }
    const recent = props.recentIds
        .map((id) => props.projects.find((project) => project.id === id))
        .filter((project): project is PickerProject => project !== undefined);
    const rest = props.projects.filter((project) => !recent.includes(project));
    return [
        { title: 'Recent', projects: recent },
        { title: recent.length ? 'All projects' : null, projects: rest },
    ].filter((section) => section.projects.length);
});

interface Option {
    key: string;
    project: PickerProject;
    /** A specific line below its project */
    line: { id: string | null; label: string } | null;
}

function optionsOf(project: PickerProject): Option[] {
    return [
        { key: project.id, project, line: null },
        ...(project.lines.length > 1
            ? project.lines.map((line) => ({
                  key: `${project.id}:${line.id ?? ''}`,
                  project,
                  line,
              }))
            : []),
    ];
}

const options = computed(() =>
    sections.value.flatMap((section) => section.projects.flatMap(optionsOf))
);
const canCreate = computed(
    () =>
        props.canCreateProject &&
        query.value !== '' &&
        !props.projects.some((project) => project.name.toLowerCase() === query.value.toLowerCase())
);

function pick(option: Option, separateLine = false) {
    emit('pick', {
        projectId: option.project.id,
        lineId: option.line?.id ?? null,
        separateLine,
        always: always.value && props.ruleCount > 0,
    });
}

function create() {
    emit('create', query.value, always.value && props.ruleCount > 0);
}

function move(step: number) {
    const count = options.value.length;
    if (!count) return;
    active.value = (active.value + step + count) % count;
    nextTick(() =>
        list.value?.querySelector('[data-active=true]')?.scrollIntoView({ block: 'nearest' })
    );
}

function onKeydown(event: KeyboardEvent) {
    // Escape closes the menu around the picker; other keys must not reach it, because it
    // would jump to the item that starts with the typed letter
    if (event.key === 'Escape') return;
    event.stopPropagation();
    if (event.key === 'ArrowDown') move(1);
    else if (event.key === 'ArrowUp') move(-1);
    else if (event.key === 'Enter') {
        const option = options.value[active.value];
        if (option) pick(option);
        else if (canCreate.value) create();
    } else return;
    event.preventDefault();
}
</script>

<template>
    <div class="w-80 text-sm" data-testid="activity_project_picker" @keydown="onKeydown">
        <div class="relative p-1">
            <MagnifyingGlassIcon
                class="pointer-events-none absolute left-3 top-1/2 h-4 w-4 -translate-y-1/2 text-text-tertiary" />
            <input
                ref="input"
                v-model="search"
                type="text"
                role="combobox"
                aria-expanded="true"
                :aria-controls="listId"
                aria-label="Search projects or clients"
                placeholder="Search projects or clients"
                autocomplete="off"
                class="h-8 w-full rounded-md border border-input-border bg-input-background pl-8 pr-2 text-sm text-text-primary placeholder:text-text-tertiary focus:border-transparent focus:ring-2 focus:ring-ring"
                @input="active = 0" />
        </div>

        <div :id="listId" ref="list" role="listbox" class="max-h-72 overflow-y-auto px-1 pb-1">
            <template v-for="section in sections" :key="section.title ?? ''">
                <div
                    v-if="section.title"
                    class="px-2 pb-1 pt-2 text-xs font-medium text-text-tertiary">
                    {{ section.title }}
                </div>
                <template v-for="project in section.projects" :key="project.id">
                    <div
                        v-for="option in optionsOf(project)"
                        :key="option.key"
                        class="group/option flex items-center rounded-sm"
                        :class="{ 'bg-accent': options[active]?.key === option.key }"
                        :data-active="options[active]?.key === option.key"
                        @pointermove="
                            active = options.findIndex((other) => other.key === option.key)
                        ">
                        <button
                            type="button"
                            role="option"
                            tabindex="-1"
                            :aria-selected="options[active]?.key === option.key"
                            data-testid="activity_project_option"
                            class="flex min-w-0 flex-1 items-center gap-2 px-2 py-1.5 text-left"
                            :class="{ 'pl-7': option.line }"
                            @click="pick(option)">
                            <template v-if="option.line">
                                <span class="truncate text-xs text-text-secondary">
                                    {{ option.line.label }}
                                </span>
                            </template>
                            <template v-else>
                                <span
                                    class="h-2.5 w-2.5 shrink-0 rounded-full"
                                    :style="{ backgroundColor: project.color }" />
                                <span class="max-w-[65%] shrink-0 truncate text-text-primary">
                                    {{ project.name }}
                                </span>
                                <span class="min-w-0 truncate text-xs text-text-tertiary">
                                    {{ project.clientName }}
                                </span>
                            </template>
                        </button>
                        <button
                            v-if="!option.line && project.lines.length"
                            type="button"
                            tabindex="-1"
                            class="mr-1 shrink-0 rounded px-1.5 py-0.5 text-xs text-text-tertiary hover:bg-card-background-active hover:text-text-primary"
                            :aria-label="`Separate entry for ${project.name}`"
                            title="Give this its own description and time entry"
                            @click="pick(option, true)">
                            + Separate
                        </button>
                    </div>
                </template>
            </template>
            <p
                v-if="!options.length && !canCreate"
                class="px-2 py-4 text-center text-xs text-text-tertiary">
                No projects found
            </p>
        </div>

        <button
            v-if="canCreate"
            type="button"
            class="flex w-full items-center gap-2 border-t border-border-secondary px-3 py-2 text-left hover:bg-accent"
            @click="create">
            <PlusIcon class="h-4 w-4 text-text-tertiary" />
            <span class="truncate">Create project "{{ query }}"</span>
        </button>

        <label
            v-if="ruleCount"
            class="flex cursor-pointer items-center justify-between gap-3 border-t border-border-secondary px-3 py-2.5">
            <span>
                <span class="block font-medium text-text-primary">
                    Always assign {{ ruleCount === 1 ? 'this' : 'these' }}
                </span>
                <span class="block text-xs text-text-tertiary">
                    Saves {{ ruleCount === 1 ? 'a rule' : `${ruleCount} rules` }} for next time
                </span>
            </span>
            <Switch v-model="always" data-testid="activity_always" aria-label="Always assign" />
        </label>
    </div>
</template>
