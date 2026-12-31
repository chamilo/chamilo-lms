import baseService from "./baseService"

export async function getAll(params = {}) {
  return baseService.getAllItems("/api/extra_fields", params)
}

export async function getByItemType(itemType, params = {}) {
  return getAll({ itemType, ...params })
}
