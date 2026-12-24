<template>
  <div class="space-y-6">
    <MaintenanceSteps
      :current="step"
      :steps="[t('Options'), t('Select items'), t('Create .mbz')]"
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
      class="grid grid-cols-1 gap-4 lg:grid-cols-2"
    >
      <div>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Backup scope')"
          size="4"
        />

        <BaseRadioButton
          id="backup_scope-full"
          v-model="scope"
          :label="t('Full course')"
          name="backup_scope"
          value="full"
        />
        <BaseRadioButton
          id="backup_scope-selected"
          v-model="scope"
          :label="t('Let me select learning objects')"
          name="backup_scope"
          value="selected"
        />

        <BaseMessage
          class="mt-3"
          type="warning"
        >
          {{ t("Selected items will be the only ones included in the exported file.") }}
        </BaseMessage>
      </div>

      <div class="space-y-3">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Moodle export')"
          size="4"
        />

        <BaseSelect
          id="moodle-version"
          v-model="moodleVersion"
          :label="t('Moodle version')"
          :options="moodleVersionOptions"
          name="moodle_version"
        />

        <div class="grid grid-cols-1 gap-3 sm:grid-cols-2">
          <div class="sm:col-span-1">
            <BaseInputText
              id="moodle-admin-id"
              v-model.trim="adminId"
              :label="t('Admin ID')"
              name="admin_id"
              required
              :placeholder="t('Internal integer user id')"
            />
            <p class="mt-1 text-caption text-gray-90">
              {{ t("Moodle requires an internal user id stored in XML. If in doubt, use 1.") }}
            </p>
          </div>

          <div class="sm:col-span-1">
            <BaseInputText
              id="moodle-admin-login"
              v-model.trim="adminLogin"
              :label="t('Administrator login')"
              name="admin_login"
              required
              :placeholder="t('Username to appear as owner of imported items')"
            />
          </div>

          <div class="sm:col-span-2">
            <BaseInputText
              id="moodle-admin-email"
              v-model.trim="adminEmail"
              :label="t('Administrator e-mail')"
              name="admin_email"
              type="email"
              required
              :placeholder="t('Email to use in the archive metadata')"
            />
          </div>
        </div>

        <BaseMessage
          class="mt-2"
          type="info"
        >
          {{ t("A .mbz file will be generated. You will be able to download it once finished.") }}
        </BaseMessage>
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
          :label="scope === 'selected' ? t('Continue') : t('Create .mbz')"
          icon="arrow-right"
          :type="scope === 'selected' ? 'primary' : 'success'"
          :disabled="loading || !canContinueFromStep1"
          @click="nextFromStep1"
        />
      </div>
    </section>

    <!-- STEP 2: Select items -->
    <section
      v-if="step === 2"
      class="space-y-4"
    >
      <ResourceSelector
        :groups="tree"
        v-model="selections"
        :title="t('Select resources to include')"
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
          :label="t('Create .mbz')"
          icon="download"
          type="success"
          :disabled="loading"
          @click="doExport"
        />
      </div>
    </section>

    <!-- STEP 3: Done -->
    <section v-if="step === 3">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Export completed')"
        size="3"
      />
      <p class="text-body-2 text-gray-90">
        {{ t("Your Moodle backup has been created. You can find it in the course backups list.") }}
      </p>
    </section>

    <MaintenanceLoader v-if="loading" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import svc from "../../services/courseMaintenance"
import ResourceSelector from "../../components/coursemaintenance/ResourceSelector.vue"
import MaintenanceSteps from "../../components/coursemaintenance/MaintenanceSteps.vue"
import MaintenanceLoader from "../../components/coursemaintenance/MaintenanceLoader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseRadioButton from "../../components/basecomponents/BaseRadioButton.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()
const node = ref(Number(route.params.node || 0))

/* Options for the Moodle version select (brand names — not translated) */
const moodleVersionOptions = [
  { label: "Moodle 3.x", value: "3" },
  { label: "Moodle 4.x", value: "4" },
]

/* UI */
const step = ref(1)
const loading = ref(false)
const error = ref("")
const notice = ref("")

/* Options */
const scope = ref("full") // 'full' | 'selected'
const moodleVersion = ref("4") // '3' | '4'
const adminId = ref("")
const adminLogin = ref("")
const adminEmail = ref("")

/* Selector (Step 2) */
const tree = ref([]) // groups from backend
const selections = ref({}) // v-model for ResourceSelector

const canContinueFromStep1 = computed(() => {
  const idOk = /^\d+$/.test(adminId.value.trim())
  return idOk && adminLogin.value.trim() !== "" && adminEmail.value.trim() !== ""
})

onMounted(async () => {
  try {
    loading.value = true
    const data = await svc.moodleExportOptions(node.value)
    moodleVersion.value = String(data?.defaults?.moodleVersion || "4")

    const adm = data?.defaults?.admin || {}
    if (!adminId.value) adminId.value = String(adm.id || "")
    if (!adminLogin.value) adminLogin.value = String(adm.username || "")
    if (!adminEmail.value) adminEmail.value = String(adm.email || "")
  } catch {
  } finally {
    loading.value = false
  }
})

function resetAll() {
  scope.value = "full"
  moodleVersion.value = "4"
  adminId.value = ""
  adminLogin.value = ""
  adminEmail.value = ""
  selections.value = {}
  step.value = 1
  error.value = ""
  notice.value = ""
}

async function nextFromStep1() {
  error.value = ""
  notice.value = ""
  if (!canContinueFromStep1.value) {
    error.value = t("Please complete all required fields.")
    return
  }

  if (scope.value === "selected") {
    try {
      loading.value = true
      const data = await svc.moodleExportResources(node.value)
      tree.value = Array.isArray(data.tree) ? data.tree : []
      step.value = 2
    } catch (e) {
      error.value = e?.response?.data?.error || e?.message || t("Error loading resources.")
    } finally {
      loading.value = false
    }
  } else {
    await doExport()
  }
}

async function doExport() {
  error.value = ""
  notice.value = ""
  try {
    loading.value = true
    const payload = {
      moodleVersion: moodleVersion.value, // '3' | '4'
      scope: scope.value, // 'full' | 'selected'
      adminId: adminId.value.trim(),
      adminLogin: adminLogin.value.trim(),
      adminEmail: adminEmail.value.trim(),
      resources: scope.value === "selected" ? selections.value : undefined,
    }

    const res = await svc.moodleExportExecute(node.value, payload)

    notice.value = res?.message || t("Export finished.")
    step.value = 3
  } catch (e) {
    error.value = e?.response?.data?.error || e?.message || t("Failed to create Moodle backup.")
  } finally {
    loading.value = false
  }
}
</script>
