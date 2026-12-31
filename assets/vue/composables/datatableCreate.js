import { ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import { useNotification } from "./notification"
import pageService from "../services/pageService"

const services = {
  Page: { create: (item) => pageService.postPage(item) },
}

export function useDatatableCreate(servicePrefix) {
  const service = services[servicePrefix]

  const router = useRouter()
  const route = useRoute()
  const { t } = useI18n()

  const { showSuccessNotification } = useNotification()

  const isLoading = ref(false)

  /**
   * Shows the notice of the creation and goes back to the list.
   * @param {Object} item The created item.
   * @returns {void}
   */
  function onCreated(item) {
    showSuccessNotification(
      t("{0} created", {
        resource: item.resourceNode ? item.resourceNode.title : item.title,
      }),
    )

    router.push({
      name: `${servicePrefix}List`,
      query: route.query,
    })
  }

  /**
   * Creates an item. It rejects when the request fails.
   * @param {Object} item
   * @returns {Promise<Object>} The created item.
   */
  async function createItem(item) {
    isLoading.value = true

    try {
      return await service.create(item)
    } finally {
      isLoading.value = false
    }
  }

  return {
    isLoading,
    createItem,
    onCreated,
  }
}
