---
name: translations
description: >
  Add, change or update the translated texts of Chamilo: the `.pot` and `.po` files of `translations/`,
  the `assets/locales/*.json` files of the Vue interface, and the tools that generate them.
  Auto-invoke when: the user adds or changes a text that users see, uses `t()` or `$t()` with a new key,
  sees a text that stays in English or a raw key, edits a file of `translations/` or `assets/locales/`, or
  runs `chamilo:update_vue_translations` or `sync_json_translations.php`.
  Do NOT invoke for: the language of the documentation, or the content that users translate themselves
  in the platform.
---

# Translations

## Translation pipeline

`assets/locales/*.json` files are **generated** by the command:
```bash
php bin/console chamilo:update_vue_translations
```
The pipeline is: `translations/messages.pot` → `translations/messages.en_US.po` (and other `.po` files) → `assets/locales/*.json`.

- `assets/locales/en_US.json` is the **master key list** — every key that should exist in all languages must appear here.
- If a key is missing from `messages.pot` / `messages.en_US.po`, the raw English key is returned for all languages (no translation possible).
- Vue `{0}` / `{1}` placeholders are stored as `%s` / `%d` in `.po` files; the command converts them automatically.
- `t()` from `useI18n()` and `$t()` in templates behave identically when `legacy: false` is set (which it is). If a key returns untranslated, it is missing from the locale files — not a code bug.
- **Placeholders in `assets/locales/en_US.json` values must use `{0}`, `{1}`, etc.** (vue-i18n positional syntax) — never `%s` or `%d`. In the corresponding `.po`/`.pot` entries, use `%s` / `%d`; the generation command converts them to `{0}` / `{1}` automatically. Call site: `t("key", [value])` with an array, not `t("key", { count: value })` (named params).
- **`chamilo:update_vue_translations` does NOT add new keys** — it only re-syncs whatever keys already exist in `assets/locales/en_US.json`, pulling each one's translation from the `.po` catalog for every other locale. Adding a brand-new key that's already an existing legacy string (e.g. reusing `FormValidator`'s own labels in a new Vue component) still requires manually adding it to `en_US.json` yourself first — only then does re-running the command populate the other ~70 locale files with the real (already-translated) value instead of leaving the key entirely absent there.
- **To update only the translations that exist, prefer `tests/scripts/lang/sync_json_translations.php`.** The command rewrites every value of every language in the database, and a missing translation becomes the parent language's or English. The script needs no database or container, takes its values only from the `.po` files, and leaves a key without a translation as it is. It is a dry run without `--apply`, and `--lang=` limits it to one language:
  ```bash
  php tests/scripts/lang/sync_json_translations.php --lang=fr_FR --apply
  ```
- **Do not commit unrelated changes in `assets/locales/*.json`.** The command and the script both write accented characters as `\uXXXX`, like most lines of the committed files. But most of these files also hold some lines in raw UTF-8, and each file that is rewritten has those lines escaped too: same content, different bytes. Keep only the lines of your change in the diff, and write the lines that you add by hand with `\uXXXX`.
