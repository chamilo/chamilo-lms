<template>
  <section
    v-if="formats.length || canManage"
    class="w-full min-w-0 space-y-3"
  >
    <BaseSelect
      v-if="formats.length"
      id="document-format"
      v-model="selectedId"
      :disabled="busy"
      :label="t('Format')"
      :options="options"
      name="document_format"
    />

    <details
      v-if="canManage"
      class="rounded border border-gray-300 p-3"
    >
      <summary class="cursor-pointer font-semibold">{{ t("Alternative formats") }}</summary>
      <div class="mt-3 space-y-3">
        <p class="text-sm text-gray-500">
          {{ t("Upload another version of this media file. The original file will be kept.") }}
        </p>
        <ul
          v-if="formats.length"
          class="divide-y divide-gray-200"
        >
          <li
            v-for="format in formats"
            :key="format.id"
            class="flex items-center gap-3 py-2"
          >
            <div class="min-w-0 flex-1">
              <p class="break-words font-medium">{{ format.label }}</p>
              <p class="break-words text-sm text-gray-500">{{ format.name }} · {{ formatSize(format.size) }}</p>
            </div>
            <BaseButton
              :disabled="busy"
              :label="t('Delete')"
              icon="delete"
              only-icon
              type="danger-text"
              size="small"
              @click="confirmDelete(format)"
            />
          </li>
        </ul>
        <BaseInputText
          id="document-format-label"
          v-model="label"
          :disabled="busy"
          :label="t('Format label')"
          maxlength="80"
          name="format_label"
        />
        <BaseFileUpload
          id="document-format-file"
          :key="uploadKey"
          :accept="acceptedExtensions"
          :label="t('Choose file')"
          name="format_file"
          @file-selected="file = $event"
        />
        <BaseButton
          :disabled="!file || !label.trim() || busy"
          :is-loading="busy"
          :label="t('Upload format')"
          icon="file-upload"
          type="success"
          @click="upload"
        />
      </div>
    </details>
  </section>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import prettyBytes from "pretty-bytes"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseFileUpload from "../basecomponents/BaseFileUpload.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import baseService from "../../services/baseService"

const props = defineProps({
  documentId: { type: Number, required: true },
})
const emit = defineEmits(["selection-change"])
const { t } = useI18n()
const route = useRoute()
const notification = useNotification()
const { requireConfirmation } = useConfirmation()
const source = ref(null)
const formats = ref([])
const canManage = ref(false)
const selectedId = ref(null)
const file = ref(null)
const label = ref("")
const busy = ref(false)
const uploadKey = ref(0)
let generation = 0

const endpoint = computed(() => `/r/documents/${props.documentId}/formats`)
const context = computed(() => ({
  cid: Number(route.query.cid) || 0,
  sid: Number(route.query.sid) || 0,
  gid: Number(route.query.gid) || 0,
}))
const options = computed(() =>
  source.value
    ? [
        { value: source.value.id, label: `${t("Original file")} · ${formatSize(source.value.size)}` },
        ...formats.value.map((format) => ({ value: format.id, label: `${format.label} · ${formatSize(format.size)}` })),
      ]
    : [],
)
const acceptedExtensions = computed(() => {
  const family = String(source.value?.mimeType || "").split("/")[0]
  return {
    image: ".jpg,.jpeg,.png,.gif,.webp",
    video: ".mp4,.m4v,.webm,.ogv",
    audio: ".mp3,.m4a,.mp4,.ogg,.oga,.opus,.wav,.flac,.webm",
  }[family] || ""
})

function formatSize(size) {
  return prettyBytes(Math.max(0, Number(size) || 0))
}

function clear() {
  source.value = null
  formats.value = []
  canManage.value = false
  selectedId.value = null
  label.value = ""
  file.value = null
  uploadKey.value++
  emit("selection-change", null)
}

async function load() {
  const currentGeneration = ++generation
  const result = await baseService.get(endpoint.value, context.value)
  if (generation !== currentGeneration) return
  source.value = result.source || null
  formats.value = Array.isArray(result.formats) ? result.formats : []
  canManage.value = result.canManage === true
  if (!options.value.some((option) => option.value === selectedId.value)) {
    selectedId.value = source.value?.id ?? null
  }
}

watch([() => props.documentId, context], async () => {
  ++generation
  clear()
  try {
    await load()
  } catch (error) {
    console.warn("[DocumentFormats] Unable to load alternative formats", error)
    notification.showErrorNotification(error)
  }
}, { immediate: true })

watch([selectedId, source, formats], () => {
  const selected = formats.value.find((format) => format.id === selectedId.value)
  // Do not change the normal document URL when no alternative is offered.
  emit("selection-change", selected || (formats.value.length ? source.value : null))
})

async function upload() {
  if (busy.value || !canManage.value || !file.value || !label.value.trim()) return
  const currentEndpoint = endpoint.value
  const currentContext = context.value
  busy.value = true
  try {
    const data = new FormData()
    data.append("file", file.value)
    data.append("label", label.value.trim())
    await baseService.post(currentEndpoint, data, {}, { params: currentContext })
    if (endpoint.value !== currentEndpoint || context.value !== currentContext) return
    file.value = null
    label.value = ""
    uploadKey.value++
    await load()
  } catch (error) {
    notification.showErrorNotification(error)
  } finally {
    busy.value = false
  }
}

function confirmDelete(format) {
  const currentEndpoint = endpoint.value
  const currentContext = context.value
  requireConfirmation({
    accept: async () => {
      if (busy.value || !canManage.value || currentEndpoint !== endpoint.value || currentContext !== context.value) return
      busy.value = true
      try {
        await baseService.delete(`${currentEndpoint}/${format.id}`, { params: currentContext })
        if (currentEndpoint === endpoint.value && currentContext === context.value) await load()
      } catch (error) {
        notification.showErrorNotification(error)
      } finally {
        busy.value = false
      }
    },
  })
}
</script>
