<template>
  <div class="space-y-6">
    <MaintenanceSteps
      :current="step"
      :steps="[t('Options'), t('Select items'), t('Recycle course')]"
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

    <!-- STEP 1: Options -->
    <section
      v-if="step === 1"
      class="space-y-4"
    >
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Recycling options')"
        size="4"
      />

      <BaseRadioButton
        id="recycle_option-full_recycle"
        v-model="recycleOption"
        :label="t('Delete everything')"
        name="recycle_option"
        value="full_recycle"
      />
      <BaseRadioButton
        id="recycle_option-select_items"
        v-model="recycleOption"
        :label="t('Let me select learning objects')"
        name="recycle_option"
        value="select_items"
      />

      <div
        v-if="recycleOption === 'full_recycle'"
        class="mt-2"
      >
        <div class="w-64">
          <BaseInputText
            id="recycle-course-code-confirmation"
            v-model.trim="confirm"
            :label="t('Type the course code to confirm')"
            name="course_code_confirmation"
            :placeholder="courseCode"
            autocomplete="off"
          />
        </div>
      </div>

      <BaseMessage type="warning">
        {{ t("This will remove or reset selected resources. This action cannot be undone.") }}
      </BaseMessage>

      <div class="flex justify-end gap-3">
        <BaseButton
          :label="recycleOption === 'select_items' ? t('Continue') : t('Recycle course')"
          :icon="recycleOption === 'select_items' ? 'arrow-right' : 'delete'"
          :type="recycleOption === 'select_items' ? 'primary' : 'danger'"
          :disabled="loading"
          @click="nextFromStep1"
        />
      </div>
    </section>

    <!-- STEP 2: Tree selection -->
    <section v-if="step===2" class="space-y-4">
      <ResourceSelector
        :groups="tree"
        v-model="selections"
        :title="t('Select resources to recycle')"
        :emptyText="t('No resources available in this course.')"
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
          :label="t('Recycle selected')"
          icon="delete"
          type="danger"
          :disabled="loading"
          @click="doRecycle"
        />
      </div>
    </section>

    <!-- STEP 3: Done -->
    <section v-if="step === 3">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Recycle is finished')"
        size="3"
      />
    </section>

    <MaintenanceLoader v-if="loading" />
  </div>
</template>

<script setup>
/* All strings/comments in English */
import { ref, onMounted, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import svc, { courseContextParams } from "../../services/courseMaintenance"
import ResourceSelector from "../../components/coursemaintenance/ResourceSelector.vue"
import MaintenanceSteps from "../../components/coursemaintenance/MaintenanceSteps.vue"
import MaintenanceLoader from "../../components/coursemaintenance/MaintenanceLoader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseRadioButton from "../../components/basecomponents/BaseRadioButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()

/** Current resource node id (from route param) */
const node = ref(Number(route.params.node || 0))
watch(() => route.params.node, (v) => { node.value = Number(v || 0) })

/** Current course code (only for placeholder confirmation) */
const courseCode = ref(window?.chamilo?.course?.code || "")

/** UI state */
const step = ref(1)
const loading = ref(false)
const error = ref("")
const notice = ref("")

/** Options */
const recycleOption = ref("select_items") // 'full_recycle' | 'select_items'
const confirm = ref("")                   // confirmation text for full_recycle

/** Selection model for the tree: { [type]: { [id]: 1 } } */
const tree = ref([])        // groups from backend
const selections = ref({})  // v-model passed to ResourceSelector

onMounted(async () => {
  // If you later add an endpoint to load defaults, set them here.
  recycleOption.value = "select_items"
})

/** Step 1 -> Step 2 or execute immediately if full_recycle */
async function nextFromStep1() {
  error.value = ""; notice.value = ""
  if (recycleOption.value === "full_recycle") {
    return doRecycle()
  }
  try {
    loading.value = true

    const data = await svc.fetchRecycleResources(node.value)

    tree.value = Array.isArray(data.tree) ? data.tree : []
    // ResourceSelector normalizes the tree internally via its composable.
    step.value = 2
  } catch (e) {
    error.value = e?.response?.data?.error || e?.message || t("Error loading resources.")
  } finally {
    loading.value = false
  }
}

/** Execute recycle on backend */
async function doRecycle() {
  error.value = ""; notice.value = ""
  try {
    loading.value = true
    const payload = {
      // API expects something like: { recycleOption: 'full_recycle'|'select_items', confirm?: string, resources?: map }
      recycleOption: recycleOption.value,
      confirm: recycleOption.value === "full_recycle" ? confirm.value : undefined,
      resources: recycleOption.value === "select_items" ? selections.value : undefined,
    }
    const res = await svc.recycleExecute(node.value, payload)
    notice.value = res?.message || t("Recycle is finished")
    step.value = 3
  } catch (e) {
    error.value = e?.response?.data?.error || t("Failed to recycle course.")
  } finally {
    loading.value = false
  }
}
</script>
