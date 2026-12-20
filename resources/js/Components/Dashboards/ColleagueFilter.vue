<script setup lang="ts">
import { CheckIcon } from '@heroicons/vue/20/solid';
import type { Colleague } from '@/utils/dashboard';
import { useDashboardFormat } from './useDashboardFormat';

defineProps<{
    colleagues: Colleague[];
    excluded: string[];
}>();
const emit = defineEmits<{ toggle: [memberId: string] }>();
const { duration } = useDashboardFormat();
</script>

<template>
    <div
        v-if="colleagues.length > 1"
        class="flex flex-wrap items-center gap-2 rounded-lg border border-card-border bg-card-background shadow-card px-4 py-3"
        data-testid="dashboard_colleague_filter">
        <span class="text-sm font-medium text-text-secondary mr-1">Included colleagues:</span>
        <button
            v-for="colleague in colleagues"
            :key="colleague.id"
            type="button"
            :aria-pressed="!excluded.includes(colleague.id)"
            class="inline-flex items-center gap-1.5 rounded-full border px-3 py-1 text-sm transition"
            :class="
                excluded.includes(colleague.id)
                    ? 'border-border-secondary text-text-tertiary line-through'
                    : 'border-accent-400/60 bg-accent-400/10 text-text-primary'
            "
            @click="emit('toggle', colleague.id)">
            <CheckIcon v-if="!excluded.includes(colleague.id)" class="w-3.5 h-3.5" />
            {{ colleague.name }}
            <span class="text-text-tertiary tabular-nums">{{ duration(colleague.seconds) }}</span>
        </button>
    </div>
</template>
