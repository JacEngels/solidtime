<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowDownTrayIcon } from '@heroicons/vue/20/solid';
import type { DashboardEntry } from '@/packages/api/src';
import { getLocalizedDayJs } from '@/packages/ui/src/utils/time';
import {
    NO_CLIENT,
    NO_PROJECT,
    NO_TAG,
    downloadCsv,
    hoursMinutes,
    totalSeconds,
} from '@/utils/dashboard';
import DashboardCard from './DashboardCard.vue';
import DashboardSelect from './DashboardSelect.vue';
import { useDashboardFormat } from './useDashboardFormat';

export type EntryFilter = 'member' | 'client' | 'project' | 'tag' | 'billable';

const PAGE_SIZE = 25;

const props = defineProps<{
    entries: DashboardEntry[];
    filters: EntryFilter[];
    showValue: boolean;
    fileName: string;
}>();

const { money } = useDashboardFormat();

const LIST_FILTERS = {
    member: {
        label: 'Colleague',
        all: 'All colleagues',
        values: (e: DashboardEntry) => [e.user_name],
    },
    client: {
        label: 'Client',
        all: 'All clients',
        values: (e: DashboardEntry) => [e.client_name ?? NO_CLIENT],
    },
    project: {
        label: 'Project',
        all: 'All projects',
        values: (e: DashboardEntry) => [e.project_name ?? NO_PROJECT],
    },
    tag: {
        label: 'Tag',
        all: 'All tags',
        values: (e: DashboardEntry) => (e.tags.length > 0 ? e.tags : [NO_TAG]),
    },
} as const;
type ListFilter = keyof typeof LIST_FILTERS;

const listFilters = computed(() => props.filters.filter((f): f is ListFilter => f !== 'billable'));
const picked = ref<Record<ListFilter, string>>({ member: '', client: '', project: '', tag: '' });
const billable = ref('');
const page = ref(0);

const options = computed(
    () =>
        Object.fromEntries(
            listFilters.value.map((f) => [
                f,
                [...new Set(props.entries.flatMap(LIST_FILTERS[f].values))]
                    .sort((a, b) => a.localeCompare(b))
                    .map((value) => ({ value, label: value })),
            ])
        ) as Record<ListFilter, { value: string; label: string }[]>
);

const filtered = computed(() =>
    props.entries
        .filter((e) =>
            listFilters.value.every(
                (f) => picked.value[f] === '' || LIST_FILTERS[f].values(e).includes(picked.value[f])
            )
        )
        .filter((e) => billable.value === '' || String(e.billable) === billable.value)
        .sort((a, b) => b.start.localeCompare(a.start))
);
const active = computed(
    () => listFilters.value.some((f) => picked.value[f] !== '') || billable.value !== ''
);
const pages = computed(() => Math.max(1, Math.ceil(filtered.value.length / PAGE_SIZE)));
const visible = computed(() =>
    filtered.value.slice(page.value * PAGE_SIZE, (page.value + 1) * PAGE_SIZE)
);
watch([filtered], () => (page.value = Math.min(page.value, pages.value - 1)));

function clearFilters() {
    picked.value = { member: '', client: '', project: '', tag: '' };
    billable.value = '';
}

function date(start: string) {
    return getLocalizedDayJs(start).format('YYYY-MM-DD');
}

function exportCsv() {
    downloadCsv(props.fileName, [
        [
            'Date',
            'Colleague',
            'Client',
            'Project',
            'Tags',
            'Description',
            'Billable',
            'Hours',
            'Hours (decimal)',
            ...(props.showValue ? ['Value'] : []),
        ],
        ...filtered.value.map((e) => [
            date(e.start),
            e.user_name,
            e.client_name ?? '',
            e.project_name ?? '',
            e.tags.join(', '),
            e.description ?? '',
            e.billable ? 'yes' : 'no',
            hoursMinutes(e.duration),
            (e.duration / 3600).toFixed(2),
            ...(props.showValue ? [((e.value ?? 0) / 100).toFixed(2)] : []),
        ]),
    ]);
}
</script>

<template>
    <DashboardCard title="Time entries">
        <template #actions>
            <button
                type="button"
                class="text-text-tertiary hover:text-text-primary"
                title="Download CSV"
                @click="exportCsv">
                <ArrowDownTrayIcon class="w-4 h-4" />
            </button>
        </template>
        <div
            class="flex flex-wrap items-center gap-2 px-4 pb-3"
            data-testid="dashboard_entry_filters">
            <DashboardSelect
                v-for="f in listFilters"
                :key="f"
                v-model="picked[f]"
                class="max-w-56"
                :label="LIST_FILTERS[f].label"
                :placeholder="LIST_FILTERS[f].all"
                :options="options[f]" />
            <DashboardSelect
                v-if="filters.includes('billable')"
                v-model="billable"
                label="Billable"
                placeholder="Billable and not billable"
                :options="[
                    { value: 'true', label: 'Billable' },
                    { value: 'false', label: 'Not billable' },
                ]" />
            <button
                v-if="active"
                type="button"
                class="text-sm text-text-secondary hover:text-text-primary underline"
                @click="clearFilters">
                Clear filters
            </button>
            <span class="ml-auto text-sm text-text-secondary tabular-nums">
                {{ filtered.length }} entries · {{ hoursMinutes(totalSeconds(filtered)) }}
            </span>
        </div>
        <div class="overflow-x-auto">
            <table class="w-full text-sm">
                <thead>
                    <tr
                        class="text-text-tertiary text-left border-y border-card-background-separator">
                        <th class="font-medium px-4 py-2">Date</th>
                        <th class="font-medium px-4 py-2">Colleague</th>
                        <th v-if="filters.includes('client')" class="font-medium px-4 py-2">
                            Client
                        </th>
                        <th v-if="filters.includes('project')" class="font-medium px-4 py-2">
                            Project
                        </th>
                        <th class="font-medium px-4 py-2">Tags</th>
                        <th class="font-medium px-4 py-2">Description</th>
                        <th class="font-medium px-4 py-2 text-right">Hours</th>
                        <th v-if="showValue" class="font-medium px-4 py-2 text-right">Value</th>
                    </tr>
                </thead>
                <tbody>
                    <tr
                        v-for="entry in visible"
                        :key="entry.id"
                        class="border-b border-card-background-separator last:border-0 align-top"
                        data-testid="dashboard_entry_row">
                        <td class="px-4 py-2 whitespace-nowrap text-text-secondary tabular-nums">
                            {{ date(entry.start) }}
                        </td>
                        <td class="px-4 py-2 whitespace-nowrap text-text-primary">
                            {{ entry.user_name }}
                        </td>
                        <td v-if="filters.includes('client')" class="px-4 py-2 text-text-secondary">
                            {{ entry.client_name ?? NO_CLIENT }}
                        </td>
                        <td
                            v-if="filters.includes('project')"
                            class="px-4 py-2 text-text-secondary">
                            {{ entry.project_name ?? NO_PROJECT }}
                        </td>
                        <td class="px-4 py-2 text-text-secondary">{{ entry.tags.join(', ') }}</td>
                        <td class="px-4 py-2 text-text-primary">
                            {{ entry.description }}
                            <span
                                v-if="entry.billable"
                                class="ml-1 rounded bg-accent-400/15 px-1.5 text-xs text-accent-300"
                                >billable</span
                            >
                        </td>
                        <td class="px-4 py-2 text-right tabular-nums text-text-primary">
                            {{ hoursMinutes(entry.duration) }}
                        </td>
                        <td
                            v-if="showValue"
                            class="px-4 py-2 text-right tabular-nums text-text-secondary">
                            {{ money(entry.value ?? 0) }}
                        </td>
                    </tr>
                    <tr v-if="filtered.length === 0">
                        <td colspan="8" class="px-4 py-6 text-center text-text-tertiary">
                            No time entries
                        </td>
                    </tr>
                </tbody>
            </table>
        </div>
        <div
            v-if="pages > 1"
            class="flex items-center justify-end gap-2 px-4 py-2 text-sm text-text-secondary">
            <button
                type="button"
                :disabled="page === 0"
                class="disabled:opacity-40"
                @click="page--">
                ‹
            </button>
            <span class="tabular-nums">{{ page + 1 }} / {{ pages }}</span>
            <button
                type="button"
                :disabled="page >= pages - 1"
                class="disabled:opacity-40"
                @click="page++">
                ›
            </button>
        </div>
    </DashboardCard>
</template>
