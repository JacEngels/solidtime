<script setup lang="ts">
import { computed } from 'vue';
import { percentage } from '@/utils/dashboard';

const props = defineProps<{
    label: string;
    /** Used part, e.g. 0.8; NaN when there is no budget */
    fraction: number;
    detail: string;
}>();

const width = computed(() =>
    Number.isFinite(props.fraction) ? `${Math.min(100, Math.max(0, props.fraction * 100))}%` : '0%'
);
const over = computed(() => Number.isFinite(props.fraction) && props.fraction > 1);
</script>

<template>
    <div>
        <div class="flex justify-between text-sm pb-1.5">
            <span class="font-medium text-text-primary">{{ label }}</span>
            <span class="tabular-nums" :class="over ? 'text-red-500' : 'text-text-secondary'">
                {{ percentage(fraction) }}
            </span>
        </div>
        <div class="h-2 rounded-full bg-secondary overflow-hidden">
            <div
                class="h-full rounded-full transition-all"
                :class="over ? 'bg-red-500' : 'bg-accent-400'"
                :style="{ width }"></div>
        </div>
        <p class="text-xs text-text-tertiary pt-1.5 tabular-nums">{{ detail }}</p>
    </div>
</template>
