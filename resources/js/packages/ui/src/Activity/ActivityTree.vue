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

function isExpanded(node: ActivityNode): boolean {
    return props.expandAll || expanded.value.has(node.key);
}

function toggleExpanded(node: ActivityNode) {
    const next = new Set(expanded.value);
    if (next.has(node.key)) next.delete(node.key);
    else next.add(node.key);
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
    /** 0: app, 1: website or document, 2: page */
    depth: 0 | 1 | 2;
    project: { name: string; color: string } | null;
}

function rowsOf(node: ActivityNode, depth: Row['depth']): Row[] {
    const row = { node, depth, project: props.projectOf(node) };
    if (!node.items || !isExpanded(node)) return [row];
    return [row, ...node.items.flatMap((item) => rowsOf(item, depth === 0 ? 1 : 2))];
}

const groups = computed(() => props.tree.map((app) => ({ app, rows: rowsOf(app, 0) })));

const ROW_CLASSES = ['py-2 pl-2', 'py-1.5 pl-9', 'py-1 pl-[4.25rem]'];
const TEST_IDS = ['activity_app_row', 'activity_item', 'activity_page'];
</script>

<template>
    <ul class="divide-y divide-default-background-separator">
        <li v-for="group in groups" :key="group.app.key" data-testid="activity_app" class="py-0.5">
            <div
                v-for="{ node, depth, project } in group.rows"
                :key="node.key"
                :data-testid="TEST_IDS[depth]"
                class="flex items-center gap-2 pr-3 transition"
                :class="[
                    ROW_CLASSES[depth],
                    selectedKeys.has(node.key)
                        ? 'bg-accent-500/15'
                        : 'hover:bg-card-background-active',
                ]"
                @contextmenu="emit('menu', node)">
                <button
                    v-if="node.items"
                    type="button"
                    class="rounded p-0.5 text-text-tertiary hover:text-text-primary"
                    :aria-label="
                        isExpanded(node) ? `Collapse ${node.label}` : `Expand ${node.label}`
                    "
                    :aria-expanded="isExpanded(node)"
                    :data-testid="depth === 0 ? 'activity_app_toggle' : 'activity_website_toggle'"
                    @click="toggleExpanded(node)">
                    <ChevronRightIcon
                        class="h-4 w-4 transition-transform"
                        :class="{ 'rotate-90': isExpanded(node) }" />
                </button>
                <!-- Keeps documents in line with websites, which have a chevron -->
                <span v-else-if="depth === 1" class="w-5 shrink-0" />
                <input
                    type="checkbox"
                    class="h-4 w-4 shrink-0 rounded border-input-border bg-transparent text-accent-500 focus:ring-ring focus:ring-offset-0"
                    :checked="selectedKeys.has(node.key)"
                    :aria-label="`Select ${node.address ?? node.label}`"
                    @change="emit('select', node, true)" />
                <button
                    type="button"
                    data-testid="activity_group"
                    class="flex min-w-0 flex-1 items-center gap-2 text-left"
                    :title="node.address ?? node.label"
                    @click="onRowClick(node, $event)">
                    <ActivityIcon
                        v-if="depth < 2"
                        :src="iconFor(node)"
                        :name="node.domain ?? node.appName"
                        :size="depth === 0 ? 16 : 14" />
                    <span
                        class="min-w-0 flex-1 truncate text-sm"
                        :class="
                            depth === 0 ? 'font-medium text-text-primary' : 'text-text-secondary'
                        ">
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
