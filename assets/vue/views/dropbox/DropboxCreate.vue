<template>
  <div class="w-full">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Share a new file')"
      size="3"
    >
      <BaseButton
        :label="t('Back')"
        :route="returnRoute"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <div class="grid gap-8 lg:grid-cols-[1.6fr_1fr]">
      <!-- LEFT: files -->
      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Files')"
          size="4"
        />
        <div>
          <div class="uppy-wrap">
            <Dashboard
              v-if="uppy"
              :uppy="uppy"
              class="w-full"
              :props="{
                proudlyDisplayPoweredByUppy: false,
                showProgressDetails: true,
                hideUploadButton: true,
                height: 360,
                width: '100%',
                note: t('Drag & drop or browse to add files'),
              }"
            />
          </div>

          <div
            v-if="pickedFiles.length"
            class="mt-3"
          >
            <div class="mb-1 text-body-2 text-gray-90">{{ t("Selected files") }}</div>
            <ul class="divide-y divide-gray-25 text-body-2">
              <li
                v-for="f in pickedFiles"
                :key="f.name + ':' + f.size"
                class="flex items-center justify-between gap-3 py-1"
              >
                <div class="truncate">
                  <span class="font-medium">{{ f.name }}</span>
                  <span class="ms-2 text-gray-90">({{ humanSize(f.size) }})</span>
                </div>
                <BaseButton
                  :label="t('Remove')"
                  icon="delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  @click="removePicked(f)"
                />
              </li>
            </ul>
          </div>

          <small
            v-else
            :class="{ 'p-error': submitted }"
            class="mt-3 block"
          >
            {{ t("No file selected.") }}
          </small>
        </div>

        <div class="mt-6">
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Details')"
            size="4"
          />
          <div>
            <BaseInputText
              id="dbx-desc"
              :label="t('Description')"
              v-model="description"
              name="description"
            />

            <BaseAdvancedSettingsButton v-model="showAdvancedSettings">
              <ResourceLanguageSelector
                id="dropbox-language"
                v-model="selectedLanguage"
              />

              <BaseCheckbox
                id="overwrite"
                v-model="overwrite"
                :label="t('Overwrite previous versions of same document?')"
                name="overwrite"
              />
            </BaseAdvancedSettingsButton>
          </div>
        </div>
      </div>

      <!-- RIGHT: recipients + submit -->
      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Sharing')"
          size="4"
        />
        <BaseMultiSelect
          v-model="recipients"
          :error-text="recipientsError"
          :help-text="t('Tip: choose “— Just upload —” to store without sending to anyone.')"
          :is-invalid="'' !== recipientsError"
          :label="t('Recipients')"
          :options="recipientOptions"
          filter
          input-id="dbx-recipients"
          name="recipients"
          option-label="label"
          option-value="value"
          :show-toggle-all="false"
          show-required-marker
        />
        <div class="flex justify-end gap-2">
          <BaseButton
            :label="t('Cancel')"
            :route="returnRoute"
            icon="close"
            type="tertiary-alternative"
          />
          <BaseButton
            :is-loading="isUploading"
            :label="t('Upload')"
            icon="upload"
            type="success"
            @click="submit"
          />
        </div>

        <div
          v-if="isUploading"
          class="mt-2 text-end text-caption text-gray-90"
        >
          {{ t("Uploading... please keep this tab open.") }}
        </div>
      </div>
    </div>
  </div>
</template>

<script setup>
import { computed, markRaw, onBeforeUnmount, onMounted, ref, shallowRef } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Uppy from "@uppy/core"
import { Dashboard } from "@uppy/vue"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"

import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseAdvancedSettingsButton from "../../components/basecomponents/BaseAdvancedSettingsButton.vue"
import ResourceLanguageSelector from "../../components/resources/ResourceLanguageSelector.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

import service from "../../services/dropbox"
import { useUppyLocale } from "../../composables/uppyLocale"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { uppyLocale } = useUppyLocale()
const { showSuccessNotification, showErrorNotification } = useNotification()
const route = useRoute()
const router = useRouter()
const returnRouteName = computed(() => (route.query?.from === "received" ? "DropboxListReceived" : "DropboxListSent"))
const returnRoute = computed(() => ({ name: returnRouteName.value, params: route.params, query: route.query }))
const uppy = shallowRef(null)

const pickedFiles = ref([])
const description = ref("")
const overwrite = ref(false)
const selectedLanguage = ref("")
const showAdvancedSettings = ref(false)
const submitted = ref(false)
const isUploading = ref(false)

// recipients
const recipients = ref([])
const recipientOptions = ref([])
let syncPicked = null

onMounted(() => {
  uppy.value = markRaw(
    new Uppy({
      autoProceed: false,
      allowMultipleUploads: true,
      locale: uppyLocale.value,
      restrictions: { maxNumberOfFiles: null },
    }),
  )

  syncPicked = () => {
    const files = uppy.value?.getFiles?.() ?? []
    pickedFiles.value = files.map((f) => f.data)
  }
  uppy.value?.on?.("file-added", syncPicked)
  uppy.value?.on?.("file-removed", syncPicked)
})

onBeforeUnmount(() => {
  if (!uppy.value) return

  try {
    if (syncPicked) {
      uppy.value?.off?.("file-added", syncPicked)
      uppy.value?.off?.("file-removed", syncPicked)
    }
  } catch {
    // Ignore Uppy cleanup errors.
  }

  try {
    uppy.value.cancelAll()
  } catch {
    // Ignore Uppy cleanup errors.
  }
  try {
    uppy.value.reset()
  } catch {
    // Ignore Uppy cleanup errors.
  }

  try {
    uppy.value.close?.()
  } catch {
    // Ignore Uppy cleanup errors.
  }

  uppy.value = null
})

function removePicked(file) {
  // remove by id match in uppy store
  const list = uppy.value?.getFiles?.() ?? []
  const record = list.find((r) => r.data === file)
  if (record) uppy.value?.removeFile?.(record.id)
  else pickedFiles.value = pickedFiles.value.filter((f) => f !== file)
}

// utils
function humanSize(bytes) {
  const units = ["B", "KB", "MB", "GB", "TB"]
  const i = bytes > 0 ? Math.floor(Math.log(bytes) / Math.log(1024)) : 0
  return `${(bytes / Math.pow(1024, i)).toFixed(1)} ${units[i]}`
}

// normalization
function toTokens(value) {
  if (value == null) return []
  const arr = Array.isArray(value) ? value : [value]
  return arr
    .map((v) => {
      if (typeof v === "string") return v
      if (v && typeof v === "object") {
        if ("value" in v && typeof v.value === "string") return v.value
        if ("value" in v && typeof v.value === "number") return String(v.value)
        if ("id" in v) return String(v.id)
      }
      return null
    })
    .filter(Boolean)
}

const normalizedRecipientTokens = computed(() => toTokens(recipients.value))
const hasSelectedRecipient = computed(() => normalizedRecipientTokens.value.length > 0)
const hasMailingSelected = computed(() => normalizedRecipientTokens.value.includes("mailing"))
const hasMixedMailingRecipients = computed(() => hasMailingSelected.value && normalizedRecipientTokens.value.length > 1)
const hasValidRecipientSelection = computed(() => hasSelectedRecipient.value && !hasMixedMailingRecipients.value)
const recipientsError = computed(() => {
  if (!submitted.value || hasValidRecipientSelection.value) {
    return ""
  }

  return hasMixedMailingRecipients.value
    ? t("Mailing cannot be combined with other recipients.")
    : t("Please select at least one recipient (“— Just upload —” or any user)")
})
const canSubmit = computed(() => pickedFiles.value.length > 0 && hasValidRecipientSelection.value)

// Show actionable explanations for known quota failures instead of an HTTP status.
function getUploadFailureMessage(error) {
  const data = error?.response?.data
  const detail = [data?.detail, data?.["hydra:description"], data?.error, data?.message].find(
    (value) => typeof value === "string" && value.trim(),
  )

  if (error?.response?.status === 400) {
    if (detail?.includes("Dropbox user storage quota exceeded.")) {
      return t(
        "Your Dropbox storage quota has been reached. Delete some sent files or contact an administrator to increase the limit.",
      )
    }
    if (detail?.includes("Dropbox course storage quota exceeded.")) {
      return t(
        "The Dropbox storage quota for this course has been reached. Delete some sent files or contact a teacher or administrator.",
      )
    }
    if (detail?.includes("Dropbox maximum file size exceeded.")) {
      return t("This file exceeds the maximum size allowed for Dropbox. Choose a smaller file.")
    }
  }

  // Preserve other useful client-error explanations, but never show a raw
  // server exception (5xx) or an unhelpful Axios status as the message.
  if (error?.response?.status >= 400 && error?.response?.status < 500 && detail) {
    return detail
  }
  return null
}

// submit
async function submit() {
  submitted.value = true
  if (!canSubmit.value || isUploading.value) {
    return
  }

  isUploading.value = true
  try {
    const tokens = normalizedRecipientTokens.value
    const context = {
      cid: Number(new URLSearchParams(window.location.search).get("cid") || 0),
      sid: Number(new URLSearchParams(window.location.search).get("sid") || 0),
      gid: Number(new URLSearchParams(window.location.search).get("gid") || 0),
    }

    for (const file of pickedFiles.value) {
      await service.uploadFile({
        file,
        description: description.value,
        overwrite: overwrite.value,
        recipients: tokens,
        area: "sent",
        context,
        language: selectedLanguage.value,
      })
    }

    showSuccessNotification(t("File upload succeeded!"))
    // Reset minimal state
    description.value = ""
    overwrite.value = false
    selectedLanguage.value = ""
    recipients.value = []
    try {
      uppy.value?.reset?.()
    } catch {
      // Ignore a reset failure after the upload succeeds.
    }
    pickedFiles.value = []

    // Navigate back to list (sent)
    router.push(returnRoute.value)
  } catch (e) {
    console.error(e)
    showErrorNotification(getUploadFailureMessage(e) || e)
  } finally {
    isUploading.value = false
  }
}

// initial data
onMounted(async () => {
  recipientOptions.value = await service.listRecipients()
})
</script>
