<template>
  <section class="space-y-5">
    <SectionHeader
      :title="t('User consent list')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: 'AdminPrivacySection' }"
        icon="arrow-left"
        type="tertiary-alternative"
      />
    </SectionHeader>
    <p
      v-if="restricted"
      class="text-sm"
    >
      {{ t("Requests for users shared with other portals are restricted to global administrators.") }}
    </p>
    <form
      class="space-y-3"
      @submit.prevent="search"
    >
      <div class="grid grid-cols-1 items-start gap-3 md:grid-cols-2">
        <BaseInputText
          id="gdpr-keyword"
          v-model="filters.keyword"
          :label="t('Search users')"
          name="keyword"
          maxlength="255"
        />
        <BaseSelect
          id="gdpr-request-type"
          v-model="filters.requestType"
          :label="t('Request type')"
          :options="requestTypes"
          name="requestType"
        />
      </div>
      <div
        v-if="advanced"
        class="grid grid-cols-1 items-start gap-3 md:grid-cols-2 lg:grid-cols-3"
      >
        <BaseInputText
          v-for="field in advancedFields"
          :id="`gdpr-${field.key}`"
          :key="field.key"
          v-model="filters[field.key]"
          :label="t(field.label)"
          :name="field.key"
          maxlength="255"
        />
        <BaseSelect
          id="gdpr-profile"
          v-model="filters.keyword_status"
          :label="t('Profile')"
          :options="profiles"
          name="keyword_status"
        />
        <BaseSelect
          id="gdpr-active"
          v-model="accountStatus"
          :label="t('Active')"
          :options="activeOptions"
          name="accountStatus"
        />
      </div>
      <div class="flex flex-wrap gap-2">
        <BaseButton
          id="gdpr-search"
          :label="t('Search')"
          icon="search"
          type="primary"
          is-submit
          :is-loading="loading"
        />
        <BaseButton
          :label="t('Advanced search')"
          :icon="advanced ? 'unfold' : 'fold'"
          type="tertiary-alternative"
          @click="advanced = !advanced"
        />
        <BaseButton
          :label="t('Clear')"
          icon="close"
          type="secondary"
          @click="clear"
        />
      </div>
    </form>
    <p
      v-if="error"
      role="alert"
      class="text-red-700"
    >
      {{ error }}
    </p>
    <p
      v-if="success"
      role="status"
      class="text-green-700"
    >
      {{ success }}
    </p>
    <div data-testid="gdpr-requests-table">
      <BaseTable
        :key="tableKey"
        v-model:rows="size"
        v-model:sort-field="sortField"
        v-model:sort-order="sortOrder"
        :values="items"
        :total-items="total"
        :is-loading="loading"
        :text-for-empty="t('No results found')"
        data-key="requestId"
        lazy
        scrollable
        @page="onPage"
        @sort="onSort"
      >
        <Column :header="t('Photo')">
          <template #body="{ data }"
            ><img
              :src="data.avatarUrl"
              :alt="`${data.firstname} ${data.lastname}`"
              class="h-8 w-8 rounded-full object-cover"
          /></template>
        </Column>
        <Column
          field="code"
          :header="t('Code')"
          sortable
        />
        <Column
          field="firstname"
          :header="t('First name')"
          sortable
        >
          <template #body="{ data }"
            ><BaseAppLink
              :to="{ name: 'AdminUserInformation', params: { userId: data.userId } }"
              class="table-link"
              >{{ data.firstname }}</BaseAppLink
            ></template
          >
        </Column>
        <Column
          field="lastname"
          :header="t('Last name')"
          sortable
        />
        <Column
          field="username"
          :header="t('Login')"
          sortable
        />
        <Column
          field="email"
          :header="t('E-mail')"
          sortable
        />
        <Column
          field="profile"
          :header="t('Profile')"
          sortable
        />
        <Column
          field="active"
          :header="t('Active')"
          sortable
        >
          <template #body="{ data }">
            <BaseButton
              v-if="data.canManage && [0, 1].includes(data.active)"
              :label="t(data.active === 1 ? 'Lock' : 'Unlock')"
              :icon="data.active === 1 ? 'lock' : 'unlock'"
              type="primary-text"
              size="small"
              only-icon
              :disabled="saving || loading"
              @click="
                confirmAction(data, data.active === 1 ? 'disable' : 'enable', data.active === 1 ? 'Lock' : 'Unlock')
              "
            />
            <span v-else>{{
              t(data.active === 1 ? "Active" : data.active === -1 ? "Account expired" : "Inactive")
            }}</span>
          </template>
        </Column>
        <Column
          field="created"
          :header="t('Registration date')"
          sortable
        />
        <Column
          field="requestType"
          :header="t('Request type')"
          sortable
        >
          <template #body="{ data }">{{
            t(data.requestType === "consent" ? "Delete legal agreement" : "Delete account")
          }}</template>
        </Column>
        <Column
          field="requested"
          :header="t('Request date')"
          sortable
        />
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <div class="flex flex-nowrap gap-1">
              <BaseButton
                :label="t('Information')"
                :route="{ name: 'AdminUserInformation', params: { userId: data.userId } }"
                icon="information"
                type="primary-text"
                size="small"
                only-icon
              />
              <BaseButton
                :label="t('Send message')"
                :route="{ name: 'MessageCreate', query: { send_to_user: data.userId } }"
                icon="send"
                type="primary-text"
                size="small"
                only-icon
              />
              <BaseButton
                v-if="data.canManage"
                :label="t('Edit')"
                :route="{ name: 'AdminUserEdit', params: { userId: data.userId } }"
                icon="pencil"
                type="primary-text"
                size="small"
                only-icon
              />
              <BaseButton
                v-if="data.canManage && data.requestType === 'consent'"
                :label="t('Remove legal agreement')"
                icon="delete"
                type="danger-text"
                size="small"
                only-icon
                :disabled="saving || loading"
                @click="confirmAction(data, 'consent', 'Remove legal agreement')"
              />
              <BaseButton
                v-if="data.canManage && data.requestType === 'account'"
                :label="t('Anonymize')"
                icon="anonymous"
                type="primary-text"
                size="small"
                only-icon
                :disabled="saving || loading"
                @click="confirmAction(data, 'anonymize', 'Anonymize')"
              />
              <BaseButton
                v-if="data.canDelete && data.requestType === 'account'"
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                size="small"
                only-icon
                :disabled="saving || loading"
                @click="confirmAction(data, 'delete', 'Delete')"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </div>
    <p class="text-sm">
      <a
        href="https://gdpr-info.eu/art-17-gdpr/"
        target="_blank"
        rel="noopener noreferrer"
        class="text-primary underline"
        >{{ t("Right to be forgotten") }}</a
      >
    </p>
  </section>
</template>

<script setup>
import { computed, onBeforeUnmount, onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/gdpr/requests-data"
const config = { skipCourseContext: true }
const advancedFields = [
  { key: "keyword_firstname", label: "First name" },
  { key: "keyword_lastname", label: "Last name" },
  { key: "keyword_username", label: "Login" },
  { key: "keyword_email", label: "E-mail" },
  { key: "keyword_officialcode", label: "Code" },
]
const scalar = (value) => (typeof value === "string" ? value.slice(0, 255) : "")
const blank = () => ({
  keyword: "",
  requestType: "",
  keyword_status: "",
  ...Object.fromEntries(advancedFields.map(({ key }) => [key, ""])),
})
const filters = reactive(Object.fromEntries(Object.keys(blank()).map((key) => [key, scalar(route.query[key])])))
const accountStatus = ref(
  route.query.keyword_active === "1" && route.query.keyword_inactive !== "1"
    ? "active"
    : route.query.keyword_inactive === "1" && route.query.keyword_active !== "1"
      ? "inactive"
      : "",
)
const advanced = ref(
  advancedFields.some(({ key }) => filters[key]) || Boolean(filters.keyword_status || accountStatus.value),
)
const requestTypes = computed(() => [
  { label: t("All"), value: "" },
  { label: t("Delete legal agreement"), value: "consent" },
  { label: t("Delete account"), value: "account" },
])
const activeOptions = computed(() => [
  { label: t("All"), value: "" },
  { label: t("Active"), value: "active" },
  { label: t("Inactive"), value: "inactive" },
])
const profiles = ref([])
const items = ref([])
const total = ref(0)
const page = ref(1)
const size = ref(20)
const sortFields = [
  "id",
  "",
  "code",
  "firstname",
  "lastname",
  "username",
  "email",
  "profile",
  "active",
  "created",
  "requestType",
  "requested",
]
const sortField = ref(sortFields[Number(route.query.users_column)] || "requested")
const sortOrder = ref(scalar(route.query.users_direction).toLowerCase() === "asc" ? 1 : -1)
const tableKey = ref(0)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
const restricted = ref(false)
let sequence = 0
let mounted = true
function appliedFilters() {
  return {
    ...filters,
    keyword_active: accountStatus.value === "active" ? "1" : "",
    keyword_inactive: accountStatus.value === "inactive" ? "1" : "",
  }
}
let applied = appliedFilters()

async function load() {
  const token = ++sequence
  loading.value = true
  error.value = ""
  try {
    const result = await baseService.get(
      endpoint,
      {
        ...applied,
        page: page.value,
        size: size.value,
        sort: sortField.value,
        direction: sortOrder.value === 1 ? "asc" : "desc",
      },
      config,
    )
    if (mounted && token === sequence) {
      items.value = result.items
      total.value = result.total
      profiles.value = result.profiles
      restricted.value = result.restricted
    }
  } catch {
    if (mounted && token === sequence) {
      items.value = []
      total.value = 0
      error.value = t("An error occurred. Please try again.")
    }
  } finally {
    if (mounted && token === sequence) loading.value = false
  }
}
function search() {
  applied = appliedFilters()
  page.value = 1
  tableKey.value++
  success.value = ""
  load()
}
function clear() {
  Object.assign(filters, blank())
  accountStatus.value = ""
  search()
}
function onPage(event) {
  page.value = event.page + 1
  size.value = event.rows
  load()
}
function onSort(event) {
  sortField.value = event.sortField || "requested"
  sortOrder.value = event.sortOrder || -1
  page.value = 1
  tableKey.value++
  load()
}
const actionMessages = {
  consent: "Remove the legal agreement and its withdrawal request? Other account removal requests will be kept.",
  anonymize: "Anonymize this account? Personal data will be changed irreversibly.",
  delete: "Delete this account? The account will be marked as deleted, not permanently erased.",
}
function confirmAction(row, action, label) {
  if (saving.value || loading.value) return
  requireConfirmation({
    title: `${t(label)}: ${row.firstname} ${row.lastname}`,
    message: t(actionMessages[action] || "Please confirm your choice"),
    async accept() {
      if (saving.value) return
      saving.value = true
      success.value = ""
      error.value = ""
      try {
        await baseService.post(`${endpoint}/${row.requestId}/action`, { action, version: row.version }, {}, config)
        page.value = 1
        tableKey.value++
        await load()
        if (!error.value) success.value = t("Saved")
      } catch (exception) {
        const status = exception?.response?.status
        if (status === 409) {
          await load()
          error.value = t("The request could not be processed. It may have changed or the action may be restricted.")
        } else {
          error.value = t("An error occurred. Please try again.")
        }
      } finally {
        saving.value = false
      }
    },
  })
}
onMounted(load)
onBeforeUnmount(() => {
  mounted = false
  sequence++
})
</script>
