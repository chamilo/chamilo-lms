<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="`${t('Add documents')} - ${publicationTitle}`"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goBack"
      />
    </SectionHeader>

    <div
      v-if="!loadFailed"
      class="space-y-6"
    >
      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Documents added')"
          size="3"
        />
        <ul
          v-if="addedDocuments.length"
          class="divide-y divide-gray-20"
        >
          <li
            v-for="doc in addedDocuments"
            :key="doc.document.iid"
            class="flex items-center justify-between gap-4 py-2"
          >
            <span>{{ doc.document.title }}</span>
            <BaseButton
              :label="t('Remove')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="removeDocument(doc.iid)"
            />
          </li>
        </ul>
        <p v-else>{{ t("No documents added yet.") }}</p>
      </section>

      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Available documents')"
          size="3"
        />
        <ul
          v-if="availableDocuments.length"
          class="divide-y divide-gray-20"
        >
          <li
            v-for="doc in availableDocuments"
            :key="doc.iid"
            class="flex items-center justify-between gap-4 py-2"
          >
            <span>{{ doc.title }}</span>
            <BaseButton
              :label="t('Add')"
              icon="plus"
              only-icon
              size="small"
              type="success-text"
              @click="addDocument(doc.iid)"
            />
          </li>
        </ul>
        <p v-else>{{ t("No available documents.") }}</p>
      </section>
    </div>
  </div>
</template>
<script setup>
import { ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import assignmentService from "../../services/assignmentService"
import documentService from "../../services/documents"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useRoute, useRouter } from "vue-router"
import { useNotification } from "../../composables/notification"
import { getCourseContext } from "../../utils/courseContext"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const notification = useNotification()
const { cid, sid, gid } = getCourseContext()

const publicationId = parseInt(route.params.id, 10)
const publicationTitle = ref("")
const addedDocuments = ref([])
const availableDocuments = ref([])
const parentResourceNodeId = ref(null)
const loadFailed = ref(false)

function buildCidParams() {
  return {
    cid,
    ...(sid && { sid }),
    ...(gid && { gid }),
  }
}

/**
 * Tells the user that the page could not load and hides its content.
 *
 * @param {Error} error
 */
function handleLoadError(error) {
  loadFailed.value = true
  notification.showErrorNotification(error)
}

onMounted(() => {
  loadPublicationMetadata()
  loadAddedDocuments()
})

function extractIdFromIri(iri) {
  return parseInt(iri?.split("/").pop(), 10)
}

async function loadPublicationMetadata() {
  try {
    const data = await assignmentService.getPublication(publicationId, buildCidParams())
    publicationTitle.value = data.title

    parentResourceNodeId.value = extractIdFromIri(data.resourceLinkListFromEntity?.[0]?.course?.resourceNode?.["@id"])

    if (parentResourceNodeId.value) {
      await loadAvailableDocuments()
    }
  } catch (e) {
    handleLoadError(e)
  }
}

async function loadAddedDocuments() {
  try {
    const { items } = await assignmentService.getRelDocuments({
      ...buildCidParams(),
      "publication.iid": publicationId,
    })
    addedDocuments.value = items
  } catch (e) {
    handleLoadError(e)
  }
}

async function loadAvailableDocuments() {
  try {
    const { items } = await documentService.listDocuments({
      "resourceNode.parent": parentResourceNodeId.value,
      "filetype[]": ["file"],
      loadNode: 1,
      ...buildCidParams(),
    })
    availableDocuments.value = items
  } catch (e) {
    handleLoadError(e)
  }
}

async function addDocument(documentId) {
  try {
    await assignmentService.addRelDocument(
      {
        publication: `/api/c_assignments/${publicationId}`,
        document: `/api/documents/${documentId}`,
      },
      buildCidParams(),
    )
    notification.showSuccessNotification(t("Document added"))
    await loadAddedDocuments()
  } catch (e) {
    notification.showErrorNotification(t("Error adding document"))
  }
}

async function removeDocument(relId) {
  try {
    await assignmentService.removeRelDocument(relId, buildCidParams())
    await loadAddedDocuments()
    notification.showSuccessNotification(t("Document removed"))
  } catch (e) {
    notification.showErrorNotification(t("Error removing document"))
  }
}

function goBack() {
  router.push({
    name: "AssignmentDetail",
    params: { id: publicationId },
    query: route.query,
  })
}
</script>
