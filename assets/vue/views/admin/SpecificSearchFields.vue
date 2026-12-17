<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const endpoint = "/admin/specific-search-field-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const listRoute = { name: "AdminSpecificSearchFields" }
const listing = computed(() => props.mode === "list")
const id = computed(() => Number(route.params.id || 0))
const title = computed(() =>
  listing.value ? "Specific search fields" : id.value ? "Edit specific search field" : "Add a specific search field",
)
const rows = ref([])
const form = ref(null)
const search = ref("")
const sortField = ref("title")
const sortOrder = ref(1)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
const originalTitle = ref("")
let generation = 0
const filtered = computed(() => {
  const q = search.value.trim().toLocaleLowerCase()
  return rows.value.filter((row) => [row.title, row.code].some((value) => value.toLocaleLowerCase().includes(q)))
})

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}

async function load() {
  const token = ++generation
  loading.value = true
  error.value = ""
  success.value = ""
  form.value = null
  originalTitle.value = ""
  try {
    if (listing.value) {
      rows.value = []
      sortField.value = route.query.sort === "code" ? "code" : "title"
      sortOrder.value = route.query.direction === "desc" ? -1 : 1
      const data = await baseService.get(endpoint, context, config)
      if (token === generation) rows.value = data.items
    } else {
      const data = id.value
        ? await baseService.get(`${endpoint}/${id.value}`, context, config)
        : { title: "", code: "" }
      if (token === generation) {
        form.value = data
        originalTitle.value = data.title
      }
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}

async function save() {
  if (saving.value || loading.value || !form.value) return
  const name = form.value.title.trim()
  if (!name) {
    error.value = t("Required field")
    return
  }
  if ([...name].length > 20 || !/^[\p{L}\p{N}._-]+$/u.test(name)) {
    error.value = t("Only letters and numbers allowed")
    return
  }
  saving.value = true
  error.value = ""
  const editing = id.value > 0
  const token = generation
  try {
    await baseService.post(`${endpoint}/${id.value}`, { title: name }, {}, { ...config, params: context })
    if (token === generation) {
      originalTitle.value = name
      await router.push(listRoute)
      success.value = t(editing ? "Update successful" : "Field successfully added")
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

function goBack() {
  const back = () => router.push(listRoute)
  if (form.value && form.value.title !== originalTitle.value) {
    requireConfirmation({ message: t("Discard unsaved selections?"), accept: back })
  } else {
    back()
  }
}

function remove(row) {
  if (saving.value || loading.value) return
  requireConfirmation({
    message: t("Please confirm your choice"),
    accept: async () => {
      if (saving.value) return
      const token = generation
      saving.value = true
      error.value = ""
      success.value = ""
      try {
        await baseService.post(`${endpoint}/${row.id}/delete`, {}, {}, { ...config, params: context })
        if (token === generation) {
          rows.value = rows.value.filter((item) => item.id !== row.id)
          success.value = t("Field removed")
        }
      } catch (exception) {
        if (token === generation) report(exception)
      } finally {
        saving.value = false
      }
    },
  })
}

watch(() => [props.mode, id.value], load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="listing"
        :label="t('Configuration settings')"
        icon="settings"
        type="secondary-text"
        to-url="/admin/settings/search"
      />
      <BaseButton
        v-else
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="goBack"
      />
    </SectionHeader>
    <Message
      v-if="listing"
      severity="info"
      :closable="false"
    >
      {{
        t(
          "Here you can define the fields you want to use for indexing content. When you are indexing one element you should add one or many terms on each field comma-separated.",
        )
      }}
    </Message>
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
    <template v-if="listing">
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="max-w-md">
          <BaseInputText
            id="specific-search-field-filter"
            v-model="search"
            name="q"
            :label="t('Search')"
          />
        </div>
        <div data-testid="specific-search-field-add">
          <BaseButton
            :label="t('Add a specific search field')"
            icon="plus"
            type="success"
            :route="{ name: 'AdminSpecificSearchFieldAdd' }"
          />
        </div>
      </div>
      <BaseTable
        v-model:sort-field="sortField"
        v-model:sort-order="sortOrder"
        :values="filtered"
        :total-items="filtered.length"
        :is-loading="loading"
        :text-for-empty="t('No results available')"
        data-key="id"
      >
        <Column
          field="code"
          :header="t('Field code')"
          sortable
        />
        <Column
          field="title"
          :header="t('Name')"
          sortable
        />
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <div
              class="flex gap-1"
              :data-testid="`specific-search-field-actions-${data.id}`"
            >
              <BaseButton
                :label="t('Edit')"
                icon="pencil"
                type="secondary-text"
                only-icon
                size="small"
                :route="{ name: 'AdminSpecificSearchFieldEdit', params: { id: data.id } }"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                :disabled="saving || loading"
                data-testid="specific-search-field-delete"
                @click="remove(data)"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </template>
    <form
      v-else-if="form"
      class="flex max-w-2xl flex-col gap-5 rounded-lg border border-gray-20 p-6"
      data-testid="specific-search-field-form"
      @submit.prevent="save"
    >
      <BaseInputText
        v-if="id"
        id="specific-search-field-code"
        :model-value="form.code"
        :label="t('Field code')"
        disabled
      />
      <BaseInputText
        id="specific-search-field-name"
        v-model="form.title"
        name="title"
        :label="t('Field name')"
        maxlength="20"
        required
        :disabled="saving"
      />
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
          :disabled="saving"
          :is-loading="saving"
        />
      </LayoutFormButtons>
    </form>
    <p
      v-else-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <BaseButton
      v-if="error && !loading && !form"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
  </div>
</template>
