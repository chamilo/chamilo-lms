<template>
  <div class="space-y-6">
    <section>
      <SectionHeader
        :show-student-view-button="false"
        :title="t('IMS Common Cartridge v1.3')"
        size="4"
      />

      <div class="grid grid-cols-1 gap-6 md:grid-cols-2">
        <!-- Export -->
        <div>
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Export Common Cartridge v1.3')"
            size="5"
          />
          <p class="mb-3 text-body-2 text-gray-90">
            {{
              t("Export your course content in the IMS Common Cartridge 1.3 format, to share it on other platforms.")
            }}
          </p>

          <BaseRadioButtons
            v-model="scope"
            :options="scopeOptions"
            :title="t('Scope')"
            name="scope"
          />
          <p
            v-if="scope === 'selected'"
            class="mt-1 text-caption"
          >
            {{ t("{0} selected", [selectedCount]) }}
          </p>

          <!-- Tree -->
          <div
            v-if="scope === 'selected'"
            class="rounded-md border border-gray-25"
          >
            <div class="flex items-center justify-between border-b border-gray-25 px-3 py-2">
              <div class="text-caption text-gray-90">{{ t("Select resources") }}</div>
              <div class="flex gap-2">
                <BaseButton
                  :label="t('Select all')"
                  icon="select-all"
                  only-icon
                  size="small"
                  type="primary-text"
                  @click="checkAll(true)"
                />
                <BaseButton
                  :label="t('Clear')"
                  icon="unselect-all"
                  only-icon
                  size="small"
                  type="primary-text"
                  @click="checkAll(false)"
                />
              </div>
            </div>

            <div
              v-if="loadingResources"
              class="p-3 text-caption text-gray-90"
            >
              {{ t("Loading resources...") }}
            </div>

            <div
              v-else
              class="max-h-72 space-y-3 overflow-auto p-3"
            >
              <BaseMessage
                v-if="warnings.length"
                type="warning"
              >
                <ul class="list-disc ps-4">
                  <li
                    v-for="w in warnings"
                    :key="w"
                  >
                    {{ w }}
                  </li>
                </ul>
              </BaseMessage>

              <div
                v-for="group in tree"
                :key="group.type"
                class="rounded border border-gray-25"
              >
                <BaseButton
                  :icon="open[group.type] ? 'fold' : 'unfold'"
                  :label="group.title"
                  type="primary-text"
                  @click="toggle(group.type)"
                />

                <div
                  v-show="open[group.type]"
                  class="border-t border-gray-25 p-2"
                >
                  <!-- Documents and tests: flat lists -->
                  <template v-if="['document', 'quiz'].includes(group.type)">
                    <div
                      v-for="item in group.items"
                      :key="`${group.type}:${item.id}`"
                      class="flex items-center gap-2 px-2 py-1 text-body-2"
                    >
                      <BaseCheckbox
                        v-if="item.selectable"
                        :id="`res-${group.type}-${item.id}`"
                        :label="isFolder(item) ? `${item.label} (${t('Folder')})` : item.label"
                        :model-value="isChecked(group.type, item.id)"
                        :disabled="isFolder(item)"
                        name="resources"
                        @update:model-value="toggleItem(group.type, item.id, $event, item)"
                      />

                      <template v-else>
                        <i
                          class="mdi mdi-folder-outline"
                          aria-hidden="true"
                        ></i>
                        <span>{{ item.label }}</span>
                      </template>
                    </div>
                  </template>

                  <!-- Links & Forums (now exportable) -->
                  <template v-else>
                    <div
                      v-for="cat in group.items"
                      :key="`${group.type}:${cat.id}`"
                      class="px-2 py-1"
                    >
                      <div class="flex items-center gap-2 text-body-2 font-semibold text-gray-90">
                        <i
                          class="mdi mdi-folder-outline"
                          aria-hidden="true"
                        ></i>
                        <span>{{ cat.label }}</span>
                        <span
                          v-if="kids(cat).length"
                          class="ms-2 text-caption text-gray-90"
                        >
                          ({{ t("contains {0} items", [kids(cat).length]) }})
                        </span>
                      </div>

                      <!-- children -->
                      <div
                        v-for="child in kids(cat)"
                        :key="`${group.type}:${cat.id}:${child.id}`"
                        class="ms-6 flex items-center gap-2 px-2 py-1 text-body-2"
                      >
                        <template v-if="child.selectable">
                          <BaseCheckbox
                            :id="`res-${group.type}-${cat.id}-${child.id}`"
                            :label="child.label"
                            :model-value="isChecked(group.type, child.id)"
                            name="resources"
                            @update:model-value="toggleItem(group.type, child.id, $event, child)"
                          />
                        </template>
                        <template v-else>
                          <i class="mdi mdi-subdirectory-arrow-right"></i>
                          <span>{{ child.label }}</span>
                        </template>
                      </div>

                      <!-- grandchildren (if any) -->
                      <div
                        v-for="grand in kids(kids(cat)[0])"
                        v-if="
                          Array.isArray(kids(cat)) && kids(cat).some((n) => Array.isArray(kids(n)) && kids(n).length)
                        "
                        :key="`${group.type}:${cat.id}:${grand.id}`"
                        class="ms-10 flex items-center gap-2 px-2 py-0.5 text-caption text-gray-90"
                      >
                        <template v-if="grand.selectable">
                          <BaseCheckbox
                            :id="`res-${group.type}-${cat.id}-${grand.id}`"
                            :label="grand.label"
                            :model-value="isChecked(group.type, grand.id)"
                            name="resources"
                            @update:model-value="toggleItem(group.type, grand.id, $event, grand)"
                          />
                        </template>
                        <template v-else>
                          <i class="mdi mdi-subdirectory-arrow-right"></i>
                          <span>{{ grand.label }}</span>
                        </template>
                      </div>
                    </div>
                  </template>
                </div>
              </div>
            </div>
          </div>

          <!-- Export button -->
          <div class="mt-2 flex justify-end">
            <BaseButton
              :label="t('Export')"
              icon="export"
              type="primary"
              :disabled="loadingExport || (scope === 'selected' && selectedCount === 0)"
              @click="doExport"
            />
          </div>

          <p class="mt-2 text-caption">
            {{
              t(
                "Documents, links, forums and tests are exported. Forum threads and some types of questions are not exported.",
              )
            }}
          </p>
        </div>

        <!-- Import -->
        <div>
          <SectionHeader
            :show-student-view-button="false"
            :title="t('Import Common Cartridge v1.3')"
            size="5"
          />
          <p class="mb-3 text-body-2 text-gray-90">
            {{
              t(
                "Import a course in IMS Common Cartridge 1.3 format, from another platform compatible with this format. The version is important.",
              )
            }}
          </p>
          <BaseFileUpload
            id="cc13-file"
            :label="t('Upload file')"
            accept=".imscc,.zip"
            name="cc13_file"
            @file-removed="file = null"
            @file-selected="file = $event"
          />
          <div class="mt-2 flex justify-end">
            <BaseButton
              :label="t('Import')"
              icon="import"
              type="success"
              :disabled="!file || loadingImport"
              @click="doImport"
            />
          </div>
        </div>
      </div>
    </section>

    <BaseMessage
      v-if="error"
      type="danger"
    >
      {{ error }}
    </BaseMessage>
    <BaseMessage
      v-if="notice"
      type="success"
    >
      {{ notice }}
    </BaseMessage>
    <BaseMessage
      v-if="failures.length"
      :title="isExport ? t('Not exported') : t('Not imported')"
      type="warning"
    >
      <ul class="list-disc pl-5">
        <li
          v-for="(failure, index) in failures"
          :key="index"
        >
          {{ describeFailure(failure) }}
        </li>
      </ul>
    </BaseMessage>
    <MaintenanceLoader v-if="loadingExport || loadingImport" />
  </div>
</template>

<script setup>
import { ref, computed, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import svc from "../../services/courseMaintenance"
import MaintenanceLoader from "../../components/coursemaintenance/MaintenanceLoader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseRadioButtons from "../../components/basecomponents/BaseRadioButtons.vue"
import BaseCheckbox from "../../components/basecomponents/BaseCheckbox.vue"
import BaseFileUpload from "../../components/basecomponents/BaseFileUpload.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()
const node = ref(Number(route.params.node || 0))

const file = ref(null)
const scope = ref("full") // 'full' | 'selected'
const scopeOptions = computed(() => [
  { label: t("Full copy"), value: "full" },
  { label: t("Selected items"), value: "selected" },
])

const loadingExport = ref(false)
const loadingImport = ref(false)
const loadingResources = ref(false)

const error = ref("")
const notice = ref("")
const failures = ref([])
const isExport = ref(false) // what the failures are about

const tree = ref([])
const warnings = ref([])
const open = ref({})
const selected = ref({})

/** CC 1.3 UI gate: documents (webcontent), links (imswl), discussions (imsdt), tests (imsqti) */
const CC13_ALLOWED_TYPES = ["document", "link", "forum", "quiz"]

/** Payload key mapping expected by backend CourseBuilder */
const PAYLOAD_KEYS = {
  document: "documents",
  link: "links",
  forum: "forums",
  quiz: "quizzes",
}

/** Expand/collapse a group */
function toggle(type) {
  open.value[type] = !open.value[type]
}

/** Selection state helper per group type */
function isChecked(type, id) {
  return !!selected.value?.[type]?.[String(id)]
}

/** The backend uses "items" (not "children"). */
function kids(node) {
  return Array.isArray(node?.items) ? node.items : []
}

/** Detect if a document node is a folder (non-exportable) */
function isFolder(node) {
  const ft = String(node?.extra?.filetype || node?.extra?.file_type || "").toLowerCase()
  const p = String(node?.extra?.path || "")
  return ft === "folder" || p.endsWith("/")
}

/** Toggle for any allowed group. For documents, ignore folders. */
function toggleItem(type, id, val, nodeObj) {
  if (!CC13_ALLOWED_TYPES.includes(type)) return
  if (type === "document" && nodeObj && isFolder(nodeObj)) return
  if (!selected.value[type]) selected.value[type] = {}
  if (val) selected.value[type][String(id)] = true
  else delete selected.value[type][String(id)]
}

/** DFS gather only exportable leaves */
function collectSelectable(nodes, out, type) {
  for (const n of nodes || []) {
    // In documents, only file leaves; in others rely on "selectable"
    if (n?.selectable && (type !== "document" || !isFolder(n))) {
      out[String(n.id)] = true
    }
    const k = kids(n)
    if (k.length) collectSelectable(k, out, type)
  }
}

/** Select all across allowed groups; Clear resets all */
function checkAll(val) {
  if (val) {
    const out = {}
    for (const g of tree.value) {
      if (!CC13_ALLOWED_TYPES.includes(g.type)) continue
      out[g.type] = {}
      collectSelectable(g.items || [], out[g.type], g.type)
      // If group had no selectable items, drop the empty object
      if (Object.keys(out[g.type]).length === 0) delete out[g.type]
    }
    selected.value = out
  } else {
    selected.value = {}
  }
}

const selectedCount = computed(() => {
  let n = 0
  for (const t of CC13_ALLOWED_TYPES) {
    if (selected.value[t]) n += Object.keys(selected.value[t]).length
  }
  return n
})

/** Load export options + tree. */
async function loadTree() {
  try {
    loadingResources.value = true
    const res = await svc.cc13ExportResources(node.value)
    tree.value = res.tree || []
    warnings.value = res.warnings || []
    for (const g of tree.value.slice(0, 3)) open.value[g.type] = true
  } catch (e) {
    error.value = e?.response?.data?.error || t("Failed to load resources.")
  } finally {
    loadingResources.value = false
  }
}

/** Build CC 1.3-safe payload:
 * {
 *   resources: {
 *     documents: { "12": true, ... },
 *     weblinks: { "8": true, ... },
 *     discussions: { "34": true, ... }
 *   }
 * }
 */
function buildCc13SelectionPayload() {
  const resources = {}
  for (const t of CC13_ALLOWED_TYPES) {
    const ids = Object.keys(selected.value?.[t] || {})
    if (!ids.length) continue
    const key = PAYLOAD_KEYS[t] || t // default fallback
    resources[key] = {}
    for (const id of ids) resources[key][String(id)] = true
  }
  return resources
}

/** Execute export */
async function doExport() {
  error.value = ""
  notice.value = ""
  failures.value = []
  isExport.value = true
  try {
    loadingExport.value = true
    const payload = { scope: scope.value }

    if (scope.value === "selected") {
      const resSel = buildCc13SelectionPayload()
      const total = Object.values(resSel).reduce((acc, obj) => acc + Object.keys(obj || {}).length, 0)
      if (total === 0) {
        throw new Error(t("Please select at least one exportable resource (document, web link, discussion,...)."))
      }
      payload.resources = resSel
    }

    const res = await svc.cc13ExportExecute(node.value, payload)
    if (res.downloadUrl) window.location.href = res.downloadUrl
    failures.value = res.failures || []
    notice.value = res.message || t("Export finished.")
  } catch (e) {
    error.value = e?.response?.data?.error || e.message || t("Export failed.")
  } finally {
    loadingExport.value = false
  }
}

/** "Documents: 2, Links: 1", without the parts that the package does not have */
function describeImported(imported) {
  return [
    [t("Documents"), imported.documents],
    [t("Links"), imported.links],
    [t("Forums"), imported.forums],
    [t("Tests"), imported.tests],
    [t("Questions"), imported.questions],
  ]
    .filter(([, count]) => count > 0)
    .map(([label, count]) => `${label}: ${count}`)
    .join(", ")
}

/** What was not imported or exported, and why */
function describeFailure({ type, title, reason }) {
  const label = {
    document: t("Documents"),
    link: t("Links"),
    forum: t("Forums"),
    test: t("Tests"),
    question: t("Questions"),
    question_bank: t("Questions"),
  }[type]
  const why =
    {
      file_missing: t("The file is missing from the package or is damaged."),
      invalid_address: t("The web address is not valid."),
      no_questions: isExport.value
        ? t("It has no questions that can be exported.")
        : t("It has no questions that can be imported."),
      question_type: isExport.value
        ? t("This type of question cannot be exported, or it has no right answer.")
        : t("This type of question cannot be imported, or it has no right answer."),
      unsupported: t("This type of content cannot be imported."),
    }[reason] || t("Unexpected error")

  return [label, title, why].filter(Boolean).join(" – ")
}

/** Execute import */
async function doImport() {
  error.value = ""
  notice.value = ""
  failures.value = []
  isExport.value = false
  try {
    if (!file.value) throw new Error(t("Please choose a .imscc or .zip file."))
    loadingImport.value = true
    const res = await svc.cc13Import(node.value, file.value)
    failures.value = res.failures || []
    const imported = describeImported(res.imported || {})
    if (imported) {
      notice.value = `${t("Import finished")}. ${imported}`
    } else {
      error.value = t("Nothing was imported.")
    }
  } catch (e) {
    error.value = e?.response?.data?.error || e.message || t("Import failed.")
  } finally {
    loadingImport.value = false
  }
}

onMounted(loadTree)
</script>
