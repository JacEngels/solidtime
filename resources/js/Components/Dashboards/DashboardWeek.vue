<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowPathIcon, ChevronLeftIcon, ChevronRightIcon } from '@heroicons/vue/20/solid';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import { getUserTimezone } from '@/packages/ui/src/utils/settings';
import { LoadingSpinner } from '@/packages/ui/src';
import {
    byClient,
    byMember,
    byProject,
    hasValues,
    hoursNumber,
    totalSeconds,
    totalValue,
} from '@/utils/dashboard';
import DashboardBarChart from './DashboardBarChart.vue';
import DashboardCard from './DashboardCard.vue';
import DashboardEntriesTable from './DashboardEntriesTable.vue';
import DashboardHoursTable from './DashboardHoursTable.vue';
import DashboardSelect from './DashboardSelect.vue';
import DashboardStat from './DashboardStat.vue';
import { useDashboardEntries, useQueryParam } from './useDashboardEntries';
import { useDashboardFormat } from './useDashboardFormat';

const WEEKS_IN_DROPDOWN = 26;

const { money } = useDashboardFormat();
const weekParam = useQueryParam('week');

function startOfWeek(date?: string | null) {
    const dayjs = getDayJsInstance();
    const day =
        date && dayjs(date, 'YYYY-MM-DD', true).isValid()
            ? dayjs.tz(date, getUserTimezone())
            : dayjs().tz(getUserTimezone());
    return day.startOf('week');
}

const week = ref(startOfWeek(weekParam.get()).format('YYYY-MM-DD'));
watch(week, (value) => weekParam.set(value));

const start = computed(() => getDayJsInstance().tz(week.value, getUserTimezone()));
const params = computed(() => ({
    start: start.value.utc().format('YYYY-MM-DDTHH:mm:ss[Z]'),
    end: start.value.add(7, 'day').utc().format('YYYY-MM-DDTHH:mm:ss[Z]'),
}));
const { entries, isLoading, isFetching, isError, refetch } = useDashboardEntries(params);

function label(monday: ReturnType<typeof startOfWeek>) {
    const end = monday.add(6, 'day');
    return `Week ${monday.week()} · ${monday.format('D MMM')} – ${end.format('D MMM YYYY')}`;
}

const weeks = computed(() => {
    const current = startOfWeek();
    const list = Array.from({ length: WEEKS_IN_DROPDOWN }, (_, i) => current.subtract(i, 'week'));
    if (!list.some((w) => w.format('YYYY-MM-DD') === week.value)) {
        list.push(start.value);
    }
    return list.map((w) => ({ value: w.format('YYYY-MM-DD'), label: label(w) }));
});

function move(weeks: number) {
    week.value = start.value.add(weeks, 'week').format('YYYY-MM-DD');
}

const billable = computed(() => entries.value.filter((e) => e.billable));
const showValue = computed(() => hasValues(entries.value));
</script>

<template>
    <div class="space-y-4" :class="{ 'opacity-60 transition-opacity': isFetching && !isLoading }">
        <div class="grid gap-4 md:grid-cols-[repeat(3,minmax(0,1fr))_auto]">
            <DashboardStat title="Total hours" :value="hoursNumber(totalSeconds(entries))" />
            <DashboardStat
                title="Billable hours"
                :value="hoursNumber(totalSeconds(billable))"
                hint="time entries marked billable" />
            <DashboardStat
                v-if="showValue"
                title="Extra revenue"
                :value="money(totalValue(billable))"
                hint="value of the billable hours" />
            <div v-else></div>
            <div
                class="flex items-center gap-2 rounded-lg border border-card-border bg-card-background shadow-card px-3 py-2">
                <button
                    type="button"
                    class="rounded-md border border-input-border p-1.5 hover:bg-tertiary"
                    aria-label="Previous week"
                    @click="move(-1)">
                    <ChevronLeftIcon class="w-4 h-4" />
                </button>
                <button
                    type="button"
                    class="rounded-md border border-input-border p-1.5 hover:bg-tertiary"
                    aria-label="Next week"
                    @click="move(1)">
                    <ChevronRightIcon class="w-4 h-4" />
                </button>
                <DashboardSelect v-model="week" label="Week" :options="weeks" />
                <button
                    type="button"
                    class="rounded-md border border-input-border p-1.5 hover:bg-tertiary"
                    title="Refresh"
                    @click="refetch()">
                    <ArrowPathIcon class="w-4 h-4" :class="{ 'animate-spin': isFetching }" />
                </button>
            </div>
        </div>

        <p v-if="isError" class="text-red-500 text-sm">The hours could not be loaded.</p>
        <div v-if="isLoading" class="flex justify-center py-16"><LoadingSpinner /></div>

        <template v-else>
            <DashboardCard title="Hours per colleague">
                <div class="px-2 pb-3"><DashboardBarChart :groups="byMember(entries)" /></div>
            </DashboardCard>
            <div class="grid gap-4 lg:grid-cols-2">
                <DashboardHoursTable
                    title="Per client"
                    label-header="Client"
                    :groups="byClient(entries)"
                    :show-value="showValue"
                    :file-name="`clients-${week}.csv`" />
                <DashboardHoursTable
                    title="Per project"
                    label-header="Project"
                    extra-header="Client"
                    :groups="byProject(entries)"
                    :show-value="showValue"
                    :file-name="`projects-${week}.csv`" />
            </div>
            <DashboardEntriesTable
                :key="week"
                :entries="entries"
                :filters="['member', 'client', 'project', 'tag', 'billable']"
                :show-value="showValue"
                :file-name="`hours-${week}.csv`" />
        </template>
    </div>
</template>
