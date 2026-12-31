<script setup>
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseAdvancedSettingsButton from "../../components/basecomponents/BaseAdvancedSettingsButton.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseInputNumber from "../../components/basecomponents/BaseInputNumber.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { sanitizeHtmlWithSafeLinks } from "../../utils/sanitizeHtml"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const sessionId = computed(() => {
  const id = route.query.id_session
  return typeof id === "string" && /^\d+$/.test(id) && Number.isSafeInteger(Number(id)) ? Number(id) : 0
})
const endpoint = computed(() => `/admin/session-overview-data/${sessionId.value}`)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const data = ref(null)
const showSubscriptionRequests = ref(false)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const uncertain = ref(false)
const courseRows = ref(20)
const userRows = ref(20)
const duration = ref(null)
const showDuration = ref(false)
let sequence = 0

const properties = computed(() => {
  if (!data.value) return []
  const session = data.value
  const result = []
  if (session.category) result.push({ label: "Session category", value: session.category })
  if (session.duration > 0) result.push({ label: "Duration", value: `${session.duration} ${t("Days")}` })
  else {
    result.push({ label: "Dates shown", value: session.dates.display })
    result.push({ label: "Access dates for students", value: session.dates.access })
    result.push({ label: "Access dates for tutors", value: session.dates.coach })
  }
  result.push({ label: "Visibility after end date", value: session.visibility })
  return result
})

const subscriptionModes = [
  "No request: learners are subscribed as usual",
  "Request approved by an administrator",
  "Request approved by the student boss, then by an administrator",
]

const subscriptionProperties = computed(() => {
  const requests = data.value?.subscriptionRequests
  if (!requests) return []
  const { seats, takenSeats, teachingHours, cost } = requests
  const result = [
    { label: "Subscription request", value: t(subscriptionModes[requests.mode] ?? "Unknown") },
    { label: "Seats occupation", value: null === seats ? `${takenSeats}` : `${takenSeats} / ${seats}` },
    { label: "Teaching hours", value: teachingHours ?? "-" },
    { label: "Cost", value: cost ?? "-" },
  ]
  if (requests.requireInduction && !requests.inductionSession) result.push({ label: "Induction session", value: "-" })
  // The platform's yearly limits of each learner, only those that are set.
  if (requests.maxSessions) result.push({ label: "Maximum sessions per year", value: requests.maxSessions })
  if (requests.maxHours) result.push({ label: "Maximum teaching hours per year", value: requests.maxHours })
  if (requests.maxCost) result.push({ label: "Maximum cost per year", value: requests.maxCost })
  return result
})

function link(path, params = {}) {
  return `/admin/${path}?${new URLSearchParams({ id_session: String(sessionId.value), ...params })}`
}

function safeHtml(value) {
  return sanitizeHtmlWithSafeLinks(value, { FORBID_TAGS: ["form", "input", "button", "iframe", "object", "embed"] })
}

async function load() {
  const current = ++sequence
  if (!sessionId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  error.value = ""
  try {
    const response = await baseService.get(endpoint.value, context, config)
    if (current !== sequence) return
    if (!Array.isArray(response.courses) || !Array.isArray(response.users))
      throw new Error("Invalid session overview response")
    data.value = response
    uncertain.value = false
  } catch (exception) {
    if (current !== sequence) return
    data.value = null
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}

async function runAction(action, id, extra = {}) {
  if (!data.value || data.value.readOnly || saving.value || loading.value || uncertain.value) return
  const targetSession = sessionId.value
  saving.value = true
  error.value = ""
  try {
    await baseService.post(endpoint.value, { action, id, ...extra }, {}, { ...config, params: context })
    if (targetSession === sessionId.value) await load()
  } catch (exception) {
    if (targetSession !== sessionId.value) return
    uncertain.value =
      !exception?.response || exception.response.status >= 500 || Boolean(exception.response.data?.uncertain)
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    saving.value = false
  }
}

function confirmRemove(action, id, label) {
  const targetSession = sessionId.value
  requireConfirmation({
    message: `${t("Please confirm your choice")}: ${label}`,
    accept: () => {
      if (sessionId.value === targetSession) runAction(action, id)
    },
  })
}

async function openDuration(user) {
  error.value = ""
  try {
    const response = await baseService.get(
      `/admin/session-user-duration-data/${sessionId.value}/${user.userId}`,
      context,
      config,
    )
    duration.value = { ...response, userId: user.userId, label: user.label }
    showDuration.value = true
  } catch (exception) {
    error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  }
}

async function saveDuration() {
  const { userId, days } = duration.value
  showDuration.value = false
  await runAction("user-duration", userId, { days: days ?? 0 })
}

function courseLinks(course) {
  return [
    { label: "Course", icon: "home", url: course.homeUrl },
    { label: "Skills", icon: "shield-star", url: course.skillsUrl, routeName: "AdminSessionCourseSkills" },
    {
      label: "Add a user",
      icon: "user-add",
      url: course.addUsersUrl,
      write: true,
      routeName: "AdminSessionCourseEnroll",
    },
    { label: "Users", icon: "account-group", url: course.usersUrl, routeName: "AdminSessionCourseUsers" },
    { label: "Import users list", icon: "import", url: course.importUrl, write: true },
    { label: "Export users of a course", icon: "export", url: course.exportUrl },
    { label: "Reporting", icon: "tracking", url: course.reportingUrl },
    { label: "Course tutor", icon: "pencil", url: course.editUrl, write: true, routeName: "AdminSessionCourseEdit" },
  ].filter((item) => item.url && (!data.value.readOnly || !item.write))
}

watch(
  sessionId,
  () => {
    data.value = null
    showDuration.value = false
    uncertain.value = false
    load()
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader
      :title="data?.title || t('Session overview')"
      :show-student-view-button="false"
    >
      <div class="flex flex-wrap gap-2">
        <BaseButton
          :label="t('Session list')"
          :route="{ name: 'AdminSessionList' }"
          icon="back"
          only-icon
          size="small"
          type="tertiary-alternative-text"
        />
      </div>
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary"
      :disabled="loading || saving"
      @click="load"
    />
    <template v-if="data">
      <Message
        v-if="data.readOnly"
        severity="warn"
        :closable="false"
        >{{ t("Shared sessions cannot be modified from this form.") }}</Message
      >
      <section class="rounded-lg border border-gray-20 bg-white p-4">
        <SectionHeader
          :title="t('General properties')"
          size="3"
          :show-student-view-button="false"
        >
          <BaseButton
            v-if="!data.readOnly"
            :label="t('Edit')"
            :route="{ name: 'AdminSessionEdit', query: { id_session: String(sessionId) } }"
            icon="pencil"
            only-icon
            size="small"
            type="secondary-text"
          />
        </SectionHeader>
        <dl class="mt-4 grid grid-cols-1 gap-3 md:grid-cols-2">
          <div
            v-for="item in [
              { label: 'Created by', people: data.admins },
              { label: 'General tutor', people: data.coaches },
            ]"
            :key="item.label"
            class="rounded-lg border border-gray-20 bg-gray-10 p-3"
          >
            <dt class="text-sm text-gray-90">{{ t(item.label) }}</dt>
            <dd v-if="!item.people.length">{{ t("None") }}</dd>
            <dd
              v-for="person in item.people"
              :key="person.id"
            >
              <BaseAppLink
                class="table-link"
                :url="person.profileUrl"
                >{{ person.label }}</BaseAppLink
              >
            </dd>
          </div>
          <div
            v-for="item in properties"
            :key="item.label"
            class="rounded-lg border border-gray-20 bg-gray-10 p-3"
          >
            <dt class="text-sm text-gray-90">{{ t(item.label) }}</dt>
            <dd>{{ item.value || "-" }}</dd>
          </div>
          <div
            v-if="data.career"
            class="rounded-lg border border-gray-20 bg-gray-10 p-3"
          >
            <dt class="text-sm text-gray-90">{{ t("Career") }}</dt>
            <dd>
              <BaseAppLink
                class="table-link"
                :to="{ name: 'AdminCareerDashboard', query: { filter: data.career.id } }"
                >{{ data.career.label }}</BaseAppLink
              >
            </dd>
          </div>
          <div
            v-if="data.promotion"
            class="rounded-lg border border-gray-20 bg-gray-10 p-3"
          >
            <dt class="text-sm text-gray-90">{{ t("Promotion") }}</dt>
            <dd>
              <BaseAppLink
                class="table-link"
                :to="data.canManageCareers ? { name: 'AdminPromotionEdit', params: { id: data.promotion.id } } : null"
                >{{ data.promotion.label }}</BaseAppLink
              >
            </dd>
          </div>
          <div
            v-if="data.urls.length"
            class="rounded-lg border border-gray-20 bg-gray-10 p-3 md:col-span-2"
          >
            <dt class="text-sm text-gray-90">URL</dt>
            <dd
              v-for="url in data.urls"
              :key="url"
            >
              {{ url }}
            </dd>
          </div>
          <div
            v-if="data.fields.length"
            class="rounded-lg border border-gray-20 bg-gray-10 p-3 md:col-span-2"
          >
            <dt class="mb-3 font-semibold">{{ t("Extra fields") }}</dt>
            <dd class="grid gap-3 md:grid-cols-2">
              <div
                v-for="(field, index) in data.fields"
                :key="index"
                class="min-w-0 rounded-lg border border-gray-20 bg-white p-3"
              >
                <p class="text-sm text-gray-90">{{ field.label }}</p>
                <div
                  class="prose prose-sm max-w-none break-words"
                  v-html="safeHtml(field.html)"
                />
              </div>
            </dd>
          </div>
        </dl>
        <div
          v-if="data.description"
          class="mt-4"
        >
          <h3 class="font-semibold">{{ t("Description") }}</h3>
          <div
            class="prose prose-sm max-w-none break-words"
            v-html="safeHtml(data.description)"
          />
        </div>
        <BaseAdvancedSettingsButton
          v-if="data.subscriptionRequests"
          v-model="showSubscriptionRequests"
          :label="t('Subscription requests')"
        >
          <dl class="grid grid-cols-1 gap-3 md:grid-cols-2">
            <div
              v-for="item in subscriptionProperties"
              :key="item.label"
              class="rounded-lg border border-gray-20 bg-white p-3"
            >
              <dt class="text-sm text-gray-90">{{ t(item.label) }}</dt>
              <dd>{{ item.value }}</dd>
            </div>
            <div
              v-if="data.subscriptionRequests.inductionSession"
              class="rounded-lg border border-gray-20 bg-white p-3"
            >
              <dt class="text-sm text-gray-90">{{ t("Induction session") }}</dt>
              <dd>
                <router-link
                  :to="{
                    name: 'AdminSessionOverview',
                    query: { id_session: data.subscriptionRequests.inductionSession.id },
                  }"
                  class="table-link"
                  >{{ data.subscriptionRequests.inductionSession.label }}</router-link
                >
              </dd>
            </div>
            <div
              v-if="data.subscriptionRequests.terms"
              class="rounded-lg border border-gray-20 bg-white p-3 md:col-span-2"
            >
              <dt class="text-sm text-gray-90">{{ t("Terms the learner has to accept") }}</dt>
              <dd class="whitespace-pre-line break-words">{{ data.subscriptionRequests.terms }}</dd>
            </div>
          </dl>
        </BaseAdvancedSettingsButton>
        <BaseButton
          v-if="data.scheduledAnnouncements && !data.readOnly"
          :label="t('Scheduled announcements')"
          :route="{ name: 'AdminSessionScheduledAnnouncements', params: { sessionId } }"
          icon="calendar-clock"
          type="primary-text"
          class="mt-4"
        />
      </section>
      <section class="flex flex-col gap-3">
        <SectionHeader
          :title="t('Course list')"
          size="3"
          :show-student-view-button="false"
        >
          <div class="flex gap-2">
            <BaseButton
              v-if="!data.readOnly"
              :label="t('Add courses to this session')"
              :to-url="link('session-add-courses')"
              icon="plus"
              only-icon
              size="small"
              type="success"
            />
            <BaseButton
              :label="t('Courses in this session')"
              :route="{ name: 'AdminSessionCourseList', query: { id_session: String(sessionId) } }"
              icon="list"
              only-icon
              size="small"
              type="primary-text"
            />
          </div>
        </SectionHeader>
        <BaseTable
          :values="data.courses"
          :total-items="data.courses.length"
          v-model:rows="courseRows"
          data-key="id"
          :is-loading="loading"
          :text-for-empty="t('No course for this session')"
        >
          <Column
            field="title"
            :header="t('Course title')"
          >
            <template #body="{ data: course }"
              ><BaseAppLink
                class="table-link"
                :url="course.homeUrl"
                >{{ course.title }}</BaseAppLink
              ></template
            >
          </Column>
          <Column
            v-if="data.theoreticalEnabled"
            field="theoreticalTime"
            :header="t('Theoretical time')"
          />
          <Column :header="t('Course tutor')"
            ><template #body="{ data: course }">{{ course.coaches.join(", ") || t("None") }}</template></Column
          >
          <Column
            field="room"
            :header="t('Room')"
          />
          <Column
            field="nbrUsers"
            :header="t('Users number')"
          />
          <Column :header="t('Detail')">
            <template #body="{ data: course }">
              <div class="flex flex-wrap items-center gap-1">
                <BaseButton
                  v-for="item in courseLinks(course)"
                  :key="item.label"
                  :label="t(item.label)"
                  :to-url="item.routeName ? undefined : item.url"
                  :route="
                    item.routeName
                      ? {
                          name: item.routeName,
                          query: { id_session: String(sessionId), course_id: String(course.id) },
                        }
                      : undefined
                  "
                  :icon="item.icon"
                  only-icon
                  size="small"
                  :type="item.icon === 'pencil' ? 'secondary-text' : 'primary-text'"
                />
                <template v-if="data.orderEnabled && !data.readOnly">
                  <BaseButton
                    :label="t('Move up')"
                    icon="arrow-up"
                    only-icon
                    size="small"
                    type="primary-text"
                    :disabled="saving || uncertain || data.courses[0]?.id === course.id"
                    @click="runAction('move-up', course.id)"
                  />
                  <BaseButton
                    :label="t('Move down')"
                    icon="arrow-down"
                    only-icon
                    size="small"
                    type="primary-text"
                    :disabled="saving || uncertain || data.courses[data.courses.length - 1]?.id === course.id"
                    @click="runAction('move-down', course.id)"
                  />
                </template>
                <BaseButton
                  v-if="!data.readOnly"
                  :label="t('Delete')"
                  icon="delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  :disabled="saving || uncertain"
                  @click="confirmRemove('remove-course', course.id, course.title)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
        <p
          v-if="data.theoreticalEnabled"
          class="font-semibold"
        >
          {{ t("Total") }}: {{ data.totalTheoreticalTime }}
        </p>
      </section>
      <section class="flex flex-col gap-3">
        <SectionHeader
          :title="t('User list')"
          size="3"
          :show-student-view-button="false"
        >
          <div class="flex gap-2">
            <BaseButton
              v-if="!data.readOnly"
              :label="t('Subscribe users to this session')"
              :to-url="link('session-add-users')"
              icon="user-add"
              only-icon
              size="small"
              type="success"
            />
            <BaseButton
              v-if="!data.readOnly"
              :label="t('Import users')"
              :route="{ name: 'AdminSessionUserImport', query: { id_session: String(sessionId) } }"
              icon="import"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              :label="t('Export users list')"
              :to-url="`/admin/session-users-export/${sessionId}`"
              icon="export"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              v-if="data.users.some((user) => !user.isDrh)"
              :label="t('Certificate of achievement')"
              :to-url="`/api/global-reporting/sessions/${sessionId}/learner-reports.zip?type=achievement`"
              icon="file-pdf"
              only-icon
              size="small"
              type="primary-text"
            />
          </div>
        </SectionHeader>
        <BaseTable
          :values="data.users"
          :total-items="data.users.length"
          v-model:rows="userRows"
          data-key="id"
          :is-loading="loading"
          :text-for-empty="t('No users found')"
        >
          <Column
            field="label"
            :header="t('User')"
            sortable
          >
            <template #body="{ data: user }"
              ><BaseAppLink
                class="table-link"
                :url="user.profileUrl"
                >{{ user.label }}</BaseAppLink
              ></template
            >
          </Column>
          <Column
            field="status"
            :header="t('Status')"
            ><template #body="{ data: user }">{{ t(user.status) }}</template></Column
          >
          <Column
            field="registeredAt"
            :header="t('Registration date')"
            sortable
          />
          <Column :header="t('Detail')">
            <template #body="{ data: user }">
              <div class="flex flex-wrap gap-1">
                <BaseButton
                  v-if="user.drhUrl && !data.readOnly"
                  :label="t('Edit')"
                  :route="{
                    name: 'AdminSessionHrm',
                    params: { userId: user.userId },
                    query: { id_session: String(sessionId) },
                  }"
                  icon="pencil"
                  only-icon
                  size="small"
                  type="secondary-text"
                />
                <template v-if="!user.isDrh">
                  <BaseButton
                    :label="t('Reporting')"
                    :to-url="user.reportingUrl"
                    icon="tracking"
                    only-icon
                    size="small"
                    type="primary-text"
                  />
                  <BaseButton
                    v-if="!data.readOnly && user.coursesUrl"
                    :label="t('Block user from courses in this session')"
                    :to-url="user.coursesUrl"
                    icon="account-cancel"
                    only-icon
                    size="small"
                    type="primary-text"
                  />
                  <BaseButton
                    v-if="user.canEditDuration && !data.readOnly"
                    :label="t('Edit session duration')"
                    icon="calendar-clock"
                    only-icon
                    size="small"
                    type="secondary-text"
                    :disabled="saving || uncertain"
                    @click="openDuration(user)"
                  />
                  <BaseButton
                    v-if="user.canRemove && !data.readOnly"
                    :label="t('Delete')"
                    icon="delete"
                    only-icon
                    size="small"
                    type="danger-text"
                    :disabled="saving || uncertain"
                    @click="confirmRemove('remove-user', user.userId, user.label)"
                  />
                </template>
              </div>
            </template>
          </Column>
        </BaseTable>
      </section>
      <section
        v-for="item in [
          { label: 'Requirements', rows: data.requirements },
          { label: 'Items that depend on the reference', rows: data.dependencies },
        ]"
        :key="item.label"
        class="flex flex-col gap-2"
      >
        <template v-if="item.rows.length">
          <SectionHeader
            :title="t(item.label)"
            size="3"
            :show-student-view-button="false"
          />
          <BaseAppLink
            v-for="row in item.rows"
            :key="row.id"
            class="table-link"
            :url="`/admin/session-overview?id_session=${row.id}`"
            >{{ row.label }}</BaseAppLink
          >
        </template>
      </section>
    </template>
    <BaseDialog
      v-model:is-visible="showDuration"
      :title="t('Edit session duration')"
      header-icon="calendar-clock"
    >
      <form
        v-if="duration"
        class="flex flex-col gap-4"
        data-testid="session-user-duration-form"
        @submit.prevent="saveDuration"
      >
        <p class="font-semibold">{{ duration.label }}</p>
        <p>{{ duration.message }}</p>
        <BaseInputNumber
          id="session-user-duration"
          v-model="duration.days"
          name="duration"
          :label="t('Additional access days for this user')"
          :min="-36500"
          :max="36500"
        />
        <LayoutFormButtons>
          <BaseButton
            :label="t('Save')"
            icon="save"
            is-submit
            type="success"
          />
        </LayoutFormButtons>
      </form>
    </BaseDialog>
  </div>
</template>
