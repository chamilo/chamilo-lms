<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useNotification } from "../../composables/notification"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const { showSuccessNotification } = useNotification()
const endpoint = "/admin/student-linking-requests-data"
const config = { skipCourseContext: true }
const selected = ref("")
const current = ref(null)
const pending = ref([])
const linked = ref([])
const ready = ref(false)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const selectedId = computed(() => selected.value?.id ?? null)
const showTables = computed(() => current.value && current.value.id === selectedId.value)
const messages = {
  accept: "Student linking request accepted",
  reject: "Student linking request rejected",
  remove: "Student link removed",
}
let loadSequence = 0

function report(exception) {
  const message = exception?.response?.data?.error
  if (exception?.response?.status === 403) {
    ready.value = false
    error.value = t("Access denied")
    return
  }
  error.value = t(typeof message === "string" ? message : "An error occurred. Please try again.")
}

async function search(query) {
  try {
    const data = await baseService.get(`${endpoint}/search`, { q: query }, config)
    return data.items
  } catch (exception) {
    report(exception)
    return []
  }
}

async function load(id) {
  const sequence = ++loadSequence
  loading.value = true
  error.value = ""
  current.value = null
  pending.value = []
  linked.value = []
  try {
    const data = await baseService.get(id ? `${endpoint}/${id}` : endpoint, {}, config)
    if (sequence !== loadSequence) return
    ready.value = true
    if (id) {
      current.value = data.hrm
      selected.value = data.hrm
      pending.value = data.pending
      linked.value = data.linked
    } else {
      selected.value = ""
    }
  } catch (exception) {
    if (sequence === loadSequence) {
      if (exception?.response?.status === 404) {
        // An old bookmarked HR manager may no longer belong to this portal.
        ready.value = true
        selected.value = ""
      }
      report(exception)
    }
  } finally {
    if (sequence === loadSequence) loading.value = false
  }
}

function queryId() {
  const id = route.query.hrm
  return typeof id === "string" && /^[1-9]\d*$/.test(id) ? id : null
}

async function filter() {
  if (!selectedId.value || loading.value || saving.value) return
  const id = String(selectedId.value)
  if (queryId() === id) {
    await load(id)
  } else {
    await router.replace({ query: { ...route.query, hrm: id } })
  }
}

function change(row, action) {
  const hrmId = current.value?.id
  if (!hrmId || saving.value || loading.value) return
  requireConfirmation({
    accept: async () => {
      if (saving.value || loading.value || current.value?.id !== hrmId || selectedId.value !== hrmId) return
      saving.value = true
      error.value = ""
      try {
        await baseService.post(`${endpoint}/${hrmId}/${row.id}/${action}`, {}, {}, config)
        showSuccessNotification(t(messages[action]))
        if (queryId() === String(hrmId)) await load(hrmId)
      } catch (exception) {
        if (queryId() === String(hrmId)) {
          await load(hrmId)
          report(exception)
        }
      } finally {
        saving.value = false
      }
    },
  })
}

watch(() => route.query.hrm, () => load(queryId()))
onMounted(() => load(queryId()))
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader :title="t('Student linking requests')" />
    <p v-if="error" class="text-danger" role="alert">{{ error }}</p>
    <form v-if="ready" class="flex flex-wrap items-start gap-3" @submit.prevent="filter">
      <div class="w-full lg:w-1/2">
        <BaseAutocomplete
          id="student-linking-hrm"
          v-model="selected"
          :label="t('Human Resources Manager')"
          option-label="label"
          :search="search"
          :disabled="loading || saving"
        />
      </div>
      <BaseButton :label="t('Filter')" icon="filter" is-submit :disabled="!selectedId || saving" :is-loading="loading" />
    </form>
    <template v-if="showTables">
      <section class="flex flex-col gap-2" aria-labelledby="pending-linking-requests">
        <h2 id="pending-linking-requests" class="text-lg font-semibold">{{ t('Student linking requests') }}</h2>
        <BaseTable :values="pending" :total-items="pending.length" :is-loading="loading" data-key="id" :text-for-empty="t('No results found')">
          <Column field="name" :header="t('Student')" sortable>
            <template #body="{ data }">
              <BaseAppLink :url="`/main/my_space/myStudents.php?student=${data.userId}`">{{ data.name }}</BaseAppLink>
            </template>
          </Column>
          <Column :header="t('Detail')">
            <template #body="{ data }">
              <div class="flex gap-2">
                <BaseButton :label="t('Accept')" icon="confirm" type="success-text" only-icon size="small" :disabled="saving || loading" @click="change(data, 'accept')" />
                <BaseButton :label="t('Reject')" icon="close" type="danger-text" only-icon size="small" :disabled="saving || loading" @click="change(data, 'reject')" />
              </div>
            </template>
          </Column>
        </BaseTable>
      </section>
      <section class="flex flex-col gap-2" aria-labelledby="linked-students">
        <h2 id="linked-students" class="text-lg font-semibold">{{ t('Linked to student') }}</h2>
        <BaseTable :values="linked" :total-items="linked.length" :is-loading="loading" data-key="id" :text-for-empty="t('No results found')">
          <Column field="name" :header="t('Student')" sortable>
            <template #body="{ data }">
              <BaseAppLink :url="`/main/my_space/myStudents.php?student=${data.userId}`">{{ data.name }}</BaseAppLink>
            </template>
          </Column>
          <Column :header="t('Detail')">
            <template #body="{ data }">
              <BaseButton :label="t('Remove')" icon="delete" type="danger-text" only-icon size="small" :disabled="saving || loading" @click="change(data, 'remove')" />
            </template>
          </Column>
        </BaseTable>
      </section>
    </template>
  </div>
</template>
