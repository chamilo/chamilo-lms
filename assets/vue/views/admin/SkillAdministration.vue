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
import BaseMultiSelect from "../../components/basecomponents/BaseMultiSelect.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import ExtraFieldInput from "../../components/admin/ExtraFieldInput.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const endpoint = "/admin/skill-definition-data"
const id = computed(() => Number(route.params.id || 0))
const fromWheel = computed(() => route.query.origin === "skill-wheel")
const returnSkill = computed(() => Number(route.query.return_skill || id.value || route.query.parent || 0))
const title = computed(() =>
  props.mode === "list"
    ? "Manage skills"
    : props.mode === "translation"
      ? "Translate this term"
      : id.value
        ? "Edit skill"
        : "Create skill",
)
const rows = ref([])
const tags = ref([])
const form = ref(null)
const parentOptions = ref([])
const gradebooks = ref([])
const originalGradebookIds = ref([])
const fields = ref([])
const extra = ref({})
const translations = ref([])
const original = ref("")
const originalTranslations = ref({})
const legacy = ref(false)
const canCreate = ref(false)
const search = ref("")
const tag = ref(0)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
let generation = 0

const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return rows.value.filter(
    (row) =>
      (!tag.value || row.tagIds.includes(tag.value)) &&
      [row.title, row.shortCode, row.description, ...row.parents].some((value) =>
        String(value ?? "")
          .toLocaleLowerCase()
          .includes(term),
      ),
  )
})
const tagOptions = computed(() => [{ value: 0, label: t("All") }, ...tags.value])
const backRoute = computed(() =>
  fromWheel.value
    ? { name: "SkillWheel", query: returnSkill.value > 0 ? { skillId: returnSkill.value } : {} }
    : { name: "AdminSkillDefinitions" },
)

function legacyUrl(editId, parentId = 0) {
  const query = new URLSearchParams({ legacy: "1" })
  if (editId) query.set("id", String(editId))
  if (parentId) query.set("parent", String(parentId))
  if (fromWheel.value) {
    query.set("origin", "skill-wheel")
    if (returnSkill.value > 0) query.set("return_skill", String(returnSkill.value))
  }
  return `/main/skills/${editId ? "skill_edit" : "skill_create"}.php?${query}`
}

function formRoute(editId = 0, parentId = 0) {
  return editId
    ? { name: "AdminSkillDefinitionEdit", params: { id: editId } }
    : { name: "AdminSkillDefinitionCreate", query: parentId ? { parent: parentId } : {} }
}

function report(exception) {
  const response = exception?.response
  error.value = t(
    response?.status === 403 ? "Access denied" : response?.data?.error || "An error occurred. Please try again.",
  )
}

async function load() {
  const token = ++generation
  loading.value = true
  error.value = ""
  success.value = ""
  form.value = null
  legacy.value = false
  rows.value = []
  canCreate.value = false
  translations.value = []
  try {
    if (props.mode === "list") {
      const data = await baseService.get(endpoint, context, config)
      if (token !== generation) return
      rows.value = data.items
      tags.value = data.tags
      canCreate.value = data.canCreate
    } else if (props.mode === "translation") {
      const data = await baseService.get(`${endpoint}/${id.value}/translations/${route.params.field}`, context, config)
      if (token !== generation) return
      translations.value = data.languages
      original.value = data.original
      originalTranslations.value = Object.fromEntries(data.languages.map((language) => [language.id, language.value]))
    } else {
      const data = await baseService.get(
        `${endpoint}/${id.value}`,
        { ...context, parent: Number(route.query.parent || 0) },
        config,
      )
      if (token !== generation) return
      legacy.value = data.legacy
      if (!data.legacy) {
        form.value = data.item
        fields.value = data.fields
        parentOptions.value = data.parents
        gradebooks.value = data.gradebooks
        originalGradebookIds.value = id.value ? [...data.item.gradebookIds] : []
        extra.value = Object.fromEntries(data.fields.map((field) => [field.variable, field.initialValue]))
      }
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}

async function save() {
  if (!form.value || loading.value || saving.value) return
  const token = generation
  const { title, shortCode, description, criteria, acquirable, parentIds, gradebookIds, revision } = form.value
  saving.value = true
  error.value = ""
  try {
    const data = await baseService.post(
      `${endpoint}/${id.value}`,
      {
        title,
        shortCode,
        description,
        criteria,
        acquirable,
        parentIds,
        gradebookIds: acquirable
          ? gradebookIds
          : gradebookIds.filter((value) => originalGradebookIds.value.includes(value)),
        revision,
        extra: extra.value,
      },
      {},
      { ...config, params: context },
    )
    if (token !== generation) return
    await router.push(fromWheel.value ? { name: "SkillWheel", query: { skillId: data.id } } : backRoute.value)
    success.value = t("Update successful")
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

async function saveTranslations() {
  if (loading.value || saving.value) return
  const token = generation
  const url = `${endpoint}/${id.value}/translations/${route.params.field}`
  const values = Object.fromEntries(
    translations.value
      .filter((language) => language.value !== originalTranslations.value[language.id])
      .map((language) => [language.id, language.value]),
  )
  saving.value = true
  error.value = ""
  success.value = ""
  try {
    await baseService.post(url, { values }, {}, { ...config, params: context })
    if (token === generation) {
      await load()
      success.value = t("Translation saved.")
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

function toggle(row) {
  if (saving.value || loading.value || !row.canToggle) return
  const token = generation
  const enabled = row.status === 0
  requireConfirmation({
    message: t(enabled ? "Please confirm your choice" : "Disabling a skill also disables its direct child skills."),
    accept: async () => {
      if (token !== generation || saving.value) return
      saving.value = true
      error.value = ""
      try {
        await baseService.post(`${endpoint}/${row.id}/status`, { enabled }, {}, { ...config, params: context })
        if (token === generation) await load()
      } catch (exception) {
        if (token === generation) report(exception)
      } finally {
        saving.value = false
      }
    },
  })
}

watch(
  () => [props.mode, id.value, route.params.field, route.query.parent],
  () => {
    search.value = ""
    tag.value = Number(route.query.tag_id || 0) || 0
    load()
  },
  { immediate: true },
)
</script>

<template>
  <div
    class="flex flex-col gap-4"
    data-testid="skill-definition-administration"
  >
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="mode === 'list' && canCreate"
        :label="t('Create skill')"
        icon="plus"
        type="success"
        :route="formRoute()"
        data-testid="skill-definition-add"
      />
    </SectionHeader>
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
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-if="mode === 'list' && (!error || rows.length)">
      <div class="flex flex-wrap gap-2">
        <BaseButton
          :label="t('Skills wheel')"
          icon="wheel"
          type="tertiary-alternative"
          :route="{ name: 'SkillWheel' }"
        />
        <BaseButton
          v-if="canCreate"
          :label="t('Import skills from a CSV file')"
          icon="import"
          type="tertiary-alternative"
          :route="{ name: 'AdminSkillImport' }"
        />
        <BaseButton
          :label="t('Badges')"
          icon="certificate-selected"
          type="tertiary-alternative"
          :route="{ name: 'AdminSkillBadges' }"
        />
      </div>
      <div
        v-if="!loading"
        data-testid="skill-definition-list"
      >
        <div class="grid grid-cols-1 gap-2 md:grid-cols-2">
          <BaseInputText
            id="skill-definition-search"
            v-model="search"
            name="q"
            :label="t('Search')"
          />
          <BaseSelect
            v-if="tags.length"
            id="skill-definition-tag"
            v-model="tag"
            name="tag_id"
            :options="tagOptions"
            :label="t('Filter by tags')"
            filter
          />
        </div>
        <BaseTable
          :values="filtered"
          :total-items="filtered.length"
          :is-loading="loading"
          data-key="id"
          :text-for-empty="t('No skills found')"
        >
          <Column :header="t('Badges')">
            <template #body="{ data }"
              ><img
                v-if="data.asset"
                :src="data.asset"
                alt=""
                loading="lazy"
                class="h-10 w-10 rounded-lg object-cover"
            /></template>
          </Column>
          <Column
            field="title"
            :header="t('Name')"
            sortable
          />
          <Column
            field="shortCode"
            :header="t('Short code')"
            sortable
          />
          <Column :header="t('Parent')"
            ><template #body="{ data }">{{ data.parents.filter(Boolean).join(", ") || "—" }}</template></Column
          >
          <Column
            field="description"
            :header="t('Description')"
          />
          <Column
            field="status"
            :header="t('Status')"
            sortable
            ><template #body="{ data }"
              ><span
                :data-status="data.status"
                :class="data.status ? 'text-success' : 'text-gray-50'"
                >{{ t(data.status ? "Enabled" : "Disabled") }}</span
              ></template
            ></Column
          >
          <Column :header="t('Options')">
            <template #body="{ data }">
              <div
                class="flex flex-wrap justify-end gap-1"
                :data-testid="`skill-definition-actions-${data.id}`"
              >
                <BaseButton
                  v-if="data.canEdit"
                  :label="t('Edit')"
                  icon="pencil"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :route="formRoute(data.id)"
                  data-testid="skill-definition-edit"
                />
                <BaseButton
                  v-if="data.canAddChild"
                  :label="t('Create child skill')"
                  icon="plus"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :route="formRoute(0, data.id)"
                  data-testid="skill-definition-child"
                />
                <BaseButton
                  v-if="data.canEdit"
                  :label="t('Create badge')"
                  icon="certificate-selected"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :route="{ name: 'AdminSkillBadgeEdit', params: { id: data.id } }"
                  data-testid="skill-definition-badge"
                />
                <BaseButton
                  v-if="data.canToggle"
                  :label="t(data.status ? 'Disable' : 'Enable')"
                  :icon="data.status ? 'toggle-switch' : 'toggle-switch-off'"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :disabled="saving"
                  data-testid="skill-definition-status"
                  @click="toggle(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </div>
    </template>
    <template v-else-if="mode === 'form' && !loading && legacy">
      <Message
        severity="info"
        :closable="false"
        >{{ t("This skill form contains additional field types that still use the legacy editor.") }}</Message
      >
      <div class="flex gap-2">
        <BaseButton
          :label="t('Back')"
          icon="back"
          type="tertiary-alternative"
          :route="backRoute"
        />
        <BaseButton
          :label="t(id ? 'Edit skill' : 'Create skill')"
          icon="pencil"
          type="primary"
          :to-url="legacyUrl(id, Number(route.query.parent || 0))"
          data-testid="skill-definition-legacy-form"
        />
      </div>
    </template>
    <form
      v-else-if="mode === 'form' && form && !loading"
      class="flex flex-col gap-2 max-w-4xl"
      data-testid="skill-definition-form"
      @submit.prevent="save"
    >
      <div
        v-if="id"
        class="flex flex-wrap gap-2"
      >
        <BaseButton
          :label="`${t('Translate this term')}: ${t('Name')}`"
          icon="pencil"
          type="tertiary-alternative"
          :route="{ name: 'AdminSkillDefinitionTranslate', params: { id, field: 'name' }, query: route.query }"
          v-if="form.canTranslate"
        />
        <BaseButton
          :label="`${t('Translate this term')}: ${t('Short code')}`"
          icon="pencil"
          type="tertiary-alternative"
          :route="{ name: 'AdminSkillDefinitionTranslate', params: { id, field: 'code' }, query: route.query }"
          v-if="form.canTranslate"
        />
      </div>
      <BaseInputText
        id="skill-definition-title"
        v-model="form.title"
        name="title"
        :label="t('Name')"
        required
        :disabled="saving"
      />
      <BaseInputText
        id="skill-definition-code"
        v-model="form.shortCode"
        name="shortCode"
        :label="t('Short code')"
        maxlength="255"
        :disabled="saving"
      />
      <Message
        v-if="form.protectedParents || form.protectedGradebooks"
        severity="info"
        :closable="false"
        >{{ t("Existing relationships outside your management scope are preserved.") }}</Message
      >
      <BaseMultiSelect
        v-if="id !== 1"
        v-model="form.parentIds"
        input-id="skill-definition-parents"
        :label="t('Parent')"
        :options="parentOptions"
        option-label="label"
        option-value="value"
        filter
      />
      <BaseMultiSelect
        v-model="form.gradebookIds"
        input-id="skill-definition-gradebooks"
        :label="t('Assessments')"
        :options="gradebooks"
        option-label="label"
        option-value="value"
        filter
      />
      <BaseTextArea
        id="skill-definition-description"
        v-model="form.description"
        name="description"
        :label="t('Description')"
        rows="5"
        :disabled="saving"
      />
      <BaseCheckbox
        id="skill-definition-acquirable"
        v-model="form.acquirable"
        name="acquirable"
        :label="t('Acquirable')"
        :disabled="saving"
      />
      <BaseTextArea
        id="skill-definition-criteria"
        v-model="form.criteria"
        name="criteria"
        :label="t('Criteria to earn the badge')"
        rows="5"
        :disabled="saving"
      />
      <ExtraFieldInput
        v-for="field in fields"
        :key="field.variable"
        v-model="extra[field.variable]"
        :field="field"
        :disabled="saving"
      />
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary"
          :route="backRoute"
        />
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="primary"
          is-submit
          :disabled="saving"
          :is-loading="saving"
          data-testid="skill-definition-save"
        />
      </LayoutFormButtons>
    </form>
    <form
      v-else-if="mode === 'translation' && !loading && (!error || translations.length)"
      class="flex flex-col gap-2 max-w-4xl"
      data-testid="skill-definition-translations"
      @submit.prevent="saveTranslations"
    >
      <BaseInputText
        id="skill-definition-original"
        :model-value="original"
        name="original"
        :label="t('Original name')"
        disabled
      />
      <BaseInputText
        v-for="language in translations"
        :key="language.id"
        :id="`skill-language-${language.id}`"
        v-model="language.value"
        :name="`language_${language.id}`"
        :label="language.label"
        :disabled="saving"
      />
      <LayoutFormButtons>
        <BaseButton
          :label="t('Back')"
          icon="back"
          type="tertiary"
          :route="{ name: 'AdminSkillDefinitionEdit', params: { id }, query: route.query }"
        />
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="primary"
          is-submit
          :disabled="saving"
          data-testid="skill-definition-translation-save"
        />
      </LayoutFormButtons>
    </form>
  </div>
</template>
