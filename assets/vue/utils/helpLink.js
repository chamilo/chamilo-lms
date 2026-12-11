export const DOCS_BASE_URL = "https://docs.chamilo.org"

const GUIDES = {
  admin: "/administration-guide/admin-guide",
  teacher: "/teacher-guide/teacher-guide",
  student: "/student-guide/student-guide",
}

/**
 * Course tools and the guide pages that document them, per audience.
 * Keys are the tool segments found in "/resources/{tool}/..." and "/main/{tool}/..." URLs.
 */
const TOOL_PAGES = {
  document: { teacher: "/adding-content/documents" },
  lp: { teacher: "/adding-content/learning-paths", student: "/courses/following-a-learning-path" },
  exercise: { teacher: "/assessing-learners/exercises", student: "/courses/taking-tests" },
  forum: { teacher: "/collaboration-and-communication/forums", student: "/courses/using-the-forum" },
  assignment: { teacher: "/assessing-learners/assignments", student: "/courses/submitting-an-assignment" },
  work: { teacher: "/assessing-learners/assignments", student: "/courses/submitting-an-assignment" },
  announcement: { teacher: "/adding-content/announcements" },
  announcements: { teacher: "/adding-content/announcements" },
  glossary: { teacher: "/adding-content/glossary" },
  links: { teacher: "/adding-content/links" },
  link: { teacher: "/adding-content/links" },
  attendance: { teacher: "/assessing-learners/attendance" },
  gradebook: { teacher: "/assessing-learners/gradebook" },
  survey: { teacher: "/assessing-learners/surveys" },
  wiki: { teacher: "/collaboration-and-communication/wiki" },
  blog: { teacher: "/collaboration-and-communication/blog" },
  group: { teacher: "/collaboration-and-communication/groups" },
  chat: { teacher: "/collaboration-and-communication/chat", student: "/courses/using-the-chat-tool" },
  "course-settings": { teacher: "/creating-your-course/course-settings" },
  course_info: { teacher: "/creating-your-course/course-settings" },
  course_description: { teacher: "/creating-your-course/course-description" },
}

const COURSE_HOME_PAGES = {
  teacher: "/creating-your-course/course-homepage",
  student: "/courses/course-tools-overview",
}

function findToolSegment(path) {
  const match = path.match(/^\/(?:resources|main)\/([^/]+)/)

  return match ? match[1] : null
}

/**
 * Resolves the documentation page matching the current page and the user's role in it.
 * Admin pages lead to the administration guide, course tools to the page of the tool
 * (teacher or student guide), anything else to the guide that fits the user.
 */
export function resolveHelpUrl(path, { isAdmin = false, isTeacher = false, isCourseTeacher = false } = {}) {
  const currentPath = typeof path === "string" ? path : ""

  if (isAdmin && /^\/(?:admin|main\/admin)(?:\/|$)/.test(currentPath)) {
    return DOCS_BASE_URL + GUIDES.admin
  }

  const audience = isCourseTeacher ? "teacher" : "student"

  if (/^\/course\/\d+\/home/.test(currentPath)) {
    return DOCS_BASE_URL + GUIDES[audience] + COURSE_HOME_PAGES[audience]
  }

  const toolPages = TOOL_PAGES[findToolSegment(currentPath)]

  if (toolPages) {
    if (toolPages[audience]) {
      return DOCS_BASE_URL + GUIDES[audience] + toolPages[audience]
    }

    return DOCS_BASE_URL + GUIDES.student + COURSE_HOME_PAGES.student
  }

  return DOCS_BASE_URL + (isTeacher ? GUIDES.teacher : GUIDES.student)
}
