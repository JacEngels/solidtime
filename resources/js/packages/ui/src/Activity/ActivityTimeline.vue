<script setup lang="ts">
import { computed, nextTick, onMounted, ref, watch } from 'vue';
import { ClockIcon, ComputerDesktopIcon } from '@heroicons/vue/20/solid';
import ActivityIcon from './ActivityIcon.vue';
import type { DaySegment, SegmentTarget, StripRun } from './activityDay';
import {
    iconKey,
    segmentLabel,
    shortDuration,
    type Span,
    type TimelineBlock,
} from './activityTimeline';
import { getLocalizedDayJs } from '../utils/time';

export interface TimelineEntry extends Span {
    id: string;
    label: string;
    color: string;
}

const props = defineProps<{
    dayStart: number;
    dayEnd: number;
    /** 1 is an hour of 72 pixels */
    zoom: number;
    blocks: TimelineBlock[];
    /** Colour strip with the project of every moment */
    strip: StripRun[];
    /** Activity shown in the hover card */
    segments: DaySegment[];
    idle: Span[];
    entries: TimelineEntry[];
    /** Time entries that logging would create, drawn dashed */
    planned: TimelineEntry[];
    /** Name and colour of what activity belongs to; no colour when it is not a project */
    describeTarget: (target: SegmentTarget) => { label: string; color: string | null };
    deviceNames: Record<string, string>;
    /** Dragged range */
    range: Span | null;
    /** Spans of the selection */
    highlighted: Span[];
    selectedBlocks: Set<string>;
    /** Uploaded icons by iconKey() */
    icons: Record<string, string>;
    timeFormat?: string | null;
}>();

const emit = defineEmits<{
    'select-range': [range: Span];
    'clear-range': [];
    /** additive: add the block to (or remove it from) the selection */
    'select-block': [block: TimelineBlock, additive: boolean];
    'select-entry': [id: string];
    /** Right-click on a block, before the menu opens */
    menu: [block: TimelineBlock];
}>();

const MINUTE = 60_000;
// Pointer travel (px) before a press counts as a drag instead of a click
const DRAG_THRESHOLD = 4;
const HOVER_CARD_WIDTH = 288;
const HOVER_CARD_HEIGHT = 170;

const pxPerMinute = computed(() => 1.2 * props.zoom);
const totalMinutes = computed(() => (props.dayEnd - props.dayStart) / MINUTE);
const height = computed(() => totalMinutes.value * pxPerMinute.value);

function top(ms: number): number {
    return (Math.max(0, ms - props.dayStart) / MINUTE) * pxPerMinute.value;
}

function boxHeight(span: Span): number {
    const start = Math.max(span.start, props.dayStart);
    const end = Math.min(span.end, props.dayEnd);
    return Math.max(2, ((end - start) / MINUTE) * pxPerMinute.value);
}

function box(span: Span, gap = 0) {
    return {
        top: `${top(span.start)}px`,
        height: `${Math.max(2, boxHeight(span) - gap)}px`,
    };
}

function clock(ms: number, withSeconds = false): string {
    const seconds = withSeconds ? ':ss' : '';
    const format = props.timeFormat === '12-hours' ? `h:mm${seconds} A` : `HH:mm${seconds}`;
    return getLocalizedDayJs(new Date(ms).toISOString()).format(format);
}

const hours = computed(() => {
    const result: { top: number; label: string }[] = [];
    for (let minute = 0; minute < totalMinutes.value; minute += 60) {
        result.push({
            top: minute * pxPerMinute.value,
            label: clock(props.dayStart + minute * MINUTE),
        });
    }
    return result;
});

const scroller = ref<HTMLElement | null>(null);
const lanes = ref<HTMLElement | null>(null);
const activityLane = ref<HTMLElement | null>(null);

/** Scrolls to the first activity of the day (or 08:00 when there is none) */
function scrollToStart() {
    if (!scroller.value) return;
    const first = props.blocks[0]?.start ?? props.entries[0]?.start;
    const start = first ?? props.dayStart + 8 * 60 * MINUTE;
    scroller.value.scrollTop = Math.max(0, top(start) - 32);
}

onMounted(scrollToStart);
watch(
    () => [props.dayStart, props.blocks.length > 0],
    () => requestAnimationFrame(scrollToStart)
);
watch(
    () => props.zoom,
    async (zoom, previous) => {
        // Zoom around the middle of what is visible
        const element = scroller.value;
        if (!element) return;
        const half = element.clientHeight / 2;
        const middle = element.scrollTop + half;
        await nextTick();
        element.scrollTop = (middle * zoom) / previous - half;
    }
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

function yInLanes(event: MouseEvent): number {
    const rect = lanes.value!.getBoundingClientRect();
    return Math.min(Math.max(event.clientY - rect.top, 0), height.value);
}

function timeAt(y: number): number {
    return props.dayStart + (y / pxPerMinute.value) * MINUTE;
}

function snappedTime(y: number): number {
    return props.dayStart + Math.round(y / pxPerMinute.value) * MINUTE;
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
    hovered.value = null;
    dragCurrentY.value = yInLanes(event);
    // Dragging an edge of the range moves that edge; the other one stays
    const rangeEdge = pressedElement.dataset.rangeEdge;
    if (rangeEdge && props.range) {
        dragStartY.value = top(rangeEdge === 'start' ? props.range.end : props.range.start);
    } else {
        dragStartY.value = dragCurrentY.value;
    }
    (event.currentTarget as HTMLElement).setPointerCapture(event.pointerId);
}

function onPointerMove(event: PointerEvent) {
    if (dragStartY.value === null) {
        updateHover(event);
        return;
    }
    dragCurrentY.value = yInLanes(event);
}

function blockAt(y: number): TimelineBlock | undefined {
    const time = timeAt(y);
    return props.blocks.find((block) => block.start <= time && block.end >= time);
}

function onPointerUp(event: PointerEvent) {
    if (dragStartY.value === null) return;
    const range = dragRange.value;
    const wasDrag = dragging.value;
    dragStartY.value = null;
    dragCurrentY.value = null;
    if (wasDrag) {
        if (range && range.end > range.start) emit('select-range', range);
        return;
    }
    const entryId = pressedElement?.closest<HTMLElement>('[data-entry-id]')?.dataset.entryId;
    if (entryId) {
        emit('select-entry', entryId);
        return;
    }
    // A click on a block selects that block (with Cmd, Ctrl or Shift: adds it);
    // a click elsewhere clears the selection
    const additive = event.metaKey || event.ctrlKey || event.shiftKey;
    const block = activityLane.value?.contains(pressedElement)
        ? blockAt(yInLanes(event))
        : undefined;
    if (block) emit('select-block', block, additive);
    else if (!additive) emit('clear-range');
}

function onContextMenu(event: MouseEvent) {
    hovered.value = null;
    const block = activityLane.value?.contains(event.target as HTMLElement)
        ? blockAt(yInLanes(event))
        : undefined;
    if (block) emit('menu', block);
    // Nothing to assign here, so no menu
    else event.preventDefault();
}

// Hover card with the exact activity under the pointer
const hovered = ref<{ segment: DaySegment; left: number; top: number } | null>(null);

function updateHover(event: PointerEvent) {
    if (
        event.pointerType === 'touch' ||
        !activityLane.value?.contains(event.target as HTMLElement)
    ) {
        hovered.value = null;
        return;
    }
    const time = timeAt(yInLanes(event));
    // Very short activity is hard to hit exactly
    const margin = (2 / pxPerMinute.value) * MINUTE;
    const segment =
        props.segments.find((item) => item.start <= time && item.end > time) ??
        props.segments.find((item) => item.start - margin <= time && item.end + margin > time);
    if (!segment) {
        hovered.value = null;
        return;
    }
    const lane = activityLane.value.getBoundingClientRect();
    hovered.value = {
        segment,
        left: Math.min(lane.right + 8, window.innerWidth - HOVER_CARD_WIDTH - 8),
        top: Math.max(8, Math.min(event.clientY + 12, window.innerHeight - HOVER_CARD_HEIGHT - 8)),
    };
}

function exactDuration(segment: Span): string {
    const seconds = Math.round((segment.end - segment.start) / 1000);
    const minutes = Math.floor(seconds / 60);
    const rest = `${String(seconds % 60).padStart(2, '0')}s`;
    return minutes >= 60
        ? `${Math.floor(minutes / 60)}h ${String(minutes % 60).padStart(2, '0')}min`
        : minutes
          ? `${minutes}min ${rest}`
          : rest;
}

/** With a selection, blocks outside it are dimmed */
function isDimmed(block: TimelineBlock): boolean {
    if (!props.highlighted.length) return false;
    return !props.highlighted.some((span) => span.start < block.end && span.end > block.start);
}

/** What was used besides the main item, as far as it fits */
function moreItems(block: TimelineBlock) {
    const room = Math.floor((boxHeight(block) - 28) / 17);
    return block.items
        .slice(1, 1 + Math.max(0, Math.min(room, 6)))
        .filter((item) => item.seconds >= 60);
}

const visibleRange = computed(() => dragRange.value ?? props.range);
</script>

<template>
    <div
        ref="scroller"
        class="relative overflow-y-auto"
        data-testid="activity_timeline"
        @scroll="hovered = null">
        <div class="flex select-none" :style="{ height: height + 'px' }">
            <!-- Hours -->
            <div class="relative w-14 shrink-0">
                <div
                    v-for="hour in hours"
                    :key="hour.top"
                    class="absolute right-2 -translate-y-1/2 whitespace-nowrap text-[11px] tabular-nums text-text-tertiary"
                    :style="{ top: hour.top + 'px' }">
                    {{ hour.top === 0 ? '' : hour.label }}
                </div>
            </div>

            <div
                ref="lanes"
                class="relative flex min-w-0 flex-1 cursor-crosshair"
                @pointerdown="onPointerDown"
                @pointermove="onPointerMove"
                @pointerup="onPointerUp"
                @pointerleave="hovered = null"
                @pointercancel="dragStartY = null"
                @contextmenu="onContextMenu">
                <!-- Hour lines -->
                <div
                    v-for="hour in hours"
                    :key="'line' + hour.top"
                    class="pointer-events-none absolute inset-x-0 border-t border-default-background-separator/60"
                    :style="{ top: hour.top + 'px' }" />

                <!-- Activity -->
                <div
                    ref="activityLane"
                    class="relative min-w-0 flex-1 border-r border-default-background-separator"
                    data-testid="activity_lane">
                    <div class="absolute inset-y-0 left-1 w-3.5">
                        <div
                            v-for="run in strip"
                            :key="run.deviceId + run.start"
                            data-testid="activity_strip"
                            class="absolute rounded-[1px]"
                            :class="{
                                'border border-border-secondary': run.target.kind === 'not_work',
                                'bg-text-quaternary': run.target.kind === 'unassigned',
                            }"
                            :style="{
                                ...box(run, 1),
                                left: (run.column / run.columns) * 100 + '%',
                                width: `calc(${100 / run.columns}% - ${run.columns > 1 ? 1 : 0}px)`,
                                backgroundColor:
                                    run.target.kind === 'not_work' ||
                                    run.target.kind === 'unassigned'
                                        ? undefined
                                        : (describeTarget(run.target).color ?? undefined),
                            }" />
                    </div>

                    <div class="absolute inset-y-0 left-[26px] right-1.5">
                        <div
                            v-for="span in idle"
                            :key="'idle' + span.start"
                            class="absolute inset-x-0 overflow-hidden rounded-md bg-tertiary/40 px-2 py-1 text-[11px] leading-4 text-text-tertiary"
                            :style="box(span, 2)">
                            <span v-if="boxHeight(span) >= 22">Idle</span>
                        </div>
                        <div
                            v-for="block in blocks"
                            :key="block.key"
                            data-testid="activity_block"
                            class="absolute inset-x-0 overflow-hidden rounded-md border bg-card-background px-2 text-xs"
                            :class="[
                                isDimmed(block) ? 'opacity-40' : '',
                                selectedBlocks.has(block.key)
                                    ? 'border-accent-500'
                                    : 'border-card-border',
                                boxHeight(block) >= 28 ? 'py-1.5' : '',
                            ]"
                            :style="box(block, 2)">
                            <template v-if="boxHeight(block) >= 18">
                                <div class="flex items-center gap-1.5 leading-4">
                                    <ActivityIcon
                                        :src="icons[iconKey('app', block.items[0]!.appName)]"
                                        :name="block.items[0]!.appName"
                                        :size="14" />
                                    <span
                                        class="min-w-0 flex-1 truncate font-medium text-text-primary">
                                        {{ block.items[0]!.label }}
                                    </span>
                                    <span class="shrink-0 tabular-nums text-text-secondary">
                                        {{ shortDuration(block.seconds) }}
                                    </span>
                                </div>
                                <div
                                    v-for="item in moreItems(block)"
                                    :key="item.appName + item.label"
                                    class="flex gap-2 pl-5 text-[11px] leading-[17px] text-text-tertiary">
                                    <span class="min-w-0 flex-1 truncate">{{ item.label }}</span>
                                    <span class="shrink-0 tabular-nums">
                                        {{ shortDuration(item.seconds) }}
                                    </span>
                                </div>
                            </template>
                        </div>
                    </div>

                    <div
                        v-for="span in highlighted"
                        :key="'highlight' + span.start"
                        data-testid="activity_highlight"
                        class="pointer-events-none absolute inset-x-0.5 rounded-sm border border-accent-500 bg-accent-500/20"
                        :style="box(span)" />
                </div>

                <!-- Time entries -->
                <div class="relative min-w-0 flex-1">
                    <div
                        v-for="entry in planned"
                        :key="'planned' + entry.id"
                        data-testid="activity_planned"
                        class="absolute inset-x-1.5 overflow-hidden rounded-md border border-dashed px-2 py-1 text-xs leading-4 text-text-secondary"
                        :style="{
                            ...box(entry, 2),
                            borderColor: entry.color,
                            backgroundColor: entry.color + '1a',
                        }"
                        :title="`Not logged yet: ${entry.label}`">
                        <template v-if="boxHeight(entry) >= 24">
                            <div class="truncate text-text-primary">{{ entry.label }}</div>
                            <div v-if="boxHeight(entry) >= 42" class="truncate text-[11px]">
                                {{ clock(entry.start) }}–{{ clock(entry.end) }} ·
                                {{ shortDuration((entry.end - entry.start) / 1000) }}
                            </div>
                        </template>
                    </div>
                    <div
                        v-for="entry in entries"
                        :key="entry.id"
                        :data-entry-id="entry.id"
                        data-testid="activity_entry"
                        class="absolute inset-x-1.5 cursor-pointer overflow-hidden rounded-md border border-l-[3px] border-card-border bg-card-background px-2 text-xs leading-4 hover:bg-card-background-active"
                        :class="{ 'py-1': boxHeight(entry) >= 26 }"
                        :style="{ ...box(entry, 2), borderLeftColor: entry.color }"
                        :title="`${entry.label} · ${clock(entry.start)}–${clock(entry.end)}`">
                        <template v-if="boxHeight(entry) >= 18">
                            <div class="truncate font-medium text-text-primary">
                                {{ entry.label }}
                            </div>
                            <div
                                v-if="boxHeight(entry) >= 42"
                                class="truncate text-[11px] text-text-tertiary">
                                {{ clock(entry.start) }}–{{ clock(entry.end) }} ·
                                {{ shortDuration((entry.end - entry.start) / 1000) }}
                            </div>
                        </template>
                    </div>
                </div>

                <!-- Selected range -->
                <div
                    v-if="visibleRange"
                    data-testid="activity_range"
                    class="pointer-events-none absolute inset-x-0 border-y-2 border-accent-500 bg-accent-500/15"
                    :style="box(visibleRange)">
                    <span
                        class="absolute right-2 top-1 rounded bg-accent-500 px-1.5 text-[11px] leading-4 text-white">
                        {{ clock(visibleRange.start) }}–{{ clock(visibleRange.end) }}
                    </span>
                    <span
                        v-for="rangeEdge in ['start', 'end']"
                        :key="rangeEdge"
                        :data-range-edge="rangeEdge"
                        class="pointer-events-auto absolute left-1/2 h-1.5 w-8 -translate-x-1/2 cursor-ns-resize rounded-full bg-accent-500"
                        :class="rangeEdge === 'start' ? '-top-1' : '-bottom-1'" />
                </div>
            </div>
        </div>

        <Teleport to="body">
            <div
                v-if="hovered"
                data-testid="activity_hover_card"
                class="pointer-events-none fixed z-50 w-72 rounded-lg border border-card-border bg-popover p-3 text-xs text-text-secondary shadow-lg"
                :style="{ left: hovered.left + 'px', top: hovered.top + 'px' }">
                <div class="flex items-center gap-2 text-sm">
                    <ActivityIcon
                        :src="icons[iconKey('app', hovered.segment.appName)]"
                        :name="hovered.segment.appName"
                        :size="18" />
                    <span class="min-w-0 flex-1 truncate font-semibold text-text-primary">
                        {{ hovered.segment.appName }}
                    </span>
                    <span class="shrink-0 font-semibold tabular-nums text-text-primary">
                        {{ exactDuration(hovered.segment) }}
                    </span>
                </div>
                <div class="mt-1.5 line-clamp-2 break-words text-sm">
                    {{ hovered.segment.title || segmentLabel(hovered.segment) }}
                </div>
                <div
                    class="mt-2 space-y-1.5 border-t border-default-background-separator pt-2 tabular-nums">
                    <div class="flex items-center gap-2">
                        <span class="flex w-4 justify-center">
                            <span
                                class="h-2.5 w-2.5 rounded-full border border-border-secondary"
                                :style="{
                                    backgroundColor:
                                        describeTarget(hovered.segment.target).color ?? undefined,
                                }" />
                        </span>
                        <span class="truncate">
                            {{ describeTarget(hovered.segment.target).label }}
                        </span>
                    </div>
                    <div class="flex items-center gap-2">
                        <ComputerDesktopIcon class="h-4 w-4 text-text-tertiary" />
                        <span class="truncate">
                            {{ deviceNames[hovered.segment.deviceId] ?? 'Unknown device' }}
                        </span>
                    </div>
                    <div class="flex items-center gap-2">
                        <ClockIcon class="h-4 w-4 text-text-tertiary" />
                        {{ clock(hovered.segment.start, true) }}–{{
                            clock(hovered.segment.end, true)
                        }}
                    </div>
                </div>
            </div>
        </Teleport>
    </div>
</template>
