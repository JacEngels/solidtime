<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowPathIcon } from '@heroicons/vue/20/solid';
import { LoadingSpinner } from '@/packages/ui/src';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import { useProjectsQuery } from '@/utils/useProjectsQuery';
import { useClientsQuery } from '@/utils/useClientsQuery';
import {
    byDay,
    byMember,
    byTag,
    colleaguesOf,
    hasValues,
    hoursNumber,
    totalSeconds,
    totalValue,
} from '@/utils/dashboard';
import ColleagueFilter from './ColleagueFilter.vue';
import DashboardCard from './DashboardCard.vue';
import DashboardDailyChart from './DashboardDailyChart.vue';
import DashboardDonut from './DashboardDonut.vue';
import DashboardProgress from './DashboardProgress.vue';
import DashboardSelect from './DashboardSelect.vue';
import DashboardStat from './DashboardStat.vue';
import { useDashboardEntries, useQueryParam } from './useDashboardEntries';
import { useDashboardFormat, useExcludedMembers } from './useDashboardFormat';

const { money } = useDashboardFormat();
const { projects } = useProjectsQuery();
const { clients } = useClientsQuery();
const { excluded, toggle } = useExcludedMembers();
const projectParam = useQueryParam('project');

const projectId = ref(projectParam.get() ?? '');
watch(projectId, (value) => projectParam.set(value));

const projectOptions = computed(() =>
    projects.value
        .map((p) => {
            const client = clients.value.find((c) => c.id === p.client_id)?.name;
            return {
                value: p.id,
                label: `${client ? `${client} – ` : ''}${p.name}${p.is_archived ? ' (archived)' : ''}`,
            };
        })
        .sort((a, b) => a.label.localeCompare(b.label))
);
const project = computed(() => projects.value.find((p) => p.id === projectId.value) ?? null);

const params = computed(() => (projectId.value ? { project_id: projectId.value } : null));
const {
    entries: allEntries,
    isLoading,
    isFetching,
    isError,
    refetch,
} = useDashboardEntries(params);

const colleagues = computed(() => colleaguesOf(allEntries.value));
const entries = computed(() =>
    allEntries.value.filter((e) => !excluded.value.includes(e.member_id))
);
const showValue = computed(() => hasValues(allEntries.value));

const made = computed(() => totalSeconds(entries.value));
const value = computed(() => totalValue(entries.value));
const estimated = computed(() => project.value?.estimated_time ?? 0);
const budget = computed(() => project.value?.budget ?? 0);
const delta = computed(() => estimated.value - made.value);
const profit = computed(() => budget.value - value.value);

function signedHours(seconds: number) {
    return `${seconds < 0 ? '−' : ''}${hoursNumber(Math.abs(seconds))}`;
}
</script>

<template>
    <div class="space-y-4">
        <div
            class="flex flex-col gap-3 sm:flex-row sm:items-center rounded-lg border border-card-border bg-card-background shadow-card px-4 py-3">
            <span class="text-sm font-semibold text-text-primary shrink-0">Project</span>
            <DashboardSelect
                v-model="projectId"
                class="flex-1 min-w-0"
                label="Project"
                placeholder="Choose a project…"
                :options="projectOptions" />
            <button
                v-if="projectId"
                type="button"
                class="rounded-md border border-input-border p-1.5 hover:bg-tertiary self-start sm:self-auto"
                title="Refresh"
                @click="refetch()">
                <ArrowPathIcon class="w-4 h-4" :class="{ 'animate-spin': isFetching }" />
            </button>
        </div>

        <div v-if="!projectId" class="py-20 text-center text-text-tertiary">
            Choose a project to see its figures.
        </div>
        <p v-else-if="isError" class="text-red-500 text-sm">The hours could not be loaded.</p>
        <div v-else-if="isLoading" class="flex justify-center py-16"><LoadingSpinner /></div>

        <template v-else-if="project">
            <ColleagueFilter :colleagues="colleagues" :excluded="excluded" @toggle="toggle" />
            <div class="grid gap-4 sm:grid-cols-3" :class="showValue ? 'lg:grid-cols-6' : ''">
                <DashboardStat title="Hours made" :value="hoursNumber(made)" />
                <DashboardStat
                    title="Estimated hours"
                    :value="estimated ? hoursNumber(estimated) : '–'" />
                <DashboardStat
                    title="Hours left"
                    :value="estimated ? signedHours(delta) : '–'"
                    :tone="!estimated ? 'neutral' : delta >= 0 ? 'good' : 'bad'" />
                <template v-if="showValue">
                    <DashboardStat title="Budget" :value="budget ? money(budget) : '–'" />
                    <DashboardStat
                        title="Actual value"
                        :value="money(value)"
                        hint="all hours × rate" />
                    <DashboardStat
                        title="Profit / loss"
                        :value="budget ? money(profit) : '–'"
                        :tone="!budget ? 'neutral' : profit >= 0 ? 'good' : 'bad'" />
                </template>
            </div>
            <div
                class="grid gap-6 md:grid-cols-2 rounded-lg border border-card-border bg-card-background shadow-card px-4 py-4">
                <DashboardProgress
                    label="Time"
                    :fraction="estimated ? made / estimated : NaN"
                    :detail="`${hoursNumber(made)} of ${estimated ? hoursNumber(estimated) : '–'} hours`" />
                <DashboardProgress
                    v-if="showValue"
                    label="Budget"
                    :fraction="budget ? value / budget : NaN"
                    :detail="`${money(value)} of ${budget ? money(budget) : '–'}`" />
            </div>
            <div class="grid gap-4 lg:grid-cols-2">
                <DashboardCard title="Per colleague">
                    <DashboardDonut :groups="byMember(entries)" />
                </DashboardCard>
                <DashboardCard title="Per tag">
                    <DashboardDonut :groups="byTag(entries)" />
                </DashboardCard>
            </div>
            <DashboardCard title="Over time">
                <div class="px-2 pb-3">
                    <DashboardDailyChart
                        :days="
                            byDay(entries, (start) => getLocalizedDayJs(start).format('YYYY-MM-DD'))
                        " />
                </div>
            </DashboardCard>
        </template>
    </div>
</template>
