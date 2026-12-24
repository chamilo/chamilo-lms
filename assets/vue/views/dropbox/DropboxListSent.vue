<template>
  <div>
    <SectionHeader
      :show-student-view-button="false"
      :title="categoryId !== 0 && currentCat ? currentCat.title : t('Sent')"
      size="3"
    >
      <BaseButton
        v-if="categoryId !== 0"
        :label="t('Up')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goRoot"
      />
      <BaseButton
        v-if="categoryId !== 0"
        :label="t('Download as ZIP')"
        icon="download"
        only-icon
        type="primary-text"
        @click="downloadCategoryZip(categoryId)"
      />
      <BaseButton
        :label="t('New folder')"
        icon="folder-plus"
        only-icon
        type="success-text"
        @click="openCreateFolder('sent')"
      />
      <BaseButton
        :label="t('Share a new file')"
        :route="{ name: 'DropboxCreate', params: $route.params, query: $route.query }"
        icon="upload"
        type="success"
      />
    </SectionHeader>

    <BaseTable
      :values="rowsForTable"
      data-key="rowId"
      v-model:selectedItems="selected"
      :text-for-empty="t('No data available')"
    >
      <template #header>
        <div class="flex flex-wrap items-center gap-2">
          <BaseButton
            type="tertiary-text"
            size="small"
            :label="t('Select all')"
            icon="check"
            @click="selectAll"
          />
          <BaseButton
            type="tertiary-text"
            size="small"
            :label="t('Unselect all')"
            icon="close"
            @click="clearAll"
          />
          <div class="w-56">
            <BaseSelect
              id="dropbox-bulk-action"
              v-model="bulk"
              :label="t('Choose an action')"
              :options="bulkOptions"
              name="bulk_action"
            />
          </div>
          <BaseButton
            type="primary-text"
            size="small"
            :disabled="!selectedFiles.length || !bulk"
            :label="t('Apply')"
            icon="confirm"
            @click="runBulk"
          />
        </div>
      </template>

      <Column
        selectionMode="multiple"
        headerStyle="width:3.2rem"
      />
      <Column
        :header="t('Type')"
        bodyClass="text-center"
        headerStyle="width:4rem"
      >
        <template #body="{ data }">
          <i
            v-if="data.kind === 'folder'"
            :class="chamiloIconToClass['folder-generic']"
          ></i>
          <i
            v-else
            :class="chamiloIconToClass['file-generic']"
          ></i>
        </template>
      </Column>

      <Column :header="t('Sent')">
        <template #body="{ data }">
          <template v-if="data.kind === 'folder'">
            <BaseButton
              :label="data.title"
              icon="folder-generic"
              size="small"
              type="primary-text"
              @click="enterCat(data.catId)"
            />
          </template>
          <template v-else>
            <BaseAppLink
              class="me-2 inline-flex items-center"
              :title="t('Download')"
              :url="downloadUrl(data.id)"
              target="_blank"
              rel="noopener"
            >
              <i :class="chamiloIconToClass['download']"></i>
            </BaseAppLink>
            <span class="font-semibold">{{ data.title }}</span>
            <div
              v-if="data.description"
              class="text-caption text-gray-90"
            >
              {{ data.description }}
            </div>
          </template>
        </template>
      </Column>

      <Column
        field="sizeHuman"
        :header="t('Size')"
        headerStyle="width:8rem"
      >
        <template #body="{ data }">
          <span v-if="data.kind === 'file'">{{ data.sizeHuman }}</span>
        </template>
      </Column>

      <Column
        :header="t('Visible to')"
        headerStyle="width:18rem"
      >
        <template #body="{ data }">
          <span v-if="data.kind === 'file'">
            {{
              Array.isArray(data.recipients)
                ? data.recipients
                    .map((r) => (typeof r === "string" ? r : r?.name))
                    .filter(Boolean)
                    .join(", ")
                : typeof data.recipients === "string"
                  ? data.recipients
                  : ""
            }}
          </span>
        </template>
      </Column>

      <Column
        field="lastUploadAgo"
        :header="t('Latest sent on')"
        headerStyle="width:12rem"
      >
        <template #body="{ data }">
          <span v-if="data.kind === 'file'">{{ data.lastUploadAgo }}</span>
        </template>
      </Column>

      <Column
        :header="t('Actions')"
        headerStyle="width:16rem"
        bodyClass="text-end"
      >
        <template #body="{ data }">
          <!-- Folder actions -->
          <template v-if="data.kind === 'folder'">
            <BaseButton
              :label="t('Download as ZIP')"
              icon="download"
              only-icon
              size="small"
              type="primary-text"
              @click="downloadCategoryZip(data.catId)"
            />
            <BaseButton
              :label="t('Rename')"
              icon="pencil"
              only-icon
              size="small"
              type="secondary-text"
              @click="openRenameFolder(data)"
            />
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="deleteFolder(data)"
            />
          </template>

          <!-- File actions -->
          <template v-else>
            <BaseButton
              :label="t('Feedback')"
              icon="comment"
              only-icon
              size="small"
              type="primary-text"
              @click.stop="openFeedback(data)"
            />
            <BaseButton
              :label="t('Update')"
              icon="file-upload"
              only-icon
              size="small"
              type="secondary-text"
              @click.stop="openUpdate(data)"
            />
            <BaseButton
              :label="t('Move')"
              icon="file-swap"
              only-icon
              size="small"
              type="secondary-text"
              @click.stop="openMove(data)"
            />
            <BaseButton
              :label="t('Download')"
              :to-url="downloadUrl(data.id)"
              icon="download"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="remove([data.id])"
            />
          </template>
        </template>
      </Column>
    </BaseTable>

    <DropboxUpdateDialog
      v-if="updateFileRef"
      v-model:isVisible="showUpdate"
      :file-id="updateFileRef.id"
      :file-title="updateFileRef.title"
      @updated="load"
    />

    <!-- Move dialog -->
    <DropboxMoveDialog
      v-if="moveFileRef"
      v-model:isVisible="showMove"
      :file-id="moveFileRef.id"
      :file-title="moveFileRef.title"
      area="sent"
      :current-category-id="categoryId"
      @moved="onMoved"
    />

    <!-- Create folder -->
    <BaseDialog
      v-model:isVisible="showCatDialog"
      :title="t('New folder')"
      header-icon="folder-plus"
    >
      <BaseInputText
        id="catName"
        :label="t('Folder name')"
        v-model="catName"
        :form-submitted="submitted"
        :error-text="t('This field is required')"
        :is-invalid="submitted && !catName.trim()"
        name="folder_name"
      />
      <template #footer>
        <BaseButton
          type="success"
          :label="t('Create folder')"
          icon="save"
          @click="saveCategory"
        />
      </template>
    </BaseDialog>

    <!-- Rename folder -->
    <BaseDialog
      v-model:isVisible="showRenameDialog"
      :title="t('Rename folder')"
      header-icon="pencil"
    >
      <BaseInputText
        id="catRename"
        :label="t('New name')"
        v-model="renameName"
        :form-submitted="renameSubmitted"
        :error-text="t('This field is required')"
        :is-invalid="renameSubmitted && !renameName.trim()"
        name="folder_name"
      />
      <template #footer>
        <BaseButton
          type="success"
          :label="t('Save')"
          icon="save"
          @click="saveRename"
        />
      </template>
    </BaseDialog>

    <!-- Feedback dialog -->
    <DropboxFeedbackDialog
      v-if="feedbackFile"
      v-model:isVisible="showFeedback"
      :file-id="feedbackFile.id"
      :file-title="feedbackFile.title"
      @submitted="onFeedbackSubmitted"
    />
  </div>
</template>

<script setup>
import { ref, computed, onMounted, watch } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import { useConfirmation } from "../../composables/useConfirmation"
import service from "../../services/dropbox"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import { chamiloIconToClass } from "../../components/basecomponents/ChamiloIcons"
import DropboxFeedbackDialog from "./DropboxFeedbackDialog.vue"
import DropboxUpdateDialog from "./DropboxUpdateDialog.vue"
import DropboxMoveDialog from "./DropboxMoveDialog.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()

const categoryId = ref(0)
const items = ref([])
const cats = ref([])
const selected = ref([])
const bulk = ref(null)

const showCatDialog = ref(false)
const catName = ref("")
const submitted = ref(false)

const showRenameDialog = ref(false)
const renameName = ref("")
const renameTarget = ref(null)
const renameSubmitted = ref(false)

const currentCat = computed(() => cats.value.find((c) => c.id === categoryId.value))
const selectedFiles = computed(() => selected.value.filter((r) => r.kind === "file"))

const bulkOptions = computed(() => [
  { label: t("Delete"), value: "delete" },
  { label: t("Download"), value: "download" },
  ...cats.value.filter((c) => c.id !== 0).map((c) => ({ label: `${t("Move")} → ${c.title}`, value: `move:${c.id}` })),
])

async function load() {
  cats.value = await service.listCategories({ area: "sent" })
  items.value = await service.listFiles({ area: "sent", categoryId: categoryId.value })
}
onMounted(load)

const rowsForTable = computed(() => {
  const rows = []
  if (categoryId.value === 0) {
    for (const c of cats.value || []) {
      if (!c || c.id === 0) continue
      rows.push({ rowId: `cat:${c.id}`, kind: "folder", catId: c.id, title: c.title })
    }
  }
  for (const f of items.value || []) {
    rows.push({ rowId: `file:${f.id}`, kind: "file", ...f })
  }
  return rows
})

function enterCat(id) {
  categoryId.value = id
  selected.value = []
  load()
}
function goRoot() {
  enterCat(0)
}

function selectAll() {
  selected.value = rowsForTable.value.filter((r) => r.kind === "file")
}
function clearAll() {
  selected.value = []
}

async function remove(ids) {
  await service.deleteFiles(ids, "sent")
  await load()
}

async function runBulk() {
  if (!bulk.value) return
  const filesOnly = selectedFiles.value
  if (!filesOnly.length) return

  if (bulk.value === "delete") {
    await remove(filesOnly.map((s) => s.id))
  } else if (bulk.value === "download") {
    filesOnly.forEach((f) => window.open(downloadUrl(f.id), "_blank"))
  } else if (bulk.value.startsWith("move:")) {
    const target = Number(bulk.value.split(":")[1])
    for (const row of filesOnly) {
      await service.moveFile({ id: row.id, targetCatId: target, area: "sent" })
    }
  }
  selected.value = []
  bulk.value = null
  await load()
}

// Folder create/rename/delete
function openCreateFolder() {
  showCatDialog.value = true
}
function closeCatDialog() {
  showCatDialog.value = false
}
watch(showCatDialog, (v) => {
  if (!v) {
    catName.value = ""
    submitted.value = false
  }
})
async function saveCategory() {
  submitted.value = true
  if (!catName.value.trim()) return
  await service.createCategory({ title: catName.value.trim(), area: "sent" })
  closeCatDialog()
  await load()
}

function openRenameFolder(row) {
  renameTarget.value = row
  renameName.value = row?.title || ""
  showRenameDialog.value = true
}
function closeRenameDialog() {
  showRenameDialog.value = false
}
watch(showRenameDialog, (v) => {
  if (!v) {
    renameName.value = ""
    renameTarget.value = null
    renameSubmitted.value = false
  }
})
async function saveRename() {
  renameSubmitted.value = true
  if (!renameName.value.trim() || !renameTarget.value) return
  await service.renameCategory({ id: renameTarget.value.catId, title: renameName.value.trim(), area: "sent" })
  closeRenameDialog()
  await load()
}
/**
 * Asks for confirmation, then deletes the folder and its files.
 *
 * @param {Object} row
 * @returns {void}
 */
function deleteFolder(row) {
  if (!row?.catId) return

  requireConfirmation({
    message: t("Delete this folder? All files inside will be permanently deleted."),
    accept: async () => {
      await service.deleteCategory({ id: row.catId, area: "sent" })
      if (categoryId.value === row.catId) categoryId.value = 0
      await load()
    },
  })
}

// Download URL helper
function downloadUrl(fileId) {
  return service.downloadUrl(fileId)
}

// Feedback
const showFeedback = ref(false)
const feedbackFile = ref(null)
function openFeedback(row) {
  feedbackFile.value = { id: row.id, title: row.title }
  showFeedback.value = true
}
function onFeedbackSubmitted() {
  load()
}

// Update
const showUpdate = ref(false)
const updateFileRef = ref(null)
function openUpdate(row) {
  updateFileRef.value = { id: row.id, title: row.title }
  showUpdate.value = true
}

// Move (dialog)
const showMove = ref(false)
const moveFileRef = ref(null)
function openMove(row) {
  moveFileRef.value = { id: row.id, title: row.title }
  showMove.value = true
}
async function onMoved() {
  await load()
}

function downloadCategoryZip(catId) {
  const url = service.categoryZipUrl(catId, "sent")
  window.open(url, "_blank")
}
</script>
