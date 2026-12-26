import { expect } from '@playwright/test';
import type { Page } from '@playwright/test';

/**
 * Stopping a timer without a project or description opens a modal that asks for them.
 */
export async function completeStopTimerModal(page: Page, description = 'Stopped work') {
    const modal = page.getByRole('dialog').filter({ hasText: 'Complete your time entry' });
    await expect(modal).toBeVisible();
    const descriptionInput = modal.getByLabel('Description');
    if ((await descriptionInput.inputValue()) === '') {
        await descriptionInput.fill(description);
    }
    const projectButton = modal.getByRole('button', { name: 'Select a project' });
    if (await projectButton.isVisible()) {
        await projectButton.click();
        await page.getByText('Create new Project').click();
        await page
            .getByLabel('Project name')
            .fill('Stop Project ' + Math.floor(Math.random() * 100000));
        await page.getByRole('button', { name: 'Create Project' }).click();
    }
    await modal.getByRole('button', { name: 'Stop timer' }).click();
    await expect(modal).not.toBeVisible();
}

/**
 * Clicks the start/stop button and enters the project and description if they are needed to stop.
 */
export async function startOrStopTimerWithButton(page: Page) {
    const button = page
        .getByTestId('dashboard_timer')
        .getByTestId('timer_button')
        .and(page.locator(':visible'));
    const isRunningWork = /bg-red-400/.test((await button.getAttribute('class')) ?? '');
    await button.click();
    if (!isRunningWork) {
        return;
    }
    const modal = page.getByTestId('stop_timer_modal');
    const stoppedButton = page.locator(
        '[data-testid="dashboard_timer"] [data-testid="timer_button"].bg-accent-300\\/70:visible'
    );
    await expect(modal.or(stoppedButton)).toBeVisible();
    if (await modal.isVisible()) {
        await completeStopTimerModal(page);
    }
}

export async function assertThatTimerHasStarted(page: Page) {
    await expect(
        page
            .getByTestId('dashboard_timer')
            .getByTestId('timer_button')
            .and(page.locator(':visible'))
    ).toHaveClass(/bg-red-400\/80/);
}

export function newTimeEntryResponse(
    page: Page,
    {
        description = '',
        status = 201,
        tags = [],
        type,
    }: {
        description?: string;
        status?: number;
        tags?: string[];
        type?: 'work' | 'break';
    } = {}
) {
    return page.waitForResponse(async (response) => {
        return (
            response.url().includes('/time-entries') &&
            response.status() === status &&
            (await response.headerValue('Content-Type')) === 'application/json' &&
            (await response.json()).data.id !== null &&
            (await response.json()).data.start !== null &&
            (await response.json()).data.end === null &&
            (await response.json()).data.description === description &&
            (await response.json()).data.task_id === null &&
            (await response.json()).data.user_id !== null &&
            (type === undefined || (await response.json()).data.type === type) &&
            JSON.stringify((await response.json()).data.tags) === JSON.stringify(tags)
        );
    });
}

export async function assertThatTimerIsStopped(page: Page) {
    await expect(
        page
            .getByTestId('dashboard_timer')
            .getByTestId('timer_button')
            .and(page.locator(':visible'))
    ).toHaveClass(/bg-accent-300\/70/);
}

export async function stoppedTimeEntryResponse(
    page: Page,
    {
        description,
        tags = [],
        type,
    }: {
        description?: string;
        tags?: string[];
        type?: 'work' | 'break';
    } = {}
) {
    return page.waitForResponse(async (response) => {
        return (
            response.status() === 200 &&
            response.url().includes('/time-entries/') &&
            (await response.headerValue('Content-Type')) === 'application/json' &&
            (await response.json()).data.id !== null &&
            (await response.json()).data.start !== null &&
            (await response.json()).data.end !== null &&
            (description === undefined ||
                (await response.json()).data.description === description) &&
            (await response.json()).data.task_id === null &&
            (await response.json()).data.duration !== null &&
            (await response.json()).data.user_id !== null &&
            (type === undefined || (await response.json()).data.type === type) &&
            JSON.stringify((await response.json()).data.tags) === JSON.stringify(tags)
        );
    });
}
