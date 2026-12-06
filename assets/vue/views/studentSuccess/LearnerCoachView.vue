<template>
  <div class="flex flex-col gap-4">
    <SectionHeader :title="t('My learning coach')" />
    <p>{{ t("Request personal study advice based on a sample of your learning activity.") }}</p>
    <Message v-if="error" severity="warn" :closable="false">{{ t(error) }}</Message>
    <p v-if="loading" role="status" aria-live="polite">{{ t("Loading") }}</p>
    <template v-if="status?.enabled">
      <section class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
        <h2 class="font-semibold">{{ t("Privacy notice") }}</h2>
        <p>{{ t("The AI service configured by your institution receives aggregate activity counts and learning path progress. It does not receive your name, email, files, answers or teacher instructions.") }}</p>
        <p>{{ t(status.shareWithTeachers ? "Your teachers may see analyses created after you accept this notice." : "Your analyses are not shared with teachers through course reporting.") }}</p>
        <p>{{ status.retentionDays ? t("Analysis content is retained for {0} days when scheduled cleanup is enabled.", [status.retentionDays]) : t("Analysis content is retained until you delete it.") }}</p>
        <p>{{ t("You can delete your analyses from the history below. Deleting a result does not reset your quota.") }}</p>
        <template v-if="!status.noticeAccepted">
          <BaseCheckbox v-model="accepted" id="learner-coach-notice" name="learner_coach_notice" :label="t('I understand')" :disabled="busy" />
          <BaseButton :label="t('Continue')" type="success" :disabled="!accepted || busy" @click="acceptNotice" />
        </template>
      </section>
      <section class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
        <h2 class="font-semibold">{{ t("Analyse my progress") }}</h2>
        <p>{{ status.quota.remaining === null ? t("Unlimited analyses") : t("{0} analyses remaining out of {1}", [status.quota.remaining, status.quota.limit]) }}</p>
        <p>{{ t("Quota period ends: {0}", [formatDate(status.quota.periodEnd)]) }}</p>
        <Message v-if="status.blockedReason" severity="info" :closable="false">
          {{ t(messageFor(status.blockedReason)) }}
          <span v-if="status.quota.nextAllowedAt">{{ t("Try again from {0}", [formatDate(status.quota.nextAllowedAt)]) }}</span>
        </Message>
        <BaseButton :label="t('Analyse my progress')" icon="robot" type="success" :disabled="busy || !status.noticeAccepted || !!status.blockedReason" @click="analyse" />
        <p v-if="analysing" role="status" aria-live="polite">{{ t("Looking at your results…") }}</p>
      </section>
      <LearnerCoachResult v-if="result" :item="result" />
      <section class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
        <h2 class="font-semibold">{{ t("History") }}</h2>
        <p v-if="!history.items.length">{{ t("No results found") }}</p>
        <BaseTable v-else :values="history.items" data-key="id">
          <Column :header="t('Date')">
            <template #body="{ data }">{{ formatDate(data.completedAt) }}</template>
          </Column>
          <Column :header="t('Summary')">
            <template #body="{ data }">{{ data.analysis.summary }}</template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div class="flex gap-2">
                <BaseButton :label="t('View')" type="primary-text" icon="eye-on" only-icon size="small" :disabled="busy" @click="result = data" />
                <BaseButton :label="t('Delete')" type="danger-text" icon="delete" only-icon :disabled="busy" @click="confirmDelete(data.id)" />
              </div>
            </template>
          </Column>
        </BaseTable>
        <div class="flex flex-wrap gap-2">
          <BaseButton :label="t('Previous')" type="secondary" :disabled="page <= 1 || busy" @click="changePage(page - 1)" />
          <BaseButton :label="t('Next')" type="secondary" :disabled="!history.hasNext || busy" @click="changePage(page + 1)" />
          <BaseButton v-if="history.items.length || page > 1" :label="t('Delete all my analyses')" type="danger" :disabled="busy" @click="confirmDelete(null)" />
        </div>
      </section>
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch, onBeforeUnmount } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LearnerCoachResult from "../../components/studentSuccess/LearnerCoachResult.vue"
import { useRouteCourseContext } from "../../composables/useRouteCourseContext"
import { useConfirmation } from "../../composables/useConfirmation"
import learnerCoachService from "../../services/learnerCoachService"

const { t } = useI18n()
const { cid, sid } = useRouteCourseContext()
const { requireConfirmation } = useConfirmation()
const status = ref(null)
const accepted = ref(false)
const history = ref({ items: [], hasNext: false })
const page = ref(1)
const result = ref(null)
const loading = ref(false)
const busy = ref(false)
const analysing = ref(false)
const error = ref("")
let generation = 0

const messages = {
  feature_disabled: "Personal analyses are not enabled in this course.",
  course_analysis_unavailable: "Your teacher has not prepared this course for personal analyses yet.",
  exam_in_progress: "Personal analyses are paused while you are taking a test.",
  request_in_progress: "Your analysis is already being prepared…",
  cooldown: "You just received an analysis. Try the suggested next steps before requesting another.",
  quota_exceeded: "You have used all your analyses for this period.",
  budget_exhausted: "The analysis is not available right now. Please try again later or ask your teacher.",
  provider_quota: "The analysis is not available right now. Please try again later or ask your teacher.",
  provider_error: "The analysis could not be completed. Please try again later.",
  unsafe_or_empty_output: "The analysis could not be completed. Please try again later.",
  notice_required: "Please accept the current privacy notice first.",
  notice_changed: "Please accept the current privacy notice first.",
  not_found: "No results found",
}
const messageFor = (code) => messages[code] || "An error occurred"
const formatDate = (value) => (value ? new Date(value).toLocaleString() : "")
const context = computed(() => [Number(cid.value), Number(sid.value || 0)])

async function reload(token = generation, target = context.value, targetPage = page.value) {
  const configuration = await learnerCoachService.status(...target)
  const items = await learnerCoachService.history(...target, targetPage)
  if (token === generation) {
    status.value = configuration
    history.value = items
  }
}

async function load() {
  const token = ++generation
  const target = context.value
  status.value = null
  result.value = null
  accepted.value = false
  page.value = 1
  history.value = { items: [], hasNext: false }
  error.value = ""
  busy.value = false
  analysing.value = false
  loading.value = true
  try {
    if (target[0] > 0) await reload(token, target, 1)
  } catch (e) {
    if (token === generation) error.value = messageFor(e?.response?.data?.code || (e?.response?.status === 403 ? "feature_disabled" : ""))
  } finally {
    if (token === generation) loading.value = false
  }
}

async function perform(action, analysis = false, refresh = true) {
  if (busy.value) return
  const token = generation
  const target = context.value
  busy.value = true
  analysing.value = analysis
  error.value = ""
  try {
    const data = await action(target)
    if (token !== generation) return
    if (analysis) {
      result.value = data
      page.value = 1
    }
    if (refresh) await reload(token, target)
  } catch (e) {
    if (token !== generation) return
    error.value = messageFor(e?.response?.data?.code)
    try { await reload(token, target) } catch (refreshError) {
      if (token === generation && refreshError?.response?.status === 403) {
        status.value = null
        result.value = null
        history.value = { items: [], hasNext: false }
      }
    }
  } finally {
    if (token === generation) {
      busy.value = false
      analysing.value = false
    }
  }
}

function acceptNotice() {
  const version = status.value?.noticeVersion
  if (accepted.value && version) perform((target) => learnerCoachService.acceptNotice(...target, version))
}
function analyse() {
  perform((target) => learnerCoachService.analyse(...target), true)
}
function changePage(nextPage) {
  page.value = nextPage
  perform(() => Promise.resolve())
}
function confirmDelete(id) {
  const token = generation
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: () => {
      if (token !== generation) return
      return perform(async (target) => {
        await learnerCoachService.remove(...target, id)
        if (token === generation) {
          if (id === null || result.value?.id === id) result.value = null
          page.value = 1
        }
      })
    },
  })
}
watch(context, load, { immediate: true })
onBeforeUnmount(() => { ++generation })
</script>
