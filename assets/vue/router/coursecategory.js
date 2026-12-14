// Keep the category administration under the existing admin route and breadcrumb hierarchy.
const courseCrumbs = [
  { label: "Administration", route: { name: "AdminIndex" } },
  { label: "Course management", route: { name: "AdminCoursesSection" } },
]
const categoryCrumbs = [...courseCrumbs, { label: "Course categories", route: { name: "CourseCategoryList" } }]

export default [
  {
    name: "CourseCategoryList",
    path: "course-categories",
    meta: {
      requiresAdmin: true,
      showBreadcrumb: true,
      breadcrumb: "Course categories",
      breadcrumbParents: courseCrumbs,
    },
    component: () => import("../views/coursecategory/List.vue"),
  },
  {
    name: "CourseCategoryCreate",
    path: "course-categories/new",
    meta: { requiresAdmin: true, showBreadcrumb: true, breadcrumb: "Add category", breadcrumbParents: categoryCrumbs },
    component: () => import("../views/coursecategory/Create.vue"),
  },
  {
    name: "CourseCategoryUpdate",
    path: "course-categories/:id(\\d+)/edit",
    meta: {
      requiresAdmin: true,
      showBreadcrumb: true,
      breadcrumb: "Edit this category",
      breadcrumbParents: categoryCrumbs,
    },
    component: () => import("../views/coursecategory/Update.vue"),
  },
  {
    name: "CourseCategoryShow",
    path: "course-categories/:id(\\d+)",
    meta: { requiresAdmin: true, showBreadcrumb: true, breadcrumb: "Category", breadcrumbParents: categoryCrumbs },
    component: () => import("../views/coursecategory/Show.vue"),
  },
]
