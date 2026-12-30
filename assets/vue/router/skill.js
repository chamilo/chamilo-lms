import { useSecurityStore } from "../store/securityStore"

export default {
  path: "/skill",
  component: () => import("../components/layout/SimpleRouterViewLayout.vue"),
  children: [
    {
      name: "SkillAssign",
      path: "assign/:userId(\\d+)",
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "Assign skill",
      },
      component: () => import("../views/skill/SkillAssignView.vue"),
    },
    {
      name: "SkillWheel",
      path: "wheel",
      meta: {
        requiresAuth: true,
        requiresAdmin: true,
        requiresSessionAdmin: false,
        requiresHR: true,
        showBreadcrumb: true,
        breadcrumb: "Skill wheel",
      },
      component: () => import("../views/skill/SkillWheel.vue"),
    },
    {
      name: "MySkills",
      path: "my-skills",
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "My skills",
      },
      component: () => import("../views/skill/MySkills.vue"),
    },
    {
      name: "SkillRanking",
      path: "ranking",
      meta: {
        requiresAuth: true,
        showBreadcrumb: true,
        breadcrumb: "Skills ranking",
        breadcrumbParents: () =>
          useSecurityStore().isAdmin
            ? [
                { label: "Administration", route: { name: "AdminIndex" } },
                { label: "Skills", route: { name: "AdminSkillsSection" } },
              ]
            : [{ label: "Home", route: { name: "Home" } }],
      },
      component: () => import("../views/skill/SkillRanking.vue"),
    },
  ],
}
