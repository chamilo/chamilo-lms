export default {
  path: "/session-subscription",
  meta: { requiresAuth: true, showBreadcrumb: true, breadcrumb: "" },
  component: () => import("../components/layout/SimpleRouterViewLayout.vue"),
  children: [
    {
      path: "mine",
      name: "SessionSubscriptionMine",
      meta: { breadcrumb: "My session requests" },
      component: () => import("../views/sessionsubscription/MyRequests.vue"),
    },
    {
      path: "approvals",
      name: "SessionSubscriptionApprovals",
      meta: { breadcrumb: "Requests to approve" },
      component: () => import("../views/sessionsubscription/SubscriptionApprovals.vue"),
    },
    {
      path: "queue",
      name: "SessionSubscriptionQueue",
      meta: { breadcrumb: "Session subscription requests" },
      component: () => import("../views/sessionsubscription/SubscriptionQueue.vue"),
    },
  ],
}
