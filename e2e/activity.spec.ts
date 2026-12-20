import { expect } from '@playwright/test';
import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import type { TestContext } from './utils/api';

test.describe.configure({ timeout: 30000 });

// Noon UTC stays on the same calendar day in every timezone between UTC-11 and UTC+11
const DAY = new Date().toISOString().slice(0, 10);
const at = (time: string) => `${DAY}T${time}:00Z`;

async function enableActivityTracking(ctx: TestContext) {
    const response = await ctx.request.put(
        `${PLAYWRIGHT_BASE_URL}/api/v1/users/me/activity-settings`,
        { data: { enabled: true } }
    );
    expect(response.status()).toBe(200);
}

async function uploadDemoActivity(ctx: TestContext) {
    const response = await ctx.request.post(
        `${PLAYWRIGHT_BASE_URL}/api/v1/users/me/activities/batch`,
        {
            data: {
                device: { key: 'e2e-device', name: 'E2E laptop', platform: 'linux' },
                activities: [
                    {
                        external_id: 1,
                        start: at('11:00'),
                        end: at('11:40'),
                        app_name: 'Code',
                        window_title: 'invoice.ts - acme - Code',
                    },
                    {
                        external_id: 2,
                        start: at('11:40'),
                        end: at('12:00'),
                        app_name: 'Firefox',
                        window_title: 'Docs - Mozilla Firefox',
                        url: 'https://docs.example.com/page',
                    },
                    {
                        external_id: 3,
                        start: at('12:00'),
                        end: at('12:30'),
                        app_name: 'Code',
                        window_title: 'invoice.ts - acme - Code',
                    },
                ],
                idle_periods: [],
            },
        }
    );
    expect(response.status()).toBe(200);
}

test('activity page explains how to enable tracking when it is off', async ({ page }) => {
    await page.goto(PLAYWRIGHT_BASE_URL + '/activity');
    await expect(page.getByTestId('activity_disabled')).toBeVisible();
    await expect(page.getByText('Activity tracking is off')).toBeVisible();
});

test('creates a time entry from an app group', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);

    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    const codeGroup = page.getByTestId('activity_group').filter({ hasText: 'Code' });
    await expect(codeGroup).toContainText('1h 10min');

    await page.getByRole('tab', { name: 'Websites' }).click();
    await expect(page.getByTestId('activity_group')).toHaveText(/docs\.example\.com/);
    await page.getByRole('tab', { name: 'Apps' }).click();

    await codeGroup.click();
    await expect(page.getByTestId('activity_selection')).toContainText('2 blocks');

    // One entry per block: 11:00-11:40 and 12:00-12:30 (in UTC)
    await page.getByTestId('activity_split').check();
    await page.getByTestId('activity_create_entry').click();
    await expect(page.getByText('Creates 2 time entries')).toBeVisible();

    const created: { start: string; end: string; description: string }[] = [];
    page.on('response', async (response) => {
        if (
            response.request().method() === 'POST' &&
            response.url().includes('/time-entries') &&
            response.status() === 201
        ) {
            created.push((await response.json()).data);
        }
    });
    await page.getByRole('button', { name: 'Create Time Entry' }).click();

    await expect.poll(() => created.length).toBe(2);
    expect(created.map((entry) => [entry.start, entry.end]).sort()).toEqual([
        [at('11:00'), at('11:40')],
        [at('12:00'), at('12:30')],
    ]);
    expect(created[0]!.description).toBe('Code');
});

test('drag over the timeline selects a range', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);

    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    const block = page.getByTestId('activity_block').first();
    await expect(block).toBeVisible();
    const box = (await block.boundingBox())!;

    await page.mouse.move(box.x + box.width / 2, box.y + 2);
    await page.mouse.down();
    await page.mouse.move(box.x + box.width / 2, box.y + box.height / 2, { steps: 5 });
    await page.mouse.up();

    await expect(page.getByTestId('activity_range')).toBeVisible();
    await expect(page.getByTestId('activity_selection')).toContainText('Selected range');

    await page.keyboard.press('Escape');
    await expect(page.getByTestId('activity_range')).toHaveCount(0);
});

test('activity settings can be changed in the profile', async ({ page, ctx }) => {
    await page.goto(PLAYWRIGHT_BASE_URL + '/user/profile');
    const section = page.getByTestId('activity_settings');
    await section.getByLabel('Enable activity tracking').check();
    await section.getByLabel('Excluded apps').fill('1Password\nSignal');
    await section.getByRole('button', { name: 'Save' }).click();
    await expect(section.getByText('Saved.')).toBeVisible();

    const response = await ctx.request.get(
        `${PLAYWRIGHT_BASE_URL}/api/v1/users/me/activity-settings`
    );
    const settings = (await response.json()).data;
    expect(settings.enabled).toBe(true);
    expect(settings.excluded_apps).toEqual(['1Password', 'Signal']);
});
