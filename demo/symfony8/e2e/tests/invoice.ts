import { expect, type Page } from '@playwright/test';

/** One line of the draft editor (decimals as typed in the form; the rate in percent). */
export type DraftLine = { description: string; quantity: string; price: string; rate: string };

/**
 * Fills the kit-stored issuer on the settings page (admin). The values are demo data: B12345674 is a checksum-valid
 * sample CIF and the IBAN is the usual documentation example (mod-97 valid, no real account).
 */
export async function fillIssuer(page: Page): Promise<void> {
  await page.goto('/settings/invoicing');
  const form = page.getByTestId('invoice_issuer');
  const fields: Record<string, string> = {
    legal_name: 'Nowo Demo SL',
    trade_name: 'Nowo Demo',
    tax_id: 'B12345674',
    country: 'ES',
    address_line1: 'Calle Mayor 1',
    postal_code: '28013',
    city: 'Madrid',
    email: 'billing@demo.test',
    iban: 'ES9121000418450200051332',
    payment_terms_days: '30',
  };
  for (const [name, value] of Object.entries(fields)) {
    await form.locator(`[name="invoice_issuer[${name}]"]`).fill(value);
  }
  await form.locator('button[type="submit"]').click();
  await expect(page.getByTestId('invoice-settings')).toBeVisible();
}

/** Creates a draft for a Spanish business customer with the given lines (at most the 3 blank rows of the editor). */
export async function createDraft(page: Page, customer: string, lines: DraftLine[]): Promise<void> {
  await page.goto('/invoices/new');
  const form = page.getByTestId('invoice-new');
  await form.locator('[name="invoice_draft[customer_name]"]').fill(customer);
  await form.locator('[name="invoice_draft[customer_tax_id]"]').fill('A58818501');
  await form.locator('[name="invoice_draft[customer_country]"]').fill('ES');
  await form.locator('[name="invoice_draft[customer_address_line1]"]').fill('Gran Via 10');
  await form.locator('[name="invoice_draft[customer_postal_code]"]').fill('48001');
  await form.locator('[name="invoice_draft[customer_city]"]').fill('Bilbao');
  await form.locator('[name="invoice_draft[customer_email]"]').fill('ap@bilbao-foods.demo.test');
  for (const [n, line] of lines.entries()) {
    await form.locator(`[name="invoice_draft[lines][${n}][description]"]`).fill(line.description);
    await form.locator(`[name="invoice_draft[lines][${n}][quantity]"]`).fill(line.quantity);
    await form.locator(`[name="invoice_draft[lines][${n}][unit_price]"]`).fill(line.price);
    await form.locator(`[name="invoice_draft[lines][${n}][tax_rate]"]`).fill(line.rate);
  }
  await form.locator('button[type="submit"]').first().click();
  await expect(page.getByTestId('invoice-show')).toBeVisible();
}
