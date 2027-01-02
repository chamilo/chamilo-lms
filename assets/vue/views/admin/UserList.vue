<template>
  <div class="flex flex-col gap-8">
    <SectionHeader :title="t('User list')">
      <BaseButton
        :label="t('Add a user')"
        :route="{ name: 'AdminUserAdd' }"
        icon="user-add"
        type="success"
      />
    </SectionHeader>

    <!-- Tabs -->
    <div class="tab-bar">
      <button
        :class="['tab-bar__tab', { 'tab-bar__tab--active': view === 'all' }]"
        @click="switchView('all')"
      >
        {{ t("All users") }}
      </button>
      <button
        :class="['tab-bar__tab', { 'tab-bar__tab--active': view === 'deleted' }]"
        @click="switchView('deleted')"
      >
        {{ t("Deleted users") }}
      </button>
    </div>

    <!-- Simple search + Advanced toggle -->
    <div class="flex flex-col gap-4">
      <form
        class="flex gap-4 items-end"
        @submit.prevent="onSearch"
      >
        <div class="flex-1 max-w-md">
          <BaseInputText
            id="user-list-keyword"
            v-model="simpleKeyword"
            :label="t('Search users')"
            name="keyword"
          />
        </div>
        <BaseButton
          :label="t('Search')"
          icon="search"
          is-submit
        />
        <BaseButton
          v-if="showAdvanced"
          :label="t('Advanced search')"
          icon="unfold"
          @click="showAdvanced = false"
        />
        <BaseButton
          v-else
          :label="t('Advanced search')"
          icon="fold"
          @click="showAdvanced = true"
        />
      </form>

      <!-- Advanced search form -->
      <div
        v-if="showAdvanced"
        class="border border-gray-25 rounded p-4 bg-gray-10"
      >
        <h3 class="text-lg font-medium mb-4">{{ t("Advanced search") }}</h3>
        <form
          class="grid grid-cols-1 md:grid-cols-3 gap-x-4"
          @submit.prevent="onAdvancedSearch"
        >
          <BaseInputText
            id="user-list-firstname"
            v-model="advancedFilters.keyword_firstname"
            :label="t('First name')"
            name="keyword_firstname"
          />
          <BaseInputText
            id="user-list-lastname"
            v-model="advancedFilters.keyword_lastname"
            :label="t('Last name')"
            name="keyword_lastname"
          />
          <BaseInputText
            id="user-list-username"
            v-model="advancedFilters.keyword_username"
            :label="t('Login')"
            name="keyword_username"
          />
          <BaseMultiSelect
            v-model="advancedFilters.keyword_roles"
            :label="t('Roles')"
            :options="roleSelectOptions"
            input-id="user-list-roles"
            option-label="label"
            option-value="value"
          />
          <BaseInputText
            id="user-list-email"
            v-model="advancedFilters.keyword_email"
            :label="t('E-mail')"
            name="keyword_email"
          />
          <BaseInputText
            id="user-list-officialcode"
            v-model="advancedFilters.keyword_officialcode"
            :label="t('Official code')"
            name="keyword_officialcode"
          />
          <Fieldset
            :legend="t('Account')"
            class="mb-5"
          >
            <div>
              <BaseCheckbox
                id="user-list-active"
                v-model="advancedFilters.keyword_active"
                :label="t('Active')"
                name="keyword_active"
              />
              <BaseCheckbox
                id="user-list-inactive"
                v-model="advancedFilters.keyword_inactive"
                :label="t('Inactive')"
                name="keyword_inactive"
              />
            </div>
          </Fieldset>
          <BaseCheckbox
            id="user-list-easy-passwords"
            v-model="advancedFilters.check_easy_passwords"
            :label="t('Check passwords too easy to guess')"
            name="check_easy_passwords"
          />
          <div class="flex items-end md:col-span-3">
            <BaseButton
              :label="t('Search users')"
              icon="search"
              is-submit
            />
          </div>
        </form>
      </div>
    </div>

    <!-- User table -->
    <BaseTable
      v-model:rows="pageSize"
      v-model:selectedItems="selectedItems"
      :is-loading="isLoading"
      :lazy="true"
      :text-for-empty="t('No data available')"
      :total-items="total"
      :values="items"
      data-key="id"
      @page="onPage"
      @sort="onSort"
    >
      <Column
        header-style="width: 3rem"
        selection-mode="multiple"
      />
      <Column
        :header="t('Photo')"
        field="avatarUrl"
      >
        <template #body="{ data }">
          <img
            :alt="data.firstname + ' ' + data.lastname"
            :src="data.avatarUrl"
            class="w-8 h-8 rounded-full object-cover"
          />
        </template>
      </Column>
      <Column
        :header="t('Official code')"
        field="officialCode"
        sortable
      />
      <Column
        :header="t('First name')"
        field="firstname"
        sortable
      >
        <template #body="{ data }">
          <router-link
            v-if="viewer.isPlatformAdmin && !data.isAnonymous"
            :to="{ name: 'AdminUserInformation', params: { userId: data.id } }"
            class="table-link"
            >{{ data.firstname }}</router-link
          >
          <BaseAppLink
            v-else-if="viewer.isPlatformAdmin"
            :url="`/main/admin/user_information.php?user_id=${data.id}`"
            class="table-link"
          >
            {{ data.firstname }}
          </BaseAppLink>
          <span v-else>{{ data.firstname }}</span>
        </template>
      </Column>
      <Column
        :header="t('Last name')"
        field="lastname"
        sortable
      >
        <template #body="{ data }">
          <router-link
            v-if="viewer.isPlatformAdmin && !data.isAnonymous"
            :to="{ name: 'AdminUserInformation', params: { userId: data.id } }"
            class="table-link"
            >{{ data.lastname }}</router-link
          >
          <BaseAppLink
            v-else-if="viewer.isPlatformAdmin"
            :url="`/main/admin/user_information.php?user_id=${data.id}`"
            class="table-link"
          >
            {{ data.lastname }}
          </BaseAppLink>
          <span v-else>{{ data.lastname }}</span>
        </template>
      </Column>
      <Column
        :header="t('Username')"
        field="username"
        sortable
      />
      <Column
        :header="t('E-mail')"
        field="email"
        sortable
      />
      <Column
        :header="t('Roles')"
        field="roles"
      >
        <template #body="{ data }">
          <span
            v-for="role in data.roles"
            :key="role"
            class="block text-xs"
            >{{ formatRole(role) }}</span
          >
        </template>
      </Column>
      <Column
        :header="t('Active')"
        field="active"
        sortable
      >
        <template #body="{ data }">
          <!-- Expired / auto-disabled: non-clickable -->
          <span
            v-if="data.active === -1"
            :title="t('Account expired')"
            class="mdi mdi-timer-alert-outline ch-tool-icon text-warning cursor-default"
          />
          <!-- Soft deleted: non-clickable -->
          <span
            v-else-if="data.active === -2"
            :title="t('The account has been removed temporarily.')"
            class="mdi mdi-cancel ch-tool-icon text-danger cursor-default"
          />
          <!-- Active: clickable to lock (unless current user) -->
          <span
            v-else-if="data.active === 1"
            :class="[
              'mdi mdi-check-circle ch-tool-icon text-success',
              canToggleActive(data) ? 'cursor-pointer' : 'cursor-default',
            ]"
            :title="t('Lock')"
            @click="canToggleActive(data) && toggleActive(data)"
          />
          <!-- Inactive: clickable to unlock (unless current user) -->
          <span
            v-else
            :class="[
              'mdi mdi-alert ch-tool-icon text-warning',
              canToggleActive(data) ? 'cursor-pointer' : 'cursor-default',
            ]"
            :title="t('Unlock')"
            @click="canToggleActive(data) && toggleActive(data)"
          />
        </template>
      </Column>
      <Column
        :header="t('Registration date')"
        field="createdAt"
        sortable
      />
      <Column
        :header="t('Latest login')"
        field="lastLogin"
        sortable
      />
      <Column
        :header="t('Actions')"
        field="id"
      >
        <template #body="{ data }">
          <div
            v-if="view === 'deleted'"
            class="flex gap-1 flex-nowrap"
          >
            <BaseButton
              :label="t('Edit')"
              :route="{ name: 'AdminUserEdit', params: { userId: data.id } }"
              icon="edit"
              only-icon
              size="small"
              type="primary-text"
            />
            <BaseButton
              :label="t('Restore')"
              icon="restore"
              only-icon
              size="small"
              type="primary-text"
              @click="confirmAction('restore', data, t('Restore'))"
            />
            <BaseButton
              v-if="viewer.isPlatformAdmin"
              :label="t('Delete permanently')"
              icon="delete-forever"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmAction('destroy', data, t('Delete permanently'))"
            />
          </div>
          <div
            v-else
            class="flex gap-1 flex-nowrap"
          >
            <!-- Information -->
            <BaseButton
              v-if="viewer.isPlatformAdmin"
              :disabled="data.isAnonymous"
              :label="t('Information')"
              :route="data.isAnonymous ? null : { name: 'AdminUserInformation', params: { userId: data.id } }"
              icon="information"
              only-icon
              size="small"
              type="primary-text"
            />

            <!-- Login as -->
            <BaseButton
              :disabled="!canLoginAs(data)"
              :label="t('Login as')"
              :to-url="
                canLoginAs(data) ? `/admin/user-list-login-as?user_id=${data.id}&sec_token=${loginAsToken}` : null
              "
              icon="account-key"
              only-icon
              size="small"
              type="primary-text"
            />

            <!-- Reporting (students only) -->
            <BaseButton
              :disabled="!data.isStudent"
              :label="t('Reporting')"
              :route="data.isStudent ? { name: 'GlobalReportingLearnerDetail', params: { userId: data.id } } : null"
              icon="tracking"
              only-icon
              size="small"
              type="primary-text"
            />

            <!-- Transcript -->
            <BaseButton
              v-if="transcriptEnabled && (viewer.isPlatformAdmin || viewer.isSessionAdmin)"
              :disabled="data.isAnonymous"
              :label="t('Transcript')"
              :route="data.isAnonymous ? null : { name: 'Transcript', query: { userId: data.id } }"
              icon="certificate-selected"
              only-icon
              size="small"
              type="primary-text"
            />

            <!-- Edit -->
            <BaseButton
              v-if="viewer.isPlatformAdmin || viewer.isSessionAdmin"
              :disabled="data.isAnonymous"
              :label="t('Edit')"
              :route="data.isAnonymous ? null : { name: 'AdminUserEdit', params: { userId: data.id } }"
              icon="edit"
              only-icon
              size="small"
              type="primary-text"
            />

            <!-- Assign skill -->
            <BaseButton
              v-if="viewer.isPlatformAdmin"
              :label="t('Assign skill')"
              :route="{ name: 'SkillAssign', params: { userId: data.id } }"
              icon="shield-star"
              only-icon
              size="small"
              type="primary-text"
            />

            <!-- Anonymize (platform admin only, not self, not anonymous) -->
            <BaseButton
              v-if="viewer.isPlatformAdmin && data.id !== viewer.id && !data.isAnonymous && !data.isAdmin"
              :label="t('Anonymize')"
              icon="anonymous"
              only-icon
              size="small"
              type="primary-text"
              @click="confirmAction('anonymize', data, t('Anonymize'))"
            />

            <!-- Delete (platform admin, not self, not anonymous) -->
            <BaseButton
              v-if="viewer.isPlatformAdmin && data.id !== viewer.id && !data.isAnonymous && !data.isAdmin"
              :label="t('Delete')"
              icon="delete"
              only-icon
              size="small"
              type="danger-text"
              @click="confirmAction('delete_user', data, t('Delete'))"
            />

            <!-- Assign sessions (session manager) -->
            <BaseButton
              v-if="!viewer.isSessionAdmin && data.isSessionManager"
              :label="t('Assign sessions')"
              :route="{ name: 'AdminSessionHrm', params: { userId: data.id } }"
              :disabled="data.active !== 1"
              icon="sessions"
              only-icon
              size="small"
              type="primary-text"
            />

            <!-- Assign users (HR / admin / student boss, not session manager) -->
            <template v-if="!viewer.isSessionAdmin && !data.isSessionManager">
              <BaseButton
                v-if="data.isHR || data.isAdmin || data.isStudentBoss"
                :label="t('Assign users')"
                :route="{ name: 'AdminHrmUsers', params: { userId: data.id } }"
                :disabled="data.active !== 1"
                icon="assign-users"
                only-icon
                size="small"
                type="primary-text"
              />
              <BaseButton
                v-if="data.isHR || data.isAdmin"
                :label="t('Assign courses')"
                :route="{ name: 'AdminHrmCourses', params: { userId: data.id } }"
                :disabled="data.active !== 1"
                icon="courses"
                only-icon
                size="small"
                type="primary-text"
              />
              <BaseButton
                v-if="data.isHR || data.isAdmin"
                :label="t('Assign sessions')"
                :route="{ name: 'AdminSessionHrm', params: { userId: data.id } }"
                :disabled="data.active !== 1"
                icon="sessions"
                only-icon
                size="small"
                type="primary-text"
              />
            </template>
          </div>
        </template>
      </Column>
    </BaseTable>

    <!-- Bulk actions toolbar — All users tab -->
    <div
      v-if="selectedItems.length > 0 && view !== 'deleted' && viewer.isPlatformAdmin"
      class="flex items-center gap-4"
    >
      <span class="text-sm text-gray-90">{{ selectedItems.length }} {{ t("selected") }}</span>
      <BaseButton
        :label="t('Remove from portal')"
        icon="delete"
        size="small"
        type="danger"
        @click="confirmBulkAction('delete_users')"
      />
      <BaseButton
        :label="t('Disable')"
        icon="lock"
        size="small"
        type="secondary"
        @click="confirmBulkAction('disable_users')"
      />
      <BaseButton
        :label="t('Enable')"
        icon="unlock"
        size="small"
        type="secondary"
        @click="confirmBulkAction('enable_users')"
      />
    </div>

    <!-- Bulk actions toolbar — Deleted users tab -->
    <div
      v-if="selectedItems.length > 0 && view === 'deleted' && viewer.isPlatformAdmin"
      class="flex items-center gap-4"
    >
      <span class="text-sm text-gray-90">{{ selectedItems.length }} {{ t("selected") }}</span>
      <BaseButton
        :label="t('Restore')"
        icon="restore"
        size="small"
        type="secondary"
        @click="confirmBulkAction('restore_users')"
      />
      <BaseButton
        :label="t('Delete permanently')"
        icon="delete-forever"
        size="small"
        type="danger"
        @click="confirmBulkAction('destroy_users')"
      />
    </div>
  </div>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import Fieldset from "primevue/fieldset"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import baseService from "../../services/baseService"
import { usePlatformConfig } from "../../store/platformConfig"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const { showWarningNotification, showErrorNotification } = useNotification()
const route = useRoute()
const platformConfigStore = usePlatformConfig()
const transcriptEnabled = computed(() => "true" === platformConfigStore.getSetting("certificate.transcript_enabled"))

const urlParams = new URLSearchParams(window.location.search)

const items = ref([])
const selectedItems = ref([])
const total = ref(0)
const isLoading = ref(false)
const page = ref(1)
const pageSize = ref(20)
const sortField = ref("lastname")
const sortOrder = ref(1)
const view = ref(urlParams.get("view") === "deleted" ? "deleted" : "all")

const simpleKeyword = ref(urlParams.get("keyword") || String(route.query.keyword || ""))
const showAdvanced = ref(false)

const advancedFilters = reactive({
  keyword_firstname: "",
  keyword_lastname: "",
  keyword_username: "",
  keyword_email: "",
  keyword_officialcode: "",
  keyword_roles: [],
  keyword_active: true,
  keyword_inactive: true,
  check_easy_passwords: false,
})

const viewer = reactive({ id: 0, isPlatformAdmin: false, isSessionAdmin: false })
const roleLabelsMap = ref({})
const loginAsToken = ref("")

const roleOptions = {
  ROLE_STUDENT: "Learner",
  ROLE_TEACHER: "Teacher",
  ROLE_HR: "Human Resources Manager",
  ROLE_SESSION_MANAGER: "Session administrator",
  ROLE_STUDENT_BOSS: "Superior (n+1)",
  ROLE_INVITEE: "Invitee",
  ROLE_QUESTION_MANAGER: "Question manager",
  ROLE_PLATFORM_ADMIN: "Administrator",
}

const roleSelectOptions = computed(() =>
  Object.entries(roleOptions).map(([value, label]) => ({ label: t(label), value })),
)

function formatRole(role) {
  const upper = role.toUpperCase()
  const label = roleLabelsMap.value[upper] || roleLabelsMap.value[role]
  if (label) return t(label)
  return role
    .replace(/^ROLE_/, "")
    .replace(/_/g, " ")
    .toLowerCase()
    .replace(/\b\w/g, (c) => c.toUpperCase())
}

function canToggleActive(data) {
  return data.id !== viewer.id && (data.active === 0 || data.active === 1)
}

function toggleActive(data) {
  const newStatus = data.active === 1 ? 0 : 1
  const message =
    data.active === 1 ? t("Are you sure you want to lock this user?") : t("Are you sure you want to unlock this user?")

  requireConfirmation({
    message,
    async accept() {
      try {
        const formData = new URLSearchParams()
        formData.set("action", "set_active")
        formData.set("user_id", String(data.id))
        formData.set("active", String(newStatus))

        const response = await baseService.post("/admin/user-list-action", formData)
        data.active = response.active
      } catch (e) {
        console.error(e)
        showErrorNotification(e)
      }
    },
  })
}

function canLoginAs(data) {
  if (data.isAnonymous) return false
  if (data.id === viewer.id) return false
  if (viewer.isPlatformAdmin) return true
  // Session admins can login as students (and optionally teachers via setting)
  if (viewer.isSessionAdmin && data.isStudent) return true
  return false
}

function confirmAction(action, data, title) {
  requireConfirmation({
    title,
    async accept() {
      try {
        const formData = new URLSearchParams()
        formData.set("action", action)
        formData.set("user_id", String(data.id))

        // URLSearchParams body makes axios send application/x-www-form-urlencoded.
        await baseService.post("/admin/user-list-action", formData)

        selectedItems.value = []
        await load()
      } catch (e) {
        console.error("Error performing action:", e)
        showErrorNotification(e)
      }
    },
  })
}

function confirmBulkAction(action) {
  requireConfirmation({
    async accept() {
      try {
        const formData = new URLSearchParams()
        formData.set("action", action)
        selectedItems.value.forEach((item) => formData.append("user_ids[]", String(item.id)))

        // URLSearchParams body makes axios send application/x-www-form-urlencoded.
        const data = await baseService.post("/admin/user-list-action", formData)

        if (data?.error) {
          showWarningNotification(data.error)
        }

        selectedItems.value = []
        await load()
      } catch (e) {
        console.error("Error performing bulk action:", e)
        showErrorNotification(e)
      }
    },
  })
}

async function load() {
  isLoading.value = true
  try {
    const params = new URLSearchParams({
      page: String(page.value),
      limit: String(pageSize.value),
      sortField: sortField.value,
      sortOrder: sortOrder.value === 1 ? "ASC" : "DESC",
      view: view.value,
    })

    if (showAdvanced.value) {
      for (const [key, val] of Object.entries(advancedFilters)) {
        if (key === "keyword_roles" && val.length > 0) {
          val.forEach((r) => params.append("keyword_roles[]", r))
        } else if (key === "keyword_active" && val) {
          params.set("keyword_active", "1")
        } else if (key === "keyword_inactive" && val) {
          params.set("keyword_inactive", "1")
        } else if (key === "check_easy_passwords" && val) {
          params.set("check_easy_passwords", "1")
        } else if (typeof val === "string" && val) {
          params.set(key, val)
        }
      }
    } else if (simpleKeyword.value) {
      params.set("keyword", simpleKeyword.value)
    }

    const data = await baseService.get(`/admin/user-list-data?${params.toString()}`)
    items.value = data.items
    total.value = data.total
    if (data.viewer) {
      viewer.id = data.viewer.id
      viewer.isPlatformAdmin = data.viewer.isPlatformAdmin
      viewer.isSessionAdmin = data.viewer.isSessionAdmin
    }
    if (data.roleLabels) {
      roleLabelsMap.value = data.roleLabels
    }
    if (data.loginAsToken) {
      loginAsToken.value = data.loginAsToken
    }
  } catch (e) {
    console.error(e)
  } finally {
    isLoading.value = false
  }
}

function onPage(event) {
  page.value = event.page + 1
  pageSize.value = event.rows
  load()
}

function onSort(event) {
  sortField.value = event.sortField ?? "lastname"
  sortOrder.value = event.sortOrder ?? 1
  page.value = 1
  load()
}

function onSearch() {
  page.value = 1
  load()
}

function onAdvancedSearch() {
  page.value = 1
  load()
}

function switchView(newView) {
  view.value = newView
  page.value = 1
  load()
}

onMounted(load)
</script>
