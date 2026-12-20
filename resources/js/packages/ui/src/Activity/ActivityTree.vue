<script setup lang="ts">
import { computed, ref } from 'vue';
import { ChevronRightIcon } from '@heroicons/vue/20/solid';
import ActivityIcon from './ActivityIcon.vue';
import {
    appColor,
    iconKey,
    nodeIconKey,
    type ActivityAppNode,
    type ActivityNode,
} from './activityTimeline';
import { formatHumanReadableDuration } from '../utils/time';

const props = defineProps<{
    tree: ActivityAppNode[];
    selectedKeys: Set<string>;
    /** Uploaded icons by iconKey() */
    icons: Record<string, string>;
    /** Show the items of every app, e.g. while filtering */
    expandAll?: boolean;
    emptyText: string;
}>();

const emit = defineEmits<{
    /** additive: add to (or remove from) the selection instead of replacing it */
    select: [node: ActivityNode, additive: boolean];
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

const maxSeconds = computed(() => props.tree[0]?.seconds ?? 0);
</script>

<template>
    <ul v-if="tree.length" class="divide-y divide-default-background-separator">
        <li v-for="app in tree" :key="app.key" data-testid="activity_app">
            <div
                class="flex items-start gap-1.5 py-2 pl-1.5 pr-3 transition hover:bg-card-background-active"
                :class="{ 'bg-accent-300/10': selectedKeys.has(app.key) }">
                <button
                    type="button"
                    class="mt-0.5 rounded p-0.5 text-text-tertiary hover:text-text-primary"
                    :aria-label="isExpanded(app) ? 'Collapse' : 'Expand'"
                    :aria-expanded="isExpanded(app)"
                    data-testid="activity_app_toggle"
                    @click="toggleExpanded(app)">
                    <ChevronRightIcon
                        class="h-4 w-4 transition-transform"
                        :class="{ 'rotate-90': isExpanded(app) }" />
                </button>
                <input
                    type="checkbox"
                    class="mt-1 shrink-0 rounded border-input-border"
                    :checked="selectedKeys.has(app.key)"
                    :aria-label="`Select ${app.label}`"
                    @click.stop
                    @change="emit('select', app, true)" />
                <button
                    type="button"
                    data-testid="activity_group"
                    class="min-w-0 flex-1 text-left"
                    @click="onRowClick(app, $event)">
                    <div class="flex items-start gap-2">
                        <ActivityIcon class="mt-0.5" :src="iconFor(app)" :name="app.appName" />
                        <span
                            class="min-w-0 flex-1 break-words text-sm font-medium text-text-primary">
                            {{ app.label }}
                        </span>
                        <span class="shrink-0 text-xs tabular-nums text-text-secondary">
                            {{ formatHumanReadableDuration(app.seconds) }}
                        </span>
                    </div>
                    <div class="mt-1 flex items-center gap-2 pl-6">
                        <span class="flex-1 text-xs text-text-tertiary">
                            {{ app.items.length }}
                            {{ app.items.length === 1 ? 'item' : 'items' }}
                        </span>
                        <span class="h-1 w-24 shrink-0 overflow-hidden rounded bg-tertiary">
                            <span
                                class="block h-full rounded"
                                :style="{
                                    width:
                                        (maxSeconds ? (app.seconds / maxSeconds) * 100 : 0) + '%',
                                    backgroundColor: appColor(app.appName),
                                }" />
                        </span>
                    </div>
                </button>
            </div>

            <ul v-if="isExpanded(app)" class="pb-1">
                <li
                    v-for="item in app.items"
                    :key="item.key"
                    data-testid="activity_item"
                    class="flex items-start gap-1.5 py-1.5 pl-8 pr-3 transition hover:bg-card-background-active"
                    :class="{ 'bg-accent-300/10': selectedKeys.has(item.key) }">
                    <input
                        type="checkbox"
                        class="mt-0.5 shrink-0 rounded border-input-border"
                        :checked="selectedKeys.has(item.key)"
                        :aria-label="`Select ${item.label}`"
                        @click.stop
                        @change="emit('select', item, true)" />
                    <button
                        type="button"
                        data-testid="activity_group"
                        class="flex min-w-0 flex-1 items-start gap-2 text-left"
                        @click="onRowClick(item, $event)">
                        <ActivityIcon
                            class="mt-0.5"
                            :src="iconFor(item)"
                            :name="item.domain ?? item.appName"
                            :size="14" />
                        <span class="min-w-0 flex-1 break-words text-xs text-text-primary">
                            {{ item.label }}
                        </span>
                        <span class="shrink-0 text-xs tabular-nums text-text-secondary">
                            {{ formatHumanReadableDuration(item.seconds) }}
                        </span>
                    </button>
                </li>
            </ul>
        </li>
    </ul>
    <p v-else class="px-3 py-6 text-center text-sm text-text-tertiary">{{ emptyText }}</p>
</template>
