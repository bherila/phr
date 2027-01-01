import { execFileSync } from 'node:child_process'
import { mkdtempSync } from 'node:fs'
import { tmpdir } from 'node:os'
import path from 'node:path'

import { expect, type Page, test } from '@playwright/test'

const ownerCredentials = {
  email: 'record-owner@example.test',
  password: 'owner-password',
}
const outsiderCredentials = {
  email: 'unrelated-user@example.test',
  password: 'outsider-password',
}
// Playwright reruns a whole serial group on retry, but global setup — and the
// synthetic database it recreates — runs once per invocation. Namespacing the
// patient by attempt keeps a retry from tripping over rows the failed attempt
// already wrote.
function patientNameForAttempt(retry: number): string {
  return `Synthetic Playwright Patient ${retry}`
}

async function signIn(page: Page, credentials: typeof ownerCredentials): Promise<void> {
  await page.context().clearCookies()
  await page.goto('/phr')
  // The identity provider is the only sign-in method, so being sent to sign in
  // forwards straight to it.
  await expect(page.getByRole('heading', { name: 'Synthetic identity provider' })).toBeVisible()
  await page.getByLabel('Email').fill(credentials.email)
  await page.getByLabel('Password').fill(credentials.password)
  await page.getByRole('button', { name: 'Authorize' }).click()
  await expect(page).toHaveURL(/\/phr\/patients/)
}

async function ownerPatientId(page: Page, patientName: string): Promise<number> {
  const response = await page.request.get('/api/phr/patients')
  expect(response.ok()).toBeTruthy()
  const payload = await response.json() as { patients: Array<{ id: number, display_name: string | null }> }
  const patient = payload.patients.find((candidate) => candidate.display_name === patientName)
  expect(patient).toBeDefined()
  return patient!.id
}

/**
 * Adds a condition with the page's own form, waits for the create request to
 * answer, and returns the new record's ID.
 */
async function addConditionThroughUi(page: Page, patientId: number, name: string): Promise<number> {
  const created = page.waitForResponse((response) => response.request().method() === 'POST'
    && new URL(response.url()).pathname === `/api/phr/patients/${patientId}/conditions`)
  await page.getByRole('button', { name: 'Add condition' }).click()
  const dialog = page.getByRole('dialog', { name: 'Add condition' })
  await dialog.getByLabel('Name *').fill(name)
  await dialog.getByRole('button', { name: 'Add condition', exact: true }).click()
  const response = await created
  // A new condition opens in the detail panel once the dialog closes.
  await expect(dialog).toBeHidden()
  expect(response.status()).toBe(201)
  const payload = await response.json() as { condition: { id: number } }
  return payload.condition.id
}

/** POST JSON through the signed-in session with the page's CSRF token, and return the created record. */
async function createThroughApi<T>(page: Page, url: string, data: Record<string, unknown>): Promise<T> {
  const token = await page.locator('meta[name="csrf-token"]').getAttribute('content')
  const response = await page.request.post(url, {
    data,
    headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token ?? '', 'X-Requested-With': 'XMLHttpRequest' },
  })
  expect(response.status()).toBe(201)
  return await response.json() as T
}

/** The synthetic C-CDA document the PHPUnit suites use, as a file on disk. */
function syntheticCcda(): string {
  const xmlPath = path.join(mkdtempSync(path.join(tmpdir(), 'phr-e2e-ccda-')), 'synthetic-visit-summary.xml')
  execFileSync('php', ['-r', 'require "vendor/autoload.php"; file_put_contents($argv[1], \\Tests\\Support\\PhrCcdaSyntheticDocument::xml());', xmlPath], { stdio: 'inherit' })
  return xmlPath
}

/** The synthetic clinical EHI package the PHPUnit suites use, as a ZIP on disk. */
function syntheticEhiZip(): string {
  const zipPath = path.join(mkdtempSync(path.join(tmpdir(), 'phr-e2e-ehi-')), 'synthetic-ehi-export.zip')
  execFileSync('php', ['-r', 'require "vendor/autoload.php"; \\Tests\\Support\\EhiClinicalPackage::standard()->build()->writeZip($argv[1]);', zipPath], { stdio: 'inherit' })
  return zipPath
}

interface ConnectedApp {
  client_id: string
  name: string
  resources: Array<{ resource: string, scopes: string[], granted_at: string }>
}

async function connectedApps(page: Page): Promise<ConnectedApp[]> {
  const response = await page.request.get('/api/user/connected-apps')
  expect(response.status()).toBe(200)
  const payload = await response.json() as { data: ConnectedApp[] }
  return payload.data
}

function recordPatientListRequests(page: Page): string[] {
  const requests: string[] = []
  page.on('request', (request) => {
    if (request.method() === 'GET' && new URL(request.url()).pathname === '/api/phr/patients') {
      requests.push(request.url())
    }
  })
  return requests
}

test.describe.serial('PHR browser journeys', () => {
  test('requires authentication for PHR and OHIF routes, then completes OAuth PKCE login', async ({ page }) => {
    // A bare visit keeps the sign-in page.
    await page.goto('/login')
    await expect(page.getByRole('link', { name: 'Sign in' })).toBeVisible()

    await page.goto('/phr')
    await expect(page.getByRole('heading', { name: 'Synthetic identity provider' })).toBeVisible()

    await page.context().clearCookies()
    await page.goto('/ohif/viewer/dicomjson')
    await expect(page.getByRole('heading', { name: 'Synthetic identity provider' })).toBeVisible()

    await signIn(page, ownerCredentials)
    await expect(page.getByRole('heading', { name: 'Patients' })).toBeVisible()
  })

  test('lets the owner create and open a patient profile through the UI', async ({ page }, testInfo) => {
    const patientName = patientNameForAttempt(testInfo.retry)
    await signIn(page, ownerCredentials)
    await page.getByRole('button', { name: 'Add patient' }).first().click()
    const dialog = page.getByRole('dialog', { name: 'Add patient' })
    await dialog.getByLabel('Name *').fill(patientName)
    await dialog.getByLabel('Relationship', { exact: true }).fill('self')
    await dialog.getByRole('button', { name: 'Add and open record' }).click()
    // Adding a patient opens their record on Summary, with the record sections in the sidebar.
    const sidebar = page.getByRole('complementary', { name: 'Patient record' })
    await expect(sidebar.getByRole('link', { name: 'Summary', exact: true })).toHaveAttribute('aria-current', 'page')
    await expect(page.getByRole('heading', { name: patientName })).toBeVisible()
  })

  test('moves through the Conditions table from the keyboard and returns focus from the panel', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, patientNameForAttempt(testInfo.retry))
    await page.goto(`/phr/patient/${patientId}/conditions`)
    const table = page.getByRole('table', { name: 'Active Problems' })
    for (const name of ['Synthetic keyboard condition A', 'Synthetic keyboard condition B']) {
      await addConditionThroughUi(page, patientId, name)
      await expect(table.getByText(name, { exact: true })).toBeVisible()
    }

    const rows = table.locator('tbody tr[data-record-row]')
    await rows.first().focus()
    await page.keyboard.press('ArrowDown')
    const second = rows.nth(1)
    await expect(second).toBeFocused()
    await expect(second).toHaveAttribute('aria-selected', 'true')
    const recordId = await second.getAttribute('data-record-row')

    await page.keyboard.press('Enter')
    await expect(page).toHaveURL(new RegExp(`/phr/patient/${patientId}/conditions/${recordId}$`))
    await expect(page.getByRole('complementary', { name: 'Condition detail' })).toBeVisible()
    await expect(second).toBeFocused()

    await page.keyboard.press('Escape')
    await expect(page).toHaveURL(new RegExp(`/phr/patient/${patientId}/conditions$`))
    await expect(page.getByRole('complementary', { name: 'Condition detail' })).toHaveCount(0)
    await expect(second).toBeFocused()
  })

  test('fills the viewport without a footer gap and follows the sidebar width rule', async ({ page }) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, 'Synthetic Chart Patient')
    await page.goto(`/phr/patient/${patientId}/conditions`)
    await expect(page.getByRole('table', { name: 'Active Problems' })).toBeVisible()
    await expect(page.locator('footer')).toHaveCount(0)
    const scrolls = await page.evaluate(() => document.documentElement.scrollHeight > window.innerHeight)
    expect(scrolls).toBe(false)

    const sidebar = page.getByRole('complementary', { name: 'Patient record' })
    const openRow = page.getByRole('table', { name: 'Active Problems' }).locator('tbody tr[data-record-row]').first()
    for (const [width, expected] of [[1440, 64], [2000, 248]] as const) {
      await page.setViewportSize({ width, height: 900 })
      await openRow.click()
      await expect(page.getByRole('complementary', { name: 'Condition detail' })).toBeVisible()
      expect(Math.round((await sidebar.boundingBox())?.width ?? 0)).toBe(expected)
      await page.keyboard.press('Escape')
    }
  })

  test('loads the Conditions table without shifting the layout', async ({ page }) => {
    await page.setViewportSize({ width: 1440, height: 900 })
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, 'Synthetic Chart Patient')
    await page.addInitScript(() => {
      const scope = window as unknown as { layoutShift: number }
      scope.layoutShift = 0
      new PerformanceObserver((list) => {
        for (const entry of list.getEntries() as unknown as { value: number, hadRecentInput: boolean }[]) {
          if (!entry.hadRecentInput) scope.layoutShift += entry.value
        }
      }).observe({ type: 'layout-shift', buffered: true })
    })
    // The page normally arrives with its records preloaded; first check that path, with no
    // request to wait for, then the network path with its skeleton.
    await page.goto(`/phr/patient/${patientId}/conditions`)
    const table = page.getByRole('table', { name: 'Active Problems' })
    await expect(table.getByText('Essential (primary) hypertension')).toBeVisible()
    await page.waitForTimeout(500)
    expect(await page.evaluate(() => (window as unknown as { layoutShift: number }).layoutShift)).toBeLessThan(0.02)

    // Without the preload, hold the records back so the skeleton is on screen first.
    await page.route(`**/phr/patient/${patientId}/conditions`, async (route) => {
      const response = await route.fetch()
      const body = (await response.text()).replace(/<script type="application\/json" id="phr-preload">[\s\S]*?<\/script>/, '')
      await route.fulfill({ response, body })
    })
    let release: () => void = () => undefined
    const held = new Promise<void>((resolve) => { release = resolve })
    await page.route(`**/api/phr/patients/${patientId}/conditions`, async (route) => {
      await held
      await route.continue()
    })

    await page.goto(`/phr/patient/${patientId}/conditions`)
    await expect(table.locator('tr[data-skeleton-row]').first()).toBeVisible()
    release()
    await expect(table.getByText('Essential (primary) hypertension')).toBeVisible()
    await page.waitForTimeout(500)

    const shift = await page.evaluate(() => (window as unknown as { layoutShift: number }).layoutShift)
    expect(shift).toBeLessThan(0.02)
  })

  test('adds a condition from the Conditions page and lists it with no error', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, 'Synthetic Chart Patient')
    await page.goto(`/phr/patient/${patientId}/conditions`)
    const table = page.getByRole('table', { name: 'Active Problems' })
    await expect(table.getByText('Essential (primary) hypertension')).toBeVisible()
    const name = `Synthetic condition added in the browser ${testInfo.retry}`

    const conditionId = await addConditionThroughUi(page, patientId, name)
    try {
      // Issue 253: the create succeeded but its response was rejected, so the
      // page showed an error and left the new condition out of the list.
      await expect(table.getByText(name, { exact: true })).toBeVisible()
      await expect(page.getByRole('alert')).toHaveCount(0)
      await expect(page.getByLabel('Name *')).toHaveCount(0)
      await page.reload()
      await expect(table.getByText(name, { exact: true })).toBeVisible()
    } finally {
      // The chart fixture is shared with the layout journeys, which a retry
      // runs again: leave it as seeded.
      const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
      const deleted = await page.request.delete(`/api/phr/patients/${patientId}/conditions/${conditionId}`, {
        headers: { Accept: 'application/json', 'X-Requested-With': 'XMLHttpRequest', 'X-CSRF-TOKEN': csrf ?? '' },
      })
      expect(deleted.status()).toBe(204)
    }
  })

  test('uploads and views a synthetic document', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, patientNameForAttempt(testInfo.retry))
    // A bookmark from the old column shell still lands on the page it named.
    await page.goto(`/phr/patient/${patientId}#/documents`)
    await expect(page).toHaveURL(new RegExp(`/phr/patient/${patientId}/documents$`))
    await expect(page.getByRole('heading', { name: 'Documents' })).toBeVisible()

    await page.getByRole('button', { name: 'Add document' }).click()
    const uploadForm = page.getByRole('dialog', { name: 'Add document' })
    await uploadForm.locator('input[type="file"]').setInputFiles({
      name: 'synthetic-note.txt',
      mimeType: 'text/plain',
      buffer: Buffer.from('Synthetic E2E document content. No personal data.'),
    })
    await uploadForm.getByLabel('Title').fill('Synthetic Visit Note')
    await uploadForm.getByRole('button', { name: 'Upload' }).click()

    const documentCard = page.getByRole('button', { name: /Synthetic Visit Note/ })
    await expect(documentCard).toBeVisible()
    await documentCard.click()
    // The viewer opens full-width as its own page under the sidebar.
    await expect(page).toHaveURL(new RegExp(`/phr/patient/${patientId}/documents/\\d+$`))
    await expect(page.getByRole('heading', { name: 'Synthetic Visit Note' }).last()).toBeVisible()
    await expect(page.getByRole('link', { name: 'Download' })).toBeVisible()
    await expect(page.getByTitle('Document viewer').last()).toBeVisible()
    await page.goBack()
    await expect(page).toHaveURL(new RegExp(`/phr/patient/${patientId}/documents$`))
    await expect(documentCard).toBeVisible()
  })

  test('generates an export synchronously and exposes a working download', async ({ page }, testInfo) => {
    const patientName = patientNameForAttempt(testInfo.retry)
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, patientName)
    await page.goto(`/phr/patient/${patientId}`)
    await expect(page.getByRole('heading', { name: patientName })).toBeVisible()

    await page.getByRole('button', { name: 'Export' }).click()
    await page.getByRole('dialog').getByRole('button', { name: 'Generate' }).click()
    const downloadLink = page.getByRole('link', { name: 'Download' })
    await expect(downloadLink).toBeVisible()

    const downloadPromise = page.waitForEvent('download')
    await downloadLink.click()
    const download = await downloadPromise
    expect(download.suggestedFilename()).toMatch(/^patient-\d+-\d{8}\.zip$/)
  })

  test('denies an unrelated user access to patient and DICOM resources', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, patientNameForAttempt(testInfo.retry))

    const ownerDicom = await page.request.get(`/api/phr/patients/${patientId}/dicom/studies`)
    expect(ownerDicom.status()).toBe(200)

    await signIn(page, outsiderCredentials)
    const patientPage = await page.goto(`/phr/patient/${patientId}`)
    expect(patientPage?.status()).toBe(404)

    const patientApi = await page.request.get(`/api/phr/patients/${patientId}`)
    expect(patientApi.status()).toBe(404)
    const dicomApi = await page.request.get(`/api/phr/patients/${patientId}/dicom/studies`)
    expect(dicomApi.status()).toBe(404)

    const ohif = await page.goto('/ohif/viewer/dicomjson')
    expect(ohif?.status()).toBe(404)
    await expect(page).not.toHaveURL(/\/login$/)
  })

  test('shares bootstrapped patients across navigation, creation and renaming without redundant list requests', async ({ page }, testInfo) => {
    test.setTimeout(60_000)
    const patientName = `Synthetic Shared List Patient ${testInfo.retry}`
    const renamed = `${patientName} Renamed`
    const patientRequests = recordPatientListRequests(page)
    await page.addInitScript(() => {
      const placeholders: string[] = []
      Object.defineProperty(window, '__patientListPlaceholders', { value: placeholders })
      new MutationObserver(() => {
        for (const heading of document.querySelectorAll('h1')) {
          if (heading.textContent !== 'Patients') continue
          const patientsPage = heading.parentElement?.parentElement?.parentElement
          const text = patientsPage?.innerText ?? ''
          if (/No patient profiles yet|Loading…/.test(text)) placeholders.push(text)
        }
      }).observe(document, { childList: true, subtree: true, characterData: true })
    })

    await signIn(page, ownerCredentials)
    await expect(page.getByRole('link', { name: /Synthetic Bootstrap Patient/ })).toBeVisible()
    expect(patientRequests).toHaveLength(0)
    await page.getByRole('link', { name: /Synthetic Bootstrap Patient/ }).click()
    await expect(page.getByRole('button', { name: 'Switch patient: Synthetic Bootstrap Patient' })).toBeVisible()

    await page.getByRole('link', { name: 'Patients', exact: true }).click()
    await page.getByRole('button', { name: 'Add patient' }).first().click()
    const addDialog = page.getByRole('dialog', { name: 'Add patient' })
    await addDialog.getByLabel('Name *').fill(patientName)
    await addDialog.getByLabel('Relationship', { exact: true }).fill('self')
    await addDialog.getByRole('button', { name: 'Add and open record' }).click()
    await expect(page.getByRole('button', { name: `Switch patient: ${patientName}` })).toBeVisible()
    const patientId = new URL(page.url()).pathname.match(/\/phr\/patient\/(\d+)/)?.[1]
    expect(patientId).toBeDefined()

    await page.getByRole('link', { name: 'Patients', exact: true }).click()
    await page.getByRole('button', { name: `More actions for ${patientName}` }).click()
    await page.getByRole('menuitem', { name: 'Edit profile' }).click()
    const editDialog = page.getByRole('dialog', { name: 'Edit profile' })
    await editDialog.getByLabel('Name *').fill(renamed)
    await editDialog.getByRole('button', { name: 'Save', exact: true }).click()
    await expect(editDialog).toBeHidden()
    await expect(page.getByRole('link', { name: new RegExp(renamed) })).toBeVisible()
    await expect(page.getByText(patientName, { exact: true })).toHaveCount(0)
    await page.getByRole('link', { name: new RegExp(renamed) }).click()
    await expect(page.getByRole('button', { name: `Switch patient: ${renamed}` })).toBeVisible()
    await expect(page).toHaveURL(new RegExp(`/phr/patient/${patientId}$`))

    await page.getByRole('link', { name: 'Imports', exact: true }).click()
    const importPatient = page.getByRole('combobox', { name: 'Import into', exact: true })
    await expect(importPatient.getByRole('option', { name: renamed, exact: true })).toHaveAttribute('value', patientId!)
    await expect(importPatient.getByRole('option', { name: patientName, exact: true })).toHaveCount(0)
    await importPatient.selectOption(patientId!)
    await expect(importPatient).toHaveValue(patientId!)
    expect(patientRequests).toHaveLength(0)
    const placeholders = await page.evaluate(() => (
      window as unknown as { __patientListPlaceholders: string[] }
    ).__patientListPlaceholders)
    expect(placeholders).toEqual([])
  })

  test('shares one patient-list fallback request when shell bootstrap data is absent', async ({ page }) => {
    test.setTimeout(60_000)
    await signIn(page, ownerCredentials)
    const patientRequests = recordPatientListRequests(page)
    await page.route((url) => url.pathname === '/phr/patients', async (route) => {
      if (route.request().resourceType() !== 'document') {
        await route.continue()
        return
      }
      const response = await route.fetch()
      const html = await response.text()
      const script = /(<script\b[^>]*\bid="app-initial-data"[^>]*>)([\s\S]*?)(<\/script>)/
      const body = html.replace(script, (_match, opening: string, json: string, closing: string) => {
        const initial = JSON.parse(json) as { phr?: { patient_list?: unknown } }
        expect(initial.phr).toHaveProperty('patient_list')
        delete initial.phr?.patient_list
        return `${opening}${JSON.stringify(initial)}${closing}`
      })
      expect(body).not.toBe(html)
      await route.fulfill({ response, body })
    })

    await page.goto('/phr/patients')
    await expect(page.getByRole('link', { name: /Synthetic Bootstrap Patient/ })).toBeVisible()
    expect(patientRequests).toHaveLength(1)
    await page.getByRole('link', { name: 'Data Hub', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'PHR Data Hub', exact: true })).toBeVisible()
    await page.getByRole('link', { name: 'Imports', exact: true }).click()
    await expect(page.getByRole('combobox', { name: 'Import into', exact: true }).getByRole('option', { name: 'Synthetic Bootstrap Patient', exact: true })).toBeAttached()
    expect(patientRequests).toHaveLength(1)
  })

  test('reviews and withdraws only the signed-in person’s consent for a connected app', async ({ page }, testInfo) => {
    // This journey signs in as both people and checks multiple persisted API
    // transitions, so allow more time than a single-page interaction.
    test.setTimeout(60_000)
    const appName = `Synthetic Connected App ${testInfo.retry}`
    await signIn(page, ownerCredentials)
    await page.goto('/phr/config')
    await page.getByRole('tab', { name: 'Connected apps', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Connected apps', exact: true })).toBeVisible()

    const target = page.getByRole('article').filter({ has: page.getByRole('heading', { name: appName, exact: true }) })
    await expect(target).toBeVisible()
    await expect(target.getByText('http://127.0.0.1:4173/api/v1', { exact: true })).toBeVisible()
    await expect(target.getByText('http://127.0.0.1:4173/api/v1/mcp', { exact: true })).toBeVisible()
    await expect(target.getByText('identity:read', { exact: true })).toBeVisible()
    await expect(target.getByText('mcp:use', { exact: true })).toBeVisible()
    await expect(page.getByRole('heading', { name: 'Synthetic Other Connected App', exact: true })).toBeVisible()
    for (const hiddenName of ['Synthetic Outsider Only App', 'Synthetic Previously Revoked App', 'Synthetic Token Only App']) {
      await expect(page.getByRole('heading', { name: hiddenName, exact: true })).toHaveCount(0)
    }

    const appsBefore = await connectedApps(page)
    const selected = appsBefore.find((app) => app.name === appName)
    expect(selected).toBeDefined()
    expect(selected!.resources).toEqual(expect.arrayContaining([
      expect.objectContaining({ resource: 'http://127.0.0.1:4173/api/v1', scopes: ['identity:read'] }),
      expect.objectContaining({ resource: 'http://127.0.0.1:4173/api/v1/mcp', scopes: ['mcp:use'] }),
    ]))

    // Cookies alone must not authorize the mutation: this request deliberately
    // omits the CSRF header that the real browser UI sends.
    const withoutCsrf = await page.request.delete(`/api/user/connected-apps/${selected!.client_id}`)
    expect(withoutCsrf.status()).toBe(419)
    expect((await connectedApps(page)).some((app) => app.client_id === selected!.client_id)).toBeTruthy()

    await target.getByRole('button', { name: 'Revoke access', exact: true }).click()
    const dialog = page.getByRole('alertdialog', { name: `Revoke access for ${appName}?` })
    await expect(dialog).toBeVisible()
    await dialog.getByRole('button', { name: 'Cancel', exact: true }).click()
    await expect(dialog).toHaveCount(0)
    await expect(target).toBeVisible()
    expect((await connectedApps(page)).some((app) => app.client_id === selected!.client_id)).toBeTruthy()

    await target.getByRole('button', { name: 'Revoke access', exact: true }).click()
    await dialog.getByRole('button', { name: 'Revoke access', exact: true }).click()
    await expect(target).toHaveCount(0)
    await page.reload()
    await page.getByRole('tab', { name: 'Connected apps', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'Connected apps', exact: true })).toBeVisible()
    await expect(page.getByRole('heading', { name: appName, exact: true })).toHaveCount(0)
    const appsAfter = await connectedApps(page)
    expect(appsAfter).toEqual(appsBefore.filter((app) => app.client_id !== selected!.client_id))

    await signIn(page, outsiderCredentials)
    const outsiderApps = await connectedApps(page)
    expect(outsiderApps).toEqual(expect.arrayContaining([
      expect.objectContaining({ client_id: selected!.client_id, name: appName }),
      expect.objectContaining({ name: 'Synthetic Outsider Only App' }),
    ]))
    expect(outsiderApps.some((app) => app.name === 'Synthetic Other Connected App')).toBeFalsy()
  })

  test('imports an EHI export from the Imports page, reviews a proposal, and flags the rest on the record page', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientName = patientNameForAttempt(testInfo.retry)
    const patientId = await ownerPatientId(page, patientName)
    await page.goto(`/phr/imports?patient_id=${patientId}`)
    await expect(page.getByLabel('Import into')).toHaveValue(String(patientId))

    await page.getByLabel('File to import').setInputFiles(syntheticEhiZip())
    await expect(page.getByRole('heading', { name: 'MyChart or Epic EHI export' })).toBeVisible()
    const start = page.getByRole('button', { name: 'Start import' })
    await expect(start).toBeDisabled()
    await page.getByLabel(`This file belongs to ${patientName}`).check()
    await start.click()

    // Intake runs from the queue (synchronously here); the page reads its result back.
    await expect(page.getByText('Every row accounted for')).toBeVisible()
    await page.getByRole('button', { name: 'Confirm source' }).click()
    const review = page.getByRole('button', { name: /^Review \d+ proposals$/ })
    await expect(review).toBeVisible()
    await review.click()

    await expect(page.getByRole('heading', { name: 'Review Epic EHI export' })).toBeVisible()
    const newRecords = page.getByRole('region', { name: 'New records' })
    const accept = newRecords.getByRole('button', { name: /^Accept: / }).first()
    const title = (await accept.getAttribute('aria-label'))!.replace(/^Accept: /, '')
    await accept.click()
    await expect(newRecords.getByRole('listitem', { name: title }).getByText('Accepted')).toBeVisible()

    await page.goto(`/phr/patient/${patientId}/immunizations`)
    const banner = page.getByRole('status').filter({ hasText: 'from an EHI export' })
    await expect(banner).toContainText(/\d+ immunizations from an EHI export are waiting for review\./)
    await expect(page.getByRole('cell', { name: title }).or(page.getByText(title)).first()).toBeVisible()
    await banner.getByRole('link', { name: 'Review with the import' }).click()
    await expect(page.getByRole('heading', { name: 'Review EHI export' })).toBeVisible()
  })

  test('recovers a native backup through the browser and prepares restored EHI proposals before approving them', async ({ page }, testInfo) => {
    const patientName = `Synthetic Recovery Patient ${testInfo.retry}`
    await signIn(page, ownerCredentials)
    const originalId = await ownerPatientId(page, patientName)
    const sourceBytes = Buffer.from('%PDF-1.4\n% Synthetic browser recovery source. No patient data.\n')
    // Existing import/review UI has a separate journey. Recovery begins with
    // a real, seeded EHI preview containing accepted, rejected and pending work.
    const initialPackages = await page.request.get(`/api/phr/patients/${originalId}/ehi/packages`)
    expect(initialPackages.ok()).toBeTruthy()
    const initialPackage = (await initialPackages.json()).packages[0] as { id: number }
    const initialProposals = await page.request.get(`/api/phr/patients/${originalId}/ehi/packages/${initialPackage.id}/proposals?limit=500&after_id=0`)
    expect(initialProposals.ok()).toBeTruthy()
    expect((await initialProposals.json()).proposals).toEqual(expect.arrayContaining([
      expect.objectContaining({ status: 'accepted', proposed: expect.objectContaining({ vaccine_name: 'SYNTHETIC VACCINE A' }) }),
      expect.objectContaining({ status: 'rejected', proposed: expect.objectContaining({ vaccine_name: 'SYNTHETIC VACCINE B' }) }),
      expect.objectContaining({ status: 'pending', reviewable: true, proposed: expect.objectContaining({ vaccine_name: 'SYNTHETIC VACCINE C' }) }),
    ]))

    await page.getByRole('link', { name: 'Data Hub', exact: true }).click()
    const patientCard = page.locator('article').filter({ has: page.getByRole('heading', { name: patientName, exact: true }) })
    await patientCard.getByRole('button', { name: 'Generate native backup' }).click()
    await patientCard.getByRole('button', { name: 'Check backup status' }).click()
    const download = page.waitForEvent('download')
    await patientCard.getByRole('link', { name: 'Download backup', exact: true }).click()
    const archive = await download
    expect(archive.suggestedFilename()).toBe('phr-native-v1-backup.zip')
    const archivePath = testInfo.outputPath('synthetic-native-backup.zip')
    await archive.saveAs(archivePath)

    // Recovery creates a new local patient identity after previewed deletion.
    // Stay in this shell throughout deletion, restore and patient selection so a
    // stale shared picker cannot be hidden by a full page reload.
    await patientCard.getByRole('button', { name: 'Preview deletion', exact: true }).click()
    await patientCard.getByLabel(`Type DELETE to delete ${patientName}`).fill('DELETE')
    await patientCard.getByRole('button', { name: 'Permanently delete patient data' }).click()
    await expect(patientCard).toHaveCount(0)
    expect((await page.request.get(`/api/phr/patients/${originalId}`)).status()).toBe(404)

    const restore = page.getByRole('region', { name: 'Dry-run native restore' })
    await restore.getByLabel('Native backup archive').setInputFiles(archivePath)
    await restore.getByRole('button', { name: 'Preview restore', exact: true }).click()
    await expect(async () => {
      const check = restore.getByRole('button', { name: 'Check restore status' })
      if (await check.isVisible()) await check.click()
      await expect(restore.getByRole('status')).toContainText('target: new patient')
    }).toPass({ timeout: 15_000 })
    await expect(restore.getByRole('alert')).toHaveCount(0)
    await expect(restore.getByText(/Archived non-owner shares: 0; not selected/)).toBeVisible()
    const apply = restore.getByRole('button', { name: 'Restore patient data', exact: true })
    await expect(apply).toBeDisabled()
    await restore.getByLabel('Type RESTORE to confirm').fill('RESTORE')
    await apply.click()
    await expect(async () => {
      const check = restore.getByRole('button', { name: 'Check restore status' })
      if (await check.isVisible()) await check.click()
      await expect(restore.getByRole('status')).toContainText('Status: completed')
    }).toPass({ timeout: 15_000 })
    await expect(patientCard).toHaveCount(1)
    const restoredId = await ownerPatientId(page, patientName)
    expect(restoredId).not.toBe(originalId)

    await page.getByRole('link', { name: 'Patients', exact: true }).click()
    await page.getByRole('link', { name: new RegExp(patientName) }).click()
    await expect(page).toHaveURL(new RegExp(`/phr/patient/${restoredId}$`))
    await expect(page.getByRole('heading', { name: patientName, exact: true })).toBeVisible()
    const sidebar = page.getByRole('complementary', { name: 'Patient record' })
    await sidebar.getByRole('link', { name: /^Immunizations(?:,|$)/ }).click()
    const immunizations = page.getByRole('table')
    await expect(immunizations.getByText('SYNTHETIC VACCINE A', { exact: true })).toBeVisible()
    await expect(immunizations.getByText('SYNTHETIC VACCINE B', { exact: true })).toHaveCount(0)
    await expect(immunizations.getByText('SYNTHETIC VACCINE C', { exact: true })).toHaveCount(0)
    const patientResponse = await page.request.get(`/api/phr/patients/${restoredId}`)
    expect(patientResponse.ok()).toBeTruthy()
    expect((await patientResponse.json()).patient).toMatchObject({ access_level: 'owner', can_manage: true })
    const documentsResponse = await page.request.get(`/api/phr/patients/${restoredId}/documents`)
    expect(documentsResponse.ok()).toBeTruthy()
    const documents = (await documentsResponse.json()).documents as Array<{ id: number, original_filename: string }>
    const source = documents.find((document) => document.original_filename === 'synthetic-recovery.pdf')
    expect(source).toBeDefined()
    const sourceFile = await page.request.get(`/api/phr/patients/${restoredId}/documents/${source!.id}/file`)
    expect(sourceFile.ok()).toBeTruthy()
    expect(await sourceFile.body()).toEqual(sourceBytes)

    const packagesResponse = await page.request.get(`/api/phr/patients/${restoredId}/ehi/packages`)
    expect(packagesResponse.ok()).toBeTruthy()
    const packages = (await packagesResponse.json()).packages as Array<{ id: number, preview: { state: string } }>
    expect(packages).toHaveLength(1)
    const restoredPackage = packages[0]!
    expect(restoredPackage.preview.state).not.toBe('complete')
    const proposalsResponse = await page.request.get(`/api/phr/patients/${restoredId}/ehi/packages/${restoredPackage.id}/proposals?limit=500&after_id=0`)
    expect(proposalsResponse.ok()).toBeTruthy()
    const proposals = (await proposalsResponse.json()).proposals as Array<{ status: string, reviewable: boolean }>
    expect(proposals.filter((proposal) => proposal.status === 'accepted')).toHaveLength(1)
    expect(proposals.filter((proposal) => proposal.status === 'rejected')).toHaveLength(1)
    expect(proposals.some((proposal) => proposal.status === 'pending' && proposal.reviewable)).toBe(false)

    await page.getByRole('link', { name: 'Imports', exact: true }).click()
    await page.getByLabel('Import into').selectOption(String(restoredId))
    const imported = page.getByRole('row').filter({ hasText: 'Epic EHI Tables' })
    await expect(imported.getByRole('button', { name: 'Review', exact: true })).toHaveCount(0)
    await imported.getByRole('button', { name: 'View', exact: true }).click()
    await expect(page.getByRole('button', { name: /^Review \d+ proposals$/ })).toHaveCount(0)
    await page.getByRole('button', { name: /^(Prepare review|Continue)/ }).click()
    await page.getByRole('button', { name: /^Review \d+ proposals$/ }).click()
    await page.getByRole('button', { name: 'Accept: SYNTHETIC VACCINE C', exact: true }).click()
    await expect(page.getByRole('listitem', { name: 'SYNTHETIC VACCINE C', exact: true })).toContainText('Accepted')
    await page.getByRole('link', { name: 'Patients', exact: true }).click()
    await page.getByRole('link', { name: new RegExp(patientName) }).click()
    await page.getByRole('complementary', { name: 'Patient record' }).getByRole('link', { name: /^Immunizations(?:,|$)/ }).click()
    await expect(page.getByRole('table').getByText('SYNTHETIC VACCINE C', { exact: true })).toBeVisible()
    await expect(page.getByRole('table').getByText('SYNTHETIC VACCINE B', { exact: true })).toHaveCount(0)

    await signIn(page, outsiderCredentials)
    expect((await page.request.get(`/api/phr/patients/${restoredId}`)).status()).toBe(404)
    expect((await page.request.get(`/api/phr/patients/${restoredId}/documents/${source!.id}/file`)).status()).toBe(404)
  })

  test('imports a C-CDA file from the Imports page and leaves its records pending review', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientName = patientNameForAttempt(testInfo.retry)
    const patientId = await ownerPatientId(page, patientName)
    await page.goto(`/phr/imports?patient_id=${patientId}`)
    await expect(page.getByLabel('Import into')).toHaveValue(String(patientId))

    await page.getByLabel('File to import').setInputFiles(syntheticCcda())
    await expect(page.getByRole('heading', { name: 'Clinical summary or FHIR bundle' })).toBeVisible()
    await page.getByLabel(`This file belongs to ${patientName}`).check()
    await page.getByRole('button', { name: 'Import', exact: true }).click()

    await expect(page.getByRole('heading', { name: 'C-CDA clinical summary' })).toBeVisible()
    const added = page.getByText('Added as new records').locator('xpath=ancestor::dt[1]/following-sibling::dd[1]')
    await expect(added).not.toHaveText('0')

    // Written directly, but not reviewed: each record offers confirm and reject.
    await page.goto(`/phr/patient/${patientId}/immunizations`)
    await expect(page.getByRole('button', { name: /^Reject / }).first()).toBeVisible()
  })

  test('sends a PDF to the AI Agent Inbox from the Imports page by default', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientName = patientNameForAttempt(testInfo.retry)
    const patientId = await ownerPatientId(page, patientName)
    await page.goto(`/phr/imports?patient_id=${patientId}`)
    await expect(page.getByLabel('Import into')).toHaveValue(String(patientId))

    await page.getByLabel('File to import').setInputFiles({
      name: 'synthetic-letter.pdf',
      mimeType: 'application/pdf',
      buffer: Buffer.from('%PDF-1.4 synthetic letter for AI. No personal data.'),
    })
    // No provider key is saved, so AI work goes to the inbox by default.
    await expect(page.getByRole('heading', { name: 'Extract records with AI' })).toBeVisible()
    await page.getByLabel(`This file belongs to ${patientName}`).check()
    await page.getByRole('button', { name: 'Keep and send to AI Agent Inbox' }).click()

    await expect(page.getByText(/Sent synthetic-letter\.pdf to the AI Agent Inbox/)).toBeVisible()
    const row = page.getByRole('row').filter({ hasText: 'synthetic-letter.pdf' })
    await expect(row).toContainText('AI · AI Agent Inbox')
    await expect(row).toContainText('With your agent')

    await page.goto('/phr/config')
    await expect(page.getByText(/the default applies: the AI Agent Inbox/)).toBeVisible()
  })

  test('approves a lab report, then one item, from the Review page and the sidebar count drops', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientName = patientNameForAttempt(testInfo.retry)
    const patientId = await ownerPatientId(page, patientName)
    // Import the synthetic C-CDA file so records wait for review whatever ran before.
    await page.goto(`/phr/imports?patient_id=${patientId}`)
    await page.getByLabel('File to import').setInputFiles(syntheticCcda())
    await page.getByLabel(`This file belongs to ${patientName}`).check()
    await page.getByRole('button', { name: 'Import', exact: true }).click()
    await expect(page.getByRole('heading', { name: 'C-CDA clinical summary' })).toBeVisible()

    await page.goto(`/phr/patient/${patientId}/review`)
    await expect(page.getByRole('heading', { name: 'Waiting for review' })).toBeVisible()
    const sidebar = page.getByRole('complementary', { name: 'Patient record' })
    const review = sidebar.getByRole('link', { name: /^Review, \d+ waiting for review$/ })
    await expect(review).toHaveAttribute('aria-current', 'page')
    const before = Number(/(\d+) waiting/.exec((await review.getAttribute('aria-label')) ?? '')?.[1])
    expect(before).toBeGreaterThan(0)

    const imported = page.getByRole('region', { name: /^C-CDA import/ })
    const waiting = (count: number) => sidebar.getByRole('link', { name: count > 0 ? `Review, ${count} waiting for review` : 'Review', exact: true })
    await imported.getByRole('article', { name: /^Lab report, \d/ }).getByRole('button', { name: /^Approve all 3 in / }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Approve 3', exact: true }).click()
    await expect(page.getByText('Approved 3.', { exact: true })).toBeVisible()
    await expect(waiting(before - 3)).toBeVisible()

    await page.getByRole('radio', { name: 'By section' }).click()
    const section = page.getByRole('region', { name: 'Procedures', exact: true })
    await section.getByRole('checkbox', { name: /^Select all in / }).uncheck()
    await section.getByRole('checkbox', { name: /^Select (?!all in )/ }).first().check()
    await section.getByRole('button', { name: 'Approve 1 selected' }).click()
    await page.getByRole('alertdialog').getByRole('button', { name: 'Approve 1', exact: true }).click()

    await expect(page.getByText('Approved 1.', { exact: true })).toBeVisible()
    await expect(waiting(before - 4)).toBeVisible()
  })

  test('attaches an existing lab result to an in-progress stay from its page, then removes it', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, patientNameForAttempt(testInfo.retry))
    // A record made before the stay was entered, so it is on no visit yet.
    const analyte = `Synthetic attach creatinine ${testInfo.retry}`
    const { lab_result: lab } = await createThroughApi<{ lab_result: { id: number } }>(page, `/api/phr/patients/${patientId}/lab-results`, {
      analyte, test_name: 'Synthetic basic metabolic panel', value: '1.8', unit: 'mg/dL', collection_datetime: '2026-03-03 06:00:00',
    })
    const { office_visit: stay } = await createThroughApi<{ office_visit: { id: number } }>(page, `/api/phr/patients/${patientId}/office-visits`, {
      visit_date: '2026-03-02', visit_started_at: '2026-03-02 14:20:00', visit_type: 'Synthetic hospital admission',
      facility_name: 'Example General Hospital', encounter_class: 'IMP', encounter_state: 'in-progress',
    })

    await page.goto(`/phr/patient/${patientId}/office-visits/${stay.id}`)
    const records = page.getByRole('region', { name: 'Records from this visit' })
    await records.getByRole('button', { name: 'Attach records' }).click()
    const dialog = page.getByRole('dialog', { name: 'Attach records' })
    // The search starts from the stay's own dates; an open stay has no end.
    await expect(dialog.getByLabel('From')).toHaveValue('2026-03-02')
    await dialog.getByRole('searchbox').fill(analyte)
    await dialog.getByRole('button', { name: 'Search' }).click()
    await dialog.getByRole('checkbox', { name: `Select ${analyte}` }).check()

    const attached = page.waitForResponse((response) => response.request().method() === 'POST'
      && new URL(response.url()).pathname === `/api/phr/patients/${patientId}/office-visits/${stay.id}/links`)
    await dialog.getByRole('button', { name: 'Attach 1 selected' }).click()
    const response = await attached
    expect(response.status()).toBe(200)
    expect(await response.json()).toMatchObject({ results: [{ type: 'lab-result', id: lab.id, outcome: 'linked' }] })

    await expect(dialog).toBeHidden()
    await expect(records.getByRole('status')).toContainText('Attached 1 record.')
    await expect(records.getByRole('button', { name: `Remove ${analyte} from this visit` })).toBeVisible()

    await records.getByRole('button', { name: `Remove ${analyte} from this visit` }).click()
    await expect(records.getByRole('status')).toContainText(`Removed ${analyte} from this visit.`)
    await expect(records.getByRole('button', { name: `Remove ${analyte} from this visit` })).toHaveCount(0)
    // Off the stay but dated inside it, so it is suggested for it again (#450).
    await expect(records.getByRole('region', { name: 'Suggested from these dates' }).getByRole('checkbox', { name: `Select ${analyte}` })).toBeChecked()
  })

  test('confirms the records a finished stay suggests from its dates, widened by a day', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, patientNameForAttempt(testInfo.retry))
    // Dates no other journey uses, so the stay suggests only these records.
    const name = (label: string) => `Synthetic suggested ${label} ${testInfo.retry}`
    const lab = async (label: string, collected: string) => (await createThroughApi<{ lab_result: { id: number } }>(page, `/api/phr/patients/${patientId}/lab-results`, {
      analyte: name(label), test_name: 'Synthetic basic metabolic panel', value: '1.8', unit: 'mg/dL', collection_datetime: collected,
    })).lab_result.id
    const visit = async (fields: Record<string, unknown>) => (await createThroughApi<{ office_visit: { id: number } }>(page, `/api/phr/patients/${patientId}/office-visits`, {
      facility_name: 'Example General Hospital', ...fields,
    })).office_visit.id
    const stayId = await visit({
      visit_date: '2019-05-06', visit_started_at: '2019-05-06 09:00:00', visit_ended_at: '2019-05-10 11:00:00',
      visit_type: 'Synthetic hospital admission', encounter_class: 'IMP', encounter_state: 'finished',
    })
    const consultId = await visit({ visit_date: '2019-05-08', visit_type: 'Synthetic consult', encounter_class: 'AMB', encounter_state: 'finished' })
    const creatinine = await lab('creatinine', '2019-05-07 06:00:00')
    const potassium = await lab('potassium', '2019-05-08 06:00:00')
    const sodium = await lab('sodium', '2019-05-05 06:00:00')
    const glucose = await lab('glucose', '2019-05-09 06:00:00')
    // The glucose is already on the consult, so the stay shows it but can't take it.
    const token = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const onConsult = await page.request.post(`/api/phr/patients/${patientId}/office-visits/${consultId}/links`, {
      data: { links: [{ type: 'lab-result', id: glucose }] },
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': token ?? '', 'X-Requested-With': 'XMLHttpRequest' },
    })
    expect(onConsult.status()).toBe(200)

    await page.goto(`/phr/patient/${patientId}/office-visits/${stayId}`)
    const records = page.getByRole('region', { name: 'Records from this visit' })
    const suggested = records.getByRole('region', { name: 'Suggested from these dates' })
    await expect(suggested.getByRole('checkbox', { name: `Select ${name('creatinine')}` })).toBeChecked({ timeout: 15_000 })
    await expect(suggested.getByRole('checkbox', { name: `Select ${name('potassium')}` })).toBeChecked()
    await expect(suggested.getByRole('checkbox', { name: `Select ${name('glucose')}` })).toBeDisabled()
    await expect(suggested.getByRole('checkbox', { name: `Select ${name('glucose')}` })).not.toBeChecked()
    await expect(suggested.getByText(name('sodium'), { exact: true })).toHaveCount(0)

    // A day either side brings in the lab drawn the day before admission.
    await suggested.getByLabel('Include').selectOption({ label: '1 day either side' })
    await expect(suggested.getByRole('checkbox', { name: `Select ${name('sodium')}` })).toBeChecked({ timeout: 15_000 })
    // The person decides the potassium doesn't belong to this stay.
    await suggested.getByRole('checkbox', { name: `Select ${name('potassium')}` }).uncheck()

    const attached = page.waitForResponse((response) => response.request().method() === 'POST'
      && new URL(response.url()).pathname === `/api/phr/patients/${patientId}/office-visits/${stayId}/links`)
    await suggested.getByRole('button', { name: 'Attach selected' }).click()
    const response = await attached
    expect(response.status()).toBe(200)
    const sent = (response.request().postDataJSON() as { links: Array<{ type: string, id: number }> }).links.map((link) => link.id)
    expect(sent).toEqual(expect.arrayContaining([creatinine, sodium]))
    expect(sent).not.toContain(potassium)
    expect(sent).not.toContain(glucose)
    expect(await response.json()).toMatchObject({ summary: { refused: 0 } })

    await expect(records.getByRole('status')).toContainText('Attached', { timeout: 15_000 })
    await expect(records.getByRole('button', { name: `Remove ${name('creatinine')} from this visit` })).toBeVisible()
    await expect(records.getByRole('button', { name: `Remove ${name('sodium')} from this visit` })).toBeVisible()
    // What was attached is no longer suggested; the potassium still is.
    await expect(suggested.getByRole('checkbox', { name: `Select ${name('creatinine')}` })).toHaveCount(0, { timeout: 15_000 })
    await expect(suggested.getByRole('checkbox', { name: `Select ${name('potassium')}` })).toBeVisible()
  })

  test('restores from History a condition a connected app deleted through the API', async ({ page }, testInfo) => {
    await signIn(page, ownerCredentials)
    const patientId = await ownerPatientId(page, patientNameForAttempt(testInfo.retry))
    const conditionName = `Synthetic restored condition ${testInfo.retry}`
    const { condition } = await createThroughApi<{ condition: { id: number } }>(page, `/api/phr/patients/${patientId}/conditions`, { name: conditionName })

    // A connected app, here a personal API token with delete access, deletes it by its version.
    const csrf = await page.locator('meta[name="csrf-token"]').getAttribute('content')
    const issued = await page.request.post('/account/api-credentials/tokens', {
      data: { name: `Synthetic Restore Token ${testInfo.retry}`, scopes: ['clinical:read', 'clinical:delete'], lifetime: 'P30D' },
      headers: { Accept: 'application/json', 'X-CSRF-TOKEN': csrf ?? '', 'X-Requested-With': 'XMLHttpRequest' },
    })
    expect(issued.status()).toBe(201)
    const { data: { token } } = await issued.json() as { data: { token: string } }
    const bearer = { Accept: 'application/json', Authorization: `Bearer ${token}` }
    const recordUrl = `/api/v1/patients/${patientId}/conditions/${condition.id}`
    const read = await page.request.get(recordUrl, { headers: bearer })
    expect(read.status()).toBe(200)
    const { data: { version } } = await read.json() as { data: { version: string } }
    const deleted = await page.request.delete(recordUrl, { headers: bearer, data: { expected_version: version } })
    expect(deleted.status()).toBe(200)

    await page.goto(`/phr/patient/${patientId}/history`)
    await expect(page.getByRole('heading', { name: 'History', exact: true })).toBeVisible()
    const changes = page.getByRole('list', { name: 'Connected app changes' })
    const deleteRow = changes.getByRole('listitem').filter({ hasText: `Condition #${condition.id}` }).filter({ hasText: 'Deleted' })
    await expect(deleteRow).toBeVisible()

    await page.getByRole('tab', { name: 'Deleted records' }).click()
    const row = page.getByRole('list', { name: 'Deleted records list' }).getByRole('listitem').filter({ hasText: conditionName })
    await expect(row).toBeVisible()
    const restored = page.waitForResponse((response) => response.request().method() === 'POST'
      && new URL(response.url()).pathname === `/api/phr/patients/${patientId}/deleted-records/conditions/${condition.id}/restore`)
    await row.getByRole('button', { name: `Restore ${conditionName}` }).click()
    expect((await restored).status()).toBe(200)
    await expect(page.getByRole('status')).toContainText(`${conditionName} restored. It is waiting for review.`)
    await expect(row).toHaveCount(0)

    // Back where it was, waiting for review, and the app can read it again.
    expect((await page.request.get(recordUrl, { headers: bearer })).status()).toBe(200)
    await page.goto(`/phr/patient/${patientId}/conditions`)
    await expect(page.getByText(conditionName).first()).toBeVisible()
  })
})
