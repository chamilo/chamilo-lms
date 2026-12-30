<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseUserAvatar from "../../components/basecomponents/BaseUserAvatar.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useNotification } from "../../composables/notification"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { showSuccessNotification } = useNotification()
const endpoint = "/social/student-linking-data"
const config = { skipCourseContext: true }
const hrm = ref(null)
const selected = ref([])
const pending = ref([])
const linked = ref([])
const loading = ref(false)
const saving = ref(false)
const error = ref("")

function report(exception) {
  if (exception?.response?.status === 403) {
    hrm.value = null
    selected.value = []
    pending.value = []
    linked.value = []
    error.value = t("Access denied")
    return
  }
  const message = exception?.response?.data?.error
  error.value = t(typeof message === "string" ? message : "An error occurred. Please try again.")
}

async function load() {
  loading.value = true
  try {
    const data = await baseService.get(endpoint, {}, config)
    hrm.value = data.hrm
    pending.value = data.pending
    linked.value = data.linked
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}

async function search(query) {
  try {
    const data = await baseService.get(`${endpoint}/search`, { q: query }, config)
    return data.items.filter((item) => !selected.value.some((student) => student.id === item.id))
  } catch (exception) {
    report(exception)
    return []
  }
}

async function submit() {
  if (!hrm.value || loading.value || saving.value || !selected.value.length || selected.value.length > 100) return
  saving.value = true
  error.value = ""
  try {
    const studentIds = selected.value.map((student) => student.id)
    const data = await baseService.post(endpoint, { studentIds }, {}, config)
    selected.value = []
    showSuccessNotification(t(data.added > 0 ? "Linking request added" : "No new linking requests were needed."))
    await load()
  } catch (exception) {
    report(exception)
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader :title="t('Request linking to student')" />
    <p v-if="error" class="text-danger" role="alert">{{ error }}</p>
    <p v-if="loading && !hrm">{{ t('Loading') }}</p>
    <template v-if="hrm">
      <div class="flex items-center gap-3">
        <BaseUserAvatar :image-url="hrm.avatar" :alt="hrm.name" size="large" />
        <div class="min-w-0">
          <p class="text-sm">{{ t('Human Resources Manager') }}</p>
          <p class="break-words font-semibold">{{ hrm.name }}</p>
          <p class="break-words">{{ hrm.username }}</p>
        </div>
      </div>
      <form class="flex flex-col gap-3" @submit.prevent="submit">
        <div class="w-full lg:w-1/2">
          <BaseAutocomplete
            id="request-linking-students"
            v-model="selected"
            :label="t('Link me to student')"
            option-label="label"
            :is-multiple="true"
            :search="search"
            :disabled="loading || saving"
          />
        </div>
        <p class="text-sm text-gray-90">{{ t('Please select the student you want to request a link to, so the administrators can review and approve your request. Please note that proper administrative procedures should have been followed first to ensure the admin can legally accept your request.') }}</p>
        <div class="flex">
          <BaseButton :label="t('Request linking with student')" icon="confirm" type="success" is-submit :disabled="loading || !selected.length || selected.length > 100" :is-loading="saving" />
        </div>
        <p v-if="selected.length > 100" class="text-danger" role="alert">{{ t('Select no more than 100 students at a time.') }}</p>
      </form>
      <section class="flex flex-col gap-2" aria-labelledby="pending-student-linking">
        <h2 id="pending-student-linking" class="text-lg font-semibold">{{ t('Student linking requests') }}</h2>
        <BaseTable :values="pending" :total-items="pending.length" :is-loading="loading" data-key="id" :text-for-empty="t('No results found')">
          <Column field="name" :header="t('Student')" sortable>
            <template #body="{ data }">
              <div class="flex items-center gap-3">
                <BaseUserAvatar :image-url="data.avatar" :alt="data.name" />
                <span class="break-words">{{ data.name }}</span>
              </div>
            </template>
          </Column>
          <Column field="username" :header="t('Username')" sortable />
        </BaseTable>
      </section>
      <section class="flex flex-col gap-2" aria-labelledby="assigned-students">
        <h2 id="assigned-students" class="text-lg font-semibold">{{ t('List of users assigned to Human Resources manager') }}</h2>
        <BaseTable :values="linked" :total-items="linked.length" :is-loading="loading" data-key="id" :text-for-empty="t('No results found')">
          <Column field="name" :header="t('Student')" sortable>
            <template #body="{ data }">
              <BaseAppLink class="flex items-center gap-3" :url="`/main/my_space/myStudents.php?student=${data.id}`">
                <BaseUserAvatar :image-url="data.avatar" :alt="data.name" />
                <span class="break-words">{{ data.name }}</span>
              </BaseAppLink>
            </template>
          </Column>
          <Column field="username" :header="t('Username')" sortable />
        </BaseTable>
      </section>
    </template>
  </div>
</template>
