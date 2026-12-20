<script setup lang="ts">
import { ref, watch } from 'vue';
import { PresentationChartBarIcon } from '@heroicons/vue/20/solid';
import AppLayout from '@/Layouts/AppLayout.vue';
import MainContainer from '@/packages/ui/src/MainContainer.vue';
import PageTitle from '@/Components/Common/PageTitle.vue';
import { TabBar, TabBarItem } from '@/packages/ui/src';
import DashboardWeek from '@/Components/Dashboards/DashboardWeek.vue';
import DashboardProject from '@/Components/Dashboards/DashboardProject.vue';
import DashboardMonth from '@/Components/Dashboards/DashboardMonth.vue';
import { useQueryParam } from '@/Components/Dashboards/useDashboardEntries';

type View = 'week' | 'project' | 'month';
const VIEWS: View[] = ['week', 'project', 'month'];

const viewParam = useQueryParam('view');
const initial = viewParam.get();
const view = ref<View>(VIEWS.includes(initial as View) ? (initial as View) : 'week');
watch(view, (value) => viewParam.set(value === 'week' ? null : value));
</script>

<template>
    <AppLayout title="Dashboards" data-testid="dashboards_view">
        <MainContainer
            class="py-5 border-b border-default-background-separator flex justify-between items-center">
            <div class="flex items-center space-x-6">
                <PageTitle :icon="PresentationChartBarIcon" title="Dashboards"></PageTitle>
                <TabBar v-model="view">
                    <TabBarItem value="week">Week</TabBarItem>
                    <TabBarItem value="project">Project</TabBarItem>
                    <TabBarItem value="month">Month</TabBarItem>
                </TabBar>
            </div>
        </MainContainer>
        <MainContainer class="py-5">
            <DashboardWeek v-if="view === 'week'" />
            <DashboardProject v-else-if="view === 'project'" />
            <DashboardMonth v-else />
        </MainContainer>
    </AppLayout>
</template>
