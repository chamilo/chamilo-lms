<template>
  <div class="flex flex-col gap-8">
    <SectionHeader
      :title="data ? `${data.title} (${data.code})` : t('Course information')"
      :show-student-view-button="false"
    >
      <div class="flex flex-wrap justify-end gap-1">
        <BaseButton
          :label="t('Back')"
          :route="{ name: 'AdminCourseList' }"
          icon="back"
          only-icon
          size="small"
          type="tertiary-alternative-text"
        />
        <BaseButton
          v-if="data"
          :label="t('Course home')"
          :route="{ name: 'CourseHome', params: { id: data.id }, query: { sid: 0, gid: 0 } }"
          icon="home"
          only-icon
          size="small"
          type="primary-text"
        />
      </div>
    </SectionHeader>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <Message
      v-if="failed"
      severity="error"
      :closable="false"
    >
      {{ t("An error occurred") }}
    </Message>
    <template v-if="data">
      <img
        :src="data.pictureUrl"
        :alt="data.title"
        class="h-auto w-64 max-w-full rounded"
      />
      <section class="flex flex-col gap-4">
        <SectionHeader
          :title="t('Users')"
          size="3"
          :show-student-view-button="false"
        />
        <BaseTable
          :values="users"
          :total-items="users.length"
          v-model:rows="userRows"
          v-model:sort-field="userSortField"
          v-model:sort-order="userSortOrder"
          :text-for-empty="t('No users in course')"
        >
          <Column
            field="officialCode"
            :header="t('Official code')"
            sortable
          />
          <Column
            v-for="column in nameColumns"
            :key="column.field"
            :field="column.field"
            :header="column.header"
            sortable
          />
          <Column
            field="email"
            :header="t('E-mail')"
            sortable
          >
            <template #body="{ data: user }">
              <a
                v-if="user.email"
                :href="`mailto:${encodeURIComponent(user.email).replace(/%40/g, '@')}`"
                class="text-primary"
                >{{ user.email }}</a
              >
            </template>
          </Column>
          <Column
            field="statusLabel"
            :header="t('Status')"
            sortable
          />
          <Column :header="t('Actions')">
            <template #body="{ data: user }">
              <BaseButton
                :label="t('Information')"
                :to-url="`/main/admin/user_information.php?user_id=${user.user_id}`"
                icon="information"
                only-icon
                size="small"
                type="primary-text"
              />
            </template>
          </Column>
        </BaseTable>
      </section>
      <section
        v-if="data.sessions.length"
        class="flex flex-col gap-4"
      >
        <SectionHeader
          :title="t('Course sessions')"
          size="3"
          :show-student-view-button="false"
        />
        <BaseTable
          :values="data.sessions"
          :total-items="data.sessions.length"
          v-model:rows="sessionRows"
          v-model:sort-field="sessionSortField"
          v-model:sort-order="sessionSortOrder"
          data-key="id"
        >
          <Column
            field="title"
            :header="t('Title')"
            sortable
          >
            <template #body="{ data: session }">
              <BaseAppLink :to="{ name: 'AdminSessionOverview', query: { id_session: session.id } }">
                {{ session.title }}
              </BaseAppLink>
            </template>
          </Column>
        </BaseTable>
      </section>
    </template>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import Message from "primevue/message"
import BaseAppLink from "../../components/basecomponents/BaseAppLink.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"

const { t } = useI18n()
const route = useRoute()
const data = ref(null)
const loading = ref(false)
const failed = ref(false)
const userRows = ref(20)
const sessionRows = ref(20)
const userSortField = ref("officialCode")
const userSortOrder = ref(1)
const sessionSortField = ref("title")
const sessionSortOrder = ref(1)
const users = computed(() =>
  (data.value?.users || []).map((user) => ({
    ...user,
    statusLabel: t(Number(user.course_status) === 5 ? "Learner" : "Trainer"),
  })),
)
const nameColumns = computed(() => {
  const columns = [
    { field: "firstname", header: t("First name") },
    { field: "lastname", header: t("Last name") },
  ]
  return data.value?.westernNameOrder ? columns : columns.reverse()
})

watch(
  () => route.params.id,
  async (id, _previous, onCleanup) => {
    let cancelled = false
    onCleanup(() => {
      cancelled = true
    })
    data.value = null
    failed.value = false
    loading.value = true
    try {
      const result = await baseService.get(
        `/admin/course-information-data/${id}`,
        { cid: 0, sid: 0, gid: 0 },
        { skipCourseContext: true },
      )
      if (!cancelled) data.value = result
    } catch {
      if (!cancelled) failed.value = true
    } finally {
      if (!cancelled) loading.value = false
    }
  },
  { immediate: true },
)
</script>
