# Changelog

All notable changes to this project will be documented in this file.

## [Unreleased]

## [v2.3.7] - 2026-12-15

- **Email sender:** Emails are sent under the Application Title instead of "PHPBack", falling back to "PHPBack" when no title is set. The welcome email after Google sign-in and the password-changed notice now use the site's language.
- **Test email:** When the test email fails, the message says why: the connection error (for example a blocked port) or the last reply from the mail server. It also points out when the SMTP user or password is empty, since the server is then contacted without signing in.
- **European Portuguese:** The translation was revised. It addresses members informally ("tu"), uses "palavra-passe" and "ligação", follows current spelling, and no longer mentions PHPBack in text members read.

## [v2.3.6] - 2026-12-13

- **Update notice:** The System Settings page shows a link when a newer PHPBack release is published. The check runs at most every six hours; set `updatecheck.enabled = false` to turn it off.

## [v2.3.5] - 2026-12-13

- **phpBB sign-in:** When the forum makes members confirm their own email (Account activation: By user), PHPBack trusts that confirmation. New forum members can post straight away and receive no confirmation email, and earlier forum members whose PHPBack address matches the forum one are confirmed at their next sign-in. Update the forum extension to 1.2.0 to enable this; with other activation settings members still confirm by email.
- **Footer:** "Powered by PHPBack" links to the project website.

## [v2.3.4] - 2026-12-13

- **Service credentials for the founder only:** The SMTP settings, the Google sign-in client and the reCAPTCHA keys are shown to, and changed by, the founder account (#1) only. Other administrators keep every other setting and see a note instead.
- **System Settings layout:** Settings are grouped into Site, CAPTCHA and Sign in with Google, with the captcha provider next to its keys and a line explaining which key is public and which stays on the server.
- **Email:** The sender address and SMTP settings have their own box with a "Save and send a test email" button for the founder; a failure shows the mail server's reply. Port 465 now connects with SSL, which it requires.

## [v2.3.3] - 2026-12-13

- **System Settings:** Each setting appears once. Copies left by older installations or by two seeders running at the same time are removed on upgrade, keeping the value in use, and a unique index stops new ones. The SMTP password, the reCAPTCHA keys and the Google client secret are masked, with a button to show them.
- **Helm behind a proxy:** When the proxy in front of the pod forwards HTTPS from an address outside `ingress.trustedProxyCIDRs`, pages answer 503 naming the setting to fix instead of redirecting in a loop. The examples use the k3s pod network, `10.42.0.0/16`.
- **Website:** The project now has its own site at <https://leinad4mind.github.io/phpback/>.

### Upgrading

- The upgrade removes duplicate rows from the settings table and, on MySQL and MariaDB, converts `settings.name` from `TINYTEXT` to `VARCHAR(255)` to index it. Review System Settings afterwards: each field now shows the value the site was already using.

## [v2.3.2] - 2026-12-12

- **Helm behind an Ingress with TLS:** Pages no longer fail with "Attempted to send a secure cookie over a non-secure connection". Set `ingress.trustedProxyCIDRs` to the Ingress proxy addresses so Nginx passes the HTTPS scheme they forward on to PHP, or serve HTTPS in the pod from a TLS Secret (`service.tls.existingSecret`), for example one issued by cert-manager from an internal CA. The chart refuses an HTTPS URL without either, which would otherwise redirect in a loop.
- **Private CAs:** `app.trustedCA` adds a CA bundle from a ConfigMap or Secret to the roots PHP trusts for outgoing HTTPS requests, such as the code exchange with a forum served under an internal certificate.
- **Health checks:** The pod's probes use a dedicated `/healthz` endpoint.

## [v2.3.1] - 2026-12-12

- **Database configuration:** Accept uppercase and numeric boolean database flags from container environments, including `DB_PCONNECT=TRUE` in existing Helm Secrets. The MySQLi connection now receives a boolean during startup migrations and seeding.

## [v2.3.0] - 2026-12-12

- **Follow ideas:** Follow and unfollow ideas without spending votes, and get an email when their status changes or the team replies.
- **Drafts and preview:** New ideas are saved as drafts in the browser while you write and cleared on publishing; preview the formatted idea, its attachment and links before posting.
- **Email confirmation:** Registration sends a confirmation link. Posting, commenting, editing, voting and following need a confirmed address; administrators are exempt.
- **Password recovery:** Request a link by email to choose a new password, protected by the configured captcha. Accounts created through Google can use it to set their first password.
- **Google sign-in:** Link Google from your signed-in PHPBack profile. Google accounts using third-party email addresses must confirm those addresses in PHPBack when registering. Addresses are stored in lower case, and accounts duplicated by letter case are merged on upgrade.
- **phpBB sign-in:** Members can sign in via the forum or link their forum account from their PHPBack profile. The release includes the phpBB 3.3.19+ extension. PHPBack verifies the forum installation, and administrators confirm their local password to link external sign-in.
- **Security:** CodeIgniter 4.7.7, Vue 3.5.47, Tiptap 3.35.2 and audited npm dependencies. New web installations require a setup token. Email verification and password reset links are single-use, and account recovery can revoke linked sign-in methods. Ideas awaiting approval stay private, idea and comment submissions are rate limited, HTTPS sites use secure cookies, and captcha-protected forms refuse requests when the captcha is half configured.
- **Accessibility:** Visible keyboard focus on votes, Escape closes the mobile menu, focus returns after cancelling a confirmation, and screen readers hear vote totals and personal votes.
- **Fixes:** Remember me keeps you signed in; votes stay consistent under concurrent requests; a category with ideas can no longer be deleted on its own; accent-free idea and profile URLs that still accept old links; short table data and status badges stay on one line; faster idea and profile pages.
- **Packaging:** The frontend is built into a versioned npm package in GitHub Packages. The deployment ZIP includes it, and the container image installs the same package at build time.
- **Helm:** The chart pins the release image digest and is published to `oci://ghcr.io/leinad4mind/charts/phpback` for `helm install` and chart dependencies.

### Upgrading

- Apply the database upgrade (the Helm chart does it on start, or open `/install` as a system administrator). It adds the email confirmation and password reset tables, a unique vote per user and idea, lower-case addresses and the installer lock in `writable/installed.lock`.
- Existing accounts start unconfirmed, except those linked to Google. Configure outgoing email before upgrading so members can confirm their address and keep voting, commenting and following.
- If you already linked phpBB accounts with a development build, update the forum extension, run its migrations and configure the original forum ID. [phpBB upgrade instructions](https://github.com/Leinad4Mind/phpback/blob/v2.3.0/integrations/phpbb/README.md)
- New web installations need `PHPBACK_SETUP_TOKEN`. Use `installation.existingSecret` with Helm or set the token in the server configuration for a ZIP installation.

## [v2.2.0] - 2026-12-12

- **Helm deployment:** Versioned PHP-FPM image and Helm chart for Nginx, with the existing Uservoice database Secret, automatic migrations and persistent writable storage.
- **Appearance:** Upload a logo and a custom stylesheet or download an example theme for light and dark modes.
- **Administration:** Responsive navigation, user account deletion and protection for the founder account.
- **Ideas:** Edit titles and descriptions directly from the public idea view when authorised.
- **Deployment ZIP:** Release packages include the production PHP libraries and compiled frontend assets. Composer is only needed to build from source or develop the app.

## [v2.1.0] - 2026-07-08
### Features
- **Sign in with Google:** Native Google OAuth2 login (authorization-code flow with PKCE, no new dependencies). Configure the Client ID/Secret in Admin Panel → System Settings; existing accounts are auto-linked by verified email and unknown emails are auto-registered.
- **Simplified URLs:** Public pages dropped the `home/` prefix (`/login`, `/register`, `/idea/42`, `/category/…`, `/profile/…`, `/postidea`). Old `home/…` URLs (bookmarks, links in sent emails) permanently redirect to the new ones.
- **Recently Added Ideas:** New homepage section surfacing the newest approved ideas across every status, so fresh activity doesn't get buried in the status-specific lists.
- **Configurable Homepage Sections:** Administrators can now choose which of the five homepage sections (Completed, Started, Planned, Considered, Recently Added) are shown, from Admin Panel → System Settings.
- **Admin Idea Visibility:** Administrators can now view and filter by "New / Pending" ideas directly from the public frontend (homepage and category pages).
- **Unapprove Ideas:** Administrators can now revert an approved idea back to the "New / Pending" state directly from the idea's status dropdown.

### Bug Fixes
- **Category Counters Sync:** Fixed a core logic issue where category idea counters would become permanently desynced (showing incorrect counts) when ideas were repeatedly approved or when their statuses were changed back-and-forth by administrators.
- **Infinite Ban Notice:** Fixed a 404 when indefinitely banned users were redirected to the ban notice page (`home/login/banned/-1`).
- **Empty Homepage Sections:** A homepage section no longer shows its heading when it has no ideas or has been disabled; visible sections now flow into a single grid instead of leaving gaps.

---

## [v2.0.1] - 2026-07-08
### Features
- **Multi-CAPTCHA Support:** Added native support for reCAPTCHA v2 (checkbox and invisible), reCAPTCHA v3, and Cloudflare Turnstile directly from the Admin Panel.
- **Admin Panel Refinements:** Modernized admin panel layout, removed redundant navigation links, and preserved original application logo colors without inversion.
- **Category Management:** Administrators can now edit Category descriptions directly from the Admin Panel.
- **Language Support:** Added missing translations for all CAPTCHA options across all languages with sorted language arrays.
- **Idea Status Management:** Administrators can now change the status of an idea even if it's already in the 'declined' (recusada) or 'completed' (finalizada) state.

### Bug Fixes
- **Wysiwyg Editor Styling:** Fixed editor colors to respect light/dark themes and ensure text remains readable (especially bold text).
- **Settings Duplication:** Fixed an issue where the application title would appear twice in the Admin Panel due to a database seeder duplication.

---

## [v2.0.0] - 2026-07-07
### Major Changes
- **Framework Upgrade:** Migrated from legacy CodeIgniter 2 to CodeIgniter 4.
- **System Requirements:** Upgraded requirements to PHP 8.2+ and MySQL 8.0+ / MariaDB 11.4+.

### Features & Security
- **Security Overhaul:** Full security pass including CSRF protection, output escaping, modern password hashing, and hardened fail-fast file uploads.
- **Installer & Upgrader:** New web installer and CLI upgrader for fresh installs and safe idempotent upgrades from v1.3.x.
- **Database:** Implemented database migrations and seeders, configurable table prefix, and safer upgrade paths (e.g. dropping legacy FK constraints).
- **Rebuilt Features:** Tags, attachments, status filters (including PR #164), and roles/permissions are now fully functional on the new framework.
- **Testing & CI:** Implemented PHPUnit test harness, extensive unit/feature tests, and GitHub Actions CI.
- **Modern UI & Vue Islands:** Replaced Bootstrap 3 with Tailwind CSS v4 and introduced progressively enhanced Vue "Islands" using Shadcn-Vue for interactive elements (voting, comments, tags, status).
- **Cleanup:** Removed insecure legacy HTTP auto-updater, legacy CI2 core files, and development SQLite files from tracking.

---

## [v1.3.2] - 2017-04-30
### Features
- Improved errors and validations #102
- Allow 3 character length names #96
- German language added #73
- Dutch language added #70

### Bug Fixing
- Fix errors #116 #115
- Fix ideas with '(' in the title #98 #100
- Fix default banned #95
- Fix email regex issue #88 #91
- Fix portuguese language #60

## [v1.3.1] - 2016-04-20
### Features
- Portuguese (european) language added #54

### Bug Fixing
- Get -1 after deleting idea #52
- Delete votes when an idea is deleted
- Fix possible vulnerabilities (Special thanks to John Page [hyp3rlinx] for reporting)
- AutoUpdate system improved and fixed.

## [v1.3.0] - 2016-03-26
### Features
- French language added #30
- Use mysqli as driver instead of mysql #27
- Security improvements to hashing library #32 #37
- .htaccess and compatibility improvements #40
- Automated Selenium test added #38 #39
- Reponsive design updates #46

### Bug Fixing
- #28 idea accounting even if there are not considered by admin
- #35 Fix pointer in admin panel tabs
- #45 Unable to delete comment

## [v1.2.0] - 2015-12-14
### Release Notes
- XSS security improved. (Thanks John Page [hyp3rlinx] for vulnerability reporting)
- Added Update System and composer.json. Now PHPBack version can be upgraded to the last version by 1 click from the admin panel.

## [v1.1c] - 2015-10-28
### Release Notes
- Fixes issues #9 and #12
- Added indonesia language

## [v1.1b] - 2015-10-22
### Release Notes
- Typo fixes
- Update installation process to be better supported
- Add link to FAQ.
- Fix cross-site issue
- Add Portuguese language support
- Security fix: Use preg_match instead of ereg
- Security fix: Add salt for crypt function
- Upgrade CodeIgniter version to 2.2.5

## [v1.1] - 2015-10-17
### Release Notes
- Typo fixes
- Update installation process to be better supported
- Add link to FAQ.
- Fix cross-site issue
- Add Portuguese language support
- Security fix: Use preg_match instead of ereg
- Security fix: Add salt for crypt function
- Upgrade CodeIgniter version to 2.2.5

## [v1.0a] - 2015-07-04
### Release Notes
- Add version 1.0 to system view

## [v1.0] - 2015-07-04
### Release Notes
- Minor fix

## [v1.0-beta] - 2014-11-23
### Release Notes
- Beta version of PHPBack.
