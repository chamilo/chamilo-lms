<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import lpService from "../../services/lpService"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCalendar from "../../components/basecomponents/BaseCalendar.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import { useNotification } from "../../composables/notification"
import { useConfirmation } from "../../composables/useConfirmation"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { showErrorNotification, showSuccessNotification } = useNotification()
const { requireConfirmation } = useConfirmation()

const isLoading = ref(false)
const isSaving = ref(false)
const loadFailed = ref(false)
const search = ref("")
const lp = ref(null)
const course = ref(null)
const session = ref(null)
const users = ref([])
const groups = ref([])
const allowUserGroups = ref(false)
const userGroups = ref([])
const selectedUserGroupIds = ref([])
const selectedUserId = ref(null)
const selectedGroupId = ref(null)
const form = ref({
  startDate: "",
  endDate: "",
  isOpenWithoutDate: true,
})

const lpId = computed(() => Number(route.query.lp_id || 0))
const cid = computed(() => Number(route.query.cid || 0))
const sid = computed(() => Number(route.query.sid || 0))
const contextQuery = computed(() => `cid=${cid.value}&sid=${sid.value}`)

const filteredUsers = computed(() => {
  const query = normalizeSearch(search.value)

  if (!query) {
    return users.value
  }

  return users.value.filter((user) =>
    [
      user.firstname,
      user.lastname,
      user.username,
      user.email,
      `${user.firstname} ${user.lastname}`,
      `${user.lastname} ${user.firstname}`,
      ...(user.groups || []).map((group) => group.title),
    ]
      .filter(Boolean)
      .some((value) => normalizeSearch(value).includes(query)),
  )
})

const filteredGroups = computed(() => {
  const query = normalizeSearch(search.value)

  if (!query) {
    return groups.value
  }

  return groups.value.filter((group) => normalizeSearch(group.title).includes(query))
})

const filteredUserGroups = computed(() => {
  const query = normalizeSearch(search.value)

  if (!query) {
    return userGroups.value
  }

  return userGroups.value.filter((userGroup) => normalizeSearch(userGroup.title).includes(query))
})

const selectedUser = computed(
  () => users.value.find((user) => Number(user.id) === Number(selectedUserId.value)) || null,
)
const selectedGroup = computed(
  () => groups.value.find((group) => Number(group.id) === Number(selectedGroupId.value)) || null,
)
const startDateModel = computed({
  get: () => parseCalendarDate(form.value.startDate),
  set: (value) => {
    form.value.startDate = formatCalendarDate(value)
  },
})
const endDateModel = computed({
  get: () => parseCalendarDate(form.value.endDate),
  set: (value) => {
    form.value.endDate = formatCalendarDate(value)
  },
})

const dateRangeError = computed(() => {
  if (form.value.isOpenWithoutDate || !form.value.startDate || !form.value.endDate) {
    return ""
  }

  const startDate = new Date(form.value.startDate)
  const endDate = new Date(form.value.endDate)

  if (Number.isNaN(startDate.getTime()) || Number.isNaN(endDate.getTime())) {
    return t("Invalid date")
  }

  return startDate > endDate ? t("The end date must be after the start date.") : ""
})

const canSaveRestriction = computed(
  () => Boolean(selectedUser.value || selectedGroup.value) && !dateRangeError.value && !isSaving.value,
)

function normalizeSearch(value) {
  return String(value || "")
    .trim()
    .toLocaleLowerCase()
}

function parseCalendarDate(value) {
  const normalized = String(value || "").trim()
  if (!normalized) {
    return null
  }

  const parsed = new Date(normalized)

  return Number.isNaN(parsed.getTime()) ? null : parsed
}

function formatCalendarDate(value) {
  if (!(value instanceof Date) || Number.isNaN(value.getTime())) {
    return ""
  }

  const pad = (part) => String(part).padStart(2, "0")

  return `${value.getFullYear()}-${pad(value.getMonth() + 1)}-${pad(value.getDate())}T${pad(value.getHours())}:${pad(value.getMinutes())}`
}

function userFullName(user) {
  return [user.firstname, user.lastname].filter(Boolean).join(" ") || user.username
}

function formatRestriction(restriction) {
  if (!restriction) {
    return t("No access")
  }

  if (restriction.isOpenWithoutDate) {
    return t("Always visible")
  }

  const start = restriction.startDate ? restriction.startDate.replace("T", " ") : t("No start date")
  const end = restriction.endDate ? restriction.endDate.replace("T", " ") : t("No end date")

  return `${start} → ${end}`
}

/**
 * Returns the label and the BaseTag type of the access that applies to a user.
 *
 * @param {Object} user
 * @returns {{label: string, type: string}}
 */
function effectiveStatus(user) {
  if (user.individualRestriction) {
    return {
      label: formatRestriction(user.individualRestriction),
      type: "success",
    }
  }

  if (user.groupRestriction) {
    return {
      label: formatRestriction(user.groupRestriction),
      type: "info",
    }
  }

  return {
    label: t("No access"),
    type: "neutral",
  }
}

function selectUser(user) {
  selectedGroupId.value = null
  selectedUserId.value = user.id
  loadRestrictionIntoForm(user.individualRestriction)
}

function selectGroup(group) {
  selectedUserId.value = null
  selectedGroupId.value = group.id
  loadRestrictionIntoForm(group.restriction)
}

function loadRestrictionIntoForm(restriction) {
  form.value = {
    startDate: restriction?.startDate || "",
    endDate: restriction?.endDate || "",
    isOpenWithoutDate: restriction ? Boolean(restriction.isOpenWithoutDate) : true,
  }
}

async function loadData() {
  if (!lpId.value || !cid.value) {
    loadFailed.value = true
    showErrorNotification(t("Missing learning path or course identifier"))
    return
  }

  isLoading.value = true
  loadFailed.value = false

  try {
    const data = await lpService.getAdvancedAccessData(lpId.value, contextQuery.value)

    lp.value = data.lp
    course.value = data.course
    session.value = data.session
    users.value = data.users || []
    groups.value = data.groups || []
    allowUserGroups.value = Boolean(data.allowUserGroups)
    userGroups.value = data.userGroups || []
    selectedUserGroupIds.value = userGroups.value
      .filter((userGroup) => userGroup.selected)
      .map((userGroup) => userGroup.id)
  } catch (error) {
    loadFailed.value = true
    showErrorNotification(error)
  } finally {
    isLoading.value = false
  }
}

async function saveSelectedRestriction() {
  if (!selectedUser.value && !selectedGroup.value) {
    showErrorNotification(t("Select a user or a group first"))
    return
  }

  if (dateRangeError.value) {
    return
  }

  isSaving.value = true

  try {
    if (selectedUser.value) {
      await lpService.saveUserAdvancedAccess(lpId.value, contextQuery.value, {
        userId: selectedUser.value.id,
        ...form.value,
      })
    } else {
      await lpService.saveGroupAdvancedAccess(lpId.value, contextQuery.value, {
        groupId: selectedGroup.value.id,
        ...form.value,
      })
    }

    await loadData()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

async function removeUserRestriction(user) {
  isSaving.value = true

  try {
    await lpService.removeUserAdvancedAccess(lpId.value, user.id, contextQuery.value)
    await loadData()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

async function removeGroupRestriction(group) {
  isSaving.value = true

  try {
    await lpService.removeGroupAdvancedAccess(lpId.value, group.id, contextQuery.value)
    await loadData()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

async function saveUserGroups() {
  isSaving.value = true

  try {
    await lpService.saveUserGroupAdvancedAccess(lpId.value, contextQuery.value, {
      selectedUserGroupIds: selectedUserGroupIds.value,
    })
    showSuccessNotification(t("Updated"))
    await loadData()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

/**
 * Asks for confirmation before it removes every date restriction.
 *
 * @returns {void}
 */
function confirmClearDates() {
  requireConfirmation({
    message: t("Remove all date restrictions for this learning path?"),
    accept: clearDates,
  })
}

async function clearDates() {
  isSaving.value = true

  try {
    await lpService.clearAdvancedAccessDates(lpId.value, contextQuery.value)
    await loadData()
  } catch (error) {
    showErrorNotification(error)
  } finally {
    isSaving.value = false
  }
}

function goBack() {
  router.push({
    name: "LpList",
    params: {
      node: route.params.node,
    },
    query: {
      cid: cid.value,
      sid: sid.value,
    },
  })
}

onMounted(loadData)
</script>

<template>
  <div class="flex flex-col gap-6">
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Advanced learning path access')"
    >
      <BaseButton
        :label="t('Back to learning paths')"
        icon="back"
        type="tertiary-alternative"
        @click="goBack"
      />
    </SectionHeader>

    <p v-if="isLoading">{{ t("Loading") }}…</p>

    <template v-else-if="!loadFailed">
      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="lp?.title || t('Learning path')"
          size="3"
        >
          <BaseButton
            :disabled="isSaving"
            :label="t('Remove date restrictions')"
            icon="delete"
            type="danger"
            @click="confirmClearDates"
          />
        </SectionHeader>
        <p class="text-body-2 text-gray-90">
          {{ course?.title }}
          <span v-if="session">· {{ session.title }}</span>
        </p>
        <p class="mt-2 text-body-2 text-gray-90">
          {{ t("Only users and groups added here can access this learning path.") }}
        </p>
      </section>

      <BaseInputText
        id="lp-advanced-access-search"
        v-model="search"
        :label="t('Search by name, email, username or group')"
        name="search"
      />

      <section v-if="allowUserGroups">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Classes')"
          size="3"
        >
          <BaseTag
            :label="`${selectedUserGroupIds.length} / ${userGroups.length}`"
            type="primary"
          />
        </SectionHeader>

        <div
          v-if="filteredUserGroups.length"
          class="grid items-start gap-x-4 md:grid-cols-2"
        >
          <BaseCheckbox
            v-for="userGroup in filteredUserGroups"
            :id="`lp-usergroup-${userGroup.id}`"
            :key="userGroup.id"
            v-model="selectedUserGroupIds"
            :label="userGroup.title"
            :value="userGroup.id"
            name="lp-usergroups[]"
          />
        </div>

        <p v-else>{{ t("No classes found") }}</p>

        <div class="mt-4 flex justify-end">
          <BaseButton
            :disabled="isSaving"
            :label="isSaving ? t('Saving') : t('Save')"
            icon="save"
            type="success"
            @click="saveUserGroups"
          />
        </div>
      </section>

      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="
            selectedUser
              ? t('Edit user restriction')
              : selectedGroup
                ? t('Edit group restriction')
                : t('Select a user or group')
          "
          size="3"
        />

        <p
          v-if="selectedUser || selectedGroup"
          class="mb-4 font-semibold text-gray-90"
        >
          {{ selectedUser ? userFullName(selectedUser) : selectedGroup.title }}
        </p>

        <BaseCheckbox
          id="lp-advanced-access-always-visible"
          v-model="form.isOpenWithoutDate"
          :label="t('Always visible')"
          name="is_open_without_date"
        />

        <div class="grid items-start gap-x-4 md:grid-cols-2">
          <BaseCalendar
            id="lp-advanced-access-start-date"
            v-model="startDateModel"
            :disabled="form.isOpenWithoutDate"
            :label="t('Start date')"
            show-time
          />

          <BaseCalendar
            id="lp-advanced-access-end-date"
            v-model="endDateModel"
            :disabled="form.isOpenWithoutDate"
            :error-text="dateRangeError"
            :is-invalid="Boolean(dateRangeError)"
            :label="t('End date')"
            show-time
          />
        </div>

        <div class="mt-4 flex justify-end">
          <BaseButton
            :disabled="!canSaveRestriction"
            :label="isSaving ? t('Saving') : t('Save restriction')"
            icon="save"
            type="success"
            @click="saveSelectedRestriction"
          />
        </div>
      </section>

      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Users')"
          size="3"
        >
          <BaseTag
            :label="`${filteredUsers.length} / ${users.length}`"
            type="primary"
          />
        </SectionHeader>

        <BaseTable
          :total-items="filteredUsers.length"
          :values="filteredUsers"
          data-key="id"
        >
          <Column :header="t('Name')">
            <template #body="{ data }">
              <div class="font-semibold">{{ userFullName(data) }}</div>
              <div class="text-caption">{{ data.username }}</div>
            </template>
          </Column>
          <Column
            :header="t('Email')"
            field="email"
          />
          <Column :header="t('Groups')">
            <template #body="{ data }">
              {{ (data.groups || []).map((group) => group.title).join(", ") || "-" }}
            </template>
          </Column>
          <Column :header="t('Visibility')">
            <template #body="{ data }">
              <BaseTag
                :label="effectiveStatus(data).label"
                :type="effectiveStatus(data).type"
              />
            </template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div class="flex gap-2">
                <BaseButton
                  :icon="data.individualRestriction ? 'edit' : 'plus'"
                  :label="data.individualRestriction ? t('Edit') : t('Add')"
                  :type="data.individualRestriction ? 'secondary-text' : 'success-text'"
                  only-icon
                  size="small"
                  @click="selectUser(data)"
                />
                <BaseButton
                  :disabled="!data.individualRestriction || isSaving"
                  :label="t('Remove')"
                  icon="delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  @click="removeUserRestriction(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </section>

      <section>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Groups')"
          size="3"
        >
          <BaseTag
            :label="`${filteredGroups.length} / ${groups.length}`"
            type="primary"
          />
        </SectionHeader>

        <BaseTable
          :total-items="filteredGroups.length"
          :values="filteredGroups"
          data-key="id"
        >
          <Column :header="t('Name')">
            <template #body="{ data }">
              <div class="font-semibold">{{ data.title }}</div>
              <div class="text-caption">{{ data.membersCount }} {{ t("members") }}</div>
            </template>
          </Column>
          <Column :header="t('Visibility')">
            <template #body="{ data }">
              <BaseTag
                :label="formatRestriction(data.restriction)"
                :type="data.restriction ? 'success' : 'neutral'"
              />
            </template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div class="flex gap-2">
                <BaseButton
                  :icon="data.restriction ? 'edit' : 'plus'"
                  :label="data.restriction ? t('Edit') : t('Add')"
                  :type="data.restriction ? 'secondary-text' : 'success-text'"
                  only-icon
                  size="small"
                  @click="selectGroup(data)"
                />
                <BaseButton
                  :disabled="!data.restriction || isSaving"
                  :label="t('Remove')"
                  icon="delete"
                  only-icon
                  size="small"
                  type="danger-text"
                  @click="removeGroupRestriction(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </section>
    </template>
  </div>
</template>
