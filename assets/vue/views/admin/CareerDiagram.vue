<script setup>
import { computed, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import Message from "primevue/message"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseIcon from "../../components/basecomponents/BaseIcon.vue"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import baseService from "../../services/baseService"
import { sanitizeHtmlWithSafeLinks } from "../../utils/sanitizeHtml"

const { t } = useI18n()
const props = defineProps({
  student: { type: Boolean, default: false },
  compact: { type: Boolean, default: false },
})
const route = useRoute()
const router = useRouter()
const id = computed(() => Number(route.params.id || 0))
const identifier = computed(() => (props.student ? route.query.career_id : undefined))
const userId = computed(() => (props.student ? route.query.user_id : undefined))
const compactUrl = computed(
  () =>
    router.resolve({
      name: "GlobalReportingCareerDiagramCompact",
      query: { career_id: identifier.value, user_id: userId.value },
    }).href,
)
const resultIcons = ["close", "check", "information"]
const resultLabels = ["Failed", "Success", "Information"]
const data = ref(null)
const error = ref("")
const loading = ref(false)
let sequence = 0

async function load() {
  const current = ++sequence
  data.value = null
  error.value = ""
  loading.value = true
  try {
    const response = await baseService.get(
      props.student
        ? "/global-reporting/career-diagram-data"
        : `/admin/career-management-data/careers/diagram/${id.value}`,
      { cid: 0, sid: 0, gid: 0, ...(props.student ? { career_id: identifier.value, user_id: userId.value } : {}) },
      { skipCourseContext: true },
    )
    if (current === sequence) data.value = response
  } catch (exception) {
    if (current === sequence)
      error.value = t(exception?.response?.data?.error || "An error occurred. Please try again.")
  } finally {
    if (current === sequence) loading.value = false
  }
}
watch([id, identifier, userId, () => props.student], load, { immediate: true })

const layout = computed(() => {
  const source = data.value?.nodes || []
  const cells = new Map()
  const rowSizes = new Map()
  for (const node of source) {
    const key = `${node.row}:${node.column}`
    const count = (cells.get(key) || 0) + 1
    cells.set(key, count)
    rowSizes.set(node.row, Math.max(rowSizes.get(node.row) || 1, count))
  }

  // Imported CSV data can contain multiple courses in the same cell.
  // Expand the whole row so later rows remain aligned across columns.
  const rowOffsets = new Map()
  let extraRows = 0
  for (const row of [...rowSizes.keys()].sort((a, b) => a - b)) {
    rowOffsets.set(row, extraRows)
    extraRows += rowSizes.get(row) - 1
  }

  cells.clear()
  const nodes = source.map((node) => {
    const key = `${node.row}:${node.column}`
    const slot = cells.get(key) || 0
    cells.set(key, slot + 1)
    return {
      ...node,
      x: 56 + (node.column - 1) * 300,
      y: 76 + (node.row - 1 + rowOffsets.get(node.row) + slot) * (props.student ? 280 : 220),
      width: 220,
      height: props.student ? 208 : 148,
    }
  })
  const byKey = new Map(nodes.map((node) => [node.key, node]))
  const groups = (data.value?.groups || [])
    .map((group) => {
      const members = group.members.map((key) => byKey.get(key)).filter(Boolean)
      if (!members.length) return null
      const padding = group.subgroup ? 10 : 22
      const x = Math.min(...members.map((node) => node.x)) - padding
      const y = Math.min(...members.map((node) => node.y)) - (group.subgroup ? 26 : 52)
      return {
        ...group,
        x,
        y,
        width: Math.max(...members.map((node) => node.x + node.width)) - x + padding,
        height: Math.max(...members.map((node) => node.y + node.height)) - y + padding,
      }
    })
    .filter(Boolean)
    .sort((a, b) => Number(a.subgroup) - Number(b.subgroup))
  for (const group of groups) byKey.set(group.key, group)
  const edges = (data.value?.edges || [])
    .map((edge) => {
      const from = byKey.get(edge.from)
      const to = byKey.get(edge.to)
      if (!from || !to) return null
      const dx = to.x + to.width / 2 - from.x - from.width / 2
      const dy = to.y + to.height / 2 - from.y - from.height / 2
      const horizontal = Math.abs(dx) >= Math.abs(dy)
      const x1 = horizontal ? from.x + (dx >= 0 ? from.width : 0) : from.x + from.width / 2
      const y1 = horizontal ? from.y + from.height / 2 : from.y + (dy >= 0 ? from.height : 0)
      const x2 = horizontal ? to.x + (dx >= 0 ? 0 : to.width) : to.x + to.width / 2
      const y2 = horizontal ? to.y + to.height / 2 : to.y + (dy >= 0 ? 0 : to.height)
      const middle = horizontal ? (x1 + x2) / 2 : (y1 + y2) / 2
      const path = horizontal
        ? `M ${x1} ${y1} H ${middle} V ${y2} H ${x2}`
        : `M ${x1} ${y1} V ${middle} H ${x2} V ${y2}`
      return { ...edge, path }
    })
    .filter(Boolean)
  return {
    nodes,
    groups,
    edges,
    width: Math.max(320, ...nodes.map((node) => node.x + node.width + 56)),
    height: Math.max(240, ...nodes.map((node) => node.y + node.height + 56)),
  }
})
function position(item) {
  return { left: `${item.x}px`, top: `${item.y}px`, width: `${item.width}px`, height: `${item.height}px` }
}
</script>

<template>
  <div class="flex min-w-0 flex-col gap-4">
    <SectionHeader
      v-if="!compact"
      :title="t('Diagram')"
      :show-student-view-button="false"
    >
      <BaseButton
        :label="t('Back')"
        :route="{ name: student ? 'GlobalReportingMyProgress' : 'AdminCareerList' }"
        icon="back"
        type="tertiary-alternative-text"
        only-icon
        size="small"
      />
      <BaseButton
        :label="t('Refresh')"
        icon="refresh"
        type="primary-text"
        only-icon
        size="small"
        :disabled="loading"
        @click="load"
      />
    </SectionHeader>
    <p
      v-if="loading"
      role="status"
    >
      {{ t("Loading...") }}
    </p>
    <Message
      v-if="error"
      severity="error"
      :closable="false"
      >{{ error }}</Message
    >
    <template v-if="data">
      <div class="flex flex-wrap items-center justify-between gap-2">
        <h2>{{ data.title }}</h2>
        <a
          v-if="student && !compact"
          :href="compactUrl"
          target="_blank"
          rel="noopener noreferrer"
          >{{ data.compactLabel }}</a
        >
      </div>
      <div
        v-if="data.links.length"
        class="flex flex-wrap gap-3"
      >
        <template
          v-for="(link, index) in data.links"
          :key="index"
        >
          <a
            v-if="link.url"
            :href="link.url"
            target="_blank"
            rel="noopener noreferrer"
            >{{ link.label }}</a
          >
          <span v-else>{{ link.label }}</span>
        </template>
      </div>
      <Message
        v-if="student && data.resultsUnavailable"
        severity="warn"
        :closable="false"
      >
        {{ t("Results") }}: {{ t("An error occurred. Please try again.") }}
      </Message>
      <Message
        v-if="data.unavailable"
        severity="warn"
        :closable="false"
      >
        {{ t("This career diagram cannot be displayed. The original data has not been changed.") }}
      </Message>
      <Message
        v-else-if="!layout.nodes.length"
        severity="info"
        :closable="false"
      >
        {{ t("No career diagram available.") }}
      </Message>
      <div
        v-else
        class="min-w-0 overflow-auto rounded-lg border border-gray-20"
        tabindex="0"
        :aria-label="t('Diagram')"
      >
        <div
          class="relative"
          :style="{ width: `${layout.width}px`, height: `${layout.height}px` }"
        >
          <div
            v-for="group in layout.groups"
            :key="group.key"
            class="pointer-events-none absolute rounded-lg border-2 p-1 text-xs font-semibold"
            :class="group.subgroup ? 'border-dashed border-gray-50' : 'border-gray-30'"
            :style="position(group)"
          >
            {{ group.label }}
          </div>
          <svg
            class="pointer-events-none absolute inset-0"
            :width="layout.width"
            :height="layout.height"
            aria-hidden="true"
          >
            <defs>
              <marker
                id="career-diagram-arrow"
                markerWidth="10"
                markerHeight="8"
                refX="9"
                refY="4"
                orient="auto"
              >
                <path
                  d="M0 0 L9 4 L0 8 Z"
                  fill="currentColor"
                />
              </marker>
            </defs>
            <path
              v-for="edge in layout.edges"
              :key="`${edge.from}-${edge.to}`"
              :d="edge.path"
              stroke="currentColor"
              stroke-width="1.5"
              fill="none"
              marker-end="url(#career-diagram-arrow)"
            />
          </svg>
          <article
            v-for="node in layout.nodes"
            :key="node.key"
            class="absolute flex flex-col overflow-hidden rounded-lg border border-gray-30 bg-white text-gray-90"
            :style="{ ...position(node), borderColor: student ? node.borderColor : undefined }"
          >
            <div
              class="shrink-0 border-b border-gray-20 p-2 font-semibold"
              :style="{
                borderTopWidth: '4px',
                borderTopColor: node.color || undefined,
                backgroundColor: student ? node.backgroundColor : undefined,
                color: student ? node.textColor : undefined,
              }"
            >
              <a
                v-if="node.url"
                :href="node.url"
                target="_blank"
                rel="noopener noreferrer"
                class="break-words"
                :style="{ color: student && node.textColor ? node.textColor : undefined }"
                >{{ node.title || node.id }}</a
              >
              <span
                v-else
                class="break-words"
                >{{ node.title || node.id }}</span
              >
            </div>
            <div class="min-h-0 flex-1 overflow-auto p-2 text-sm">
              <p class="whitespace-pre-wrap break-words">{{ node.notes }}</p>
              <p class="text-right">[{{ node.id }}]</p>
              <template v-if="student && node.results?.length">
                <details
                  v-for="result in node.results"
                  :key="result.id"
                  class="mt-1 border-t border-gray-20 pt-1"
                >
                  <summary class="cursor-pointer break-words">
                    <BaseIcon
                      :icon="resultIcons[result.icon]"
                      size="small"
                      :style="{ color: result.iconColor || undefined }"
                    />
                    <span class="sr-only">{{ t(resultLabels[result.icon]) }}</span>
                    {{ result.score || result.id }}
                  </summary>
                  <div class="space-y-1 break-words whitespace-pre-wrap">
                    <p v-if="result.description">{{ result.description }}</p>
                    <p v-if="result.period">{{ result.period }}</p>
                    <p v-if="result.teacher">{{ result.teacherText || t("Teacher") }}: {{ result.teacher }}</p>
                    <p v-if="result.score">{{ result.scoreText || t("Score") }}: {{ result.score }}</p>
                    <p v-if="result.info">{{ result.info }}</p>
                  </div>
                </details>
              </template>
            </div>
          </article>
        </div>
      </div>
      <Message
        v-for="(item, index) in student ? data.footer : []"
        :key="index"
        :severity="item.severity"
        :closable="false"
      >
        <h3>{{ item.title }}</h3>
        <!-- The server uses the same HTML sanitizer as the legacy diagram footer. -->
        <div v-html="sanitizeHtmlWithSafeLinks(item.html)" />
      </Message>
    </template>
  </div>
</template>
