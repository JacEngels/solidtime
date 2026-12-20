import { expect, type Page } from '@playwright/test';
import { PLAYWRIGHT_BASE_URL } from '../playwright/config';
import { test } from '../playwright/fixtures';
import {
    createClientViaApi,
    createProjectViaApi,
    createTagViaApi,
    createTimeEntryWithTimestampsViaApi,
    type TestContext,
} from './utils/api';

test.describe.configure({ timeout: 45000 });

// Noon UTC stays on the same calendar day in every timezone between UTC-11 and UTC+11
const DAY = new Date().toISOString().slice(0, 10);
const at = (time: string) => `${DAY}T${time}:00Z`;

async function seedDashboardData(ctx: TestContext) {
    const client = await createClientViaApi(ctx, { name: 'Dashboard Client' });
    const project = await createProjectViaApi(ctx, {
        name: 'Dashboard Project',
        client_id: client.id,
        is_billable: true,
        billable_rate: 10000,
    });
    const budget = await ctx.request.put(
        `${PLAYWRIGHT_BASE_URL}/api/v1/organizations/${ctx.orgId}/projects/${project.id}`,
        {
            data: {
                name: project.name,
                color: project.color,
                is_billable: true,
                billable_rate: 10000,
                client_id: client.id,
                budget: 50000,
            },
        }
    );
    expect(budget.status()).toBe(200);
    const tag = await createTagViaApi(ctx, { name: 'Development' });

    // 2h billable with a tag, 1h non-billable: €200 billable, €300 actual value
    await createTimeEntryWithTimestampsViaApi(ctx, {
        start: at('10:00'),
        end: at('12:00'),
        projectId: project.id,
        tags: [tag.id],
        billable: true,
        description: 'Billable work',
    });
    await createTimeEntryWithTimestampsViaApi(ctx, {
        start: at('12:00'),
        end: at('13:00'),
        projectId: project.id,
        billable: false,
        description: 'Internal work',
    });

    return { client, project };
}

function stat(page: Page, title: string) {
    return page
        .getByTestId('dashboard_stat')
        .filter({ has: page.getByText(title, { exact: true }) });
}

test('week view shows hours, revenue and entries of the current week', async ({ page, ctx }) => {
    await seedDashboardData(ctx);
    await page.goto(PLAYWRIGHT_BASE_URL + '/dashboards');

    await expect(stat(page, 'Total hours')).toContainText('3');
    await expect(stat(page, 'Billable hours')).toContainText('2');
    await expect(stat(page, 'Extra revenue')).toContainText('200');

    await expect(page.getByText('Dashboard Client').first()).toBeVisible();
    await expect(page.getByTestId('dashboard_entry_row')).toHaveCount(2);

    const filters = page.getByTestId('dashboard_entry_filters');
    await filters.getByLabel('Billable').selectOption({ label: 'Billable' });
    await expect(page.getByTestId('dashboard_entry_row')).toHaveCount(1);
    await expect(page.getByTestId('dashboard_entry_row')).toContainText('Billable work');
});

test('project view compares the actual value with the budget', async ({ page, ctx }) => {
    const { project } = await seedDashboardData(ctx);
    await page.goto(PLAYWRIGHT_BASE_URL + `/dashboards?view=project&project=${project.id}`);

    await expect(stat(page, 'Hours made')).toContainText('3');
    await expect(stat(page, 'Budget')).toContainText('500');
    await expect(stat(page, 'Actual value')).toContainText('300');
    await expect(stat(page, 'Profit / loss')).toContainText('200');
});

test('month view drills down from client to project', async ({ page, ctx }) => {
    const { client, project } = await seedDashboardData(ctx);
    await page.goto(PLAYWRIGHT_BASE_URL + '/dashboards?view=month');

    await page.getByLabel('Client', { exact: true }).first().selectOption(client.id);
    await expect(stat(page, 'Hours Dashboard Client')).toContainText('3');
    await expect(stat(page, 'Actual value')).toContainText('300');

    await page.getByLabel('Project', { exact: true }).first().selectOption(project.id);
    await expect(page.getByText('Development').first()).toBeVisible();
    await expect(page.getByTestId('dashboard_entry_row')).toHaveCount(2);
});
