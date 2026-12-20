<script setup lang="ts">
import VChart, { THEME_KEY } from 'vue-echarts';
import { computed, provide } from 'vue';
import { use } from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import { BarChart } from 'echarts/charts';
import { GridComponent, TooltipComponent } from 'echarts/components';
import { useCssVariable } from '@/packages/ui/src';
import type { DashboardGroup } from '@/utils/dashboard';
import { useDashboardFormat } from './useDashboardFormat';

use([CanvasRenderer, BarChart, GridComponent, TooltipComponent]);
provide(THEME_KEY, 'dark');

/** Horizontal bars, e.g. hours per colleague */
const props = defineProps<{
    groups: DashboardGroup[];
}>();

const { duration } = useDashboardFormat();
const accentColor = useCssVariable('--theme-color-chart');
const labelColor = useCssVariable('--color-text-secondary');
const splitLineColor = useCssVariable('--color-border-tertiary');

// Largest on top
const groups = computed(() => [...props.groups].reverse());
const height = computed(() => `${Math.max(160, props.groups.length * 34 + 40)}px`);

const option = computed(() => ({
    backgroundColor: 'transparent',
    grid: { top: 8, right: 24, bottom: 24, left: 8, containLabel: true },
    tooltip: {
        trigger: 'item',
        formatter: (params: { name: string; value: number }) =>
            `${params.name}: ${duration(params.value * 3600)}`,
    },
    xAxis: {
        type: 'value',
        axisLabel: { color: labelColor.value, formatter: (v: number) => `${v}h` },
        splitLine: { lineStyle: { color: splitLineColor.value } },
    },
    yAxis: {
        type: 'category',
        data: groups.value.map((g) => g.label),
        axisLabel: { color: labelColor.value },
        axisLine: { show: false },
        axisTick: { show: false },
    },
    series: [
        {
            type: 'bar',
            barMaxWidth: 22,
            data: groups.value.map((g) => Math.round((g.seconds / 3600) * 100) / 100),
            itemStyle: {
                color: `rgba(${accentColor.value},0.7)`,
                borderRadius: [0, 6, 6, 0],
            },
        },
    ],
}));
</script>

<template>
    <div v-if="groups.length === 0" class="py-12 text-center text-sm text-text-tertiary">
        No hours
    </div>
    <v-chart v-else class="w-full" :style="{ height }" :autoresize="true" :option="option" />
</template>
