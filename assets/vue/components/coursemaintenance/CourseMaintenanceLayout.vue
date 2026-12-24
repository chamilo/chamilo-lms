<template>
  <div class="space-y-6">
    <div>
      <SectionHeader
        id="page_title"
        :title="t('Course maintenance')"
      />
      <p>{{ t("Manage backups, restore, copy, recycle and delete course data.") }}</p>
      <p
        v-if="course"
        class="text-caption"
      >
        {{ course.title }} ({{ course.code }})
      </p>
    </div>

    <BaseRouteTabs
      :selected-tab="selectedTab"
      :tabs="tabs"
    />

    <router-view :key="$route.fullPath" />
  </div>
</template>

<script setup>
import { computed, onMounted } from "vue"
import { useI18n } from "vue-i18n"
import { useRoute, useRouter } from "vue-router"
import { storeToRefs } from "pinia"
import { useCidReqStore } from "../../store/cidReq"
import { useSecurityStore } from "../../store/securityStore"
import { usePlatformConfig } from "../../store/platformConfig"
import BaseRouteTabs from "../basecomponents/BaseRouteTabs.vue"
import SectionHeader from "../layout/SectionHeader.vue"

const { t } = useI18n()
const route = useRoute()
const router = useRouter()

const node = Number(route.params.node)

const cidReq = useCidReqStore()
const { course, session, group } = storeToRefs(cidReq)

const securityStore = useSecurityStore()
const platformConfigStore = usePlatformConfig()

// Same gates as the route guards in router/coursemaintenance.js.
const isTeacher = computed(() => securityStore.isCurrentCourseTeacher)
const canCopyToSession = computed(
  () =>
    Number(route.query.sid || 0) > 0 &&
    securityStore.isCurrentCourseSessionTeacher &&
    "true" === platformConfigStore.getSetting("session.allow_session_course_copy_for_teachers"),
)

/** Build tab links preserving query context */
function tabTo(name) {
  return {
    name,
    params: { node },
    query: route.query,
  }
}

const availableTabs = computed(() =>
  [
    { name: "CMImportBackup", title: t("Import backup"), icon: "mdi-archive-arrow-up", visible: isTeacher.value },
    { name: "CMCreateBackup", title: t("Create a backup"), icon: "mdi-content-save", visible: isTeacher.value },
    { name: "CMCopyCourse", title: t("Copy course"), icon: "mdi-text-box-plus", visible: isTeacher.value },
    {
      name: "CMSessionCopy",
      title: t("Copy from course in session to another session"),
      icon: "mdi-text-box-plus",
      visible: canCopyToSession.value,
    },
    { name: "CMCc13", title: "IMS CC 1.3", icon: "mdi-package-variant-closed", visible: isTeacher.value },
    { name: "CMHistory", title: t("Version history"), icon: "mdi-history", visible: isTeacher.value },
    { name: "CMRecycle", title: t("Recycle course"), icon: "mdi-recycle", visible: isTeacher.value },
    {
      name: "CMDelete",
      title: t("Completely delete this course"),
      icon: "mdi-delete-forever",
      visible: isTeacher.value,
    },
  ].filter((tab) => tab.visible),
)
const tabs = computed(() => availableTabs.value.map(({ name, title, icon }) => ({ title, icon, to: tabTo(name) })))
const selectedTab = computed(() => availableTabs.value.findIndex((tab) => route.name === tab.name))

/** Optionally ensure query context if missing but store knows it */
onMounted(() => {
  const q = { ...route.query }
  let changed = false
  const ensureNum = (val) => (val === null || val === undefined ? null : Number(val))

  const storeCid = ensureNum(course?.value?.id)
  const storeSid = ensureNum(session?.value?.id)
  const storeGid = ensureNum(group?.value?.id)

  if (!q.cid && storeCid) {
    q.cid = String(storeCid)
    changed = true
  }
  if (!q.sid && storeSid) {
    q.sid = String(storeSid)
    changed = true
  }
  if (!q.gid && storeGid) {
    q.gid = String(storeGid)
    changed = true
  }

  if (changed) {
    router.replace({ name: route.name, params: route.params, query: q })
  }
})
</script>
