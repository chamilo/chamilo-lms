import { ref } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import { useNotification } from "./notification"
import documentsService from "../services/documents"
import pageService from "../services/pageService"
import { getResourceIri } from "../utils/resourceIri"

const services = {
  Documents: {
    collection: "documents",
    find: (iri) => documentsService.getDocumentByIri(iri, { getFile: true }),
    updateWithFormData: async (item) => (await documentsService.updateWithFormData(item)).json(),
  },
  Page: {
    collection: "pages",
    find: (iri) => pageService.findPage(iri),
  },
}

export function useDatatableUpdate(servicePrefix) {
  const service = services[servicePrefix]

  const route = useRoute()
  const { t } = useI18n()

  const { showErrorNotification, showSuccessNotification } = useNotification()

  const isLoading = ref(false)

  const item = ref({})

  /**
   * Loads the item of the current route.
   * @returns {Promise<void>}
   */
  async function retrieve() {
    const iri = getResourceIri(route.params.id || route.query.id, service.collection)

    if (!iri) {
      return
    }

    isLoading.value = true

    try {
      item.value = await service.find(iri)
    } catch (error) {
      showErrorNotification(error)
    } finally {
      isLoading.value = false
    }
  }

  /**
   * Saves the item. It rejects when the request fails.
   * @param {Object} item
   * @returns {Promise<void>}
   */
  async function updateItemWithFormData(item) {
    isLoading.value = true

    try {
      onUpdated(await service.updateWithFormData(item))
    } finally {
      isLoading.value = false
    }
  }

  /**
   * Shows the notice of the update.
   * @param {Object} item The updated item.
   * @returns {void}
   */
  function onUpdated(item) {
    showSuccessNotification(t("{0} updated", [item.resourceNode?.title ?? item.title]))
  }

  return {
    isLoading,
    item,
    retrieve,
    updateItemWithFormData,
    onUpdated,
  }
}
