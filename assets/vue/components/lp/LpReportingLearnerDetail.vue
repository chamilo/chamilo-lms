<template>
  <section class="flex flex-col gap-4">
    <div>
      <SectionHeader
        :show-student-view-button="false"
        :title="`${user.firstname || ''} ${user.lastname || ''}`"
        size="3"
      >
        <BaseButton
          v-if="!report.reducedReport"
          :label="showAllAttempts ? t('Hide all attempts') : t('Show all attempts')"
          :icon="showAllAttempts ? 'fold' : 'unfold'"
          only-icon
          size="small"
          type="primary-text"
          @click="showAllAttempts = !showAllAttempts"
        />
        <BaseButton
          :label="t('Export CSV')"
          icon="file-delimited-outline"
          only-icon
          size="small"
          type="primary-text"
          @click="exportLearnerCsv"
        />
        <slot />
      </SectionHeader>
      <p class="text-body-2 text-gray-90">
        {{ user.username }}<template v-if="user.email"> · {{ user.email }}</template>
      </p>
    </div>

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
      <div class="rounded-xl border border-gray-20 p-4">
        <p class="text-sm text-gray-90">{{ t("Progress") }}</p>
        <p class="mt-1 text-2xl font-semibold">{{ formatPercentage(report.detail.progress) }}</p>
      </div>
      <div class="rounded-xl border border-gray-20 p-4">
        <p class="text-sm text-gray-90">{{ t("Score") }}</p>
        <p class="mt-1 text-2xl font-semibold">{{ formatPercentage(report.detail.score) }}</p>
      </div>
      <div
        v-if="!report.hideTime"
        class="rounded-xl border border-gray-20 p-4"
      >
        <p class="text-sm text-gray-90">{{ t("Time") }}</p>
        <p class="mt-1 text-2xl font-semibold">{{ formatDuration(report.detail.timeSeconds) }}</p>
      </div>
      <div class="rounded-xl border border-gray-20 p-4">
        <p class="text-sm text-gray-90">{{ t("Attempt") }}</p>
        <p class="mt-1 text-2xl font-semibold">{{ report.detail.lpAttempts?.length || 0 }}</p>
      </div>
    </div>

    <BaseTable
      :text-for-empty="t('No data available')"
      :total-items="detailItems.length"
      :values="detailItems"
      data-key="id"
    >
      <Column :header="t('Learning object name')">
        <template #body="{ data }">
          <div :class="levelClass(data.level)">
            <div class="font-medium text-gray-90">{{ data.title }}</div>
            <div class="text-xs text-gray-90">{{ data.type }}</div>
          </div>
        </template>
      </Column>
      <Column :header="t('Status')">
        <template #body="{ data }">
          <BaseTag
            :label="statusLabel(latestAttempt(data)?.status)"
            :type="statusType(latestAttempt(data)?.status)"
          />
        </template>
      </Column>
      <Column :header="t('Score')">
        <template #body="{ data }">
          {{ formatAttemptScore(latestAttempt(data)) }}
        </template>
      </Column>
      <Column
        v-if="!report.hideTime"
        :header="t('Time')"
      >
        <template #body="{ data }">
          {{ formatDuration(latestAttempt(data)?.timeSeconds) }}
        </template>
      </Column>
      <Column
        v-if="!report.reducedReport"
        :header="t('Details')"
      >
        <template #body="{ data }">
          <div
            v-if="visibleAttempts(data).length"
            class="flex flex-col gap-2"
          >
            <article
              v-for="attempt in visibleAttempts(data)"
              :key="attempt.itemViewId"
              class="rounded-lg border border-gray-20 p-3 text-sm"
            >
              <div class="flex flex-wrap items-center gap-x-4 gap-y-1">
                <strong>{{ t("Attempt") }} {{ attempt.lpAttempt }}.{{ attempt.itemAttempt }}</strong>
                <span>{{ statusLabel(attempt.status) }}</span>
                <span>{{ formatAttemptScore(attempt) }}</span>
                <span v-if="!report.hideTime">{{ formatDuration(attempt.timeSeconds) }}</span>
                <span>{{ formatDate(attempt.startTime) }}</span>
                <BaseButton
                  v-if="attempt.exerciseResultUrl"
                  :label="t('Result')"
                  :to-url="attempt.exerciseResultUrl"
                  icon="information"
                  only-icon
                  size="small"
                  type="primary-text"
                />
                <BaseButton
                  v-if="attempt.pdfUrl"
                  :label="t('Export to PDF')"
                  :to-url="attempt.pdfUrl"
                  icon="file-pdf"
                  only-icon
                  size="small"
                  type="primary-text"
                />
              </div>

              <details
                v-if="attempt.interactions?.length"
                class="mt-3"
              >
                <summary class="cursor-pointer font-semibold text-gray-90">{{ t("Interaction") }}</summary>
                <div class="mt-2 overflow-x-auto">
                  <table class="w-full text-start text-xs">
                    <thead>
                      <tr class="border-b border-gray-20">
                        <th class="p-2">{{ t("ID") }}</th>
                        <th class="p-2">{{ t("Type") }}</th>
                        <th class="p-2">{{ t("Learner answers") }}</th>
                        <th class="p-2">{{ t("Result") }}</th>
                        <th class="p-2">{{ t("Duration") }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr
                        v-for="interaction in attempt.interactions"
                        :key="`${attempt.itemViewId}-${interaction.order}`"
                        class="border-b border-gray-10"
                      >
                        <td class="p-2">{{ interaction.id }}</td>
                        <td class="p-2">{{ interaction.type }}</td>
                        <td class="p-2">{{ interaction.response }}</td>
                        <td class="p-2">{{ interaction.result }}</td>
                        <td class="p-2">{{ interaction.latency || interaction.time || "-" }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </details>

              <details
                v-if="attempt.objectives?.length"
                class="mt-3"
              >
                <summary class="cursor-pointer font-semibold text-gray-90">{{ t("Objectives") }}</summary>
                <div class="mt-2 overflow-x-auto">
                  <table class="w-full text-start text-xs">
                    <thead>
                      <tr class="border-b border-gray-20">
                        <th class="p-2">{{ t("ID") }}</th>
                        <th class="p-2">{{ t("Status") }}</th>
                        <th class="p-2">{{ t("Score") }}</th>
                      </tr>
                    </thead>
                    <tbody>
                      <tr
                        v-for="objective in attempt.objectives"
                        :key="`${attempt.itemViewId}-${objective.order}`"
                        class="border-b border-gray-10"
                      >
                        <td class="p-2">{{ objective.id }}</td>
                        <td class="p-2">{{ objective.status }}</td>
                        <td class="p-2">{{ objective.score }}/{{ objective.maxScore }}</td>
                      </tr>
                    </tbody>
                  </table>
                </div>
              </details>
            </article>
          </div>
          <span v-else>-</span>
        </template>
      </Column>
    </BaseTable>
  </section>
</template>

<script setup>
import { computed, ref } from "vue"
import { useI18n } from "vue-i18n"
import Column from "primevue/column"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseTable from "../basecomponents/BaseTable.vue"
import BaseTag from "../basecomponents/BaseTag.vue"
import SectionHeader from "../layout/SectionHeader.vue"
import { formatDate, formatDuration, formatPercentage } from "../../composables/lp/reportingFormat"

// The attempts of a learner in a learning path. The slot adds buttons to its header.
const props = defineProps({
  report: { type: Object, required: true },
})

const { t } = useI18n()
const showAllAttempts = ref(false)
const user = computed(() => props.report.detail.user)
const detailItems = computed(() => props.report.detail.items || [])

function formatAttemptScore(attempt) {
  const score = Number(attempt?.score || 0)
  const maxScore = Number(attempt?.maxScore || 0)

  if (maxScore > 0) {
    return `${score}/${maxScore} (${formatPercentage((score * 100) / maxScore)})`
  }

  return score ? String(score) : "-"
}

function statusLabel(status) {
  const normalized = String(status || "not attempted")
    .trim()
    .toLowerCase()
  const labels = {
    browsed: "Browsed",
    completed: "Completed",
    failed: "Failed",
    incomplete: "Incomplete",
    passed: "Passed",
    "not attempted": "Not attempted",
  }

  return t(labels[normalized] || status || "Not attempted")
}

/**
 * Returns the BaseTag type of an attempt status.
 *
 * @param {string} status
 * @returns {string}
 */
function statusType(status) {
  const normalized = String(status || "").toLowerCase()
  if (["completed", "passed"].includes(normalized)) {
    return "success"
  }
  if ("failed" === normalized) {
    return "danger"
  }
  if ("browsed" === normalized) {
    return "info"
  }

  return "neutral"
}

function levelClass(level) {
  const classes = ["ps-0", "ps-4", "ps-8", "ps-12", "ps-16", "ps-20"]

  return classes[Math.min(Math.max(Number(level || 0), 0), classes.length - 1)]
}

function latestAttempt(item) {
  const attempts = item?.attempts || []

  return attempts.length ? attempts[attempts.length - 1] : null
}

function visibleAttempts(item) {
  const attempts = item?.attempts || []
  if (showAllAttempts.value || attempts.length <= 1) {
    return attempts
  }

  return attempts.slice(-1)
}

function csvCell(value) {
  const text = String(value ?? "")

  return `"${text.replaceAll('"', '""')}"`
}

function downloadCsv(filename, rows) {
  const content = `\ufeff${rows.map((row) => row.map(csvCell).join(",")).join("\n")}`
  const blob = new Blob([content], { type: "text/csv;charset=utf-8" })
  const url = URL.createObjectURL(blob)
  const link = document.createElement("a")
  link.href = url
  link.download = filename
  document.body.appendChild(link)
  link.click()
  link.remove()
  URL.revokeObjectURL(url)
}

function exportLearnerCsv() {
  if (!props.report.detail?.user) {
    return
  }

  const rows = [
    [t("Learning object name"), t("Type"), t("Attempt"), t("Status"), t("Score"), t("Time"), t("Start date")],
  ]

  for (const item of detailItems.value) {
    if (!(item.attempts || []).length) {
      rows.push([item.title, item.type, "-", statusLabel("not attempted"), "-", "00:00:00", "-"])
      continue
    }

    for (const attempt of item.attempts) {
      rows.push([
        item.title,
        item.type,
        `${attempt.lpAttempt}.${attempt.itemAttempt}`,
        statusLabel(attempt.status),
        formatAttemptScore(attempt),
        formatDuration(attempt.timeSeconds),
        formatDate(attempt.startTime),
      ])
    }
  }

  downloadCsv(`learning-path-${props.report.lpId}-learner-${props.report.detail.user.id}.csv`, rows)
}
</script>
