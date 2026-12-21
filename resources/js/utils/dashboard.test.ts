import { describe, expect, it } from 'vitest';
import type { DashboardEntry } from '@/packages/api/src';
import {
    byClient,
    byDay,
    byMember,
    byProject,
    byTag,
    hasValues,
    hoursMinutes,
    hoursNumber,
    percentage,
    toCsv,
    totalSeconds,
    totalValue,
} from './dashboard';

function entry(partial: Partial<DashboardEntry>): DashboardEntry {
    return {
        id: 'e',
        start: '2026-03-02T09:00:00Z',
        end: '2026-03-02T10:00:00Z',
        duration: 3600,
        member_id: 'm1',
        user_name: 'Anna',
        project_id: 'p1',
        project_name: 'Website',
        project_color: '#ef5350',
        client_id: 'c1',
        client_name: 'Klant X',
        tags: [],
        billable: false,
        description: '',
        value: 8000,
        ...partial,
    };
}

const entries = [
    entry({ id: 'a', duration: 3600, tags: ['Development'] }),
    entry({
        id: 'b',
        duration: 1800,
        member_id: 'm2',
        user_name: 'Bram',
        tags: ['Development', 'Overleg'],
        value: 4000,
    }),
    entry({
        id: 'c',
        duration: 7200,
        project_id: null,
        project_name: null,
        project_color: null,
        client_id: null,
        client_name: null,
        value: null,
    }),
];

describe('dashboard groups', () => {
    it('adds up hours and value per member, largest first', () => {
        expect(byMember(entries).map((g) => [g.label, g.seconds, g.value])).toEqual([
            ['Anna', 10800, 8000],
            ['Bram', 1800, 4000],
        ]);
    });

    it('groups time without client or project under its own label', () => {
        expect(byClient(entries).map((g) => [g.label, g.seconds])).toEqual([
            ['No client', 7200],
            ['Klant X', 5400],
        ]);
        expect(byProject(entries)[1]).toMatchObject({
            label: 'Website',
            extra: 'Klant X',
            color: '#ef5350',
            seconds: 5400,
        });
    });

    it('counts a time entry for each of its tags', () => {
        expect(byTag(entries).map((g) => [g.label, g.seconds])).toEqual([
            ['No tag', 7200],
            ['Development', 5400],
            ['Overleg', 1800],
        ]);
    });

    it('totals', () => {
        expect(totalSeconds(entries)).toBe(12600);
        expect(totalValue(entries)).toBe(12000);
        expect(hasValues(entries)).toBe(true);
        expect(hasValues([entry({ value: null })])).toBe(false);
    });
});

describe('byDay', () => {
    it('fills the days between the first and the last with zero', () => {
        const days = byDay(
            [
                entry({ start: '2026-03-02T09:00:00Z', duration: 3600 }),
                entry({ start: '2026-03-04T09:00:00Z', duration: 1800 }),
                entry({ start: '2026-03-04T13:00:00Z', duration: 1800 }),
            ],
            (start) => start.slice(0, 10)
        );
        expect(days).toEqual([
            { date: '2026-03-02', seconds: 3600 },
            { date: '2026-03-03', seconds: 0 },
            { date: '2026-03-04', seconds: 3600 },
        ]);
    });

    it('is empty without time entries', () => {
        expect(byDay([], (s) => s)).toEqual([]);
    });
});

describe('formatting', () => {
    it('formats hours', () => {
        expect(hoursNumber(5400, 'en-US')).toBe('1.5');
        expect(hoursNumber(360000 + 1800, 'en-US')).toBe('101');
        expect(hoursMinutes(411060)).toBe('114:11');
    });

    it('formats a percentage, also when unknown', () => {
        expect(percentage(0.456)).toBe('46%');
        expect(percentage(NaN)).toBe('–');
    });

    it('writes CSV with semicolons and quotes', () => {
        expect(
            toCsv([
                ['Klant', 'Uren'],
                ['Klant "X"', 1.5],
            ])
        ).toBe('"Klant";"Uren"\n"Klant ""X""";"1.5"');
    });
});
