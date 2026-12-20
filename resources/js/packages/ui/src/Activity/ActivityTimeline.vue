<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue';
import ActivityIcon from './ActivityIcon.vue';
import { appColor, blockKey, iconKey, type Span, type TimelineBlock } from './activityTimeline';
import { formatHumanReadableDuration, getLocalizedDayJs } from '../utils/time';

export interface TimelineEntry {
    id: string;
    start: number;
    end: number;
    label: string;
    color: string;
}

export interface TimelineSuggestion {
    key: string;
    start: number;
    end: number;
    label: string;
    color: string;
}

const props = defineProps<{
    dayStart: number;
    dayEnd: number;
    blocks: TimelineBlock[];
    idle: Span[];
    entries: TimelineEntry[];
    /** Suggested time entries, drawn dashed in the time entries lane */
    suggestions?: TimelineSuggestion[];
    /** Dragged range */
    range: Span | null;
    /** Spans of the selection, highlighted in the activity lane */
    highlighted: Span[];
    /** Keys (blockKey) of the selected blocks */
    selectedBlocks?: Set<string>;
    /** Uploaded icons by iconKey() */
    icons?: Record<string, string>;
    timeFormat?: string | null;
}>();

const emit = defineEmits<{
    'select-range': [range: Span];
    'clear-range': [];
    /** additive: add the block to (or remove it from) the selection */
    'select-block': [block: TimelineBlock, additive: boolean];
    'select-suggestion': [key: string];
}>();

const PX_PER_MINUTE = 1.2;
const SNAP_MINUTES = 1;
// Pointer travel (px) before a press counts as a drag instead of a click
const DRAG_THRESHOLD = 4;

const totalMinutes = computed(() => (props.dayEnd - props.dayStart) / 60_000);
const height = computed(() => totalMinutes.value * PX_PER_MINUTE);

function minutesOf(ms: number): number {
    return (ms - props.dayStart) / 60_000;
}

function top(ms: number): number {
    return Math.max(0, minutesOf(ms)) * PX_PER_MINUTE;
}

function boxHeight(start: number, end: number): number {
    return (
        Math.max(1, (Math.min(end, props.dayEnd) - Math.max(start, props.dayStart)) / 60_000) *
        PX_PER_MINUTE
    );
}

function clock(ms: number): string {
    const format = props.timeFormat === '12-hours' ? 'h:mm A' : 'HH:mm';
    return getLocalizedDayJs(new Date(ms).toISOString()).format(format);
}

const hours = computed(() => {
    const result: { top: number; label: string }[] = [];
    for (let minute = 0; minute < totalMinutes.value; minute += 60) {
        result.push({
            top: minute * PX_PER_MINUTE,
            label: clock(props.dayStart + minute * 60_000),
        });
    }
    return result;
});

const scroller = ref<HTMLElement | null>(null);
const lanes = ref<HTMLElement | null>(null);

/** Scrolls to the first activity of the day (or 08:00 when there is none) */
function scrollToStart() {
    if (!scroller.value) return;
    const first = props.blocks[0]?.start ?? props.entries[0]?.start;
    const minute = first !== undefined ? minutesOf(first) - 30 : 8 * 60;
    scroller.value.scrollTop = Math.max(0, minute * PX_PER_MINUTE);
}

onMounted(scrollToStart);
watch(
    () => [props.dayStart, props.blocks.length > 0],
    () => requestAnimationFrame(scrollToStart)
);

// Dragging a range
const dragStartY = ref<number | null>(null);
const dragCurrentY = ref<number | null>(null);
const dragging = computed(
    () =>
        dragStartY.value !== null &&
        dragCurrentY.value !== null &&
        Math.abs(dragCurrentY.value - dragStartY.value) >= DRAG_THRESHOLD
);

function yInLanes(event: PointerEvent): number {
    const rect = lanes.value!.getBoundingClientRect();
    return Math.min(Math.max(event.clientY - rect.top, 0), height.value);
}

function snappedTime(y: number): number {
    const minute = Math.round(y / PX_PER_MINUTE / SNAP_MINUTES) * SNAP_MINUTES;
    return props.dayStart + minute * 60_000;
}

const dragRange = computed<Span | null>(() => {
    if (!dragging.value) return null;
    const a = snappedTime(dragStartY.value!);
    const b = snappedTime(dragCurrentY.value!);
    return { start: Math.min(a, b), end: Math.max(a, b) };
});

// Element the press started on; pointer capture makes the release target the lanes
let pressedElement: HTMLElement | null = null;

function onPointerDown(event: PointerEvent) {
    if (event.button !== 0) return;
    pressedElement = event.target as HTMLElement;
    dragStartY.value = yInLanes(event);
    dragCurrentY.value = dragStartY.value;
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
}

function onPointerMove(event: PointerEvent) {
    if (dragStartY.value === null) return;
    dragCurrentY.value = yInLanes(event);
}

function onPointerUp(event: PointerEvent) {
    if (dragStartY.value === null) return;
    const range = dragRange.value;
    const wasDrag = dragging.value;
    dragStartY.value = null;
    dragCurrentY.value = null;
    if (wasDrag && range && range.end > range.start) {
        emit('select-range', range);
        return;
    }
    const suggestionKey =
        pressedElement?.closest<HTMLElement>('[data-suggestion-key]')?.dataset.suggestionKey;
    if (suggestionKey) {
        emit('select-suggestion', suggestionKey);
        return;
    }
    // A click on a block selects that block (with Cmd, Ctrl or Shift: adds it);
    // a click elsewhere clears the selection
    const additive = event.metaKey || event.ctrlKey || event.shiftKey;
    const time = props.dayStart + (yInLanes(event) / PX_PER_MINUTE) * 60_000;
    const block = props.blocks.find((b) => b.start <= time && b.end >= time);
    if (block) emit('select-block', block, additive);
    else if (!additive) emit('clear-range');
}

/** With a group selected, blocks outside it are dimmed */
function isDimmed(block: TimelineBlock): boolean {
    if (!props.highlighted.length) return false;
    return !props.highlighted.some((span) => span.start < block.end && span.end > block.start);
}

const visibleRange = computed(() => dragRange.value ?? props.range);

function blockTooltip(block: TimelineBlock): string {
    return block.items
        .slice(0, 5)
        .map((item) => `${formatHumanReadableDuration(item.seconds)}  ${item.title}`)
        .join('\n');
}
</script>

<template>
    <div ref="scroller" class="relative overflow-y-auto" data-testid="activity_timeline">
        <div class="flex select-none" :style="{ height: height + 'px' }">
            <!-- Hours -->
            <div class="relative w-16 shrink-0">
                <div
                    v-for="hour in hours"
                    :key="hour.top"
                    class="absolute right-2 -translate-y-1/2 whitespace-nowrap text-[11px] text-text-tertiary"
                    :style="{ top: hour.top + 'px' }">
                    {{ hour.top === 0 ? '' : hour.label }}
                </div>
            </div>

            <div
                ref="lanes"
                class="relative flex flex-1 cursor-crosshair border-l border-default-background-separator"
                @pointerdown="onPointerDown"
                @pointermove="onPointerMove"
                @pointerup="onPointerUp"
                @pointercancel="dragStartY = null">
                <!-- Hour lines -->
                <div
                    v-for="hour in hours"
                    :key="'line' + hour.top"
                    class="pointer-events-none absolute inset-x-0 border-t border-default-background-separator/60"
                    :style="{ top: hour.top + 'px' }" />

                <!-- Activity lane -->
                <div class="relative flex-1 border-r border-default-background-separator">
                    <div
                        v-for="(span, index) in idle"
                        :key="'idle' + index"
                        class="absolute inset-x-1 rounded-sm bg-tertiary/60 px-1.5 text-[11px] leading-4 text-text-tertiary"
                        :style="{
                            top: top(span.start) + 'px',
                            height: boxHeight(span.start, span.end) + 'px',
                        }">
                        <span v-if="boxHeight(span.start, span.end) >= 14">Idle</span>
                    </div>
                    <div
                        v-for="block in blocks"
                        :key="block.start + block.appName"
                        data-testid="activity_block"
                        class="absolute inset-x-1 overflow-hidden rounded-sm px-1.5 text-[11px] leading-4 text-white"
                        :class="[
                            isDimmed(block) ? 'opacity-30' : 'opacity-90',
                            selectedBlocks?.has(blockKey(block))
                                ? 'ring-2 ring-inset ring-white'
                                : '',
                        ]"
                        :style="{
                            top: top(block.start) + 'px',
                            height: boxHeight(block.start, block.end) + 'px',
                            backgroundColor: appColor(block.appName),
                        }"
                        :title="`${block.appName} · ${clock(block.start)}–${clock(block.end)}\n${blockTooltip(block)}`">
                        <span
                            v-if="boxHeight(block.start, block.end) >= 14"
                            class="flex items-center gap-1 truncate">
                            <ActivityIcon
                                v-if="icons?.[iconKey('app', block.appName)]"
                                :src="icons[iconKey('app', block.appName)]"
                                :name="block.appName"
                                :size="12" />
                            <span class="truncate">
                                {{ block.appName }}
                                <span class="opacity-75">{{ block.items[0]?.title }}</span>
                            </span>
                        </span>
                    </div>
                    <div
                        v-for="(span, index) in highlighted"
                        :key="'hl' + index"
                        data-testid="activity_highlight"
                        class="pointer-events-none absolute inset-x-0 rounded-sm ring-2 ring-white/80"
                        :style="{
                            top: top(span.start) + 'px',
                            height: boxHeight(span.start, span.end) + 'px',
                        }" />
                </div>

                <!-- Time entries lane -->
                <div class="relative flex-1">
                    <div
                        v-for="suggestion in suggestions ?? []"
                        :key="suggestion.key"
                        :data-suggestion-key="suggestion.key"
                        data-testid="activity_suggestion_block"
                        class="absolute inset-x-1 cursor-pointer overflow-hidden rounded-sm border border-dashed px-1.5 text-[11px] leading-4 text-text-secondary hover:text-text-primary"
                        :style="{
                            top: top(suggestion.start) + 'px',
                            height: boxHeight(suggestion.start, suggestion.end) + 'px',
                            borderColor: suggestion.color,
                            backgroundColor: suggestion.color + '1a',
                        }"
                        :title="`Suggested: ${suggestion.label} · ${clock(suggestion.start)}–${clock(suggestion.end)}`">
                        <span
                            v-if="boxHeight(suggestion.start, suggestion.end) >= 14"
                            class="block truncate">
                            {{ suggestion.label }}
                        </span>
                    </div>
                    <div
                        v-for="entry in entries"
                        :key="entry.id"
                        class="absolute inset-x-1 overflow-hidden rounded-sm border-l-4 bg-card-background px-1.5 text-[11px] leading-4 text-text-primary shadow-sm"
                        :style="{
                            top: top(entry.start) + 'px',
                            height: boxHeight(entry.start, entry.end) + 'px',
                            borderLeftColor: entry.color,
                        }"
                        :title="`${entry.label} · ${clock(entry.start)}–${clock(entry.end)}`">
                        <span v-if="boxHeight(entry.start, entry.end) >= 14" class="truncate block">
                            {{ entry.label }}
                        </span>
                    </div>
                </div>

                <!-- Selected range -->
                <div
                    v-if="visibleRange"
                    data-testid="activity_range"
                    class="pointer-events-none absolute inset-x-0 border-y-2 border-accent-500 bg-accent-500/15"
                    :style="{
                        top: top(visibleRange.start) + 'px',
                        height: boxHeight(visibleRange.start, visibleRange.end) + 'px',
                    }">
                    <span
                        class="absolute right-1 top-0.5 rounded bg-accent-500 px-1 text-[10px] text-white">
                        {{ clock(visibleRange.start) }}–{{ clock(visibleRange.end) }}
                    </span>
                </div>
            </div>
        </div>
    </div>
</template>
