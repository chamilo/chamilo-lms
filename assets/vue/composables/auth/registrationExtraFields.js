/**
 * Extra-field helpers for the public registration form.
 *
 * Same wire format as the admin "add user" form (`extra_<variable>`, QuickForm-style nested keys for the
 * multi-part types), so the server reads both through the same UserExtraFieldFormService.
 */
export function useRegistrationExtraFields() {
  function defaultExtraValue(field) {
    if ([5, 13].includes(field.valueType)) {
      return field.defaultValue ? [field.defaultValue] : []
    }
    if ([8, 24, 25, 26, 27].includes(field.valueType)) {
      return ["", "", ""]
    }

    return field.defaultValue || ""
  }

  function appendExtraFields(payload, fields, values) {
    for (const field of fields) {
      const value = values[field.variable]
      const key = `extra_${field.variable}`

      if (9 === field.valueType) {
        continue
      }

      if ([24, 25].includes(field.valueType)) {
        const [address, coordinates] = Array.isArray(value) ? value : [value || "", ""]
        if (address) {
          payload.set(key, address)
        }
        if (coordinates) {
          payload.set(`${key}_coordinates`, coordinates)
        }
        continue
      }

      if ([8, 26, 27].includes(field.valueType)) {
        const [first, second, third] = Array.isArray(value) ? value : ["", "", ""]
        if (first || second || third) {
          payload.set(`${key}[${key}]`, first || "")
          payload.set(`${key}[${key}_second]`, second || "")
          if (27 === field.valueType) {
            payload.set(`${key}[${key}_third]`, third || "")
          }
        }
        continue
      }

      if ([16, 18].includes(field.valueType)) {
        if (value instanceof File) {
          payload.set(key, value, value.name)
        }
        continue
      }

      // The server reads a checkbox through InputBag::all(), which rejects a scalar with a 400: send an entry
      // only when it is ticked ("1"), the single-checkbox component binds "1"/"0".
      if (13 === field.valueType && !Array.isArray(value)) {
        if ("1" === value) {
          payload.append(`${key}[]`, value)
        }
        continue
      }

      if (Array.isArray(value)) {
        value.forEach((v) => payload.append(`${key}[]`, v))
      } else if (value) {
        payload.set(key, value)
      }
    }
  }

  return { defaultExtraValue, appendExtraFields }
}
