<template>
  <section class="space-y-6">
    <SectionHeader :title="session.title || t('Session overview')">
      <BaseButton
        :label="t('Session list')"
        :route="buildListRoute()"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
      <BaseButton
        v-if="canManageUsers"
        :label="t('Subscribe users to this session')"
        :route="buildUsersRoute()"
        icon="user-add"
        only-icon
        type="success-text"
      />
    </SectionHeader>

    <div
      v-if="loading"
      class="py-6 text-center text-gray-90"
    >
      {{ t("Loading") }}
    </div>

    <template v-else-if="session.id">
      <div>
        <dl class="grid gap-4 md:grid-cols-2 xl:grid-cols-3">
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("General tutor") }}</dt>
            <dd class="mt-1 text-gray-90">{{ session.generalCoaches?.join(", ") || "-" }}</dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Category name") }}</dt>
            <dd class="mt-1 text-gray-90">{{ session.category || "-" }}</dd>
          </div>
          <div v-if="session.duration">
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Duration") }}</dt>
            <dd class="mt-1 text-gray-90">{{ session.duration }} {{ t("Days") }}</dd>
          </div>
          <div v-if="!session.duration">
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Access dates for students") }}</dt>
            <dd class="mt-1 text-gray-90">{{ session.accessDates || "-" }}</dd>
          </div>
          <div v-if="!session.duration">
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Access dates for tutors") }}</dt>
            <dd class="mt-1 text-gray-90">{{ session.coachDates || "-" }}</dd>
          </div>
          <div>
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Visibility after end date") }}</dt>
            <dd class="mt-1 text-gray-90">{{ session.visibility || "-" }}</dd>
          </div>
          <div
            v-if="session.urls?.length"
            class="md:col-span-2 xl:col-span-3"
          >
            <dt class="text-body-2 font-semibold text-gray-90">{{ t("Access URL") }}</dt>
            <dd class="mt-1 text-gray-90">{{ session.urls.join(", ") }}</dd>
          </div>
        </dl>
      </div>

      <div class="space-y-3">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Courses')"
          size="3"
        />
        <BaseTable
          :is-loading="loading"
          :text-for-empty="t('No courses found')"
          :total-items="courses.length"
          :values="courses"
          data-key="id"
        >
          <Column
            field="title"
            :header="t('Name')"
          >
            <template #body="{ data }">
              <BaseAppLink
                class="table-link"
                :url="data.url"
              >
                {{ data.title }}
              </BaseAppLink>
            </template>
          </Column>
          <Column
            field="code"
            :header="t('Code')"
          />
          <Column :header="t('Tutor')">
            <template #body="{ data }">
              {{ data.coaches?.join(", ") || "-" }}
            </template>
          </Column>
          <Column
            field="nbrUsers"
            :header="t('Number of users')"
          />
        </BaseTable>
      </div>

      <div class="space-y-3">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Users')"
          size="3"
        />
        <BaseTable
          :is-loading="loading"
          :text-for-empty="t('No users found')"
          :total-items="users.length"
          :values="users"
          data-key="id"
        >
          <Column
            field="fullname"
            :header="t('Name')"
          >
            <template #body="{ data }">
              <BaseAppLink
                v-if="data.profileUrl"
                class="table-link"
                :url="data.profileUrl"
              >
                {{ data.fullname }}
              </BaseAppLink>
              <span v-else>{{ data.fullname }}</span>
            </template>
          </Column>
          <Column
            field="username"
            :header="t('Login')"
          />
          <Column :header="t('Detail')">
            <template #body="{ data }">
              <div class="flex items-center justify-center gap-1">
                <BaseButton
                  :label="t('Reporting')"
                  :to-url="data.reportingUrl"
                  icon="tracking"
                  only-icon
                  size="small"
                  type="primary-text"
                />
                <BaseButton
                  v-if="data.canManageCourses"
                  :label="t('Block user from courses in this session')"
                  :route="buildUserCoursesRoute(data.id)"
                  icon="account-cancel"
                  only-icon
                  size="small"
                  type="secondary-text"
                />
                <BaseButton
                  v-if="data.canAddToCurrentUrl"
                  :label="t('Add user to this URL')"
                  icon="user-add"
                  only-icon
                  size="small"
                  type="success-text"
                  @click="addUserToCurrentUrl(data)"
                />
                <BaseButton
                  v-if="canManageUsers"
                  :label="t('Unsubscribe')"
                  icon="user-delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  @click="confirmUnsubscribe(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </div>
    </template>
  </section>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import courseSessionService from "../../services/courseSessionService"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification, showSuccessNotification } = useNotification()
const route = useRoute()
const { requireConfirmation } = useConfirmation()

const loading = ref(false)
const session = ref({})
const courses = ref([])
const users = ref([])
const canManageUsers = ref(false)

const sessionId = Number(route.params.sessionId)

async function loadOverview() {
  loading.value = true

  try {
    const response = await courseSessionService.getOverview(sessionId)
    session.value = response.session || {}
    courses.value = response.courses || []
    users.value = response.users || []
    canManageUsers.value = Boolean(response.canManageUsers)
  } catch (error) {
    console.error("[CourseSession] Failed to load session overview", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

function buildListRoute() {
  return { name: "CourseSessionList", query: { ...route.query } }
}

function buildUsersRoute() {
  return {
    name: "CourseSessionUsers",
    params: { sessionId },
    query: { ...route.query, view: "available" },
  }
}

function buildUserCoursesRoute(userId) {
  return {
    name: "CourseSessionUserCourses",
    params: { sessionId, userId },
    query: { ...route.query },
  }
}

function confirmUnsubscribe(user) {
  requireConfirmation({
    message: t("Are you sure you want to unsubscribe this user?"),
    accept: () => unsubscribeUser(user.id),
  })
}

async function unsubscribeUser(userId) {
  loading.value = true

  try {
    const response = await courseSessionService.unsubscribeUsers(sessionId, [userId])
    showSuccessNotification(response.message ? t(response.message) : t("Update successful"))
    await loadOverview()
  } catch (error) {
    console.error("[CourseSession] Failed to unsubscribe session user", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

async function addUserToCurrentUrl(user) {
  loading.value = true

  try {
    const response = await courseSessionService.addUserToUrl(sessionId, user.id)
    showSuccessNotification(response.message ? t(response.message) : t("Update successful"))
    await loadOverview()
  } catch (error) {
    console.error("[CourseSession] Failed to add user to current URL", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

onMounted(loadOverview)
</script>
