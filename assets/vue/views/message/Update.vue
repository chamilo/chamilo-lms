<template>
  <template v-if="item && securityStore.isCurrentTeacher">
    <DocumentsForm
      v-model="item"
      @submit="save"
    >
      <EditLinks
        v-model="item"
        :show-share-with-user="true"
        links-type="users"
      />
    </DocumentsForm>
  </template>

  <Loading :visible="isLoading" />
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import DocumentsForm from "../../components/documents/Form.vue"
import Loading from "../../components/Loading.vue"
import EditLinks from "../../components/resource_links/EditLinks.vue"
import { useNotification } from "../../composables/notification"
import documentsService from "../../services/documents"
import { useSecurityStore } from "../../store/securityStore"
import { getResourceIri } from "../../utils/resourceIri"

defineOptions({ name: "DocumentsUpdate" })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showErrorNotification, showSuccessNotification } = useNotification()
const securityStore = useSecurityStore()

const item = ref(null)
const isLoading = ref(true)

/**
 * Saves the document and goes back to the previous page.
 * @param {Object} document
 */
async function save(document) {
  isLoading.value = true

  try {
    await documentsService.update(document)
    showSuccessNotification(t("Saved"))
    router.go(-1)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}

onMounted(async () => {
  const iri = getResourceIri(route.params.id || route.query.id, "documents")

  try {
    if (iri) {
      item.value = await documentsService.getDocumentByIri(iri)
    }
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
})
</script>
