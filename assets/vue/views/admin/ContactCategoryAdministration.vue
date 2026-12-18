<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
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
const endpoint = "/admin/contact-category-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const listRoute = { name: "AdminContactCategories" }
const id = computed(() => Number(route.params.id || 0))
const listing = computed(() => props.mode === "list")
const readOnly = computed(() => props.mode === "show")
const title = computed(() =>
  listing.value ? "Contact form categories" : readOnly.value ? "View" : id.value ? "Edit category" : "Add a category",
)
const rows = ref([])
const form = ref(null)
const search = ref("")
const sortField = ref("title")
const sortOrder = ref(1)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const errors = ref({})
const success = ref("")
let generation = 0

const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return rows.value.filter((row) => [row.title, row.email].some((value) => value.toLocaleLowerCase().includes(term)))
})

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  errors.value = exception?.response?.data?.errors || {}
}

async function load() {
  const token = ++generation
  loading.value = true
  error.value = ""
  errors.value = {}
  success.value = ""
  form.value = null
  rows.value = []
  try {
    if (listing.value) {
      const data = await baseService.get(endpoint, context, config)
      if (token === generation) rows.value = data.items
    } else {
      const data = id.value
        ? await baseService.get(`${endpoint}/${id.value}`, context, config)
        : { title: "", email: "" }
      if (token === generation) form.value = data
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}

async function save() {
  if (saving.value || loading.value || readOnly.value || !form.value) return
  saving.value = true
  error.value = ""
  errors.value = {}
  const token = generation
  const editing = id.value > 0
  try {
    await baseService.post(
      `${endpoint}/${id.value}`,
      { title: form.value.title, email: form.value.email },
      {},
      { ...config, params: context },
    )
    if (token === generation) {
      await router.push(listRoute)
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
  requireConfirmation({
    message: t("Are you sure you want to delete this item?"),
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

watch(() => [props.mode, id.value], load, { immediate: true })
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <div
        v-if="listing && !error && !loading"
        data-testid="contact-category-add"
      >
        <BaseButton
          :label="t('Add a category')"
          icon="plus"
          type="success"
          :route="{ name: 'AdminContactCategoryAdd' }"
        />
      </div>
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
    <template v-if="listing && (!error || rows.length)">
      <div
        v-if="!loading"
        data-testid="contact-category-list"
      >
        <div class="mb-4 max-w-md [&>.field]:mb-0">
          <BaseInputText
            id="contact-category-search"
            v-model="search"
            name="q"
            :label="t('Search')"
            class="w-full"
          />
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
            field="title"
            :header="t('Name')"
            sortable
          />
          <Column
            field="email"
            :header="t('Email')"
            sortable
          />
          <Column :header="t('Actions')">
            <template #body="{ data }">
              <div
                class="flex gap-1"
                :data-testid="`contact-category-actions-${data.id}`"
              >
                <div data-testid="contact-category-edit">
                  <BaseButton
                    :label="t('Edit')"
                    icon="pencil"
                    type="secondary-text"
                    only-icon
                    size="small"
                    :route="{ name: 'AdminContactCategoryEdit', params: { id: data.id } }"
                  />
                </div>
                <BaseButton
                  :label="t('Delete')"
                  icon="delete"
                  type="danger-text"
                  only-icon
                  size="small"
                  :disabled="saving"
                  data-testid="contact-category-delete"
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
      data-testid="contact-category-form"
      @submit.prevent="save"
    >
      <BaseInputText
        id="contact-category-title"
        v-model="form.title"
        name="title"
        :label="t('Name')"
        :disabled="saving || readOnly"
        :is-invalid="!!errors.title?.length"
        :error-text="errors.title?.join(' ') || ''"
        :form-submitted="!!errors.title?.length"
        required
      />
      <BaseInputText
        id="contact-category-email"
        v-model="form.email"
        name="email"
        :label="t('Email')"
        maxlength="255"
        :disabled="saving || readOnly"
        :is-invalid="!!errors.email?.length"
        :error-text="errors.email?.join(' ') || ''"
        :form-submitted="!!errors.email?.length"
        required
      />
      <LayoutFormButtons>
        <BaseButton
          :label="t(readOnly ? 'Back' : 'Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="router.push(listRoute)"
        />
        <BaseButton
          v-if="readOnly"
          :label="t('Edit')"
          icon="pencil"
          type="secondary"
          :route="{ name: 'AdminContactCategoryEdit', params: { id } }"
        />
        <BaseButton
          v-else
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
