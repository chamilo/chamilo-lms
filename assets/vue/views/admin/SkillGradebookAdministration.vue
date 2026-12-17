<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const endpoint = "/admin/skill-gradebook-data"
const config = { skipCourseContext: true }
const listRoute = { name: "AdminSkillGradebooks" }
const id = computed(() => Number(route.params.id || 0))
const rows = ref([])
const search = ref("")
const certificate = ref(0)
const canEdit = ref(false)
const item = ref(null)
const options = ref([])
const selected = ref([])
const loading = ref(false)
const saving = ref(false)
const error = ref("")
let generation = 0
const certificateOptions = computed(() => [
  { value: 0, label: t("All") },
  { value: 1, label: t("With Certificate") },
  { value: 2, label: t("No certificate") },
])
const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return rows.value.filter(
    (row) =>
      (!certificate.value || row.hasCertificate === (certificate.value === 1)) &&
      [row.title, row.courseTitle, row.sessionTitle, ...row.skillNames].some((value) =>
        String(value ?? "")
          .toLocaleLowerCase()
          .includes(term),
      ),
  )
})

function gradebookUrl(row) {
  const query = new URLSearchParams({
    view: "overview",
    cid: String(row.courseId),
    sid: String(row.sessionId),
    gid: "0",
    categoryId: String(row.id),
  })
  return `/gradebook/redirect?${query}`
}

function report(exception) {
  const response = exception?.response
  const message = response?.data?.error
  error.value = t(
    typeof message === "string"
      ? message
      : response?.status === 403
        ? "Access denied"
        : response?.status === 404
          ? "Not found"
          : "An error occurred. Please try again.",
  )
}

async function load() {
  const current = ++generation
  loading.value = true
  error.value = ""
  item.value = null
  options.value = []
  selected.value = []
  rows.value = []
  canEdit.value = false
  try {
    if (props.mode === "list") {
      const response = await baseService.get(endpoint, {}, config)
      if (current !== generation) return
      rows.value = response.items
      canEdit.value = response.canEdit === true
    } else {
      const response = await baseService.get(`${endpoint}/${id.value}`, {}, config)
      if (current !== generation) return
      item.value = response.item
      options.value = response.skills
      selected.value = [...response.item.skillIds]
    }
  } catch (exception) {
    if (current === generation) report(exception)
  } finally {
    if (current === generation) loading.value = false
  }
}

async function save() {
  if (saving.value || loading.value || !item.value?.hasCertificate) return
  const current = generation
  saving.value = true
  error.value = ""
  try {
    await baseService.post(
      `${endpoint}/${id.value}`,
      { skillIds: selected.value, revision: item.value.revision },
      {},
      config,
    )
    if (current === generation) await router.push(listRoute)
  } catch (exception) {
    if (current === generation) report(exception)
  } finally {
    saving.value = false
  }
}

watch([() => props.mode, id], load, { immediate: true })
</script>

<template>
  <div
    class="flex flex-col gap-4"
    data-testid="skill-gradebook-page"
  >
    <SectionHeader :title="t(mode === 'list' ? 'Skills and assessments' : 'Link a skill to this gradebook')">
      <BaseButton
        v-if="mode === 'edit'"
        :label="t('Back')"
        icon="back"
        only-icon
        type="tertiary-alternative-text"
        :route="listRoute"
      />
    </SectionHeader>
    <p
      v-if="error"
      role="alert"
      class="text-danger"
      data-testid="skill-gradebook-error"
    >
      {{ error }}
    </p>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("In progress") }}
    </p>
    <template v-if="mode === 'list'">
      <p>{{ t("Manage the link between certificates and skills for each gradebook") }}</p>
      <div class="grid grid-cols-1 gap-2 md:grid-cols-2">
        <BaseInputText
          id="skill-gradebook-search"
          v-model="search"
          name="q"
          :label="t('Search')"
        />
        <BaseSelect
          id="skill-gradebook-certificate"
          v-model="certificate"
          name="certificate"
          :options="certificateOptions"
          :label="t('Certificate')"
        />
      </div>
      <BaseTable
        :values="filtered"
        :total-items="filtered.length"
        :is-loading="loading"
        data-key="id"
        :text-for-empty="t('No results found')"
        data-testid="skill-gradebook-list"
      >
        <Column
          field="title"
          :header="t('Title')"
          sortable
        >
          <template #body="{ data }"
            ><a
              :href="gradebookUrl(data)"
              class="text-primary"
              >{{ data.title }}</a
            ></template
          >
        </Column>
        <Column
          field="courseTitle"
          :header="t('Course')"
          sortable
        />
        <Column
          field="sessionTitle"
          :header="t('Session')"
          sortable
        >
          <template #body="{ data }">{{ data.sessionTitle || "—" }}</template>
        </Column>
        <Column
          field="hasCertificate"
          :header="t('Certificate')"
          sortable
        >
          <template #body="{ data }">
            <span :class="data.hasCertificate ? 'text-success' : 'text-gray-50'">{{
              t(data.hasCertificate ? "With Certificate" : "No certificate")
            }}</span>
          </template>
        </Column>
        <Column :header="t('Skills')">
          <template #body="{ data }">
            <span>{{ data.skillNames.join(", ") || "—" }}</span>
            <p
              v-if="data.protectedSkills"
              class="text-sm"
            >
              {{ t("Existing relationships outside your management scope are preserved.") }}
            </p>
          </template>
        </Column>
        <Column :header="t('Options')">
          <template #body="{ data }">
            <div
              class="flex justify-end"
              :data-testid="`skill-gradebook-actions-${data.id}`"
            >
              <BaseButton
                v-if="canEdit && data.hasCertificate"
                :label="t('Edit')"
                icon="pencil"
                type="secondary-text"
                only-icon
                size="small"
                :route="{ name: 'AdminSkillGradebookEdit', params: { id: data.id } }"
                data-testid="skill-gradebook-edit"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </template>
    <form
      v-else-if="item && !loading"
      class="flex flex-col gap-4 max-w-4xl"
      data-testid="skill-gradebook-form"
      @submit.prevent="save"
    >
      <h2 class="text-xl font-semibold">{{ item.title }}</h2>
      <p>
        {{ item.courseTitle }}<template v-if="item.sessionTitle"> — {{ item.sessionTitle }}</template>
      </p>
      <p
        v-if="!item.hasCertificate"
        class="text-danger"
        role="alert"
      >
        {{ t("Your gradebook first needs a certificate in order to be linked to a skill") }}
      </p>
      <template v-else>
        <p v-if="item.protectedSkills">
          {{ t("Existing relationships outside your management scope are preserved.") }}
        </p>
        <BaseMultiSelect
          v-model="selected"
          input-id="skill-gradebook-skills"
          :label="t('Skills')"
          :options="options"
          option-label="label"
          option-value="value"
          :show-toggle-all="false"
          filter
        />
      </template>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary"
          :route="listRoute"
          :disabled="saving"
        />
        <BaseButton
          v-if="item.hasCertificate"
          :label="t('Save')"
          icon="save"
          type="primary"
          is-submit
          :disabled="saving"
          :is-loading="saving"
          data-testid="skill-gradebook-save"
        />
      </LayoutFormButtons>
    </form>
  </div>
</template>
