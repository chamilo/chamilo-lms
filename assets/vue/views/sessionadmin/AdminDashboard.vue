<template>
  <div class="p-6">
    <h1 class="text-2xl font-bold mb-2">{{ t("Available courses in this URL") }}</h1>
    <p class="text-gray-600 mb-6">
      {{ t("In this section, when clicking on 'Register student' for a course, you will be asked to select the user on the next page. When validated, it will create a new session with the selected course and user, and send a subscription notification to the user.") }}
    </p>

    <div class="flex flex-wrap justify-between items-center mb-4 gap-4">
      <p>
        <strong>{{ t("Matching courses") }}:</strong> {{ filteredCourses.length }} / {{ courses.length }}
      </p>
      <BaseButton
        :label="showSearch ? t('Hide search') : t('Advanced search')"
        icon="filter"
        type="tertiary-alternative"
        @click="showSearch = !showSearch"
      />
    </div>

    <div
      v-if="showSearch"
      class="flex flex-wrap gap-4 items-end p-4 border border-gray-300 rounded bg-white mb-6 [&_.field]:mb-0"
    >
      <div class="flex-1 min-w-64">
        <BaseInputText
          id="dashboard_search_title"
          v-model="searchTitle"
          :label="t('Search by title')"
          class="w-full"
          name="search_title"
        />
      </div>
      <div class="w-72 [&_.p-select]:w-full">
        <BaseSelect
          id="dashboard_search_category"
          v-model="selectedCategory"
          :label="t('Category')"
          :options="categoryOptions"
          :placeholder="t('All categories')"
          allow-clear
          filter
          name="search_category"
          option-label="title"
          option-value="id"
        />
      </div>
    </div>

    <div v-if="loading" class="text-gray-500">
      {{ t("Loading courses") }}
    </div>

    <div v-else-if="courses.length === 0" class="text-gray-500">
      {{ t("No courses available") }}
    </div>

    <div
      v-else-if="filteredCourses.length === 0"
      class="text-gray-500"
    >
      {{ t("No results found") }}
    </div>

    <div v-else class="grid grid-cols-1 sm:grid-cols-2 lg:grid-cols-3 xl:grid-cols-4 2xl:grid-cols-4 gap-6">
      <AdminCourseCard
        v-for="course in filteredCourses"
        :key="course.id"
        :course="course"
        @favorite-toggled="onFavoriteToggled"
      />
    </div>
  </div>
</template>

<script setup>
import { computed, ref, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import AdminCourseCard from "../../components/course/AdminCourseCard.vue"
import BaseButton from "../../components/basecomponents/BaseButton.vue"
import BaseInputText from "../../components/basecomponents/BaseInputText.vue"
import BaseSelect from "../../components/basecomponents/BaseSelect.vue"
import courseService from "../../services/courseService"
import * as userRelCourseVoteService from "../../services/userRelCourseVoteService"
import { useSecurityStore } from "../../store/securityStore"

const { t } = useI18n()
const courses = ref([])
const loading = ref(true)
const securityStore = useSecurityStore()

const showSearch = ref(true)
const searchTitle = ref("")
const selectedCategory = ref(null)

// Lowercase and strip diacritics, so "cari" matches "Cariste" and "eleve" matches "Élève".
function normalizeText(value) {
  return String(value ?? "")
    .normalize("NFD")
    .replace(/[\u0300-\u036f]/g, "")
    .toLowerCase()
    .trim()
}

// Every category of the courses and every parent above them, labelled with its path
// ("Parent / Child"): sorting by path keeps each sub-category right under its parent.
const categoryOptions = computed(() => {
  const byId = new Map()

  courses.value.forEach((course) => {
    ;(course.categories ?? []).forEach((category) => {
      const chain = [...(category.ancestors ?? []), category]

      chain.forEach((node, index) => {
        if (!byId.has(node.id)) {
          const path = chain
            .slice(0, index + 1)
            .map((item) => item.title)
            .join(" / ")
          byId.set(node.id, { id: node.id, title: path })
        }
      })
    })
  })

  return [...byId.values()].sort((a, b) => a.title.localeCompare(b.title))
})

// A course belongs to the selected category when it is in that category or in any
// category below it, however deep.
function isInCategoryTree(course, categoryId) {
  return (course.categories ?? []).some(
    (category) =>
      category.id === categoryId || (category.ancestors ?? []).some((ancestor) => ancestor.id === categoryId),
  )
}

const filteredCourses = computed(() => {
  const needle = normalizeText(searchTitle.value)

  return courses.value.filter((course) => {
    if (needle && !normalizeText(course.title).includes(needle)) {
      return false
    }

    return !selectedCategory.value || isInCategoryTree(course, selectedCategory.value)
  })
})

onMounted(async () => {
  try {
    loading.value = true

    const [coursesRes, favRes] = await Promise.allSettled([
      courseService.fetchDashboardCourses(),
      userRelCourseVoteService.listFavoriteCourses(securityStore.user.id),
    ])
    if (coursesRes.status === "fulfilled") {
      const allCourses = coursesRes.value
      const favoriteIds =
        favRes.status === "fulfilled" ? new Set(favRes.value.map((iri) => parseInt(iri.split("/").pop()))) : new Set()

      courses.value = allCourses.map((c) => ({
        ...c,
        code: c.code ?? c.title,
        userVote: favoriteIds.has(c.id) ? 1 : 0,
        illustrationUrl:
          c?.illustrationUrl ||
          c?.image?.url ||
          c?.pictureUrl ||
          c?.thumbnail ||
          "/img/session_default.svg",
      }))
    }
  } catch (e) {
    console.warn("Error loading dashboard courses:", e)
  } finally {
    loading.value = false
  }
})

function onFavoriteToggled({ courseId, isFavorite }) {
  const course = courses.value.find((c) => c.id === courseId)
  if (course) course.userVote = isFavorite ? 1 : 0
}
</script>
