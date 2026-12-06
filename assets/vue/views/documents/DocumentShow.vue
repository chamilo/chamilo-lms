<template>
  <div
    v-if="item"
    class="document-show"
  >
    <Toolbar
      v-if="item && isCurrentTeacher"
      :handle-delete="del"
      :handle-edit="editHandler"
    />

    <div class="section-header section-header--h6">
      <h6 v-text="item.title" />
    </div>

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

            <span
              v-if="shouldShowAiGeneratedMediaBadge"
              class="absolute bottom-2 end-2 rounded px-2 py-1 text-xs font-semibold shadow"
              style="background-color: rgba(15, 23, 42, 0.82); color: #fff"
            >
              {{ $t("AI generated") }}
            </span>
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

            <span
              v-if="shouldShowAiGeneratedMediaBadge"
              class="absolute bottom-2 end-2 rounded px-2 py-1 text-xs font-semibold shadow"
              style="background-color: rgba(15, 23, 42, 0.82); color: #fff"
            >
              {{ $t("AI generated") }}
            </span>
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
                <a
                  :href="selectedFormat?.downloadUrl || item['downloadUrl']"
                  class="btn btn--primary"
                >
                  <BaseIcon icon="download" />
                  {{ $t("Download file") }}
                </a>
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
import { mapActions, mapGetters } from "vuex"
import { mapFields } from "vuex-map-fields"
import Loading from "../../components/Loading.vue"
import ShowMixin from "../../mixins/ShowMixin"
import Toolbar from "../../components/Toolbar.vue"
import ShowLinks from "../../components/resource_links/ShowLinks.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import DocumentAlternativeFormats from "../../components/documents/DocumentAlternativeFormats.vue"
import { useFormatDate } from "../../composables/formatDate"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import { storeToRefs } from "pinia"
import { captureMediaPlayback, restoreMediaPlayback } from "../../utils/documentFormatPlayback"
import { makeEmbeddedVideosResponsive } from "../../utils/responsiveEmbeddedVideos"

const servicePrefix = "Documents"

export default {
  name: "DocumentsShow",
  components: {
    BaseIcon,
    DocumentAlternativeFormats,
    Loading,
    Toolbar,
    ShowLinks,
  },
  mixins: [ShowMixin],
  setup() {
    const platformConfigStore = usePlatformConfig()

    return {
      platformConfigStore,
    }
  },
  data() {
    const { relativeDatetime } = useFormatDate()

    const securityStore = useSecurityStore()
    const { isAuthenticated, isAdmin, isCurrentTeacher } = storeToRefs(securityStore)

    return {
      relativeDatetime,
      isAuthenticated,
      isAdmin,
      isCurrentTeacher,
      selectedFormat: null,
      pendingPlayback: null,
    }
  },
  computed: {
    ...mapFields("documents", {
      isLoading: "isLoading",
    }),
    ...mapGetters("documents", ["find"]),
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
    documentContextKey: {
      handler() {
        this.selectedFormat = null
        this.pendingPlayback = null
      },
      flush: "sync",
    },
  },
  methods: {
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
    ...mapActions("documents", {
      deleteItem: "del",
      reset: "resetShow",
      retrieve: "loadWithQuery",
    }),
  },
  servicePrefix,
}
</script>
