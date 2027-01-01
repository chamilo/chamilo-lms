export default {
  path: "/resources/courses",
  meta: { requiresAuth: true },
  name: "courses",
  component: () => import("../components/course/Layout.vue"),
  redirect: { name: "AdminCourseList" },
  children: [
    {
      name: "CourseCreate",
      path: "new",
      meta: { breadcrumb: "Create" },
      component: () => import("../views/course/Create.vue"),
    },
  ],
}
