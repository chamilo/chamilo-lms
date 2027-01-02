<script setup>
import { computed, ref, watch } from "vue"
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputNumber from "../../components/basecomponents/BaseInputNumber.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"
import { useSecurityStore } from "../../store/securityStore"

const props = defineProps({
  mode: { type: String, required: true },
  // The type of the items that have the fields: "session", "work", "lp"...
  handler: { type: String, default: "session" },
})
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const securityStore = useSecurityStore()
const route = useRoute()
const router = useRouter()
const endpoint = computed(() => `/admin/${props.handler}-extra-field-data`)
const routes = computed(() => {
  // Users, courses and sessions have their own routes, under their section of the administration.
  const prefix = { session: "AdminSession", user: "AdminUser", course: "AdminCourse" }[props.handler] || "AdminItem"
  return {
    list: `${prefix}ExtraFields`,
    add: `${prefix}ExtraFieldAdd`,
    edit: `${prefix}ExtraFieldEdit`,
    options: `${prefix}ExtraFieldOptions`,
  }
})
const ownSection = computed(() => ["session", "user", "course"].includes(props.handler))
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const listRoute = computed(() => ({ name: routes.value.list }))
const id = computed(() => Number(route.params.id || 0))
const listing = computed(() => props.mode === "list")
const managingOptions = computed(() => props.mode === "options")
const managingTranslation = computed(() => !listing.value && id.value > 0 && route.query.translate === "1")
const translationOptionId = computed(() => (managingOptions.value ? Number(route.query.option_id || 0) : 0))
const managingWorkflow = computed(
  () => managingOptions.value && !managingTranslation.value && route.query.workflow === "1",
)
const translation = ref(null)
const translationRows = ref([])
const workflowRole = computed(() => ([1, 5].includes(Number(route.query.role)) ? Number(route.query.role) : 0))
const workflow = ref(null)
const workflowRoleKey = ref(0)
const transitions = ref([])
const workflowRoles = computed(() => [
  { value: 0, label: t("Please select an option") },
  { value: 1, label: t("Trainer") },
  { value: 5, label: t("Learner") },
])
const form = ref(null)
const state = ref(null)
const items = ref([])
const types = ref([])
const optionTypes = ref([])
const search = ref("")
const optionForm = ref(null)
const possibleValues = ref("")
const loading = ref(false)
const saving = ref(false)
const uncertain = ref(false)
const error = ref("")
const success = ref("")
const original = ref("")
let generation = 0
const locked = computed(() => loading.value || saving.value || uncertain.value)
const dirty = computed(() => original.value !== "" && original.value !== snapshot())
const title = computed(() =>
  managingTranslation.value
    ? "Translate this term"
    : managingWorkflow.value
      ? "Edit this field's workflow"
      : managingOptions.value
        ? "Edit extra field options"
        : listing.value
          ? { session: "Manage session fields", user: "Profiling", course: "Manage extra fields for courses" }[
              props.handler
            ] || "Extra fields"
          : id.value
            ? "Edit"
            : "Add",
)
const hasOptions = computed(() => optionTypes.value.includes(form.value?.valueType))
const tree = computed(() => [8, 26, 27].includes(form.value?.valueType))
const immutable = computed(
  () =>
    state.value &&
    (state.value.valueCount ||
      state.value.tagCount ||
      state.value.searchCount ||
      state.value.workflowCount ||
      state.value.options.length),
)
const filtered = computed(() => {
  const q = search.value.trim().toLocaleLowerCase()
  return items.value.filter((item) =>
    [item.displayText, item.variable, item.typeLabel].some((value) => value.toLocaleLowerCase().includes(q)),
  )
})
const priorityOptions = computed(() => [
  { value: "", label: t("Please select an option") },
  { value: "1", label: t("Success") },
  { value: "2", label: t("Information") },
  { value: "3", label: t("Warning!") },
  { value: "4", label: t("Error") },
])
const parentOptions = computed(() => {
  const options = state.value?.options || []
  const roots = options.filter((option) => option.value === "0")
  const parents =
    form.value?.valueType === 26
      ? []
      : form.value?.valueType === 8
        ? roots
        : options.filter((option) => option.value === "0" || roots.some((root) => String(root.id) === option.value))
  return [
    { value: "0", label: t("None") },
    ...parents.map((option) => ({ value: String(option.id), label: `${option.displayText} (#${option.id})` })),
  ]
})
const optionExample = computed(() => {
  switch (form.value?.valueType) {
    case 8:
      return "France:Paris;Lyon|Peru:Lima;Iquitos"
    case 26:
      return "Option 1|Option 2"
    case 27:
      return "France\\North:Paris;Lille|Peru\\Loreto:Iquitos"
    default:
      return "Option 1;Option 2;Option 3"
  }
})
const flags = computed(() => [
  { key: "visibleToSelf", label: "Visible to self" },
  { key: "visibleToOthers", label: "Visible to others" },
  { key: "changeable", label: "Can change" },
  { key: "filter", label: "Filter" },
  ...(props.handler === "user"
    ? [{ key: "autoRemove", label: "Auto remove", formLabel: "Remove on anonymization" }]
    : []),
])

function snapshot() {
  return JSON.stringify({
    form: form.value,
    option: optionForm.value,
    possibleValues: possibleValues.value,
    transitions: [...transitions.value].sort(),
    translations: translationRows.value,
  })
}
function markClean() {
  original.value = snapshot()
}
function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}
async function readState(fieldId) {
  return baseService.get(`${endpoint.value}/${fieldId}`, context, config)
}
async function load() {
  const token = ++generation
  loading.value = true
  uncertain.value = false
  error.value = ""
  success.value = ""
  original.value = ""
  form.value = null
  state.value = null
  optionForm.value = null
  workflow.value = null
  translation.value = null
  translationRows.value = []
  transitions.value = []
  possibleValues.value = ""
  items.value = []
  try {
    const data = await baseService.get(endpoint.value, context, config)
    if (token !== generation) return
    items.value = data.items
    types.value = data.types
    optionTypes.value = data.optionTypes
    if (!listing.value) {
      if (id.value) {
        const detail = await readState(id.value)
        if (token !== generation) return
        state.value = detail
        form.value = { ...detail.field }
        if (managingTranslation.value) {
          const optionId = translationOptionId.value
          if (!Number.isSafeInteger(optionId) || (managingOptions.value && optionId <= 0)) {
            error.value = t("Invalid selection.")
            return
          }
          const translationData = await baseService.get(
            `${endpoint.value}/${id.value}/translations/${optionId}`,
            context,
            config,
          )
          if (token !== generation) return
          translation.value = translationData
          translationRows.value = translationData.translations.map((row) => ({ ...row }))
        } else if (managingWorkflow.value && form.value.valueType === 4 && workflowRole.value) {
          const matrix = await baseService.get(
            `${endpoint.value}/${id.value}/workflow/${workflowRole.value}`,
            context,
            config,
          )
          if (token !== generation) return
          workflow.value = matrix
          transitions.value = [...matrix.transitions]
        } else if (
          !managingWorkflow.value &&
          managingOptions.value &&
          optionTypes.value.includes(form.value.valueType)
        ) {
          if (route.query.add === "1") {
            optionForm.value = {
              id: 0,
              displayText: "",
              value: tree.value ? "0" : "",
              optionOrder: Math.max(0, ...detail.options.map((item) => item.optionOrder)) + 1,
              priority: "",
              priorityMessage: "",
            }
          } else if (route.query.option_id) {
            const selected = detail.options.find((item) => String(item.id) === route.query.option_id)
            if (selected) optionForm.value = { ...selected }
          }
        }
      } else {
        const order = Math.max(0, ...items.value.map((item) => item.fieldOrder)) + 1
        form.value = {
          displayText: "",
          variable: "",
          valueType: 1,
          description: "",
          helperText: "",
          defaultValue: "",
          fieldOrder: order,
          visibleToSelf: false,
          visibleToOthers: false,
          changeable: false,
          filter: false,
          ...(props.handler === "user" ? { autoRemove: false } : {}),
        }
      }
    }
    markClean()
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}
async function post(path, payload) {
  return baseService.post(path, payload, {}, { ...config, params: context })
}
async function perform(callback) {
  if (locked.value) return
  saving.value = true
  error.value = ""
  success.value = ""
  try {
    await callback()
  } catch (exception) {
    report(exception)
    uncertain.value = !exception?.response || exception.response.status === 409 || exception.response.status >= 500
  } finally {
    saving.value = false
  }
}
async function saveField() {
  if (!form.value) return
  await perform(async () => {
    const payload = {
      ...form.value,
      revision: state.value?.revision,
      possibleValues: hasOptions.value ? possibleValues.value : "",
    }
    const saved = await post(`${endpoint.value}/${id.value}`, payload)
    markClean()
    saving.value = false
    await router.push(
      props.handler === "session" && hasOptions.value && !id.value
        ? { name: routes.value.options, params: { id: saved.id } }
        : listRoute.value,
    )
  })
}
async function removeField(row) {
  if (locked.value) return
  error.value = ""
  let detail
  loading.value = true
  try {
    detail = await readState(row.id)
  } catch (exception) {
    report(exception)
    return
  } finally {
    loading.value = false
  }
  requireConfirmation({
    message: `${t("Delete this field and all its stored values across all portals?")}\n${detail.field.displayText} — ${t("Stored values")}: ${detail.valueCount}`,
    accept: () =>
      perform(async () => {
        await post(`${endpoint.value}/${row.id}/delete`, { revision: detail.revision, confirmed: true })
        await load()
        success.value = t("Item deleted")
      }),
  })
}
function editOption(option = null) {
  if (locked.value) return
  const start = () => {
    const order = Math.max(0, ...state.value.options.map((item) => item.optionOrder)) + 1
    optionForm.value = option
      ? { ...option }
      : { id: 0, displayText: "", value: tree.value ? "0" : "", optionOrder: order, priority: "", priorityMessage: "" }
    markClean()
  }
  if (dirty.value) requireConfirmation({ message: t("Discard unsaved selections?"), accept: start })
  else start()
}
function cancelOption() {
  const close = () => {
    optionForm.value = null
    markClean()
  }
  if (dirty.value) requireConfirmation({ message: t("Discard unsaved selections?"), accept: close })
  else close()
}
async function saveOption() {
  if (!optionForm.value) return
  const fieldId = id.value
  const optionId = optionForm.value.id
  await perform(async () => {
    await post(`${endpoint.value}/${fieldId}/options/${optionId}`, {
      ...optionForm.value,
      revision: state.value.revision,
    })
    await load()
    optionForm.value = null
    markClean()
    success.value = t(optionId ? "Item updated" : "Item added")
  })
}
function removeOption(option) {
  if (locked.value || optionForm.value) return
  const fieldId = id.value
  const revision = state.value.revision
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: () =>
      perform(async () => {
        await post(`${endpoint.value}/${fieldId}/options/${option.id}/delete`, { revision, confirmed: true })
        await load()
        success.value = t("Item deleted")
      }),
  })
}
function selectWorkflowRole(event) {
  if (locked.value) return
  const query = { workflow: "1" }
  if (event.value) query.role = String(event.value)
  router.push({ name: routes.value.options, params: { id: id.value }, query }).finally(() => {
    workflowRoleKey.value++
  })
}
function selectAllTransitions() {
  if (!workflow.value || locked.value) return
  transitions.value = workflow.value.options.flatMap((from) =>
    workflow.value.options.map((to) => `${from.id}:${to.id}`),
  )
}
async function saveWorkflow() {
  if (!workflow.value || !workflowRole.value) return
  await perform(async () => {
    const matrix = await post(`${endpoint.value}/${id.value}/workflow/${workflowRole.value}`, {
      revision: workflow.value.revision,
      transitions: transitions.value,
    })
    workflow.value = matrix
    transitions.value = [...matrix.transitions]
    markClean()
    success.value = t("Item updated")
  })
}
async function saveTranslation() {
  if (!translation.value || !managingTranslation.value) return
  await perform(async () => {
    const data = await post(`${endpoint.value}/${id.value}/translations/${translationOptionId.value}`, {
      revision: translation.value.revision,
      translations: translationRows.value.map(({ id, value }) => ({ id, value })),
    })
    translation.value = data
    translationRows.value = data.translations.map((row) => ({ ...row }))
    markClean()
    success.value = t("Item updated")
  })
}
function goBack() {
  if (managingTranslation.value) {
    router.push(
      managingOptions.value
        ? {
            name: routes.value.options,
            params: { id: id.value },
            query: { option_id: String(translationOptionId.value) },
          }
        : { name: routes.value.edit, params: { id: id.value } },
    )
    return
  }
  if (listing.value) {
    // The list of the types of items is only for global administrators.
    router.push({
      name: securityStore.isGranted("ROLE_GLOBAL_ADMIN") ? "AdminExtraFieldDirectory" : "AdminPlatformSection",
    })
    return
  }
  router.push(managingOptions.value ? { name: routes.value.edit, params: { id: id.value } } : listRoute.value)
}
function allowLeave(to) {
  if (saving.value) return false
  if (!dirty.value) return true
  requireConfirmation({
    message: t("Discard unsaved selections?"),
    accept: () => {
      original.value = ""
      router.push(to.fullPath)
    },
  })
  return false
}
onBeforeRouteLeave(allowLeave)
onBeforeRouteUpdate(allowLeave)
watch(
  () => [
    route.name,
    props.handler,
    route.params.id,
    route.query.add,
    route.query.workflow,
    route.query.role,
    route.query.translate,
    route.query.option_id,
  ],
  load,
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="ownSection ? t(title) : `${t(title)}: ${handler}`"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="!listing || !ownSection"
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        :disabled="saving"
        @click="goBack"
        size="small"
      />
      <BaseButton
        v-if="listing"
        :label="t('Add')"
        icon="plus"
        type="success"
        :route="{ name: routes.add }"
        only-icon
        size="small"
      />
    </SectionHeader>
    <Message
      severity="info"
      :closable="false"
      >{{
        t(
          handler === "session"
            ? "Session field definitions are shared by all portals."
            : "Field definitions are shared by all portals.",
        )
      }}</Message
    >
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <Message
      v-if="success"
      severity="success"
      :closable="false"
      >{{ success }}</Message
    >
    <BaseButton
      v-if="uncertain"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>

    <template v-if="listing">
      <div class="max-w-md">
        <BaseInputText
          :id="`${handler}-field-search`"
          v-model="search"
          name="q"
          :label="t('Search')"
        />
      </div>
      <BaseTable
        :values="filtered"
        :is-loading="loading"
        :total-items="filtered.length"
        data-key="id"
        :text-for-empty="t('No data available')"
      >
        <Column
          field="displayText"
          :header="t('Name')"
          sortable
        />
        <Column
          field="variable"
          :header="t('Field label')"
          sortable
        />
        <Column
          field="typeLabel"
          :header="t('Type')"
          sortable
        />
        <Column
          v-for="flag in flags"
          :key="flag.key"
          :field="flag.key"
          :header="t(flag.label)"
          sortable
        >
          <template #body="{ data }">{{ t(data[flag.key] ? "Yes" : "No") }}</template>
        </Column>
        <Column
          field="fieldOrder"
          :header="t('Order')"
          sortable
        />
        <Column :header="t('Detail')">
          <template #body="{ data }">
            <div class="flex gap-1">
              <BaseButton
                :label="t('Edit')"
                icon="pencil"
                type="secondary-text"
                only-icon
                size="small"
                :route="{ name: routes.edit, params: { id: data.id } }"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                :disabled="locked"
                @click="removeField(data)"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </template>

    <template v-else-if="managingTranslation">
      <form
        v-if="translation"
        class="flex max-w-4xl flex-col gap-5"
        data-testid="extra-field-translation-form"
        @submit.prevent="saveTranslation"
      >
        <h2 class="text-lg font-semibold">{{ translation.displayText }}</h2>
        <BaseInputText
          v-for="row in translationRows"
          :id="`${handler}-field-translation-${row.id}`"
          :key="row.id"
          v-model="row.value"
          :name="`language[${row.id}]`"
          :label="row.label"
          maxlength="255"
          :disabled="locked"
        />
        <Message
          v-if="!translationRows.length"
          severity="info"
          :closable="false"
          >{{ t("No data available") }}</Message
        >
        <LayoutFormButtons>
          <BaseButton
            :label="t('Cancel')"
            icon="close"
            type="tertiary-alternative"
            :disabled="saving"
            @click="goBack"
          />
          <BaseButton
            :label="t('Save')"
            icon="save"
            type="success"
            is-submit
            :disabled="locked || !translationRows.length"
            :is-loading="saving"
          />
        </LayoutFormButtons>
      </form>
    </template>
    <template v-else-if="form && !managingOptions">
      <form
        class="flex max-w-4xl flex-col gap-5"
        data-testid="extra-field-definition-form"
        @submit.prevent="saveField"
      >
        <BaseInputText
          :id="`${handler}-field-name`"
          v-model="form.displayText"
          name="displayText"
          :label="t('Name')"
          maxlength="255"
          required
          :disabled="locked"
        />
        <BaseTinyEditor
          :editor-id="`${handler}-field-description`"
          :enable-image-map="false"
          v-model="form.description"
          :title="t('Description')"
          compact-toolbar
          :full-page="false"
        />
        <BaseTextArea
          :id="`${handler}-field-help`"
          v-model="form.helperText"
          name="helperText"
          :label="t('Helper text')"
          rows="3"
          :disabled="locked"
        />
        <BaseSelect
          :id="`${handler}-field-type`"
          v-model="form.valueType"
          name="valueType"
          :label="t('Field type')"
          :options="types"
          :disabled="locked || Boolean(immutable)"
        />
        <BaseInputText
          :id="`${handler}-field-variable`"
          v-model="form.variable"
          name="variable"
          :label="t('Field label')"
          maxlength="255"
          :disabled="locked || Boolean(immutable)"
        />
        <Message
          v-if="immutable"
          severity="info"
          :closable="false"
          >{{ t("A field with existing data or dependencies cannot change its label or type.") }}</Message
        >
        <template v-if="!id && hasOptions">
          <BaseInputText
            :id="`${handler}-field-possible-values`"
            v-model="possibleValues"
            name="possibleValues"
            :label="t('Possible values')"
            :disabled="locked"
          />
          <p class="text-sm">{{ t("Example") }}: {{ optionExample }}</p>
        </template>
        <BaseInputText
          :id="`${handler}-field-default`"
          v-model="form.defaultValue"
          name="defaultValue"
          :label="t('Default value')"
          :disabled="locked"
        />
        <div class="grid gap-3 sm:grid-cols-2">
          <BaseCheckbox
            v-for="flag in flags"
            :id="`${handler}-field-${flag.key}`"
            :key="flag.key"
            v-model="form[flag.key]"
            :name="flag.key"
            :label="t(flag.formLabel || flag.label)"
            :disabled="locked"
          />
        </div>
        <p
          v-if="handler === 'user'"
          class="text-sm text-gray-90"
        >
          {{
            t(
              "Remove this value when anonymizing a user, because it could otherwise help identify the user despite the anonymization.",
            )
          }}
        </p>
        <BaseInputNumber
          :id="`${handler}-field-order`"
          v-model="form.fieldOrder"
          name="fieldOrder"
          :label="t('Order')"
          :min="0"
          :max="2147483647"
          :disabled="locked"
        />
        <div
          v-if="id"
          class="flex flex-wrap gap-3"
        >
          <RouterLink
            v-if="hasOptions"
            :to="{ name: routes.options, params: { id } }"
            class="text-primary hover:underline"
            >{{ t("Edit extra field options") }}</RouterLink
          >
          <RouterLink
            :to="{ name: routes.edit, params: { id }, query: { translate: '1' } }"
            class="text-primary hover:underline"
            >{{ t("Translate this term") }}</RouterLink
          >
          <RouterLink
            v-if="form.valueType === 4"
            :to="{ name: routes.options, params: { id }, query: { workflow: '1' } }"
            class="text-primary hover:underline"
            >{{ t("Edit this field's workflow") }}</RouterLink
          >
        </div>
        <LayoutFormButtons>
          <BaseButton
            :label="t('Cancel')"
            icon="close"
            type="tertiary-alternative"
            :disabled="saving"
            @click="goBack"
          />
          <BaseButton
            :label="t('Save')"
            name="submit"
            icon="save"
            type="success"
            is-submit
            :disabled="locked"
            :is-loading="saving"
          />
        </LayoutFormButtons>
      </form>
    </template>

    <template v-else-if="managingWorkflow && state">
      <h2 class="text-lg font-semibold">{{ state.field.displayText }}</h2>
      <Message
        v-if="form.valueType !== 4"
        severity="warn"
        :closable="false"
        >{{ t("Invalid selection.") }}</Message
      >
      <template v-else>
        <div class="max-w-md">
          <BaseSelect
            :id="`${handler}-workflow-role`"
            :key="workflowRoleKey"
            name="role"
            :model-value="workflowRole"
            :label="t('Select role')"
            :options="workflowRoles"
            :disabled="locked"
            @change="selectWorkflowRole"
          />
        </div>
        <form
          v-if="workflow"
          class="flex flex-col gap-4"
          data-testid="extra-field-workflow-form"
          @submit.prevent="saveWorkflow"
        >
          <Message
            v-if="!workflow.options.length"
            severity="info"
            :closable="false"
            >{{ t("No data available") }}</Message
          >
          <template v-else>
            <div class="overflow-x-auto">
              <table class="w-full border-collapse text-sm">
                <thead>
                  <tr class="bg-gray-10">
                    <th
                      scope="col"
                      class="border border-gray-20 p-3 text-start"
                    >
                      {{ t("Status") }}
                    </th>
                    <th
                      v-for="option in workflow.options"
                      :key="option.id"
                      scope="col"
                      class="border border-gray-20 p-3"
                    >
                      {{ option.displayText }}
                    </th>
                  </tr>
                </thead>
                <tbody>
                  <tr
                    v-for="from in workflow.options"
                    :key="from.id"
                  >
                    <th
                      scope="row"
                      class="border border-gray-20 p-3 text-start"
                    >
                      {{ from.displayText }}
                    </th>
                    <td
                      v-for="to in workflow.options"
                      :key="to.id"
                      class="border border-gray-20 p-3"
                    >
                      <BaseCheckbox
                        :id="`workflow-${from.id}-${to.id}`"
                        v-model="transitions"
                        name="transitions"
                        label=""
                        :aria-label="`${from.displayText} → ${to.displayText}`"
                        :value="`${from.id}:${to.id}`"
                        :disabled="locked"
                      />
                    </td>
                  </tr>
                </tbody>
              </table>
            </div>
            <div class="flex flex-wrap gap-2">
              <BaseButton
                :label="t('Select all')"
                type="primary"
                :disabled="locked"
                @click="selectAllTransitions"
              />
              <BaseButton
                :label="t('Unselect all')"
                type="primary"
                :disabled="locked"
                @click="transitions = []"
              />
            </div>
            <LayoutFormButtons>
              <BaseButton
                :label="t('Cancel')"
                icon="close"
                type="tertiary-alternative"
                :disabled="saving"
                @click="goBack"
              />
              <BaseButton
                :label="t('Save')"
                icon="save"
                type="success"
                is-submit
                :disabled="locked"
                :is-loading="saving"
              />
            </LayoutFormButtons>
          </template>
        </form>
      </template>
    </template>

    <template v-else-if="managingOptions && state">
      <h2 class="text-lg font-semibold">{{ state.field.displayText }} ({{ state.field.variable }})</h2>
      <Message
        v-if="!hasOptions"
        severity="warn"
        :closable="false"
        >{{ t("Invalid selection.") }}</Message
      >
      <template v-else>
        <div class="flex justify-end">
          <BaseButton
            :label="t('Add')"
            icon="plus"
            type="success"
            :disabled="locked"
            @click="editOption()"
          />
        </div>
        <BaseTable
          :values="state.options"
          :total-items="state.options.length"
          :is-loading="loading"
          data-key="id"
          :text-for-empty="t('No data available')"
        >
          <Column
            field="displayText"
            :header="t('Name')"
            sortable
          />
          <Column
            field="value"
            :header="t('Value')"
            sortable
          />
          <Column
            v-if="tree"
            field="id"
            :header="t('ID')"
          />
          <Column
            field="optionOrder"
            :header="t('Order')"
            sortable
          />
          <Column :header="t('Detail')">
            <template #body="{ data }">
              <div class="flex gap-1">
                <BaseButton
                  :label="t('Edit')"
                  icon="pencil"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :disabled="locked"
                  @click="editOption(data)"
                />
                <BaseButton
                  :label="t('Delete')"
                  icon="delete"
                  type="danger-text"
                  only-icon
                  size="small"
                  :disabled="locked || Boolean(optionForm)"
                  @click="removeOption(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
        <form
          v-if="optionForm"
          class="flex max-w-3xl flex-col gap-4"
          data-testid="extra-field-option-form"
          @submit.prevent="saveOption"
        >
          <BaseInputText
            :id="`${handler}-option-name`"
            v-model="optionForm.displayText"
            name="displayText"
            :label="t('Name')"
            maxlength="255"
            required
            :disabled="locked"
          />
          <BaseSelect
            v-if="tree && !optionForm.id"
            :id="`${handler}-option-parent`"
            v-model="optionForm.value"
            name="value"
            :label="t('Parent option')"
            :options="parentOptions"
            :disabled="locked"
          />
          <BaseInputText
            v-else
            :id="`${handler}-option-value`"
            v-model="optionForm.value"
            name="value"
            :label="t('Value')"
            maxlength="255"
            required
            :disabled="locked || Boolean(optionForm.id)"
          />
          <BaseInputNumber
            :id="`${handler}-option-order`"
            v-model="optionForm.optionOrder"
            name="optionOrder"
            :label="t('Order')"
            :min="0"
            :max="2147483647"
            :disabled="locked"
          />
          <BaseSelect
            :id="`${handler}-option-priority`"
            v-model="optionForm.priority"
            name="priority"
            :label="t('Priority')"
            :options="priorityOptions"
            :disabled="locked"
          />
          <BaseTextArea
            :id="`${handler}-option-message`"
            v-model="optionForm.priorityMessage"
            name="priorityMessage"
            :maxlength="255"
            :label="t('Message type')"
            rows="3"
            :disabled="locked"
          />
          <RouterLink
            v-if="optionForm.id"
            :to="{
              name: routes.options,
              params: { id },
              query: { translate: '1', option_id: String(optionForm.id) },
            }"
            class="text-primary hover:underline"
            >{{ t("Translate this term") }}</RouterLink
          >
          <LayoutFormButtons>
            <BaseButton
              :label="t('Cancel')"
              icon="close"
              type="tertiary-alternative"
              :disabled="saving"
              @click="cancelOption"
            />
            <BaseButton
              :label="t('Save')"
              icon="save"
              type="success"
              is-submit
              :disabled="locked"
              :is-loading="saving"
            />
          </LayoutFormButtons>
        </form>
      </template>
    </template>
  </div>
</template>
