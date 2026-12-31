<template>
  <div class="space-y-8">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Add file variation')"
    >
      <BaseButton
        :label="t('Back to Documents')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goBack"
      />
    </SectionHeader>

    <section v-if="originalFile">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Original file')"
        size="3"
      />
      <p>
        <strong>{{ t("Title:") }}</strong> {{ originalFile.originalName }}
      </p>
      <p>
        <strong>{{ t("Format:") }}</strong> {{ originalFile.mimeType }}
      </p>
      <p>
        <strong>{{ t("Size:") }}</strong> {{ prettyBytes(originalFile.size) }}
      </p>
    </section>

    <div>
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Upload new variation')"
        size="3"
      />

      <form
        @submit.prevent="uploadVariation"
        class="flex flex-col space-y-4"
      >
        <div class="grid grid-cols-1 md:grid-cols-2 gap-4">
          <BaseFileUpload
            @file-selected="onFileSelected"
            :label="t('Choose file')"
            accept=".pdf,.html,.docx,.mp4"
            required
            class="w-full"
          />

          <BaseSelect
            id="variation-access-url"
            v-model="selectedAccessUrl"
            :label="t('URL')"
            :options="accessUrls"
            name="access_url"
            option-label="url"
            option-value="id"
          />
        </div>

        <BaseAdvancedSettingsButton
          v-if="showResourceLanguageAdvancedSettings"
          v-model="showAdvancedSettings"
        >
          <ResourceLanguageSelector v-model="selectedLanguage" />
        </BaseAdvancedSettingsButton>

        <div class="flex justify-end">
          <BaseButton
            :label="t('Upload')"
            icon="file-upload"
            type="success"
            :disabled="!file"
            @click="uploadVariant(file, originalFile?.resourceNode?.id, selectedAccessUrl)"
          />
        </div>
      </form>
    </div>

    <div>
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Current variations')"
        size="3"
      />
      <BaseTable :values="variations">
        <Column
          field="title"
          :header="t('Title')"
        />
        <Column
          field="mimeType"
          :header="t('Format')"
        />
        <Column
          field="size"
          :header="t('Size')"
        >
          <template #body="slotProps">
            {{ prettyBytes(slotProps.data.size) }}
          </template>
        </Column>
        <Column
          field="updatedAt"
          :header="t('Updated at')"
        >
          <template #body="slotProps">
            {{ numericDatetime(slotProps.data.updatedAt) }}
          </template>
        </Column>
        <Column
          field="url"
          :header="t('URL')"
        >
          <template #body="slotProps">
            <video
              v-if="slotProps.data.mimeType.startsWith('video/')"
              controls
              class="max-w-xs"
            >
              <source :src="slotProps.data.path" />
            </video>
            <BaseAppLink
              v-else
              :url="slotProps.data.path"
              target="_blank"
              class="table-link"
            >
              {{ t("View") }}
            </BaseAppLink>
          </template>
        </Column>
        <Column
          field="creator"
          :header="t('Creator')"
        />
        <Column
          field="accessUrl"
          :header="t('Associated URL')"
        >
          <template #body="slotProps">
            <span>
              {{ slotProps.data.url ? slotProps.data.url : t("Default (No URL)") }}
            </span>
          </template>
        </Column>
        <Column>
          <template #header>{{ t("Actions") }}</template>
          <template #body="slotProps">
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmDeleteVariant(slotProps.data.id)"
            />
          </template>
        </Column>
      </BaseTable>
    </div>
  </div>
</template>

<script setup>
import { ref, onMounted, computed } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import resourceFileService from "../../services/resourceFileService"
import { findAll as findAllAccessUrls } from "../../services/accessurlService"
import Column from "primevue/column"
import BaseAdvancedSettingsButton from "../../components/basecomponents/BaseAdvancedSettingsButton.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import ResourceLanguageSelector from "../../components/resources/ResourceLanguageSelector.vue"
import prettyBytes from "pretty-bytes"
import { getCourseContext } from "../../utils/courseContext"
import { useSecurityStore } from "../../store/securityStore"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import { useResourceLanguageVisibility } from "../../composables/useResourceLanguageVisibility"

const securityStore = useSecurityStore()
const route = useRoute()
const router = useRouter()
const { t } = useI18n()
const { showErrorNotification } = useNotification()
const { requireConfirmation } = useConfirmation()
const { numericDatetime } = useFormatDate()
const { resourceLanguageEnabled } = useResourceLanguageVisibility()
const { cid, sid, gid } = getCourseContext()
const file = ref(null)
const variations = ref([])
const originalFile = ref(null)
const resourceFileId = route.params.resourceFileId
const selectedAccessUrl = ref(null)
const showAdvancedSettings = ref(false)

function isResourceLanguageActive(language) {
  if (!language || "object" !== typeof language) {
    return false
  }

  if ("available" in language) {
    return true === language.available || 1 === language.available || "1" === language.available
  }

  if ("isAvailable" in language) {
    return true === language.isAvailable || 1 === language.isAvailable || "1" === language.isAvailable
  }

  if ("enabled" in language) {
    return true === language.enabled || 1 === language.enabled || "1" === language.enabled
  }

  return true
}

const showResourceLanguageAdvancedSettings = computed(() => {
  const languages = Array.isArray(window.languages) ? window.languages : []

  return resourceLanguageEnabled.value && languages.filter(isResourceLanguageActive).length > 1
})
const selectedLanguage = ref("")

function normalizeLanguageIso(value) {
  const raw = String(value || "").trim()
  if (!raw) {
    return ""
  }

  const normalizedRaw = raw.replace("-", "_").toLowerCase()
  const languages = Array.isArray(window.languages) ? window.languages : []
  const exact = languages.find((language) => {
    const candidates = [
      language?.isocode,
      language?.isoCode,
      language?.englishName,
      language?.english_name,
      language?.originalName,
      language?.original_name,
    ]

    return candidates.some(
      (candidate) =>
        String(candidate || "")
          .replace("-", "_")
          .toLowerCase() === normalizedRaw,
    )
  })

  if (exact) {
    return String(exact.isocode || exact.isoCode || "")
  }

  const shortCode = normalizedRaw.split("_")[0]
  const byShortCode = languages.find((language) => {
    const code = String(language?.isocode || language?.isoCode || "")
      .replace("-", "_")
      .toLowerCase()

    return code === shortCode || code.startsWith(`${shortCode}_`)
  })

  return String(byShortCode?.isocode || byShortCode?.isoCode || "")
}

async function applyDefaultLanguageFromContext() {
  if (selectedLanguage.value) {
    return
  }

  let defaultLanguage = ""

  if (cid) {
    try {
      const response = await fetch(`/api/courses/${cid}?cid=${cid}&sid=${sid}&gid=${gid}`, {
        credentials: "same-origin",
        headers: { Accept: "application/json" },
      })

      if (response.ok) {
        const data = await response.json()
        defaultLanguage = normalizeLanguageIso(data?.courseLanguage || data?.course_language || data?.language)
      }
    } catch (error) {
      console.warn("[DocumentsAddVariation] Failed to load course language.", error)
    }
  }

  if (!defaultLanguage) {
    defaultLanguage = normalizeLanguageIso(securityStore.user?.locale)
  }

  if (defaultLanguage && !selectedLanguage.value) {
    selectedLanguage.value = defaultLanguage
  }
}
const accessUrls = ref([])
const isAdmin = computed(() => securityStore.isAdmin)

onMounted(async () => {
  if (!isAdmin.value) {
    await router.push({ name: "DocumentsList" })
    return
  }

  await fetchOriginalFile()
  await fetchVariations()
  await fetchAccessUrls()
  await applyDefaultLanguageFromContext()
})

async function fetchVariations() {
  if (!originalFile.value?.resourceNode?.id) {
    console.error("ResourceNodeId is undefined. Cannot fetch variations.")
    return
  }

  try {
    const resourceNodeId = originalFile.value.resourceNode.id
    variations.value = await resourceFileService.getVariants(resourceNodeId)
  } catch (error) {
    console.error("Error fetching variations:", error)
    showErrorNotification(error)
  }
}

async function fetchAccessUrls() {
  try {
    const items = await findAllAccessUrls()
    if (Array.isArray(items)) {
      const currentAccessUrlId = window.access_url_id

      accessUrls.value = items.filter((url) => url.id !== currentAccessUrlId)
    } else {
      accessUrls.value = []
    }
  } catch (error) {
    console.error("Error fetching access URLs:", error)
    showErrorNotification(error)
    accessUrls.value = []
  }
}

async function fetchOriginalFile() {
  try {
    originalFile.value = await resourceFileService.findById(resourceFileId)
  } catch (error) {
    console.error("Error fetching original file:", error)
    showErrorNotification(error)
  }
}

async function uploadVariant(file, resourceNodeId, accessUrlId) {
  if (!resourceNodeId) {
    console.error("ResourceNodeId is undefined. Check originalFile:", originalFile.value)
    return
  }

  const formData = new FormData()
  formData.append("file", file)
  formData.append("resourceNodeId", resourceNodeId)
  if (accessUrlId) {
    formData.append("accessUrlId", accessUrlId)
  }

  formData.append("language", selectedLanguage.value)

  try {
    const data = await resourceFileService.addVariant(formData)
    console.log("Variant uploaded or updated successfully:", data)

    await fetchVariations()
    file.value = null
    selectedAccessUrl.value = null
    selectedLanguage.value = ""
  } catch (error) {
    console.error("Error uploading variant:", error)
    showErrorNotification(error)
  }
}

/**
 * Asks for confirmation before a variation is deleted.
 *
 * @param {number} variantId
 */
function confirmDeleteVariant(variantId) {
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: () => deleteVariant(variantId),
  })
}

async function deleteVariant(variantId) {
  try {
    await resourceFileService.deleteVariant(variantId)
    console.log("Variant deleted successfully.")
    await fetchVariations()
  } catch (error) {
    console.error("Error deleting variant:", error)
    showErrorNotification(error)
  }
}

function onFileSelected(selectedFile) {
  file.value = selectedFile
}

function goBack() {
  let queryParams = { cid, sid, gid }
  router.push({ name: "DocumentsList", params: { node: route.params.node }, query: queryParams })
}
</script>
