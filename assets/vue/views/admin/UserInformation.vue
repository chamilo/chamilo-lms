<script setup>
import { computed, ref, watch } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"
import { useConfirmation } from "../../composables/useConfirmation"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const saving = ref(false)
const notice = ref("")
const positiveId = (value) =>
  typeof value === "string" && /^\d+$/.test(value) && Number.isSafeInteger(Number(value)) && Number(value) > 0
const userId = computed(() => (positiveId(route.params.userId) ? Number(route.params.userId) : 0))
const sessionId = computed(() => (positiveId(route.query.id_session) ? Number(route.query.id_session) : 0))
const back = computed(() =>
  sessionId.value
    ? { name: "AdminSessionOverview", query: { id_session: String(sessionId.value) } }
    : { name: "AdminUserList" },
)
const data = ref(null)
const loading = ref(false)
const error = ref("")
const rows = ref({})
let sequence = 0
const context = { cid: 0, sid: 0, gid: 0 }
const tables = computed(() =>
  data.value
    ? [
        ...data.value.sessions.map((session) => ({ ...session, key: `session-${session.id}` })),
        { key: "courses", id: 0, title: t("Course list"), courses: data.value.courses },
      ]
    : [],
)
const people = computed(() =>
  data.value
    ? [
        { label: "Superior (n+1)", items: data.value.bosses },
        { label: "Human Resource Managers list", items: data.value.hrm },
        { label: "List of users assigned to Human Resources manager", items: data.value.followed },
      ].filter((group) => group.items.length)
    : [],
)

function reportingRoute(course = null, sid = 0) {
  const query = sessionId.value
    ? { returnTo: "admin-session-overview", returnOverviewSessionId: String(sessionId.value) }
    : {}
  return course
    ? {
        name: "GlobalReportingLearnerCourseDetail",
        params: { userId: userId.value, courseId: course.id },
        query: { ...query, sid: String(sid) },
      }
    : { name: "GlobalReportingLearnerDetail", params: { userId: userId.value }, query }
}

async function load() {
  const current = ++sequence
  data.value = null
  error.value = ""
  loading.value = false
  if (!userId.value) {
    error.value = t("Invalid selection.")
    return
  }
  loading.value = true
  try {
    const result = await baseService.get(`/admin/user-information-data/${userId.value}`, context, {
      skipCourseContext: true,
    })
    if (current === sequence) data.value = result
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
function confirmAction(action, label, course = null, sid = 0) {
  const target = userId.value
  requireConfirmation({
    message: `${t("Please confirm your choice")}: ${label}`,
    async accept() {
      if (target !== userId.value || saving.value || loading.value) return
      saving.value = true
      error.value = ""
      notice.value = ""
      try {
        const endpoint =
          course && sid ? `/admin/session-overview-data/${sid}` : `/admin/user-information-data/${target}`
        const payload = course
          ? sid
            ? { action, id: course.id, userId: target }
            : { action, courseId: course.id, subscriptionId: course.subscriptionId }
          : { action }
        await baseService.post(endpoint, payload, {}, { skipCourseContext: true, params: context })
        if (target === userId.value) {
          await load()
          notice.value = t(
            course
              ? "User is now unsubscribed"
              : action === "send-legal"
                ? "Sent"
                : action === "delete-legal"
                  ? "Deleted"
                  : "Saved",
          )
        }
      } catch (exception) {
        if (target === userId.value) {
          error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
        }
      } finally {
        saving.value = false
      }
    },
  })
}
watch(
  userId,
  () => {
    notice.value = ""
    load()
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="data?.name || t('User information')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="back"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
      />
    </SectionHeader>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="notice"
      severity="success"
      :closable="false"
      >{{ notice }}</Message
    >
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-if="data">
      <div class="flex flex-wrap gap-2">
        <BaseButton
          :label="t('Reporting')"
          :route="reportingRoute()"
          icon="tracking"
          type="primary-text"
        />
        <BaseButton
          v-if="data.canEdit"
          :label="t('Edit')"
          :route="{ name: 'AdminUserEdit', params: { userId } }"
          icon="pencil"
          type="primary-text"
        />
        <BaseButton
          v-if="data.loginAsUrl"
          :label="t('Login as')"
          :to-url="data.loginAsUrl"
          icon="account-key"
          type="primary-text"
        />
        <BaseButton
          v-if="data.canClearSession"
          :label="t('Clear active session')"
          icon="close"
          type="primary-text"
          :disabled="saving"
          @click="confirmAction('clear-session', t('Are you sure you want to clear this user active session?'))"
        />
        <BaseButton
          v-for="action in data.actions"
          :key="action.url"
          :label="t(action.label)"
          :icon="action.icon"
          :to-url="action.url"
          type="primary-text"
        />
      </div>
      <div class="grid gap-4 lg:grid-cols-2">
        <section class="rounded-lg border border-gray-30 bg-white p-4">
          <h2 class="mb-4 text-lg font-semibold">{{ t("Information") }}</h2>
          <img
            v-if="data.picture"
            :src="data.picture"
            :alt="data.name"
            class="mb-4 h-24 w-24 rounded-full object-cover"
          />
          <dl class="grid gap-3 sm:grid-cols-2">
            <div
              v-for="item in data.information"
              :key="item.label"
            >
              <dt class="text-sm text-gray-70">{{ t(item.label) }}</dt>
              <dd class="break-words">{{ item.value || "-" }}</dd>
            </div>
          </dl>
        </section>
        <section class="rounded-lg border border-gray-30 bg-white p-4">
          <h2 class="mb-4 text-lg font-semibold">{{ t("Reporting") }}</h2>
          <dl class="grid gap-3">
            <div>
              <dt class="text-sm text-gray-70">{{ t("First login in platform") }}</dt>
              <dd>{{ data.firstConnection || "-" }}</dd>
            </div>
            <div>
              <dt class="text-sm text-gray-70">{{ t("Latest login in platform") }}</dt>
              <dd>{{ data.lastConnection || "-" }}</dd>
            </div>
            <div v-if="data.legal !== null">
              <dt class="text-sm text-gray-70">{{ t("Legal accepted") }}</dt>
              <dd>{{ data.legal || t("Not Registered") }}</dd>
              <BaseButton
                v-if="data.canManageLegal"
                :label="t(data.legalAccepted ? 'Delete legal agreement' : 'Send legal agreement')"
                :icon="data.legalAccepted ? 'delete' : 'send'"
                :type="data.legalAccepted ? 'danger-text' : 'primary-text'"
                :disabled="saving"
                @click="
                  confirmAction(
                    data.legalAccepted ? 'delete-legal' : 'send-legal',
                    t(data.legalAccepted ? 'Delete legal agreement' : 'Send legal agreement'),
                  )
                "
              />
            </div>
          </dl>
          <div
            v-if="data.socialEnabled"
            class="mt-4 border-t border-gray-30 pt-4"
          >
            <h3 class="font-semibold">{{ t("Social") }}</h3>
            <p class="text-sm text-gray-70">—</p>
          </div>
        </section>
      </div>
      <section
        v-for="group in people"
        :key="group.label"
        class="rounded-lg border border-gray-30 bg-white p-4"
      >
        <h2 class="mb-3 text-lg font-semibold">{{ t(group.label) }}</h2>
        <div class="flex flex-wrap gap-3">
          <router-link
            v-for="person in group.items"
            :key="person.id"
            :to="{ name: 'AdminUserInformation', params: { userId: person.id }, query: route.query }"
            class="table-link"
            >{{ person.label }}</router-link
          >
        </div>
      </section>
      <h2 class="text-lg font-semibold">{{ t("Session list") }}</h2>
      <p v-if="!data.sessions.length">{{ t("No course sessions for this user") }}</p>
      <section
        v-for="table in tables"
        :key="table.key"
        class="rounded-lg border border-gray-30 bg-white p-4"
      >
        <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
          <div>
            <h3 class="text-lg font-semibold">
              <router-link
                v-if="table.id"
                :to="{ name: 'AdminSessionOverview', query: { id_session: String(table.id) } }"
                class="table-link"
                >{{ table.title }}</router-link
              >
              <template v-else>{{ table.title }}</template>
            </h3>
            <p
              v-if="table.dates"
              class="text-sm text-gray-70"
            >
              {{ table.dates }}
            </p>
          </div>
          <BaseButton
            v-if="table.certificateUrl"
            :label="t('Certificate of achievement')"
            icon="certificate-selected"
            :to-url="table.certificateUrl"
            type="primary-text"
            size="small"
          />
        </div>
        <BaseTable
          :values="table.courses"
          :total-items="table.courses.length"
          :rows="rows[table.key] || 20"
          @update:rows="rows[table.key] = $event"
          :data-key="table.id ? 'id' : 'subscriptionId'"
          :is-loading="false"
          :text-for-empty="t('No results found')"
        >
          <Column
            field="code"
            :header="t('Course code')"
            sortable
            ><template #body="{ data: course }"
              ><BaseAppLink
                :url="course.homeUrl"
                class="table-link"
                >{{ course.code }}</BaseAppLink
              ></template
            ></Column
          >
          <Column
            field="title"
            :header="t('Title')"
            sortable
          />
          <Column
            field="status"
            :header="t('Status')"
            sortable
          />
          <Column
            field="time"
            :header="t('Time spent in the course')"
            sortable
          />
          <Column
            field="posts"
            :header="t('Total posts in all forums.')"
            sortable
          />
          <Column :header="t('Detail')"
            ><template #body="{ data: course }">
              <div class="flex flex-wrap gap-1">
                <BaseButton
                  :label="t('Statistics')"
                  :route="reportingRoute(course, table.id)"
                  icon="tracking"
                  only-icon
                  size="small"
                  type="primary-text"
                />
                <BaseButton
                  :label="t('Overview')"
                  :route="{ name: 'AdminCourseInformation', params: { id: course.id } }"
                  icon="information"
                  only-icon
                  size="small"
                  type="primary-text"
                />
                <BaseButton
                  v-if="!table.id"
                  :label="t('Edit')"
                  :route="{ name: 'AdminCourseEdit', params: { id: course.id } }"
                  icon="pencil"
                  only-icon
                  size="small"
                  type="secondary-text"
                />
                <BaseButton
                  :label="t('Course home')"
                  :to-url="course.homeUrl"
                  icon="home"
                  only-icon
                  size="small"
                  type="primary-text"
                />
                <BaseButton
                  v-if="course.canRemoveStudent"
                  :label="t('Delete')"
                  icon="delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  :disabled="saving"
                  @click="
                    confirmAction(
                      table.id ? 'course-student-remove' : 'direct-course-student-remove',
                      `${course.title} — ${table.title}`,
                      course,
                      table.id,
                    )
                  "
                />
              </div> </template
          ></Column>
        </BaseTable>
      </section>
      <section class="rounded-lg border border-gray-30 bg-white p-4">
        <h2 class="mb-3 text-lg font-semibold">{{ t("Achieved skills") }}</h2>
        <p v-if="!data.skills.length">{{ t("None") }}</p>
        <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
          <a
            v-for="skill in data.skills"
            :key="skill.id"
            :href="skill.url"
            class="flex flex-col items-center gap-2 rounded-lg border border-gray-30 p-3 text-center table-link"
          >
            <img
              v-if="skill.image"
              :src="skill.image"
              :alt="skill.label"
              loading="lazy"
              class="h-14 w-14 object-contain"
            />
            <span>{{ skill.label }}</span>
            <span class="text-sm text-gray-70">{{ t("View badge") }}</span>
          </a>
        </div>
      </section>
      <section
        v-if="data.careers.length"
        class="rounded-lg border border-gray-30 bg-white p-4"
      >
        <h2 class="mb-3 text-lg font-semibold">{{ t("Careers") }}</h2>
        <ul>
          <li
            v-for="career in data.careers"
            :key="career"
          >
            {{ career }}
          </li>
        </ul>
      </section>
      <section
        v-if="data.portals.length"
        class="rounded-lg border border-gray-30 bg-white p-4"
      >
        <h2 class="mb-3 text-lg font-semibold">{{ t("URL list") }}</h2>
        <ul>
          <li
            v-for="portal in data.portals"
            :key="portal"
          >
            {{ portal }}
          </li>
        </ul>
      </section>
    </template>
  </div>
</template>
