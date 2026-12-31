<template>
  <SectionHeader
    :show-student-view-button="false"
    :title="t('New folder')"
  >
    <BaseButton
      :label="t('Back')"
      :route="listRoute"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
    />
  </SectionHeader>

  <DocumentsForm
    v-model="item"
    @submit="create"
  />

  <Loading :visible="isLoading" />
</template>

<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import DocumentsForm from "../../components/documents/Form.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import Loading from "../../components/Loading.vue"
import { useNotification } from "../../composables/notification"
import documentsService from "../../services/documents"

defineOptions({ name: "DocumentsCreate" })

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showErrorNotification, showSuccessNotification } = useNotification()

const isLoading = ref(false)

// The server takes the course context (cid/sid/gid) and the default visibility from the current session course.
const item = ref({
  title: "",
  comment: "",
  language: "",
  filetype: "folder",
  parentResourceNodeId: route.params.node,
})

const listRoute = computed(() => ({
  name: "DocumentsList",
  params: { node: route.params.node },
  query: route.query,
}))

/**
 * Creates the folder and goes back to the list of documents.
 * @param {Object} folder
 */
async function create(folder) {
  isLoading.value = true

  try {
    await documentsService.createWithFormData(folder)
    showSuccessNotification(t("{0} created", [folder.title]))
    await router.push(listRoute.value)
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}
</script>
