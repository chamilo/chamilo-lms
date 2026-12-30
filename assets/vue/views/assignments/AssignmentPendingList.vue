<template>
  <section class="space-y-6">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Pending assignments')"
      icon="clipboard-check"
      size="3"
    >
      <BaseButton
        :label="t('Back to my courses')"
        :route="{ name: 'MyCourses' }"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
    </SectionHeader>

    <p class="text-body-2 text-gray-90">
      {{
        t(
          "You will find below all the work that have been submitted by students in one of your course (it could be in the base course or in a course in a session). You can filter the list selecting a specific course or a work status.",
        )
      }}
    </p>

    <form @submit.prevent="applyFilters">
      <div class="grid grid-cols-1 gap-x-4 md:grid-cols-[minmax(0,1fr)_16rem_16rem_auto]">
        <BaseSelect
          id="pending-assignment-course"
          v-model="filters.course"
          :label="t('Course')"
          name="course"
          :options="courseSelectOptions"
          option-label="label"
          option-value="value"
        />

        <BaseSelect
          id="pending-assignment-status"
          v-model="filters.status"
          :label="t('Status')"
          name="status"
          :options="statusOptions"
          option-label="label"
          option-value="value"
        />

        <BaseSelect
          id="pending-assignment-highlight"
          v-model="filters.highlight"
          :label="t('Highlighted in the gradebook')"
          name="highlight"
          :options="highlightOptions"
          option-label="label"
          option-value="value"
        />

        <div class="flex items-start justify-end gap-2">
          <BaseButton
            :disabled="isLoading"
            :label="t('Search')"
            icon="search"
            is-submit
            type="primary"
          />
        </div>
      </div>
    </form>

    <BaseTable
      v-model:rows="pageSize"
      :first="(page - 1) * pageSize"
      :is-loading="isLoading"
      :text-for-empty="isLoading ? '' : t('No results found')"
      :total-items="totalItems"
      :values="items"
      data-key="rowKey"
      lazy
      @page="onPage"
      @sort="onSort"
    >
      <Column
        :header="t('Course')"
        field="course"
        sortable
      >
        <template #body="{ data }">{{ data.courseTitle }}</template>
      </Column>

      <Column
        :header="t('Assignment')"
        field="assignment"
        sortable
      >
        <template #body="{ data }">{{ data.assignmentTitle }}</template>
      </Column>

      <Column
        :header="t('Student')"
        field="student"
        sortable
      >
        <template #body="{ data }">{{ data.fullName }}</template>
      </Column>

      <Column
        :header="t('Submission')"
        field="title"
        sortable
      >
        <template #body="{ data }">{{ data.title }}</template>
      </Column>

      <Column
        :header="t('Score')"
        field="qualification"
        sortable
      >
        <template #body="{ data }">{{ null === data.qualification ? "-" : data.qualification }}</template>
      </Column>

      <Column
        :header="t('Sent date')"
        field="sentDate"
        sortable
      >
        <template #body="{ data }">
          <span class="whitespace-nowrap">{{ abbreviatedDatetime(data.sentDate) || "-" }}</span>
        </template>
      </Column>

      <Column
        :header="t('Status')"
        field="status"
        sortable
      >
        <template #body="{ data }">
          <BaseTag
            :label="data.reviewed ? t('Reviewed') : t('Not reviewed')"
            :type="data.reviewed ? 'success' : 'info'"
            class="whitespace-nowrap"
          />
        </template>
      </Column>

      <Column :header="t('Correction')">
        <template #body="{ data }">
          <BaseTag
            v-if="data.hasCorrection"
            :label="t('Correction')"
            type="success"
          />
        </template>
      </Column>

      <Column :header="t('Actions')">
        <template #body="{ data }">
          <div class="flex justify-end gap-1">
            <BaseButton
              v-if="data.downloadUuid"
              :label="t('Preview')"
              icon="link-external"
              only-icon
              size="small"
              type="primary-text"
              @click="openPreview(data)"
            />
            <BaseButton
              v-if="data.downloadUuid"
              :label="t('Download')"
              :to-url="downloadUrl(data)"
              icon="download"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              :disabled="isOpeningCorrection"
              :label="t('Correct and rate')"
              icon="reply-all"
              only-icon
              size="small"
              type="success-text"
              @click="openCorrectAndRate(data)"
            />
          </div>
        </template>
      </Column>
    </BaseTable>

    <CorrectAndRateModal
      v-model="showCorrectAndRateDialog"
      :item="correctingItem"
      :parent-node-id="correctingItem?.parentNodeId ?? null"
      @comment-sent="loadSubmissions"
    />
  </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import CorrectAndRateModal from "../../components/assignments/CorrectAndRateModal.vue"
import { useNotification } from "../../composables/notification"
import { useFormatDate } from "../../composables/formatDate"
import assignmentService from "../../services/assignmentService"

// Same values as the endpoint (and the legacy work/pending.php ?status=).
const STATUS_ALL = 1
const STATUS_NOT_REVIEWED = 2
const STATUS_REVIEWED = 3
// Colours of the rows of the gradebook list view, as the endpoint accepts them.
const HIGHLIGHTS = ["yellow", "green"]

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showErrorNotification } = useNotification()
const { abbreviatedDatetime } = useFormatDate()

const isLoading = ref(false)
const items = ref([])
const totalItems = ref(0)
const courseOptions = ref([])
const page = ref(1)
const pageSize = ref(20)
const sort = reactive({ field: "sentDate", order: "desc" })

const showCorrectAndRateDialog = ref(false)
const correctingItem = ref(null)
const isOpeningCorrection = ref(false)

// Keys of the course context that the correction dialog puts in the URL; not filters of this page.
const COURSE_CONTEXT_KEYS = ["cid", "sid", "gid"]

const filters = reactive({
  course: readQueryNumber("course", 0),
  status: readQueryNumber("status", STATUS_ALL),
  highlight: readQueryHighlight(),
})

const statusOptions = computed(() => [
  { label: t("All"), value: STATUS_ALL },
  { label: t("Not reviewed"), value: STATUS_NOT_REVIEWED },
  { label: t("Reviewed"), value: STATUS_REVIEWED },
])

const highlightOptions = computed(() => [
  { label: t("None"), value: "" },
  { label: t("Yellow"), value: "yellow" },
  { label: t("Green"), value: "green" },
])

const courseSelectOptions = computed(() => [
  { label: t("All"), value: 0 },
  ...courseOptions.value.map((course) => ({ label: course.title, value: course.id })),
])

function readQueryHighlight() {
  const raw = Array.isArray(route.query.highlight) ? route.query.highlight[0] : route.query.highlight

  return HIGHLIGHTS.includes(raw) ? raw : ""
}

function readQueryNumber(name, fallback) {
  const raw = Array.isArray(route.query[name]) ? route.query[name][0] : route.query[name]
  const value = Number.parseInt(raw, 10)

  return Number.isInteger(value) && value > 0 ? value : fallback
}

function fileUrl(item) {
  return `/r/assignment/assignments/${encodeURIComponent(item.downloadUuid)}/view`
}

function downloadUrl(item) {
  return `${fileUrl(item)}?mode=download`
}

function isHtmlSubmission(item) {
  return /\.html?$/i.test(String(item?.title || "").trim())
}

/**
 * Same as in the assignment tool: a learner's HTML file is never opened from the platform origin,
 * the correction dialog shows it sanitized instead.
 */
function openPreview(item) {
  if (isHtmlSubmission(item)) {
    openCorrectAndRate(item)

    return
  }

  window.open(fileUrl(item), "_blank", "noopener,noreferrer")
}

function filterQuery(query) {
  return Object.fromEntries(Object.entries(query).filter(([key]) => !COURSE_CONTEXT_KEYS.includes(key)))
}

/**
 * The dialog and the API it calls work in the course (and session) of the submission, read from
 * the URL like everywhere else: put it there while the dialog is open, so that the router loads
 * the contextual roles and the course settings before the dialog opens.
 */
async function openCorrectAndRate(item) {
  isOpeningCorrection.value = true

  try {
    await router.replace({
      query: { ...route.query, cid: String(item.courseId), sid: String(item.sessionId), gid: "0" },
    })

    correctingItem.value = {
      iid: item.id,
      title: item.title,
      description: item.description,
      qualification: item.qualification,
      parentNodeId: item.assignmentNodeId || null,
      publicationParent: {
        title: item.assignmentTitle,
        description: item.assignmentDescription,
        qualification: item.assignmentQualification,
      },
    }
    showCorrectAndRateDialog.value = true
  } finally {
    isOpeningCorrection.value = false
  }
}

watch(showCorrectAndRateDialog, (isOpen) => {
  if (!isOpen && COURSE_CONTEXT_KEYS.some((key) => key in route.query)) {
    router.replace({ query: filterQuery(route.query) })
  }
})

async function loadSubmissions() {
  isLoading.value = true

  try {
    const data = await assignmentService.findPendingSubmissions({
      course: filters.course || undefined,
      status: filters.status,
      highlight: filters.highlight || undefined,
      page: page.value,
      itemsPerPage: pageSize.value,
      sort: sort.field,
      order: sort.order,
    })

    // A submission is listed once per course/session where it is published.
    items.value = (data.items || []).map((item) => ({ ...item, rowKey: `${item.id}-${item.sessionId}` }))
    totalItems.value = Number(data.totalItems || 0)
    courseOptions.value = data.courseOptions || []
  } catch (error) {
    items.value = []
    totalItems.value = 0
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}

function applyFilters() {
  const query = {
    ...(filters.course > 0 ? { course: String(filters.course) } : {}),
    ...(filters.status !== STATUS_ALL ? { status: String(filters.status) } : {}),
    ...(filters.highlight ? { highlight: filters.highlight } : {}),
  }

  // Same filters as in the URL: no navigation happens, so reload here.
  if (JSON.stringify(query) === JSON.stringify(filterQuery(route.query))) {
    page.value = 1
    loadSubmissions()

    return
  }

  // Kept in the URL so that the back link of a submission restores them (the watcher reloads).
  router.replace({ query })
}

function onPage(event) {
  page.value = event.page + 1
  pageSize.value = event.rows
  loadSubmissions()
}

function onSort(event) {
  sort.field = event.sortField || "sentDate"
  sort.order = -1 === event.sortOrder ? "desc" : "asc"
  page.value = 1
  loadSubmissions()
}

watch(
  // A string, not an array: only a change of the filters reloads, not the course context of the dialog.
  () => `${route.query.course ?? ""}|${route.query.status ?? ""}|${route.query.highlight ?? ""}`,
  () => {
    filters.course = readQueryNumber("course", 0)
    filters.status = readQueryNumber("status", STATUS_ALL)
    filters.highlight = readQueryHighlight()
    page.value = 1
    loadSubmissions()
  },
)

onMounted(loadSubmissions)
</script>
