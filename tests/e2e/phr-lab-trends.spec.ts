import { expect, type Page, test } from '@playwright/test'

const ownerCredentials = {
  email: 'record-owner@example.test',
  password: 'owner-password',
}

async function signIn(page: Page): Promise<void> {
  await page.context().clearCookies()
  await page.goto('/phr')
  await page.getByLabel('Email').fill(ownerCredentials.email)
  await page.getByLabel('Password').fill(ownerCredentials.password)
  await page.getByRole('button', { name: 'Authorize' }).click()
  await expect(page).toHaveURL(/\/phr\/patients/)
}

async function post(page: Page, url: string, data: Record<string, unknown>): Promise<Record<string, unknown>> {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const response = await page.request.post(url, {
    data,
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token ?? '', 'X-Requested-With': 'XMLHttpRequest' },
  })
  expect(response.status()).toBe(201)
  return await response.json() as Record<string, unknown>
}

/** Synthetic results: the same tests from three labs that name and measure them differently. */
const LABS: [panel: string, analyte: string, value: string, unit: string, date: string, min: number | null, max: number | null][] = [
  ['Basic Metabolic Panel', 'Glucose', '92', 'mg/dL', '2021-03-02', 70, 99],
  ['Basic Metabolic Panel', 'Sodium', '139', 'mmol/L', '2021-03-02', 135, 145],
  ['CMP', 'GLUCOSE, SERUM', '5.4', 'mmol/L', '2023-05-11', 3.9, 5.5],
  ['CMP', 'Na', '141', 'mEq/L', '2023-05-11', 136, 145],
  ['CMP', 'ALT (SGPT)', '31', 'IU/L', '2023-05-11', 0, 44],
  ['Comprehensive Metabolic Panel', 'Glucose', '104', 'mg/dL', '2025-10-20', 65, 99],
  ['Comprehensive Metabolic Panel', 'Sodium', '138', 'mmol/L', '2025-10-20', 135, 146],
  ['Vitamins', 'Zink', '88', 'ug/dL', '2025-10-20', 60, 120],
]

test('One lab test from several labs is one trend, and a panel is a grid of dates', async ({ page }, testInfo) => {
  await signIn(page)
  const created = await post(page, '/api/phr/patients', { display_name: `Synthetic Lab Trends ${testInfo.retry}` })
  const patientId = (created.patient as { id: number }).id
  for (const [test_name, analyte, value, unit, date, range_min, range_max] of LABS) {
    await post(page, `/api/phr/patients/${patientId}/lab-results`, {
      test_name, analyte, value, value_numeric: Number(value), unit, range_min, range_max,
      result_datetime: `${date} 08:00:00`, abnormal_flag: analyte === 'Glucose' && value === '104' ? 'H' : null,
    })
  }

  await page.goto(`/phr/patient/${patientId}/labs`)
  // One row or card per test, whatever each lab called it, with the out-of-range one first.
  await expect(page.getByText('8 results · 4 tests, 1 out of range at the latest result')).toBeVisible()
  await expect(page.getByRole('region', { name: 'Out of range' })).toContainText('Above 99')
  await expect(page.getByRole('table', { name: 'In range' }).getByRole('row', { name: /Sodium/ })).toHaveCount(1)
  await page.getByRole('button', { name: 'BMP' }).click()
  await expect(page).toHaveURL(new RegExp(`/labs/panel/bmp$`))
  const grid = page.getByRole('region', { name: 'Basic metabolic panel by date' })
  await expect(grid.getByRole('columnheader')).toHaveCount(4)
  // The CMP's sodium is in the BMP; its ALT is not.
  await expect(grid.getByRole('row', { name: /Sodium/ })).toContainText('138141139')
  await expect(grid.getByRole('row', { name: /ALT/ })).toHaveCount(0)

  await grid.getByRole('button', { name: 'Glucose' }).click()
  await expect(page).toHaveURL(new RegExp(`/labs/trend/glucose$`))
  const readings = page.getByRole('table', { name: 'Glucose readings' })
  await expect(readings.getByRole('row')).toHaveCount(4)
  await expect(readings.getByRole('row').nth(2)).toContainText('97.28')
  await expect(readings.getByRole('row').nth(2)).toContainText('5.4 mmol/L')
  await expect(page.locator('.recharts-line-dots circle')).toHaveCount(3)

  await page.setViewportSize({ width: 390, height: 844 })
  for (const path of ['labs', 'labs/panel/cmp', 'labs/trend/glucose']) {
    await page.goto(`/phr/patient/${patientId}/${path}`)
    await expect(page.getByRole('main').getByText(/Glucose/).first()).toBeAttached()
    expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0)
  }
})

test('A person says which test an unrecognized one is, on all of its results', async ({ page }, testInfo) => {
  await signIn(page)
  const created = await post(page, '/api/phr/patients', { display_name: `Synthetic Lab Choice ${testInfo.retry}` })
  const patientId = (created.patient as { id: number }).id
  let labId = 0
  for (const [value, date] of [['139', '2024-03-02'], ['141', '2025-03-02']]) {
    const saved = await post(page, `/api/phr/patients/${patientId}/lab-results`, { analyte: 'Natrium', value, value_numeric: Number(value), unit: 'mmol/L', result_datetime: `${date} 08:00:00` })
    labId = (saved.lab_result as { id: number }).id
  }

  await page.goto(`/phr/patient/${patientId}/labs/trend/${labId}`)
  await page.getByLabel(/It is the same test as/).selectOption({ label: 'Sodium (mmol/L)' })
  await page.getByRole('button', { name: 'Apply to 2 results' }).click()
  await expect(page.getByRole('heading', { name: 'Sodium' })).toBeVisible()
  await expect(page.getByRole('table', { name: 'Sodium readings' }).getByRole('row')).toHaveCount(3)
})
