<script setup lang="ts">
import { computed } from 'vue';
import { appColor, type ActivityGroup } from './activityTimeline';
import { formatHumanReadableDuration } from '../utils/time';

const props = defineProps<{
    groups: ActivityGroup[];
    selectedKey: string | null;
    emptyText: string;
}>();

const emit = defineEmits<{
    select: [group: ActivityGroup];
}>();

const maxSeconds = computed(() => props.groups[0]?.seconds ?? 0);
</script>

<template>
    <ul v-if="groups.length" class="divide-y divide-default-background-separator">
        <li v-for="group in groups" :key="group.key">
            <button
                type="button"
                data-testid="activity_group"
                class="group w-full px-3 py-2 text-left transition hover:bg-card-background-active"
                :class="{ 'bg-accent-300/10': selectedKey === group.key }"
                @click="emit('select', group)">
                <div class="flex items-center gap-2">
                    <span
                        class="h-2.5 w-2.5 shrink-0 rounded-sm"
                        :style="{ backgroundColor: appColor(group.appName) }" />
                    <span class="min-w-0 flex-1 truncate text-sm text-text-primary">
                        {{ group.label }}
                    </span>
                    <span class="shrink-0 text-xs tabular-nums text-text-secondary">
                        {{ formatHumanReadableDuration(group.seconds) }}
                    </span>
                </div>
                <div class="mt-1 flex items-center gap-2 pl-4.5">
                    <span
                        v-if="group.detail"
                        class="min-w-0 flex-1 truncate text-xs text-text-tertiary">
                        {{ group.detail }}
                    </span>
                    <span v-else class="flex-1" />
                    <span class="h-1 w-24 shrink-0 overflow-hidden rounded bg-tertiary">
                        <span
                            class="block h-full rounded"
                            :style="{
                                width: (maxSeconds ? (group.seconds / maxSeconds) * 100 : 0) + '%',
                                backgroundColor: appColor(group.appName),
                            }" />
                    </span>
                </div>
            </button>
        </li>
    </ul>
    <p v-else class="px-3 py-6 text-center text-sm text-text-tertiary">{{ emptyText }}</p>
</template>
