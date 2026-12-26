import { expect } from '@playwright/test';
import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import type { Page } from '@playwright/test';
import { createProjectViaApi, type TestContext } from './utils/api';

test.describe.configure({ timeout: 60000 });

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

interface EntryBody {
    start: string;
    end: string;
    description: string;
    project_id: string | null;
}

async function getTimeEntries(ctx: TestContext): Promise<EntryBody[]> {
    const response = await ctx.request.get(
        `${PLAYWRIGHT_BASE_URL}/api/v1/organizations/${ctx.orgId}/time-entries`,
        { params: { member_id: ctx.memberId } }
    );
    expect(response.status()).toBe(200);
    const entries = (await response.json()).data as EntryBody[];
    return entries.sort((a, b) => a.start.localeCompare(b.start));
}

async function openDay(page: Page) {
    await page.goto(`${PLAYWRIGHT_BASE_URL}/activity?date=${DAY}`);
    await expect(page.getByTestId('activity_app').first()).toBeVisible({ timeout: 15000 });
}

const appRow = (page: Page, name: string) =>
    page.getByTestId('activity_app').filter({ hasText: name });

/** Right-click an app and choose a project in the menu */
async function assignApp(page: Page, app: string, project: string) {
    await appRow(page, app).getByTestId('activity_group').first().click({ button: 'right' });
    await page.getByTestId('activity_menu').getByText('Assign').click();
    await page.getByTestId('activity_project_option').filter({ hasText: project }).first().click();
    await expect(page.getByTestId('activity_menu')).toHaveCount(0);
}

const card = (page: Page, project: string) =>
    page.getByTestId('activity_project_card').filter({ hasText: project });

test('assigns an app to a project, logs the day total and can undo both', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const project = await createProjectViaApi(ctx, { name: 'Webshop ' + Date.now() });
    await openDay(page);

    const unassigned = page.getByTestId('activity_tab_unassigned');
    await expect(unassigned).toContainText('1h 30min');
    await assignApp(page, 'Code', project.name);
    await expect(unassigned).toContainText('0h 20min');
    await expect(page.getByTestId('activity_result')).toContainText(`1h 10min to ${project.name}`);

    await page.getByTestId('activity_result').getByRole('button', { name: 'Undo' }).click();
    await expect(unassigned).toContainText('1h 30min');
    await expect(card(page, project.name)).toHaveCount(0);

    await assignApp(page, 'Code', project.name);
    const projectCard = card(page, project.name);
    await expect(projectCard).toContainText('1h 10min');

    // Without a description it can't be logged
    await projectCard.getByTestId('activity_log_line').click();
    await expect(projectCard.getByRole('alert')).toBeVisible();
    expect(await getTimeEntries(ctx)).toHaveLength(0);

    await projectCard.getByRole('textbox').fill('Product page');
    await expect(page.getByTestId('activity_planned')).toHaveCount(1);
    await projectCard.getByTestId('activity_log_line').click();
    await expect(projectCard).toContainText('Logged');
    // The exact total (40 + 30 minutes) as one entry from the first activity on
    expect(await getTimeEntries(ctx)).toMatchObject([
        {
            start: at('11:00'),
            end: at('12:10'),
            description: 'Product page',
            project_id: project.id,
        },
    ]);
    // An entry made from activity does not cover the activity at that time
    await expect(unassigned).toContainText('0h 20min');

    await openDay(page);
    await expect(projectCard).toContainText('Logged');
    await expect(projectCard).toContainText('Product page');
    await projectCard.getByRole('button', { name: 'Undo' }).click();
    await expect(projectCard.getByRole('textbox')).toHaveValue('Product page');
    expect(await getTimeEntries(ctx)).toHaveLength(0);
});

test('logs one entry per work block when chosen', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const project = await createProjectViaApi(ctx, { name: 'Webshop ' + Date.now() });
    await openDay(page);
    await assignApp(page, 'Code', project.name);

    const projectCard = card(page, project.name);
    await projectCard.getByTestId('activity_line_mode').click();
    await page.getByRole('menuitem', { name: /One entry per work block/ }).click();
    await expect(projectCard.getByTestId('activity_line_mode')).toContainText('2 blocks');
    await projectCard.getByRole('textbox').fill('Product page');
    await page.getByTestId('activity_log_all').click();

    await expect(projectCard).toContainText('2 entries');
    expect((await getTimeEntries(ctx)).map((entry) => [entry.start, entry.end])).toEqual([
        [at('11:00'), at('11:40')],
        [at('12:00'), at('12:30')],
    ]);
});

test('a project can have several entries with their own description', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const project = await createProjectViaApi(ctx, { name: 'Webshop ' + Date.now() });
    await openDay(page);
    await assignApp(page, 'Code', project.name);
    await expect(card(page, project.name)).toBeVisible();

    await appRow(page, 'Firefox').getByTestId('activity_group').first().click();
    await page.getByTestId('activity_assign').click();
    await page.getByRole('button', { name: `Separate entry for ${project.name}` }).click();

    const lines = card(page, project.name).getByTestId('activity_line');
    await expect(lines).toHaveCount(2);
    await expect(lines.nth(0)).toContainText('1h 10min');
    await expect(lines.nth(1)).toContainText('0h 20min');
    await expect(page.getByTestId('activity_tab_unassigned')).toContainText('0h 00min');
    await expect(page.getByTestId('activity_empty')).toContainText('Everything is assigned');

    await lines.nth(0).getByRole('textbox').fill('Product page');
    await lines.nth(1).getByRole('textbox').fill('Reading docs');
    // Descriptions are saved in the background; that must not affect lines still to be logged
    await page.route('**/time-entries', async (route) => {
        if (route.request().method() === 'POST') await page.waitForTimeout(1500);
        await route.continue();
    });
    await page.getByTestId('activity_log_all').click();
    await expect(page.getByTestId('activity_logged')).toContainText('1h 30min logged', {
        timeout: 20000,
    });
    expect(
        (await getTimeEntries(ctx)).map((entry) => [entry.start, entry.end, entry.description])
    ).toEqual([
        [at('11:00'), at('12:10'), 'Product page'],
        [at('12:10'), at('12:30'), 'Reading docs'],
    ]);
});

test('updates the time entry when activity is added after logging', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const project = await createProjectViaApi(ctx, { name: 'Webshop ' + Date.now() });
    await openDay(page);
    await assignApp(page, 'Code', project.name);
    const projectCard = card(page, project.name);
    await projectCard.getByRole('textbox').fill('Product page');
    await projectCard.getByTestId('activity_log_line').click();
    await expect(projectCard).toContainText('Logged');

    await assignApp(page, 'Firefox', project.name);
    await expect(projectCard.getByTestId('activity_line_changed')).toHaveText(
        '20min added since logging'
    );
    await projectCard.getByRole('button', { name: 'Update entry' }).click();
    await expect(projectCard).toContainText('Logged');
    expect((await getTimeEntries(ctx)).map((entry) => [entry.start, entry.end])).toEqual([
        [at('11:00'), at('12:30')],
    ]);
});

test('always assigning saves a rule for the next time', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const project = await createProjectViaApi(ctx, { name: 'Docs ' + Date.now() });
    await openDay(page);
    const firefox = appRow(page, 'Firefox');
    await firefox.getByTestId('activity_app_toggle').click();
    await firefox.getByTestId('activity_item').click({ button: 'right' });
    await page.getByTestId('activity_menu').getByText('Assign').click();

    // Off by default
    const always = page.getByTestId('activity_always');
    await expect(always).not.toBeChecked();
    await always.click();
    await page.getByLabel('Search projects or clients').fill(project.name);
    await page.keyboard.press('Enter');
    await expect(page.getByTestId('activity_result')).toContainText('Rule saved');

    // New activity on the website is assigned by the rule
    const response = await ctx.request.post(
        `${PLAYWRIGHT_BASE_URL}/api/v1/users/me/activities/batch`,
        {
            data: {
                device: { key: 'e2e-device', name: 'E2E laptop', platform: 'linux' },
                activities: [
                    {
                        external_id: 4,
                        start: at('12:30'),
                        end: at('12:45'),
                        app_name: 'Firefox',
                        window_title: 'Other page',
                        url: 'https://docs.example.com/other',
                    },
                ],
            },
        }
    );
    expect(response.status()).toBe(200);
    await openDay(page);
    await expect(card(page, project.name)).toContainText('0h 35min');

    await page.getByTestId('activity_rules_button').click();
    await expect(page.getByTestId('activity_rules_list')).toContainText(
        'URL contains "docs.example.com"'
    );
});

test('marks activity as not work and shows it in the list of all activity', async ({
    page,
    ctx,
}) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    await openDay(page);
    await appRow(page, 'Firefox').getByTestId('activity_group').first().click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Mark as not work' }).click();

    await expect(page.getByTestId('activity_tab_unassigned')).toContainText('1h 10min');
    await expect(page.getByTestId('activity_progress')).toContainText('20min not work');
    await expect(appRow(page, 'Firefox')).toHaveCount(0);

    await page.getByTestId('activity_tab_all').click();
    await appRow(page, 'Firefox').getByTestId('activity_group').first().click({ button: 'right' });
    await page.getByRole('menuitem', { name: 'Remove assignment' }).click();
    await expect(page.getByTestId('activity_tab_unassigned')).toContainText('1h 30min');
});

test('a dragged range filters the list and can be assigned', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    const project = await createProjectViaApi(ctx, { name: 'Webshop ' + Date.now() });
    await openDay(page);
    const block = (await page.getByTestId('activity_block').first().boundingBox())!;

    // 11:00 to 11:20: 2.4 pixels per minute
    await page.mouse.move(block.x + block.width / 2, block.y + 0.5);
    await page.mouse.down();
    await page.mouse.move(block.x + block.width / 2, block.y + 20 * 2.4, { steps: 5 });
    await page.mouse.up();
    await expect(page.getByTestId('activity_range')).toBeVisible();
    await expect(page.getByTestId('activity_tab_unassigned')).toContainText('0h 20min');
    await expect(page.getByTestId('activity_app')).toHaveCount(1);

    await page.getByTestId('activity_assign').click();
    await page.getByTestId('activity_project_option').filter({ hasText: project.name }).click();
    await expect(card(page, project.name)).toContainText('0h 20min');
    await expect(page.getByTestId('activity_tab_unassigned')).toContainText('1h 10min');
    await openDay(page);
    await expect(card(page, project.name)).toContainText('0h 20min');
});

test('escape clears a dragged range', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    await openDay(page);
    const block = (await page.getByTestId('activity_block').first().boundingBox())!;
    await page.mouse.move(block.x + 20, block.y + 2);
    await page.mouse.down();
    await page.mouse.move(block.x + 20, block.y + 40, { steps: 5 });
    await page.mouse.up();
    await expect(page.getByTestId('activity_range')).toBeVisible();
    await page.keyboard.press('Escape');
    await expect(page.getByTestId('activity_range')).toHaveCount(0);
});

test('activity in a time entry made by hand counts as assigned', async ({ page, ctx }) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    await openDay(page);

    // One entry per block for several selected items
    await appRow(page, 'Code').getByTestId('activity_group').first().click();
    await expect(page.getByTestId('activity_selection_label')).toHaveText('Code · 1h 10min');
    await page.getByTestId('activity_split').check();
    await page.getByTestId('activity_create_entry').click();
    await expect(page.getByText('Creates 2 time entries')).toBeVisible();
    await page.getByRole('button', { name: 'Create Time Entry' }).click();

    await expect(page.getByTestId('activity_entry')).toHaveCount(2);
    await expect(page.getByTestId('activity_tab_unassigned')).toContainText('0h 20min');
    expect((await getTimeEntries(ctx)).map((entry) => [entry.start, entry.end])).toEqual([
        [at('11:00'), at('11:40')],
        [at('12:00'), at('12:30')],
    ]);
});

test('hovering the timeline shows what was used and zoom changes the scale', async ({
    page,
    ctx,
}) => {
    await enableActivityTracking(ctx);
    await uploadDemoActivity(ctx);
    await openDay(page);
    const block = page.getByTestId('activity_block').first();
    await block.hover();
    const hoverCard = page.getByTestId('activity_hover_card');
    await expect(hoverCard).toContainText('E2E laptop');
    await expect(hoverCard).toContainText('Unassigned');

    const before = (await page.getByTestId('activity_strip').first().boundingBox())!.height;
    await page.getByRole('button', { name: 'Zoom in' }).click();
    await expect(page.getByTestId('activity_zoom')).toHaveText('400%');
    const after = (await page.getByTestId('activity_strip').first().boundingBox())!.height;
    expect(Math.round(after / before)).toBe(2);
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

    await openDay(page);
    const codeApp = page.getByTestId('activity_app').filter({ hasText: 'Code' });
    await expect(codeApp.locator('img').first()).toHaveAttribute('src', png);
    const firefox = page.getByTestId('activity_app').filter({ hasText: 'Firefox' });
    await firefox.getByTestId('activity_app_toggle').click();
    await expect(firefox.getByTestId('activity_item').locator('img')).toHaveAttribute('src', png);
    await firefox.getByTestId('activity_website_toggle').click();
    await expect(firefox.getByTestId('activity_page')).toContainText('/page');
    await expect(page.getByTestId('activity_block').first().locator('img')).toHaveAttribute(
        'src',
        png
    );
});
