<script setup>
import { computed, onBeforeUnmount, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const route = useRoute()
const endpoint = "/admin/skill-badge-data"
const config = { skipCourseContext: true }
const id = computed(() => Number(route.params.id || 0))
const data = ref(null)
const selected = ref(null)
const preview = ref("")
const input = ref(null)
const busy = ref(false)
const error = ref("")
const success = ref(false)
let generation = 0

function clearSelection(resetInput = true) {
  if (preview.value) URL.revokeObjectURL(preview.value)
  preview.value = ""
  selected.value = null
  if (resetInput) input.value?.clear()
}

function report(exception) {
  const response = exception?.response
  error.value = t(
    response?.status === 403 ? "Access denied" : response?.data?.error || "An error occurred. Please try again.",
  )
}

watch(
  [() => props.mode, id],
  async () => {
    const current = ++generation
    clearSelection()
    data.value = null
    error.value = ""
    success.value = false
    busy.value = true
    try {
      const response = await baseService.get(`${endpoint}/${props.mode === "info" ? "info" : id.value}`, {}, config)
      if (current === generation) data.value = response
    } catch (exception) {
      if (current === generation) report(exception)
    } finally {
      if (current === generation) busy.value = false
    }
  },
  { immediate: true },
)

/**
 * Check the picked badge image and show its preview.
 * @param {File} file - The picked image.
 */
function choose(file) {
  clearSelection(false)
  error.value = ""
  success.value = false
  if (!file) return
  if (!["image/png", "image/jpeg"].includes(file.type) || file.size > 4194304) {
    clearSelection()
    error.value = t("Invalid badge image")
    return
  }
  selected.value = file
  preview.value = URL.createObjectURL(file)
}

async function save() {
  if (busy.value || !selected.value || !data.value) return
  const current = generation
  const payload = new FormData()
  payload.append("image", selected.value)
  busy.value = true
  error.value = ""
  success.value = false
  try {
    const response = await baseService.post(`${endpoint}/${id.value}`, payload, {}, config)
    if (current === generation) {
      data.value = response
      clearSelection()
      success.value = true
    }
  } catch (exception) {
    if (current === generation) report(exception)
  } finally {
    if (current === generation) busy.value = false
  }
}

onBeforeUnmount(() => {
  generation++
  clearSelection()
})
</script>

<template>
  <div
    class="flex flex-col gap-6"
    data-testid="skill-badge-page"
  >
    <SectionHeader
      :title="t(mode === 'info' ? 'Badges' : 'Create badge')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        :route="{ name: 'AdminSkillDefinitions' }"
      />
    </SectionHeader>
    <p
      v-if="error"
      class="text-danger"
      role="alert"
      data-testid="skill-badge-error"
    >
      {{ error }}
    </p>
    <p
      v-if="success"
      class="text-success"
      role="status"
      data-testid="skill-badge-success"
    >
      {{ t("Update successful") }}
    </p>
    <p
      v-if="busy"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-if="data && mode === 'info'">
      <SectionHeader
        :title="t('Chamilo supports the OpenBadges standard')"
        size="3"
        :show-student-view-button="false"
      />
      <p>
        {{
          t("Badges recognize the skills and competencies acquired by learners and can be displayed on their profiles.")
        }}
      </p>
      <p>
        {{ t("You can now design skills learning badges for learning through your courses on this virtual campus.") }}
      </p>
      <a
        href="https://www.openbadges.org/"
        target="_blank"
        rel="noopener noreferrer"
        class="text-primary w-fit"
        >Open Badges</a
      >
      <SectionHeader
        :title="t('Badges issuer details')"
        size="3"
        :show-student-view-button="false"
      />
      <p>{{ t("Name") }}: {{ data.institution }}</p>
      <p>URL: {{ data.platformUrl }}</p>
      <SectionHeader
        :title="t('Backpack details')"
        size="3"
        :show-student-view-button="false"
      />
      <p>URL: {{ data.backpack }}</p>
      <BaseButton
        :label="t('Current badges')"
        icon="certificate-selected"
        type="primary"
        :route="{ name: 'AdminSkillDefinitions' }"
        class="w-fit"
      />
    </template>
    <template v-else-if="data">
      <SectionHeader
        :title="data.title"
        size="3"
        :show-student-view-button="false"
      />
      <form
        class="grid grid-cols-1 gap-6 lg:grid-cols-2"
        data-testid="skill-badge-form"
        @submit.prevent="save"
      >
        <div class="flex flex-col gap-3">
          <p class="font-semibold">{{ t("Badge preview") }}</p>
          <img
            v-if="preview || data.asset"
            :src="preview || data.asset"
            :alt="t('Badge preview')"
            class="w-48 h-48 object-contain"
            data-testid="skill-badge-image"
          />
          <p v-else>{{ t("No image selected") }}</p>
        </div>
        <div class="flex flex-col gap-4">
          <BaseFileUpload
            class="mb-0"
            id="skill-badge-file"
            ref="input"
            name="image"
            accept="image/png,image/jpeg"
            :disabled="busy"
            :label="t('Image')"
            @file-selected="choose"
            @file-removed="choose(null)"
          />
          <p>{{ t("Badge measures 200x200 pixels in PNG") }}</p>
          <p>{{ t("Use a PNG or JPEG image up to 1024 by 1024 pixels and 4 MiB.") }}</p>
          <BaseButton
            :label="t('Design with Badge Studio')"
            icon="certificate-selected"
            type="secondary"
            :to-url="`/admin/skill-badge-studio/${id}`"
          />
          <a
            href="https://badge.design"
            target="_blank"
            rel="noopener noreferrer"
            class="text-primary w-fit"
            >{{ t("Design a new badge") }}</a
          >
          <div class="flex flex-wrap justify-end gap-2">
            <BaseButton
              :label="t('Cancel')"
              icon="close"
              type="tertiary"
              :route="{ name: 'AdminSkillDefinitions' }"
            />
            <BaseButton
              :label="t('Save badge')"
              icon="save"
              type="primary"
              is-submit
              :disabled="busy || !selected"
              :is-loading="busy"
              data-testid="skill-badge-save"
            />
          </div>
        </div>
      </form>
    </template>
  </div>
</template>
