<script setup>
import { computed, ref, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseAutocomplete from "../../components/basecomponents/BaseAutocomplete.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputNumber from "../../components/basecomponents/BaseInputNumber.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseToolbar from "../../components/basecomponents/BaseToolbar.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const mode = computed(() => route.meta.gradebookMode)
const heading = computed(() => ({ list: t("Gradebooks"), add: t("Add"), edit: t("Edit"), detail: t("Course list") })[mode.value])
const keyword = ref("")
const result = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const notice = ref("")
const limit = computed(() => Math.min(100, Math.max(1, parseInt(route.query.limit, 10) || 20)))
const page = computed(() => Math.max(1, parseInt(route.query.page, 10) || 1))
const listQuery = computed(() => ({
  keyword: route.query.keyword || undefined,
  page: mode.value === "list" ? route.query.page : route.query.listPage,
  limit: mode.value === "list" ? route.query.limit : route.query.listLimit,
}))
const back = computed(() => ({ name: "AdminGradebooks", query: listQuery.value }))
let sequence = 0

function target(name, id) {
  const { keyword, page, limit } = listQuery.value
  return { name, params: id ? { id } : {}, query: { keyword, listPage: page, listLimit: limit } }
}

function paginate(event) {
  const size = Math.min(100, event.rows)
  router.push({ query: { ...route.query, page: Math.floor(event.first / size) + 1, limit: size } })
}

async function request(params, form) {
  const response = await fetch("/api/admin/gradebooks?" + new URLSearchParams(params), {
    method: form ? "POST" : "GET",
    headers: { Accept: "application/json", ...(form ? { "Content-Type": "application/json" } : {}) },
    credentials: "same-origin",
    cache: "no-store",
    body: form ? JSON.stringify({ form }) : undefined,
  })
  const payload = await response.json().catch(() => null)
  if (!response.ok || !payload?.result) {
    throw Object.assign(new Error("Gradebook request failed"), { status: response.status, detail: payload?.detail })
  }
  return payload.result
}

function message(exception) {
  if (exception.status === 403) return t("Access denied")
  if (exception.status === 404) return t("Not found")
  if (exception.status === 409) {
    return exception.detail === "Category exists" ? t("Category exists") : t("Check the gradebook and its dependencies.")
  }
  if ([400, 422].includes(exception.status)) return t("Invalid data")
  return t("An error occurred. Please try again.")
}

async function courses(term) {
  const current = sequence
  try {
    const data = await request({ mode: "courses", keyword: term.trim() })
    return current === sequence ? data.items : []
  } catch (exception) {
    if (current === sequence) error.value = message(exception)
    return []
  }
}

async function load() {
  const current = ++sequence
  loading.value = true
  error.value = ""
  result.value = null
  keyword.value = String(route.query.keyword ?? "")
  if (mode.value !== "list") notice.value = ""
  try {
    if (mode.value === "add") {
      await request({ mode: "list", limit: 1 })
      if (current === sequence) {
        result.value = { id: null, title: "", weight: "", course: "", depends: [], minimum: 0, required: 0 }
      }
      return
    }
    const params = { mode: mode.value, page: page.value, limit: limit.value }
    if (mode.value === "list") params.keyword = keyword.value
    else params.id = route.params.id
    const data = await request(params)
    if (current !== sequence) return
    if (mode.value === "edit") data.weight = String(data.weight)
    result.value = data
  } catch (exception) {
    if (current === sequence) error.value = message(exception)
  } finally {
    if (current === sequence) loading.value = false
  }
}

async function save() {
  if (saving.value) return
  const current = sequence
  const row = result.value
  const weight = String(row.weight).trim().replace(",", ".")
  if (!row.title.trim() || !row.course?.id || !weight || !Number.isFinite(Number(weight)) || Number(weight) < 0) {
    error.value = t("Invalid data")
    return
  }
  if (row.required > row.depends.length) {
    error.value = t("The required number exceeds the selected dependencies.")
    return
  }
  saving.value = true
  error.value = ""
  try {
    await request({}, {
      id: row.id,
      title: row.title,
      weight,
      courseId: row.course.id,
      depends: row.depends.map((course) => course.id),
      minimum: row.minimum ?? null,
      required: row.required ?? null,
    })
    if (current === sequence) {
      notice.value = row.id ? t("Update successful") : t("Added")
      await router.push(back.value)
    }
  } catch (exception) {
    if (current === sequence) error.value = message(exception)
  } finally {
    saving.value = false
  }
}

watch(() => route.fullPath, load, { immediate: true })
</script>

<template>
  <section class="flex flex-col gap-5">
    <SectionHeader
      :title="heading"
      icon="gradebook"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="mode === 'list' && result"
        :route="target('AdminGradebookAdd')"
        :label="t('Add')"
        icon="plus-box"
        type="success"
        only-icon
      />
      <BaseButton
        v-else-if="mode !== 'list'"
        :route="back"
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        :disabled="saving"
      />
    </SectionHeader>
    <BaseToolbar v-if="mode === 'list' && (result || keyword)">
      <template #start>
        <form
          class="gradebook-search flex flex-wrap items-center justify-start gap-2"
          @submit.prevent="router.push({ query: { keyword: keyword.trim() || undefined, limit } })"
        >
          <div class="min-w-0 w-full sm:w-80">
            <BaseInputText
              id="gradebook-keyword"
              v-model="keyword"
              name="keyword"
              :label="t('Name or course code')"
              maxlength="255"
            />
          </div>
          <BaseButton
            :label="t('Search')"
            icon="search"
            type="primary"
            is-submit
            only-icon
          />
          <BaseButton
            v-if="route.query.keyword"
            :label="t('Reset')"
            icon="refresh"
            type="tertiary-alternative"
            :route="{ name: 'AdminGradebooks' }"
            only-icon
          />
        </form>
      </template>
    </BaseToolbar>
    <p v-if="error" class="text-danger" role="alert">{{ error }}</p>
    <p v-if="notice" role="status">{{ notice }}</p>
    <p v-if="loading" role="status">{{ t("Loading") }}</p>
    <template v-if="result">
      <template v-if="mode === 'detail'">
        <h3>{{ result.title }} — {{ result.course.name }} {{ result.session }}</h3>
        <div>
          <p>{{ t("Minimum number of assessments to validate") }}: {{ result.minimum }}</p>
          <p>{{ t("Number of assessments to validate in dependencies") }}: {{ result.required }}</p>
          <p>{{ t("Mandatory courses") }}: {{ result.mandatory.map((item) => item.name).join(", ") || "—" }}</p>
        </div>
        <p v-if="!result.depends.length">{{ t("This gradebook has no dependency") }}</p>
      </template>
      <BaseTable
        v-if="mode === 'list' || (mode === 'detail' && result.depends.length)"
        :values="result.items"
        :total-items="result.total"
        :rows="limit"
        :first="(page - 1) * limit"
        :text-for-empty="t('No results found')"
        data-key="id"
        lazy
        scrollable
        @page="paginate"
      >
        <template v-if="mode === 'list'">
          <Column field="title" :header="t('Name')" />
          <Column field="course.name" :header="t('Course')" />
          <Column field="session" :header="t('Session')" />
          <Column field="weight" :header="t('Weight')" />
          <Column>
            <template #header>
              <span class="w-full text-right">{{ t("Detail") }}</span>
            </template>
            <template #body="{ data }">
              <div class="flex w-full items-center justify-end gap-2">
                <BaseButton
                  :route="target('AdminGradebookEdit', data.id)"
                  :label="t('Edit')"
                  icon="pencil"
                  type="secondary-text"
                  only-icon
                  size="small"
                />
                <BaseButton
                  :route="target('AdminGradebookDetail', data.id)"
                  :label="t('Course list')"
                  icon="eye-on"
                  type="primary-text"
                  only-icon
                  size="small"
                />
              </div>
            </template>
          </Column>
        </template>
        <template v-else>
          <Column field="name" :header="t('Users')" />
          <Column v-for="course in result.depends" :key="course.id" :header="course.name">
            <template #body="{ data }">{{ data.results[course.id] ? t("Yes") : "—" }}</template>
          </Column>
          <Column :header="t('Other courses passed')">
            <template #body="{ data }">{{ data.outsidePassed }} / {{ data.outsideTotal }}</template>
          </Column>
          <Column field="mandatoryPoints" :header="t('Mandatory courses') + ' / 20'" />
          <Column field="otherPoints" :header="t('Other courses') + ' / 80'" />
          <Column :header="t('Passed')">
            <template #body="{ data }">{{ data.passed ? t("Yes") : t("No") }}</template>
          </Column>
        </template>
      </BaseTable>
      <form v-if="mode === 'add' || mode === 'edit'" class="flex flex-col gap-5" @submit.prevent="save">
        <fieldset class="gradebook-fields grid min-w-0 grid-cols-1 gap-6 lg:grid-cols-2" :disabled="saving">
          <BaseInputText id="gradebook-title" v-model="result.title" name="title" :label="t('Name')" required />
          <BaseInputText id="gradebook-weight" v-model="result.weight" name="weight" :label="t('Weight')" inputmode="decimal" required />
          <div class="lg:col-span-2">
            <p v-if="result.id">{{ t("Course") }}: {{ result.course.name }} {{ result.session }}</p>
            <BaseAutocomplete v-else id="gradebook-course" v-model="result.course" :search="courses" :label="t('Course')" option-label="name" :disabled="saving" />
          </div>
          <BaseAutocomplete
            id="gradebook-depends"
            v-model="result.depends"
            class="lg:col-span-2"
            :label="t('Depends on assessments')"
            :search="courses"
            option-label="name"
            is-multiple
            :disabled="saving"
          />
          <BaseInputNumber id="gradebook-required" v-model="result.required" name="required" :label="t('Number of assessments to validate in dependencies')" :min="0" />
          <BaseInputNumber id="gradebook-minimum" v-model="result.minimum" name="minimum" :label="t('Minimum number of assessments to validate')" :min="0" />
        </fieldset>
        <LayoutFormButtons>
          <BaseButton :label="t('Save')" icon="save" type="success" is-submit :is-loading="saving" />
          <BaseButton
            :label="t('Cancel')"
            icon="close"
            type="tertiary-alternative"
            :route="back"
            :disabled="saving"
          />
        </LayoutFormButtons>
      </form>
    </template>
  </section>
</template>

<style scoped>
.gradebook-search :deep(.field),
.gradebook-fields :deep(.field) {
  margin-bottom: 0;
}

.gradebook-search :deep(input) {
  width: 100%;
}
</style>
