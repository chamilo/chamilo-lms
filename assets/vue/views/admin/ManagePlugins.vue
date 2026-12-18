<script setup>
import { computed, onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Column from "primevue/column"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseTable from "../../components/basecomponents/BaseTable.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import { useConfirmation } from "../../composables/useConfirmation"
import pluginAdministrationService from "../../services/pluginAdministrationService"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const { requireConfirmation } = useConfirmation()
const rows = ref([])
const canManageLifecycle = ref(false)
const loading = ref(true)
const loaded = ref(false)
const busy = ref(null)
const error = ref("")
const success = ref("")
const search = ref(typeof route.query.name === "string" ? route.query.name : "")
const status = ref("")
const source = ref("")
const model = ref("")
const advanced = ref(false)
const readme = ref(null)
const readmeVisible = ref(false)
const tabs = [
  { value: "included", label: "Included free plugins" },
  { value: "commercial", label: "Commercial and freemium plugins" },
  { value: "all", label: "All plugins" },
]
const tab = computed(() =>
  tabs.some((item) => item.value === route.query.plugin_tab) ? route.query.plugin_tab : "included",
)
const sourceLabels = { official: "Official", third_party: "Third party" }
const modelLabels = {
  free: "100% free",
  freemium: "Freemium",
  commercial_service: "Commercial service",
  commercial: "Commercial",
}
const statusLabels = { enabled: "Enabled", disabled: "Disabled", "not-installed": "Not installed" }
const options = (all, labels) => [
  { value: "", label: t(all) },
  ...Object.entries(labels).map(([value, label]) => ({ value, label: t(label) })),
]
const statusOptions = computed(() => options("All statuses", { ...statusLabels, installed: "Installed" }))
const sourceOptions = computed(() => options("All sources", sourceLabels))
const modelOptions = computed(() => options("All types", modelLabels))

const showAll = computed(() => route.query.show_all_plugins === "1")
// Plugins pending verification stay hidden unless installed or requested with show_all_plugins=1.
const visibleRows = computed(() =>
  rows.value.filter((row) => showAll.value || row.stable || row.installed || row.enabled),
)
const hiddenCount = computed(() => rows.value.length - visibleRows.value.length)

/**
 * Tells whether a plugin belongs to the given catalog tab.
 */
function matchesTab(row, value) {
  if (value === "all") return true
  if (value === "commercial") return row.commercialModel !== "free"
  return row.stable && row.commercialModel === "free"
}

/**
 * Shows or hides the plugins that are pending verification.
 */
function toggleShowAll(value) {
  const query = { ...route.query }
  if (value) {
    query.show_all_plugins = "1"
  } else {
    delete query.show_all_plugins
  }
  router.replace({ query })
}

function rowStatus(row) {
  return row.installed ? (row.enabled ? "enabled" : "disabled") : "not-installed"
}

function priority(row) {
  return row.enabled ? 2 : row.installed ? 1 : 0
}

const filtered = computed(() => {
  const term = search.value.trim().toLocaleLowerCase()
  return visibleRows.value
    .filter((row) => matchesTab(row, tab.value))
    .filter((row) => [row.name, row.title, row.comment, row.version].join(" ").toLocaleLowerCase().includes(term))
    .filter((row) => !status.value || (status.value === "installed" ? row.installed : rowStatus(row) === status.value))
    .filter((row) => !source.value || row.source === source.value)
    .filter((row) => !model.value || row.commercialModel === model.value)
    .sort((a, b) => priority(b) - priority(a) || a.title.localeCompare(b.title))
})

const readmeUrl = computed(() =>
  readme.value ? `/main/inc/ajax/plugin.ajax.php?a=md_to_html&plugin=${encodeURIComponent(readme.value.name)}` : "",
)

function report(exception) {
  error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
}

async function load() {
  loading.value = true
  error.value = ""
  try {
    const data = await pluginAdministrationService.list()
    rows.value = data.items
    loaded.value = true
    canManageLifecycle.value = data.canManageLifecycle
  } catch (exception) {
    rows.value = []
    loaded.value = false
    report(exception)
  } finally {
    loading.value = false
  }
}

function changeTab(value) {
  router.replace({ query: { ...route.query, plugin_tab: value } })
}

function clearFilters() {
  search.value = ""
  status.value = ""
  source.value = ""
  model.value = ""
}

async function execute(row, action) {
  if (busy.value) return
  busy.value = row.name
  success.value = ""
  error.value = ""
  try {
    const result = await pluginAdministrationService.runAction(row.name, action)
    if (!result?.success) {
      error.value = t(result?.error || "An error occurred. Please try again.")
      return
    }
    await load()
    if (!error.value) success.value = t("Done")
  } catch (exception) {
    report(exception)
  } finally {
    busy.value = null
  }
}

function action(row, operation) {
  if (operation === "uninstall") {
    requireConfirmation({
      message: t(
        "Uninstalling this plugin may remove its data and configuration from all portals. Please confirm your choice.",
      ),
      accept: () => execute(row, operation),
    })
    return
  }
  execute(row, operation)
}

function showReadme(row) {
  readme.value = row
  readmeVisible.value = true
}

onMounted(load)
</script>

<template>
  <div
    class="flex flex-col gap-4"
    data-testid="plugin-administration"
  >
    <SectionHeader
      :title="t('Manage plugins')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Regions')"
        icon="view-gallery"
        type="secondary-text"
        :route="{ name: 'AdminPluginRegions' }"
      />
    </SectionHeader>
    <p class="text-body-1 text-gray-50">{{ t("Install, activate or deactivate plugins easily.") }}</p>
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
    <Message
      v-if="busy"
      severity="info"
      :closable="false"
      >{{ t("Processing") }}…</Message
    >
    <Message
      v-if="!loading && !error && !canManageLifecycle"
      severity="info"
      :closable="false"
    >
      {{ t("Only an unrestricted global administrator can install or uninstall plugins on a multi-portal platform.") }}
    </Message>
    <Message
      v-if="loaded && (showAll || hiddenCount > 0)"
      :severity="showAll ? 'info' : 'warn'"
      :closable="false"
      data-testid="plugin-visibility-notice"
    >
      <div class="flex flex-col gap-3 md:flex-row md:items-center md:justify-between">
        <div v-if="showAll">
          <strong>{{ t("Showing all plugins.") }}</strong>
          {{ t("Some plugins are still pending functional verification.") }}
        </div>
        <div v-else>
          <strong>{{ t("Showing verified plugins only.") }}</strong>
          {{ t("Pending plugins are temporarily hidden until they are adapted and tested.") }}
        </div>
        <BaseButton
          :label="showAll ? t('Show verified plugins only') : t('Show all plugins')"
          :icon="showAll ? 'filter' : 'eye-on'"
          type="primary"
          size="small"
          data-testid="plugin-show-all-toggle"
          @click="toggleShowAll(!showAll)"
        />
      </div>
    </Message>
    <div class="rounded-lg border border-gray-25 p-4">
      <p class="mb-3 text-sm text-gray-50">
        {{
          t(
            "Official and free plugins are listed separately from plugins that may depend on commercial services or paid offers.",
          )
        }}
      </p>
      <div class="flex flex-wrap gap-2">
        <BaseButton
          v-for="item in tabs"
          :key="item.value"
          :label="`${t(item.label)} (${visibleRows.filter((row) => matchesTab(row, item.value)).length})`"
          :type="tab === item.value ? 'primary' : 'tertiary-alternative'"
          :aria-pressed="tab === item.value"
          :data-testid="`plugin-tab-${item.value}`"
          @click="changeTab(item.value)"
        />
      </div>
    </div>
    <div class="flex flex-col gap-3 rounded-lg border border-gray-25 p-4">
      <div class="flex flex-wrap items-center gap-3">
        <div class="w-full sm:max-w-xs [&>.field]:mb-0">
          <BaseInputText
            id="plugin-admin-search"
            v-model="search"
            name="plugin-search"
            :label="t('Search plugins')"
            :placeholder="t('Search by name or description')"
            class="w-full"
          />
        </div>
        <BaseButton
          :label="t('Advanced filters')"
          icon="filter"
          type="tertiary-alternative"
          :aria-expanded="advanced"
          @click="advanced = !advanced"
        />
        <BaseButton
          :label="t('Clear')"
          type="tertiary-alternative-text"
          @click="clearFilters"
        />
      </div>
      <div
        v-if="advanced"
        class="grid gap-3 md:grid-cols-3"
      >
        <BaseSelect
          id="plugin-admin-status-filter"
          v-model="status"
          :label="t('Status')"
          :options="statusOptions"
        />
        <BaseSelect
          id="plugin-admin-source-filter"
          v-model="source"
          :label="t('Source')"
          :options="sourceOptions"
        />
        <BaseSelect
          id="plugin-admin-type-filter"
          v-model="model"
          :label="t('Type')"
          :options="modelOptions"
        />
      </div>
      <div class="flex flex-wrap justify-between text-sm text-gray-50">
        <span>{{ filtered.length }} / {{ visibleRows.filter((row) => matchesTab(row, tab)).length }}</span>
        <span>{{ t("Installed plugins are shown first") }}</span>
      </div>
    </div>
    <div
      v-if="!loading && loaded"
      data-testid="plugin-admin-list"
    >
      <BaseTable
        :values="filtered"
        :total-items="filtered.length"
        data-key="name"
        :text-for-empty="t('No plugins match the current filters.')"
      >
        <Column
          field="title"
          :header="t('Plugin')"
        >
          <template #body="{ data }">
            <div class="flex flex-col gap-2">
              <div class="flex flex-wrap items-center gap-2">
                <strong>{{ data.title }}</strong>
                <span
                  class="badge"
                  :class="data.source === 'official' ? 'badge--success' : 'badge--warning'"
                  >{{ t(sourceLabels[data.source]) }}</span
                >
              </div>
              <p
                v-if="data.comment"
                class="text-sm text-gray-50"
                :title="data.comment"
              >
                {{ data.comment }}
              </p>
              <span class="text-caption text-gray-50">{{ data.name }}</span>
            </div>
          </template>
        </Column>
        <Column
          field="version"
          :header="t('Version')"
        />
        <Column
          field="commercialModel"
          :header="t('Type')"
        >
          <template #body="{ data }">{{ t(modelLabels[data.commercialModel]) }}</template>
        </Column>
        <Column :header="t('Status')">
          <template #body="{ data }">
            <span
              class="badge"
              :class="
                data.enabled && data.installed ? 'badge--success' : data.installed ? 'badge--warning' : 'badge--default'
              "
              >{{ t(statusLabels[rowStatus(data)]) }}</span
            >
          </template>
        </Column>
        <Column :header="t('Actions')">
          <template #body="{ data }">
            <div class="flex flex-wrap items-center gap-2">
              <template v-if="data.installed">
                <BaseButton
                  :label="t(data.enabled ? 'Disable' : 'Enable')"
                  :icon="data.enabled ? 'toggle-switch-off' : 'toggle-switch'"
                  :type="data.enabled ? 'danger-text' : 'success-text'"
                  only-icon
                  size="small"
                  :data-plugin="data.name"
                  :data-action="data.enabled ? 'disable' : 'enable'"
                  :disabled="!!busy"
                  @click="action(data, data.enabled ? 'disable' : 'enable')"
                />
                <BaseButton
                  v-if="!busy"
                  :label="t('Configure')"
                  icon="settings"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :to-url="data.configureUrl"
                />
                <BaseButton
                  v-if="data.openUrl && data.enabled && !busy"
                  :label="t('Open')"
                  icon="link-external"
                  type="primary-text"
                  only-icon
                  size="small"
                  :to-url="data.openUrl"
                />
                <BaseButton
                  v-else-if="data.openUrl"
                  :label="t('Open')"
                  icon="link-external"
                  type="primary-text"
                  only-icon
                  size="small"
                  disabled
                />
                <BaseButton
                  v-if="!data.hasNoRegions && !busy"
                  :label="t('Regions')"
                  icon="view-gallery"
                  type="secondary-text"
                  only-icon
                  size="small"
                  :route="{ name: 'AdminPluginRegions', query: { name: data.name } }"
                />
                <BaseButton
                  v-if="canManageLifecycle"
                  :label="t('Uninstall')"
                  icon="delete"
                  type="danger-text"
                  only-icon
                  size="small"
                  :data-plugin="data.name"
                  data-action="uninstall"
                  :disabled="!!busy"
                  @click="action(data, 'uninstall')"
                />
              </template>
              <BaseButton
                v-else-if="canManageLifecycle"
                :label="t('Install')"
                icon="download"
                type="success-text"
                only-icon
                size="small"
                :data-plugin="data.name"
                data-action="install"
                :disabled="!!busy"
                @click="action(data, 'install')"
              />
              <BaseButton
                v-if="data.hasReadme"
                label="README"
                icon="file-text"
                type="primary-text"
                only-icon
                size="small"
                :disabled="!!busy"
                @click="showReadme(data)"
              />
            </div>
          </template>
        </Column>
      </BaseTable>
    </div>
    <p
      v-else-if="loading"
      class="text-gray-50"
      role="status"
    >
      {{ t("Loading") }}…
    </p>
    <BaseButton
      v-if="!loading && !loaded && error"
      :label="t('Retry')"
      icon="refresh"
      type="secondary"
      @click="load"
    />
    <BaseDialog
      v-model:is-visible="readmeVisible"
      :title="readme ? `${readme.title} - README` : 'README'"
      :close-label="t('Close')"
    >
      <iframe
        v-if="readmeVisible && readme"
        :src="readmeUrl"
        title="README"
        sandbox=""
        referrerpolicy="no-referrer"
        class="h-[65vh] w-[min(80vw,64rem)] border-0"
      />
    </BaseDialog>
  </div>
</template>
