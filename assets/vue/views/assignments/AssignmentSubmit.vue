<template>
  <div class="space-y-6">
    <div class="flex items-center justify-between">
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        size="small"
        type="tertiary-alternative"
        @click="goBack"
      />
    </div>
    <hr />

    <h1 class="text-2xl font-bold">{{ t("Upload your assignment") }} – {{ publicationTitle }}</h1>
    <p
      v-if="allowedExtensions.length > 0"
      class="text-gray-600"
    >
      <span class="font-semibold">{{
        t("Allowed file formats: {0}", [allowedExtensions.map((ext) => "." + ext).join(", ")])
      }}</span>
    </p>
    <div
      v-if="allowText && !allowFile"
      class="space-y-4"
    >
      <BaseInputText
        v-model="submissionTitle"
        :label="t('Submission title')"
        :placeholder="t('Enter a title for your submission')"
      />
      <BaseTinyEditor
        v-model="text"
        editor-id="assignment-submission-text-editor"
        :title="t('Your answer')"
        :full-page="false"
      />
      <BaseButton
        :label="t('Submit')"
        type="primary"
        icon="send"
        :disabled="!metadataReady || submitting"
        @click="submitText"
      />
    </div>
    <div v-else-if="allowFile && !allowText">
      <p
        v-if="multipleFiles"
        class="text-gray-600"
      >
        {{ t("Select up to 10 files. Multiple files will be submitted together as one ZIP archive.") }}
      </p>
      <Dashboard
        v-if="metadataReady"
        :uppy="uppy"
        :props="{ width: '100%', height: 300, hideUploadButton: true, disabled: submitting }"
      />
      <BaseButton
        :label="t('Submit')"
        type="primary"
        icon="send"
        :disabled="!metadataReady || !fileCount || submitting"
        @click="submitFiles"
      />
    </div>
    <div
      v-else
      class="space-y-4"
    >
      <div class="border-b flex gap-4">
        <button
          v-if="allowText"
          :class="tabClass('text')"
          @click="activeTab = 'text'"
        >
          {{ t("Text") }}
        </button>
        <button
          v-if="allowFile"
          :class="tabClass('file')"
          @click="activeTab = 'file'"
        >
          {{ t("File") }}
        </button>
      </div>
      <div
        v-if="activeTab === 'text'"
        class="space-y-2"
      >
        <BaseInputText
          v-model="submissionTitle"
          :label="t('Submission title')"
          :placeholder="t('Enter a title for your submission')"
        />
        <BaseTinyEditor
          v-model="text"
          editor-id="assignment-submission-mixed-editor"
          :title="t('Your answer')"
          :full-page="false"
        />
      </div>
      <div
        v-else
        class="space-y-2"
      >
        <p
          v-if="multipleFiles"
          class="text-gray-600"
        >
          {{ t("Select up to 10 files. Multiple files will be submitted together as one ZIP archive.") }}
        </p>
        <Dashboard
          v-if="metadataReady"
          :uppy="uppy"
          :props="{ width: '100%', height: 200, hideUploadButton: true, disabled: submitting }"
        />
      </div>

      <BaseButton
        :label="t('Submit')"
        type="primary"
        icon="send"
        :disabled="!metadataReady || submitting || (activeTab === 'file' && !fileCount)"
        @click="submitMixed"
      />
    </div>
  </div>
</template>
<script setup>
import { ref, onMounted, onBeforeUnmount } from "vue"
import { useRoute, useRouter } from "vue-router"
import { getCourseContext } from "../../utils/courseContext"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import { Dashboard } from "@uppy/vue"
import Uppy from "@uppy/core"
import cStudentPublicationService from "../../services/cstudentpublication"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import { useUppyLocale } from "../../composables/uppyLocale"
const { t } = useI18n()
const { uppyLocale } = useUppyLocale()
const route = useRoute()
const router = useRouter()
const { cid, sid, gid } = getCourseContext()
const { showSuccessNotification, showErrorNotification } = useNotification()
const allowText = route.query.allowText === "1"
const allowFile = route.query.allowFile === "1"
const publicationId = Number(route.params.id)
const parentResourceNodeId = Number(route.params.node)
const publicationTitle = ref("")
const text = ref("")
const submissionTitle = ref("")
const activeTab = ref(allowText ? "text" : "file")
const allowedExtensions = ref([])
const endsOn = ref(null)
const metadataReady = ref(false)
const multipleFiles = ref(false)
const fileCount = ref(0)
const submitting = ref(false)
const returnQuery = () => ({
  ...route.query,
  cid,
  ...(sid && { sid }),
  ...(gid && { gid }),
})
function isDeadlinePassed() {
  if (!endsOn.value) return false
  const s = String(endsOn.value)
  return new Date() > new Date(s.includes("T") ? s : s.replace(" ", "T"))
}
onMounted(loadPublicationTitle)
async function loadPublicationTitle() {
  try {
    const data = await cStudentPublicationService.getPublication(publicationId, {
      cid,
      ...(sid && { sid }),
      ...(gid && { gid }),
    })
    publicationTitle.value = data.title
    submissionTitle.value = data.title

    if (data.extensions) {
      allowedExtensions.value = data.extensions
        .split(" ")
        .map((ext) => ext.trim().toLowerCase())
        .filter((ext) => ext.length > 0)
    }
    endsOn.value = data.assignment?.endsOn ?? null
    multipleFiles.value = data.assignment?.allowMultipleFiles === true
    uppy.setOptions({ restrictions: { maxNumberOfFiles: multipleFiles.value ? 10 : 1 } })
    metadataReady.value = true

    if (isDeadlinePassed()) {
      showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
      router.push({
        name: "AssignmentDetail",
        params: { id: publicationId, node: parentResourceNodeId },
        query: returnQuery(),
      })
    }
  } catch (e) {
    console.error("Error loading publication metadata", e)
  }
}
function isFileExtensionAllowed(filename) {
  if (allowedExtensions.value.length === 0) {
    return true
  }

  const fileExtension = filename.split(".").pop().toLowerCase()
  return allowedExtensions.value.includes(fileExtension)
}

const queryParams = new URLSearchParams({
  cid,
  ...(sid && { sid }),
  ...(gid && { gid }),
}).toString()
const uppy = new Uppy({
  restrictions: { maxNumberOfFiles: 1 },
  autoProceed: false,
  locale: uppyLocale.value,
  onBeforeFileAdded: (currentFile) => {
    if (!metadataReady.value || submitting.value) return false
    if (isDeadlinePassed()) {
      showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
      return false
    }
    if (currentFile.size === 0) {
      showErrorNotification(t("The selected file is empty."))
      return false
    }
    if (!isFileExtensionAllowed(currentFile.name)) {
      showErrorNotification(
        t("File type not allowed. Allowed extensions: {0}", [
          allowedExtensions.value.map((ext) => "." + ext).join(", "),
        ]),
      )
      return false
    }
    return true
  },
})
function updateFileCount() {
  fileCount.value = uppy.getFiles().length
}
uppy.on("file-added", updateFileCount)
uppy.on("file-removed", updateFileCount)
onBeforeUnmount(() => {
  uppy.destroy()
})

async function submitFiles() {
  if (!metadataReady.value || submitting.value || !fileCount.value) return
  if (isDeadlinePassed()) {
    return showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
  }
  const files = uppy.getFiles()
  const formData = new FormData()
  if (files.length === 1) {
    formData.append("uploadFile", files[0].data, files[0].name)
  } else {
    if (!multipleFiles.value) return
    for (const file of files) {
      formData.append("uploadFiles[]", file.data, file.name)
    }
    formData.append("uploadCount", String(files.length))
  }
  formData.append("title", files[0].name)
  formData.append("filetype", "file")
  formData.append("parentId", publicationId)
  formData.append("parentResourceNodeId", parentResourceNodeId)
  formData.append("resourceLinkList", JSON.stringify([{ visibility: 2 }]))
  submitting.value = true
  try {
    await cStudentPublicationService.uploadStudentAssignment(formData, queryParams)
    showSuccessNotification(t("File uploaded successfully"))
    goBack()
  } catch (e) {
    const detail = e?.response?.data?.detail
    showErrorNotification(typeof detail === "string" ? t(detail) : e)
  } finally {
    submitting.value = false
  }
}
async function submitText() {
  if (!metadataReady.value || submitting.value) return
  if (isDeadlinePassed()) {
    return showErrorNotification(t("The submission deadline has passed. You can no longer submit."))
  }
  if (!submissionTitle.value.trim() || !text.value.trim()) {
    return showErrorNotification(t("Please provide a title and some text"))
  }
  const formData = new FormData()
  formData.append("submissionFormat", "html")
  formData.append("title", submissionTitle.value.trim())
  formData.append("comment", text.value)
  formData.append("filetype", "file")
  formData.append("parentId", publicationId)
  formData.append("parentResourceNodeId", parentResourceNodeId)
  formData.append("resourceLinkList", JSON.stringify([{ visibility: 2 }]))
  submitting.value = true
  try {
    await cStudentPublicationService.uploadStudentAssignment(formData, queryParams)
    showSuccessNotification(t("Text submitted successfully"))
    router.push({
      name: "AssignmentDetail",
      params: { id: publicationId, node: parentResourceNodeId },
      query: returnQuery(),
    })
  } catch (e) {
    const detail = e?.response?.data?.detail
    showErrorNotification(typeof detail === "string" ? t(detail) : e)
  } finally {
    submitting.value = false
  }
}

function submitMixed() {
  if (activeTab.value === "text") {
    return submitText()
  }
  return submitFiles()
}
function goBack() {
  router.push({
    name: "AssignmentDetail",
    params: { id: publicationId, node: parentResourceNodeId },
    query: returnQuery(),
  })
}

function tabClass(tab) {
  return ["px-4 py-2 -mb-px", activeTab.value === tab ? "border-b-2 border-primary font-semibold" : "text-gray-600"]
}
</script>
