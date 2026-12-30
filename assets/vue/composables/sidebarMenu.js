import { useI18n } from "vue-i18n"
import { computed, ref } from "vue"
import { useSecurityStore } from "../store/securityStore"
import { usePlatformConfig } from "../store/platformConfig"
import { useEnrolledStore } from "../store/enrolledStore"
import { useRoute } from "vue-router"
import { useSocialMenuItems } from "./useSocialMenuItems"
import { useWelfareAvailability } from "./useWelfareAvailability"

const ROLE_MAP = {
  ROLE_ADMIN: "ADMIN",
  ROLE_SESSION_MANAGER: "SESSIONADMIN",
  ROLE_TEACHER: "COURSEMANAGER",
  ROLE_STUDENT_BOSS: "STUDENT_BOSS",
  ROLE_HR: "HRM",
  ROLE_DRH: "HRM",
  ROLE_INVITEE: "INVITEE",
  ROLE_STUDENT: "STUDENT",
}

// We keep this list only to support legacy array -> full replacement behavior.
// Unknown keys in JSON simply won't have any effect in the UI.
const KNOWN_MENU_TABS = [
  "campus_homepage",
  "my_courses",
  "reporting",
  "platform_administration",
  "my_agenda",
  "social",
  "videoconference",
  "diagnostics",
  "catalogue",
  "session_admin",
  "search",
  "question_manager",
  "extra_menu_from_webservice",
  "pending_assignments",
  "pending_corrections",
]

// Topbar keys (new + legacy alias)
const KNOWN_TOPBAR_TABS = [
  "topbar_certificate",
  "topbar_my_certificates",
  "topbar_my_custom_certificate",
  "topbar_skills",
]

function safeParseJson(value, warnLabel) {
  if (!value || "string" !== typeof value) return null
  try {
    return JSON.parse(value)
  } catch (e) {
    console.warn(warnLabel, e)
    return null
  }
}

function normalizeBooleanFlag(value) {
  if (typeof value === "boolean") return value
  if (typeof value === "number") return value === 1

  if (typeof value === "string") {
    const normalized = value.trim().toLowerCase()
    return ["1", "true", "yes", "on"].includes(normalized)
  }

  return false
}

function makeEmptyConfig() {
  return { menu: {}, topbar: {} }
}

/**
 * Backward compatibility for topbar keys:
 * - If legacy "topbar_certificate" exists, map it to the 2 new keys when missing.
 * - Keep a "topbar_certificate" alias when only new keys exist (so old checks still work).
 */
function normalizeTopbarKeys(topbar) {
  const out = topbar && "object" === typeof topbar ? { ...topbar } : {}

  if (Object.prototype.hasOwnProperty.call(out, "topbar_certificate")) {
    const enabled = out.topbar_certificate === true

    if (!Object.prototype.hasOwnProperty.call(out, "topbar_my_certificates")) {
      out.topbar_my_certificates = enabled
    }
    if (!Object.prototype.hasOwnProperty.call(out, "topbar_my_custom_certificate")) {
      out.topbar_my_custom_certificate = enabled
    }
  } else {
    const hasNewKeys =
      Object.prototype.hasOwnProperty.call(out, "topbar_my_certificates") ||
      Object.prototype.hasOwnProperty.call(out, "topbar_my_custom_certificate")

    if (hasNewKeys && !Object.prototype.hasOwnProperty.call(out, "topbar_certificate")) {
      out.topbar_certificate = out.topbar_my_certificates === true || out.topbar_my_custom_certificate === true
    }
  }

  return out
}

function normalizeConfigObject(obj) {
  const cfg = makeEmptyConfig()
  if (!obj || "object" !== typeof obj) return cfg

  if (obj.menu && "object" === typeof obj.menu) cfg.menu = { ...obj.menu }
  if (obj.topbar && "object" === typeof obj.topbar) cfg.topbar = normalizeTopbarKeys(obj.topbar)

  return cfg
}

// only listed tabs are enabled, all known tabs are disabled.
function configFromLegacyList(list) {
  const cfg = makeEmptyConfig()

  for (const k of KNOWN_MENU_TABS) cfg.menu[k] = false
  for (const k of KNOWN_TOPBAR_TABS) cfg.topbar[k] = false

  const arr = Array.isArray(list) ? list : []
  for (const key of arr) {
    if ("string" !== typeof key) continue

    if (KNOWN_MENU_TABS.includes(key)) {
      cfg.menu[key] = true
      continue
    }

    // enable both new entries when legacy key is present
    if ("topbar_certificate" === key) {
      cfg.topbar.topbar_certificate = true
      cfg.topbar.topbar_my_certificates = true
      cfg.topbar.topbar_my_custom_certificate = true
      continue
    }

    if (KNOWN_TOPBAR_TABS.includes(key)) {
      cfg.topbar[key] = true
    }
  }

  // Ensure mapping/alias consistency even for legacy lists
  cfg.topbar = normalizeTopbarKeys(cfg.topbar)

  return cfg
}

// Merge semantics: role config overrides default config (only for keys provided)
function mergeConfig(baseCfg, overrideCfg) {
  const out = makeEmptyConfig()

  out.menu = { ...(baseCfg?.menu || {}) }
  out.topbar = { ...(baseCfg?.topbar || {}) }

  if (overrideCfg?.menu && "object" === typeof overrideCfg.menu) {
    for (const [k, v] of Object.entries(overrideCfg.menu)) out.menu[k] = v
  }
  if (overrideCfg?.topbar && "object" === typeof overrideCfg.topbar) {
    const normalized = normalizeTopbarKeys(overrideCfg.topbar)
    for (const [k, v] of Object.entries(normalized)) out.topbar[k] = v
  }

  out.topbar = normalizeTopbarKeys(out.topbar)

  return out
}

function resolveDisplayTabsConfig(platformConfigStore, securityStore) {
  // display.show_tabs is the Chamilo 2 setting whose title is "Main menu entries".
  const showTabsRaw = platformConfigStore.getSetting("display.show_tabs")
  let defaultCfg = makeEmptyConfig()

  if (Array.isArray(showTabsRaw)) {
    defaultCfg = configFromLegacyList(showTabsRaw)
  } else if ("string" === typeof showTabsRaw && showTabsRaw.trim() !== "") {
    const parsed = safeParseJson(showTabsRaw, "[Sidebar] Invalid JSON in display.show_tabs")
    if (Array.isArray(parsed)) {
      defaultCfg = configFromLegacyList(parsed)
    } else {
      defaultCfg = normalizeConfigObject(parsed)
    }
  }

  // display.show_tabs_per_role (overrides)
  const perRoleRaw = platformConfigStore.getSetting("display.show_tabs_per_role") || ""
  const perRole = safeParseJson(perRoleRaw, "[Sidebar] Invalid JSON in display.show_tabs_per_role") || {}

  const roles = securityStore.user?.roles || []
  for (const role of roles) {
    const mappedRole = ROLE_MAP[role] || role
    let roleValue = perRole?.[mappedRole]
    if (mappedRole === "HRM") {
      roleValue = perRole?.HRM ?? perRole?.DRH
    }
    if (!roleValue) continue

    // Backward compatible:
    // - If role value is an array -> full replacement behavior (legacy)
    // - If role value is an object with menu/topbar -> override behavior (recommended)
    if (Array.isArray(roleValue)) {
      return configFromLegacyList(roleValue)
    }

    const roleCfg = normalizeConfigObject(roleValue)
    return mergeConfig(defaultCfg, roleCfg)
  }

  return defaultCfg
}

export function useSidebarMenu() {
  const { t } = useI18n()
  const route = useRoute()
  const securityStore = useSecurityStore()
  const platformConfigStore = usePlatformConfig()
  const enrolledStore = useEnrolledStore()
  const { items: socialItems } = useSocialMenuItems()
  const { available: welfareAvailable, canInvestigate: welfareCanInvestigate } = useWelfareAvailability()

  const allowSocialTool = computed(() => platformConfigStore.getSetting("social.allow_social_tool") !== "false")
  const allowSearchFeature = computed(() => platformConfigStore.getSetting("search.search_enabled") === "true")

  const displayTabs = computed(() => resolveDisplayTabsConfig(platformConfigStore, securityStore))

  const isMenuTabEnabled = (key) => displayTabs.value?.menu?.[key] === true

  const rawShowCatalogue = platformConfigStore.getSetting("catalog.show_courses_sessions")
  const showCatalogue = Number(rawShowCatalogue)
  const isAnonymous = !securityStore.isAuthenticated
  // ROLE_TEACHER covers admin and HR through the hierarchy; ROLE_SESSION_MANAGER covers session admins.
  const isPrivilegedUser = securityStore.isGranted("ROLE_TEACHER") || securityStore.isGranted("ROLE_SESSION_MANAGER")

  const buyCoursesConfig = computed(() => platformConfigStore.plugins?.buycourses || {})
  const searchCourseConfig = computed(() => platformConfigStore.plugins?.searchcourse || {})
  const rssConfig = computed(() => platformConfigStore.plugins?.rss || {})
  const dictionaryConfig = computed(() => platformConfigStore.plugins?.dictionary || {})
  const extraMenuFromWebserviceItems = ref([])
  const extraMenuFromWebserviceTitle = ref(t("Extra menu"))
  const extraMenuFromWebserviceLoaded = ref(false)
  const pluginMenuItems = ref([])
  const pluginMenuItemsLoaded = ref(false)

  const showBuyCoursesMenuItem = computed(() => {
    if (!securityStore.isAuthenticated) {
      return false
    }

    return normalizeBooleanFlag(buyCoursesConfig.value?.visibleForAuthenticatedUsers)
  })

  const buyCoursesIndexPath = computed(() => {
    return buyCoursesConfig.value?.indexPath || "/plugin/BuyCourses/index.php"
  })

  const showSearchCourseMenuItem = computed(() => {
    if (!securityStore.isAuthenticated) {
      return false
    }

    return normalizeBooleanFlag(searchCourseConfig.value?.enabled)
  })

  const searchCourseIndexPath = computed(() => {
    return searchCourseConfig.value?.indexPath || "/plugin/SearchCourse/index.php"
  })

  const searchCourseMenuTitle = computed(() => {
    return searchCourseConfig.value?.title || t("Search courses")
  })

  const showRssMenuItem = computed(() => {
    if (!securityStore.isAuthenticated) {
      return false
    }

    return normalizeBooleanFlag(rssConfig.value?.enabled)
  })

  const rssIndexPath = computed(() => {
    return rssConfig.value?.indexPath || "/plugin/Rss/index.php"
  })

  const rssMenuTitle = computed(() => {
    return rssConfig.value?.title || t("RSS feed")
  })

  const showDictionaryMenuItem = computed(() => {
    if (!securityStore.isAuthenticated) {
      return false
    }

    return normalizeBooleanFlag(dictionaryConfig.value?.enabled)
  })

  const dictionaryIndexPath = computed(() => {
    return dictionaryConfig.value?.indexPath || "/plugin/Dictionary/index.php"
  })

  const dictionaryMenuTitle = computed(() => {
    return dictionaryConfig.value?.title || t("Dictionary")
  })

  const showExtraMenuFromWebserviceMenuItem = computed(() => {
    return securityStore.isAuthenticated && isMenuTabEnabled("extra_menu_from_webservice")
  })

  const normalizeExtraMenuFromWebserviceItems = (items) => {
    if (!Array.isArray(items)) {
      return []
    }

    return items
      .filter((item) => item && typeof item.title === "string" && typeof item.url === "string")
      .map((item) => {
        const menuItem = {
          label: item.title,
          url: item.url,
          icon: item.icon ? `mdi ${item.icon}` : "mdi mdi-menu-right",
          class: "pl-4",
        }

        if (item.target === "_blank") {
          menuItem.target = "_blank"
        }

        if (Array.isArray(item.children) && item.children.length > 0) {
          const children = normalizeExtraMenuFromWebserviceItems(item.children)
          if (children.length > 0) {
            menuItem.items = children
          }
        }

        return menuItem
      })
  }

  async function loadExtraMenuFromWebserviceItems() {
    if (extraMenuFromWebserviceLoaded.value || !showExtraMenuFromWebserviceMenuItem.value) {
      return
    }

    extraMenuFromWebserviceLoaded.value = true

    try {
      const response = await fetch("/plugin/ExtraMenuFromWebservice/menu.php", {
        credentials: "same-origin",
        headers: {
          Accept: "application/json",
        },
      })

      if (!response.ok) {
        return
      }

      const data = await response.json()

      if (typeof data.title === "string" && data.title.trim()) {
        extraMenuFromWebserviceTitle.value = data.title
      }

      extraMenuFromWebserviceItems.value = data.enabled ? normalizeExtraMenuFromWebserviceItems(data.items) : []
    } catch {
      extraMenuFromWebserviceItems.value = []
    }
  }

  // Entries added by plugins through the chamilo.event.sidebar_menu_build event. The server already
  // validated them (SidebarMenuBuildEvent): label, url (a path or an http(s) URL), icon, one level of items.
  const toPluginMenuItem = (item, key, defaultIcon) => {
    const menuItem = {
      key,
      label: item.label,
      icon: `mdi ${item.icon || defaultIcon}`,
    }

    if (item.url) {
      menuItem.url = item.url
    }

    if (Array.isArray(item.items) && item.items.length > 0) {
      menuItem.items = item.items.map((child, index) => ({
        ...toPluginMenuItem(child, `${key}-${index}`, "mdi-menu-right"),
        class: "pl-4",
      }))
    }

    return menuItem
  }

  async function loadPluginMenuItems() {
    if (pluginMenuItemsLoaded.value || !securityStore.isAuthenticated) {
      return
    }

    pluginMenuItemsLoaded.value = true

    try {
      const response = await fetch("/sidebar-menu/plugin-items", {
        credentials: "same-origin",
        headers: {
          Accept: "application/json",
        },
      })

      if (!response.ok) {
        return
      }

      const data = await response.json()

      pluginMenuItems.value = Array.isArray(data.items)
        ? data.items.map((item, index) => toPluginMenuItem(item, `plugin-${index}`, "mdi-puzzle-outline"))
        : []
    } catch {
      pluginMenuItems.value = []
    }
  }

  const allowStudentCatalogue = computed(() => {
    if (isAnonymous) {
      return platformConfigStore.getSetting("catalog.course_catalog_published") !== "false"
    }

    if (isPrivilegedUser) {
      return true
    }

    if (securityStore.isStudent) {
      return platformConfigStore.getSetting("catalog.allow_students_to_browse_courses") !== "false"
    }

    return false
  })

  const isActive = (item) => {
    if (item.route) {
      return route.path === item.route || (item.route.name && route.name === item.route.name)
    } else if (item.url) {
      return window.location.pathname.startsWith(item.url)
    } else if (item.items) {
      return item.items.some((subItem) => isActive(subItem))
    }
    return false
  }

  const createMenuItem = (key, icon, label, opts = null) => {
    if (!isMenuTabEnabled(key)) return null

    const item = {
      icon: `mdi ${icon}`,
      label: t(label),
    }

    if (typeof opts === "string") {
      item.route = { name: opts }
    } else if (opts) {
      if (opts.url) item.url = opts.url
      if (opts.routeName) item.route = { name: opts.routeName }
      if (opts.subItems) item.items = opts.subItems
    }

    return item
  }

  const menuItemsBeforeMyCourse = computed(() => {
    const items = []
    items.push(createMenuItem("campus_homepage", "mdi-home", "Home", "Home"))
    return items.filter(Boolean)
  })

  // Reports across all the courses a user corrects. Off by default: each one has its own key in
  // display.show_tabs, and the role check matches what the report's endpoint accepts.
  const pendingItems = computed(() => {
    const items = []

    if (isMenuTabEnabled("pending_assignments") && securityStore.isGranted("ROLE_TEACHER")) {
      items.push({
        label: t("Pending assignments"),
        route: { name: "AssignmentPendingList" },
      })
    }

    if (isMenuTabEnabled("pending_corrections") && isPrivilegedUser) {
      items.push({
        label: t("Pending corrections"),
        route: { name: "ExercisePendingAttempts", query: { status: 6 } },
      })
    }

    return items
  })

  const menuItemMyCourse = computed(() => {
    const items = []

    if (securityStore.isAuthenticated && isMenuTabEnabled("my_courses")) {
      const defaultCourseItems = [
        {
          label: t("My courses"),
          route: { name: "MyCourses" },
        },
        {
          label: t("My sessions"),
          route: { name: "MySessions" },
        },
        ...pendingItems.value,
      ]

      if (!enrolledStore.isInitialized) {
        items.push({
          icon: "mdi mdi-book-open-page-variant",
          label: t("My courses"),
          items: defaultCourseItems,
          expanded: isActive({ items: defaultCourseItems }),
        })

        return items
      }

      const courseItems = []
      const showMyCourses = securityStore.isGranted("ROLE_ADMIN") || enrolledStore.isEnrolledInCourses

      if (showMyCourses) {
        courseItems.push({
          label: t("My courses"),
          route: { name: "MyCourses" },
        })
      }

      if (enrolledStore.isEnrolledInSessions) {
        courseItems.push({
          label: t("My sessions"),
          route: { name: "MySessions" },
        })
      }

      courseItems.push(...pendingItems.value)

      if (courseItems.length > 0) {
        items.push({
          icon: "mdi mdi-book-open-page-variant",
          label: showMyCourses ? t("My courses") : courseItems[0].label,
          items: courseItems.length > 1 ? courseItems : undefined,
          route: 1 === courseItems.length ? courseItems[0].route : undefined,
          class: courseItems.length > 0 ? courseItems[0].class : "",
          expanded: courseItems.length > 1 ? isActive({ items: courseItems }) : undefined,
        })
      }
    }

    return items
  })

  const menuItemsAfterMyCourse = computed(() => {
    const items = []
    if (securityStore.isAuthenticated && welfareAvailable.value && welfareCanInvestigate.value) {
      items.push({
        icon: "mdi mdi-shield-key-outline",
        label: t("Confidential investigations"),
        route: { name: "WelfareList", query: { view: "investigations" } },
      })
    }

    if (allowStudentCatalogue.value && isMenuTabEnabled("catalogue")) {
      if (showCatalogue === 0 || showCatalogue === 2) {
        items.push(createMenuItem("catalogue", "mdi-bookmark-multiple", "Explore more courses", "CatalogueCourses"))
      }
      if (showCatalogue > 0) {
        items.push(
          createMenuItem("catalogue", "mdi-bookmark-multiple-outline", "Sessions catalogue", "CatalogueSessions"),
        )
      }
    }

    // One entry for those who decide on requests. Learners reach their own from the user menu in the header.
    if ("true" === platformConfigStore.getSetting("workflows.session_subscription_requests_enabled")) {
      const requestsRoute =
        (securityStore.isGranted("ROLE_SESSION_MANAGER") && "SessionSubscriptionQueue") ||
        (securityStore.isStudentBoss && "SessionSubscriptionApprovals")

      if (requestsRoute) {
        items.push({
          icon: "mdi mdi-clipboard-check-outline",
          label: t("Session requests"),
          route: { name: requestsRoute },
        })
      }
    }

    if (showBuyCoursesMenuItem.value) {
      items.push({
        icon: "mdi mdi-cart-outline",
        label: t("Shop"),
        url: buyCoursesIndexPath.value,
      })
    }

    if (showSearchCourseMenuItem.value) {
      items.push({
        icon: "mdi mdi-book-search-outline",
        label: searchCourseMenuTitle.value,
        url: searchCourseIndexPath.value,
      })
    }

    if (showDictionaryMenuItem.value) {
      items.push({
        icon: "mdi mdi-book-open-page-variant-outline",
        label: dictionaryMenuTitle.value,
        url: dictionaryIndexPath.value,
      })
    }

    if (showRssMenuItem.value) {
      items.push({
        icon: "mdi mdi-rss",
        label: rssMenuTitle.value,
        url: rssIndexPath.value,
      })
    }

    if (showExtraMenuFromWebserviceMenuItem.value && extraMenuFromWebserviceItems.value.length > 0) {
      items.push({
        icon: "mdi mdi-menu-open",
        label: extraMenuFromWebserviceTitle.value,
        items: extraMenuFromWebserviceItems.value,
        expanded: isActive({ items: extraMenuFromWebserviceItems.value }),
      })
    }

    for (const pluginItem of pluginMenuItems.value) {
      items.push(pluginItem.items ? { ...pluginItem, expanded: isActive(pluginItem) } : pluginItem)
    }

    items.push(createMenuItem("my_agenda", "mdi-calendar-text", "Agenda", "CCalendarEventList"))

    if (allowSearchFeature.value && isMenuTabEnabled("search")) {
      items.push({
        icon: "mdi mdi-magnify",
        label: t("Search"),
        url: "/search/ui",
      })
    }

    if (isMenuTabEnabled("reporting")) {
      const subItems = []

      if (securityStore.isGranted("ROLE_TEACHER") || securityStore.isGranted("ROLE_SESSION_MANAGER")) {
        subItems.push({
          label: securityStore.isHRM ? t("Course sessions") : t("Reporting"),
          url: securityStore.isHRM ? "/reporting/sessions" : "/reporting",
        })
      } else if (securityStore.isStudentBoss) {
        subItems.push({
          label: t("Learners"),
          url: "/reporting/learners",
        })
      } else {
        subItems.push({
          label: t("Progress"),
          url: "/reporting/my-progress",
        })
      }

      items.push({
        icon: "mdi mdi-chart-box",
        label: t("Reporting"),
        items: subItems,
      })
    }

    if (isMenuTabEnabled("social")) {
      if (allowSocialTool.value) {
        const styledSocialItems = socialItems.value.map((item) => {
          const newItem = {
            ...item,
            class: `${isActive(item) ? "p-focus" : ""} pl-4`,
            icon: item.icon ? item.icon : undefined,
          }

          if (newItem.isLink && newItem.route) {
            newItem.url = newItem.route
          } else if (newItem.route) {
            // nothing to do
          } else if (newItem.link) {
            newItem.url = newItem.link
          }

          return newItem
        })

        items.push({
          icon: "mdi mdi-sitemap-outline",
          label: t("Social network"),
          items: styledSocialItems,
          expanded: isActive({ items: styledSocialItems }),
        })
      }
    }

    if (isMenuTabEnabled("videoconference")) {
      const conferenceItems = []
      const bbb = platformConfigStore.plugins?.bbb
      const teams = platformConfigStore.plugins?.teams

      if (bbb?.show_global_conference_link && bbb?.listingURL) {
        conferenceItems.push({
          label: t("Conference Room"),
          url: bbb.listingURL,
        })
      }

      if (teams?.enabled && (teams.personalEnabled || teams.globalEnabled)) {
        conferenceItems.push({
          label: t("Microsoft Teams"),
          route: {
            name: "TeamsHubList",
            query: { scope: teams.personalEnabled ? "personal" : "global" },
          },
        })
      }

      if (conferenceItems.length > 0) {
        items.push(
          createMenuItem("videoconference", "mdi-video", "Videoconference", {
            subItems: conferenceItems,
          }),
        )
      }
    }

    if (isMenuTabEnabled("diagnostics")) {
      const subItems = [
        {
          label: t("Diagnosis management"),
          url: "/main/search/load_search.php",
          visible: securityStore.isStudentBoss,
        },
        {
          label: t("Diagnosis"),
          url: "/main/search/search.php",
        },
      ].filter((item) => item.visible !== false)

      if (subItems.length > 0) {
        items.push(
          createMenuItem("diagnostics", "mdi-text-box-search", "Diagnosis management", {
            subItems,
          }),
        )
      }
    }

    {
      const isQuestionManager = securityStore.isGranted("ROLE_QUESTION_MANAGER")

      if (isQuestionManager && isMenuTabEnabled("question_manager")) {
        const questionAdminItems = [
          {
            label: t("Questions"),
            route: { name: "AdminQuestionBank" },
            icon: "mdi mdi-comment-question-outline",
            class: "pl-4",
          },
        ]

        items.push({
          icon: "mdi mdi-comment-question-outline",
          label: t("Question manager"),
          items: questionAdminItems,
          expanded: isActive({ items: questionAdminItems }),
        })
      }
    }

    if (isMenuTabEnabled("session_admin") && securityStore.isGranted("ROLE_SESSION_MANAGER")) {
      const sessionAdminItems = [
        {
          label: t("Dashboard"),
          route: { name: "AdminDashboard" },
          icon: "mdi mdi-view-dashboard-outline",
          class: "pl-4",
        },
        {
          label: t("Favorite courses"),
          route: { name: "AdminFavoritesCourses" },
          icon: "mdi mdi-star-outline",
          class: "pl-4",
        },
        {
          label: t("Completed courses"),
          route: { name: "AdminCompletedCourses" },
          icon: "mdi mdi-check-circle-outline",
          class: "pl-4",
        },
        {
          label: t("Incomplete courses"),
          route: { name: "AdminIncompleteCourses" },
          icon: "mdi mdi-progress-close",
          class: "pl-4",
        },
        {
          label: t("Restartable courses"),
          route: { name: "AdminRestartCourses" },
          icon: "mdi mdi-history",
          class: "pl-4",
        },
      ]

      items.push({
        icon: "mdi mdi-account-cog",
        label: t("Session administrator"),
        items: sessionAdminItems,
        expanded: isActive({ items: sessionAdminItems }),
      })
    }

    if (isMenuTabEnabled("platform_administration")) {
      if (securityStore.isGranted("ROLE_SESSION_MANAGER")) {
        const adminItems = [
          { key: "admin_dashboard", label: t("Dashboard"), route: { name: "AdminIndex" } },
          ...(securityStore.isSessionAdmin &&
          "true" === platformConfigStore.getSetting("session.limit_session_admin_list_users")
            ? [{ label: t("Add user"), route: { name: "AdminUserAdd" } }]
            : [{ label: t("Users"), route: { name: "AdminUserList" } }]),
          { label: t("Courses"), route: { name: "AdminCourseList" } },
          { label: t("Sessions"), route: { name: "AdminSessionList" } },
          ...(securityStore.isAdmin ? [{ label: t("Settings"), url: "/admin/settings" }] : []),
        ]

        items.push({
          key: "platform_administration",
          icon: "mdi mdi-cog",
          items: adminItems,
          label: t("Administration"),
          expanded: isActive({ items: adminItems }),
        })
      }
    }

    const filteredItems = items.filter(Boolean)

    if (filteredItems.length === 1) {
      const singleItem = filteredItems[0]
      if (singleItem.items && !singleItem.expanded) {
        singleItem.expanded = true
      }
    }

    ensureKeys(filteredItems)

    return filteredItems
  })

  const hasOnlyOneItem = computed(() => {
    const totalItems =
      (menuItemsBeforeMyCourse.value?.length || 0) +
      (menuItemMyCourse.value?.length || 0) +
      (menuItemsAfterMyCourse.value?.length || 0)

    return totalItems === 1
  })

  async function initialize() {
    // In parallel: the plugin entries must not wait for the enrollment check, which can be slow.
    await Promise.all([enrolledStore.initialize(), loadExtraMenuFromWebserviceItems(), loadPluginMenuItems()])
  }

  return {
    menuItemsBeforeMyCourse,
    menuItemMyCourse,
    menuItemsAfterMyCourse,
    hasOnlyOneItem,
    initialize,
  }
}

function ensureKeys(items) {
  for (const item of items) {
    if (!item.key) {
      item.key = item.label?.toLowerCase().replace(/\s+/g, "_") || Math.random().toString(36).slice(2)
    }
    if (item.items) {
      ensureKeys(item.items)
    }
  }
}
