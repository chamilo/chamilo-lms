<template>
  <div class="grid grid-cols-3 gap-4 rounded-lg bg-white p-6 mb-4">
    <aside class="install-steps col-span-3 md:col-span-1">
      <a
        class="logo-install"
        href="index.php"
      >
        <img
          alt="Chamilo"
          src="/main/install/header-logo.svg"
        />
      </a>
      <ol>
        <!-- On small screens, only the current step is listed, to keep the form near the top. -->
        <li
          v-for="{ step, stepTitle } in steps"
          :key="step"
          :class="{
            'install-steps__step--active': step === installerData.currentStep,
            'hidden md:list-item': step !== installerData.currentStep,
          }"
          :value="step"
          class="install-steps__step"
        >
          {{ stepTitle }}
        </li>
      </ol>
      <div
        id="note"
        class="text-center"
      >
        <BaseAppLink
          url="../../documentation/installation_guide.html"
          target="_blank"
          rel="noopener noreferrer"
          class="inline-flex items-center gap-2 text-body-2 font-semibold text-primary hover:underline"
        >
          <BaseIcon icon="courses" />
          {{ t("Read the installation guide") }}
        </BaseAppLink>
      </div>
    </aside>

    <main class="install-step-container col-span-3 md:col-span-2 row-span-2">
      <h1
        v-if="'new' === installerData.installType"
        v-text="t('New installation')"
        class="mb-4"
      />
      <h1
        v-else-if="'update' === installerData.installType"
        v-text="
          t(
            'Update from Chamilo ' +
              (installerData.old_version || installerData.upgradeFromVersion[0]).split('.').slice(0, 2).join('.'),
          )
        "
        class="mb-4"
      />
      <h1
        v-else
        v-text="t('Chamilo installation wizard')"
        class="mb-4"
      />

      <form
        id="install_form"
        :action="installerData.formAction"
        method="post"
      >
        <input
          :value="installerData.updatePath"
          name="updatePath"
          type="hidden"
        />
        <input
          :value="installerData.urlAppendPath"
          name="urlAppendPath"
          type="hidden"
        />
        <input
          :value="installerData.pathForm"
          name="pathForm"
          type="hidden"
        />
        <input
          :value="installerData.urlForm"
          name="urlForm"
          type="hidden"
        />
        <input
          :value="installerData.dbHostForm"
          name="dbHostForm"
          type="hidden"
        />
        <input
          :value="installerData.dbPortForm"
          name="dbPortForm"
          type="hidden"
        />
        <input
          :value="installerData.dbUsernameForm"
          name="dbUsernameForm"
          type="hidden"
        />
        <input
          :value="installerData.dbPassForm"
          name="dbPassForm"
          type="hidden"
        />
        <input
          :value="installerData.dbNameForm"
          name="dbNameForm"
          type="hidden"
        />
        <input
          :value="installerData.dbDriverForm"
          name="dbDriverForm"
          type="hidden"
        />
        <input
          :value="installerData.dbSqlitePathForm"
          name="dbSqlitePathForm"
          type="hidden"
        />
        <input
          :value="installerData.dbTrustServerCertificateForm"
          name="dbTrustServerCertificateForm"
          type="hidden"
        />
        <input
          :value="installerData.allowSelfReg"
          name="allowSelfReg"
          type="hidden"
        />
        <input
          :value="installerData.allowSelfRegProf"
          name="allowSelfRegProf"
          type="hidden"
        />
        <input
          :value="installerData.emailForm"
          name="emailForm"
          type="hidden"
        />
        <input
          :value="installerData.adminLastName"
          name="adminLastName"
          type="hidden"
        />
        <input
          :value="installerData.adminFirstName"
          name="adminFirstName"
          type="hidden"
        />
        <input
          :value="installerData.adminPhoneForm"
          name="adminPhoneForm"
          type="hidden"
        />
        <input
          :value="installerData.loginForm"
          name="loginForm"
          type="hidden"
        />
        <input
          :value="installerData.passForm"
          name="passForm"
          type="hidden"
        />
        <input
          :value="installerData.languageForm"
          name="languageForm"
          type="hidden"
        />
        <input
          :value="installerData.campusForm"
          name="campusForm"
          type="hidden"
        />
        <input
          :value="installerData.timezoneForm"
          name="timezoneForm"
          type="hidden"
        />
        <input
          :value="installerData.educationForm"
          name="educationForm"
          type="hidden"
        />
        <input
          :value="installerData.institutionForm"
          name="institutionForm"
          type="hidden"
        />
        <input
          :value="installerData.institutionUrlForm"
          name="institutionUrlForm"
          type="hidden"
        />
        <input
          :value="installerData.checkEmailByHashSent"
          name="checkEmailByHashSent"
          type="hidden"
        />
        <input
          :value="installerData.showEmailNotCheckedToStudent"
          name="ShowEmailNotCheckedToStudent"
          type="hidden"
        />
        <input
          :value="installerData.userMailCanBeEmpty"
          name="userMailCanBeEmpty"
          type="hidden"
        />
        <input
          :value="installerData.encryptPassForm"
          name="encryptPassForm"
          type="hidden"
        />
        <input
          :value="installerData.session_lifetime"
          name="session_lifetime"
          type="hidden"
        />
        <input
          :value="installerData.old_version"
          name="old_version"
          type="hidden"
        />
        <input
          :value="installerData.new_version"
          name="new_version"
          type="hidden"
        />
        <input
          :value="installerData.installationProfile"
          name="installationProfile"
          type="hidden"
        />

        <input
          v-model="installerData.stepData.mailerFromEmail"
          name="mailerFromEmail"
          type="hidden"
        />
        <input
          v-model="installerData.stepData.mailerFromName"
          name="mailerFromName"
          type="hidden"
        />
        <input
          v-model="installerData.stepData.mailerDsn"
          name="mailerDsn"
          type="hidden"
        />

        <Step1 v-if="1 === installerData.currentStep" />

        <Step2 v-else-if="2 === installerData.currentStep" />

        <Step3 v-else-if="3 === installerData.currentStep" />

        <Step4 v-else-if="4 === installerData.currentStep" />

        <Step5 v-else-if="5 === installerData.currentStep" />

        <Step6 v-else-if="6 === installerData.currentStep" />

        <Step7 v-else-if="7 === installerData.currentStep" />
      </form>
    </main>
  </div>
  <footer class="text-center">
    <p
      class="text-white"
      v-html="installerData.poweredBy"
    />
  </footer>
</template>

<script setup>
import { useI18n } from "vue-i18n"
import { computed, onMounted, provide, ref, watch } from "vue"

import { setLocale } from "./i18n"
import BaseAppLink from "./components/basecomponents/BaseAppLink.vue"
import BaseIcon from "./components/basecomponents/BaseIcon.vue"
import Step1 from "./components/installer/Step1"
import Step2 from "./components/installer/Step2"
import Step3 from "./components/installer/Step3"
import Step4 from "./components/installer/Step4"
import Step5 from "./components/installer/Step5"
import Step6 from "./components/installer/Step6"
import Step7 from "./components/installer/Step7"

const { t } = useI18n()
const installerData = ref(window.installerData || {})

if (!installerData.value.stepData) {
  installerData.value.stepData = {
    mailerFromEmail: "",
    mailerFromName: "",
    mailerDsn: "native://default",
  }
}

provide("installerData", installerData)

// Computed so the sidebar re-renders itself once a lazily loaded locale bundle
// lands and the active locale switches.
const steps = computed(() => [
  {
    step: 1,
    stepTitle: t("Installation language"),
  },
  {
    step: 2,
    stepTitle: t("Requirements"),
  },
  {
    step: 3,
    stepTitle: t("License"),
  },
  {
    step: 4,
    stepTitle: t("Database settings"),
  },
  {
    step: 5,
    stepTitle: t("Config settings"),
  },
  {
    step: 6,
    stepTitle: t("Show Overview"),
  },
  {
    step: 7,
    stepTitle: t("Install"),
  },
])

function normalizeLocale(iso) {
  if (!iso) return "en_US"
  const low = String(iso).toLowerCase()
  if (low === "es" || low.startsWith("es_")) return "es"
  if (low === "en" || low.startsWith("en_")) return "en_US"
  return iso
}

onMounted(() => {
  const initial = normalizeLocale(installerData.value.langIso || installerData.value.languageForm)

  installerData.value.langIso = initial

  if (initial) {
    setLocale(initial)
  }

  const txtIsExecutable = document.getElementById("is_executable")
  if (!txtIsExecutable) return

  const form = document.getElementById("install_form")
  if (form) {
    form
      .querySelectorAll("button")
      .forEach((button) => button.addEventListener("click", () => (txtIsExecutable.value = button.name)))
  }
})

// Locale bundles are downloaded on demand (see i18n.js), so the switch must go
// through setLocale(): assigning i18n's locale directly leaves vue-i18n without
// messages for the target language and the UI stays in English.
watch(
  () => installerData.value?.langIso,
  (iso) => {
    const next = normalizeLocale(iso)
    if (next && next !== iso) {
      installerData.value.langIso = next
      return
    }
    if (next) {
      setLocale(next)
    }
  },
)
</script>
