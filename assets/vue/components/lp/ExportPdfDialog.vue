<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import lpService from "../../services/lpService"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"
import BaseDialog from "../basecomponents/BaseDialog.vue"

const { t } = useI18n()
const { showErrorNotification } = useNotification()

const props = defineProps({
  show: { type: Boolean, default: false },
  lpId: { type: Number, required: true },
  cid: { type: [Number, String], default: 0 },
  sid: { type: [Number, String], default: 0 },
  gid: { type: [Number, String], default: 0 },
})

const emit = defineEmits(["close"])

const loading = ref(false)
const loadFailed = ref(false)
const items = ref([])
const selected = ref([])

const isVisible = computed({
  get: () => props.show,
  set: (visible) => {
    if (!visible) emit("close")
  },
})
const selectedCount = computed(() => selected.value.length)
const allSelected = computed(() => items.value.length > 0 && selectedCount.value === items.value.length)
const noneAvailable = computed(() => !loading.value && !loadFailed.value && items.value.length === 0)

function toggleAll() {
  if (allSelected.value) {
    selected.value = []
  } else {
    selected.value = items.value.map((i) => i.id)
  }
}

async function fetchExportables() {
  loading.value = true
  loadFailed.value = false
  items.value = []
  selected.value = []

  try {
    const data = await lpService.getContentPdfItems(props.lpId, {
      cid: Number(props.cid || 0),
      sid: Number(props.sid || 0),
      gid: Number(props.gid || 0),
    })

    const arr = Array.isArray(data?.items) ? data.items : []
    const norm = arr
      .map((x) => ({ id: Number(x.id ?? x.iid ?? 0), title: String(x.title ?? "") }))
      .filter((x) => x.id > 0)

    items.value = norm
    selected.value = norm.map((i) => i.id)
  } catch (e) {
    console.error("[ExportPdfDialog] fetchExportables error:", e)
    loadFailed.value = true
    showErrorNotification(t("Could not load exportable items."))
  } finally {
    loading.value = false
  }
}

function exportNow() {
  if (selected.value.length === 0) return
  window.location.href = lpService.buildContentPdfUrl(
    props.lpId,
    {
      cid: Number(props.cid || 0),
      sid: Number(props.sid || 0),
      gid: Number(props.gid || 0),
    },
    selected.value,
  )
  emit("close")
}

watch(
  () => props.show,
  (open) => {
    if (open) fetchExportables()
  },
)
onMounted(() => {
  if (props.show) fetchExportables()
})
</script>

<template>
  <BaseDialog
    v-model:is-visible="isVisible"
    :style="{ width: '36rem' }"
    :title="t('Export to PDF')"
  >
    <p v-if="loading">{{ t("Loading...") }}</p>
    <p v-else-if="noneAvailable">{{ t("No exportable items found.") }}</p>
    <template v-else-if="!loadFailed">
      <div class="mb-4 flex items-center justify-between gap-4">
        <span class="text-body-2 text-gray-90">{{ t("Select which items to include in the PDF") }}</span>
        <BaseButton
          :label="allSelected ? t('Unselect all') : t('Select all')"
          size="small"
          type="tertiary-alternative"
          @click="toggleAll"
        />
      </div>

      <BaseCheckbox
        v-for="item in items"
        :id="`lp-export-pdf-item-${item.id}`"
        :key="item.id"
        v-model="selected"
        :label="item.title || `#${item.id}`"
        :value="item.id"
        name="items[]"
      />
    </template>

    <template #footer>
      <BaseButton
        :disabled="selectedCount === 0 || loading"
        :label="`${t('Export')} (${selectedCount})`"
        icon="file-pdf"
        type="primary"
        @click="exportNow"
      />
    </template>
  </BaseDialog>
</template>
