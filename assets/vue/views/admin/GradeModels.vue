<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const endpoint = "/admin/grade-models-data"
const config = { skipCourseContext: true }
const rows = ref([])
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const form = ref(null)
const maxComponents = ref(40)
const limit = ref(40)
const ready = ref(false)
const total = computed(() => form.value?.components.reduce((sum, row) => sum + Number(row.percentage), 0) ?? 0)
const blank = () => ({ id: null, title: "", acronym: "", percentage: "" })

function report(exception) {
  const message = exception?.response?.data?.error
  error.value = t(typeof message === "string" ? message : "An error occurred. Please try again.")
}

async function load() {
  loading.value = true
  ready.value = false
  error.value = ""
  try {
    const data = await baseService.get(endpoint, {}, config)
    rows.value = data.items
    maxComponents.value = data.maxComponents
    ready.value = true
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}

function edit(row = null) {
  error.value = ""
  limit.value = Math.max(maxComponents.value, row?.components.length ?? 0)
  form.value = row
    ? { id: row.id, title: row.title, description: row.description, components: row.components.map((c) => ({ ...c })) }
    : { id: null, title: "", description: "", components: [blank()] }
  if (!form.value.components.length) form.value.components.push(blank())
}

async function save() {
  if (saving.value || !form.value) return
  error.value = ""
  if (Math.abs(total.value - 100) > 0.00000001) {
    error.value = t("The sum of all values must be 100")
    return
  }
  saving.value = true
  try {
    const { id, ...payload } = form.value
    if (id) await baseService.put(`${endpoint}/${id}`, payload, config)
    else await baseService.post(endpoint, payload, {}, config)
    form.value = null
    await load()
  } catch (exception) {
    report(exception)
  } finally {
    saving.value = false
  }
}

function confirmDelete(row) {
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: async () => {
      if (saving.value) return
      saving.value = true
      error.value = ""
      try {
        await baseService.delete(`${endpoint}/${row.id}`, config)
        await load()
      } catch (exception) {
        report(exception)
      } finally {
        saving.value = false
      }
    },
  })
}

onMounted(load)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader :title="t('Grading model')">
      <BaseButton v-if="ready && !form" :label="t('Add')" icon="add" type="success" :disabled="saving" @click="edit()" />
      <BaseButton v-if="form" :label="t('Back')" icon="back" :disabled="saving" @click="form = null; error = ''" />
    </SectionHeader>
    <p v-if="error" role="alert" class="text-danger">{{ error }}</p>
    <BaseTable v-if="!form" :values="rows" :total-items="rows.length" :is-loading="loading" data-key="id">
      <Column field="title" :header="t('Title')" sortable />
      <Column :header="t('Description')">
        <template #body="{ data }"><div v-html="data.description" /></template>
      </Column>
      <Column :header="t('Detail')">
        <template #body="{ data }">
          <div class="flex gap-2">
            <BaseButton :label="t('Edit')" icon="pencil" type="secondary-text" only-icon size="small" :disabled="saving" @click="edit(data)" />
            <BaseButton :label="t('Delete')" icon="delete" type="danger-text" only-icon size="small" :disabled="saving || data.inUse" @click="confirmDelete(data)" />
          </div>
        </template>
      </Column>
    </BaseTable>
    <form v-else class="flex flex-col gap-4" @submit.prevent="save">
      <fieldset :disabled="saving" class="flex flex-col gap-6">
        <div class="grid grid-cols-1 items-start gap-4 lg:grid-cols-2">
          <BaseInputText
            id="grade-model-title"
            v-model="form.title"
            name="title"
            :label="t('Name')"
            required
          />
          <div class="lg:col-span-2">
            <BaseTinyEditor
              v-model="form.description"
              editor-id="grade-model-description"
              :title="t('Description')"
              :full-page="false"
              :editor-config="{ height: 200 }"
              compact-toolbar
            />
          </div>
        </div>
        <div class="flex flex-col gap-4">
          <div
            v-for="(row, index) in form.components"
            :key="index"
            class="grid grid-cols-1 items-start gap-3 sm:grid-cols-2 lg:grid-cols-[minmax(0,1fr)_minmax(0,1fr)_minmax(0,2fr)_auto]"
          >
            <BaseInputText
              :id="`component-percentage-${index}`"
              v-model="row.percentage"
              :name="`percentage-${index}`"
              :label="t('Percentage')"
              inputmode="decimal"
              required
            />
            <BaseInputText
              :id="`component-acronym-${index}`"
              v-model="row.acronym"
              :name="`acronym-${index}`"
              :label="t('Acronym')"
              required
            />
            <BaseInputText
              :id="`component-title-${index}`"
              v-model="row.title"
              :name="`title-${index}`"
              :label="t('Title')"
              required
            />
            <div class="flex justify-end">
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                :disabled="form.components.length === 1"
                @click="form.components.splice(index, 1)"
              />
            </div>
          </div>
          <div class="flex flex-wrap items-center justify-between gap-4">
            <BaseButton
              :label="t('Add')"
              icon="add"
              type="success"
              :disabled="form.components.length >= limit"
              @click="form.components.push(blank())"
            />
            <p :class="Math.abs(total - 100) <= 0.00000001 ? 'text-success' : 'text-danger'">
              {{ t('Total') }}: {{ total }}% / 100%
            </p>
          </div>
        </div>
      </fieldset>
      <LayoutFormButtons>
        <BaseButton :label="t('Save')" icon="save" type="success" is-submit :is-loading="saving" />
      </LayoutFormButtons>
    </form>
  </div>
</template>
