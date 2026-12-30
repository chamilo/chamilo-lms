<template>
  <SectionHeader
    :show-student-view-button="false"
    :title="isCertificateDocument ? t('Create certificate') : t('New document')"
  >
    <BaseButton
      :label="t('Back')"
      icon="back"
      only-icon
      type="tertiary-alternative-text"
      @click="handleBack"
    />
  </SectionHeader>

  <div class="documents-layout">
    <div class="template-list-container">
      <TemplateList
        :templates="templates"
        @template-selected="addTemplateToEditor"
      />
    </div>

    <div class="documents-form-container">
      <DocumentsForm
        ref="createForm"
        :errors="errors"
        :search-enabled="searchEnabled && !isCertificateDocument"
        :values="item"
        @submit="onSendFormData"
      />

      <section
        v-if="item.filetype === 'certificate'"
        class="mt-6"
      >
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Certificate tags')"
          size="3"
        >
          <BaseButton
            :label="t('Copy all')"
            icon="copy"
            size="small"
            type="tertiary-alternative"
            @click="copyAllCertificateTags"
          />
        </SectionHeader>
        <p class="mb-4 text-sm text-gray-90">
          {{
            t(
              "Click a tag to insert it into the editor. These placeholders will be replaced when generating the certificate.",
            )
          }}
        </p>

        <div class="grid grid-cols-1 gap-2 sm:grid-cols-2 lg:grid-cols-3">
          <BaseButton
            v-for="tag in certificateTags"
            :key="tag"
            :label="tag"
            :title="t('Click to insert')"
            icon="plus"
            size="small"
            type="tertiary-alternative"
            @click="insertCertificateTag(tag)"
          />
        </div>
      </section>
    </div>
  </div>

  <Loading :visible="isLoading" />
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import DocumentsForm from "../../components/documents/FormNewDocument.vue"
import Loading from "../../components/Loading.vue"
import TemplateList from "../../components/documents/TemplateList.vue"
import { useDocumentCreate } from "../../composables/useDocumentCreate"
import { useCertificateTags } from "../../composables/useCertificateTags"
import { useDocumentTemplates } from "../../composables/useDocumentTemplates"
import { usePlatformConfig } from "../../store/platformConfig"

const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const platformConfigStore = usePlatformConfig()

const { isLoading, created, onSendFormData: dispatchCreate, resetForm: dispatchReset } = useDocumentCreate()

const raw = platformConfigStore.getSetting("search.search_enabled")
const searchEnabled = raw !== "false"

const createForm = ref(null)

const errors = ref({})

const allowedFiletypes = ["file", "video", "certificate"]
const filetype = allowedFiletypes.includes(route.query.filetype) ? route.query.filetype : "file"

const item = ref({
  title: "",
  contentFile: "",
  newDocument: true,
  filetype,
  parentResourceNodeId: null,
  resourceLinkList: null,
  indexDocumentContent: "certificate" === filetype ? false : searchEnabled,
  searchFieldValues: {},
  ai_assisted: 0,
  ai_assisted_raw: 0,
  language: "",
})

const isCertificateDocument = computed(
  () =>
    "certificate" ===
    String(item.value?.filetype || filetype)
      .trim()
      .toLowerCase(),
)

const { certificateTags, insertCertificateTag, copyAllCertificateTags } = useCertificateTags(item)
const { templates, fetchTemplates, addTemplateToEditor } = useDocumentTemplates(item, createForm)

watch(created, (val) => {
  if (!val) {
    return
  }

  createForm.value?.clearEditorDrafts?.()
  redirectToDocumentsList()
})

// Course context (cid/sid/gid) and the default visibility of new documents are
// derived server-side from the gated session course.
item.value.parentResourceNodeId = route.params.node ?? route.params.id ?? null

onMounted(async () => {
  await fetchTemplates()
})

function getRouteNodeId() {
  return route.params.node ?? route.params.id ?? null
}

function getDocumentsListRouteName() {
  const candidates = ["DocumentsList", "FileManagerList"]

  for (const name of candidates) {
    if (typeof router.hasRoute === "function" && router.hasRoute(name)) {
      return name
    }
  }

  return null
}

async function redirectToDocumentsList() {
  const routeName = getDocumentsListRouteName()
  const nodeId = getRouteNodeId()

  if (routeName) {
    const params = { ...route.params }

    if (params.node !== undefined) {
      params.node = nodeId
    } else if (params.id !== undefined) {
      params.id = nodeId
    } else {
      params.node = nodeId
    }

    await router.push({
      name: routeName,
      params,
      query: {
        ...route.query,
        loadNode: 1,
      },
    })

    return
  }

  router.back()
}

function normalizeBoolean(value) {
  const v = String(value ?? "")
    .trim()
    .toLowerCase()

  return ["1", "true", "yes", "on"].includes(v)
}

function normalizeAiAssistedState() {
  const currentRaw = item.value?.ai_assisted_raw
  const current = item.value?.ai_assisted
  const enabled = normalizeBoolean(currentRaw) || normalizeBoolean(current)

  item.value.ai_assisted = enabled ? 1 : 0
  item.value.ai_assisted_raw = enabled ? 1 : 0
}

function handleBack() {
  router.back()
}

function resetForm() {
  dispatchReset(createForm.value, item)
}

async function onSendFormData() {
  if (isCertificateDocument.value) {
    item.value.indexDocumentContent = false
    item.value.searchFieldValues = {}
  }

  normalizeAiAssistedState()
  await dispatchCreate(createForm.value)
}
</script>
