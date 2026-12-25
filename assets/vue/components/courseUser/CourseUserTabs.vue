<template>
  <BaseRouteTabs
    :selected-tab="tabs.findIndex((tab) => active === tab.key)"
    :tabs="tabs"
  />
</template>

<script setup>
/**
 * Tabs of the "Users" tool: learners, teachers, groups and classes of the course.
 */
import { computed } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute } from "vue-router"
import BaseRouteTabs from "../basecomponents/BaseRouteTabs.vue"
import { useRouteCourseContext } from "../../composables/useRouteCourseContext"

const STUDENT = 5
const TEACHER = 1

const props = defineProps({
  active: {
    type: String,
    required: true,
    validator: (value) => ["learners", "teachers", "groups", "classes"].includes(value),
  },
  // Route of the first two tabs: the list of users or the subscription page.
  userRouteName: {
    type: String,
    default: "CourseUserList",
  },
  showGroups: {
    type: Boolean,
    default: true,
  },
  showClasses: {
    type: Boolean,
    default: true,
  },
})

const { t } = useI18n()
const route = useRoute()
const { contextQuery } = useRouteCourseContext()

const tabs = computed(() => {
  const build = (key, title, name, query = {}) => ({
    key,
    title,
    to: { name, params: route.params, query: { ...contextQuery.value, view: undefined, type: undefined, ...query } },
  })
  const items = [
    build("learners", t("Learners"), props.userRouteName, { type: STUDENT }),
    build("teachers", t("Teachers"), props.userRouteName, { type: TEACHER }),
  ]

  if (props.showGroups) {
    items.push(build("groups", t("Groups"), "CourseUserGroups"))
  }

  if (props.showClasses) {
    items.push(build("classes", t("Classes"), "CourseUserClasses"))
  }

  return items
})
</script>
