<template>
  <div
    v-if="project"
    :data-scratch-preview="example ? 'example' : 'answer'"
    class="space-y-2 rounded-lg border border-gray-20 bg-white p-3"
  >
    <div class="text-sm font-semibold text-gray-90">
      {{ example ? t("Scratch example project") : t("Scratch project") }}
    </div>
    <div class="flex flex-wrap items-center gap-3">
      <BaseButton
        v-if="embedsEnabled"
        :label="previewOpen ? t('Hide preview') : t('Preview Scratch project')"
        size="small"
        type="secondary"
        @click="loadedUrl = previewOpen ? null : project.url"
      />
      <a
        :href="project.url"
        class="text-sm text-primary underline"
        rel="noopener noreferrer"
        target="_blank"
      >
        {{ t("Open in Scratch") }}
      </a>
    </div>
    <iframe
      v-if="previewOpen"
      :key="project.url"
      :src="project.embedUrl"
      :title="t('Scratch project')"
      class="block max-w-full border-0"
      width="485"
      height="402"
      sandbox="allow-scripts allow-same-origin"
      referrerpolicy="no-referrer"
      loading="lazy"
    />
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseButton from "../../../components/basecomponents/BaseButton.vue"
import { usePlatformConfig } from "../../../store/platformConfig"
import { parseScratchProjectUrl, scratchEmbedsEnabled } from "../../../utils/scratchProject"

const props = defineProps({
  url: { type: String, default: null },
  example: { type: Boolean, default: false },
})

const { t } = useI18n()
const platformConfigStore = usePlatformConfig()
const project = computed(() => parseScratchProjectUrl(props.url))
const embedsEnabled = computed(() => scratchEmbedsEnabled(platformConfigStore.getSetting))
const loadedUrl = ref(null)
const previewOpen = computed(
  () => embedsEnabled.value && project.value !== null && loadedUrl.value === project.value.url,
)

// Never load a different project automatically when an answer or setting changes.
watch([() => project.value?.url, embedsEnabled], () => {
  loadedUrl.value = null
})
</script>
