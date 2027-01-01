import { createApp, watch } from "vue"
import App from "./App.vue"
import i18n, { i18nReady } from "./i18n"
import router from "./router"
import { createPinia } from "pinia"

import installHttpErrors from "./plugins/httpErrors"
import installSessionExpiry from "./plugins/sessionExpiry"

import VueFlatPickr from "vue-flatpickr-component"
import "flatpickr/dist/flatpickr.css"
import "@mdi/font/css/materialdesignicons.css"

// Prime
import PrimeVue from "primevue/config"
import DataView from "primevue/dataview"
import Select from "primevue/select"
import Toolbar from "primevue/toolbar"

import Dialog from "primevue/dialog"
import ConfirmDialog from "primevue/confirmdialog"
import InputText from "primevue/inputtext"
import Button from "primevue/button"
import Column from "primevue/column"
import ColumnGroup from "primevue/columngroup"
import ToastService from "primevue/toastservice"
import ConfirmationService from "primevue/confirmationservice"
import BaseAppLink from "./components/basecomponents/BaseAppLink.vue"

// import 'primeflex/primeflex.css';

import Alpine from "alpinejs"

// Vue setup.
const app = createApp(App)

app.use(ToastService)
app.use(ConfirmationService)
app.component("Dialog", Dialog)
app.component("ConfirmDialog", ConfirmDialog)
app.component("DataView", DataView)
app.component("Dropdown", Select)
app.component("InputText", InputText)
app.component("Button", Button)
app.component("Column", Column)
app.component("ColumnGroup", ColumnGroup)
app.component("Toolbar", Toolbar)
app.component("BaseAppLink", BaseAppLink)

app.config.globalProperties.window = window

window.Alpine = Alpine
Alpine.start()

const pinia = createPinia()

app
  .use(PrimeVue, {
    ripple: false,
    theme: {
      options: {
        cssLayer: {
          name: "primevue",
          order: "app-styles, primevue",
        },
      },
    },
  })
  .use(VueFlatPickr)
  .use(router)
  .use(pinia)
  .use(i18n)

function applyPrimeLocale() {
  const t = i18n.global.t
  const cfg = app.config.globalProperties.$primevue?.config
  if (!cfg) return
  cfg.locale = {
    ...(cfg.locale ?? {}),
    accept: t("Yes"),
    reject: t("No"),
    emptyMessage: t("No available options"),
    emptyFilterMessage: t("No available options"),
    emptySearchMessage: t("No results found"),
  }
}

// Locale messages are now loaded on demand (see i18n.js) instead of all ~70
// languages being bundled eagerly, so the boot locale's messages must finish
// loading before anything that reads translations runs.
i18nReady.then(() => {
  applyPrimeLocale()

  try {
    const loc = i18n.global.locale
    if (loc && typeof loc === "object" && "value" in loc) {
      watch(loc, applyPrimeLocale)
    }
  } catch {}

  // Both need Pinia active (see .use(pinia) above): they publish through the ux
  // and security stores.
  installHttpErrors()
  installSessionExpiry()

  // The cid/sid/gid request interceptor lives on the shared api instance (config/api.js).

  app.mount("#app")
})
