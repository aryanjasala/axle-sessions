<p align="center"><img src=".wordpress-org/icon-256x256.png" alt="" width="88"></p>

<h1 align="center">Axle Sessions</h1>

<p align="center">
  <a href="https://try.axlewp.com/axle-sessions"><img src="https://img.shields.io/badge/Try%20in-WordPress%20Playground-3858e9?logo=wordpress&logoColor=white" alt="Try in WordPress Playground"></a>
  <a href="https://github.com/aryanjasala/axle-sessions/releases/latest"><img src="https://img.shields.io/github/v/release/aryanjasala/axle-sessions?label=release&color=2271b1" alt="Latest release"></a>
  <img src="https://img.shields.io/badge/WordPress-6.6%2B-3858e9?logo=wordpress&logoColor=white" alt="WordPress 6.6+">
  <img src="https://img.shields.io/badge/PHP-7.4%2B-777bb4?logo=php&logoColor=white" alt="PHP 7.4+">
  <a href="LICENSE.md"><img src="https://img.shields.io/badge/license-GPL--2.0--or--later-blue" alt="License: GPL-2.0-or-later"></a>
  <br>
  <a href="https://github.com/aryanjasala/axle-sessions/actions/workflows/phpcs.yml"><img src="https://github.com/aryanjasala/axle-sessions/actions/workflows/phpcs.yml/badge.svg" alt="PHPCS"></a>
  <a href="https://github.com/aryanjasala/axle-sessions/actions/workflows/phpstan.yml"><img src="https://github.com/aryanjasala/axle-sessions/actions/workflows/phpstan.yml/badge.svg" alt="PHPStan"></a>
  <a href="https://github.com/aryanjasala/axle-sessions/actions/workflows/unit-tests.yml"><img src="https://github.com/aryanjasala/axle-sessions/actions/workflows/unit-tests.yml/badge.svg" alt="Unit tests"></a>
  <a href="https://github.com/aryanjasala/axle-sessions/actions/workflows/e2e-tests.yml"><img src="https://github.com/aryanjasala/axle-sessions/actions/workflows/e2e-tests.yml/badge.svg" alt="E2E tests"></a>
  <a href="https://github.com/aryanjasala/axle-sessions/actions/workflows/plugin-check.yml"><img src="https://github.com/aryanjasala/axle-sessions/actions/workflows/plugin-check.yml/badge.svg" alt="Plugin Check"></a>
</p>

<p align="center">Lost a phone or shared a password? See every browser signed in to WordPress, sign one out, and limit sessions per role.</p>

<p align="center">
  <img src=".github/media/demo.gif" alt="Signing out a lost phone from the profile, then signing a user out everywhere from Users > Sessions" width="880">
</p>

---

WordPress already records every login: the browser, the IP address, when it started and when it ends. It just never shows it, and the only control is "Log Out Everywhere Else" on your own profile. Axle Sessions lists those sessions on each profile and across the site, signs out any one of them, and adds per-role limits, an idle timeout, a new device email and a flag for accounts that look shared. It also lets the owner of an account answer a sign-in alert with one click, keeps a 90 day sign-in history, and has a one-step "Sign everyone out" for incidents.

> [!NOTE]
> Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.
>
> Part of [Axle](https://axlewp.com/) by AryanX, a family of free plugins for running WordPress sites safely.

## Features

- **Your sessions** on every profile: device, IP address, signed in, last active, expires, and "This device" on the current one
- **Your devices** for customers and members: a page in WooCommerce's My Account (off until you turn it on) and a block for any page, where people see their own sign-ins and end one
- **Sign out** one session, or every session except this one
- **Users > Sessions**: every active session on the site, with search by user or IP, a role filter, sorting, paging and bulk sign out
- **Sessions column** on the Users list, linked to each user's sessions
- Per-role policies: sessions at once (sign out the oldest or refuse the login), idle timeout, and session length with and without "Remember Me"
- **New device email** when someone signs in from a browser and network not seen in 30 days
- Shared login detection: a "Possibly shared" badge with the reasons when an account's sessions look like more than one person, and per role a choice to also email or keep only the newest session
- Privacy: export and erase tools, privacy policy text, and shortened IP addresses on request
- WP-CLI for everything, and a Site Health check
- **This wasn't me**: the new device email has a signed, single-use link that signs the device out, makes the account choose a new password and tells an administrator. Opening it changes nothing until the person presses the button
- This wasn't me for new application passwords: on WordPress 7.2 and later, the email core sends when an application password is added gets a link that revokes that key, signs out the browser it was added from and tells an administrator
- **Sign-in history** on each profile: when and where an account signed in over the last 90 days, and how each session ended (signed out, expired, idle, from another device, by an administrator, limit reached, reported, password changed)
- A message on the login screen saying why you were signed out and when, shown only to the browser that held the session
- **Sign everyone out** for incidents: keep yourself, leave out roles, optionally retire every password, typed confirm, in batches, with WP-CLI
- Application passwords too: "This wasn't me" and "Sign everyone out" also revoke application passwords, so a key made in a hijacked session stops working. "Sign everyone out" has a box to keep them. The incident form shows the count first
- Let me in by ending the other device: a login refused over the limit shows the person's other devices after the password (and Two Factor) check, and lets them end one and sign in without typing the password again
- One screen: the policies are the Policies tab on Users > Sessions, and the old Settings address redirects there
- **Undo for revoked application passwords**: a key revoked by "This wasn't me" or "Sign everyone out" can be restored for 7 days with the same secret, one at a time or all at once. A key made after a reported sign-in started is only restored on its own
- **What the reported session changed**: each report lists the security changes that browser session made (an email address, a role, a new account, a new application password, a plugin turned on, Two Factor, and a few site settings), each with Put back and a preview first
- **See whom a policy affects before you save**: Preview who this affects shows whose idle sessions would end, who would lose a session or be refused at the next sign-in, and who would have no device list, in batches, with Save anyway
- **Approve new sign-ins** (off by default): a sign-in from a browser or network the account has not used waits on a page that checks every few seconds, and a browser that is already signed in gets an Approve or Deny button in the admin bar and on its profile. Denied, or unanswered for 5 minutes, it ends. An account with no other signed-in browser is not held
- **Check my accounts**: Users > Sessions > Check accounts lists, a slice of accounts at a time, application passwords that were never used or not used for 90 days, keys last used from a network none of the account's sessions used, and administrators signed in on several networks. Each key has a Revoke button that goes through Undo, so a wrong guess can be restored for 7 days. `wp axle-sessions check` does the same from the command line

## Install

1. Download `axle-sessions.zip` from the [latest release](https://github.com/aryanjasala/axle-sessions/releases/latest).
2. In WordPress, go to **Plugins > Add New Plugin > Upload Plugin**, choose the zip and activate it.

Or with WP-CLI:

```sh
wp plugin install https://github.com/aryanjasala/axle-sessions/releases/latest/download/axle-sessions.zip --activate
```

Needs WordPress 6.6+ and PHP 7.4+. To try it first, [try.axlewp.com/axle-sessions](https://try.axlewp.com/axle-sessions) opens a private WordPress in your browser with the latest release and some demo content. Nothing to install.

## Quick look

Set a policy for a role, then find and sign out a session from the command line:

```sh
wp axle-sessions set-policy administrator --max-sessions=2 --idle-minutes=30
wp axle-sessions list --for=maria
wp axle-sessions revoke 7-9f86d081884c7d659a2feaa0
```

A handle like `7-9f86...` is an HMAC of the session, so the token and the stored verifier never appear on a page or in WP-CLI output.

## Screenshots

<table>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-1.png" alt="Profile > Your sessions, with the current device marked"><br><sub>Profile > Your sessions, with the current device marked</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-2.png" alt="Users > Sessions with every signed-in device on the site"><br><sub>Users > Sessions with every signed-in device on the site</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-3.png" alt="Users > Sessions > Policies with policies per role"><br><sub>Users > Sessions > Policies with policies per role</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-4.png" alt="A login refused over the session limit, with the other devices to sign out"><br><sub>A login refused over the session limit, with the other devices to sign out</sub></td>
  </tr>
  <tr>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-5.png" alt="The "This wasn't me" page, listing the application passwords it will revoke"><br><sub>The "This wasn't me" page, listing the application passwords it will revoke</sub></td>
    <td width="50%" valign="top"><img src=".wordpress-org/screenshot-6.png" alt="Sign everyone out, with the application passwords to revoke"><br><sub>Sign everyone out, with the application passwords to revoke</sub></td>
  </tr>
</table>

## Documentation

| Doc | What it covers |
| --- | --- |
| [Reference](docs/REFERENCE.md) | How sessions are read and ended, policies, shared login detection, hooks, WP-CLI, data and privacy |
| [Development](docs/DEVELOPMENT.md) | Local setup, commands and tests |
| [Contributing](docs/CONTRIBUTING.md) | Pull requests, required checks and PR titles |
| [Releasing](docs/RELEASING.md) | How merged pull requests become releases |
| [Security](docs/SECURITY.md) | Reporting a vulnerability |
| [readme.txt](readme.txt) | What WordPress.org shows, with the FAQ and changelog |

## Project structure

```
axle-sessions.php   plugin header and PSR-4 autoloader
src/
├── Plugin.php             creates the services
├── Settings.php           the settings and the policy for each user
├── Sessions.php           reads and ends sessions in session_tokens, handles
├── UserAgent.php          the small browser and device parser
├── Activity.php           last active, and the idle timeout
├── Limits.php             session limit and length at login
├── NewDevice.php          the new device email
├── SharedLoginDetector.php  the checks behind shared login detection
├── SharedLogins.php       flags, emails and sign outs for accounts that look shared
├── Pruner.php             the hourly clean-up
├── Privacy.php            export, erase and policy text
├── AppPasswords.php       lists and revokes application passwords for incidents
├── DeviceSwap.php         the device list after a refused login
├── Access.php             who may see and end whose sessions
├── Overview.php           one account's sessions and sign-ins, for every screen
├── Front/                 "Your devices": My Account page, block and sign out
├── Admin/                 profile section, Users > Sessions, Users column, settings
├── Health/SiteHealth.php  the Site Health check
└── Cli/Command.php        wp axle-sessions
assets/admin.css
tests/
├── Unit/                  PHPUnit
└── e2e/                   Playwright specs and the Docker site
.wordpress-org/            screenshots
docs/                      reference, development, contributing, releasing
```

## More free plugins

Small plugins that each fill one gap in WordPress, all free with no pro version. Try them all together at [demo.axlewp.com](https://demo.axlewp.com/).

| | Plugin | What it does |
| --- | --- | --- |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-page-template-usage/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Page Template Usage](https://github.com/aryanjasala/axle-page-template-usage) | See which template every page uses, and fix the pages on a missing template |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-staging-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Staging Guard](https://github.com/aryanjasala/axle-staging-guard) | Stops staging copies from emailing real people or getting indexed, and can block live API calls |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-category-tag-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Category & Tag Trash](https://github.com/aryanjasala/axle-category-tag-trash) | A trash for categories, tags and custom terms, with undo and full restore |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-read-only-mode/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Read-Only Mode](https://github.com/aryanjasala/axle-read-only-mode) | Read-only mode for WordPress during migrations and deploys |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-block-restore/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Block Restore](https://github.com/aryanjasala/axle-block-restore) | Restore a single block from an old revision, not the whole post |
| <img src="https://raw.githubusercontent.com/aryanjasala/activity-log-with-undo/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Activity Log with Undo](https://github.com/aryanjasala/activity-log-with-undo) | An activity log where every change you can reverse has an Undo button |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-agent-approvals/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Agent Approvals](https://github.com/aryanjasala/axle-agent-approvals) | Hold risky AI agent calls for approval, preview what they change, and roll back a session |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-ai-guard/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle AI Guard](https://github.com/aryanjasala/axle-ai-guard) | See and control every AI call your plugins make: cost, data sent, budgets and a kill switch |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-config-sync/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Config Sync](https://github.com/aryanjasala/axle-config-sync) | Keep settings in git, diff them against the live site, apply with a preview and undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-leftovers/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Leftovers](https://github.com/aryanjasala/axle-leftovers) | Find what deleted plugins and themes left behind, see who owns it and why, and clean it up with undo |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-license-tracker/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle License Tracker](https://github.com/aryanjasala/axle-license-tracker) | See which premium plugins are licensed, which lapsed and stopped getting updates, and what renews when |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-review/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Review](https://github.com/aryanjasala/axle-review) | Share drafts through private links, collect outside feedback as block Notes, and know when an approval is out of date |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-runtime-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Runtime Doctor](https://github.com/aryanjasala/axle-runtime-doctor) | Check OPcache coverage, the object cache, PHP support and limits, cron and more, with the fix for your host |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-smoke-test/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Smoke Test](https://github.com/aryanjasala/axle-smoke-test) | Check key pages after every update or deploy, see what broke and roll it back |
| <img src="https://raw.githubusercontent.com/aryanjasala/axle-trash/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Axle Trash](https://github.com/aryanjasala/axle-trash) | Templates, patterns, navigation menus, fonts and deleted users go to a trash first, with their original ID |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-doctor/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Doctor](https://github.com/aryanjasala/block-doctor) | Scan the site for broken blocks and fix them in bulk, with undo. See which posts use each block before you switch a plugin off |
| <img src="https://raw.githubusercontent.com/aryanjasala/block-theme-ops/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Block Theme Ops](https://github.com/aryanjasala/block-theme-ops) | Find Site Editor changes that override your theme files, merge a theme update into them, reset them, send them to Git, move them to another site or lock them |
| <img src="https://raw.githubusercontent.com/aryanjasala/role-right-sizer/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Role Right-Sizer](https://github.com/aryanjasala/role-right-sizer) | Recommends the smallest role each user needs, from what they actually do |
| <img src="https://raw.githubusercontent.com/aryanjasala/update-rehearsal/main/.wordpress-org/icon-128x128.png" alt="" width="32"> | [Update Rehearsal](https://github.com/aryanjasala/update-rehearsal) | Try plugin, theme, core and PHP updates, a new plugin, or life without one, on a disposable copy of your site in WordPress Playground first |

## License

Copyright Aryan Jasala. Licensed under [GPL-2.0-or-later](LICENSE.md).
