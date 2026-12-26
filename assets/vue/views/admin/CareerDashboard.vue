<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t('Careers and promotions')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminSessionsSection' }"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
      />
      <BaseButton
        v-if="loaded"
        :label="t('Careers')"
        :route="{ name: 'AdminCareerList' }"
        icon="list"
        type="primary-text"
        only-icon
        size="small"
      />
      <BaseButton
        v-if="canManage"
        :label="t('Promotions')"
        :route="{ name: 'AdminPromotionList' }"
        icon="promotion"
        type="primary-text"
        only-icon
        size="small"
      />
    </SectionHeader>
    <div
      v-if="loaded"
      class="grid w-full max-w-xl grid-cols-1 gap-3 sm:grid-cols-[minmax(0,1fr)_auto] sm:items-start"
    >
      <BaseSelect
        id="career_filter"
        v-model="careerId"
        name="filter"
        :label="t('Career')"
        :options="careerOptions"
        filter
      />
      <BaseButton
        type="primary-text"
        icon="refresh"
        :label="t('All')"
        :disabled="careerId === 0"
        only-icon
        size="small"
        @click="careerId = 0"
      />
    </div>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <ProgressSpinner
      v-if="loading"
      class="mx-auto"
    />
    <Message
      v-else-if="loaded && !visibleCareers.length"
      severity="info"
      :closable="false"
    >
      {{ t("No results found") }}
    </Message>
    <section
      v-for="career in visibleCareers"
      :key="career.id"
      class="min-w-0 rounded-lg border border-gray-20 p-4"
    >
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2 class="break-words">{{ career.title }}</h2>
        <BaseButton
          v-if="canManage"
          type="secondary-text"
          icon="pencil"
          :label="t('Edit')"
          :route="{ name: 'AdminCareerEdit', params: { id: career.id } }"
          only-icon
          size="small"
        />
      </div>
      <div
        v-if="career.description"
        class="mb-3 break-words text-gray-90"
        v-html="safeHtml(career.description)"
      />
      <BaseTable
        :values="rowsFor(career)"
        data-key="key"
        :text-for-empty="t('No results found')"
      >
        <Column
          field="promotionTitle"
          :header="t('Promotion')"
        >
          <template #body="{ data }">
            <BaseAppLink
              v-if="canManage"
              class="table-link"
              :to="{ name: 'AdminPromotionEdit', params: { id: data.promotionId } }"
            >
              {{ data.promotionTitle }}
            </BaseAppLink>
            <span v-else>{{ data.promotionTitle }}</span>
          </template>
        </Column>
        <Column
          field="sessionTitle"
          :header="t('Session')"
        >
          <template #body="{ data }">
            <BaseAppLink
              v-if="data.sessionId"
              class="table-link"
              :to="{ name: 'AdminSessionOverview', query: { id_session: data.sessionId } }"
              >{{ data.sessionTitle }}</BaseAppLink
            >
            <span v-else>—</span>
          </template>
        </Column>
        <Column :header="t('Courses')">
          <template #body="{ data }">
            <ul
              v-if="data.courses.length"
              class="space-y-1"
            >
              <li
                v-for="course in data.courses"
                :key="course.id"
              >
                <BaseAppLink
                  class="table-link"
                  :to="{ name: 'CourseHome', params: { id: course.id }, query: { sid: data.sessionId } }"
                >
                  {{ course.title }}
                </BaseAppLink>
              </li>
            </ul>
            <span
              v-else-if="data.sessionId"
              class="text-gray-90"
              >{{ t("No courses") }}</span
            >
            <span v-else>—</span>
          </template>
        </Column>
      </BaseTable>
    </section>
  </div>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Message from "primevue/message"
import ProgressSpinner from "primevue/progressspinner"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"
import { sanitizeHtmlWithSafeLinks } from "../../utils/sanitizeHtml"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const items = ref([])
const loading = ref(false)
const loaded = ref(false)
const canManage = ref(false)
const error = ref("")

function queryCareer() {
  const value = route.query.filter
  return typeof value === "string" && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) ? Number(value) : 0
}

const careerId = ref(queryCareer())
const careerOptions = computed(() => [
  { value: 0, label: t("All") },
  ...items.value.map((item) => ({ value: item.id, label: item.title })),
])
const visibleCareers = computed(() =>
  careerId.value ? items.value.filter((item) => item.id === careerId.value) : items.value,
)

watch(
  () => route.query.filter,
  () => {
    careerId.value = queryCareer()
  },
)
watch(careerId, (value) => {
  if (value !== queryCareer()) {
    router.replace({ query: { ...route.query, filter: value ? String(value) : undefined } })
  }
})

function safeHtml(value) {
  return sanitizeHtmlWithSafeLinks(value, { FORBID_TAGS: ["form", "input", "button", "iframe", "object", "embed"] })
}

function rowsFor(career) {
  return career.promotions.flatMap((promotion) => {
    const fields = { promotionId: promotion.id, promotionTitle: promotion.title }
    if (!promotion.sessions.length)
      return [{ ...fields, key: `p-${promotion.id}`, sessionId: null, sessionTitle: "", courses: [] }]
    return promotion.sessions.map((session) => ({
      ...fields,
      key: `s-${session.id}`,
      sessionId: session.id,
      sessionTitle: session.title,
      courses: session.courses,
    }))
  })
}

onMounted(async () => {
  loading.value = true
  try {
    const response = await baseService.get(
      "/admin/career-dashboard-data",
      { cid: 0, sid: 0, gid: 0 },
      { skipCourseContext: true },
    )
    if (!Array.isArray(response.items)) throw new Error("Invalid career dashboard response")
    items.value = response.items
    canManage.value = response.canManage === true
    loaded.value = true
  } catch (exception) {
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    loading.value = false
  }
})
</script>
