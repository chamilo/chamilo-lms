<script setup>
import { computed, onBeforeUnmount, ref, shallowRef, watch } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import Message from "primevue/message"
import Uppy from "@uppy/core"
import { Dashboard } from "@uppy/vue"
import ImageEditor from "@uppy/image-editor"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import BaseTextArea from "../../components/basecomponents/BaseTextArea.vue"
import BaseTinyEditor from "../../components/basecomponents/BaseTinyEditor.vue"
import LayoutFormButtons from "../../components/layout/LayoutFormButtons.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import { useUppyLocale } from "../../composables/uppyLocale"
import baseService from "../../services/baseService"
import "@uppy/core/dist/style.css"
import "@uppy/dashboard/dist/style.css"
import "@uppy/image-editor/dist/style.css"

const props = defineProps({ kind: { type: String, required: true }, mode: { type: String, required: true } })
const { t } = useI18n()
const mailExampleVariables = {
  username: "{{ user.getUsername() }}",
  email: "{{ user.getEmail() }}",
}

const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const { uppyLocale } = useUppyLocale()
const system = computed(() => props.kind === "system")
const listing = computed(() => props.mode === "list")
const id = computed(() => Number(route.params.id || 0))
const endpoint = computed(() => `/admin/template-administration-data/${props.kind}`)
const routePrefix = computed(() => (system.value ? "AdminSystemTemplates" : "AdminMailTemplates"))
const listRoute = computed(() => ({ name: routePrefix.value }))
const title = computed(() =>
  listing.value
    ? system.value
      ? "System templates"
      : "Mail templates"
    : id.value
      ? "Template edition"
      : "Add a template",
)
const context = { cid: 0, sid: 0, gid: 0 }
const config = { skipCourseContext: true }
const rows = ref([])
const form = ref(null)
const loading = ref(false)
const saving = ref(false)
const error = ref("")
const success = ref("")
const search = ref("")
const deletePicture = ref(false)
const selectedFile = ref(false)
let generation = 0
const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return rows.value.filter((row) =>
    [row.title, row.type || ""].some((value) => value.toLocaleLowerCase().includes(term)),
  )
})
const uppy = shallowRef(
  new Uppy({
    autoProceed: false,
    locale: uppyLocale.value,
    restrictions: {
      maxNumberOfFiles: 1,
      maxFileSize: 10 * 1024 * 1024,
      allowedFileTypes: ["image/jpeg", "image/png", "image/gif", "image/webp"],
    },
  }).use(ImageEditor, {
    cropperOptions: { aspectRatio: 1, viewMode: 1, background: false, autoCropArea: 1, responsive: true },
  }),
)
uppy.value.on("file-added", () => {
  selectedFile.value = true
})
uppy.value.on("file-removed", () => {
  selectedFile.value = uppy.value.getFiles().length > 0
})
onBeforeUnmount(() => {
  generation++
  if (typeof uppy.value.close === "function") uppy.value.close({ reason: "unmount" })
  else uppy.value.destroy?.()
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
  rows.value = []
  search.value = ""
  deletePicture.value = false
  uppy.value.getFiles().forEach((file) => uppy.value.removeFile(file.id))
  try {
    const data = await baseService.get(
      listing.value ? endpoint.value : `${endpoint.value}/${id.value}`,
      context,
      config,
    )
    if (token !== generation) return
    if (listing.value) rows.value = data.items
    else form.value = data
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    if (token === generation) loading.value = false
  }
}

async function save() {
  if (saving.value || !form.value) return
  if (!form.value.title.trim() || (system.value && !form.value.content.trim())) {
    error.value = t("Required field")
    return
  }
  const file = uppy.value.getFiles()[0]
  if (system.value && !form.value.imageUrl && !file) {
    error.value = t("Required field")
    return
  }
  saving.value = true
  error.value = ""
  const token = generation
  const message = system.value
    ? id.value
      ? "Template edited"
      : "Template added"
    : id.value
      ? "Item updated"
      : "Item added"
  try {
    let payload = { title: form.value.title, type: form.value.type, content: form.value.content }
    if (system.value) {
      payload = new FormData()
      for (const key of ["title", "comment", "content"]) payload.set(key, form.value[key])
      payload.set("deletePicture", deletePicture.value ? "1" : "0")
      if (file) payload.set("template_image", file.data, file.name)
    }
    await baseService.post(`${endpoint.value}/${id.value}`, payload, {}, { ...config, params: context })
    if (token === generation) {
      await router.push(listRoute.value)
      success.value = t(message)
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

function remove(row) {
  requireConfirmation({ message: t("Please confirm your choice"), accept: () => runAction(row, "delete") })
}

async function runAction(row, action) {
  if (saving.value || loading.value) return
  const token = generation
  saving.value = true
  error.value = ""
  success.value = ""
  try {
    await baseService.post(`${endpoint.value}/${row.id}/${action}`, {}, {}, { ...config, params: context })
    if (token !== generation) return
    if (action === "delete") {
      rows.value = rows.value.filter((item) => item.id !== row.id)
      success.value = t(system.value ? "Template deleted" : "Deleted")
    } else {
      for (const item of rows.value) if (item.type === row.type) item.defaultTemplate = item.id === row.id
      success.value = t("Updated")
    }
  } catch (exception) {
    if (token === generation) report(exception)
  } finally {
    saving.value = false
  }
}

watch(() => [props.kind, props.mode, id.value], load, { immediate: true })
</script>

<template>
  <div
    class="flex flex-col gap-4"
    :data-testid="`${kind}-template-administration`"
  >
    <SectionHeader
      :title="t(title)"
      :show-student-view-button="false"
    >
      <BaseButton
        v-if="listing"
        :label="t('Add a template')"
        icon="plus"
        type="success"
        :route="{ name: `${routePrefix}Add` }"
        data-testid="template-add"
      />
      <BaseButton
        v-else
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        :route="listRoute"
        :disabled="saving"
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
      data-testid="template-success"
      >{{ success }}</Message
    >
    <template v-if="listing">
      <div class="max-w-md">
        <BaseInputText
          id="template-search"
          v-model="search"
          name="q"
          :label="t('Search')"
        />
      </div>
      <BaseTable
        :values="filtered"
        :total-items="filtered.length"
        :is-loading="loading"
        data-key="id"
        :text-for-empty="t('No data available')"
      >
        <Column
          v-if="system"
          :header="t('Image')"
        >
          <template #body="{ data }">
            <img
              :src="data.imageUrl || '/img/template_thumb/noimage.gif'"
              :alt="t('Template preview')"
              class="h-16 w-24 object-contain"
            />
          </template>
        </Column>
        <Column
          field="title"
          :header="t('Title')"
          sortable
        />
        <Column
          v-if="!system"
          field="type"
          :header="t('Type')"
          sortable
        />
        <Column
          v-if="!system"
          :header="t('Default')"
        >
          <template #body="{ data }">
            <BaseButton
              :label="t('Default')"
              :icon="data.defaultTemplate ? 'certificate-selected' : 'certificate-not-selected'"
              :type="data.defaultTemplate ? 'success-text' : 'secondary-text'"
              only-icon
              size="small"
              :aria-pressed="data.defaultTemplate"
              :disabled="saving || data.defaultTemplate"
              data-testid="template-default"
              @click="runAction(data, 'default')"
            />
          </template>
        </Column>
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <div
              v-if="data.manageable"
              class="flex gap-1"
            >
              <BaseButton
                :label="t('Edit')"
                icon="pencil"
                type="secondary-text"
                only-icon
                size="small"
                :route="{ name: `${routePrefix}Edit`, params: { id: data.id } }"
                data-testid="template-edit"
                :disabled="saving"
              />
              <BaseButton
                :label="t('Delete')"
                icon="delete"
                type="danger-text"
                only-icon
                size="small"
                data-testid="template-delete"
                :disabled="saving"
                @click="remove(data)"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </template>
    <form
      v-else-if="form"
      class="flex flex-col gap-5 rounded-lg border border-gray-25 p-6"
      data-testid="template-form"
      @submit.prevent="save"
    >
      <BaseInputText
        id="title"
        v-model="form.title"
        name="title"
        :label="t('Title')"
        required
        :disabled="saving"
      />
      <template v-if="system">
        <BaseInputText
          id="comment"
          v-model="form.comment"
          name="comment"
          :label="t('Description')"
          :disabled="saving"
        />
        <BaseTinyEditor
          v-model="form.content"
          editor-id="template_text"
          :title="t('Text')"
          show-required-marker
          :editor-config="{ height: 400 }"
        />
        <div class="flex flex-col gap-3">
          <img
            v-if="form.imageUrl && !deletePicture"
            :src="form.imageUrl"
            :alt="t('Template preview')"
            class="max-h-32 max-w-48 object-contain"
          />
          <BaseCheckbox
            v-if="form.imageUrl"
            id="delete_image"
            v-model="deletePicture"
            name="delete_image"
            :label="t('Delete picture')"
            :disabled="saving || selectedFile"
          />
          <Dashboard
            v-if="!deletePicture"
            :uppy="uppy"
            :plugins="['ImageEditor']"
            :props="{ proudlyDisplayPoweredByUppy: false, hideUploadButton: true, height: 260, width: '100%' }"
          />
          <p class="text-sm text-gray-50">
            {{
              t(
                "This image will represent the template in the templates list. It should be no larger than 100x70 pixels",
              )
            }}
          </p>
        </div>
      </template>
      <template v-else>
        <BaseTextArea
          id="email_template"
          v-model="form.content"
          name="email_template"
          :label="t('Template')"
          :rows="20"
          class="font-mono"
          :disabled="saving"
        />
        <div class="space-y-2 rounded-lg border border-gray-25 bg-gray-15 p-4 text-sm">
          <h3 class="font-semibold">{{ t("Allowed template syntax") }}</h3>
          <p>
            <strong>{{ t("Tags") }}:</strong> <code>{{ form.syntax.tags.join(", ") }}</code>
          </p>
          <p>
            <strong>{{ t("Filters") }}:</strong> <code>{{ form.syntax.filters.join(", ") }}</code>
          </p>
          <p>
            <strong>{{ t("Functions") }}:</strong> <code>{{ form.syntax.functions.join(", ") }}</code>
          </p>
          <p>
            {{
              t(
                "Available variables depend on the template type, for example {username} or {email}.",
                mailExampleVariables,
              )
            }}
          </p>
          <p>
            {{
              t(
                "For security reasons, any other Twig function, filter (such as filter, map, reduce or sort) or PHP call is blocked.",
              )
            }}
          </p>
        </div>
        <BaseSelect
          id="type"
          v-model="form.type"
          name="type"
          :label="t('Type')"
          :options="form.types.map((type) => ({ label: type, value: type }))"
          :disabled="saving"
        />
        <div
          v-if="id"
          class="text-sm text-gray-50"
        >
          <p>{{ t("Created at") }}: {{ form.createdAt }}</p>
          <p>{{ t("Updated at") }}: {{ form.updatedAt }}</p>
        </div>
      </template>
      <LayoutFormButtons>
        <BaseButton
          :label="t('Save')"
          icon="save"
          type="success"
          is-submit
          :is-loading="saving"
          :disabled="saving"
          data-testid="template-save"
        />
        <BaseButton
          :label="t('Cancel')"
          icon="close"
          type="tertiary-alternative"
          :route="listRoute"
          :disabled="saving"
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
      v-if="error && !loading && !form && !listing"
      :label="t('Refresh')"
      icon="refresh"
      type="primary-text"
      @click="load"
    />
  </div>
</template>
