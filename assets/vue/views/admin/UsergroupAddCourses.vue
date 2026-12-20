<script setup>
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseMessage from "../../components/basecomponents/BaseMessage.vue"
import { ref, computed, onMounted } from "vue"
import { useRoute, useRouter } from "vue-router"
import { useI18n } from "vue-i18n"
import usergroupAdminService from "../../services/usergroupAdminService"
import SectionHeader from "../../components/layout/SectionHeader.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const groupId = computed(() => Number(route.params.id))

const groupTitle = ref("")
const allCourses = ref([])
const selectedIds = ref(new Set())
const keyword = ref("")
const isLoading = ref(false)
const isSaving = ref(false)
const errorMessage = ref("")

const coursesInGroup = computed(() => allCourses.value.filter((c) => selectedIds.value.has(c.id)))

const coursesNotInGroup = computed(() => {
  const kw = keyword.value.trim().toLowerCase()
  return allCourses.value.filter((c) => {
    if (selectedIds.value.has(c.id)) return false
    if (kw && !c.label.toLowerCase().includes(kw)) return false
    return true
  })
})

async function loadData() {
  isLoading.value = true
  errorMessage.value = ""
  try {
    const data = await usergroupAdminService.getCoursesData(groupId.value)
    groupTitle.value = data.groupTitle
    const merged = [...data.coursesInGroup, ...data.coursesNotInGroup].sort((a, b) => a.label.localeCompare(b.label))
    allCourses.value = merged
    selectedIds.value = new Set(data.coursesInGroup.map((c) => c.id))
  } catch {
    errorMessage.value = t("An error occurred. Please try again.")
  } finally {
    isLoading.value = false
  }
}

function moveToGroup(course) {
  selectedIds.value = new Set([...selectedIds.value, course.id])
}

function moveFromGroup(course) {
  const next = new Set(selectedIds.value)
  next.delete(course.id)
  selectedIds.value = next
}

function moveAllToGroup() {
  selectedIds.value = new Set([...selectedIds.value, ...coursesNotInGroup.value.map((c) => c.id)])
}

function moveAllFromGroup() {
  selectedIds.value = new Set()
}

async function save() {
  isSaving.value = true
  errorMessage.value = ""
  try {
    const formData = new FormData()
    selectedIds.value.forEach((id) => formData.append("courseIds[]", String(id)))
    await usergroupAdminService.saveCourses(groupId.value, formData)
    await router.push({ name: "AdminUsergroupList" })
  } catch {
    errorMessage.value = t("An error occurred. Please try again.")
    isSaving.value = false
  }
}

onMounted(() => {
  loadData()
})
</script>

<template>
  <div class="flex flex-col gap-8">
    <SectionHeader :title="t('Subscribe class to courses')">
      <BaseButton
        :label="t('Back')"
        icon="back"
        type="tertiary-alternative"
        :route="{ name: 'AdminUsergroupList' }"
      />
    </SectionHeader>

    <div
      v-if="groupTitle"
      class="text-xl font-semibold text-gray-90"
    >
      {{ t("Subscribe class to courses") }}: {{ groupTitle }}
    </div>

    <BaseMessage
      v-if="errorMessage"
      type="danger"
      variant="light"
    >
      {{ errorMessage }}
    </BaseMessage>

    <div class="max-w-md">
      <BaseInputText
        id="usergroup-course-keyword"
        v-model="keyword"
        :help-text="t('Search by title or code')"
        :label="t('Search')"
        name="keyword"
      />
    </div>

    <div
      v-if="isLoading"
      class="text-gray-90 text-sm"
    >
      {{ t("Loading") }}...
    </div>
    <div
      v-else
      class="flex flex-col md:flex-row gap-6 items-start"
    >
      <div class="flex-1 flex flex-col gap-2">
        <div class="font-medium text-gray-90">{{ t("Courses on the platform") }}</div>
        <div class="border border-gray-25 rounded overflow-y-auto h-80 bg-white">
          <ul class="divide-y divide-gray-20">
            <li
              v-for="course in coursesNotInGroup"
              :key="course.id"
              class="flex items-center justify-between px-3 py-1.5 text-sm hover:bg-gray-10 cursor-pointer"
              @dblclick="moveToGroup(course)"
            >
              <span>{{ course.label }}</span>
              <BaseButton
                :label="t('Add')"
                icon="chevron-right"
                only-icon
                size="small"
                type="success-text"
                @click="moveToGroup(course)"
              />
            </li>
          </ul>
        </div>
        <div class="text-xs text-gray-90">
          {{ t("{0} courses", [coursesNotInGroup.length]) }}
        </div>
      </div>

      <div class="flex flex-col items-center justify-center gap-4 mt-8">
        <BaseButton
          :label="t('Add all')"
          icon="chevron-double-right"
          only-icon
          type="success"
          @click="moveAllToGroup"
        />
        <BaseButton
          :label="t('Remove all')"
          icon="chevron-double-left"
          only-icon
          type="danger"
          @click="moveAllFromGroup"
        />
      </div>

      <div class="flex-1 flex flex-col gap-2">
        <div class="font-medium text-gray-90">{{ t("Courses in group") }}</div>
        <div class="border border-gray-25 rounded overflow-y-auto h-80 bg-white">
          <ul class="divide-y divide-gray-20">
            <li
              v-for="course in coursesInGroup"
              :key="course.id"
              class="flex items-center justify-between px-3 py-1.5 text-sm hover:bg-gray-10 cursor-pointer"
              @dblclick="moveFromGroup(course)"
            >
              <BaseButton
                :label="t('Remove')"
                icon="chevron-left"
                only-icon
                size="small"
                type="danger-text"
                @click="moveFromGroup(course)"
              />
              <span>{{ course.label }}</span>
            </li>
          </ul>
        </div>
        <div class="text-xs text-gray-90">
          {{ t("{0} courses", [coursesInGroup.length]) }}
        </div>
      </div>
    </div>

    <div class="flex gap-4 mt-4">
      <BaseButton
        :label="t('Subscribe class to courses')"
        icon="courses"
        type="success"
        :disabled="isSaving"
        @click="save"
      />
      <BaseButton
        :label="t('Cancel')"
        icon="back"
        type="tertiary-alternative"
        :route="{ name: 'AdminUsergroupList' }"
      />
    </div>
  </div>
</template>
