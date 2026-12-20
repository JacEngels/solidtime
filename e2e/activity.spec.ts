import { expect } from '@playwright/test';
import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import { createProjectViaApi, type TestContext } from './utils/api';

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
    const codeApp = page.getByTestId('activity_app').filter({ hasText: 'Code' });
    await expect(codeApp).toContainText('1h 10min');

    // Websites and documents are nested under their app
    const firefox = page.getByTestId('activity_app').filter({ hasText: 'Firefox' });
    await firefox.getByTestId('activity_app_toggle').click();
    await expect(firefox.getByTestId('activity_item')).toHaveText(/docs\.example\.com/);

    await codeApp.getByTestId('activity_group').first().click();
    await expect(page.getByTestId('activity_selection')).toContainText('2 blocks');

    // One entry per block: 11:00-11:40 and 12:00-12:30 (in UTC)
    await page.getByTestId('activity_split').check();
    await page.getByTestId('activity_create_entry').click();
    await expect(page.getByText('Creates 2 time entries')).toBeVisible();

    const created: { start: string; end: string; description: string }[] = [];
    // The request bodies are read synchronously: reading response bodies afterwards can
    // fail when the browser already discarded them
    page.on('requestfinished', async (request) => {
        if (request.method() === 'POST' && request.url().includes('/time-entries')) {
            const response = await request.response();
            if (response?.status() === 201) created.push(request.postDataJSON());
        }
    });
    await page.getByRole('button', { name: 'Create Time Entry' }).click();

    await expect.poll(() => created.length, { timeout: 20000 }).toBe(2);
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

test('a rule suggests a time entry that can be added in one click', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const project = await createProjectViaApi(ctx, { name: 'Invoicing ' + Date.now() });
    const ruleResponse = await ctx.request.post(
        `${PLAYWRIGHT_BASE_URL}/api/v1/organizations/${ctx.orgId}/activity-rules`,
        {
            data: {
                project_id: project.id,
                description: 'Invoice work',
                app_pattern: 'Code',
                title_pattern: 'invoice',
            },
        }
    );
    expect(ruleResponse.status()).toBe(201);

    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    const suggestion = page.getByTestId('activity_suggestion');
    // 11:00-11:40 and 12:00-12:30 are 20 minutes apart, more than the default gap of 5
    await expect(suggestion).toHaveCount(2);
    await expect(suggestion.first()).toContainText(project.name);
    await expect(page.getByTestId('activity_suggestion_block')).toHaveCount(2);

    const [response] = await Promise.all([
        page.waitForResponse(
            (r) =>
                r.request().method() === 'POST' &&
                r.url().includes('/time-entries') &&
                r.status() === 201
        ),
        suggestion.first().getByRole('button', { name: 'Add suggestion' }).click(),
    ]);
    const entry = (await response.json()).data;
    expect([entry.start, entry.end, entry.project_id, entry.description]).toEqual([
        at('11:00'),
        at('11:40'),
        project.id,
        'Invoice work',
    ]);
    await expect(suggestion).toHaveCount(1);

    await suggestion.getByRole('button', { name: 'Dismiss suggestion' }).click();
    await expect(page.getByTestId('activity_suggestions')).toHaveCount(0);
});

test('creates a rule from a selected website', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);

    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    const firefox = page.getByTestId('activity_app').filter({ hasText: 'Firefox' });
    await firefox.getByTestId('activity_app_toggle').click();
    await firefox.getByTestId('activity_item').filter({ hasText: 'docs.example.com' }).click();
    await page.getByTestId('activity_create_rule').click();

    const modal = page.getByTestId('activity_rule_modal');
    await expect(modal.getByLabel('URL pattern')).toHaveValue('docs.example.com');
    await expect(page.getByTestId('activity_rule_preview')).toContainText('20min');
    await modal.getByLabel('Description').fill('Reading docs');
    await page.getByRole('button', { name: 'Create rule' }).click();
    await expect(page.getByText('Rule created')).toBeVisible();

    await page.getByTestId('activity_rules_button').click();
    await expect(page.getByTestId('activity_rules_list')).toContainText('Reading docs');
    await expect(page.getByTestId('activity_rules_list')).toContainText(
        'URL contains "docs.example.com"'
    );
});

test('selects several items and creates one time entry from them', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);

    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    const codeApp = page.getByTestId('activity_app').filter({ hasText: 'Code' });
    await codeApp.getByTestId('activity_group').first().click();

    // The checkbox adds the website to the selection
    const firefox = page.getByTestId('activity_app').filter({ hasText: 'Firefox' });
    await firefox.getByTestId('activity_app_toggle').click();
    await firefox
        .getByTestId('activity_item')
        .filter({ hasText: 'docs.example.com' })
        .getByRole('checkbox')
        .check();

    await expect(page.getByTestId('activity_selection_label')).toHaveText('Code, docs.example.com');
    await expect(page.getByTestId('activity_selection')).toContainText('1h 30min active');
    await expect(page.getByTestId('activity_create_rule')).toHaveCount(0);

    const created: { start: string; end: string; description: string }[] = [];
    // The request bodies are read synchronously: reading response bodies afterwards can
    // fail when the browser already discarded them
    page.on('requestfinished', async (request) => {
        if (request.method() === 'POST' && request.url().includes('/time-entries')) {
            const response = await request.response();
            if (response?.status() === 201) created.push(request.postDataJSON());
        }
    });
    await page.getByTestId('activity_create_entry').click();
    await page.getByRole('button', { name: 'Create Time Entry' }).click();

    await expect.poll(() => created.length, { timeout: 20000 }).toBe(1);
    expect([created[0]!.start, created[0]!.end]).toEqual([at('11:00'), at('12:30')]);
    expect(created[0]!.description).toBe('Code, docs.example.com');
});

test('cmd-click on timeline blocks selects several blocks', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);

    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    const blocks = page.getByTestId('activity_block');
    await expect(blocks).toHaveCount(3);
    await blocks.nth(0).click();
    await blocks.nth(1).click({ modifiers: ['ControlOrMeta'] });

    await expect(page.getByTestId('activity_selection_label')).toHaveText('Code, Firefox');
    await expect(page.getByTestId('activity_selection')).toContainText('1h 00min active');
});

test('shows uploaded app icons and favicons', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const png =
        'data:image/png;base64,iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==';
    const response = await ctx.request.put(
        `${PLAYWRIGHT_BASE_URL}/api/v1/users/me/activity-icons`,
        {
            data: {
                icons: [
                    { kind: 'app', name: 'Code', icon: png },
                    { kind: 'domain', name: 'docs.example.com', icon: png },
                ],
            },
        }
    );
    expect(response.status()).toBe(200);

    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    const codeApp = page.getByTestId('activity_app').filter({ hasText: 'Code' });
    await expect(codeApp.locator('img').first()).toHaveAttribute('src', png);
    const firefox = page.getByTestId('activity_app').filter({ hasText: 'Firefox' });
    await firefox.getByTestId('activity_app_toggle').click();
    await expect(firefox.getByTestId('activity_item').locator('img')).toHaveAttribute('src', png);
    await expect(page.getByTestId('activity_block').first().locator('img')).toHaveAttribute(
        'src',
        png
    );
});
