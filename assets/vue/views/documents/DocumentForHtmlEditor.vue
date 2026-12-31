<template>
  <div class="p-4">
    <SectionHeader
      :show-student-view-button="false"
      :title="currentFolderLabel"
    >
      <BaseButton
        :disabled="!canGoUp"
        :label="t('Up')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        @click="goUpOneLevel"
      />
      <BaseButton
        :disabled="isAtRoot"
        :label="t('Root')"
        icon="compass"
        only-icon
        type="tertiary-alternative"
        @click="goToRoot"
      />
      <BaseButton
        v-if="showNewFolderButton"
        :label="t('New folder')"
        icon="folder-plus"
        only-icon
        type="success"
        @click="openNew"
      />
      <BaseButton
        v-if="showUploadButton"
        :label="t('Upload')"
        icon="file-upload"
        only-icon
        type="success"
        @click="uploadDocumentHandler"
      />
    </SectionHeader>
    <input
      ref="uploadInput"
      :accept="uploadAccept"
      class="hidden"
      type="file"
      @change="handleUploadSelected"
    />

    <div
      v-if="folderTrail.length"
      class="mb-4 text-caption text-gray-90"
      :title="folderTrail.map((c) => c.title).join(' / ')"
    >
      <span
        v-for="(crumb, idx) in folderTrail"
        :key="`${crumb.id}-${idx}`"
        class="inline-flex items-center"
      >
        <a
          v-if="idx < folderTrail.length - 1"
          class="cursor-pointer font-medium text-primary hover:underline"
          @click="goToNode(crumb.id)"
        >
          {{ crumb.title }}
        </a>

        <span
          v-else
          class="font-semibold text-gray-90"
        >
          {{ crumb.title }}
        </span>

        <span
          v-if="idx < folderTrail.length - 1"
          class="mx-2"
        >
          /
        </span>
      </span>
    </div>

    <BaseMessage
      v-if="showFilteredEmptyNotice"
      class="mb-4"
      type="info"
    >
      {{ emptyFilterMessage }}
    </BaseMessage>

    <div>
      <BaseTable
        v-model:filters="filters"
        v-model:rows="options.itemsPerPage"
        v-model:selected-items="selectedItems"
        :global-filter-fields="['resourceNode.title', 'resourceNode.updatedAt']"
        :is-loading="isLoading"
        :total-items="displayTotalItems"
        :values="filteredItems"
        data-key="iid"
        lazy
        @page="onPage"
        @sort="sortingChanged"
      >
        <Column
          :header="$t('Title')"
          :sortable="true"
          field="resourceNode.title"
        >
          <template #body="slotProps">
            <div class="py-1">
              <div class="flex min-w-0 items-center gap-3">
                <DocumentEntryThumbnail :data="slotProps.data" />

                <div class="min-w-0 flex-1">
                  <template v-if="slotProps.data?.resourceNode?.firstResourceFile">
                    <button
                      type="button"
                      class="block max-w-full truncate text-start text-body-2 font-semibold text-gray-90 transition hover:text-primary"
                      @click="returnToEditor(slotProps.data)"
                    >
                      {{ slotProps.data.resourceNode.title }}
                    </button>

                    <div class="mt-1 flex flex-wrap items-center gap-2">
                      <BaseTag
                        :label="getEntryTypeLabel(slotProps.data)"
                        :type="getEntryTagType(slotProps.data)"
                      />

                      <span
                        v-if="getMimeType(slotProps.data)"
                        class="truncate text-caption text-gray-90"
                      >
                        {{ getMimeType(slotProps.data) }}
                      </span>
                    </div>
                  </template>

                  <template v-else>
                    <button
                      type="button"
                      class="block max-w-full truncate text-start text-body-2 font-semibold text-gray-90 transition hover:text-primary"
                      @click="handleClick(slotProps.data)"
                    >
                      {{ slotProps.data.resourceNode.title }}
                    </button>

                    <div class="mt-1">
                      <BaseTag
                        :label="t('Folder')"
                        type="neutral"
                      />
                    </div>
                  </template>
                </div>
              </div>
            </div>
          </template>
        </Column>

        <Column
          :header="$t('Modified')"
          :sortable="true"
          field="resourceNode.updatedAt"
        >
          <template #body="slotProps">
            <div class="py-1">
              <div class="text-body-2 font-medium text-gray-90">
                {{ relativeDatetime(slotProps.data.resourceNode.updatedAt) }}
              </div>
            </div>
          </template>
        </Column>

        <Column
          :header="$t('Size')"
          :sortable="true"
          field="resourceNode.firstResourceFile.size"
        >
          <template #body="slotProps">
            <div class="py-1">
              <template v-if="slotProps.data.resourceNode.firstResourceFile">
                {{ prettyBytes(slotProps.data.resourceNode.firstResourceFile.size) }}
              </template>
            </div>
          </template>
        </Column>

        <Column :exportable="false">
          <template #body="slotProps">
            <div class="flex flex-row justify-end py-1">
              <BaseButton
                v-if="slotProps.data?.resourceNode?.firstResourceFile"
                :label="t('Select')"
                icon="check"
                size="small"
                type="primary"
                @click="returnToEditor(slotProps.data)"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </div>
  </div>

  <BaseDialogConfirmCancel
    v-model:is-visible="itemDialog"
    :cancel-label="t('Cancel')"
    :confirm-label="t('Save')"
    :title="t('New folder')"
    @confirm-clicked="saveItem"
    @cancel-clicked="hideDialog"
  >
    <BaseInputText
      id="title"
      v-model.trim="item.title"
      :error-text="t('Title is required')"
      :form-submitted="submitted"
      :is-invalid="submitted && !item.title"
      :label="t('Name')"
      autocomplete="off"
      autofocus
      name="title"
      required
    />
  </BaseDialogConfirmCancel>
</template>

<script>
import documentsService from "../../services/documents"
import resourceNodeService from "../../services/resourcenode"
import { useI18n } from "vue-i18n"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import prettyBytes from "pretty-bytes"
import { computed, ref } from "vue"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useIsAllowedToEdit } from "../../composables/userPermissions"
import BaseDialogConfirmCancel from "../../components/basecomponents/BaseDialogConfirmCancel.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import DocumentEntryThumbnail from "../../components/documents/DocumentEntryThumbnail.vue"

export default {
  name: "DocumentForHtmlEditor",
  components: {
    BaseTable,
    BaseDialogConfirmCancel,
    BaseButton,
    BaseInputText,
    BaseMessage,
    BaseTag,
    SectionHeader,
    DocumentEntryThumbnail,
  },
  setup() {
    const { t } = useI18n()
    const { relativeDatetime } = useFormatDate()
    const { showErrorNotification, showSuccessNotification } = useNotification()
    const route = useRoute()
    const { isAllowedToEdit } = useIsAllowedToEdit()
    const isCertificateMode = computed(() => route.query.filetype === "certificate")
    const showUploadButton = computed(() => isAllowedToEdit.value && !isCertificateMode.value)
    const showNewFolderButton = computed(() => isAllowedToEdit.value && !isCertificateMode.value)

    return {
      t,
      relativeDatetime,
      showErrorNotification,
      showSuccessNotification,
      prettyBytes,
      showNewFolderButton,
      showUploadButton,
      selectedItems: [],
      itemDialog: ref(false),
      item: {},
      filters: {},
      submitted: false,
      options: {
        page: 1,
        itemsPerPage: 20,
      },
      folderTrail: ref([]),
      trailRootId: ref(null),
      currentFolderTitle: ref(""),
      uploadInput: ref(null),
      nodeCache: new Map(),
    }
  },
  data() {
    return {
      items: [],
      totalItems: 0,
      isLoading: false,
      lastRequest: 0,
    }
  },
  created() {
    this.filters.loadNode = 1
  },
  async mounted() {
    this.filters.loadNode = 1
    await this.refreshNavigation()
    await this.loadItems()
  },
  watch: {
    async currentRouteNodeParam(newVal, oldVal) {
      if (String(newVal) === String(oldVal)) return

      if (!this.options || typeof this.options !== "object" || Array.isArray(this.options)) {
        this.options = { page: 1, itemsPerPage: 20 }
      }

      this.options.page = 1
      this.filters.loadNode = 1

      // The user left the picker.
      if (null === newVal) return

      await this.refreshNavigation()
      await this.loadItems()
    },
  },
  computed: {
    currentRouteNodeParam() {
      return this.$route?.params?.node ?? this.$route?.params?.id ?? null
    },
    routeNodeParamName() {
      if (this.$route?.params?.node !== undefined) return "node"
      if (this.$route?.params?.id !== undefined) return "id"
      return "node"
    },
    pickerType() {
      const raw = String(this.$route?.query?.type || "files").toLowerCase()
      return ["files", "images", "media"].includes(raw) ? raw : "files"
    },
    uploadAccept() {
      if (this.pickerType === "images") return "image/*"
      if (this.pickerType === "media") return "video/*,audio/*"
      return "*/*"
    },
    filteredItems() {
      const type = this.pickerType
      const list = Array.isArray(this.items) ? this.items : []
      return list.filter((entry) => this.matchesPickerFilter(entry, type))
    },
    displayTotalItems() {
      if (this.pickerType === "files") {
        return this.totalItems
      }

      return this.filteredItems.length
    },
    showFilteredEmptyNotice() {
      return (
        !this.isLoading &&
        this.pickerType !== "files" &&
        Array.isArray(this.items) &&
        this.items.length > 0 &&
        this.filteredItems.length === 0
      )
    },
    emptyFilterMessage() {
      if (this.pickerType === "media") {
        return "No audio or video files were found in this folder."
      }

      if (this.pickerType === "images") {
        return "No image files were found in this folder."
      }

      return "No matching files were found in this folder."
    },
    canGoUp() {
      return Array.isArray(this.folderTrail) && this.folderTrail.length > 1
    },
    isAtRoot() {
      const nodeId = this.getCurrentNodeId()
      const rootId = this.getRootNodeId()
      return !!rootId && String(nodeId) === String(rootId)
    },
    currentFolderLabel() {
      if (this.currentFolderTitle) return this.currentFolderTitle
      const last = this.folderTrail?.[this.folderTrail.length - 1]
      return last?.title || `#${this.getCurrentNodeId()}`
    },
  },
  methods: {
    /**
     * Loads one page of the current folder. An answer that arrives after a newer request is ignored.
     * @returns {Promise<void>}
     */
    async loadItems() {
      const { page, itemsPerPage, sortBy, sortDesc } = this.options
      const params = {
        ...this.filters,
        "resourceNode.parent": this.getCurrentNodeId(),
        page,
        itemsPerPage,
        type: this.$route.query.type,
      }

      if (sortBy) {
        params[`order[${sortBy}]`] = sortDesc ? "desc" : "asc"
      }

      const request = ++this.lastRequest
      this.isLoading = true

      try {
        const { items, totalItems } = await documentsService.listDocuments(params)

        if (request === this.lastRequest) {
          this.items = items
          this.totalItems = totalItems ?? 0
        }
      } catch (error) {
        if (request === this.lastRequest) {
          this.showErrorNotification(error)
        }
      } finally {
        if (request === this.lastRequest) {
          this.isLoading = false
        }
      }
    },
    onPage(event) {
      this.options.itemsPerPage = event.rows
      this.options.page = event.page + 1
      this.loadItems()
    },
    sortingChanged(event) {
      this.options.sortBy = event.sortField
      this.options.sortDesc = event.sortOrder === -1
      this.loadItems()
    },

    isFolderEntry(entry) {
      return !entry?.resourceNode?.firstResourceFile
    },
    getFilename(entry) {
      return (
        entry?.resourceNode?.firstResourceFile?.filename ||
        entry?.resourceNode?.firstResourceFile?.name ||
        entry?.resourceNode?.title ||
        ""
      )
    },
    getMimeType(entry) {
      return String(entry?.resourceNode?.firstResourceFile?.mimeType || "").toLowerCase()
    },
    getFileExtension(name) {
      const value = String(name || "").toLowerCase()
      const parts = value.split(".")
      return parts.length > 1 ? parts.pop() : ""
    },
    isImageLike(entryOrFile) {
      const mime = String(entryOrFile?.type || this.getMimeType(entryOrFile) || "").toLowerCase()
      const name = String(entryOrFile?.name || this.getFilename(entryOrFile) || "").toLowerCase()
      const ext = this.getFileExtension(name)

      return (
        mime.startsWith("image/") || ["png", "jpg", "jpeg", "gif", "svg", "webp", "bmp", "tif", "tiff"].includes(ext)
      )
    },
    isVideoLike(entryOrFile) {
      const mime = String(entryOrFile?.type || this.getMimeType(entryOrFile) || "").toLowerCase()
      const name = String(entryOrFile?.name || this.getFilename(entryOrFile) || "").toLowerCase()
      const ext = this.getFileExtension(name)

      return mime.startsWith("video/") || ["mp4", "webm", "mov", "avi", "mkv", "ogv"].includes(ext)
    },
    isAudioLike(entryOrFile) {
      const mime = String(entryOrFile?.type || this.getMimeType(entryOrFile) || "").toLowerCase()
      const name = String(entryOrFile?.name || this.getFilename(entryOrFile) || "").toLowerCase()
      const ext = this.getFileExtension(name)

      return mime.startsWith("audio/") || ["mp3", "wav", "m4a", "aac", "flac", "oga", "ogg"].includes(ext)
    },
    isMediaLike(entryOrFile) {
      return this.isVideoLike(entryOrFile) || this.isAudioLike(entryOrFile)
    },
    matchesPickerFilter(entry, type) {
      if (this.isFolderEntry(entry)) return true
      if (type === "files") return true

      if (type === "images") return this.isImageLike(entry)
      if (type === "media") return this.isMediaLike(entry)

      return true
    },
    matchesSelectedFileForPicker(file) {
      if (!file) return false
      if (this.pickerType === "files") return true
      if (this.pickerType === "images") return this.isImageLike(file)
      if (this.pickerType === "media") return this.isMediaLike(file)
      return true
    },
    getInvalidUploadMessage() {
      if (this.pickerType === "images") {
        return "Only image files are allowed in this picker."
      }

      if (this.pickerType === "media") {
        return "Only audio and video files are allowed in this picker."
      }

      return "The selected file type is not allowed in this picker."
    },
    notifyError(message) {
      if (!message) return

      this.showErrorNotification(message)
    },
    getEntryType(entry) {
      if (this.isFolderEntry(entry)) return "folder"
      if (this.isImageLike(entry)) return "image"
      if (this.isVideoLike(entry)) return "video"
      if (this.isAudioLike(entry)) return "audio"
      return "file"
    },
    getEntryTypeLabel(entry) {
      const type = this.getEntryType(entry)

      if (type === "folder") return this.t("Folder")
      if (type === "image") return this.t("Image")
      if (type === "video") return this.t("Video")
      if (type === "audio") return this.t("Audio")

      return this.t("File")
    },
    /**
     * Returns the BaseTag type that shows the kind of a file.
     */
    getEntryTagType(entry) {
      return { image: "info", video: "secondary", audio: "primary" }[this.getEntryType(entry)] ?? "neutral"
    },
    normalizeNodeId(value) {
      if (value == null) return null
      if (typeof value === "number" && Number.isFinite(value) && value > 0) return value

      if (typeof value === "string") {
        const s = value.trim()
        if (!s) return null
        if (/^\d+$/.test(s)) return Number(s)

        const m = s.match(/\/api\/resource_nodes\/(\d+)/)
        if (m) return Number(m[1])
      }

      if (typeof value === "object") {
        const id = value?.id ?? value?.["@id"]
        return this.normalizeNodeId(id)
      }

      return null
    },

    getCurrentNodeId() {
      const raw = this.$route?.params?.node ?? this.$route?.params?.id
      const n = this.normalizeNodeId(raw)
      return n || 1
    },

    getRootNodeId() {
      return this.trailRootId || this.folderTrail?.[0]?.id || null
    },

    async fetchNodeInfo(nodeId) {
      const id = this.normalizeNodeId(nodeId)
      if (!id) return null

      if (this.nodeCache?.has(id)) {
        return this.nodeCache.get(id)
      }

      try {
        const data = await resourceNodeService.findById(id)
        const title = String(data?.title || "").trim() || `#${id}`
        const parentRaw = data?.parent
        const parentId = this.normalizeNodeId(parentRaw)

        const rtTitle =
          String(data?.resourceType?.title || data?.resourceType || "")
            .trim()
            .toLowerCase() || ""

        const info = { id, title, parentId, resourceTypeTitle: rtTitle }
        this.nodeCache.set(id, info)
        return info
      } catch (e) {
        console.warn("[DOC PICKER] Resource node fetch error", e)
        return null
      }
    },

    async refreshNavigation() {
      const currentId = this.getCurrentNodeId()

      const chain = []
      let cursor = currentId
      let safety = 0

      while (cursor && safety < 30) {
        const info = await this.fetchNodeInfo(cursor)
        if (!info) break

        chain.push({ id: info.id, title: info.title, parentId: info.parentId, rt: info.resourceTypeTitle })

        if (!info.parentId) break
        if (info.resourceTypeTitle === "courses") break

        cursor = info.parentId
        safety++
      }

      chain.reverse()

      if (!chain.length) {
        chain.push({ id: currentId, title: `#${currentId}` })
      }

      this.folderTrail = chain.map((x) => ({ id: x.id, title: x.title }))
      this.trailRootId = this.folderTrail[0]?.id || currentId
      this.currentFolderTitle = this.folderTrail[this.folderTrail.length - 1]?.title || `#${currentId}`
    },

    navigateToNode(nodeId) {
      const id = this.normalizeNodeId(nodeId)
      if (!id) return

      this.$router.push({
        name: this.$route.name,
        params: {
          ...this.$route.params,
          [this.routeNodeParamName]: id,
        },
        query: {
          ...this.$route.query,
        },
      })
    },

    goToNode(nodeId) {
      this.navigateToNode(nodeId)
    },

    goToRoot() {
      const rootId = this.getRootNodeId()
      if (!rootId) return
      this.navigateToNode(rootId)
    },

    goUpOneLevel() {
      if (!this.canGoUp) return
      const prev = this.folderTrail[this.folderTrail.length - 2]
      if (!prev?.id) return
      this.navigateToNode(prev.id)
    },

    async handleClick(entry) {
      if (!entry?.resourceNode) {
        console.warn("[DOC PICKER] Invalid folder entry clicked")
        return
      }

      if (!entry.resourceNode.firstResourceFile) {
        const nextNodeId = this.normalizeNodeId(entry.resourceNode.id || entry.resourceNode["@id"])
        if (!nextNodeId) {
          console.warn("[DOC PICKER] Invalid next folder id")
          return
        }
        this.navigateToNode(nextNodeId)
      }
    },
    openNew() {
      this.item = {}
      this.submitted = false
      this.itemDialog = true
    },
    hideDialog() {
      this.itemDialog = false
      this.submitted = false
    },
    async saveItem() {
      this.submitted = true
      if (!this.item.title?.trim()) return

      try {
        this.item.filetype = "folder"
        // Course context and default visibility derived server-side from the gated session course.
        this.item.parentResourceNodeId = this.getCurrentNodeId()

        await documentsService.createWithFormData(this.item)

        this.showSuccessNotification(this.t("Saved"))
        this.itemDialog = false
        this.item = {}

        await this.refreshNavigation()
        await this.loadItems()
      } catch (e) {
        console.error("[DOC PICKER] Failed to create folder:", e)
        this.showErrorNotification(e)
      }
    },
    uploadDocumentHandler() {
      try {
        const el = this.uploadInput
        if (el && typeof el.click === "function") {
          el.click()
        }
      } catch (e) {
        console.warn("[DOC PICKER] Upload input click failed", e)
      }
    },
    resetUploadInput(target) {
      try {
        if (target) {
          target.value = ""
        }
      } catch {
        // Ignore
      }
    },

    async handleUploadSelected(e) {
      const file = e?.target?.files?.[0]
      if (!file) return

      if (!this.matchesSelectedFileForPicker(file)) {
        this.notifyError(this.getInvalidUploadMessage())
        this.resetUploadInput(e?.target)
        return
      }

      const payload = {
        title: file.name,
        filetype: "file",
        uploadFile: file,
        // Course context and default visibility derived server-side from the gated session course.
        parentResourceNodeId: this.getCurrentNodeId(),
      }

      try {
        await documentsService.createWithFormData(payload)
        this.showSuccessNotification(this.t("Saved"))
        this.resetUploadInput(e?.target)

        await this.refreshNavigation()
        await this.loadItems()
      } catch (err) {
        console.error("[DOC PICKER] Upload failed:", err)
        this.showErrorNotification(err)
      }
    },
    toAbsoluteUrl(url) {
      const raw = String(url || "").trim()
      if (!raw) return ""
      try {
        return new URL(raw, window.location.origin).href
      } catch {
        return raw
      }
    },
    returnToEditor(item) {
      const url = this.toAbsoluteUrl(item?.contentUrl)
      if (!url) return

      try {
        const qs = new URLSearchParams(window.location.search)
        const cbId = qs.get("cbId")
        const registry = window.parent?.__chamiloTinyPickerCallbacks

        if (cbId && registry && typeof registry[cbId] === "function") {
          registry[cbId](url)
          delete registry[cbId]

          if (parent?.tinymce?.activeEditor?.windowManager) {
            parent.tinymce.activeEditor.windowManager.close()
          }
          return
        }
      } catch (e) {
        console.warn("[DOC MANAGER] Callback registry failed", e)
      }

      const payload = { mceAction: "fileSelected", content: { url } }

      try {
        window.parent.postMessage(payload, "*")
      } catch {
        // Ignore
      }

      try {
        window.parent.postMessage({ url }, "*")
      } catch {
        // Ignore
      }

      try {
        if (parent?.tinymce?.activeEditor?.windowManager) {
          parent.tinymce.activeEditor.windowManager.close()
        }
      } catch {
        // Ignore
      }

      function getUrlParam(paramName) {
        const reParam = new RegExp("(?:[\\?&]|&amp;)" + paramName + "=([^&]+)", "i")
        const match = window.location.search.match(reParam)
        return match && match.length > 1 ? match[1] : ""
      }

      const funcNum = getUrlParam("CKEditorFuncNum")
      try {
        if (window.opener?.CKEDITOR) {
          window.opener.CKEDITOR.tools.callFunction(funcNum, url)
          window.close()
        }
      } catch (e) {
        console.warn("[DOC MANAGER] CKEditor callback failed", e)
      }
    },
  },
}
</script>
