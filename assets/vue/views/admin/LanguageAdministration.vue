<script setup>
import { computed, ref, watch } from "vue"
import { onBeforeRouteLeave, onBeforeRouteUpdate, useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import baseService from "../../services/baseService"

const props = defineProps({ mode: { type: String, required: true } })
const { t } = useI18n()
const { requireConfirmation } = useConfirmation()
const route = useRoute()
const router = useRouter()
const endpoint = "/admin/language-data"
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const listRoute = { name: "AdminLanguages" }
const state = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
const skipped = ref([])
const search = ref("")
const listFirst = ref(0)
const selected = ref([])
const id = computed(() => Number(route.params.id || 0))
const language = computed(() => state.value?.items.find((item) => item.id === id.value))
const parent = computed(() => state.value?.items.find((item) => item.id === language.value?.parentId))
const title = computed(
  () =>
    ({
      list: "Chamilo Portal Languages",
      edit: "Edit",
      create: "Create sub-language",
      terms: "Add terms to the sub-language",
    })[props.mode],
)
const canManage = computed(() => Boolean(state.value?.canManage))
const canManageChildren = computed(() => canManage.value && state.value?.subLanguages)
const locked = computed(() => loading.value || saving.value)
const form = ref({ originalName: "", englishName: "", available: false, setDefault: false })
const canChooseDefault = computed(
  () =>
    props.mode === "edit" &&
    state.value?.canSetDefault &&
    language.value?.available &&
    language.value.iso !== state.value.default,
)
const parentName = (item) => state.value?.items.find((entry) => entry.id === item.parentId)?.originalName || ""
const initial = ref("")
const termQuery = ref("")
const submittedQuery = ref("")
const terms = ref([])
const totalTerms = ref(0)
const termLimit = ref(20)
const termVersion = ref(0)
const currentOffset = ref(0)
const term = ref(null)
const dirty = computed(() =>
  term.value
    ? term.value.translation !== term.value.previous
    : initial.value !== "" && JSON.stringify(form.value) !== initial.value,
)
const filtered = computed(() => {
  const q = search.value.trim().toLocaleLowerCase()
  return (state.value?.items || []).filter((item) =>
    [item.originalName, item.englishName, item.iso].some((text) => text.toLocaleLowerCase().includes(q)),
  )
})
const validForm = computed(
  () => form.value.originalName.trim() && (props.mode !== "create" || form.value.englishName.trim()),
)
const termQueryValid = computed(() => termQuery.value.trim().length >= 3)
watch(search, () => {
  selected.value = []
  listFirst.value = 0
})

function report(exception) {
  const data = exception?.response?.data
  error.value = t(data?.error || data?.detail || "An error occurred. Please try again.")
}
function clearFeedback() {
  error.value = ""
  success.value = ""
  skipped.value = []
}
async function load() {
  loading.value = true
  try {
    state.value = await baseService.get(endpoint, context, config)
    selected.value = []
    if (props.mode !== "list" && !language.value) {
      error.value = t("The language does not exist.")
      return
    }
    if (props.mode === "edit" && !canManage.value) {
      error.value = t("Not allowed")
      return
    }
    if (props.mode === "create" && (!canManageChildren.value || language.value.parentId)) {
      error.value = t("Not allowed")
      return
    }
    if (props.mode === "terms" && (!canManageChildren.value || !language.value.parentId)) {
      error.value = t("Not allowed")
      return
    }
    form.value = {
      originalName: props.mode === "edit" ? language.value.originalName : "",
      englishName: props.mode === "create" ? `${language.value.englishName}2` : "",
      available: false,
      setDefault: props.mode === "edit" && language.value?.iso === state.value.default,
    }
    initial.value = JSON.stringify(form.value)
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}
async function write(path, data, after) {
  if (locked.value) return
  saving.value = true
  clearFeedback()
  try {
    const result = await baseService.post(`${endpoint}${path}`, data, {}, { ...config, params: context })
    await after(result)
    success.value = t("Update successful")
  } catch (exception) {
    report(exception)
  } finally {
    saving.value = false
  }
}
function changeAvailability(items, available, all = false, individual = false) {
  if (!canManage.value || locked.value) return
  const ids = items.map(({ id }) => id)
  const force = individual && !all && !available && items.length === 1 && items[0].used && !items[0].protected
  const message = force
    ? "This language is used by users or courses. Move them to the platform default language and make it unavailable?"
    : all
      ? "Disable all languages except the platform default"
      : "Please confirm your choice"
  requireConfirmation({
    message: t(message),
    accept: () =>
      write("/availability", { ids, available, all, force }, async (result) => {
        await load()
        skipped.value = result.skipped || []
      }),
  })
}
function setDefault(item) {
  requireConfirmation({
    message: t("Are you sure you want to set this language as the portal's default?"),
    accept: () => write(`/${item.id}/default`, {}, load),
  })
}
function deleteChild(item) {
  requireConfirmation({
    message: `${t("Delete sub-language")}: ${item.originalName} (${item.englishName}, ${item.iso})?`,
    accept: () => write(`/${item.id}/delete`, {}, load),
  })
}
function saveForm() {
  if (!canManage.value || !validForm.value || locked.value) return
  const create = props.mode === "create"
  const setAsDefault = canChooseDefault.value && form.value.setDefault
  const nameChanged = create || form.value.originalName.trim() !== language.value.originalName
  const submit = async () => {
    if (locked.value) return
    saving.value = true
    clearFeedback()
    try {
      if (nameChanged) {
        const path = create ? `/${id.value}/children` : `/${id.value}/name`
        await baseService.post(
          `${endpoint}${path}`,
          {
            originalName: form.value.originalName,
            englishName: form.value.englishName,
            available: form.value.available,
          },
          {},
          { ...config, params: context },
        )
        if (!create) language.value.originalName = form.value.originalName.trim()
      }
      if (setAsDefault) {
        // Name changes and portal defaults have separate permission checks and endpoints.
        // If the second operation fails, keep the saved name and leave the form open for retry.
        initial.value = JSON.stringify({ ...form.value, setDefault: false })
        try {
          await baseService.post(`${endpoint}/${id.value}/default`, {}, {}, { ...config, params: context })
        } catch (exception) {
          report(exception)
          if (nameChanged) success.value = t("The language name was saved.")
          return
        }
      }
      initial.value = JSON.stringify(form.value)
      saving.value = false
      await router.push(listRoute)
    } catch (exception) {
      report(exception)
    } finally {
      saving.value = false
    }
  }
  if (setAsDefault) {
    requireConfirmation({
      message: t("Are you sure you want to set this language as the portal's default?"),
      accept: submit,
    })
  } else {
    submit()
  }
}
async function fetchTerms(offset = 0, limit = termLimit.value) {
  if (!submittedQuery.value || locked.value || !canManageChildren.value) return
  loading.value = true
  clearFeedback()
  try {
    const data = await baseService.get(
      `${endpoint}/${id.value}/terms`,
      { ...context, q: submittedQuery.value, offset, limit },
      config,
    )
    terms.value = data.items
    totalTerms.value = data.total
    currentOffset.value = offset
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
}
function searchTerms() {
  if (!termQueryValid.value || locked.value) return
  submittedQuery.value = termQuery.value.trim()
  currentOffset.value = 0
  termVersion.value++
  fetchTerms(0, termLimit.value)
}
function pageTerms(event) {
  fetchTerms(event.first, event.rows)
}
function editTerm(item) {
  term.value = { ...item, previous: item.translation }
}
function saveTerm() {
  if (!term.value || locked.value) return
  const data = { key: term.value.key, translation: term.value.translation, previous: term.value.previous }
  write(`/${id.value}/terms`, data, async () => {
    const item = terms.value.find((row) => row.key === data.key)
    if (item) item.translation = data.translation
    term.value = null
  })
}
function cancelTerm() {
  if (!dirty.value) term.value = null
  else
    requireConfirmation({
      message: t("Please confirm your choice"),
      accept: () => {
        term.value = null
      },
    })
}
function confirmNavigation() {
  if (locked.value) return false
  if (!dirty.value) return true
  return new Promise((resolve) =>
    requireConfirmation({
      message: t("Please confirm your choice"),
      accept: () => resolve(true),
      reject: () => resolve(false),
    }),
  )
}
onBeforeRouteLeave(confirmNavigation)
onBeforeRouteUpdate(confirmNavigation)
watch(
  [() => props.mode, id],
  () => {
    clearFeedback()
    state.value = null
    term.value = null
    initial.value = ""
    terms.value = []
    totalTerms.value = 0
    currentOffset.value = 0
    submittedQuery.value = ""
    termQuery.value = typeof route.query.txt_search_word === "string" ? route.query.txt_search_word : ""
    load().then(() => {
      if (props.mode === "terms" && termQueryValid.value) searchTerms()
    })
  },
  { immediate: true },
)
</script>

<template>
  <div class="flex flex-col gap-4">
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="mode !== 'list'"
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
        :disabled="saving"
        @click="router.push(listRoute)"
      />
    </SectionHeader>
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
    <Message
      v-if="skipped.length"
      severity="warn"
      :closable="false"
    >
      {{ t("Languages in use or configured as a portal default were not disabled.") }}
      <ul class="list-disc ps-5">
        <li
          v-for="item in skipped"
          :key="item.id"
        >
          {{ item.originalName }} ({{ item.iso }})
        </li>
      </ul>
    </Message>
    <p
      v-if="loading && !state"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <template v-if="state && mode === 'list'">
      <p class="text-sm text-gray-600">
        {{
          t(
            "This tool manages the language selection menu on the login page. As a platform administrator you can decide which languages should be available for your users.",
          )
        }}
      </p>
      <Message
        v-if="!canManage"
        severity="warn"
        :closable="false"
      >
        {{ t("Language definitions are shared by all portals and can only be changed by a global administrator.") }}
      </Message>
      <div class="flex flex-wrap items-center justify-between gap-3">
        <div class="w-full sm:max-w-xs [&>.field]:mb-0">
          <BaseInputText
            id="language-search"
            v-model="search"
            name="q"
            :label="t('Search')"
            class="w-full"
            :disabled="saving"
          />
        </div>
        <BaseButton
          v-if="canManage"
          :label="t('Disable all languages except the platform default')"
          icon="eye-off"
          type="danger-text"
          size="small"
          :disabled="locked"
          @click="changeAvailability([], false, true)"
        />
      </div>
      <div
        class="overflow-x-auto"
        :inert="saving"
      >
        <BaseTable
          v-model:selectedItems="selected"
          :first="listFirst"
          @page="listFirst = $event.first"
          :values="filtered"
          :total-items="filtered.length"
          :is-loading="loading"
          :text-for-empty="t('No data available')"
          data-key="id"
        >
          <Column
            v-if="canManage"
            selection-mode="multiple"
            header-style="width: 3rem"
          />
          <Column
            field="originalName"
            :header="t('Original name')"
            sortable
          >
            <template #body="{ data }">
              <div>{{ data.originalName }}</div>
              <div
                v-if="data.parentId"
                class="text-xs text-gray-600"
              >
                {{ t("Parent language: %s").replace("%s", parentName(data)) }}
              </div>
            </template>
          </Column>
          <Column
            field="englishName"
            :header="t('English name')"
            sortable
          />
          <Column
            field="iso"
            :header="t('ISO code')"
            sortable
          />
          <Column
            :header="t('Visibility')"
            field="available"
            sortable
          >
            <template #body="{ data }">
              <span class="inline-flex items-center gap-2 whitespace-nowrap">
                <BaseIcon
                  :icon="data.available ? 'eye-on' : 'eye-off'"
                  :class="data.available ? 'text-success' : 'text-gray-50'"
                  size="small"
                />
                {{ t(data.available ? "Visible" : "Invisible") }}
              </span>
            </template>
          </Column>
          <Column header-style="width: 15rem">
            <template #header
              ><div class="w-full text-end">{{ t("Properties") }}</div></template
            >
            <template #body="{ data }">
              <div class="flex items-center justify-end gap-1 whitespace-nowrap">
                <BaseButton
                  v-if="canManage"
                  :label="t(data.available ? 'Make unavailable' : 'Make available')"
                  :icon="data.available ? 'toggle-switch' : 'toggle-switch-off'"
                  :type="data.available ? 'danger-text' : 'success-text'"
                  :aria-pressed="data.available"
                  only-icon
                  size="small"
                  :disabled="locked || (data.available && data.protected)"
                  @click="changeAvailability([data], !data.available, false, true)"
                />
                <BaseButton
                  v-if="canManage"
                  :label="t('Edit')"
                  icon="pencil"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :disabled="locked"
                  @click="router.push({ name: 'AdminLanguageEdit', params: { id: data.id } })"
                />
                <span
                  v-if="data.iso === state.default"
                  class="inline-flex h-8 w-8 items-center justify-center"
                  :title="t('Current portal\'s language')"
                >
                  <BaseIcon
                    icon="star"
                    class="text-success"
                    :aria-label="t('Current portal\'s language')"
                    role="img"
                  />
                </span>
                <BaseButton
                  v-else-if="state.canSetDefault"
                  :label="t('Set language as default')"
                  icon="certificate-not-selected"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :disabled="locked || !data.available"
                  @click="setDefault(data)"
                />
                <BaseButton
                  v-if="canManageChildren && !data.parentId"
                  :label="t('Create sub-language')"
                  icon="plus"
                  type="success-text"
                  only-icon
                  size="small"
                  :disabled="locked"
                  @click="router.push({ name: 'AdminSubLanguageCreate', params: { id: data.id } })"
                />
                <BaseButton
                  v-if="canManageChildren && data.parentId"
                  :label="t('Add terms to the sub-language')"
                  icon="text-box-plus"
                  type="primary-text"
                  only-icon
                  size="small"
                  :disabled="locked"
                  @click="router.push({ name: 'AdminSubLanguageTerms', params: { id: data.id } })"
                />
                <BaseButton
                  v-if="canManageChildren && data.parentId"
                  :label="t('Delete sub-language')"
                  icon="delete"
                  type="danger-text"
                  only-icon
                  size="small"
                  :disabled="locked || data.protected || data.used"
                  @click="deleteChild(data)"
                />
              </div>
            </template>
          </Column>
        </BaseTable>
      </div>
      <div
        v-if="canManage && selected.length"
        class="flex flex-wrap items-center gap-3"
      >
        <span class="text-sm text-gray-600">{{ selected.length }} {{ t("selected") }}</span>
        <BaseButton
          :label="t('Make available')"
          icon="toggle-switch"
          type="success"
          size="small"
          :disabled="locked"
          @click="changeAvailability(selected, true)"
        />
        <BaseButton
          :label="t('Make unavailable')"
          icon="toggle-switch-off"
          type="danger"
          size="small"
          :disabled="locked"
          @click="changeAvailability(selected, false)"
        />
      </div>
    </template>
    <form
      v-else-if="
        language && (mode === 'edit' ? canManage : mode === 'create' && canManageChildren && !language.parentId)
      "
      class="flex max-w-2xl flex-col gap-4"
      @submit.prevent="saveForm"
    >
      <p class="font-semibold">{{ language.originalName }} ({{ language.iso }})</p>
      <BaseInputText
        id="language-original-name"
        v-model="form.originalName"
        name="original_name"
        :label="t('Original name')"
        maxlength="255"
        :disabled="locked"
        required
      />
      <template v-if="mode === 'create'">
        <BaseInputText
          id="language-english-name"
          v-model="form.englishName"
          name="english_name"
          :label="t('English name')"
          maxlength="255"
          :disabled="locked"
          required
        />
        <BaseInputText
          id="language-iso"
          :model-value="language.iso"
          name="isocode"
          :label="t('ISO code')"
          :help-text="t('The sub-language code is generated automatically.')"
          disabled
        />
        <BaseCheckbox
          id="language-visible"
          v-model="form.available"
          name="available"
          :label="t('Visibility')"
          :disabled="locked"
        />
      </template>
      <template v-else>
        <BaseInputText
          id="language-english-name"
          :model-value="language.englishName"
          name="english_name"
          :label="t('English name')"
          disabled
        />
        <BaseInputText
          id="language-iso"
          :model-value="language.iso"
          name="isocode"
          :label="t('ISO code')"
          disabled
        />
        <BaseCheckbox
          id="language-platform-default"
          v-model="form.setDefault"
          name="platformlanguage"
          :label="t('Set language as default')"
          :disabled="locked || !canChooseDefault"
        />
      </template>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :disabled="saving"
          @click="router.push(listRoute)"
        />
        <BaseButton
          :label="t(mode === 'create' ? 'Create sub-language' : 'Save')"
          :icon="mode === 'create' ? 'plus' : 'save'"
          type="success"
          is-submit
          :disabled="locked || !validForm"
          :is-loading="saving"
        />
      </LayoutFormButtons>
    </form>
    <template v-else-if="mode === 'terms' && language && parent && canManageChildren">
      <div>
        <h3 class="font-semibold">{{ language.originalName }} ({{ language.iso }})</h3>
        <p class="text-sm text-gray-600">
          {{ t("Parent language: %s").replace("%s", `${parent.originalName} (${parent.iso})`) }}
        </p>
      </div>
      <p class="text-sm text-gray-600">
        {{
          t(
            "A term saved here shows at once in the interface that has already been migrated. The pages that have not been migrated yet read a compiled catalogue, so they keep the old text until you clear the cache with php bin/console cache:clear. Do that once when you finish editing, not after each term.",
          )
        }}
      </p>
      <template v-if="term">
        <form
          class="flex flex-col gap-4"
          @submit.prevent="saveTerm"
        >
          <div class="whitespace-pre-wrap break-words">
            <strong>{{ t("Language variable") }}</strong>
            <p>{{ term.key }}</p>
          </div>
          <div class="whitespace-pre-wrap break-words">
            <strong>{{ t("English name") }}</strong>
            <p>{{ term.english }}</p>
          </div>
          <div class="whitespace-pre-wrap break-words">
            <strong>{{ t("Original name") }}</strong>
            <p>{{ term.parent }}</p>
          </div>
          <BaseTextArea
            id="language-translation"
            v-model="term.translation"
            name="translation"
            label="Translation"
            rows="6"
            :disabled="locked"
          />
          <p class="text-sm text-gray-600">{{ t("Leave the translation empty to restore the parent language.") }}</p>
          <LayoutFormButtons>
            <BaseButton
              :label="t('Cancel')"
              icon="close"
              type="tertiary-alternative"
              :disabled="saving"
              @click="cancelTerm"
            />
            <BaseButton
              :label="t('Save')"
              icon="save"
              type="success"
              is-submit
              :disabled="locked || !dirty"
              :is-loading="saving"
            />
          </LayoutFormButtons>
        </form>
      </template>
      <template v-else>
        <form
          class="flex flex-wrap items-center gap-3"
          @submit.prevent="searchTerms"
        >
          <div class="w-full sm:max-w-md [&>.field]:mb-0">
            <BaseInputText
              id="language-term-search"
              v-model="termQuery"
              name="q"
              :label="t('Search')"
              maxlength="500"
              class="w-full"
              :disabled="locked"
            />
          </div>
          <BaseButton
            :label="t('Search')"
            icon="search"
            is-submit
            :disabled="locked || !termQueryValid"
          />
        </form>
        <div
          v-if="submittedQuery"
          class="overflow-x-auto"
        >
          <BaseTable
            :key="termVersion"
            v-model:rows="termLimit"
            :first="currentOffset"
            :values="terms"
            :total-items="totalTerms"
            :is-loading="loading"
            :text-for-empty="t('No data available')"
            data-key="key"
            lazy
            @page="pageTerms"
          >
            <Column :header="t('Language variable')"
              ><template #body="{ data }"
                ><p class="whitespace-pre-wrap break-words">{{ data.key }}</p></template
              ></Column
            >
            <Column :header="t('English name')"
              ><template #body="{ data }"
                ><p class="whitespace-pre-wrap break-words">{{ data.english }}</p></template
              ></Column
            >
            <Column :header="t('Original name')"
              ><template #body="{ data }"
                ><p class="whitespace-pre-wrap break-words">{{ data.parent }}</p></template
              ></Column
            >
            <Column :header="t('Translation')"
              ><template #body="{ data }"
                ><p class="whitespace-pre-wrap break-words">{{ data.translation }}</p></template
              ></Column
            >
            <Column header-style="width: 5rem">
              <template #header
                ><div class="w-full text-end">{{ t("Action") }}</div></template
              >
              <template #body="{ data }"
                ><div class="flex justify-end">
                  <BaseButton
                    :label="t('Edit')"
                    icon="pencil"
                    type="secondary-text"
                    only-icon
                    size="small"
                    :disabled="locked"
                    @click="editTerm(data)"
                  /></div
              ></template>
            </Column>
          </BaseTable>
        </div>
      </template>
    </template>
  </div>
</template>
