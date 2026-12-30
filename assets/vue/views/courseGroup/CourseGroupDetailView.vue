<template>
  <section class="space-y-6">
    <SectionHeader :title="data.title">
      <BaseButton
        :label="t('Back to group list')"
        :route="listRoute"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
      />
      <BaseButton
        v-if="data.canManage"
        :label="t('Edit this group')"
        :route="editRoute"
        icon="pencil"
        only-icon
        type="secondary-text"
      />
      <BaseButton
        v-if="data.canManage"
        :label="t('Group members')"
        :route="membersRoute"
        icon="join-group"
        only-icon
        type="primary-text"
      />
      <BaseButton
        v-if="data.canManage"
        :label="t('Tutors')"
        :route="tutorsRoute"
        icon="human-male-board"
        only-icon
        type="primary-text"
      />
      <BaseButton
        v-if="data.canSelfRegister"
        :label="t('Add me to this group')"
        icon="user-add"
        :is-loading="saving"
        type="success"
        @click="confirmSelfAction('self-register')"
      />
      <BaseButton
        v-if="data.canSelfUnregister"
        :label="t('Unsubscribe me from this group.')"
        icon="user-delete"
        :is-loading="saving"
        type="danger"
        @click="confirmSelfAction('self-unregister')"
      />
    </SectionHeader>

    <p
      v-if="data.description"
      class="text-gray-90"
    >
      {{ data.description }}
    </p>

    <article v-if="data.tools.length > 0">
      <SectionHeader
        :show-student-view-button="false"
        :title="t('Tools')"
        size="3"
      />
      <div class="mt-5 grid grid-cols-1 gap-3 sm:grid-cols-2 lg:grid-cols-4">
        <a
          v-for="tool in data.tools"
          :key="tool.url"
          class="flex items-center gap-3 rounded-xl border border-gray-25 bg-gray-10 p-4 hover:bg-white hover:shadow-sm"
          :href="tool.url"
        >
          <BaseIcon
            :icon="tool.icon"
            size="big"
          />
          <span class="min-w-0">
            <span class="block font-semibold text-gray-90">{{ t(tool.label) }}</span>
            <span
              v-if="tool.subtitle"
              class="block truncate text-caption text-gray-90"
            >
              {{ tool.subtitle }}
            </span>
          </span>
        </a>
      </div>
    </article>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
      <article>
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Tutors')"
          size="3"
        >
          <BaseButton
            v-if="data.canManage"
            :label="t('Edit')"
            :route="tutorsRoute"
            icon="pencil"
            only-icon
            size="small"
            type="secondary-text"
          />
        </SectionHeader>
        <ul
          v-if="data.tutors.length > 0"
          class="divide-y divide-gray-25"
        >
          <li
            v-for="user in data.tutors"
            :key="user.id"
            class="flex items-center gap-3 py-3"
          >
            <BaseUserAvatar
              :alt="user.name"
              :image-url="user.pictureUrl"
            />
            <div>
              <div class="font-semibold text-gray-90">{{ user.name }}</div>
              <div class="text-caption text-gray-90">{{ user.username }}</div>
            </div>
          </li>
        </ul>
        <p
          v-else
          class="text-body-2 text-gray-90"
        >
          {{ t("No tutors") }}
        </p>
      </article>

      <article class="min-w-0 xl:col-span-2">
        <SectionHeader
          :show-student-view-button="false"
          :title="t('Group members')"
          size="3"
        >
          <BaseButton
            v-if="data.canManage"
            :label="t('Edit')"
            :route="membersRoute"
            icon="pencil"
            only-icon
            size="small"
            type="secondary-text"
          />
        </SectionHeader>
        <BaseTable
          v-if="data.members.length > 0"
          :key="groupId"
          :total-items="data.members.length"
          :values="data.members"
          data-key="id"
        >
          <Column
            :header="t('User')"
            field="name"
            sortable
          >
            <template #body="{ data: member }">
              <div class="flex items-center gap-3">
                <BaseUserAvatar
                  :alt="member.name"
                  :image-url="member.pictureUrl"
                />
                <div class="min-w-0 break-words">
                  <div class="font-semibold text-gray-90">{{ member.name }}</div>
                  <div class="text-caption text-gray-90">{{ member.username }}</div>
                </div>
              </div>
            </template>
          </Column>
          <Column
            v-if="showEmail"
            :header="t('E-mail')"
            field="email"
            sortable
          >
            <template #body="{ data: member }">
              <span class="break-all">{{ member.email || "—" }}</span>
            </template>
          </Column>
          <Column
            :header="t('Status')"
            field="active"
            sortable
          >
            <template #body="{ data: member }">
              <BaseTag
                :label="member.active ? t('Active') : t('Inactive')"
                :type="member.active ? 'success' : 'neutral'"
              />
            </template>
          </Column>
        </BaseTable>
        <p
          v-else
          class="text-body-2 text-gray-90"
        >
          {{ t("No users") }}
        </p>
      </article>
    </div>
  </section>
</template>

<script setup>
import { computed, onMounted, reactive, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseUserAvatar from "../../components/basecomponents/BaseUserAvatar.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import courseGroupService from "../../services/courseGroupService"
import { useRouteCourseContext } from "../../composables/useRouteCourseContext"
import { useNotification } from "../../composables/notification"

const { t } = useI18n()
const { showErrorNotification } = useNotification()
const route = useRoute()
const { requireConfirmation } = useConfirmation()
const { cid, sid, contextQuery } = useRouteCourseContext()
const loading = ref(false)
const saving = ref(false)
const data = reactive({
  title: "",
  description: "",
  canManage: false,
  canSelfRegister: false,
  canSelfUnregister: false,
  tools: [],
  tutors: [],
  members: [],
})
const showEmail = computed(() => data.members.some((member) => "email" in member))
const groupId = computed(() => Number(route.params.groupId))
const requestParams = computed(() => ({ cid: cid.value, sid: sid.value, gid: groupId.value }))
const listRoute = computed(() => ({
  name: "CourseUserGroups",
  params: parentParams(),
  query: { ...contextQuery.value, gid: 0 },
}))
const editRoute = computed(() => ({
  name: "CourseGroupEdit",
  params: route.params,
  query: { ...contextQuery.value, gid: groupId.value },
}))
const membersRoute = computed(() => ({
  name: "CourseGroupMembers",
  params: route.params,
  query: { ...contextQuery.value, gid: groupId.value },
}))
const tutorsRoute = computed(() => ({
  name: "CourseGroupTutors",
  params: route.params,
  query: { ...contextQuery.value, gid: groupId.value },
}))

function parentParams() {
  const params = { ...route.params }
  delete params.groupId
  return params
}

async function load() {
  loading.value = true
  try {
    Object.assign(data, await courseGroupService.getDetail(groupId.value, requestParams.value))
  } catch (error) {
    console.error("[CourseGroup] Failed to load group area", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    loading.value = false
  }
}

function confirmSelfAction(action) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () => runSelfAction(action),
  })
}

async function runSelfAction(action) {
  if (saving.value) return
  saving.value = true
  try {
    await courseGroupService.action(action, { groupId: groupId.value }, requestParams.value)
    await load()
  } catch (error) {
    console.error("[CourseGroup] Self-registration action failed", error)
    showErrorNotification(error?.response?.data?.detail || error?.message || t("An error occurred"))
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>
