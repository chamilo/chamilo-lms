<script setup>
import BaseTag from "../../components/basecomponents/BaseTag.vue"
import { computed, nextTick, onMounted, ref } from "vue"
import { useRoute } from "vue-router"
import { useI18n } from "vue-i18n"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import pluginAdministrationService from "../../services/pluginAdministrationService"

const { t } = useI18n()
const route = useRoute()
const loading = ref(true)
const saving = ref(false)
const error = ref("")
const success = ref("")
const installed = ref([])
const drafts = ref({})
const selectedName = computed(() => (typeof route.query.name === "string" ? route.query.name : ""))
const rows = computed(() => installed.value.filter((row) => !row.hasNoRegions))
const selectedWithoutRegions = computed(() =>
  installed.value.some((row) => row.name === selectedName.value && row.hasNoRegions),
)
const dirty = computed(() =>
  rows.value.filter(
    (row) => JSON.stringify([...(drafts.value[row.name] ?? [])].sort()) !== JSON.stringify([...row.regions].sort()),
  ),
)

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}

function cardId(name) {
  return `plugin-region-card-${name.replace(/[^A-Za-z0-9_-]/g, "-")}`
}

function pluginRoute(row) {
  return { name: "AdminManagePlugins", query: { plugin_tab: "all", show_all_plugins: "1", name: row.name } }
}

async function load() {
  loading.value = true
  error.value = ""
  try {
    const data = await pluginAdministrationService.list()
    installed.value = data.items.filter((row) => row.installed)
    drafts.value = Object.fromEntries(installed.value.map((row) => [row.name, [...row.regions]]))
  } catch (exception) {
    report(exception)
  } finally {
    loading.value = false
  }
  await nextTick()
  if (selectedName.value) document.getElementById(cardId(selectedName.value))?.scrollIntoView({ block: "center" })
}

async function save(items) {
  if (saving.value || !items.length) return
  saving.value = true
  error.value = ""
  success.value = ""
  const changes = items.map((row) => ({
    name: row.name,
    originalRegions: [...row.regions],
    regions: [...(drafts.value[row.name] ?? [])].sort(),
  }))
  try {
    await pluginAdministrationService.saveRegions(changes)
    for (const change of changes) {
      const row = installed.value.find((item) => item.name === change.name)
      if (row) row.regions = change.regions
    }
    success.value = t("The settings have been stored")
  } catch (exception) {
    report(exception)
  } finally {
    saving.value = false
  }
}

onMounted(load)
</script>

<template>
  <div
    class="flex flex-col gap-4"
    data-testid="plugin-regions-administration"
  >
    <SectionHeader
      :title="t('Plugin regions')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Plugins')"
        icon="plugin"
        type="secondary-text"
        :route="{ name: 'AdminManagePlugins' }"
      />
      <BaseButton
        :label="t('Save settings')"
        icon="save"
        type="success"
        :disabled="loading || saving || !dirty.length"
        data-testid="save-all-plugin-regions"
        @click="save(dirty)"
      />
    </SectionHeader>
    <p class="text-body-1 text-gray-90">{{ t("Choose where each installed plugin should be rendered.") }}</p>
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
      class="text-gray-90"
      role="status"
    >
      {{ t("Loading") }}…
    </p>
    <div
      v-else-if="!error || installed.length"
      class="flex flex-col gap-4"
      data-testid="plugin-region-list"
    >
      <Message
        v-if="selectedWithoutRegions"
        severity="info"
        :closable="false"
        >{{ t("This plugin does not use regions.") }}</Message
      >
      <Message
        v-if="!rows.length"
        severity="info"
        :closable="false"
        >{{ t(installed.length ? "No plugins with regions were found." : "No installed plugins were found.") }}</Message
      >
      <article
        v-for="row in rows"
        :id="cardId(row.name)"
        :key="row.name"
        class="grid gap-4 rounded-lg border bg-white p-4 lg:grid-cols-2"
        :class="row.name === selectedName ? 'border-primary' : 'border-gray-25'"
        :data-plugin="row.name"
      >
        <div class="flex flex-col gap-3">
          <div class="flex flex-wrap items-center gap-2">
            <h3 class="text-lg font-semibold">{{ row.title }}</h3>
            <BaseTag
              :label="`v${row.version}`"
              type="neutral"
            />
          </div>
          <div class="flex flex-wrap gap-2">
            <BaseTag
              v-if="row.adminPlugin"
              :label="t('Admin menu')"
              type="info"
            />
            <BaseTag
              v-if="row.coursePlugin"
              :label="t('Course tool')"
              type="success"
            />
            <BaseTag
              v-if="!row.adminPlugin && !row.coursePlugin"
              :label="t('Global regions')"
              type="neutral"
            />
          </div>
          <p
            v-if="row.comment"
            class="text-sm text-gray-90"
          >
            {{ row.comment }}
          </p>
          <div>
            <h4 class="mb-2 font-semibold">{{ t("Assigned regions") }}</h4>
            <div class="flex flex-wrap gap-2">
              <BaseTag
                v-if="!row.regions.length"
                :label="t('No regions assigned')"
                type="neutral"
              />
              <BaseTag
                v-for="region in row.regions"
                :key="region"
                :label="row.regionOptions.find((option) => option.value === region)?.label || region"
                type="info"
              />
            </div>
          </div>
          <div class="flex flex-wrap gap-2">
            <BaseButton
              v-if="!saving"
              :label="t('Back to plugin')"
              icon="back"
              type="tertiary-alternative"
              :route="pluginRoute(row)"
            />
            <BaseButton
              :label="t('Save settings')"
              icon="save"
              type="success"
              :disabled="saving || !dirty.includes(row)"
              :data-testid="`save-regions-${row.name}`"
              @click="save([row])"
            />
          </div>
        </div>
        <fieldset
          class="flex flex-col gap-3 rounded-lg border border-gray-25 bg-gray-10 p-4"
          :disabled="saving"
        >
          <legend class="px-2 font-semibold">{{ t("Available regions") }}</legend>
          <div
            v-for="option in row.regionOptions"
            :key="option.value"
          >
            <BaseCheckbox
              :id="`${cardId(row.name)}-${option.value}`"
              v-model="drafts[row.name]"
              :name="`plugin_${row.name}[]`"
              :label="option.label"
              :value="option.value"
              :disabled="saving"
            />
            <p class="ms-6 text-caption text-gray-90">{{ option.description }}</p>
          </div>
          <p class="text-caption text-gray-90">
            {{ t("Select one or more regions for this plugin in the current access URL.") }}
          </p>
        </fieldset>
      </article>
    </div>
  </div>
</template>
