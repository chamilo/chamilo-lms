---
name: update-docs
description: >
  Update the public documentation of Chamilo (Administration Guide, Teacher Guide, Student
  Guide, Developer Guide on https://docs.chamilo.org, and the installation guide in
  `public/documentation/`) after a change in this repository. Says which guide covers what,
  where the sources are, and what to do without access to them.
  Auto-invoke when: a new or substantially modified feature is finished, a change affects
  something that the guides may describe (a requirement, a default value, a setting, an
  installation or upgrade step, a screen or its wording), a screenshot of the documentation is
  created or replaced, or the user mentions the docs, the
  documentation, a guide or docs.chamilo.org.
  Do NOT invoke for: code comments, `AGENTS.md`, `README.md`, `CONTRIBUTING.md`, the changelog
  (see `update-changelog`), or a change without any visible effect for users, administrators or
  developers of plugins and integrations.
---

# Update the documentation

## Which document covers what

| Document | Readers | Source |
|---|---|---|
| Administration Guide | administrators: installation, settings, maintenance | chamilo/docs, `3.x/en/admin-guide/` |
| Teacher Guide | teachers: courses and their tools | chamilo/docs, `3.x/en/teacher-guide/` |
| Student Guide | learners | chamilo/docs, `3.x/en/student-guide/` |
| Developer Guide | developers: architecture, plugins, API | chamilo/docs, `3.x/en/developer-guide/` |
| Installation guide | administrators: installation and upgrade | this repository, `public/documentation/installation_guide.html` |

They are separate texts: a change to one does not update the others. The Administration Guide and the
installation guide both describe the requirements, the installation and the upgrade.

`3.x/en/` is the English space of the current version. The change is always written in English.

## 1. Find the docs repository

The four guides are in [chamilo/docs](https://github.com/chamilo/docs). Where it is checked out
differs per developer: it is **not** reliably a sibling of this repository, so do not assume `../docs`.
Recognise it by its contents: a `gitbook-docs.yaml` and an `AGENTS.md` at the root, next to `1.11.x/`,
`2.x/` and `3.x/` directories. It is usually an additional working directory of the session. If you
cannot find it, ask for its path instead of guessing.

## 2. Use the `all` branch

It holds every version and language as `<version>/<language>/` directories (`3.x/en/`, `3.x/fr/`,
`2.x/es/`...). Branches named after a version or a language (`3.x`, `3.x-fr`, `2.x`...) are read-only
history: never check them out to edit.

## 3. Read the rules of that repository

Its own `AGENTS.md` defines its structure and conventions (`SUMMARY.md`, assets, version marks, commit
messages, translations) and takes precedence over this skill. For a new page, follow its
`.claude/commands/document-feature.md`. For screenshots, see also "Documentation screenshots"
below.

## 4. Search before writing

Search the name of the setting, the value or the label that changed, in both places:

```bash
git grep -niE '<setting|value|label>' -- 3.x/en                  # in the docs repository, on `all`
git grep -niE '<setting|value|label>' -- public/documentation    # in this repository
```

Correct every statement that is no longer true. Look also for the page where a reader would expect the
information and does not find it.

A change to the installation guide goes in the same pull request as the code. A change to the four guides
needs its own pull request in chamilo/docs: mention each one in the other.

## Documentation screenshots

All of this happens **on the `all` branch** of the `docs` repository, like every other
documentation change (see step 2); `3.x/en/` below is a **directory** on that branch.

When you create or replace a screenshot for the English documentation
(`3.x/en/.gitbook/assets/*.png`), also record how to reproduce it, in that space's screenshot
catalogue: `3.x/en/.gitbook/assets/screenshot-catalogue.yaml`. Per screenshot, record the filename,
the doc page it appears on, the URL, the account role needed, and any steps beyond plain navigation
(opening a dialog, specific demo data, etc.).

Why it matters: assets are **not** shared between GitBook spaces, so every translated space keeps
its own copy of the same screenshot. Without the catalogue, whoever localises `3.x/fr/` has to
re-derive the page, the role and the steps from the image alone.

Check `all` first for both of these:
- **If the catalogue does not exist**, the first screenshot you add creates it, on `all`.
- **If `document-feature.md` (which produces these screenshots) is missing from `all`**, recover it
  from the `3.x` branch with `git show 3.x:.claude/commands/document-feature.md` and commit it to
  `all`; do not check out that branch to work from it.

## Without access to the docs repository

Write the page locally, as a `.md` file formatted as it would appear under `3.x/en/<guide>/...`. Put it in
a temporary directory outside this repository (e.g. the scratchpad), so that no commit includes it. When
the feature is finished, tell the developer where the file is, and ask them to upload it manually on GitHub
together with the pull request, so that the maintainers can add it to the docs repository.
