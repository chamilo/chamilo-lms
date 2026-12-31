<template>
  <BaseTable
    :is-loading="loading"
    :values="assignments"
    :total-items="assignments.length"
    data-key="id"
  >
    <Column :header="t('Type')">
      <template #body>
        <BaseIcon
          icon="file-text"
          size="small"
        />
      </template>
    </Column>

    <Column :header="t('Title')">
      <template #body="slotProps">
        <BaseAppLink
          :to="getAssignmentDetailLink(slotProps.data)"
          class="table-link flex items-center gap-1"
        >
          {{ slotProps.data.title }}
        </BaseAppLink>
      </template>
    </Column>

    <Column :header="t('Deadline')">
      <template #body="slotProps">
        {{ formatStored(slotProps.data.assignment?.expiresOn) }}
      </template>
    </Column>

    <Column :header="t('Feedback')">
      <template #body="slotProps">
        <BaseButton
          v-if="slotProps.data.latestSubmission?.comments"
          :label="`${slotProps.data.latestSubmission.comments} ${t('Feedback')}`"
          icon="comment"
          size="small"
          type="primary-text"
          @click="openLatestSubmission(slotProps.data)"
        />
        <span v-else>-</span>
      </template>
    </Column>

    <Column :header="t('Last upload')">
      <template #body="slotProps">
        <template v-if="slotProps.data.latestSubmission">
          <span v-if="slotProps.data.latestSubmission.score">
            {{ slotProps.data.latestSubmission.score }} / {{ slotProps.data.qualification }} -
          </span>
          {{ abbreviatedDatetime(slotProps.data.latestSubmission.sentDate) }}
        </template>
        <span v-else>-</span>
      </template>
    </Column>

    <Column
      v-if="othersVisible"
      :header="t('Others')"
    >
      <template #body="slotProps">
        <BaseButton
          :label="t('Others')"
          :route="getOthersLink(slotProps.data)"
          icon="account-group"
          only-icon
          size="small"
          type="primary-text"
        />
      </template>
    </Column>
  </BaseTable>

  <CorrectAndRateModal
    v-if="correctingItem"
    v-model="showCorrectAndRateDialog"
    :item="correctingItem"
    @commentSent="loadAssignments"
  />
</template>

<script setup>
import Column from "primevue/column"
import { ref, onMounted, nextTick } from "vue"
import { useI18n } from "vue-i18n"
import { useFormatDate } from "../../composables/formatDate"
import { useNotification } from "../../composables/notification"
import { useRoute } from "vue-router"
import { getCourseContext } from "../../utils/courseContext"
import assignmentService from "../../services/assignmentService"
import BaseIcon from "../basecomponents/BaseIcon.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseTable from "../basecomponents/BaseTable.vue"
import CorrectAndRateModal from "./CorrectAndRateModal.vue"

const { t, locale } = useI18n()
const { abbreviatedDatetime } = useFormatDate()
const { showErrorNotification } = useNotification()
const route = useRoute()
const { cid, sid, gid } = getCourseContext()

const assignments = ref([])
const loading = ref(false)
const othersVisible = ref(false)

const showCorrectAndRateDialog = ref(false)
const correctingItem = ref(null)

async function openLatestSubmission({ latestSubmission }) {
  try {
    correctingItem.value = await assignmentService.getPublication(latestSubmission.id, {
      cid,
      ...(sid && { sid }),
      ...(gid && { gid }),
    })
    // The dialog loads its content when it goes from closed to open.
    await nextTick()
    showCorrectAndRateDialog.value = true
  } catch (error) {
    showErrorNotification(error)
  }
}

async function loadAssignments() {
  loading.value = true
  try {
    const response = await assignmentService.findStudentAssignments()
    assignments.value = response["hydra:member"].map((item) => ({
      ...item,
      id: item.iid,
    }))
    othersVisible.value = response.othersVisible === true
  } catch (e) {
    showErrorNotification(e)
  } finally {
    loading.value = false
  }
}

onMounted(async () => {
  await loadAssignments()
})

function getNodeIdFromAssignment(item) {
  const rn = item?.resourceNode
  if (rn && typeof rn === "object" && "id" in rn) {
    return Number(rn.id)
  }

  if (typeof rn === "string") {
    const m = rn.match(/(\d+)$/)
    if (m) return Number(m[1])
  }

  if (item?.resourceNodeId) {
    return Number(item.resourceNodeId)
  }

  if (route.params.node) {
    return Number(route.params.node)
  }

  return 0
}

/**
 * Route of the assignment detail, or null (plain text) when the assignment has no id.
 *
 * @param {Object} assignment
 * @returns {Object|null}
 */
function getAssignmentDetailLink(assignment) {
  if (!assignment?.id) return null

  return {
    name: "AssignmentDetail",
    params: { id: assignment.id, node: getNodeIdFromAssignment(assignment) },
    query: { cid, ...(sid && { sid }), ...(gid && { gid }) },
  }
}

function getOthersLink(assignment) {
  return {
    name: "AssignmentOthers",
    params: { id: assignment.id, node: route.params.node },
    query: { cid, ...(sid && { sid }), ...(gid && { gid }) },
  }
}

function pad2(n) {
  return String(n).padStart(2, "0")
}

function getLocalePrefix(localeValue) {
  if (typeof localeValue !== "string" || !localeValue) return "en"
  // Accept both "es_ES" and "es-ES"
  return localeValue.replace("-", "_").split("_")[0]
}

/**
 * Format stored datetime values the same way the DatePicker shows them:
 * - API returns ISO strings with timezone (e.g. +00:00)
 * - Editing form uses new Date(iso) => browser timezone
 * - List must do the same conversion
 */
function formatStored(val) {
  if (!val) return "—"

  const s = String(val)

  // Prefer Date parsing to respect timezone and match the editing form behavior
  const d = new Date(s)
  if (!Number.isNaN(d.getTime())) {
    const day = pad2(d.getDate())
    const month = pad2(d.getMonth() + 1)
    const year = d.getFullYear()
    const hour = pad2(d.getHours())
    const min = pad2(d.getMinutes())

    const prefix = getLocalePrefix(locale.value)
    // Keep the same behavior as BaseCalendar: en => mm/dd, others => dd/mm
    if (prefix === "en") return `${month}/${day}/${year} ${hour}:${min}`
    return `${day}/${month}/${year} ${hour}:${min}`
  }

  // Fallback to legacy regex formatting (kept to avoid regressions)
  const m = s.match(/^(\d{4})-(\d{2})-(\d{2})[ T](\d{2}):(\d{2})/)
  if (m) return `${m[3]}/${m[2]}/${m[1]} ${m[4]}:${m[5]}`

  console.warn("[Assignments] Failed to parse date, falling back to abbreviated", { val: s })
  return abbreviatedDatetime(s)
}
</script>
