<template>
  <BaseDialog
    :is-visible="true"
    :title="report.title"
    header-icon="format-list-bulleted"
    :close-label="t('Cancel')"
    @update:is-visible="(visible) => !visible && emit('close')"
  >
    <div class="space-y-5 pt-3">
      <BaseSelect
        id="report-course-context-select"
        v-model="course"
        name="course_context"
        :label="t('Course')"
        :options="courses"
        filter
      />
      <p v-if="!courses.length">{{ t("No results available") }}</p>
      <template v-for="key in requirements" :key="key">
        <BaseSelect
          :id="'report-' + key + '-context-select'"
          v-model="values[key]"
          :name="key + '_id'"
          :label="t(labels[key])"
          :options="options[key] || []"
          :disabled="!options[key]?.length"
          :is-loading="status[key] === 'loading'"
          filter
        />
        <p v-if="status[key] === 'error'" role="alert">{{ t("An error occurred.") }}</p>
        <p v-else-if="status[key] === 'empty'" role="status">{{ t("No results available") }}</p>
      </template>
      <div class="flex justify-end">
        <BaseButton :label="t('Open')" icon="check" type="primary" :disabled="!ready" @click="openReport" />
      </div>
    </div>
  </BaseDialog>
</template>

<script setup>
import { computed, reactive, ref, watch } from "vue"
import { useI18n } from "vue-i18n"
import BaseDialog from "../../components/basecomponents/BaseDialog.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import { MAX_ITEMS_PER_PAGE } from "../../services/baseService"

const props = defineProps({
  report: { type: Object, required: true },
  contexts: { type: Array, required: true },
  preferred: { type: String, default: "" },
})
const emit = defineEmits(["close"])
const { t } = useI18n()
const labels = { user: "User", exercise: "Exercise", learning_path: "Learning path", attempt: "Attempt" }
const requirements = props.report.context_requirements || []
const courses = computed(() => props.contexts.map((row) => ({
  value: row.course_id + ":" + row.session_id,
  label: row.session_id ? row.title + " — " + row.session_name : row.title,
  row,
})))
const course = ref(courses.value.some((item) => item.value === props.preferred) ? props.preferred : "")
const context = computed(() => courses.value.find((item) => item.value === course.value)?.row)
const values = reactive({})
const options = reactive({})
const status = reactive({})
const ready = computed(() => Boolean(context.value) && requirements.every((key) =>
  options[key]?.some((item) => item.value === values[key]),
))

async function load(key, row, signal) {
  const params = new URLSearchParams({ cid: row.course_id, sid: row.session_id, gid: 0 })
  let path
  if (key === "user") {
    path = "course-reporting/learners"
    params.set("itemsPerPage", String(MAX_ITEMS_PER_PAGE))
  } else if (key === "exercise") {
    path = "exercise/list"
  } else if (key === "attempt") {
    path = "exercise/runtime/" + values.exercise + "/attempts"
  } else {
    if (!row.resource_node_id) throw new Error("Missing course node")
    path = "learning_paths"
    params.set("resourceNode.parent", row.resource_node_id)
  }

  const items = []
  let page = 1
  while (true) {
    if (key === "user") params.set("page", page++)
    const response = await fetch("/api/" + path + "?" + params, { signal, headers: { Accept: "application/json" } })
    if (!response.ok) throw new Error("Cannot load report context")
    const data = await response.json()
    const batch = Array.isArray(data) ? data : data.items ?? data.attempts ?? data.member ?? data["hydra:member"]
    if (!Array.isArray(batch)) throw new Error("Invalid report context")
    items.push(...batch)
    if (key !== "user" || !batch.length || !(items.length < data.total)) break
  }

  return items.map((item) => {
    if (key === "attempt") {
      const name = item.fullName || item.username || "#" + item.userId
      return { value: Number(item.attemptId), label: ["#" + item.attemptId, name, item.completedAt || item.startedAt].filter(Boolean).join(" — ") }
    }
    const value = Number(key === "user" ? item.id : item.iid)
    const name = item.fullName || [item.firstname, item.lastname].filter(Boolean).join(" ") || item.username
    return { value, label: (key === "user" ? name : item.title) || "#" + value }
  }).filter((item) => Number.isSafeInteger(item.value) && item.value > 0)
}

for (const key of requirements) {
  watch(
    [context, () => key === "attempt" ? values.exercise : null],
    async ([row, exercise], previous, onCleanup) => {
      values[key] = null
      options[key] = []
      status[key] = ""
      if (!row || (key === "attempt" && !exercise)) return
      const controller = new AbortController()
      onCleanup(() => controller.abort())
      status[key] = "loading"
      try {
        const result = await load(key, row, controller.signal)
        if (controller.signal.aborted) return
        options[key] = result
        status[key] = result.length ? "" : "empty"
      } catch {
        if (!controller.signal.aborted) status[key] = "error"
      }
    },
    { immediate: true },
  )
}

function openReport() {
  if (!ready.value) return
  const params = new URLSearchParams({ id: props.report.id, course_context: course.value })
  for (const key of requirements) params.set(key + "_id", values[key])
  window.location.assign("/main/admin/report.php?" + params)
}
</script>
