<script setup lang="ts">
import VChart, { THEME_KEY } from 'vue-echarts';
import { computed, provide } from 'vue';
import { use } from 'echarts/core';
import { CanvasRenderer } from 'echarts/renderers';
import { BarChart } from 'echarts/charts';
import { DataZoomComponent, GridComponent, TooltipComponent } from 'echarts/components';
import { useCssVariable } from '@/packages/ui/src';
import { useDashboardFormat } from './useDashboardFormat';

use([CanvasRenderer, BarChart, GridComponent, TooltipComponent, DataZoomComponent]);
provide(THEME_KEY, 'dark');

/** Hours per day */
const props = defineProps<{
    days: { date: string; seconds: number }[];
}>();

const { duration } = useDashboardFormat();
const accentColor = useCssVariable('--theme-color-chart');
const labelColor = useCssVariable('--color-text-secondary');
const splitLineColor = useCssVariable('--color-border-tertiary');

const option = computed(() => ({
    backgroundColor: 'transparent',
    grid: {
        top: 12,
        right: 12,
        bottom: props.days.length > 60 ? 56 : 28,
        left: 8,
        containLabel: true,
    },
    tooltip: {
        trigger: 'axis',
        axisPointer: { type: 'shadow' },
        formatter: (params: { name: string; value: number }[]) =>
            params[0] ? `${params[0].name}: ${duration(params[0].value * 3600)}` : '',
    },
    dataZoom: props.days.length > 60 ? [{ type: 'slider', bottom: 8, height: 18 }] : [],
    xAxis: {
        type: 'category',
        data: props.days.map((d) => d.date),
        axisLabel: { color: labelColor.value },
        axisTick: { show: false },
    },
    yAxis: {
        type: 'value',
        axisLabel: { color: labelColor.value, formatter: (v: number) => `${v}h` },
        splitLine: { lineStyle: { color: splitLineColor.value } },
    },
    series: [
        {
            type: 'bar',
            barMaxWidth: 18,
            data: props.days.map((d) => Math.round((d.seconds / 3600) * 100) / 100),
            itemStyle: { color: `rgba(${accentColor.value},0.7)`, borderRadius: [4, 4, 0, 0] },
        },
    ],
}));
</script>

<template>
    <div v-if="days.length === 0" class="py-12 text-center text-sm text-text-tertiary">
        No hours
    </div>
    <v-chart v-else class="w-full h-[260px]" :autoresize="true" :option="option" />
</template>
