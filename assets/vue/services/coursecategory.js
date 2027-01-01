import baseService from "./baseService"

export async function findAll() {
  const { items } = await baseService.getCollection("/api/course_categories", { pagination: false })

  return items
}
