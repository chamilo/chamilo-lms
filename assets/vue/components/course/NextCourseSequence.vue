<template>
  <div
    v-if="sequenceList.length"
    class="mt-6"
  >
    <SectionHeader
      :show-student-view-button="false"
      :title="t('Dependencies')"
      size="3"
    />

    <div
      v-for="(item, index) in sequenceList"
      :key="index"
      class="mb-8"
    >
      <h4 class="text-base font-medium text-gray-90 mb-4">
        {{ item.name }}
      </h4>

      <div class="flex items-center justify-center flex-wrap gap-8 relative">
        <template
          v-for="(course, cid, idx) in item.dependents"
          :key="cid"
        >
          <div class="flex flex-col items-center text-center relative">
            <i class="mdi mdi-book-open-page-variant text-5xl text-primary"></i>

            <p class="mt-2 text-sm font-semibold">
              <span
                v-if="course.status"
                class="text-primary cursor-pointer hover:underline"
                @click="goToCourse(course.id)"
              >
                {{ course.name }}
              </span>

              <span
                v-else
                :title="t('This course is locked. You must complete the prerequisite(s) first.')"
                class="text-gray-50 cursor-not-allowed"
              >
                {{ course.name }}
              </span>
            </p>

            <BaseTag
              :label="course.status ? t('Complete') : t('Incomplete')"
              :type="course.status ? 'success' : 'danger'"
              class="mt-1"
            />

            <div
              v-if="idx < Object.keys(item.dependents).length - 1"
              class="absolute end-[-40px] top-6 w-10 border-t-2 border-gray-25"
            ></div>
          </div>
        </template>
      </div>
    </div>

    <div
      v-if="graphUrl"
      class="mt-6 text-center"
    >
      <img
        :src="graphUrl"
        :alt="$t('Graph Dependency Tree')"
        class="mx-auto max-w-full rounded-md"
      />
    </div>
  </div>
</template>

<script setup>
import { onMounted, ref } from "vue"
import { useI18n } from "vue-i18n"
import { useCidReqStore } from "../../store/cidReq"
import BaseTag from "../basecomponents/BaseTag.vue"
import SectionHeader from "../layout/SectionHeader.vue"
import courseService from "../../services/courseService"
import { storeToRefs } from "pinia"

const { t } = useI18n()
const cidReqStore = useCidReqStore()
const { course, session } = storeToRefs(cidReqStore)

const graphUrl = ref(null)
const sequenceList = ref([])

onMounted(async () => {
  try {
    const { sequenceList: list, graph } = await courseService.getNextCourse(
      course.value.id,
      session.value?.id || 0,
      true,
    )
    sequenceList.value = list || []
    graphUrl.value = graph || null
  } catch (e) {
    console.warn("No sequence data available", e)
  }
})

function goToCourse(courseId) {
  window.location.href = `/course/${courseId}/home?sid=${session.value?.id || 0}`
}
</script>
