<template>
  <div class="flex flex-col gap-8">
    <SectionHeader
      :title="'own' === data.view ? t('My skills') : t('Skills acquired')"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="canSeeSkillWheel"
        :label="t('Skills wheel')"
        :route="{ name: 'SkillWheel' }"
        icon="usage"
        type="primary-text"
      />
    </SectionHeader>

    <BaseMessage
      v-if="hasError"
      type="danger"
    >
      {{ t("An error occurred") }}
    </BaseMessage>

    <div
      v-if="'boss' === data.view || 'hrm' === data.view"
      class="grid gap-4 md:grid-cols-2"
    >
      <BaseSelect
        v-for="filter in filters"
        :id="`my-skills-${filter.name}`"
        :key="filter.name"
        :model-value="selected(filter.name)"
        :label="t(filter.label)"
        :options="filter.options"
        allow-clear
        @update:model-value="(value) => select(filter.name, value)"
      />
    </div>

    <template v-if="'own' === data.view && data.skills.length">
      <GlobalReportingLearnerSkillTree
        v-if="data.skillTree"
        :mode="data.skillTree.mode"
        :nodes="data.skillTree.nodes"
        :skill-url="badgeUrl"
      />
      <ul
        v-else
        class="flex flex-wrap gap-6"
      >
        <li
          v-for="skill in data.skills"
          :key="skill.id"
          class="w-32"
        >
          <a
            :href="badgeUrl(skill)"
            class="flex flex-col items-center gap-2 text-center text-body-2 text-gray-90 hover:text-primary"
          >
            <img
              :src="skill.image"
              :alt="skill.title"
              class="h-16 w-16 object-contain"
            />
            {{ skill.title }}
          </a>
        </li>
      </ul>
    </template>

    <BaseTable
      v-if="'own' === data.view || filters.some(({ name }) => selected(name))"
      :is-loading="isLoading"
      :text-for-empty="'own' === data.view ? t('Without achieved skills') : t('No results found')"
      :values="data.rows"
      data-key="id"
    >
      <Column
        v-if="'own' !== data.view"
        :header="t('Learner')"
        field="learner"
        sortable
      />
      <Column
        :header="t('Skill')"
        field="skill"
        sortable
      >
        <template #body="{ data: row }">
          <span class="flex items-center gap-2">
            <img
              :src="row.image"
              alt=""
              class="h-8 w-8 shrink-0 object-contain"
            />
            {{ row.skill }}
          </span>
        </template>
      </Column>
      <Column
        :header="t('Date')"
        field="acquiredAt"
        sortable
      >
        <template #body="{ data: row }">{{ abbreviatedDatetime(row.acquiredAt) }}</template>
      </Column>
      <Column
        :header="t('Course')"
        field="course"
        sortable
      >
        <template #body="{ data: row }">
          <span
            v-if="row.course"
            class="flex items-center gap-2"
          >
            <img
              :src="row.courseImage"
              alt=""
              class="h-8 w-8 shrink-0 rounded object-cover"
            />
            {{ row.course }}
          </span>
          <template v-else>-</template>
        </template>
      </Column>
    </BaseTable>
  </div>
</template>

<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import GlobalReportingLearnerSkillTree from "../globalReporting/GlobalReportingLearnerSkillTree.vue"
import { useFormatDate } from "../../composables/formatDate"
import { getMySkills } from "../../services/skillService"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const securityStore = useSecurityStore()
const { abbreviatedDatetime } = useFormatDate()

const FILTERS = ["learner", "course", "skill"]

const data = ref({ view: "own", skills: [], skillTree: null, rows: [] })
const isLoading = ref(true)
const hasError = ref(false)

const canSeeSkillWheel = computed(() => securityStore.isAdmin || securityStore.isHRM)
const filters = computed(() => {
  if ("boss" === data.value.view) {
    return [{ name: "learner", label: "Learner", options: data.value.learners }]
  }

  return "hrm" === data.value.view
    ? [
        { name: "course", label: "Course", options: data.value.courses },
        { name: "skill", label: "Skill", options: data.value.skills },
      ]
    : []
})

const selected = (name) => Number(route.query[name]) || null

// One filter at a time: the course or the skill.
const select = (name, value) => router.replace({ query: value ? { [name]: value } : {} })

const badgeUrl = (skill) =>
  `/badge/${Number(skill.id)}/user/${data.value.userId}?origin=${encodeURIComponent("/skill/my-skills")}`

watch(
  () => FILTERS.map((name) => selected(name)),
  async ([learner, course, skill]) => {
    isLoading.value = true
    hasError.value = false
    try {
      data.value = await getMySkills({ learner, course, skill })
    } catch (error) {
      console.error("[MySkills] Failed to load the skills", error)
      hasError.value = true
      data.value.rows = []
    } finally {
      isLoading.value = false
    }
  },
  { immediate: true },
)
</script>
