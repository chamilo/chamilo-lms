export default {
  path: "/resources/student-success/me",
  name: "StudentSuccessLearner",
  component: () => import("../views/studentSuccess/LearnerCoachView.vue"),
  meta: {
    requiresAuth: true,
    requiresCourseContext: true,
    showBreadcrumb: true,
    breadcrumb: "My learning coach",
  },
}
