<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowPathIcon } from '@heroicons/vue/20/solid';
import { LoadingSpinner } from '@/packages/ui/src';
import { getDayJsInstance } from '@/packages/ui/src/utils/time';
import { getUserTimezone } from '@/packages/ui/src/utils/settings';
import {
    byClient,
    byMember,
    byProject,
    byTag,
    colleaguesOf,
    hasValues,
    hoursMinutes,
    hoursNumber,
    totalSeconds,
    totalValue,
} from '@/utils/dashboard';
import ColleagueFilter from './ColleagueFilter.vue';
import DashboardCard from './DashboardCard.vue';
import DashboardDonut from './DashboardDonut.vue';
import DashboardEntriesTable from './DashboardEntriesTable.vue';
import DashboardHoursTable from './DashboardHoursTable.vue';
import DashboardSelect from './DashboardSelect.vue';
import DashboardStat from './DashboardStat.vue';
import { useDashboardEntries, useQueryParam } from './useDashboardEntries';
import { useDashboardFormat, useExcludedMembers } from './useDashboardFormat';

const MONTHS_IN_DROPDOWN = 24;

const { money } = useDashboardFormat();
const { excluded, toggle } = useExcludedMembers();
const monthParam = useQueryParam('month');
const clientParam = useQueryParam('client');
const projectParam = useQueryParam('project');

function currentMonth() {
    return getDayJsInstance()().tz(getUserTimezone()).format('YYYY-MM');
}
const initialMonth = monthParam.get();
const month = ref(
    initialMonth && /^\d{4}-\d{2}$/.test(initialMonth) ? initialMonth : currentMonth()
);
const clientKey = ref(clientParam.get() ?? '');
const projectKey = ref(projectParam.get() ?? '');
watch(month, (value) => {
    monthParam.set(value);
    projectKey.value = '';
});
watch(clientKey, (value, old) => {
    clientParam.set(value);
    if (old !== undefined && value !== old) {
        projectKey.value = '';
    }
});
watch(projectKey, (value) => projectParam.set(value));

const start = computed(() => getDayJsInstance().tz(`${month.value}-01`, getUserTimezone()));
const params = computed(() => ({
    start: start.value.utc().format('YYYY-MM-DDTHH:mm:ss[Z]'),
    end: start.value.add(1, 'month').utc().format('YYYY-MM-DDTHH:mm:ss[Z]'),
}));
const { entries: all, isLoading, isFetching, isError, refetch } = useDashboardEntries(params);

const months = computed(() => {
    const current = getDayJsInstance().tz(`${currentMonth()}-01`, getUserTimezone());
    const list = Array.from({ length: MONTHS_IN_DROPDOWN }, (_, i) =>
        current.subtract(i, 'month').format('YYYY-MM')
    );
    if (!list.includes(month.value)) {
        list.push(month.value);
    }
    return list.map((m) => ({ value: m, label: monthLabel(m) }));
});
function monthLabel(m: string) {
    return getDayJsInstance()(`${m}-01`).format('MMMM YYYY');
}

const clients = computed(() =>
    byClient(all.value)
        .sort((a, b) => a.label.localeCompare(b.label))
        .map((c) => ({ value: c.key, label: `${c.label} (${hoursMinutes(c.seconds)})` }))
);
const clientEntriesAll = computed(() =>
    clientKey.value ? all.value.filter((e) => (e.client_id ?? 'none') === clientKey.value) : []
);
const clientName = computed(() => byClient(clientEntriesAll.value)[0]?.label ?? '');
const colleagues = computed(() => colleaguesOf(clientEntriesAll.value));
const clientEntries = computed(() =>
    clientEntriesAll.value.filter((e) => !excluded.value.includes(e.member_id))
);
const projects = computed(() => byProject(clientEntries.value));
const projectEntries = computed(() =>
    projectKey.value
        ? clientEntries.value.filter((e) => (e.project_id ?? 'none') === projectKey.value)
        : []
);
const projectName = computed(
    () => projects.value.find((p) => p.key === projectKey.value)?.label ?? ''
);
const showValue = computed(() => hasValues(all.value));
</script>

<template>
    <div class="space-y-4" :class="{ 'opacity-60 transition-opacity': isFetching && !isLoading }">
        <div
            class="flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center rounded-lg border border-card-border bg-card-background shadow-card px-4 py-3">
            <DashboardSelect v-model="month" label="Month" :options="months" />
            <DashboardSelect
                v-model="clientKey"
                class="sm:min-w-72"
                label="Client"
                placeholder="Choose a client…"
                :options="clients" />
            <DashboardSelect
                v-if="clientKey && projects.length > 0"
                v-model="projectKey"
                class="sm:min-w-72"
                label="Project"
                placeholder="Choose a project…"
                :options="
                    projects.map((p) => ({
                        value: p.key,
                        label: `${p.label} (${hoursMinutes(p.seconds)})`,
                    }))
                " />
            <button
                type="button"
                class="rounded-md border border-input-border p-1.5 hover:bg-tertiary sm:ml-auto self-start sm:self-auto"
                title="Refresh"
                @click="refetch()">
                <ArrowPathIcon class="w-4 h-4" :class="{ 'animate-spin': isFetching }" />
            </button>
        </div>

        <p v-if="isError" class="text-red-500 text-sm">The hours could not be loaded.</p>
        <div v-if="isLoading" class="flex justify-center py-16"><LoadingSpinner /></div>
        <template v-else>
            <div v-if="!clientKey" class="py-20 text-center text-text-tertiary">
                Choose a client to see the hours of {{ monthLabel(month) }}.
            </div>
            <div
                v-else-if="clientEntriesAll.length === 0"
                class="py-20 text-center text-text-tertiary">
                No hours for this client in {{ monthLabel(month) }}.
            </div>
            <template v-else>
                <ColleagueFilter :colleagues="colleagues" :excluded="excluded" @toggle="toggle" />
                <div class="grid gap-4 sm:grid-cols-3">
                    <DashboardStat
                        :title="`Hours ${clientName}`"
                        :value="hoursNumber(totalSeconds(clientEntries))"
                        :hint="monthLabel(month)" />
                    <DashboardStat
                        title="Billable hours"
                        :value="hoursNumber(totalSeconds(clientEntries.filter((e) => e.billable)))"
                        hint="time entries marked billable" />
                    <DashboardStat
                        v-if="showValue"
                        title="Actual value"
                        :value="money(totalValue(clientEntries))"
                        hint="all hours × rate" />
                </div>
                <DashboardCard :title="`Projects of ${clientName}`">
                    <div class="mx-auto max-w-xl"><DashboardDonut :groups="projects" /></div>
                    <p v-if="!projectKey" class="px-4 pb-4 text-center text-sm text-text-tertiary">
                        Choose a project above for its tags, colleagues and time entries.
                    </p>
                </DashboardCard>

                <template v-if="projectKey && projectEntries.length > 0">
                    <h2 class="pt-2 text-lg font-semibold text-text-primary">
                        {{ projectName }}
                        <span class="font-normal text-text-secondary">
                            · {{ hoursNumber(totalSeconds(projectEntries)) }} hours in
                            {{ monthLabel(month) }}
                        </span>
                    </h2>
                    <div class="grid gap-4 lg:grid-cols-2">
                        <DashboardHoursTable
                            title="Tags"
                            label-header="Tag"
                            :groups="byTag(projectEntries)"
                            :show-value="showValue"
                            :file-name="`tags-${projectKey}-${month}.csv`" />
                        <DashboardCard title="Colleagues">
                            <DashboardDonut :groups="byMember(projectEntries)" />
                        </DashboardCard>
                    </div>
                    <DashboardEntriesTable
                        :key="`${projectKey}-${month}`"
                        :entries="projectEntries"
                        :filters="['member', 'tag', 'billable']"
                        :show-value="showValue"
                        :file-name="`hours-${projectKey}-${month}.csv`" />
                </template>
            </template>
        </template>
    </div>
</template>
