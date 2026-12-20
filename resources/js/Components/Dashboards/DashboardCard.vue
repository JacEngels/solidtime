<script setup lang="ts">
defineProps<{
    title?: string;
}>();
</script>

<template>
    <section
        class="rounded-lg border border-card-border bg-card-background shadow-card overflow-hidden flex flex-col">
        <header
            v-if="title || $slots.actions"
            class="flex items-center justify-between gap-2 px-4 pt-3 pb-2">
            <h2 class="text-sm font-semibold text-text-primary">{{ title }}</h2>
            <slot name="actions"></slot>
        </header>
        <div class="flex-1 min-h-0">
            <slot></slot>
        </div>
    </section>
</template>
