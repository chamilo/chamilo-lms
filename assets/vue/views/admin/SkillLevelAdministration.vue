<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Message from "primevue/message"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({
  kind: { type: String, required: true },
  mode: { type: String, required: true },
})
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const router = useRouter()
const route = useRoute()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const sections = {
  assignments: {
    label: "Skills",
    title: "Manage skills levels",
    list: "AdminSkillLevelAssignments",
    edit: "AdminSkillLevelAssignmentEdit",
  },
  profiles: {
    label: "Skill level profiles",
    title: "Skill level profiles",
    list: "AdminSkillLevelProfiles",
    edit: "AdminSkillLevelProfileEdit",
    add: "AdminSkillLevelProfileAdd",
    addLabel: "Add profile",
  },
  levels: {
    label: "Skill levels",
    title: "Skill levels",
    list: "AdminSkillLevels",
    edit: "AdminSkillLevelEdit",
    add: "AdminSkillLevelAdd",
    addLabel: "Add level",
  },
}
const section = computed(() => sections[props.kind])
const endpoint = computed(() => `/admin/skill-level-data/${props.kind}`)
const listing = computed(() => props.mode === "list")
const id = computed(() => Number(route.params.id || 0))
const title = computed(() => (listing.value ? section.value.title : id.value ? "Edit" : section.value.addLabel))
const rows = ref([])
const profiles = ref([])
const form = ref(null)
const search = ref("")
const error = ref("")
const success = ref("")
const loading = ref(false)
const saving = ref(false)
let generation = 0

const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return rows.value.filter((row) =>
    [row.title, row.shortCode, row.shortTitle, row.description, row.profileTitle].some((value) =>
      String(value ?? "")
        .toLocaleLowerCase()
        .includes(term),
    ),
  )
})

const profileOptions = computed(() => profiles.value)

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}

async function load() {
  const token = ++generation
  loading.value = true
  error.value = ""
  success.value = ""
  rows.value = []
  form.value = null
  profiles.value = []
  try {
    if (listing.value) {
      const data = await baseService.get(endpoint.value, context, config)
      if (token === generation) rows.value = data.items
    } else {
      const data = await baseService.get(`${endpoint.value}/${id.value}`, context, config)
      if (token === generation) {
        form.value = data.item
        profiles.value = data.profiles
      }
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}

async function save() {
  if (!form.value || saving.value || loading.value) return
  const token = generation
  const editing = id.value > 0
  const payload =
    props.kind === "assignments"
      ? { profileId: form.value.profileId }
      : props.kind === "profiles"
        ? { title: form.value.title }
        : {
            title: form.value.title,
            shortTitle: form.value.shortTitle,
            description: form.value.description,
            profileId: form.value.profileId,
          }
  saving.value = true
  error.value = ""
  try {
    await baseService.post(`${endpoint.value}/${id.value}`, payload, {}, { ...config, params: context })
    if (token === generation) {
      await router.push({ name: section.value.list })
      success.value = t(editing ? "Update successful" : "Item added")
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

function remove(row) {
  if (saving.value || loading.value) return
  const token = generation
  const url = `${endpoint.value}/${row.id}/delete`
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
    accept: async () => {
      if (saving.value || token !== generation) return
      saving.value = true
      error.value = ""
      success.value = ""
      try {
        await baseService.post(url, {}, {}, { ...config, params: context })
        if (token === generation) {
          rows.value = rows.value.filter((item) => item.id !== row.id)
          success.value = t("Item deleted")
        }
      } catch (exception) {
        if (token === generation) report(exception)
      } finally {
        saving.value = false
      }
    },
  })
}

async function move(level, direction) {
  if (saving.value || loading.value) return
  const token = generation
  saving.value = true
  error.value = ""
  success.value = ""
  try {
    await baseService.post(
      `/admin/skill-level-data/levels/${level.id}/move`,
      { direction },
      {},
      { ...config, params: context },
    )
    if (token === generation) await load()
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

watch(
  () => [props.kind, props.mode, id.value],
  () => {
    search.value = ""
    load()
  },
  { immediate: true },
)
</script>

<template>
  <div
    class="flex flex-col gap-4"
    data-testid="skill-level-administration"
  >
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="listing && section.add && !loading && !error"
        :label="t(section.addLabel)"
        icon="plus"
        type="success"
        :route="{ name: section.add }"
        data-testid="skill-level-add"
      />
    </SectionHeader>
    <div
      v-if="listing"
      class="flex flex-wrap gap-2"
    >
      <BaseButton
        v-for="(tab, key) in sections"
        :key="key"
        :label="t(tab.label)"
        icon="list"
        :type="key === kind ? 'primary' : 'tertiary-alternative'"
        :route="{ name: tab.list }"
        :aria-current="key === kind ? 'page' : undefined"
      />
    </div>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      role="alert"
      >{{ error }}</Message
    >
    <Message
      v-if="success"
      severity="success"
      :closable="false"
      >{{ success }}</Message
    >
    <template v-if="listing && (!error || rows.length)">
      <div
        v-if="!loading"
        data-testid="skill-level-list"
      >
        <div
          v-if="kind === 'assignments'"
          class="mb-4 rounded-lg border border-gray-20 p-4"
        >
          <h2 class="mb-2 font-semibold">{{ t("How it works") }}</h2>
          <p>{{ t("Create profiles, add levels to them, then assign a profile to each skill.") }}</p>
        </div>
        <div class="mb-4 max-w-md [&>.field]:mb-0">
          <BaseInputText
            id="skill-level-search"
            v-model="search"
            name="q"
            :label="t('Search')"
            class="w-full"
          />
        </div>
        <BaseTable
          :values="filtered"
          :total-items="filtered.length"
          :is-loading="loading"
          data-key="id"
          :text-for-empty="t('No results found')"
        >
          <Column
            field="title"
            :header="t('Title')"
            sortable
          />
          <Column
            v-if="kind === 'assignments'"
            field="shortCode"
            :header="t('Short code')"
            sortable
          />
          <Column
            v-if="kind === 'levels'"
            field="shortTitle"
            :header="t('Short name')"
            sortable
          />
          <Column
            v-if="kind === 'levels'"
            field="description"
            :header="t('Description')"
          />
          <Column
            v-if="kind !== 'profiles'"
            field="profileTitle"
            :header="t('Profile')"
            sortable
          />
          <Column
            v-if="kind === 'levels'"
            field="position"
            :header="t('Position')"
            sortable
          />
          <Column
            v-if="kind === 'profiles'"
            :header="t('Skill levels')"
          >
            <template #body="{ data }">
              <div v-if="!data.levels.length">—</div>
              <div
                v-for="(level, index) in data.levels"
                :key="level.id"
                class="flex items-center gap-2"
                :data-testid="`profile-level-${level.id}`"
              >
                <div class="flex flex-1 flex-col py-1">
                  <span>{{ level.title }}</span>
                  <span
                    v-if="level.description"
                    class="text-sm text-gray-50"
                    >{{ level.description }}</span
                  >
                </div>
                <BaseButton
                  :label="t('Move up')"
                  icon="arrow-up"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :disabled="saving || index === 0"
                  data-testid="skill-level-up"
                  @click="move(level, 'up')"
                />
                <BaseButton
                  :label="t('Move down')"
                  icon="arrow-down"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :disabled="saving || index === data.levels.length - 1"
                  data-testid="skill-level-down"
                  @click="move(level, 'down')"
                />
              </div>
            </template>
          </Column>
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div
                class="flex gap-1"
                :data-testid="`skill-level-actions-${data.id}`"
              >
                <BaseButton
                  :label="t('Edit')"
                  icon="pencil"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :route="{ name: section.edit, params: { id: data.id } }"
                  data-testid="skill-level-edit"
                />
                <BaseButton
                  v-if="kind !== 'assignments'"
                  :label="t('Delete')"
                  icon="delete"
                  type="danger-text"
                  only-icon
                  size="small"
                  :disabled="saving"
                  data-testid="skill-level-delete"
                  @click="remove(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </div>
    </template>
    <form
      v-else-if="form"
      class="flex max-w-2xl flex-col gap-4 rounded-lg border border-gray-20 p-6"
      data-testid="skill-level-form"
      @submit.prevent="save"
    >
      <h2
        v-if="kind === 'assignments'"
        class="font-semibold"
      >
        {{ form.title }}
      </h2>
      <BaseInputText
        v-if="kind !== 'assignments'"
        id="skill-level-title"
        v-model="form.title"
        name="title"
        :label="t('Name')"
        :disabled="saving"
        maxlength="255"
        required
      />
      <BaseInputText
        v-if="kind === 'levels'"
        id="skill-level-short-title"
        v-model="form.shortTitle"
        name="shortTitle"
        :label="t('Short name')"
        :disabled="saving"
        maxlength="255"
        required
      />
      <BaseTextArea
        v-if="kind === 'levels'"
        id="skill-level-description"
        v-model="form.description"
        name="description"
        :label="t('Description')"
        :disabled="saving"
        rows="5"
      />
      <BaseSelect
        v-if="kind !== 'profiles'"
        id="skill-level-profile"
        v-model="form.profileId"
        name="profileId"
        :label="t('Profile')"
        :options="profileOptions"
        :disabled="saving"
        required
        filter
      />
      <Message
        v-if="kind !== 'profiles' && !profiles.length"
        severity="warn"
        :closable="false"
        >{{ t("You need to create a skill profile") }}</Message
      >
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :route="{ name: section.list }"
          :disabled="saving"
        />
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="success"
          is-submit
          :disabled="saving || (kind !== 'profiles' && !form.profileId)"
          :is-loading="saving"
          data-testid="skill-level-save"
        />
      </LayoutFormButtons>
    </form>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseButton
      v-if="error && !loading && !form && !rows.length"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
  </div>
</template>
