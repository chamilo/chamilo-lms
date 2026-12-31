import { expect, type Page } from "@playwright/test"
import { createBdd, type DataTable } from "playwright-bdd"

const { When } = createBdd()
const context = "?cid=0&sid=0&gid=0"
const headers = { Accept: "application/json", "Sec-Fetch-Site": "same-origin" }
const api = (handler: string) => `/admin/${handler}-extra-field-data`

async function fieldState(page: Page, handler: string, id: number) {
  const response = await page.request.get(`${api(handler)}/${id}${context}`, { headers })
  expect(response.ok()).toBeTruthy()
  return response.json()
}

async function setFlag(page: Page, id: string, desired: boolean) {
  const input = page.locator(`#${id}`)
  await expect(input).toBeEnabled()
  if ((await input.isChecked()) !== desired) {
    await input.setChecked(desired)
  }
  if (desired) await expect(input).toBeChecked()
  else await expect(input).not.toBeChecked()
}

async function submitForm(page: Page, testId: string, path: string, status: number) {
  const pending = page.waitForResponse(
    (response) => response.request().method() === "POST" && new URL(response.url()).pathname === path,
  )
  await page.getByTestId(testId).locator('button[type="submit"]').click()
  const response = await pending
  expect(response.status(), `POST ${path}`).toBe(status)
  return response.json()
}

async function configureField(page: Page, handler: string, row: Record<string, string>, id = 0) {
  const legacy = `/main/admin/extra_fields.php?type=${handler}&action=${id ? `edit&id=${id}` : "add"}`
  await page.goto(legacy)
  await expect(page).toHaveURL(new RegExp(`/admin/${handler}-extra-field-${id ? `edit/${id}` : "add"}(?:[?#]|$)`))
  const form = page.getByTestId("extra-field-definition-form")
  await expect(form).toBeVisible()
  await form.locator('[name="displayText"]').fill(row.name)
  if (!id) {
    await form.locator('[name="variable"]').fill(row.variable)
    await page.locator(`#${handler}-field-type`).click()
    await page.getByRole("option", { name: row.type, exact: true }).click()
    if (row.options) await form.locator('[name="possibleValues"]').fill(row.options)
  }
  for (const flag of ["visibleToSelf", "visibleToOthers", "changeable", "filter", "autoRemove"]) {
    if (row[flag] === "yes" || row[flag] === "no") {
      await setFlag(page, `${handler}-field-${flag}`, row[flag] === "yes")
    }
  }
  const saved = await submitForm(page, "extra-field-definition-form", `${api(handler)}/${id}`, id ? 200 : 201)
  // A new session field of a type that takes options (tags included) opens its options page, not the list.
  const list = `${handler}-extra-fields`
  const options = handler === "session" && !id ? `|session-extra-field-options/${saved.id}` : ""
  await expect(page).toHaveURL(new RegExp(`/admin/(?:${list}${options})(?:[?#]|$)`))
  if (!page.url().includes("-options/")) await expect(page.locator(`#${handler}-field-search`)).toBeVisible()
  return Number(saved.id)
}

When("I configure the following user extra fields:", async ({ page }, table: DataTable) => {
  for (const row of table.hashes()) {
    let id = 0
    if (row.action === "edit") {
      const response = await page.request.get(`${api("user")}${context}`, { headers })
      expect(response.ok()).toBeTruthy()
      const data = await response.json()
      const field = data.items.find((item: { variable: string }) => item.variable === row.variable)
      expect(field?.id, `Missing installer field ${row.variable}`).toBeTruthy()
      id = Number(field.id)
    }
    await configureField(page, "user", row, id)
  }
})

When("I configure the following session extra fields:", async ({ page }, table: DataTable) => {
  for (const row of table.hashes()) {
    await configureField(page, "session", row)
  }
})

When("I configure the following {string} extra fields:", async ({ page }, handler: string, table: DataTable) => {
  for (const row of table.hashes()) {
    await configureField(page, handler, row)
  }
})

When("I manage a temporary {string} extra field through Vue", async ({ page }, handler: string) => {
  expect(["user", "course"]).toContain(handler)
  const variable = `qa07b_${Date.now()}_${handler}`
  const row = {
    variable,
    name: `QA ${variable}`,
    type: "Select drop-down",
    options: "Sales;Support",
    visibleToSelf: "yes",
    visibleToOthers: "no",
    changeable: "yes",
    filter: "yes",
    ...(handler === "user" ? { autoRemove: "yes" } : {}),
  }
  const id = await configureField(page, handler, row)
  let deleted = false
  try {
    const state = await fieldState(page, handler, id)
    expect(state.field.variable).toBe(variable)
    expect(state.options).toHaveLength(2)
    if (handler === "user") expect(state.field.autoRemove).toBe(true)
    else expect(state.field).not.toHaveProperty("autoRemove")
    await configureField(page, handler, { ...row, name: `${row.name} edited` }, id)
    await page.goto(`/main/admin/extra_field_options.php?type=${handler}&field_id=${id}`)
    await expect(page).toHaveURL(new RegExp(`/admin/${handler}-extra-field-options/${id}(?:[?#]|$)`))
    await page.getByRole("button", { name: /Add$/ }).click()
    const optionForm = page.getByTestId("extra-field-option-form")
    await optionForm.locator('[name="displayText"]').fill("Operations")
    await optionForm.locator('[name="value"]').fill("operations")
    const option = await submitForm(page, "extra-field-option-form", `${api(handler)}/${id}/options/0`, 201)
    await expect(optionForm).not.toBeVisible()
    expect((await fieldState(page, handler, id)).options).toHaveLength(3)
    await page.goto(`/main/extrafield/translate.php?extra_field=${id}`)
    await expect(page.getByTestId("extra-field-translation-form")).toBeVisible()
    const translation = await page.request.get(`${api(handler)}/${id}/translations/0${context}`, { headers })
    expect(translation.ok()).toBeTruthy()
    const translationData = await translation.json()
    const language = translationData.translations.find((item: { locale: string }) => item.locale !== "en_US")
    if (language) {
      await page.locator(`#${handler}-field-translation-${language.id}`).fill("Translated QA")
      await submitForm(page, "extra-field-translation-form", `${api(handler)}/${id}/translations/0`, 200)
    }
    await page.goto(`/main/extrafield/translate_option.php?id=${option.id}`)
    await expect(page.getByTestId("extra-field-translation-form")).toBeVisible()
    await page.goto(`/main/admin/extra_field_workflow.php?type=${handler}&field_id=${id}&roleId=5`)
    const workflowForm = page.getByTestId("extra-field-workflow-form")
    await expect(workflowForm).toBeVisible()
    const workflow = await page.request.get(`${api(handler)}/${id}/workflow/5${context}`, { headers })
    expect(workflow.ok()).toBeTruthy()
    const matrix = await workflow.json()
    const from = matrix.options[0].id
    const to = matrix.options[1].id
    await setFlag(page, `workflow-${from}-${to}`, true)
    await submitForm(page, "extra-field-workflow-form", `${api(handler)}/${id}/workflow/5`, 200)
    await setFlag(page, `workflow-${from}-${to}`, false)
    await submitForm(page, "extra-field-workflow-form", `${api(handler)}/${id}/workflow/5`, 200)
    await page.goto(`/admin/${handler}-extra-fields`)
    await page.locator(`#${handler}-field-search`).fill(variable)
    const fieldRow = page.getByRole("row").filter({ hasText: variable })
    await fieldRow.getByRole("button", { name: "Delete", exact: true }).click()
    const deletion = page.waitForResponse(
      (response) =>
        response.request().method() === "POST" && new URL(response.url()).pathname === `${api(handler)}/${id}/delete`,
    )
    await page.getByRole("alertdialog").getByRole("button", { name: /Yes$/ }).click()
    expect((await deletion).status()).toBe(200)
    deleted = true
    await expect(fieldRow).toHaveCount(0)
  } finally {
    // Only remove the definition created by this test, never a shared fixture.
    if (!deleted) {
      const response = await page.request.get(`${api(handler)}/${id}${context}`, { headers })
      if (response.ok()) {
        const state = await response.json()
        if (state.field.variable === variable) {
          for (const role of [1, 5]) {
            const path = `${api(handler)}/${id}/workflow/${role}${context}`
            const workflow = await page.request.get(path, { headers })
            if (workflow.ok()) {
              const matrix = await workflow.json()
              await page.request.post(path, { headers, data: { revision: matrix.revision, transitions: [] } })
            }
          }
          const refreshed = await fieldState(page, handler, id)
          const result = await page.request.post(`${api(handler)}/${id}/delete${context}`, {
            headers,
            data: { revision: refreshed.revision, confirmed: true },
          })
          expect(result.ok(), `Cleanup ${variable}`).toBeTruthy()
        }
      }
    }
  }
})

When("I configure the following course extra fields:", async ({ page }, table: DataTable) => {
  for (const row of table.hashes()) {
    await configureField(page, "course", row)
  }
})

When("I delete the course extra field {string}", async ({ page }, variable: string) => {
  await page.goto("/admin/course-extra-fields")
  await page.locator("#course-field-search").fill(variable)
  const fieldRow = page.getByRole("row").filter({ hasText: variable })
  await fieldRow.getByRole("button", { name: "Delete", exact: true }).click()
  await page.getByRole("alertdialog").getByRole("button", { name: /Yes$/ }).click()
  await expect(fieldRow).toHaveCount(0)
})
