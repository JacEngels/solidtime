import type { DashboardEntry } from '@/packages/api/src';

/** Totals of a group of time entries: seconds and value in cents */
export type DashboardGroup = {
    key: string;
    label: string;
    seconds: number;
    value: number;
    color: string | null;
    /** Second column, e.g. the client of a project */
    extra: string | null;
};

export const NO_CLIENT = 'No client';
export const NO_PROJECT = 'No project';
export const NO_TAG = 'No tag';

export function groupEntries(
    entries: DashboardEntry[],
    keysOf: (
        entry: DashboardEntry
    ) => { key: string; label: string; color?: string | null; extra?: string | null }[]
): DashboardGroup[] {
    const groups = new Map<string, DashboardGroup>();
    for (const entry of entries) {
        for (const { key, label, color, extra } of keysOf(entry)) {
            const group = groups.get(key) ?? {
                key,
                label,
                seconds: 0,
                value: 0,
                color: color ?? null,
                extra: extra ?? null,
            };
            group.seconds += entry.duration;
            group.value += entry.value ?? 0;
            groups.set(key, group);
        }
    }
    return [...groups.values()].sort((a, b) => b.seconds - a.seconds);
}

export function byMember(entries: DashboardEntry[]): DashboardGroup[] {
    return groupEntries(entries, (e) => [{ key: e.member_id, label: e.user_name }]);
}

export function byClient(entries: DashboardEntry[]): DashboardGroup[] {
    return groupEntries(entries, (e) => [
        { key: e.client_id ?? 'none', label: e.client_name ?? NO_CLIENT },
    ]);
}

export function byProject(entries: DashboardEntry[]): DashboardGroup[] {
    return groupEntries(entries, (e) => [
        {
            key: e.project_id ?? 'none',
            label: e.project_name ?? NO_PROJECT,
            color: e.project_color,
            extra: e.client_name ?? NO_CLIENT,
        },
    ]);
}

/**
 * Hours per tag (the activities of Kimai). A time entry with several tags counts
 * for each of them, so the groups can add up to more than the total.
 */
export function byTag(entries: DashboardEntry[]): DashboardGroup[] {
    return groupEntries(entries, (e) =>
        e.tags.length > 0
            ? [...new Set(e.tags)].map((tag) => ({ key: tag, label: tag }))
            : [{ key: '', label: NO_TAG }]
    );
}

export function totalSeconds(entries: DashboardEntry[]): number {
    return entries.reduce((sum, e) => sum + e.duration, 0);
}

export function totalValue(entries: DashboardEntry[]): number {
    return entries.reduce((sum, e) => sum + (e.value ?? 0), 0);
}

/** Whether the values are known: null for members that can not see rates */
export function hasValues(entries: DashboardEntry[]): boolean {
    return entries.some((e) => e.value !== null);
}

/**
 * Hours per day from the first to the last day with time, empty days as 0.
 * `dayOf` turns a start time into a local date (YYYY-MM-DD).
 */
export function byDay(
    entries: DashboardEntry[],
    dayOf: (start: string) => string
): { date: string; seconds: number }[] {
    if (entries.length === 0) {
        return [];
    }
    const totals = new Map<string, number>();
    for (const e of entries) {
        const day = dayOf(e.start);
        totals.set(day, (totals.get(day) ?? 0) + e.duration);
    }
    const days = [...totals.keys()].sort();
    const result: { date: string; seconds: number }[] = [];
    const cursor = new Date(`${days[0]}T12:00:00Z`);
    const last = new Date(`${days[days.length - 1]}T12:00:00Z`);
    while (cursor <= last) {
        const key = cursor.toISOString().slice(0, 10);
        result.push({ date: key, seconds: totals.get(key) ?? 0 });
        cursor.setUTCDate(cursor.getUTCDate() + 1);
    }
    return result;
}

export type Colleague = { id: string; name: string; seconds: number };

export function colleaguesOf(entries: DashboardEntry[]): Colleague[] {
    return byMember(entries).map((g) => ({ id: g.key, name: g.label, seconds: g.seconds }));
}

/** Hours as a number for cards: 35.5 or, from 100 on, 232 */
export function hoursNumber(seconds: number, locale?: string): string {
    const hours = seconds / 3600;
    return new Intl.NumberFormat(locale, { maximumFractionDigits: hours < 100 ? 1 : 0 }).format(
        hours
    );
}

/** 114:11 */
export function hoursMinutes(seconds: number): string {
    const total = Math.round(seconds / 60);
    return `${Math.floor(total / 60)}:${String(total % 60).padStart(2, '0')}`;
}

/** Fraction as a percentage, "–" when unknown */
export function percentage(fraction: number): string {
    return Number.isFinite(fraction) ? `${Math.round(fraction * 100)}%` : '–';
}

/** CSV with semicolons, which Excel opens correctly in Dutch settings */
export function toCsv(rows: (string | number)[][]): string {
    return rows
        .map((row) => row.map((cell) => `"${String(cell).replace(/"/g, '""')}"`).join(';'))
        .join('\n');
}

export function downloadCsv(fileName: string, rows: (string | number)[][]): void {
    const url = URL.createObjectURL(
        new Blob(['\uFEFF' + toCsv(rows)], { type: 'text/csv;charset=utf-8' })
    );
    const link = document.createElement('a');
    link.href = url;
    link.download = fileName;
    link.click();
    URL.revokeObjectURL(url);
}
