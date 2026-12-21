<script setup lang="ts">
import VChart, { THEME_KEY } from 'vue-echarts';
import { computed, provide } from 'vue';
import { use } from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import { PieChart } from 'echarts/charts';
import { LegendComponent, TooltipComponent } from 'echarts/components';
import { useCssVariable } from '@/packages/ui/src';
import type { DashboardGroup } from '@/utils/dashboard';
import { useDashboardFormat } from './useDashboardFormat';

use([CanvasRenderer, PieChart, TooltipComponent, LegendComponent]);
provide(THEME_KEY, 'dark');

/** Share of the hours, e.g. per colleague or per tag */
const props = defineProps<{
    groups: DashboardGroup[];
}>();

const PALETTE = [
    '#60a5fa',
    '#f472b6',
    '#34d399',
    '#fbbf24',
    '#a78bfa',
    '#f87171',
    '#2dd4bf',
    '#fb923c',
    '#a3e635',
    '#e879f9',
    '#38bdf8',
    '#94a3b8',
];

const { duration } = useDashboardFormat();
const labelColor = useCssVariable('--color-text-secondary');

const option = computed(() => ({
    backgroundColor: 'transparent',
    tooltip: {
        trigger: 'item',
        formatter: (params: { name: string; value: number; percent: number }) =>
            `${params.name}: ${duration(params.value)} (${Math.round(params.percent)}%)`,
    },
    legend: {
        type: 'scroll',
        bottom: 0,
        textStyle: { color: labelColor.value },
    },
    series: [
        {
            type: 'pie',
            radius: ['42%', '68%'],
            center: ['50%', '42%'],
            label: { show: false },
            data: props.groups.map((g, i) => ({
                name: g.label,
                value: g.seconds,
                itemStyle: { color: g.color ?? PALETTE[i % PALETTE.length] },
            })),
        },
    ],
}));
</script>

<template>
    <div v-if="groups.length === 0" class="py-12 text-center text-sm text-text-tertiary">
        No hours
    </div>
    <v-chart v-else class="w-full h-[300px]" :autoresize="true" :option="option" />
</template>
