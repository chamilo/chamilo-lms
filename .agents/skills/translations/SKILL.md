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

`translations/messages.pot` → `translations/messages.en_US.po` and the other `.po` files →
`assets/locales/*.json`, which the Vue interface reads. PHP and Twig only use the `.po` files.

`assets/locales/en_US.json` is the **master key list**: a key that is not there is in no language of the
interface. A key that is not in `messages.pot` and `messages.en_US.po` cannot be translated.

## Add a text

1. Search for an existing term first: most common words and labels have one.
2. Add it by hand to `messages.pot` (with an empty `msgstr`) and `messages.en_US.po`.
3. If the Vue interface uses it, add it to `assets/locales/en_US.json` too, even when the `.po` files already
   have it. In the other languages, the interface shows English until their JSON file has the key.
4. If the `.po` files of other languages already have a translation, bring it to their JSON files with
   `sync_json_translations.php` (see below).

To find the terms of the code that are not in `messages.pot`, or the one you forgot:
```bash
php tests/scripts/lang/find_missing_terms.php
```
It does not report a term that is only missing from `en_US.json`. Do not use `--apply` for a normal change: it
adds the missing terms of the whole project, and does not quote the special characters of the JSON values.

## Placeholders and special characters

| | `.pot` and `.po` | JSON files |
|---|---|---|
| Placeholders | `%s`, `%d` | `{0}`, `{1}`... in the key and in the value |
| A literal `{`, `}`, `@`, `$` or `\|` | as it is | quoted **in the value only**: `info{'@'}chamilo.org` |

- The tools look for the term with every placeholder as `%s`, then with every one as `%d`. Do not mix both in one
  `msgid`, and do not use numbered ones (`%1$s`): the tools do not convert them.
- In Vue, pass an array: `t("key", [value])`, not `t("key", { count: value })`.
- `t()` from `useI18n()` and `$t()` in templates behave identically. If a key stays untranslated, it is missing
  from the locale files: it is not a bug in the code.

## Update the translations

Prefer the script. It needs no database or container, takes its values only from the `.po` files, and leaves a
key without a translation as it is. It is a dry run without `--apply`, and `--lang=` limits it to one language:
```bash
php tests/scripts/lang/sync_json_translations.php --lang=fr_FR --apply
```

`php bin/console chamilo:update_vue_translations` rewrites every value of every language in the database, and a
missing translation becomes the parent language's or English. It does not add new keys: it only reads those of
`en_US.json`.

- **Do not commit unrelated changes in `assets/locales/*.json`.** The command and the script keep the line of every term whose value does not change, and write the others with their accented characters as `\uXXXX`, like most lines of the committed files. Any other tool that encodes a whole file again also changes its lines in raw UTF-8: same content, different bytes. Keep only the lines of your change in the diff, and write the lines that you add by hand with `\uXXXX`.
