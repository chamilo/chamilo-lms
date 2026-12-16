import assert from "node:assert/strict"
import test from "node:test"
import { useRegistrationExtraFields } from "../../assets/vue/composables/auth/registrationExtraFields.js"

// RegistrationController reads a checkbox extra field with InputBag::all(), which answers 400 to a scalar:
// a ticked single checkbox must travel as extra_<variable>[], or no registration with one can succeed.
const { appendExtraFields } = useRegistrationExtraFields()
const checkbox = { variable: "gdpr", valueType: 13 }

test("a ticked single checkbox is sent as an array entry", () => {
  const payload = new FormData()
  appendExtraFields(payload, [checkbox], { gdpr: "1" })
  assert.deepEqual(payload.getAll("extra_gdpr[]"), ["1"])
  assert.equal(payload.has("extra_gdpr"), false)
})

test("an unticked single checkbox is not sent at all", () => {
  const payload = new FormData()
  appendExtraFields(payload, [checkbox], { gdpr: "0" })
  assert.equal(payload.has("extra_gdpr"), false)
  assert.equal(payload.has("extra_gdpr[]"), false)
})

test("a checkbox group keeps one array entry per ticked option", () => {
  const payload = new FormData()
  appendExtraFields(payload, [checkbox], { gdpr: ["a", "b"] })
  assert.deepEqual(payload.getAll("extra_gdpr[]"), ["a", "b"])
})
