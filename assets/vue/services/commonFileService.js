import baseService from "./baseService"

/**
 * Common files: the public files of the current access URL. The administration endpoints manage
 * them (admin_common_files_data*); the picker endpoint lists them, read only, for any logged-in user.
 */
export default {
  /**
   * @returns {Promise<{items: Object[], allowedExtensions: string[]}>}
   */
  list() {
    return baseService.get("/admin/common-files-data")
  },

  /**
   * @param {File[]} files
   * @returns {Promise<{items: Object[], errors: Object[]}>}
   */
  upload(files) {
    const formData = new FormData()
    files.forEach((file) => formData.append("files[]", file))

    return baseService.postForm("/admin/common-files-data", formData)
  },

  /**
   * @param {number} id
   * @param {string} title
   * @returns {Promise<Object>}
   */
  rename(id, title) {
    return baseService.put(`/admin/common-files-data/${id}`, { title })
  },

  /**
   * @param {number} id
   * @param {File} file
   * @returns {Promise<Object>}
   */
  replace(id, file) {
    const formData = new FormData()
    formData.append("file", file)

    return baseService.postForm(`/admin/common-files-data/${id}/replace`, formData)
  },

  /**
   * @param {number} id
   * @returns {Promise<Object>}
   */
  remove(id) {
    return baseService.delete(`/admin/common-files-data/${id}`)
  },

  /**
   * @param {string} type "images" to list only the images
   * @returns {Promise<{items: Object[]}>}
   */
  listForPicker(type = "") {
    return baseService.get("/common-files-data", type ? { type } : {})
  },
}
