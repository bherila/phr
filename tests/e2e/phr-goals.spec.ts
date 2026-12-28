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

function day(ago: number): string {
  return new Date(Date.now() - ago * 86_400_000).toISOString().slice(0, 10)
}

test('A goal is set from the record, takes readings, is reached and finished', async ({ page }, testInfo) => {
  await signIn(page)
  const created = await post(page, '/api/phr/patients', { display_name: `Synthetic Goals ${testInfo.retry}` })
  const patientId = (created.patient as { id: number }).id
  await post(page, `/api/phr/patients/${patientId}/vitals`, { vital_name: 'Weight', value_numeric: 170, unit: 'lb', vital_date: day(12) })

  await page.goto(`/phr/patient/${patientId}/goals`)
  await page.getByRole('button', { name: 'Set a goal for Weight' }).click()
  const form = page.getByRole('dialog', { name: 'Add a goal' })
  await form.getByLabel('Target', { exact: true }).fill('168')
  await expect(form.getByText('2 to go')).toBeVisible()
  await form.getByRole('button', { name: 'Add goal' }).click()
  await expect(page).toHaveURL(/\/goals\/\d+$/)
  await expect(page.getByText('Get to 168 lb')).toBeVisible()
  await expect(page.getByText('Goal set at 170 lb')).toBeVisible()

  // A phone logs a reading from the list, sees what it means, and can take it back.
  await page.setViewportSize({ width: 390, height: 844 })
  await page.goto(`/phr/patient/${patientId}/goals`)
  await page.getByRole('button', { name: 'Add reading', exact: true }).click()
  const reading = page.getByRole('dialog', { name: 'Add reading' })
  await reading.getByLabel('Weight in lb').fill('169')
  await reading.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByText('1 lb to go to your goal, 168 lb or less.')).toBeVisible()
  await page.getByRole('button', { name: 'Undo' }).click()
  await expect(page.getByText('2 to go')).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0)

  await page.getByRole('button', { name: 'Add reading', exact: true }).click()
  await reading.getByLabel('Weight in lb').fill('167.5')
  await reading.getByRole('button', { name: 'Save' }).click()
  await expect(page.getByText('You reached your goal, 168 lb or less.')).toBeVisible()

  await page.getByRole('link', { name: 'Weight' }).click()
  await expect(page.getByRole('heading', { name: 'You reached it. What next?' })).toBeVisible()
  expect(await page.evaluate(() => document.documentElement.scrollWidth - window.innerWidth)).toBeLessThanOrEqual(0)
  await page.getByRole('button', { name: /^Finish this goal/ }).click()
  await expect(page.getByRole('button', { name: 'Reopen goal' })).toBeVisible()
  await page.goto(`/phr/patient/${patientId}/goals`)
  await expect(page.getByRole('region', { name: 'Finished goals' })).toContainText('Reached 167.5 lb')
})
