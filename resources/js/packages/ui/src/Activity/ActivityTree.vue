<script setup lang="ts">
import { computed, ref } from 'vue';
import { ChevronRightIcon } from '@heroicons/vue/20/solid';
import ActivityIcon from './ActivityIcon.vue';
import {
    iconKey,
    longDuration,
    nodeIconKey,
    type ActivityAppNode,
    type ActivityNode,
} from './activityTimeline';

const props = defineProps<{
    tree: ActivityAppNode[];
    selectedKeys: Set<string>;
    /** Uploaded icons by iconKey() */
    icons: Record<string, string>;
    /** Project of a node, when all its activity belongs to the same one */
    projectOf: (node: ActivityNode) => { name: string; color: string } | null;
    /** Show the items of every app, e.g. while filtering */
    expandAll?: boolean;
}>();

const emit = defineEmits<{
    /** additive: add to (or remove from) the selection instead of replacing it */
    select: [node: ActivityNode, additive: boolean];
    /** Right-click, before the menu opens */
    menu: [node: ActivityNode];
}>();

const expanded = ref(new Set<string>());

function isExpanded(app: ActivityAppNode): boolean {
    return props.expandAll || expanded.value.has(app.key);
}

function toggleExpanded(app: ActivityAppNode) {
    const next = new Set(expanded.value);
    if (next.has(app.key)) next.delete(app.key);
    else next.add(app.key);
    expanded.value = next;
}

function onRowClick(node: ActivityNode, event: MouseEvent) {
    emit('select', node, event.metaKey || event.ctrlKey || event.shiftKey);
}

function iconFor(node: ActivityNode): string | null {
    return props.icons[nodeIconKey(node)] ?? props.icons[iconKey('app', node.appName)] ?? null;
}

interface Row {
    node: ActivityNode;
    app: ActivityAppNode | null;
    project: { name: string; color: string } | null;
}

const groups = computed(() =>
    props.tree.map((app) => ({
        app,
        rows: [
            { node: app, app, project: props.projectOf(app) },
            ...(isExpanded(app)
                ? app.items.map((node) => ({ node, app: null, project: props.projectOf(node) }))
                : []),
        ] satisfies Row[],
    }))
);
</script>

<template>
    <ul class="divide-y divide-default-background-separator">
        <li v-for="group in groups" :key="group.app.key" data-testid="activity_app" class="py-0.5">
            <div
                v-for="{ node, app, project } in group.rows"
                :key="node.key"
                :data-testid="app ? 'activity_app_row' : 'activity_item'"
                class="flex items-center gap-2 pr-3 transition"
                :class="[
                    app ? 'py-2 pl-2' : 'py-1.5 pl-9',
                    selectedKeys.has(node.key)
                        ? 'bg-accent-500/15'
                        : 'hover:bg-card-background-active',
                ]"
                @contextmenu="emit('menu', node)">
                <button
                    v-if="app"
                    type="button"
                    class="rounded p-0.5 text-text-tertiary hover:text-text-primary"
                    :aria-label="isExpanded(app) ? `Collapse ${app.label}` : `Expand ${app.label}`"
                    :aria-expanded="isExpanded(app)"
                    data-testid="activity_app_toggle"
                    @click="toggleExpanded(app)">
                    <ChevronRightIcon
                        class="h-4 w-4 transition-transform"
                        :class="{ 'rotate-90': isExpanded(app) }" />
                </button>
                <input
                    type="checkbox"
                    class="h-4 w-4 shrink-0 rounded border-input-border bg-transparent text-accent-500 focus:ring-ring focus:ring-offset-0"
                    :checked="selectedKeys.has(node.key)"
                    :aria-label="`Select ${node.label}`"
                    @change="emit('select', node, true)" />
                <button
                    type="button"
                    data-testid="activity_group"
                    class="flex min-w-0 flex-1 items-center gap-2 text-left"
                    :title="node.label"
                    @click="onRowClick(node, $event)">
                    <ActivityIcon
                        :src="iconFor(node)"
                        :name="node.domain ?? node.appName"
                        :size="app ? 16 : 14" />
                    <span
                        class="min-w-0 flex-1 truncate text-sm"
                        :class="app ? 'font-medium text-text-primary' : 'text-text-secondary'">
                        {{ node.label }}
                    </span>
                    <span
                        v-if="project"
                        class="h-2 w-2 shrink-0 rounded-full"
                        :title="project.name"
                        :style="{ backgroundColor: project.color }" />
                    <span class="shrink-0 text-xs tabular-nums text-text-secondary">
                        {{ longDuration(node.seconds) }}
                    </span>
                </button>
            </div>
        </li>
    </ul>
</template>
