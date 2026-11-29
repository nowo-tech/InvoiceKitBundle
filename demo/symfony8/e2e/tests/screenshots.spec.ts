import { test, expect } from '@playwright/test';
import { mkdirSync } from 'node:fs';
import { resolve } from 'node:path';
import { login } from './helpers';
import { frameShot } from './frame';
import { createDraft, fillIssuer, type DraftLine } from './invoice';

/**
 * README screenshots (PNG, converted to WebP by scripts/to-webp.mjs). Self-contained: run on a fresh demo stack
 * (`make demo-screenshots` right after `make -C demo up-symfony8`), it fills the issuer, issues and sends two invoices,
 * leaves a third one as a draft, then captures the list and the page of the first invoice.
 */
const outDir = process.env.SCREENSHOT_DIR ? resolve(process.env.SCREENSHOT_DIR) : resolve(__dirname, '../../../../docs/images/demo');

const invoices: Array<{ customer: string; lines: DraftLine[]; issue: boolean }> = [
  {
    customer: 'Bilbao Foods SA',
    lines: [
      { description: 'Consulting, November', quantity: '10', price: '85.00', rate: '21' },
      { description: 'Workshop materials', quantity: '12', price: '14.50', rate: '10' },
      { description: 'Training manual (printed)', quantity: '3', price: '22.00', rate: '4' },
    ],
    issue: true,
  },
  { customer: 'Northwind Traders SL', lines: [{ description: 'Website maintenance, Q4', quantity: '1', price: '1450.00', rate: '21' }], issue: true },
  { customer: 'Contoso Logistics SA', lines: [{ description: 'Route planning audit', quantity: '2', price: '640.00', rate: '21' }], issue: false },
];

test.beforeAll(() => {
  mkdirSync(outDir, { recursive: true });
});

test.describe('Invoice Kit screenshots', () => {
  test.use({ viewport: { width: 1280, height: 900 } });

  test('invoice-list and invoice-issued', async ({ page }) => {
    await login(page, 'admin');
    await fillIssuer(page);
    let first = '';
    for (const invoice of invoices) {
      await createDraft(page, invoice.customer, invoice.lines);
      first ||= page.url();
      if (!invoice.issue) {
        continue;
      }
      await page.locator('a.nowo-ui-action--custom[href$="/issue"]').click();
      await page.getByTestId('invoice-issue').locator('button[type="submit"]').first().click();
      await expect(page.getByTestId('invoice-show')).toContainText('Stored');
      await page.locator('a.nowo-ui-action--send').click();
      await page.getByTestId('invoice-send').locator('button[type="submit"]').first().click();
      await expect(page.getByTestId('invoice-deliveries')).toContainText('@');
    }

    await page.goto('/invoices');
    await expect(page.getByTestId('invoice-list')).toContainText('Contoso Logistics SA');
    await frameShot(page, resolve(outDir, 'invoice-list.png'));

    await page.setViewportSize({ width: 1280, height: 900 });
    await page.goto(first);
    await expect(page.getByTestId('invoice-groups')).toBeVisible();
    await frameShot(page, resolve(outDir, 'invoice-issued.png'));
  });
});
