# Security Policy

## Supported Versions
The following versions are currently being supported with security updates.

| Version | Supported          |
| ------- | ------------------ |
| 3.0.*   | :white_check_mark: |
| 2.0.*   | :x: |
| 1.11.44 | (to be released) |
| 1.11.42 | :white_check_mark: |
| 1.11.40 | :white_check_mark: |
| 1.11.38 | :white_check_mark: |
| 1.11.36 | :x: |
| 1.11.34 | :x: |
| 1.11.32 | :x: |
| <=1.11.30 | :x: |

## Threat model: who is trusted with what

Chamilo is a multi-role platform, so whether something is a vulnerability depends on the role of the
person who can trigger it. The default trust levels are:

| Role | Trust | Notes |
| ---- | ----- | ----- |
| Platform administrator | Full | Can do anything on the platform, including running code through plugins and themes. |
| Other administrators | Lower than administrators, higher than teachers | Can take care of some limited administrative tasks on the platform, like manage sessions, questions, or users (for HRMs). They are usually not meant to create content, though (in contrast with teachers). HR managers may edit and change the password of learner and teacher accounts they follow, but not of administrators or other manager roles (session, question or HR managers). |
| Teacher / course manager (and session coach where they may edit) | Lower than administrators, higher than learners | Trusted to author course content and manage users in their courses. Not trusted to administer the platform or to reach data of courses they do not manage. By default, they can author and edit content, including HTML with CSS and JS. |
| Learner, invitee, anonymous visitor | Untrusted | Their input must always be filtered. |

### Administrators in multi-URL installations

In installations with multiple access URLs, administrators of the main URL (id 1) are global administrators.
An administrator who is not global may only act on objects (users, courses, sessions, files/resources, etc.)
available in the access URLs where that administrator is registered as a user. Any way for such an
administrator to read or change objects of another URL, including using "login as" on another URL's users,
is **a vulnerability**.

### Teacher-authored HTML and JavaScript (by default)

Teachers are expected to publish rich content, so by default **a teacher can store HTML, including
JavaScript, in the content they author** (for example course descriptions, documents, portfolio and
wiki content). Selected code paths pass the `COURSEMANAGERLOWSECURITY` status to
`Security::remove_XSS()`. With `security.teacher_use_js` enabled (the default), those calls return the
content **unfiltered**, preserving existing installations' behaviour.

Consequence when `security.teacher_use_js` is enabled: script written by a teacher can run in the
browser of every user who opens that content, with that user's session. This includes administrators
who browse the course. Install Chamilo in contexts where you know who your teachers are, or reduce
this exposure as described below.

A report that only shows that a teacher can store active HTML or JavaScript in their own course content
is therefore treated as **a hardening request, not as a vulnerability**. The following are still
vulnerabilities:

- the same result for a role that is not meant to author unfiltered HTML (learners, invitees, anonymous
  users, or a teacher editing a course they do not manage);
- script execution in a place that is not teacher content, or content that bypasses the access checks of
  the course;
- any filtering that is documented as being active but does not work, including content covered by
  `security.teacher_use_js` when it is disabled.

### Reducing the exposure

Administrators can set **Administration > Configuration settings > Security > Teachers can use
JavaScript in WYSIWYG editors** (`security.teacher_use_js`) to **No**. This global policy applies to
all access URLs. When disabled, calls to `Security::remove_XSS()` that explicitly pass
`COURSEMANAGERLOWSECURITY` instead run the regular `COURSEMANAGER` HTMLPurifier profile. Calls made
with other statuses are unaffected. Expect HTML to lose some content, such as scripts, event-handler
attributes, and some embeds. The setting defaults to **Yes** to preserve existing course content.

This hardening affects only code paths that actually call `remove_XSS()` with the low-security status.
It does not rewrite previously saved content. Course Description now filters previously stored
HTML through its list and edit-form APIs while the setting is **No**, without changing database
records. Other output paths must be reviewed separately; this setting is **not** a guarantee that
every HTML output path is filtered. Review custom themes, plugins, externally hosted HTML files,
and other output sinks separately; a Content Security Policy can provide additional defense in
depth. Test both setting values on a staging system before enforcing the restriction.

The administration settings below limit what the editor offers, but they do not filter stored content:

- `editor.enable_iframe_inclusion` (Allow iframes in HTML Editor)
- `editor.enabled_insertHtml` (Allow insertion of widgets)
- `editor.enabled_support_svg` (SVG uploads)
- `editor.htmlpurifier_wiki` (HTMLPurifier in Wiki)

### Optional Content Security Policy

Chamilo 3.1 can apply a configurable Content Security Policy to HTML pages rendered with
its shared application layout. `security.content_security_policy_mode` defaults to `disabled`.
Start with `report_only`, review browser violations, then test `enforce` on a staging portal.
The existing enforced and report-only policy values are preserved during upgrades.
When a policy contains `'nonce-{nonce}'`, the application generates a fresh nonce for explicitly
marked core scripts and prevents those responses from being cached. Arbitrary authored HTML and
legacy script fragments do not receive a nonce. Dedicated resource policies are preserved.
This is defense in depth, not comprehensive strict-CSP compatibility: raw files, standalone plugin
pages and other rendering paths require independent review. Never replace an existing restrictive
resource policy to make a feature work. See the Chamilo 3 administration documentation for setup.

### Portfolio entries shared outside their course

Portfolios are also shared on the social network, so **a portfolio entry whose visibility is public
("visible") can be read by any logged-in user**, including users of other courses who are not
subscribed to the course it was written in. Comments follow the
visibility of their entry, so the visible comments on a public entry can be read by the same users.

A report that only shows that such an entry or comment can be read from outside its course is
therefore **not a vulnerability**. The following still are:

- reading an entry that is hidden, restricted to teachers, or shared with selected users only, without
  being one of the people it is meant for, or reading any comment on such an entry;
- reading a comment restricted to selected users without being one of them;
- anonymous visitors reading entries;
- editing, deleting or commenting on an entry without the right to do so.

## Reporting a Vulnerability

Please follow the instructions at https://github.com/chamilo/chamilo-lms/wiki/security-issues to report vulnerabilities.
