import { ref } from "vue"
import { useRoute, useRouter } from "vue-router"
import { isEmpty } from "lodash"

import { getCourseContext } from "../utils/courseContext"
import { useI18n } from "vue-i18n"
import { useNotification } from "./notification"
import documentsService from "../services/documents"
import pageService from "../services/pageService"

const services = {
  Documents: {
    findAll: (params) => documentsService.listDocuments(params),
    remove: (item) => documentsService.deleteDocument(item.iid),
  },
  Page: {
    findAll: (params) => pageService.findAll(params),
    remove: (item) => pageService.deletePage(item["@id"]),
  },
}

export function useDatatableList(servicePrefix) {
  const service = services[servicePrefix]

  const router = useRouter()
  const route = useRoute()
  const { t } = useI18n()

  const { cid, sid, gid } = getCourseContext()

  const notification = useNotification()

  const filters = ref({})

  const expandedFilter = ref(false)

  const options = ref({
    sortBy: [],
    sortDesc: false,
    page: 1,
    itemsPerPage: 5,
  })

  const items = ref([])
  const totalItems = ref(0)
  const isLoading = ref(false)
  let lastRequest = 0

  /**
   * Loads one page of the list. An answer that arrives after a newer request is ignored.
   * @param {{page?: number, itemsPerPage?: number, sortBy?: string, sortDesc?: boolean}} options
   * @returns {Promise<void>}
   */
  async function onUpdateOptions({ page, itemsPerPage, sortBy, sortDesc }) {
    page = page || options.value.page

    if (!isEmpty(route.query.filetype) && route.query.filetype === "certificate") {
      filters.value.filetype = "certificate"
    } else {
      filters.value.filetype = ["file", "folder", "video"]
    }

    let params = { ...filters.value }

    if (1 === filters.value.loadNode) {
      params["resourceNode.parent"] = route.params.node
    }

    if (itemsPerPage > 0) {
      params = { ...params, itemsPerPage, page }
    }

    if (!isEmpty(sortBy)) {
      params[`order[${sortBy}]`] = sortDesc ? "desc" : "asc"
    }

    let type = route.query.type

    params = { ...params, cid, sid, gid, type, page }

    const request = ++lastRequest
    isLoading.value = true

    try {
      const collection = await service.findAll(params)

      if (request !== lastRequest) {
        return
      }

      items.value = collection.items
      totalItems.value = collection.totalItems ?? 0
      options.value = { sortBy, sortDesc, itemsPerPage, page }
    } catch (error) {
      if (request === lastRequest) {
        notification.showErrorNotification(error)
      }
    } finally {
      if (request === lastRequest) {
        isLoading.value = false
      }
    }
  }

  function goToAddItem() {
    console.log("addHandler")

    let folderParams = route.query

    router.push({
      name: `${servicePrefix}Create`,
      query: folderParams,
    })
  }

  function goToEditItem(item) {
    const folderParams = {
      ...route.query,
      id: item["@id"],
      page: options.value.page,
      itemsPerPage: options.value.itemsPerPage,
    }

    if ("folder" === item.filetype || isEmpty(item.filetype)) {
      router.push({
        name: `${servicePrefix}Update`,
        params: { id: item["@id"] },
        query: folderParams,
      })
    }

    if ("file" === item.filetype) {
      folderParams["getFile"] = true
      if (
        item.resourceNode?.firstResourceFile?.mimeType === "text/html"
      ) {
        // Keep getFile = true
      }

      router.push({
        name: `${servicePrefix}UpdateFile`,
        params: { id: item["@id"] },
        query: folderParams,
      })
    }
  }

  function onShowItem(item) {
    console.log("listmixin showHandler", item)

    let folderParams = route.query

    if (item) {
      folderParams["id"] = item["@id"]
    }

    router.push({
      name: `${servicePrefix}Show`,
      params: folderParams,
      query: folderParams,
    })
  }

  /**
   * Deletes an item and loads the list again. It rejects when the deletion fails.
   * @param {import("vue").Ref<Object>} item
   * @returns {Promise<void>}
   */
  async function deleteItem(item) {
    await service.remove(item.value)

    onUpdateOptions(options.value)

    notification.showSuccessNotification(t("Deleted"))
  }

  return {
    items,
    totalItems,
    isLoading,
    filters,
    expandedFilter,
    options,
    onUpdateOptions,
    goToAddItem,
    onShowItem,
    goToEditItem,
    deleteItem,
  }
}
