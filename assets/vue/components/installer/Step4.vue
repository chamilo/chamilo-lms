<template>
  <div class="install-step">
    <SectionHeader :title="t('Step 4 - Database settings')" />

    <p
      v-if="'update' === installerData.installType"
      v-text="
        t(
          'The upgrade script will recover and update the Chamilo database(s). In order to do this, this script will use the databases and settings defined below. Because our software runs on a wide range of systems and because all of them might not have been tested, we strongly recommend you do a full backup of your databases before you proceed with the upgrade!',
        )
      "
      class="RequirementContent mb-4"
    />
    <p
      v-else
      v-text="
        t(
          'The install script will create (or use) the Chamilo database using the database name given here. Please make sure the user you give has the right to create the database by the name given here. If a database with this name exists, it will be overwritten. Please do not use the root user as the Chamilo database user. This can lead to serious security issues.',
        )
      "
      class="RequirementContent mb-4"
    />

    <template v-if="'update' !== installerData.installType">
      <BaseSelect
        id="dbDriverForm_alt"
        v-model="installerData.stepData.dbDriverForm"
        :label="t('Database system')"
        :options="databaseSystems"
        name="dbDriverForm_alt"
        option-label="label"
        option-value="value"
      />

      <input
        v-model="installerData.stepData.dbDriverForm"
        name="dbDriverForm"
        type="hidden"
      />

      <Message
        v-if="isBeta"
        id="db_beta_notice"
        :closable="false"
        class="mb-4"
        severity="warn"
      >
        {{
          t(
            "Support for SQLite, PostgreSQL, SQL Server and Oracle is experimental: do not use it in production, and note that the plugins are not supported on them.",
          )
        }}
      </Message>
    </template>

    <BaseInputText
      v-if="!isSqlite"
      id="dbHostForm"
      v-model="installerData.stepData.dbHostForm"
      :help-text="t('ex. localhost')"
      :label="t('Database host')"
      maxlength="50"
      name="dbHostForm"
    />

    <BaseInputText
      v-if="!isSqlite"
      id="dbPortForm"
      v-model="installerData.stepData.dbPortForm"
      :help-text="t('ex. {0}', [defaultPorts[installerData.stepData.dbDriverForm] || '3306'])"
      :label="t('Port')"
      maxlength="25"
      name="dbPortForm"
      type="number"
    />

    <BaseInputText
      v-if="!isSqlite"
      id="dbUsernameForm"
      v-model="installerData.stepData.dbUsernameForm"
      :help-text="isOracle ? t('The owner of the schema: this user must already exist.') : t('ex. root')"
      :label="t('Database user')"
      maxlength="25"
      name="dbUsernameForm"
    />

    <div
      v-if="!isSqlite"
      class="field"
    >
      <FloatLabel variant="on">
        <Password
          v-model="installerData.stepData.dbPassForm"
          :feedback="false"
          :input-props="{ maxlength: 255, name: 'dbPassForm' }"
          input-id="dbPassForm"
          toggle-mask
        />
        <label
          v-text="t('Database Password')"
          for="dbPassForm"
        />
      </FloatLabel>
      <small v-text="t('ex. {0}', [installerData.stepData.examplePassword])" />
    </div>

    <BaseCheckbox
      v-if="isSqlserver"
      id="dbTrustServerCertificateForm"
      v-model="trustServerCertificate"
      :label="t('Trust the server certificate (needed when the server signs its own)')"
      name="dbTrustServerCertificateForm"
    />

    <BaseInputText
      v-if="isSqlite"
      id="dbSqlitePathForm"
      v-model="installerData.stepData.dbSqlitePathForm"
      :help-text="
        t(
          'The database is a file inside the var/ directory of Chamilo, created if it does not exist. ex. var/data/chamilo.sqlite',
        )
      "
      :label="t('Database file')"
      maxlength="255"
      name="dbSqlitePathForm"
    />

    <BaseInputText
      v-else
      id="dbNameForm"
      v-model="installerData.stepData.dbNameForm"
      :help-text="
        isOracle
          ? t('The service name of the Oracle database (ex. FREEPDB1). It must already exist and be empty.')
          : 'update' !== installerData.installType
            ? t(
                'Only letters, digits and underscore (_) are allowed in the database name. Invalid characters will be removed automatically.',
              ) +
              (isPostgresql || isSqlserver
                ? ' ' +
                  t(
                    'The database is created if the user is allowed to create databases; otherwise, create it first and enter its name here.',
                  )
                : '')
            : ''
      "
      :label="isOracle ? t('Service name') : t('Database name')"
      maxlength="25"
      name="dbNameForm"
    />

    <div
      v-if="'update' !== installerData.installType"
      class="formgroup-inline"
    >
      <div class="field">
        <BaseButton
          :label="t('Check database connection')"
          icon="refresh"
          is-submit
          name="step3"
          type="primary-alternative"
          value="step3"
        />
      </div>
    </div>

    <Message
      v-if="installerData.stepData.dbExists && !isSqlite && !requiresEmptyDatabase"
      :closable="false"
      severity="warn"
      class="mb-2"
    >
      <span
        v-html="
          t(
            'A database with the same name already exists. If it contains tables, they will be deleted; if it is empty, it will be reused.',
          )
        "
      />
    </Message>
    <Message
      v-if="requiresEmptyDatabase"
      :closable="false"
      severity="info"
      class="mb-2"
    >
      {{ t("The database must be empty: the installation stops if it already contains tables.") }}
    </Message>

    <Message
      v-if="installerData.stepData.connParams"
      id="db_status"
      :closable="false"
      severity="success"
    >
      <table>
        <tbody>
          <tr v-if="isSqlite">
            <td v-text="t('Database file')" />
            <td v-text="installerData.stepData.connParams.path" />
          </tr>
          <tr v-if="!isSqlite">
            <td v-text="t('Database host')" />
            <td v-text="installerData.stepData.connParams.host" />
          </tr>
          <tr v-if="!isSqlite">
            <td v-text="t('Database port')" />
            <td v-text="installerData.stepData.connParams.port" />
          </tr>
          <tr>
            <td v-text="t('Database driver')" />
            <td v-text="installerData.stepData.connParams.driver" />
          </tr>
        </tbody>
      </table>
      <table v-if="'update' === installerData.installType">
        <tbody>
          <tr>
            <td v-text="t('CREATE TABLE works')" />
            <td v-text="t('OK')" />
          </tr>
          <tr>
            <td v-text="t('ALTER TABLE works')" />
            <td v-text="t('OK')" />
          </tr>
          <tr>
            <td v-text="t('DROP COLUMN works')" />
            <td v-text="t('OK')" />
          </tr>
        </tbody>
      </table>
    </Message>
    <Message
      v-else-if="!needsRecheck"
      id="db_status"
      :closable="false"
      severity="error"
    >
      {{
        t(
          "The database connection has failed. This is generally due to the wrong user, the wrong password or the wrong database prefix being set above. Please review these settings and try again.",
        )
      }}
      <code v-text="t(installerData.stepData.dbConnError)" />
    </Message>

    <hr />

    <div class="formgroup-inline">
      <div class="field">
        <BaseButton
          :label="t('Previous')"
          icon="back"
          is-submit
          name="step2"
          type="tertiary-alternative"
        />
      </div>
      <BaseButton
        :disabled="!installerData.stepData.connParams"
        :label="t('Next')"
        icon="next"
        is-submit
        name="step4"
        type="success"
      />
      <input
        id="is_executable"
        name="is_executable"
        type="hidden"
        value="-"
      />
    </div>
  </div>
</template>

<script setup>
import { computed, inject, ref, watch } from "vue"
import { useI18n } from "vue-i18n"

import FloatLabel from "primevue/floatlabel"
import Password from "primevue/password"
import Message from "primevue/message"
import SectionHeader from "../layout/SectionHeader.vue"
import BaseButton from "../basecomponents/BaseButton.vue"
import BaseInputText from "../basecomponents/BaseInputText.vue"
import BaseSelect from "../basecomponents/BaseSelect.vue"
import BaseCheckbox from "../basecomponents/BaseCheckbox.vue"

const { t } = useI18n()

const installerData = inject("installerData")

// MySQL/MariaDB is the default. The others are beta, for new installations only. Only the systems whose PHP
// extension is loaded on the server are offered (the requirements step refuses to go on when there is none).
const allDatabaseSystems = [
  { value: "mysql", label: t("MySQL / MariaDB") },
  { value: "postgresql", label: t("PostgreSQL (beta)") },
  { value: "sqlserver", label: t("SQL Server (beta)") },
  { value: "oracle", label: t("Oracle (beta)") },
  { value: "sqlite", label: t("SQLite (beta)") },
]
const availableTypes = installerData.value.availableDatabaseTypes || ["mysql"]
const databaseSystems = allDatabaseSystems.filter((system) => availableTypes.includes(system.value))

const defaultPorts = { mysql: "3306", postgresql: "5432", sqlserver: "1433", oracle: "1521" }

if (!installerData.value.stepData.dbDriverForm) {
  installerData.value.stepData.dbDriverForm = databaseSystems[0]?.value || "mysql"
}

const isSqlite = computed(() => "sqlite" === installerData.value.stepData.dbDriverForm)
const isPostgresql = computed(() => "postgresql" === installerData.value.stepData.dbDriverForm)
const isSqlserver = computed(() => "sqlserver" === installerData.value.stepData.dbDriverForm)
const isOracle = computed(() => "oracle" === installerData.value.stepData.dbDriverForm)
const isBeta = computed(() => "mysql" !== installerData.value.stepData.dbDriverForm)
// SQL Server and Oracle never drop what a database holds: the installation is for an empty one.
const requiresEmptyDatabase = computed(() => isSqlserver.value || isOracle.value)

const trustServerCertificate = ref("1" === installerData.value.stepData.dbTrustServerCertificateForm)

// The last connection check belongs to the system it was made with: after changing it, the check must be
// run again, so the previous result is dropped instead of letting the user go on with a stale one.
const needsRecheck = ref(false)

watch(
  () => installerData.value.stepData.dbDriverForm,
  (newDriver, oldDriver) => {
    if (newDriver === oldDriver) {
      return
    }

    needsRecheck.value = true
    installerData.value.stepData.connParams = null
    installerData.value.stepData.dbConnError = ""

    // Follow the default port of the system, unless the user typed another one.
    const currentPort = String(installerData.value.stepData.dbPortForm)
    if ("" === currentPort || Object.values(defaultPorts).includes(currentPort)) {
      installerData.value.stepData.dbPortForm = defaultPorts[newDriver] || "3306"
    }
  },
)

// The server sends the port as a number; BaseInputText expects a string.
if (null !== installerData.value.stepData.dbPortForm && undefined !== installerData.value.stepData.dbPortForm) {
  installerData.value.stepData.dbPortForm = String(installerData.value.stepData.dbPortForm)
}

// Normalize database name on the client so it matches backend sanitization.
// We only allow letters, digits and underscore. Other characters are stripped.
if (installerData.value.installType !== "update") {
  const rawName = installerData.value.stepData?.dbNameForm || ""
  // An Oracle service name may hold dots and hyphens (orclpdb1.example.com).
  const allowed = isOracle.value ? /[^a-zA-Z0-9_.-]/g : /[^a-zA-Z0-9_]/g
  installerData.value.stepData.dbNameForm = rawName.replace(allowed, "")
}
</script>
