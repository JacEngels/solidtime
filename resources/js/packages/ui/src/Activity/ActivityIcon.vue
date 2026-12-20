<script setup lang="ts">
import { computed, ref, watch } from 'vue';
import { appColor } from './activityTimeline';

const props = withDefaults(
    defineProps<{
        /** Image (data URL) of the app or website, if uploaded */
        src?: string | null;
        /** Name the fallback colour and letter are based on */
        name: string;
        size?: number;
    }>(),
    { src: null, size: 16 }
);

// A broken image falls back to the coloured letter
const failed = ref(false);
watch(
    () => props.src,
    () => (failed.value = false)
);

const letter = computed(() => props.name.trim().charAt(0).toUpperCase() || '?');
</script>

<template>
    <img
        v-if="src && !failed"
        :src="src"
        alt=""
        class="shrink-0 rounded-sm object-contain"
        :style="{ width: size + 'px', height: size + 'px' }"
        @error="failed = true" />
    <span
        v-else
        aria-hidden="true"
        class="flex shrink-0 items-center justify-center rounded-sm font-semibold text-white"
        :style="{
            width: size + 'px',
            height: size + 'px',
            fontSize: Math.round(size * 0.6) + 'px',
            backgroundColor: appColor(name),
        }">
        {{ letter }}
    </span>
</template>
