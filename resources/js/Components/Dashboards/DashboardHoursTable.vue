<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { ArrowDownTrayIcon, ChevronDownIcon, ChevronUpIcon } from '@heroicons/vue/20/solid';
import { downloadCsv, hoursMinutes, type DashboardGroup } from '@/utils/dashboard';
import DashboardCard from './DashboardCard.vue';
import { useDashboardFormat } from './useDashboardFormat';

const PAGE_SIZE = 10;

const props = defineProps<{
    title: string;
    labelHeader: string;
    extraHeader?: string;
    groups: DashboardGroup[];
    showValue: boolean;
    fileName: string;
}>();

const { money } = useDashboardFormat();
const ascending = ref(false);
const page = ref(0);

const sorted = computed(() =>
    [...props.groups].sort((a, b) =>
        ascending.value ? a.seconds - b.seconds : b.seconds - a.seconds
    )
);
const pages = computed(() => Math.max(1, Math.ceil(sorted.value.length / PAGE_SIZE)));
const visible = computed(() =>
    sorted.value.slice(page.value * PAGE_SIZE, (page.value + 1) * PAGE_SIZE)
);
watch(
    () => props.groups,
    () => (page.value = 0)
);

function exportCsv() {
    const header = [
        props.labelHeader,
        ...(props.extraHeader ? [props.extraHeader] : []),
        'Hours',
        'Hours (decimal)',
    ];
    if (props.showValue) {
        header.push('Value');
    }
    downloadCsv(props.fileName, [
        header,
        ...sorted.value.map((g) => [
            g.label,
            ...(props.extraHeader ? [g.extra ?? ''] : []),
            hoursMinutes(g.seconds),
            (g.seconds / 3600).toFixed(2),
            ...(props.showValue ? [(g.value / 100).toFixed(2)] : []),
        ]),
    ]);
}
</script>

<template>
    <DashboardCard :title="title">
        <template #actions>
            <button
                type="button"
                class="text-text-tertiary hover:text-text-primary"
                title="Download CSV"
                @click="exportCsv">
                <ArrowDownTrayIcon class="w-4 h-4" />
            </button>
        </template>
        <table class="w-full text-sm">
            <thead>
                <tr class="text-text-tertiary text-left border-b border-card-background-separator">
                    <th class="font-medium px-4 py-2">{{ labelHeader }}</th>
                    <th v-if="extraHeader" class="font-medium px-4 py-2">{{ extraHeader }}</th>
                    <th class="font-medium px-4 py-2 text-right">
                        <button
                            type="button"
                            class="inline-flex items-center gap-0.5 hover:text-text-primary"
                            @click="ascending = !ascending">
                            Hours
                            <ChevronUpIcon v-if="ascending" class="w-4 h-4" />
                            <ChevronDownIcon v-else class="w-4 h-4" />
                        </button>
                    </th>
                    <th v-if="showValue" class="font-medium px-4 py-2 text-right">Value</th>
                </tr>
            </thead>
            <tbody>
                <tr
                    v-for="group in visible"
                    :key="group.key"
                    class="border-b border-card-background-separator last:border-0">
                    <td class="px-4 py-2 text-text-primary">
                        <span class="inline-flex items-center gap-2">
                            <span
                                v-if="group.color"
                                class="w-2.5 h-2.5 rounded-full flex-none"
                                :style="{ backgroundColor: group.color }"></span>
                            {{ group.label }}
                        </span>
                    </td>
                    <td v-if="extraHeader" class="px-4 py-2 text-text-secondary">
                        {{ group.extra }}
                    </td>
                    <td class="px-4 py-2 text-right tabular-nums text-text-primary">
                        {{ hoursMinutes(group.seconds) }}
                    </td>
                    <td
                        v-if="showValue"
                        class="px-4 py-2 text-right tabular-nums text-text-secondary">
                        {{ money(group.value) }}
                    </td>
                </tr>
                <tr v-if="groups.length === 0">
                    <td colspan="4" class="px-4 py-6 text-center text-text-tertiary">No hours</td>
                </tr>
            </tbody>
        </table>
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
