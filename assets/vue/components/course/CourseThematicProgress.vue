<template>
  <div
    v-if="progress && progress.enabled"
    class="mb-4"
  >
    <div class="flex flex-col md:flex-row md:items-center gap-2 md:gap-4">
      <div class="flex items-center gap-3 flex-shrink-0 min-w-[200px]">
        <div class="min-w-0">
          <p class="text-xs font-semibold truncate">
            {{ progress.title }}
          </p>

          <div class="mt-1 flex items-center gap-2">
            <div class="flex-1 h-1.5 rounded-full bg-gray-20 overflow-hidden">
              <div
                :style="{ width: progress.score || '0%' }"
                class="h-1.5 rounded-full bg-primary"
              />
            </div>

            <span class="text-[0.7rem] text-gray-90 whitespace-nowrap">
              {{ progress.score }}
            </span>
          </div>
        </div>
      </div>

      <div class="flex-1 min-w-0">
        <div class="text-[0.7rem] text-gray-90 flex flex-wrap items-center gap-x-2 gap-y-1">
          <template
            v-for="(item, index) in progress.items"
            :key="index"
          >
            <span
              v-if="index > 0"
              class="text-gray-50"
            >
              |
            </span>

            <span class="font-semibold text-gray-90">
              {{ item.type === "current" ? t("Current topic") : t("Next topic") }}:
            </span>

            <span class="font-semibold">
              {{ item.title }}
            </span>

            <span>• {{ item.startDate }}</span>

            <span v-if="item.content"> • {{ item.content }} </span>

            <span> • {{ (progress.labels?.duration || t("Duration in hours")) + ": " + item.duration }} </span>
          </template>
        </div>
      </div>

      <div
        v-if="progress.detailUrl"
        class="flex-shrink-0 md:ms-auto"
      >
        <BaseButton
          :label="progress.labels?.seeDetail || t('See detail')"
          :route="router.resolve(progress.detailUrl)"
          icon="link-external"
          size="small"
          type="primary-text"
        />
      </div>
    </div>
  </div>
</template>
<script setup>
import { ref, watch } from "vue"
import { useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import { useCidReqStore } from "../../store/cidReq"
import { storeToRefs } from "pinia"
import BaseButton from "../basecomponents/BaseButton.vue"
import courseService from "../../services/courseService"

const { t } = useI18n()
const router = useRouter()

const cidReqStore = useCidReqStore()
const { course, session } = storeToRefs(cidReqStore)

const progress = ref(null)

async function loadProgress() {
  const courseId = Number(course.value?.id || 0)
  const sessionId = Number(session.value?.id || 0)

  if (courseId <= 0) {
    progress.value = null
    return
  }

  try {
    const data = await courseService.loadThematicProgress(courseId, sessionId)
    progress.value = data && data.enabled ? data : null
  } catch (error) {
    console.error("[CourseThematicProgress] Failed to load thematic progress", error)
    progress.value = null
  }
}

watch(() => [course.value?.id, session.value?.id], loadProgress, { immediate: true })
</script>
