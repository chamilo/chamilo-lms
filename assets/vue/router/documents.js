export default {
  path: "/resources/document/:node/",
  meta: {
    requiresAuth: true,
    requiresCourseContext: true,
    showBreadcrumb: true,
    tool: "document",
    breadcrumb: "Documents",
    // The trail follows the folder chain of the open document.
    breadcrumbResource: {
      trail: "ancestors",
      listRoute: "DocumentsList",
      detailRoute: "DocumentsList",
    },
  },
  name: "documents",
  component: () => import("../components/layout/SimpleRouterViewLayout.vue"),
  redirect: { name: "DocumentsList" },
  children: [
    {
      name: "DocumentsList",
      path: "",
      component: () => import("../views/documents/DocumentsList.vue"),
      meta: { breadcrumb: "" },
    },
    {
      name: "DocumentsCreate",
      path: "new",
      component: () => import("../views/documents/Create.vue"),
      meta: { breadcrumb: "Create folder" },
    },
    {
      name: "DocumentsCreateFile",
      path: "create",
      meta: { breadcrumb: "Create file" },
      component: () => import("../views/documents/CreateFile.vue"),
    },
    {
      name: "DocumentsUploadFile",
      path: "upload",
      meta: { breadcrumb: "Upload file" },
      component: () => import("../views/documents/DocumentsUpload.vue"),
    },
    {
      name: "DocumentsSvgEditor",
      path: "draw",
      meta: { breadcrumb: "New drawing" },
      component: () => import("../views/documents/SvgEditor.vue"),
    },
    {
      name: "DocumentsUpdate",
      path: "edit",
      meta: { breadcrumb: "Edit" },
      component: () => import("../views/documents/Update.vue"),
    },
    {
      name: "DocumentsUpdateFile",
      path: "edit_file",
      meta: { breadcrumb: "Edit" },
      component: () => import("../views/documents/UpdateFile.vue"),
    },
    {
      name: "DocumentsShow",
      path: "show",
      meta: { breadcrumb: "Show" },
      component: () => import("../views/documents/DocumentShow.vue"),
    },
    {
      name: "DocumentsHistory",
      path: "history",
      meta: { breadcrumb: "Version history" },
      component: () => import("../views/documents/DocumentHistory.vue"),
    },
    {
      name: "DocumentsGenerateMedia",
      path: "generate_media",
      component: () => import("../views/documents/DocumentsGenerateMedia.vue"),
      meta: { breadcrumb: "Generate media" },
    },
    {
      name: "DocumentsAddVariation",
      path: "add_variation/:resourceFileId",
      meta: { breadcrumb: "Add variation" },
      component: () => import("../views/documents/AddVariation.vue"),
    },
    {
      name: "DocumentForHtmlEditor",
      path: "manager",
      component: () => import("../views/documents/DocumentForHtmlEditor.vue"),
      meta: {
        layout: "Empty",
        showBreadcrumb: false,
      },
    },
  ],
}
