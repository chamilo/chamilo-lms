<template>
  <section class="space-y-5">
    <SectionHeader :title="t('Reports catalog')" :show-student-view-button="false" />
    <nav class="flex flex-wrap gap-2" :aria-label="t('Reports catalog')">
      <RouterLink
        v-for="(label, key) in tabs"
        :key="key"
        :to="{ name: 'AdminReportsCatalog', query: key === 'catalog' ? {} : { view: key } }"
        :aria-current="view === key ? 'page' : undefined"
        class="rounded-md px-3 py-2 font-semibold"
        :class="view === key ? 'bg-primary text-white' : 'text-primary hover:bg-gray-15'"
      >
        {{ t(label) }}
      </RouterLink>
    </nav>
    <p v-if="error" role="alert">{{ t("An error occurred.") }}</p>
    <p v-else-if="!catalog" role="status">{{ t("Loading") }}</p>
    <div v-else-if="view === 'permissions'" class="grid gap-4 md:grid-cols-2">
      <article
        v-for="(permission, key) in catalog.permissions"
        :key="key"
        class="space-y-2 rounded-lg border border-gray-25 bg-white p-4"
      >
        <h2 class="text-lg font-semibold">{{ permission.label }}</h2>
        <code>{{ key }}</code>
        <p>{{ permission.description }}</p>
        <p v-if="permission.permission_slug">{{ t("Permission") }} · <code>{{ permission.permission_slug }}</code></p>
        <p>{{ roleNames(permission.roles) }}</p>
      </article>
    </div>
    <template v-else>
      <BaseInputText v-model="keyword" id="report-search" name="report_search" :label="t('Search')" />
      <p v-if="!reports.length">{{ t("No results available") }}</p>
      <div v-else-if="view === 'matrix'" class="overflow-auto">
        <table class="w-full bg-white text-sm">
          <thead>
            <tr class="bg-gray-15">
              <th scope="col" class="sticky left-0 bg-gray-15 p-3 text-left">{{ t("Report") }}</th>
              <th v-for="(name, role) in catalog.roles" :key="role" scope="col" class="p-2">{{ name }}</th>
            </tr>
          </thead>
          <tbody>
            <tr v-for="report in reports" :key="report.id" class="border-b border-gray-25">
              <th scope="row" class="sticky left-0 bg-white p-3 text-left">
                {{ report.title }}
                <div class="font-normal text-gray-600">{{ report.permission }}</div>
              </th>
              <td v-for="(name, role) in catalog.roles" :key="role" class="p-2 text-center">
                <span :class="report.roles.includes(role) ? 'text-success' : 'text-gray-50'" aria-hidden="true">
                  {{ report.roles.includes(role) ? "✓" : "−" }}
                </span>
                <span class="sr-only">{{ report.roles.includes(role) ? t("Allowed") : t("Not allowed") }}</span>
              </td>
            </tr>
          </tbody>
        </table>
      </div>
      <template v-else>
        <section v-for="group in groups" :key="group.key" class="space-y-2">
          <h2 class="text-lg font-semibold">{{ group.name }} ({{ group.rows.length }})</h2>
          <div class="overflow-x-auto rounded-lg border border-gray-25">
            <table class="w-full table-fixed bg-white text-left text-sm" style="min-width: 44rem">
              <thead>
                <tr class="bg-gray-15">
                  <th scope="col" class="p-3">{{ t("Report") }}</th>
                  <th scope="col" class="p-3">{{ t("Canonical URL") }} / {{ t("Legacy URL") }}</th>
                  <th scope="col" class="p-3">{{ t("Permission category") }} / {{ t("Roles") }}</th>
                </tr>
              </thead>
              <tbody>
                <tr v-for="report in group.rows" :key="report.id" class="border-t border-gray-25 align-top">
                  <th scope="row" class="space-y-1 p-3 font-normal">
                    <div class="font-semibold">{{ report.title }}</div>
                    <code class="break-all text-xs">{{ report.id }}</code>
                    <p>{{ report.description }}</p>
                  </th>
                  <td class="space-y-2 break-all p-3">
                    <a
                      :href="canonical(report)"
                      class="block text-primary underline"
                      @click="follow($event, report)"
                    >{{ canonical(report) }}</a>
                    <code class="text-xs">{{ report.url }}</code>
                  </td>
                  <td class="space-y-2 p-3">
                    <code class="break-all text-xs">{{ report.permission }}</code>
                    <p>{{ roleNames(report.roles) }}</p>
                  </td>
                </tr>
              </tbody>
            </table>
          </div>
        </section>
      </template>
    </template>
    <ReportContextDialog v-if="selected" :key="selected.id + preferred" :report="selected" :contexts="catalog.contexts" :preferred="preferred" @close="close" />
  </section>
</template>

<script setup>
import { computed, onMounted, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import ReportContextDialog from "./ReportContextDialog.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()
const tabs = { catalog: "Reports catalog", matrix: "Report role matrix", permissions: "Report permission categories" }
const view = computed(() => ["matrix", "permissions"].includes(route.query.view) ? route.query.view : "catalog")
const catalog = ref(null)
const error = ref(false)
const keyword = ref("")
const selected = ref(null)
const preferred = ref("")
const roleNames = (roles) => roles.map((role) => catalog.value.roles[role] || role).join(", ")
const canonical = (report) => "/main/admin/report.php?id=" + encodeURIComponent(report.id)
const reports = computed(() => {
  const query = keyword.value.trim().toLowerCase()
  return catalog.value.reports.filter((r) =>
    [r.title, r.description, r.id, r.permission, r.url, roleNames(r.roles)].join(" ").toLowerCase().includes(query),
  )
})
const groups = computed(() =>
  Object.entries(catalog.value.categories)
    .map(([key, name]) => ({ key, name, rows: reports.value.filter((report) => report.category === key) }))
    .filter((group) => group.rows.length),
)

function follow(event, report) {
  if (!report.requires_course_context || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return
  event.preventDefault()
  preferred.value = ""
  selected.value = report
}

function close() {
  selected.value = null
  if (route.query.select_report) router.replace({ name: "AdminReportsCatalog" })
}

watch([catalog, () => route.fullPath], () => {
  selected.value = null
  keyword.value = ""
  if (view.value !== "catalog" || !catalog.value) return
  preferred.value = typeof route.query.course_context === "string" ? route.query.course_context : ""
  selected.value = catalog.value.reports.find((r) => r.requires_course_context && r.id === route.query.select_report)
})

onMounted(async () => {
  try {
    const response = await fetch("/api/admin/reports-catalog", { headers: { Accept: "application/json" }, cache: "no-store" })
    if (!response.ok) throw new Error("Cannot load reports")
    catalog.value = await response.json()
  } catch {
    error.value = true
  }
})
</script>
