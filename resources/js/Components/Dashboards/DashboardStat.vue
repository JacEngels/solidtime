<script setup lang="ts">
defineProps<{
    title: string;
    value: string;
    hint?: string;
    tone?: 'good' | 'bad' | 'neutral';
}>();
</script>

<template>
    <div
        class="rounded-lg bg-card-background border-card-border shadow-card border px-3.5 py-2.5"
        data-testid="dashboard_stat">
        <dt class="font-medium text-sm text-text-secondary">{{ title }}</dt>
        <dd
            class="text-xl pt-1 font-medium tabular-nums"
            :class="{
                'text-text-primary': !tone || tone === 'neutral',
                'text-green-500': tone === 'good',
                'text-red-500': tone === 'bad',
            }">
            {{ value }}
        </dd>
        <p v-if="hint" class="text-xs text-text-tertiary pt-0.5">{{ hint }}</p>
    </div>
</template>
