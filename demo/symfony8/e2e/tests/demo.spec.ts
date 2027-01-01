import { test, expect, type Page } from '@playwright/test';
import { expectNoHorizontalScroll, login, logout } from './helpers';
import { createDraft, fillIssuer } from './invoice';

/**
 * The main invoicing path end to end against the running demo (one serial flow): admin fills the issuer, creates a
 * draft with a line, previews it, issues it (number drawn at issue, PDF stored by ReportKit), downloads the PDF and
 * sends it (Symfony Mailer, null transport); ana only reads; anonymous visitors are sent to the login.
 */
test.describe.configure({ mode: 'serial' });

const customer = `Bilbao Foods ${Date.now()}`;
let invoiceUrl = '';

async function pdfStatus(page: Page, url: string): Promise<{ status: number; type: string; head: string }> {
  const response = await page.request.get(url);

  return {
    status: response.status(),
    type: response.headers()['content-type'] ?? '',
    head: (await response.body()).subarray(0, 5).toString('latin1'),
  };
}

test.describe('Invoice Kit demo', () => {
  test('the home page answers 200 for an anonymous visitor', async ({ page }) => {
    const response = await page.goto('/');
    expect(response?.status()).toBe(200);
    await expect(page.getByTestId('demo-people')).toContainText('Mia Billing');
  });

  test('anonymous visitors are sent to the login page', async ({ request }) => {
    for (const path of ['/invoices', '/settings/invoicing']) {
      const response = await request.get(path, { maxRedirects: 0 });
      expect(response.status()).toBe(302);
      expect(response.headers()['location']).toContain('/login');
    }
  });

  test('admin fills the issuer in the settings', async ({ page }) => {
    await login(page, 'admin');
    await fillIssuer(page);
    await expect(page.getByTestId('invoice-settings')).toContainText('Nowo Demo SL');
    await expect(page.getByTestId('invoice-settings')).toContainText('ready to issue');
    // The IBAN is sealed and never shown again: masked in the summary, empty in the form.
    await expect(page.getByTestId('invoice-settings')).toContainText('ES** **** **** **** **05 1332');
    await expect(page.locator('input[name="invoice_issuer[iban]"]')).toHaveValue('');
    await logout(page);
  });

  test('admin creates a draft with a line, issues it, downloads the PDF and sends it', async ({ page }) => {
    await login(page, 'admin');
    await createDraft(page, customer, [{ description: 'Consulting, November', quantity: '10', price: '85.00', rate: '21' }]);
    invoiceUrl = page.url();
    const show = page.getByTestId('invoice-show');
    await expect(show).toContainText('Draft');
    await expect(show).toContainText(customer);
    await expect(page.getByTestId('invoice-line')).toContainText('Consulting, November');
    await expect(show).toContainText('1028.50 EUR');

    // The DRAFT preview: the same template, never stored.
    const preview = await pdfStatus(page, `${new URL(invoiceUrl).pathname}/preview.pdf`);
    expect(preview).toEqual({ status: 200, type: 'application/pdf', head: '%PDF-' });

    // Issue: the number is drawn now, the PDF is rendered and stored with its SHA-256.
    await page.locator('a.nowo-ui-action--custom[href$="/issue"]').click();
    await expect(page.getByTestId('invoice-issue')).toBeVisible();
    await page.getByTestId('invoice-issue').locator('button[type="submit"]').first().click();
    await expect(page.getByTestId('demo-platform-flashes')).toContainText(/Invoice F\d{4}-\d{5} issued/);
    await expect(show).toContainText('Issued');
    await expect(show).toContainText('Stored');
    const number = (await page.getByTestId('demo-platform-flashes').textContent())?.match(/F\d{4}-\d{5}/)?.[0] ?? '';
    expect(number).not.toBe('');
    // An issued invoice is immutable: no edit, no delete.
    await expect(page.locator('a.nowo-ui-action--edit')).toHaveCount(0);

    // The stored PDF.
    const download = page.locator('a.nowo-ui-action--download');
    await expect(download).toBeVisible();
    const pdf = await page.request.get((await download.getAttribute('href')) ?? '');
    expect(pdf.status()).toBe(200);
    expect(pdf.headers()['content-type']).toBe('application/pdf');
    expect(pdf.headers()['content-disposition']).toContain(`${number}.pdf`);
    expect((await pdf.body()).subarray(0, 5).toString('latin1')).toBe('%PDF-');

    // Send through Symfony Mailer (null transport): the delivery is recorded on the invoice.
    await page.locator('a.nowo-ui-action--send').click();
    await expect(page.locator('input[name="invoice_send[recipients]"]')).toHaveValue('ap@bilbao-foods.demo.test');
    await page.getByTestId('invoice-send').locator('button[type="submit"]').first().click();
    await expect(page.getByTestId('demo-platform-flashes')).toContainText(`Invoice ${number} sent to 1 recipient`);
    await expect(page.getByTestId('invoice-deliveries')).toContainText('ap@bilbao-foods.demo.test');
    await expect(show).toContainText('Sent');

    // The list shows it.
    await page.getByTestId('demo-nav-invoices').click();
    await expect(page.getByTestId('invoice-list')).toContainText(number);
    await logout(page);
  });

  test('ana reads invoices but cannot draft, issue or open the settings', async ({ page }) => {
    await login(page, 'ana');
    await expect(page.getByTestId('demo-nav-new')).toHaveCount(0);
    await expect(page.getByTestId('demo-nav-settings')).toHaveCount(0);
    await page.goto(invoiceUrl);
    await expect(page.getByTestId('invoice-show')).toContainText(customer);
    await expect(page.locator('a.nowo-ui-action--download')).toBeVisible();
    await expect(page.locator('a.nowo-ui-action--send')).toHaveCount(0);
    await expect(page.getByTestId('invoice-notes')).toHaveCount(0);
    // A missing permission answers deny_status (404 by default): nothing says the page exists.
    for (const path of ['/invoices/new', '/settings/invoicing', `${new URL(invoiceUrl).pathname}/send`]) {
      expect((await page.request.get(path, { maxRedirects: 0 })).status()).toBe(404);
    }
    await logout(page);
  });

  test('the invoice page has no horizontal scroll at phone width', async ({ page }) => {
    await page.setViewportSize({ width: 390, height: 844 });
    await login(page, 'ana');
    await page.goto(invoiceUrl);
    await expect(page.getByTestId('invoice-lines')).toBeVisible();
    await expectNoHorizontalScroll(page);
    await page.goto('/invoices');
    await expectNoHorizontalScroll(page);
  });

  test('the list filters fold the secondary ones, keep their values and show an unreadable one', async ({ page }) => {
    await page.setViewportSize({ width: 320, height: 800 });
    await login(page, 'ana');
    await page.goto('/invoices');
    const more = page.locator('[data-nowo-ui-filters-more]');
    await expect(more).not.toHaveAttribute('open');
    await expect(page.locator('#delivery')).toBeHidden();
    await expectNoHorizontalScroll(page);

    // Keyboard only: open "More filters", tick a series, submit.
    await more.locator('summary').first().focus();
    await page.keyboard.press('Enter');
    await expect(page.locator('#delivery')).toBeVisible();
    await page.locator('input[name="series_key[]"]').first().focus();
    await page.keyboard.press('Space');
    await page.locator('#from').fill('2026-01-01');
    await page.locator('#q').focus();
    await page.keyboard.press('Enter');
    await expect(page).toHaveURL(/from=2026-01-01/);
    await expect(page).toHaveURL(/series_key/);
    await expect(more).toHaveAttribute('open');
    await expect(more.locator('[data-nowo-ui-filters-more-count]')).toBeVisible();
    await expect(page.getByTestId('invoice-list')).toContainText(customer);
    await expectNoHorizontalScroll(page);

    // An old link with a date that is not one: an answer with the error and no rows, not the whole list.
    const response = await page.goto('/invoices?from=nope');
    expect(response?.status()).toBe(200);
    await expect(page.getByTestId('invoice-list')).toContainText('Some filters are not valid');
    await expect(page.getByTestId('invoice-list')).not.toContainText(customer);
  });

  for (const locale of ['de-DE', 'es-ES']) {
    test(`the texts of Filter and Clear fit in their buttons (${locale})`, async ({ browser }) => {
      test.setTimeout(120_000);
      const context = await browser.newContext({ locale });
      const page = await context.newPage();
      await login(page, 'ana');
      for (const width of [320, 390, 600]) {
        for (const text of [100, 130, 200]) {
          for (const query of ['', '?per_page=7']) {
            await page.setViewportSize({ width, height: 800 });
            await page.goto(`/invoices${query}`);
            await page.addStyleTag({ content: `html { font-size: ${text}% !important; }` });
            const where = `${locale}, ${width} px, text at ${text} %, "${query}"`;
            const form = page.locator('form[data-nowo-ui-filters]');
            await expect(form.locator('button[type="submit"]'), where).toHaveText(locale === 'de-DE' ? /Filter/ : /Filtrar/);
            // The text is measured against its own button (the inside of its border and padding), not against the
            // viewport: at 320 px with the text at 200 % the demo page scrolls sideways (the app-shell column is about
            // 406 px wide), which is a UiKit follow-up of its own and not what this test checks.
            const cut = await form.evaluate((element) => {
              const actions = [...element.querySelectorAll('.nowo-ui-filter-bar__actions button, .nowo-ui-filter-bar__actions a')];

              return actions.map((action) => {
                const range = document.createRange();
                range.selectNodeContents(action);
                const words = range.getBoundingClientRect();
                const box = action.getBoundingClientRect();
                const style = getComputedStyle(action);
                const innerLeft = box.left + parseFloat(style.borderLeftWidth) + parseFloat(style.paddingLeft);
                const innerRight = box.right - parseFloat(style.borderRightWidth) - parseFloat(style.paddingRight);

                return {
                  text: action.textContent?.trim() ?? '',
                  out: Math.max(innerLeft - words.left, words.right - innerRight, box.top - words.top, words.bottom - box.bottom),
                };
              });
            });
            expect(cut.length, where).toBe(2);
            for (const action of cut) {
              expect(action.out, `${where}: "${action.text}" out of its button, in px`).toBeLessThanOrEqual(0.5);
            }
            if (text === 100) {
              await expectNoHorizontalScroll(page);
            }
          }
        }
      }
      await context.close();
    });
  }
});
