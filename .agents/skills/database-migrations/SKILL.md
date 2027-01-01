---
name: database-migrations
description: >
  Write a Doctrine migration of Chamilo that works on a fresh install, on an installation that follows
  the current branch and on an upgrade from 1.11, 2.x or 3.0: where to put it, the early-add migrations
  that the older ones need when an entity changes, and how to register a new platform setting.
  Auto-invoke when: the user adds, renames, drops or changes a column, a relation or a table of an entity,
  writes or reviews a migration, adds a variable to a `*SettingsSchema.php` file or to
  `SettingsCurrentFixtures`, or reports an `Unknown column` or `NOT NULL` error during an upgrade, or a
  setting that does not appear in the administration.
  Do NOT invoke for: the migration of a legacy page to Vue (see the `legacy-to-vue` command), the import of
  courses, or a change of the value of a setting that exists.
---

# Database migrations

## Entity changes vs. earlier migrations that use the ORM

Upgrading from 1.11 runs **every** migration in `V200` → `V210` → `V300` → `V310` order (Doctrine sorts
the versions as strings, so all of `V200` runs before any of `V210`). Many of the earlier ones do not
only use SQL: they load and save entities through the ORM (`$this->entityManager`,
`$this->container->get(...Repository::class)`, legacy code they call). **The ORM always uses the
*current* entity mapping**, not the one from when the migration was written. So when you change an
entity and add the matching migration in the current directory (`V310`), an older migration that loads
that entity now runs against a table that does not have your change yet, and the upgrade fails. For
example, it fails with `Unknown column 't0.subscription_date'` or with a `NOT NULL` violation on a
column the ORM no longer writes.

Fresh installs and the CI install never show this, because they build the schema straight from the
entities. Only a real 1.11 upgrade reveals it, so check by reading, before committing.

**Whenever a new migration changes the table of a mapped entity** (adds, renames, drops or retypes a
column; makes one `NOT NULL`; adds a relation or a table the entity needs), do this:

1. Find the earlier migrations that hydrate or persist that entity, directly or through a relation
   the ORM loads with it (eager associations, and the cascade of `persist`). Start with:
   ```bash
   grep -rlE '<EntityName>|<EntityName>Repository|<table_name>' src/CoreBundle/Migrations/Schema/V200 \
     src/CoreBundle/Migrations/Schema/V210 src/CoreBundle/Migrations/Schema/V300
   ```
   Then read the hits that go through `entityManager`/`container->get`; a plain `addSql()` or
   `$this->connection` query is not affected.

   This search only finds the migrations that **name** the entity. It misses the ones that load it
   **indirectly**, through a shared service, a listener or legacy code. The worst case is
   `SettingsCurrent`: any `SettingsManager::getSetting()` or `api_get_setting()` loads it, and many
   services and listeners read settings (`CourseListener`, `ResourceNodeRepository`, ...). For an
   entity like that, assume that **every** migration that uses the ORM may load it, and place the
   early add at the start of each directory (see step 3).
2. If none use the entity through the ORM, nothing else is needed.
3. If one does, add an **early-add migration** that applies your change before the **first** of
   them, in that migration's directory and namespace, with a timestamp just below it. Before creating
   it, check that the version name is free on disk **and has never existed in the history**
   (`git log --all --oneline -- <path>` must print nothing): never overwrite or reuse an existing
   migration. A platform that ran a deleted migration keeps its version marked as executed, so
   Doctrine never runs the new content under the same name. `V200/Version20240112103359` is such a
   reused name. Rules:
   - Same guard as the real migration (`hasTable`/`hasColumn`/column type check), so whichever runs
     second does nothing.
   - Only what the ORM needs to work. Data refills and constraints stay in the real migration,
     unless the ORM needs them too.
   - `down()` is a no-op.
   - A docblock saying which migration needs it and which one adds it for real, and a description
     starting with "Add early …".
   - If several columns of the same period are missing, extend the existing early-add migration
     instead of adding another one: `V200/Version20201218132718.php` already gathers some.
   - **Not every platform runs every directory.** One that has already done `V200` and only runs the
     newer directories (`V300` and `V310`, or `V210` onwards for one coming from 2.0) never runs an
     early add placed in `V200`. When a later directory also loads the entity through the ORM before
     the real migration, put the same early add at the start of that directory too, before its first
     migration. `SettingsCurrent.confidential` has one in `V200`, `V210` and `V300`.
4. Make the **real** migration tolerate the early add: its guard must skip what is already there,
   with a comment pointing to the early migration (e.g. `// Version20250310215800 adds it first on a migration from 1.11`).
5. The reverse case works the same way: when the ORM stops writing a column that the old schema
   requires (`NOT NULL`, no default), relax it before the first migration that creates rows through
   the ORM, then let the real migration drop it.
6. **Content that is created through the ORM does not belong in a migration of an older directory.**
   Importing courses, documents or other resources touches many entities, so every later column
   breaks it on a platform that skips the earlier directories, one early add at a time. Do it in a
   console command run after the migrations instead. `V300/Version20260822212700` used to install the
   bundled demo courses this way; it now does nothing, and `chamilo:install-demo-courses-on-update`
   installs them. The web update runs that command right after `doctrine:migrations:migrate`
   (`public/main/install/install.lib.php`); from the CLI, run it yourself after migrating.

The table below lists only the first cases, as examples of how it was done; it is not an
exhaustive list of early migrations.

| Early migration | Needed by | Real migration |
|---|---|---|
| `V200/Version20201212114907` (`subscription_date`) | `V200/Version20201212114912` (users), `V200/Version20230204150030` (sessions) | `V310/Version20261109180000` |
| `V200/Version20250310215800` (`conference_activity.metrics`) | `V200/Version20250310215900` (BBB/Zoom) | `V200/Version20250925215200` |
| `V300/Version20260822212650` (makes `course.course_language` optional) | `V300/Version20260822212700` (demo courses) | `V310/Version20261005120000` |
| `V200/Version20170523105900`, `V210/Version20260419000000`, `V300/Version20260726000000` (`settings.confidential`) | any migration that reads a setting | `V310/Version20261113193000` |

`V200/Version20240112103359` also adds `settings.confidential` early, but too late: it sorts after
every V200 migration from 2017 to 2023, and a migration from 1.11 failed on `t0.confidential` in
`V200/Version20201212203625`. `V200/Version20170523105900` now runs right after `Version20`, which
renames `settings_current` to `settings`. "The start of each directory" is literal: check where the
new version sorts before choosing its name.

## Adding a new platform setting

Adding a variable to a `*SettingsSchema.php` file (e.g. `SecuritySettingsSchema.php`) only defines its default value and form type — that alone is **not enough** for the setting to reach existing installations:

- **Fresh installs** pick it up automatically: `public/main/install/index.php` calls `SettingsManager::installSchemas()`, which reads every registered `*SettingsSchema` class and inserts a row per setting.
- **Existing/upgraded installations never run this** — `doctrine:migrations:migrate` is the only thing that runs on upgrade, and it does not load fixtures or re-run `installSchemas()`. Without a migration, the setting reads back its schema default via `SettingsManager::getSetting()` (so code doesn't crash), but there is no row in `settings`/`settings_current`, and it is **invisible in Administration > Settings** until one is added.

So a new setting needs both:

1. An entry under the right category key in `SettingsCurrentFixtures::getNewConfigurationSettings()` (`src/CoreBundle/DataFixtures/SettingsCurrentFixtures.php`) — `['name' => ..., 'title' => ..., 'comment' => ...]`.
2. A **targeted** migration in the current directory that registers only the new setting(s). Copy `V310/Version20261118100000.php`: it lists its variables in `VARIABLES`, reads their title/comment from `SettingsCurrentFixtures::getNewConfigurationSettings()[CATEGORY]`, `UPDATE`s category/title/comment when the row already exists (never `selected_value`, so an admin's value survives) and `INSERT`s the row with the default otherwise. Its `down()` is a no-op. Put it under the directory's own namespace (`Chamilo\CoreBundle\Migrations\Schema\V310`), not the one of the file you copied.

**Why a migration per setting, even though the directory already has a full sync.** Each directory also has fixtures-upsert migrations that re-sync **every** setting from the fixtures and `SettingsManager::getSchemas()` at run time (`V200/Version20250926174000`, `V210/Version20260721125301`, `V300/Version20260728130000`, and several in `V310` from `Version20261006163000` on). A platform upgrading from an older version runs them and gets the new row anyway. But an installation that follows the current branch has already executed them, and Doctrine never runs an executed migration again: without a new migration, the setting stays invisible there until someone re-runs one by hand. The targeted migration costs nothing on an upgrade (it finds the row and only refreshes the labels) and needs no manual step anywhere. Do not add another copy of the full fixtures-upsert migration for a new setting.

The directories registered in `config/packages/doctrine_migrations.yaml` (keep `public/main/install/migrations.php` in sync) are `V200`, `V210`, `V300` and `V310`; **`V310` is the current one**.

`AbstractMigrationChamilo::addSettingCurrent()` (`src/CoreBundle/Migrations/AbstractMigrationChamilo.php`) is an older single-setting-insert helper with one caller (`V300/Version20260727210000`); copy the targeted migration above instead.
