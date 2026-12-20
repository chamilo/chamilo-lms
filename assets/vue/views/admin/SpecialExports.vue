<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseAccordion from "../../components/basecomponents/BaseAccordion.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const scope = ref("all")
const courses = ref([])
const selected = ref([])
const search = ref("")
const openPanels = ref([])
const filteredCourses = computed(() => {
  const query = search.value.trim().toLocaleLowerCase()
  return courses.value.filter((course) =>
    [course.title, course.code, ...course.sessions.map((session) => session.title)].some((value) =>
      String(value).toLocaleLowerCase().includes(query),
    ),
  )
})
const selectedCounts = computed(() => {
  const counts = new Map()
  for (const key of selected.value) {
    const courseId = key.split(":")[0]
    counts.set(courseId, (counts.get(courseId) || 0) + 1)
  }
  return counts
})
const panels = computed(() =>
  filteredCourses.value.map((course) => {
    const value = String(course.id)
    const count = selectedCounts.value.get(value) || 0
    return {
      value,
      title: `${course.title} (${course.code})${count ? ` — ${t("Selected items")}: ${count}` : ""}`,
    }
  }),
)
function expandVisible() {
  openPanels.value = [...new Set([...openPanels.value, ...panels.value.map((panel) => panel.value)])]
}
function collapseVisible() {
  const visible = new Set(panels.value.map((panel) => panel.value))
  openPanels.value = openPanels.value.filter((value) => !visible.has(value))
}
const loading = ref(true)
const error = ref("")
const scopes = computed(() => [
  { label: t("Special create full backup"), value: "all" },
  { label: t("Special let me select items"), value: "selected" },
])
const selection = computed(() =>
  JSON.stringify(
    scope.value === "all"
      ? []
      : selected.value.map((key) => {
          const [courseId, sessionId] = key.split(":").map(Number)
          return { courseId, sessionId }
        }),
  ),
)
const canExport = computed(
  () => !loading.value && courses.value.length > 0 && (scope.value === "all" || selected.value.length > 0),
)

onMounted(async () => {
  try {
    const data = await baseService.get("/admin/special-exports-data", {}, { skipCourseContext: true })
    if (!Array.isArray(data.courses)) throw new Error("Invalid export options")
    courses.value = data.courses
  } catch {
    error.value = t("An error occurred. Please try again.")
  } finally {
    loading.value = false
  }
})
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader :title="t('Special exports')" />
    <BaseMessage
      type="warning"
      variant="light"
      :title="t('This is a very heavy operation. Run it outside normal usage hours.')"
    >
      {{
        t(
          "Documents that are drafts (not published) are included in the export: their file name ends with (#) before the extension.",
        )
      }}
    </BaseMessage>
    <p v-if="loading">{{ t("Loading") }}</p>
    <p
      v-if="error"
      role="alert"
      class="text-danger"
    >
      {{ error }}
    </p>
    <p v-if="!loading && !error && !courses.length">{{ t("No documents to export.") }}</p>
    <form
      v-if="courses.length"
      method="post"
      action="/admin/special-exports-data"
      class="flex flex-col gap-4"
    >
      <input
        type="hidden"
        name="scope"
        :value="scope"
      />
      <input
        type="hidden"
        name="selection"
        :value="selection"
      />
      <div class="flex flex-wrap items-center justify-between gap-4 rounded-lg border border-gray-25 p-4">
        <BaseRadioButtons
          v-model="scope"
          name="backup_option"
          :title="t('Option')"
          :options="scopes"
        />
        <div class="flex flex-wrap items-center gap-3">
          <span
            v-if="scope === 'selected'"
            aria-live="polite"
            class="font-medium"
            >{{ t("Selected items") }}: {{ selected.length }}</span
          >
          <BaseButton
            name="export_documents"
            :label="t('Create a backup')"
            icon="export"
            type="primary"
            is-submit
            :disabled="!canExport"
          />
        </div>
      </div>
      <template v-if="scope === 'selected'">
        <div class="flex flex-col gap-4 rounded-lg border border-gray-25 p-4">
          <p>{{ t("Selecting a session also includes the base course documents.") }}</p>
          <div class="flex flex-wrap items-center gap-3">
            <div class="min-w-0 flex-1">
              <BaseInputText
                id="special-export-search"
                v-model="search"
                :label="t('Search courses')"
                class="w-full"
                @keydown.enter.prevent
              />
            </div>
            <BaseButton
              :label="t('Expand all')"
              icon="unfold"
              type="tertiary-alternative"
              :disabled="!panels.length"
              @click="expandVisible"
            />
            <BaseButton
              :label="t('Collapse all')"
              icon="fold"
              type="tertiary-alternative"
              :disabled="!panels.length"
              @click="collapseVisible"
            />
            <BaseButton
              :label="t('Clear selection')"
              icon="close"
              type="tertiary-alternative"
              :disabled="!selected.length"
              @click="selected = []"
            />
          </div>
          <p v-if="!panels.length">{{ t("No results found") }}</p>
          <BaseAccordion
            v-else
            v-model="openPanels"
            :panels="panels"
            multiple
          >
            <template
              v-for="course in filteredCourses"
              :key="course.id"
              #[String(course.id)]
            >
              <div class="flex flex-col gap-3 py-2">
                <BaseCheckbox
                  v-model="selected"
                  :id="`export-${course.id}-0`"
                  name="resource"
                  :value="`${course.id}:0`"
                  :label="t('Documents')"
                />
                <div
                  v-if="course.sessions.length"
                  class="flex flex-col gap-3 border-t border-gray-25 pt-3"
                >
                  <BaseCheckbox
                    v-for="session in course.sessions"
                    :key="session.id"
                    v-model="selected"
                    :id="`export-${course.id}-${session.id}`"
                    name="resource"
                    :value="`${course.id}:${session.id}`"
                    :label="session.title"
                  />
                </div>
              </div>
            </template>
          </BaseAccordion>
        </div>
        <div class="flex justify-end">
          <BaseButton
            name="export_documents_bottom"
            :label="t('Create a backup')"
            icon="export"
            type="primary"
            is-submit
            :disabled="!canExport"
          />
        </div>
      </template>
    </form>
  </div>
</template>
