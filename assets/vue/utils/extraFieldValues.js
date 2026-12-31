const DATE = 6
const DATETIME = 7
const DOUBLE_SELECT = 8
const DIVIDER = 9
const FILE_IMAGE = 16
const FILE = 18
const GEOLOCALIZATION = 24
const GEOLOCALIZATION_COORDINATES = 25
const SELECT_WITH_TEXT_FIELD = 26
const TRIPLE_SELECT = 27

function formatLocalDate(value, withTime) {
  const date = new Date(value)
  const pad = (number) => String(number).padStart(2, "0")
  const day = `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}`

  return withTime ? `${day} ${pad(date.getHours())}:${pad(date.getMinutes())}` : day
}

/**
 * The values that ExtraFieldInput edits, by variable, from the definitions of the server.
 */
export function getInitialExtraValues(fields) {
  const values = {}
  for (const field of fields) {
    let value = field.initialValue
    if (typeof value === "string" && value) {
      if (field.valueType === DATE) value = `${value.slice(0, 10)}T00:00:00`
      if (field.valueType === DATETIME) value = value.replace(" ", "T")
    }
    values[field.variable] = value
  }

  return values
}

/**
 * What the server expects: the values as extra_<variable>, and apart the files, which can not travel as JSON.
 *
 * @returns {{values: Object, files: Object}}
 */
export function serializeExtraValues(fields, model) {
  const values = {}
  const files = {}
  for (const field of fields) {
    if (field.readOnly || field.valueType === DIVIDER) continue
    const key = `extra_${field.variable}`
    const value = model[field.variable]
    if ([FILE_IMAGE, FILE].includes(field.valueType)) {
      if (value instanceof File) files[key] = value
      else if (value?.remove) files[`${key}_remove`] = "1"
    } else if ([GEOLOCALIZATION, GEOLOCALIZATION_COORDINATES].includes(field.valueType)) {
      const [address, coordinates] = Array.isArray(value) ? value : [value]
      values[key] = address || ""
      values[`${key}_coordinates`] = coordinates || ""
    } else if ([DOUBLE_SELECT, SELECT_WITH_TEXT_FIELD, TRIPLE_SELECT].includes(field.valueType)) {
      const [first, second, third] = Array.isArray(value) ? value : []
      values[key] = { [key]: first || "", [`${key}_second`]: second || "" }
      if (field.valueType === TRIPLE_SELECT) values[key][`${key}_third`] = third || ""
    } else if ([DATE, DATETIME].includes(field.valueType)) {
      values[key] = value ? formatLocalDate(value, field.valueType === DATETIME) : ""
    } else if (Array.isArray(value)) {
      values[key] = value.map(String)
    } else {
      values[key] = String(value ?? "")
    }
  }

  return { values, files }
}
