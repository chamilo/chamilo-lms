<template>
  <DataTable
    :loading="isLoading"
    :value="items"
    data-key="id"
    responsive-layout="scroll"
    size="small"
  >
    <template #empty>{{ isLoading ? "" : t("No data available") }}</template>
    <Column :header="t('Version')">
      <template #body="{ data }">
        {{ data.version }}
        <span
          v-if="data.current"
          class="ms-2 rounded-full bg-gray-15 px-2 py-1 text-tiny"
        >
          {{ t("Current version") }}
        </span>
      </template>
    </Column>
    <Column :header="t('Action')">
      <template #body="{ data }">{{ operationLabel(data.operation) }}</template>
    </Column>
    <Column :header="t('User')">
      <template #body="{ data }">{{ data.author || "-" }}</template>
    </Column>
    <Column :header="t('Date')">
      <template #body="{ data }">{{ abbreviatedDatetime(data.createdAt) }}</template>
    </Column>
    <Column>
      <template #body="{ data }">
        <div class="flex flex-row justify-end gap-2">
          <BaseButton
            :disabled="!data.available || isBusy"
            :title="t('View')"
            icon="eye-on"
            size="small"
            type="primary-text"
            @click="openVersion(data)"
          />
          <BaseButton
            v-if="data.restorable"
            :disabled="isBusy"
            :title="t('Restore')"
            icon="restore"
            size="small"
            type="secondary-text"
            @click="restoreFromList(data)"
          />
        </div>
      </template>
    </Column>
  </DataTable>

  <div
    v-if="items.length < totalItems"
    class="mt-2 text-center"
  >
    <BaseButton
      :disabled="isLoading"
      :label="t('Load more')"
      icon="arrow-down"
      size="small"
      type="primary-text"
      @click="load(page + 1)"
    />
  </div>

  <BaseDialog
    v-model:is-visible="isDialogVisible"
    :close-label="t('Close')"
    :style="{ width: '90vw' }"
    :title="opened ? `${opened.title} - ${t('Version')} ${opened.version}` : ''"
  >
    <div
      v-if="opened"
      class="space-y-6"
    >
      <section
        v-for="field in opened.fields"
        :key="field.name"
      >
        <h3
          v-if="opened.fields.length > 1"
          class="mb-2 text-body-1 font-semibold"
        >
          {{ fieldLabel(field.name) }}
        </h3>
        <div
          :class="{ 'lg:grid-cols-2': !opened.current }"
          class="grid gap-4"
        >
          <div
            v-for="panel in panels(field)"
            :key="panel.title"
          >
            <p class="mb-1 text-body-2 text-gray-90">{{ panel.title }}</p>
            <!-- No scripts: this is stored content shown inside the page of the teacher. -->
            <iframe
              v-if="field.html"
              :class="opened.fields.length > 1 ? 'h-[35vh]' : 'h-[60vh]'"
              :srcdoc="panel.value"
              :title="panel.title"
              class="w-full rounded border border-gray-25 bg-white"
              sandbox="allow-same-origin"
            />
            <p
              v-else
              class="break-words rounded border border-gray-25 bg-white p-2"
            >
              {{ panel.value || "-" }}
            </p>
          </div>
        </div>
      </section>
    </div>
    <template #footer>
      <BaseButton
        v-if="opened?.restorable"
        :disabled="isBusy"
        :label="t('Restore')"
        icon="restore"
        type="secondary"
        @click="confirmRestore(opened)"
      />
    </template>
  </BaseDialog>
</template>

<script setup>
import { ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import DataTable from "primevue/datatable"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseDialog from "../basecomponents/BaseDialog.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import resourceHistoryService from "../../services/resourceHistoryService"

const ITEMS_PER_PAGE = 20

const props = defineProps({
  /** Resource node. */
  nodeId: { type: Number, required: true },
  /** Course context: cid, sid and gid. */
  context: { type: Object, required: true },
})
const emit = defineEmits(["loaded", "restored"])

const { t } = useI18n()
const { showSuccessNotification, showErrorNotification } = useNotification()
const { requireConfirmation } = useConfirmation()
const { abbreviatedDatetime } = useFormatDate()

const items = ref([])
const totalItems = ref(0)
const page = ref(1)
const isLoading = ref(false)
const isBusy = ref(false)
const isDialogVisible = ref(false)
const opened = ref(null)

function panels(field) {
  const version = { title: `${t("Version")} ${opened.value.version}`, value: field.content }

  return opened.value.current ? [version] : [version, { title: t("Current version"), value: field.currentContent }]
}

function fieldLabel(name) {
  return { title: t("Title"), url: t("URL") }[name] ?? t("Content")
}

function operationLabel(operation) {
  return (
    { baseline: t("Initial content"), restore: t("Restored"), replace: t("File replaced") }[operation] ?? t("Edited")
  )
}

/** The first page starts the list again; the next ones are added to it. */
async function load(newPage) {
  isLoading.value = true
  try {
    const data = await resourceHistoryService.versions(props.context, props.nodeId, {
      page: newPage,
      itemsPerPage: ITEMS_PER_PAGE,
    })
    items.value = 1 === newPage ? data.items : [...items.value, ...data.items]
    totalItems.value = data.totalItems
    page.value = newPage
    emit("loaded", data)
  } catch {
    showErrorNotification(t("An error occurred"))
  } finally {
    isLoading.value = false
  }
}

/** Load a version with the content it would replace. */
async function fetchVersion(item) {
  isBusy.value = true
  try {
    return { ...item, ...(await resourceHistoryService.view(props.context, item.id)) }
  } catch {
    showErrorNotification(t("An error occurred"))

    return null
  } finally {
    isBusy.value = false
  }
}

async function openVersion(item) {
  opened.value = await fetchVersion(item)
  isDialogVisible.value = null !== opened.value
}

async function restoreFromList(item) {
  const version = await fetchVersion(item)
  if (version) {
    confirmRestore(version)
  }
}

function confirmRestore(version) {
  requireConfirmation({
    title: `${t("Restore")}: ${version.title} - ${t("Version")} ${version.version}`,
    message: t("This version will be restored. The current content stays in the history."),
    accept: () => restore(version),
  })
}

async function restore(version) {
  isBusy.value = true
  try {
    await resourceHistoryService.restore(props.context, version.id, version.currentSha256)
    isDialogVisible.value = false
    showSuccessNotification(t("Restored"))
    await load(1)
    emit("restored")
  } catch (error) {
    showErrorNotification(
      409 === error?.response?.status
        ? t("The content has changed. Reload the page and try again.")
        : t("An error occurred"),
    )
  } finally {
    isBusy.value = false
  }
}

watch(
  () => props.nodeId,
  () => load(1),
  { immediate: true },
)
</script>
