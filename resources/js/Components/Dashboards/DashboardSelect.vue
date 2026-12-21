<script setup lang="ts">
const model = defineModel<string>({ required: true });

defineProps<{
    label: string;
    options: { value: string; label: string }[];
    placeholder?: string;
}>();
</script>

<template>
    <select
        v-model="model"
        :aria-label="label"
        class="border-input-border border bg-input-background text-text-primary rounded-md shadow-sm text-sm py-1.5 pl-2.5 pr-8 focus-visible:ring-2 focus-visible:ring-ring focus-visible:border-transparent">
        <option v-if="placeholder !== undefined" value="">{{ placeholder }}</option>
        <option v-for="option in options" :key="option.value" :value="option.value">
            {{ option.label }}
        </option>
    </select>
</template>
