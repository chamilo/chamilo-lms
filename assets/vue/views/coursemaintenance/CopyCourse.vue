<template>
  <div class="space-y-6 cm-copy-course">
    <MaintenanceSteps
      :current="step"
      :steps="[t('Select source course'), t('Options'), t('Select items'), t('Copy course')]"
    />

    <BaseMessage
      v-if="error"
      type="danger"
    >
      {{ error }}
    </BaseMessage>
    <BaseMessage
      v-if="notice"
      type="success"
    >
      {{ notice }}
    </BaseMessage>

    <!-- STEP 1: Source + options -->
    <section
      v-if="step === 1"
      class="grid grid-cols-1 gap-4 lg:grid-cols-2"
    >
      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Source')"
          size="4"
        />

        <div>
          <BaseSearchSelect
            v-model="sourceCourseId"
            :clearable="true"
            :emptyMessage="t('No courses match your search.')"
            :filterFields="['label', 'sublabel']"
            :label="t('Course to copy from')"
            :options="courseOptions"
            :placeholder="t('Search by code or title...')"
            :virtual="true"
            input-id="copycourse-source"
          />
        </div>
      </div>

      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Copy options')"
          size="4"
        />

        <div class="space-y-3">
          <BaseRadioButton
            id="copy_option-full_copy"
            v-model="copyOption"
            :label="t('Full copy')"
            name="copy_option"
            value="full_copy"
          />
          <BaseRadioButton
            id="copy_option-select_items"
            v-model="copyOption"
            :label="t('Let me select learning objects')"
            name="copy_option"
            value="select_items"
          />

          <div class="mt-4">
            <BaseCheckbox
              id="copy-reset-dates"
              v-model="resetDates"
              name="reset_dates"
              :label="t('Reset dates')"
            />
          </div>

          <div class="mt-4">
            <p class="mb-2 text-body-2 font-semibold text-gray-90">
              {{ t("When a file with the same name exists") }}
            </p>
            <div class="space-y-2">
              <BaseRadioButton
                id="same_file_name_option-1"
                v-model="sameFileNameOption"
                :label="t('Skip same file name')"
                name="same_file_name_option"
                :value="1"
              />
              <BaseRadioButton
                id="same_file_name_option-2"
                v-model="sameFileNameOption"
                :label="t('Rename file (eg file.pdf becomes file_1.pdf)')"
                name="same_file_name_option"
                :value="2"
              />
              <BaseRadioButton
                id="same_file_name_option-3"
                v-model="sameFileNameOption"
                :label="t('Overwrite file')"
                name="same_file_name_option"
                :value="3"
              />
            </div>
          </div>
        </div>
      </div>

      <div class="col-span-full flex justify-end gap-3">
        <BaseButton
          :label="t('Reset')"
          icon="refresh"
          type="tertiary-alternative"
          :disabled="loading"
          @click="resetAll"
        />
        <BaseButton
          :label="t('Continue')"
          icon="arrow-right"
          type="primary"
          :disabled="loading || !sourceCourseId"
          @click="nextFromStep1"
        />
      </div>
    </section>

    <!-- STEP 2: Review -->
    <section
      v-if="step === 2"
      class="space-y-4"
    >
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Ready to copy')"
        size="3"
      />
      <p class="text-body-2 text-gray-90">
        {{ t("We will copy content from the selected course into this course. You can go back to change options.") }}
      </p>
      <div class="flex justify-between">
        <BaseButton
          :label="t('Back')"
          icon="back"
          type="tertiary-alternative"
          :disabled="loading"
          @click="step = 1"
        />
        <BaseButton
          :label="t('Start copying')"
          icon="copy"
          type="success"
          :disabled="loading"
          @click="doCopy"
        />
      </div>
    </section>

    <!-- STEP 3: Resource selection (shared component) -->
    <section
      v-if="step === 3"
      class="space-y-4"
    >
      <BaseMessage
        v-for="n in notices"
        :key="n"
        type="warning"
      >
        {{ n }}
      </BaseMessage>

      <ResourceSelector
        v-model="selections"
        :emptyText="t('No resources available in this course.')"
        :groups="tree"
        :title="t('Select resources to copy')"
      />

      <div class="flex justify-between">
        <BaseButton
          :label="t('Back')"
          icon="back"
          type="tertiary-alternative"
          :disabled="loading"
          @click="step = 1"
        />
        <BaseButton
          :label="t('Copy selected')"
          icon="copy"
          type="success"
          :disabled="loading"
          @click="doCopy"
        />
      </div>
    </section>

    <!-- STEP 4: Done -->
    <section v-if="step === 4">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Copy completed')"
        size="3"
      />
    </section>

    <MaintenanceLoader v-if="loading" />
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useNotification } from "../../composables/notification"
import svc from "../../services/courseMaintenance"
import ResourceSelector from "../../components/coursemaintenance/ResourceSelector.vue"
import BaseSearchSelect from "../../components/basecomponents/BaseSearchSelect.vue"
import MaintenanceSteps from "../../components/coursemaintenance/MaintenanceSteps.vue"
import MaintenanceLoader from "../../components/coursemaintenance/MaintenanceLoader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseRadioButton from "../../components/basecomponents/BaseRadioButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const { showWarningNotification } = useNotification()
const route = useRoute()
const router = useRouter()

/* State */
const node = ref(Number(route.params.node || 0))
const step = ref(1)
const loading = ref(false)
const error = ref("")
const notice = ref("")

/* step 1 */
const courses = ref([]) // [{ id, code, title, ... }]
const sourceCourseId = ref("") // string|number
const copyOption = ref("full_copy") // 'full_copy' | 'select_items'
const resetDates = ref(true)
const sameFileNameOption = ref(2) // 1/2/3

/* step 3 */
const tree = ref([]) // groups from backend
const notices = ref([])
const selections = ref({}) // { [type]: { [id]: 1 } }

/* Lifecycle */
onMounted(bootstrap)
watch(
  () => route.params.node,
  (v) => {
    node.value = Number(v || 0)
    bootstrap()
  },
)

async function bootstrap() {
  error.value = ""
  try {
    loading.value = true
    const data = await svc.getCopyOptions(node.value)
    courses.value = Array.isArray(data.courses) ? data.courses : []
    copyOption.value = data?.defaults?.copyOption || "full_copy"
    resetDates.value = data?.defaults?.resetDates ?? true
    sameFileNameOption.value =
      typeof data?.defaults?.sameFileNameOption !== "undefined" ? data.defaults.sameFileNameOption : 2
  } catch (e) {
    error.value = e?.response?.data?.error || t("Could not load options.")
  } finally {
    loading.value = false
  }
}

/* Normalize courses to dropdown options ({ id, label, sublabel }) */
const courseOptions = computed(() =>
  (courses.value || []).map((c) => ({
    id: c.id,
    label: `${c.code || ""} — ${c.title || ""}`.trim(),
    sublabel: c.category ? String(c.category) : "", // optional secondary line
    payload: c,
  })),
)

/* Filtering for course dropdown (kept intact) */
/* Actions */
function resetAll() {
  sourceCourseId.value = ""
  copyOption.value = "full_copy"
  resetDates.value = true
  sameFileNameOption.value = 2
  selections.value = {}
  error.value = ""
  notice.value = ""
}

async function nextFromStep1() {
  error.value = ""
  try {
    if (!sourceCourseId.value) throw new Error(t("Select source course"))
    loading.value = true

    if (copyOption.value === "select_items") {
      // Get resource tree of source; ResourceSelector normalizes internally
      const data = await svc.fetchCopyResources(node.value, sourceCourseId.value)
      tree.value = Array.isArray(data.tree) ? data.tree : []
      notices.value = data.warnings || []
      step.value = 3
    } else {
      step.value = 2
    }
  } catch (e) {
    error.value = e?.response?.data?.error || e?.message || t("Error loading resources.")
  } finally {
    loading.value = false
  }
}

async function doCopy() {
  error.value = ""
  notice.value = ""
  try {
    if (!sourceCourseId.value) throw new Error(t("Select source course"))
    loading.value = true

    const payload = {
      sourceCourseId: sourceCourseId.value,
      copyOption: copyOption.value,
      resetDates: !!resetDates.value,
      sameFileNameOption: sameFileNameOption.value,
      resources: selections.value,
    }

    const res = await svc.copyFromCourse(node.value, payload)
    notice.value = res.message || t("Copy completed")
    // The page redirects right away: a persistent toast is the only message the user will see.
    if (res.failedTools?.length) {
      showWarningNotification(t("Copy may be incomplete. Check the destination before retrying."), { persistent: true })
    }
    if (res.scormImportDisabled) {
      showWarningNotification(
        t(
          "SCORM learning paths were not imported. To import them, enable SCORM import within course import in the learning path settings.",
        ),
        { persistent: true },
      )
    }
    if (res.gradebookKept) {
      showWarningNotification(
        t("The assessments were not copied because the destination already has marks or certificates of its learners."),
        { persistent: true },
      )
    }
    step.value = 4

    if (res.redirectUrl) {
      const [rawPath, rawQuery = ""] = res.redirectUrl.split("?")
      const pathname = rawPath.replace(/^https?:\/\/[^/]+/, "") || "/"
      const backendQuery = Object.fromEntries(new URLSearchParams(rawQuery).entries())
      const keep = {}

      for (const k of ["gradebook", "origin"]) {
        if (route.query[k] != null) {
          keep[k] = route.query[k]
        }
      }

      router.push({ path: pathname, query: { ...backendQuery, ...keep } })
    }
  } catch (e) {
    error.value = e?.response?.data?.error || t("Copy failed")
  } finally {
    loading.value = false
  }
}
</script>
