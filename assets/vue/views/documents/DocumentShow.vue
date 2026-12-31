<template>
  <div
    v-if="item"
    class="document-show"
  >
    <SectionHeader
      :show-student-view-button="false"
      :title="item.title || ''"
    >
      <template v-if="isCurrentTeacher">
        <BaseButton
          :label="$t('Edit')"
          icon="edit"
          only-icon
          type="secondary-text"
          @click="editHandler"
        />
        <BaseButton
          :label="$t('Delete')"
          icon="delete"
          only-icon
          type="danger-text"
          @click="confirmDelete"
        />
      </template>
    </SectionHeader>

    <div class="document-show__section">
      <div class="document-show__content-side">
        <div
          v-if="item.resourceNode.firstResourceFile"
          :class="isMediaFile ? 'flex w-full min-w-0 flex-col gap-3' : undefined"
        >
          <div
            v-if="activeMimeType.startsWith('image/') || (!selectedFormat && item.resourceNode.firstResourceFile.image)"
            class="relative inline-block max-w-full self-start"
          >
            <img
              :alt="item.title"
              :src="imageContentUrl"
              class="block max-w-full"
            />

            <BaseTag
              v-if="shouldShowAiGeneratedMediaBadge"
              :label="$t('AI generated')"
              class="absolute bottom-2 end-2"
              type="neutral"
            />
          </div>

          <div
            v-else-if="
              activeMimeType.startsWith('video/') || (!selectedFormat && item.resourceNode.firstResourceFile.video)
            "
            class="relative w-full max-w-full"
          >
            <video
              :key="JSON.stringify([documentContextKey, activeContentUrl])"
              ref="mediaPlayer"
              :src="activeContentUrl"
              controls
              preload="metadata"
              playsinline
              class="block w-full max-w-full"
              @loadedmetadata="restorePlayback"
            />

            <BaseTag
              v-if="shouldShowAiGeneratedMediaBadge"
              :label="$t('AI generated')"
              class="absolute bottom-2 end-2"
              type="neutral"
            />
          </div>

          <audio
            v-else-if="activeMimeType.startsWith('audio/')"
            :key="JSON.stringify([documentContextKey, activeContentUrl])"
            ref="mediaPlayer"
            :src="activeContentUrl"
            controls
            preload="metadata"
            class="w-full max-w-full"
            @loadedmetadata="restorePlayback"
          />
          <iframe
            v-else-if="'text/html' === item.resourceNode.firstResourceFile.mimeType"
            :src="item['contentUrl']"
            @load="handleHtmlDocumentLoad"
          />
          <DocumentAlternativeFormats
            v-if="isMediaFile && item.iid"
            :key="documentContextKey"
            :document-id="item.iid"
            @selection-change="selectFormat"
          />
        </div>
        <div v-else>
          <BaseIcon icon="folder-generic" />
        </div>
      </div>

      <div class="document-show__details-side">
        <table>
          <tbody>
            <tr>
              <th v-text="$t('Author')" />
              <td v-text="item.resourceNode.creator.username" />
            </tr>
            <tr v-if="item.comment">
              <th v-text="$t('Comment')" />
              <td v-text="item.comment" />
            </tr>
            <tr>
              <th v-text="$t('Created at')" />
              <td>
                {{ item["resourceNode"] ? relativeDatetime(item["resourceNode"].createdAt) : "" }}
              </td>
            </tr>
            <tr>
              <th v-text="$t('Updated at')" />
              <td>
                {{ item.resourceNode ? relativeDatetime(item.resourceNode.updatedAt) : "" }}
              </td>
            </tr>
            <tr v-if="item.resourceNode.firstResourceFile && !hideDownloadIcon">
              <th v-text="$t('File')" />
              <td>
                <BaseButton
                  :label="$t('Download file')"
                  :to-url="selectedFormat?.downloadUrl || item['downloadUrl']"
                  icon="download"
                  type="primary"
                />
              </td>
            </tr>
          </tbody>
        </table>

        <ShowLinks :item="item" />
      </div>
    </div>
  </div>
  <Loading :visible="isLoading" />
</template>

<script>
import Loading from "../../components/Loading.vue"
import ShowLinks from "../../components/resource_links/ShowLinks.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import DocumentAlternativeFormats from "../../components/documents/DocumentAlternativeFormats.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import documentsService from "../../services/documents"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import { storeToRefs } from "pinia"
import { captureMediaPlayback, restoreMediaPlayback } from "../../utils/documentFormatPlayback"
import { makeEmbeddedVideosResponsive } from "../../utils/responsiveEmbeddedVideos"
import { getResourceIri } from "../../utils/resourceIri"

export default {
  name: "DocumentsShow",
  components: {
    BaseButton,
    BaseIcon,
    BaseTag,
    DocumentAlternativeFormats,
    Loading,
    SectionHeader,
    ShowLinks,
  },
  setup() {
    const platformConfigStore = usePlatformConfig()
    const { requireConfirmation } = useConfirmation()
    const { showErrorNotification } = useNotification()

    return {
      platformConfigStore,
      requireConfirmation,
      showErrorNotification,
    }
  },
  data() {
    const { relativeDatetime } = useFormatDate()

    const securityStore = useSecurityStore()
    const { isAuthenticated, isAdmin, isCurrentTeacher } = storeToRefs(securityStore)

    return {
      item: null,
      isLoading: false,
      relativeDatetime,
      isAuthenticated,
      isAdmin,
      isCurrentTeacher,
      selectedFormat: null,
      pendingPlayback: null,
    }
  },
  computed: {
    documentContextKey() {
      const { cid, sid, gid } = this.$route.query
      return JSON.stringify([this.item?.iid, Number(cid) || 0, Number(sid) || 0, Number(gid) || 0])
    },
    isMediaFile() {
      const mime = String(this.item?.resourceNode?.firstResourceFile?.mimeType || "")
      return /^(image\/(jpeg|png|gif|webp)$|video\/|audio\/)/.test(mime)
    },
    activeMimeType() {
      return String(this.selectedFormat?.mimeType || this.item?.resourceNode?.firstResourceFile?.mimeType || "")
    },
    activeContentUrl() {
      return this.selectedFormat?.contentUrl || this.item?.contentUrl || ""
    },
    imageContentUrl() {
      if (!this.activeContentUrl) return ""
      const url = new URL(this.activeContentUrl, window.location.origin)
      url.searchParams.set("w", "500")
      return url.toString()
    },
    hideDownloadIcon() {
      return this.platformConfigStore.getSetting("document.documents_hide_download_icon") === "true"
    },
    shouldShowAiGeneratedMediaBadge() {
      const file = this.item?.resourceNode?.firstResourceFile

      return !!this.item?.ai_assisted && !!file && (file.image || file.video)
    },
  },
  watch: {
    "$route.query.id": {
      handler: "loadDocument",
      immediate: true,
    },
    documentContextKey: {
      handler() {
        this.selectedFormat = null
        this.pendingPlayback = null
      },
      flush: "sync",
    },
  },
  methods: {
    /**
     * Loads the document of the current route, or goes back to the list when it cannot be shown.
     * @returns {Promise<void>}
     */
    async loadDocument() {
      // The query also changes when the user leaves this page.
      if ("DocumentsShow" !== this.$route.name) {
        return
      }

      const id = this.$route.query.id
      const iri = getResourceIri(id, "documents")

      if (!iri) {
        await this.goToList()
        return
      }

      this.isLoading = true

      try {
        const document = await documentsService.getDocumentByIri(iri)

        if (id === this.$route.query.id) {
          this.item = document
        }
      } catch (error) {
        this.showErrorNotification(error)

        if (id === this.$route.query.id) {
          await this.goToList()
        }
      } finally {
        this.isLoading = false
      }
    },
    /**
     * Goes to the list of the folder of the route.
     * @returns {Promise<void>}
     */
    async goToList() {
      const query = { ...this.$route.query }
      delete query.id

      await this.$router.push({ name: "DocumentsList", params: { node: this.$route.params.node }, query })
    },
    /**
     * Deletes the document and goes back to the list.
     * @returns {Promise<void>}
     */
    async del() {
      try {
        await documentsService.deleteDocument(this.item.iid)
        await this.goToList()
      } catch (error) {
        this.showErrorNotification(error)
      }
    },
    /**
     * Opens the form of the document.
     */
    editHandler() {
      this.$router.push({
        name: "DocumentsUpdate",
        params: { node: this.$route.params.node },
        query: { ...this.$route.query, id: this.item["@id"] },
      })
    },
    /**
     * Asks for confirmation before the document is deleted.
     */
    confirmDelete() {
      this.requireConfirmation({
        message: this.$t("Are you sure you want to delete this item?"),
        accept: () => this.del(),
      })
    },
    handleHtmlDocumentLoad(event) {
      makeEmbeddedVideosResponsive(event.currentTarget)
    },
    selectFormat(format) {
      const nextUrl = format?.contentUrl || this.item?.contentUrl || ""
      if (nextUrl !== this.activeContentUrl) {
        const context = this.documentContextKey
        const player = this.$refs.mediaPlayer
        const pending = this.pendingPlayback
        // A rapid second selection must keep the original position, not the unloaded player's zero time.
        const state = pending?.context === context ? pending.state : captureMediaPlayback(player)
        this.pendingPlayback = state ? { context, url: nextUrl, state } : null
      }
      this.selectedFormat = format
    },
    restorePlayback(event) {
      const player = event.currentTarget
      const pending = this.pendingPlayback
      if (
        !pending ||
        player !== this.$refs.mediaPlayer ||
        pending.context !== this.documentContextKey ||
        pending.url !== this.activeContentUrl ||
        player.getAttribute("src") !== pending.url
      ) {
        return
      }
      this.pendingPlayback = null
      restoreMediaPlayback(player, pending.state)
    },
  },
}
</script>
