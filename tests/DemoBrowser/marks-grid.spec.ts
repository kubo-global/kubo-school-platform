import { test, expect, Page } from '@playwright/test';

// The marks grid of the scorebook, as the demo headmaster uses it. The demo is
// the hard case: its demo bar puts other forms on the page ahead of the grid.

const cells = 'input[data-r]';

/** Open the first class's grid in edit mode, for the period the app picks. */
async function openGrid(page: Page) {
  await page.goto('/demo/headmaster');
  await page.goto('/reporting/grades');
  const href = await page.locator('a[href*="/scorebook/class/"]').first().getAttribute('href');
  const id = href!.match(/scorebook\/class\/(\d+)/)![1];
  await page.goto(`/scorebook/class/${id}/term-grid?edit=1`);
  await expect(page.locator(cells).first()).toBeVisible();
}

/** Would the browser ask before leaving this page right now? */
function asksBeforeLeaving(page: Page) {
  return page.evaluate(() => {
    const e = new Event('beforeunload', { cancelable: true });
    window.dispatchEvent(e);
    return e.defaultPrevented;
  });
}

test.describe('Marks grid', () => {

  test('fill example marks fills every open cell within its maximum and saves', async ({ page }) => {
    await openGrid(page);
    await page.locator(cells).evaluateAll((els: HTMLInputElement[]) => els.forEach((el) => { el.value = ''; el.dataset.absent = ''; }));

    await page.getByRole('button', { name: /Fill example marks/ }).click();

    const state = await page.locator(cells).evaluateAll((els: HTMLInputElement[]) => {
      const open = els.filter((el) => !el.dataset.absent);
      return {
        open: open.length,
        filled: open.filter((el) => el.value !== '').length,
        aboveMax: open.filter((el) => Number(el.value) > Number(el.dataset.max)).length,
        distinct: new Set(open.map((el) => el.value)).size,
      };
    });
    expect(state.open).toBeGreaterThan(0);
    expect(state.filled).toBe(state.open);
    expect(state.aboveMax).toBe(0);
    expect(state.distinct).toBeGreaterThan(3);

    // The grid saves by itself; the marks are still there after a reload.
    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });
    await page.reload();
    const kept = await page.locator(cells).evaluateAll((els: HTMLInputElement[]) => els.filter((el) => el.value !== '').length);
    expect(kept).toBe(state.open);
  });

  test('asks before leaving only while a mark is not saved yet', async ({ page }) => {
    await openGrid(page);
    expect(await asksBeforeLeaving(page)).toBe(false);

    await page.locator(cells).first().fill('7');
    expect(await asksBeforeLeaving(page)).toBe(true);

    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });
    expect(await asksBeforeLeaving(page)).toBe(false);
  });

  test('a mark that fails to save keeps the warning on', async ({ page }) => {
    await openGrid(page);
    await page.route('**/term-grid', (route) => (route.request().method() === 'POST' ? route.fulfill({ status: 500 }) : route.continue()));

    await page.locator(cells).first().fill('7');
    await page.waitForResponse((res) => res.request().method() === 'POST' && res.status() === 500);

    await expect(page.getByText(/^Not saved yet/)).toBeVisible();
    await expect(page.getByText(/^Saved/)).toBeHidden();
    expect(await asksBeforeLeaving(page)).toBe(true);
  });

  test('an impossible mark is named at once, and only that mark is not saved', async ({ page }) => {
    await openGrid(page);
    const cell = page.locator(`${cells}[data-r="0"][data-c="0"]`);
    const below = page.locator(`${cells}[data-r="1"][data-c="0"]`);
    const max = Number(await cell.getAttribute('data-max'));
    expect(max).toBeLessThan(100);
    await cell.fill('5');
    await below.fill('6');
    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });

    const why = page.getByRole('alert');
    for (const [typed, reason] of [[String(max + 1), `The highest mark is ${max}`], ['12.5', 'Whole marks only'], ['310', `The highest mark is ${max}`]]) {
      await cell.fill(typed);
      await expect(why).toContainText(reason, { timeout: 1000 });
      await expect(cell).toHaveAttribute('aria-invalid', 'true');
      await expect(page.getByText('1 mark is not saved')).toBeVisible();
      await expect(page.getByText(/^Saved/)).toBeHidden();
      await expect(page.getByText('All marks are in')).toBeHidden();
    }

    // The mark below it is saved all the same, and leaving still asks.
    const saved = page.waitForResponse((res) => res.request().method() === 'POST' && res.ok());
    await below.fill('8');
    await saved;
    await expect(page.getByText('1 mark is not saved')).toBeVisible();
    expect(await asksBeforeLeaving(page)).toBe(true);

    // The words in the bar lead back to the mark.
    await page.getByText('1 mark is not saved').click();
    await expect(cell).toBeFocused();

    page.on('dialog', (dialog) => dialog.accept());
    await page.reload();
    await expect(cell).toHaveValue('5');
    await expect(below).toHaveValue('8');

    // Put right, everything is quiet again.
    await cell.fill('12.5');
    await cell.fill(String(max));
    await expect(cell).not.toHaveAttribute('aria-invalid', 'true');
    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });
    await expect(why).toBeHidden();
    await expect(page.getByText(/not saved/)).toBeHidden();
    expect(await asksBeforeLeaving(page)).toBe(false);
  });

  test('letters cannot be typed, and the a marks a pupil absent', async ({ page }) => {
    await openGrid(page);
    const cell = page.locator(cells).first();
    await cell.fill('7');
    await cell.press('End');
    await page.keyboard.type('e-x');
    await expect(cell).toHaveValue('7');

    const saved = page.waitForResponse((res) => res.request().method() === 'POST' && res.ok());
    await page.keyboard.type('a');
    await expect(cell).toHaveValue('absent');
    await saved;
    await page.reload();
    await expect(cell).toHaveValue('absent');

    // A mark typed over it takes the absence back.
    await cell.focus();
    await page.keyboard.type('9');
    await expect(cell).toHaveValue('9');
    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });
    await page.reload();
    await expect(cell).toHaveValue('9');
  });

  test('an emptied mark, and an absence taken back, are gone after a reload', async ({ page }) => {
    await openGrid(page);
    const cell = page.locator(`${cells}[data-r="0"][data-c="0"]`);
    const below = page.locator(`${cells}[data-r="1"][data-c="0"]`);
    const save = async (change: () => Promise<void>) => {
      const saved = page.waitForResponse((res) => res.request().method() === 'POST' && res.ok());
      await change();
      await saved;
      await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });
    };

    await save(async () => {
      await cell.fill('7');
      await below.focus();
      await page.getByRole('button', { name: 'Was absent', exact: true }).last().click();
    });
    await page.reload();
    await expect(cell).toHaveValue('7');
    await expect(below).toHaveValue('absent');

    await save(async () => {
      await cell.fill('');
      await below.focus();
      await page.getByRole('button', { name: 'Was not absent' }).click();
    });
    await page.reload();
    await expect(cell).toHaveValue('');
    await expect(below).toHaveValue('');
  });

  test('the last gaps are listed, and lead to the cell or fill it', async ({ page }) => {
    await openGrid(page);
    await page.getByRole('button', { name: /Fill example marks/ }).click();
    await expect(page.getByText('All marks are in')).toBeVisible();

    const [first, second] = [page.locator(`${cells}[data-r="2"][data-c="1"]`), page.locator(`${cells}[data-r="4"][data-c="0"]`)];
    await first.fill('');
    await second.fill('');
    await expect(page.getByText('2 marks are missing')).toBeVisible();

    await page.getByRole('button', { name: `Was absent: ${await first.getAttribute('aria-label')}` }).click();
    await expect(first).toHaveValue('absent');
    await expect(page.getByText('1 mark is missing')).toBeVisible();
    await page.locator('.markbook-gaps').getByRole('button', { name: (await second.getAttribute('aria-label'))!, exact: true }).click();
    await expect(second).toBeFocused();
  });

  test('the reason stands at the wrong mark, moves no rows, and Done stops there', async ({ page }) => {
    await openGrid(page);
    const cell = page.locator(`${cells}[data-r="2"][data-c="1"]`);
    const next = page.locator(`${cells}[data-r="3"][data-c="1"]`);
    const why = page.getByRole('alert');
    const before = await next.boundingBox();

    await cell.fill('310');
    await cell.press('Enter');
    await expect(next).toBeFocused();
    await expect(why).toBeVisible();
    expect(await next.boundingBox()).toEqual(before);
    const [box, tip] = [(await cell.boundingBox())!, (await why.boundingBox())!];
    expect(Math.abs(tip.y + tip.height - box.y)).toBeLessThan(6);
    expect(Math.abs(tip.x + tip.width / 2 - box.x - box.width / 2)).toBeLessThan(3);

    // It never covers the cell the teacher is in.
    await page.locator(`${cells}[data-r="1"][data-c="1"]`).focus();
    await expect(why).toBeHidden();
    await next.focus();
    await expect(why).toBeVisible();

    const here = page.url();
    await page.getByRole('button', { name: 'Done' }).click();
    await expect(cell).toBeFocused();
    expect(page.url()).toBe(here);

    await cell.fill('');
    await expect(why).toBeHidden();
    await page.getByRole('button', { name: 'Done' }).click();
    await page.waitForURL(/term-report/);
  });

  test('on a phone the subjects and the pupils stay in view', async ({ page }) => {
    await page.setViewportSize({ width: 360, height: 640 });
    await openGrid(page);
    const last = page.locator(cells).last();
    await last.focus();
    await last.scrollIntoViewIfNeeded();

    const seen = await last.evaluate((el: HTMLInputElement) => {
      const top = (x: number, y: number) => document.elementFromPoint(x, y);
      const cell = el.getBoundingClientRect(), row = el.closest('tr')!.querySelector('th')!.getBoundingClientRect();
      const title = el.closest('table')!.querySelectorAll('thead th')[el.closest('td')!.cellIndex].getBoundingClientRect();
      return {
        cell: top(cell.x + cell.width / 2, cell.y + cell.height / 2) === el,
        pupil: row.left >= 0 && row.right <= innerWidth,
        subject: title.top >= 0 && title.bottom < cell.top + 1,
        wide: document.documentElement.scrollWidth <= innerWidth,
      };
    });
    expect(seen).toEqual({ cell: true, pupil: true, subject: true, wide: true });
  });

  test('a mark is emptied once, not again with every later save', async ({ page }) => {
    // A colleague may fill the cell in the meantime.
    await openGrid(page);
    const cell = page.locator(`${cells}[data-r="0"][data-c="0"]`);
    const save = async (of: typeof cell, value: string) => {
      const sent = page.waitForResponse((res) => res.request().method() === 'POST' && res.ok());
      await of.fill(value);
      return (await sent).request().postData() ?? '';
    };

    await save(cell, '7');
    expect(await save(cell, '')).toContain('cleared[');
    await expect(page.getByText(/^Saved/)).toBeVisible();
    expect(await save(page.locator(`${cells}[data-r="1"][data-c="0"]`), '8')).not.toContain('cleared[');
  });

  test('Done takes an emptied mark away too, without waiting for the autosave', async ({ page }) => {
    await openGrid(page);
    const grid = page.url();
    const cell = page.locator(cells).first();
    await cell.fill('7');
    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });

    await cell.fill('');
    await page.getByRole('button', { name: 'Done' }).click();
    await page.waitForURL((url) => url.href !== grid);
    await page.goto(grid);
    await expect(page.locator(cells).first()).toHaveValue('');
  });

  test('a lost connection is shown, and the marks are saved when it is back', async ({ page, context }) => {
    await openGrid(page);
    const cell = page.locator(cells).first();
    await cell.fill('7');
    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 10_000 });

    await context.setOffline(true);
    await cell.fill('9');
    await expect(page.getByText(/^Not saved yet/)).toBeVisible({ timeout: 10_000 });
    await expect(page.getByText(/^Saved/)).toBeHidden();
    expect(await asksBeforeLeaving(page)).toBe(true);

    // Nobody types: it has to come back by itself.
    await context.setOffline(false);
    await expect(page.getByText(/^Saved/)).toBeVisible({ timeout: 15_000 });
    expect(await asksBeforeLeaving(page)).toBe(false);
    await page.reload();
    await expect(page.locator(cells).first()).toHaveValue('9');
  });

  test('arrow keys and Enter move between cells', async ({ page }) => {
    await openGrid(page);
    const at = () => page.evaluate(() => {
      const el = document.activeElement as HTMLElement;
      return `${el.dataset.r},${el.dataset.c}`;
    });

    await page.locator(`${cells}[data-r="0"][data-c="0"]`).focus();
    await page.keyboard.press('ArrowDown');
    expect(await at()).toBe('1,0');
    await page.keyboard.press('ArrowRight');
    expect(await at()).toBe('1,1');
    await page.keyboard.press('Enter');
    expect(await at()).toBe('2,1');
    await page.keyboard.press('ArrowUp');
    expect(await at()).toBe('1,1');
  });

});
