# Reference

## How it works

WordPress already keeps a record of every login in the `session_tokens` user meta: one entry per browser, with when it expires, the IP address, the browser string and the login time. The only control core gives you is "Log Out Everywhere Else" on your own profile.

Axle Sessions reads and writes that same meta with the same structure. Core stores each session under a verifier, the SHA-256 hash of the token in the login cookie, and only ends a session when it has the raw token. This plugin ends a session from its verifier alone, so an admin can sign out a browser they never had the cookie for.

Verifiers never reach a page. The screens and WP-CLI use a **handle** instead: `<user ID>-<24 hex characters>`, an HMAC of the user ID and the verifier keyed with the site's auth salt. A handle cannot be turned back into the verifier or the token.

## Last active

Each session gets a `last_seen` time inside its own entry in `session_tokens`. It is set at login and saved again on an authenticated request (admin, REST, or the front end while logged in) when the last save is older than 5 minutes (`axle_sessions_last_seen_interval`). So a busy session writes to the database at most once every 5 minutes.

Heartbeat polls and cron do not count as activity, so a forgotten admin tab still goes idle (`axle_sessions_track_request`).

Sessions from before the plugin was active have no `last_seen` yet. They count as active until their next request records one.

## Policies

Set per role on the **Policies** tab of Users > Sessions (**Network Admin > Users > Sessions** on multisite; the old Settings > User Sessions address redirects there) or with `wp axle-sessions set-policy`. A user with several roles gets the most generous value of each: no limit beats any limit, and a longer limit beats a shorter one. Users with no role have no limits. On multisite, super admins get the Administrator policy on every site, and a user with no role on the current site gets the policy of their roles on their primary site (`axle_sessions_policy_roles`).

| Setting | 0 means | Effect |
| --- | --- | --- |
| Sessions at once | no limit | On a login over the limit, the oldest session (by login time) is signed out, or the login is refused, depending on "Over the limit" |
| Sign out after idle (minutes) | never | A session not used for longer is refused on its next request and signed out. The hourly clean-up also removes it |
| Session length (hours) | 2 days | How long a session lasts without "Remember Me", through `auth_cookie_expiration` |
| With "Remember Me" (hours) | 14 days | How long a session lasts with "Remember Me" |

Idle sessions never count towards the limit. They are signed out first.

**Refuse the new login** works on the login form (`wp_signon()`), so other plugins' login forms that use it are covered too. A login that skips it and calls `wp_set_auth_cookie()` directly, such as some social login plugins, cannot be refused before the session exists. In refuse mode that new session is ended right away instead, and `axle_sessions_login_blocked` fires.

**Accounts with a second step** (Two Factor, or `axle_sessions_uses_two_factor`). The password step changes nothing: no session is signed out to make room, "Keep only the newest session" does not run, no new device email goes out and no history entry is written. The session that step makes is only marked as waiting, and Two Factor ends it before it asks for the code. All of it runs for the session Two Factor makes once the code was accepted. A waiting session that is used after all, because no second step took the login over, is handled on its first request.

Password checks that create no session, such as XML-RPC and application passwords, are never refused.

## New device email

Off by default. When it is on, a user gets an email when they sign in from a browser and network not seen on their account in the last 30 days (the setting next to it). The network is the IPv4 /24 or the IPv6 /48 of the address, so moving between Wi-Fi and mobile data of one provider is not a new device. Browser here means the browser and system, such as "Safari on iOS", without the version, so an update is not a new device.

Sessions are deleted when they end, so the plugin keeps a short memory per user in the `axle_sessions_devices` user meta: an HMAC of each browser, system and network, with the browser label and when it was last seen. The IP address itself is not kept. At most 50 entries per user.

The first login the plugin sees for a user only fills that memory (from their current sessions too), so turning the email on does not email everyone.

## Shared login detection

Some accounts are used by more than one person: a password passed around a team, or a paid membership shared with friends. Axle Sessions looks for signs of that in the sessions it already has: the IP address (shortened, if the site stores shortened addresses), the parsed browser and the times. It calls no outside service.

The check runs when someone signs in and each time "last active" is saved for a session (at most every 5 minutes), on that user's sessions only. Sessions count as used at the same time when their last activity is within 15 minutes of the most recently used one. A network is the first three parts of an IPv4 address (the first 48 bits of IPv6), so shortened addresses work the same.

| Sign | Flagged when | Rule |
| --- | --- | --- |
| Networks at the same time | more than 2 | `max_networks` |
| The same kind of device (two computers, two phones, two tablets) on different networks at the same time | more than 1 network for one kind | `max_networks_per_type` |
| Countries at the same time, only when a filter supplies the country | more than 1 | `max_countries` |
| Different devices (browser and system) within a window | more than 4 in a day | `max_devices`, `window` |

One person with a laptop on Wi-Fi and a phone on mobile data is two networks and two kinds of device, so they are not flagged.

When a sign shows up, the sessions behind it get a **Possibly shared** badge on the profile and on Users > Sessions, and both screens list the reasons: which sessions, from where, and when they were last used. Users > Sessions gets a **Possibly shared** view once any account is flagged. The flag lives in the `axle_sessions_shared` user meta with a copy of those sessions, and is dropped 7 days after the last sign (`keep_days`).

What else happens is set per role in the "Account looks shared" column on the Policies tab, or with `wp axle-sessions set-policy <role> --shared=<mode>`:

| Choice | `--shared` | Effect |
| --- | --- | --- |
| Do not check | `off` | The role is left out, for accounts meant to be shared, such as a kiosk |
| Show a badge | `flag` | The default. Only the badge and the reasons |
| Badge and email | `notify` | Also emails the user and the site administrator |
| Keep only the newest session | `sign_out_others` | Also signs out every session except the newest login |

A user with several roles gets the most generous choice: "Do not check" beats the rest, and a badge beats an email. The email or the sign out only happens when the reasons involve a session not seen in an earlier flag, so an account that stays shared is not emailed every 5 minutes. A login is never refused on this guess.

## Signing out everywhere

"Sign out everywhere" never runs on one click. On Users > Sessions, the row action and the bulk action both show a question first, with how many devices are signed in, and nothing ends until it is answered. On someone else's profile the button asks the same way.

On your own account the row action is "Sign out everywhere else", and the question has two answers. **Sign out everywhere else** is the default: this browser stays signed in, like core's "Log Out Everywhere Else". **Sign out everywhere, this browser too** ends every session and goes to the login screen. The browser you are using has no checkbox and no "Sign out" in the list, so a bulk action never signs it out by accident.

On profiles that show the sessions table, core's own "Log Out Everywhere Else" row is hidden, since the table does the same (`axle_sessions_hide_core_sessions`).


## This wasn't me

On by default, and only used when the new device email is on. The email gets a link to `wp-login.php?action=axle_sessions_not_me&axle_sessions_key=<user ID>.<token>`. It works for 7 days (`axle_sessions_not_me_lifetime`) and once.

- The link opens a page with no login needed. It says which device signed in and what pressing the button does. Opening it (a mail scanner does) changes nothing.
- Pressing **This wasn't me, secure the account** signs the account out everywhere (setting: or only the reported session; the new password then ends the others too), replaces the password with one nobody knows, **revokes every application password of the account**, emails a reset link to the address the new device email went to, records the report and emails the administrators (`axle_sessions_not_me_recipients`).
- When the address on the account changed after the new device email went out, no reset link is sent. The administrators' email gives both addresses, so they can put the old one back if the owner did not make the change. The report then has `email_changed` set.
- The token is random. Only a keyed hash is stored in the `axle_sessions_not_me` user meta, with the user, the session handle and the expiry. Hashes are compared in constant time, the link is deleted before anything happens, and at most 5 links per user are kept.
- A wrong, expired or used link gets the same page. More than 10 wrong keys from one address in 15 minutes get a 429 (`axle_sessions_not_me_attempts`, `axle_sessions_rate_limit_window`). Behind a proxy or CDN, pass the visitor's address with `axle_sessions_rate_limit_ip`, or every visitor shares one count.
- The confirm page lists the application passwords that will be revoked. Opening it changes nothing.
- Reports (user, device, IP address as stored, time, sessions signed out, names of the application passwords revoked) show on the profile, on Users > Sessions for 30 days, in Site Health for 7 days, in `wp axle-sessions reports` and nowhere else. Up to 50 are kept.

## This wasn't me for new application passwords

WordPress 7.2 emails the owner of an account when an application password is added to it ("[Site] Application Password Created"). Through core's `wp_application_password_created_email` filter, Axle Sessions adds a link to that email, under core's line about contacting the site administrator. Earlier WordPress versions never send the email or run the filter, so nothing changes there. When core does not send the email (`wp_send_application_password_created_email` returns false, or the key has no name), no link is made.

- The link uses the same token, storage, single use, 7 day lifetime and rate limit as the sign-in link. Its record also has `kind` (`app_password`), the key's `uuid` and name, and where the key was made: `via` is `session` (a signed-in browser of the account), `admin` (another account, such as an administrator on the user's profile), `app_password` (a request signed in with another key of the account) or `other` (no signed-in user, such as WP-CLI).
- The page it opens names the key, when it was added, when and from which address it was last used, and what pressing the button does. Opening it changes nothing.
- Pressing **This wasn't me, revoke it** revokes that key (core's delete, so `wp_delete_application_password` and `axle_sessions_app_passwords_revoked` with context `not_me` fire), signs out the browser session it was made in when `via` is `session`, records a report with `kind` `app_password` and emails the administrators with how the key was made. The account's password is not changed, and no reset email is sent. A key made by another account or without a browser session is only revoked and reported: the administrator who made it stays signed in.
- Links for keys that no longer exist are dropped first when a new link is stored, and each account keeps 5 links (`axle_sessions_not_me_max_links`).
- Turned off with the "This wasn't me" setting, or per key with `axle_sessions_app_password_not_me_enabled`.

## Sign-in history

Kept in the `axle_sessions_history` user meta, newest first: handle, device, IP address (shortened when that setting is on), start, last active, end, how it ended and who did it. It is written only when a session starts or ends, never on ordinary requests, trimmed on every write to the retention time (**Keep sign-in history for**, default 90 days, 0 keeps none) and to 100 entries (`axle_sessions_history_limit`), and cleaned hourly for users who never return. A session that ran out on its own is shown as expired once its time has passed. Sessions that started before the plugin was updated appear while active, and get an entry when they end.

## Password changes

WordPress does not delete sessions when a password changes. Their cookies stop working, but the sessions stay stored until they expire. Axle Sessions removes them at once, so they no longer show as signed in or count towards the session limit, and the history records them as "Password changed". When people change their own password on their profile, core gives the browser they use a new cookie for the same session, so that session is kept. A password reset from "Lost your password?" ends every session.

## The login screen message

When WordPress refuses an old login cookie (expired, made with an old password, or for a session that was ended), the history is searched for that cookie's own session. Only a browser that held the session can match it. It then gets a 5 minute cookie, and the login screen shows "You were signed out because ..., at 14:02" once and clears it. Your own sign out shows nothing.

## Sign everyone out

On Users > Sessions, under the list. It shows how many sessions will end, then asks for the words `SIGN OUT` (`axle_sessions_incident_confirm_word`). Choices: keep yourself signed in, leave out roles (single sites), and **Also require new passwords**, which makes every password stop working, including for people not signed in. Nobody is emailed. Your own password is never changed. When you do not keep yourself signed in, your own sessions end last, after everyone else. It runs in slices of a few seconds, with a progress page that carries on by itself, so a large site never hits a time limit. Each person it signs out needs `edit_user` for them. It is logged (last 20 runs), and `axle_sessions_incident_started` and `_finished` fire.

**Application passwords.** Signing a session out, or changing a password, does nothing to an application password, so someone who made one in a hijacked session keeps REST and XML-RPC access. "Sign everyone out" therefore also revokes every application password of the people it visits (untick **Also revoke application passwords**, pass `--keep-app-passwords` or `revoke_app_passwords: false` to keep them). The form shows how many will go first. The person running the job keeps their own, since they may be how the job is run. "This wasn't me" revokes all of the reported account's application passwords. Each one is deleted through core's `WP_Application_Passwords::delete_application_password()`, so core's `wp_delete_application_password` action fires for each too.

## Ending another device to sign in

When **Over the limit** is "Refuse the new login", a person refused at the sign-in form is not left stuck. After WordPress accepted the password, and Two Factor when the account uses it, the browser goes to `wp-login.php?action=axle_sessions_devices`, which lists the account's other devices. Choosing one ends it and signs the person in here, without asking for the password again, and then sends them on to the page they asked for.

How it stays safe:

- Nothing is signed in while the list shows. The login's new session is removed and the login cookies are cleared first.
- For an account without a second step, the decision is made on `wp_login` at priority 99. For an account with one, it is only made on `two_factor_user_authenticated`, after the code was accepted, and the token records that. A token made any other way never shows or ends the devices of such an account. A wrong password never reaches it.
- What brings the person back to the page is a random token in an HttpOnly cookie, never in the address. Only a keyed hash is stored in the `axle_sessions_swap` user meta, with a hash of the browser's user agent, "Remember Me", the page to return to, and an expiry (10 minutes, `axle_sessions_device_swap_lifetime`, 1 to 30). One token per account.
- Choosing a device needs the cookie and a form token derived from it. The token is deleted before anything else happens, so a replayed request does nothing. If the account is still over its limit after one device (the limit was lowered), a fresh token is issued for one more.
- Only a session of the same account can be ended. A wrong, expired, used or other-browser token gets the same page (403), and more than 10 misses from one address in 15 minutes get a 429 (`axle_sessions_device_swap_attempts`).
- **Who gets it.** Only accounts that use Two Factor, or that can neither `manage_options` nor `promote_users` (on multisite, never a super admin without Two Factor). So a stolen password alone cannot push an administrator out of their session. An administrator without Two Factor gets the plain refusal. Widen or narrow this with `axle_sessions_device_swap_enabled`, which receives the result of this rule.
- It only applies to the sign-in form on wp-login.php. A login that skips the form is still refused as before.
- Turn it off with **Let a refused person sign out one of their other devices to get in**, `wp axle-sessions settings --device-swap=off` or the `axle_sessions_device_swap_enabled` filter. For accounts the rule allows without Two Factor (ordinary users), a stolen password alone can end one of their devices to get in. The owner still gets the new device email and the ended device shows "signed out from another device".

## Undo for revoked application passwords

"This wasn't me" and "Sign everyone out" revoke application passwords through core's own delete call. Before each one goes, the plugin keeps the stored item (uuid, name, hash, dates, last IP, never a secret, which nobody has) in the `axle_sessions_app_vault` user meta for 7 days. **Users > Sessions** then lists them under "Revoked application passwords you can restore", with the last use and last IP address of each key.

Restore writes the item back into the account's own `_application_passwords` list, so the same secret works again. It does not call core's creation hooks, so no "Application Password Created" email goes out and no new "This wasn't me" link is made.

A key created after the start of the reported session (or of the incident) may be the intruder's. It is flagged "Made after the report" and is never restored by "Restore all": it needs its own button, or `--include-flagged` on the command line. A key someone reported through the application password email is always flagged. The hourly clean-up removes entries after 7 days. Erasing a user's data removes theirs.

## What the reported session changed

While a browser session is signed in, the plugin lists a short set of security changes it makes, in the `axle_sessions_journal` user meta of the account the session belongs to, tagged with the session handle: an email address (before and after), a role change, a new account, a new application password, a plugin turned on, a change to `admin_email`, `users_can_register` or `default_role`, and Two Factor's provider settings. Requests with an application password, WP-CLI and cron have no session and are not listed. Entries are kept 30 days, 100 per account.

Each report on **Users > Sessions** lists the changes of the reported session. **Review and put back** opens a preview that says what will happen. Put back is refused with the reason when the value changed again since (a later change is never overwritten), when the person pressing it may not edit that account or setting, when a new account has posts, or when a key is already gone. A key put back is revoked into the vault, so it can be restored. Put back is not listed as a new change.

## Preview who a policy affects

On the Policies tab, **Preview who this affects** applies the policies in the form to every signed-in user without saving or ending anything. It uses the same rules as the real thing: the most generous value across a user's roles, per-site roles on multisite, idle timeouts against each session's last activity, evict against refuse, and whether a refused person gets the device list. It reports only what changes: sessions that would end now for being idle (and are not idle under the saved policy), people who would lose their oldest session at the next sign-in, people who would be refused, and those refused with no device list to sign out another device.

The scan runs in slices of a few seconds with **Keep scanning**, like "Sign everyone out", and the result is kept for an hour in the `axle_sessions_preview` user meta of the person looking. **Save anyway** saves the previewed settings.

## Approve new sign-ins

Off by default (Policies tab, **Approve new sign-ins**, or `wp axle-sessions settings --approve-device=on`). When a sign-in comes from a browser and network the account has not used lately, and the account has another live session, the new session is held:

- The session is stored like any other, with an `axle_sessions_pending` time inside its `session_tokens` entry. While it is set, `determine_current_user` returns nobody for that session, so wp-admin, the front end and REST cookie authentication see a signed-out visitor. `auth_redirect` and the sign-in form send that browser to `wp-login.php?action=axle_sessions_wait`, a page that checks again every 5 seconds.
- The account's other browsers get **New sign-in waiting** in the admin bar and an **Approve** / **Deny** card on their own profile. Nothing is shown on other screens. Another person cannot answer: an administrator ends a session from Users > Sessions.
- Approve clears the time, remembers the device and fires `axle_sessions_device_approved`. Deny, or `axle_sessions_approval_minutes` (default 5, 1 to 60) without an answer, ends the session; the sign-in history records it as `denied` or `approval_expired`. A denied device is not remembered, so it is held again next time.
- The first sign-in the plugin sees for an account, a known device, and an account with no other live session are never held. For an account with Two Factor the hold starts after the second step. The new device email, when it is on, is sent either way.

## Check accounts

Users > Sessions > Check accounts reads the accounts you may manage, 100 at a time (`axle_sessions_check_slice`), and lists what looks wrong. It only reads; press **Check accounts**, then **Check the next accounts** for the following slice. Three rules, none of which needs a location database:

- **key_unused**: an application password never used, or not used for 90 days (`axle_sessions_check_stale_days`, 7 to 3650).
- **key_other_address**: an application password last used from a network (the IPv4 /24 or IPv6 /48) that no session of that account used. Only for accounts that have sessions to compare with.
- **admin_networks**: an administrator with live sessions on more than one network. The action opens the usual "Sign out everywhere" question.

**Revoke** on a key posts a form with a nonce, checks that you may manage that account, and revokes the key through the same vault as "Sign everyone out", so it can be restored for 7 days. Your own account is listed without a button: use your profile. An account you may not manage is never listed. Nothing is stored by the check.

`wp axle-sessions check [--revoke --yes] [--format=<format>]` runs the same scan over every account. `--revoke` revokes the listed keys into the vault.

## Your devices on the front end

Customers and members often never see wp-admin, so the same list is available on the front end. It only ever reads the signed-in person's own sessions: no request carries a user ID, and no session handle is printed.

- **My Account** (WooCommerce): tick "Show Your devices in WooCommerce My Account" on the Policies tab, or run `wp axle-sessions settings --my-account=on`. It is off by default. The page is `/my-account/devices/`, and the menu item sits before Log out.
- **Block**: add `axle-sessions/your-devices` ("Your devices") to any page. It has no settings beyond alignment. Signed-out visitors get a sign-in link and nothing else.

Both show each device, its IP address, when it was last active and which one is "This device", with a Sign out button per row, "Sign out all other devices" (which asks first) and the last 10 sign-ins. A sign-in that waits for approval says so. Signing out "This device" ends at the login page.

Each button carries a reference made for that view and that browser, so a copied form does nothing elsewhere. The form is checked in this order: nonce, signed in, and the session belongs to the current user. While an administrator is viewing the site as someone with the User Switching plugin, the list shows without buttons.

Pages that show the list send no-cache headers and define `DONOTCACHEPAGE`. The list is not rendered in feeds, REST, cron or wp-admin.

If another plugin or page already uses the `devices` address in My Account, the page is not added and Site Health says so. `wp axle-sessions settings` shows `my_account_page`: `on`, `off`, `taken` or `no-woocommerce`.

With "Refuse the new login" and device swap on, a login refused over the limit on WooCommerce's My Account login form now goes to the same device page as wp-login.php, and comes back to the shop page afterwards. The checkout page's login form, REST and XML-RPC are not touched. A wrong password gets the same answer as before.

| Hook | Type | Use |
| --- | --- | --- |
| `axle_sessions_front_enabled` | filter | `( bool $enabled, string $context )`. `my-account` defaults to the setting, `block` to true |
| `axle_sessions_front_endpoint` | filter | `( string $slug )`. The My Account address. Default `devices` |
| `axle_sessions_front_rows` | filter | `( int $rows )`. Sign-ins shown below the devices. Default 10, 0 to 50 |
| `axle_sessions_front_messages` | filter | `( array $messages )`. The words on the page: `menu`, `intro`, `this_device`, `waiting`, `sign_out`, `sign_out_others`, `confirm_others`, `cancel`, `history`, `still_signed_in`, `sign_in`, `unsupported`, `revoked`, `others`, `gone`, `stale`, `denied` |
| `axle_sessions_front_can_sign_out` | filter | `( bool $can, WP_User $user )`. Whether the person gets sign out buttons. Default true, false while switched with User Switching |
| `axle_sessions_form_login` | filter | `( bool $is, string $context )`. Whether a refused login can go to the device page. `$context` is `wp-login`, `woocommerce` or empty |
| `axle_sessions_front_viewed` | action | `( WP_User $user, string $context )`. A person was shown their devices |

A sign out from here fires `axle_sessions_session_revoked` with the context `front`.

## Actions other plugins can listen to

Elevate and Axle Agent Approvals close their own doors from these:

| Action | Arguments | When |
| --- | --- | --- |
| `axle_sessions_not_me_reported` | `( WP_User $user, array $report )` | Someone pressed "This wasn't me". `$report` has `kind` (`sign_in` or `app_password`), `user`, `time`, `device`, `ip`, `scope`, `ended` (including sessions the new password ended), `reset`, `email_changed` and `app_passwords` (name, created, last_used of each revoked key) |
| `axle_sessions_app_passwords_revoked` | `( int $user_id, array $revoked, string $context )` | Application passwords were revoked. Each of `$revoked` has `uuid`, `name`, `created`, `last_used`, never the secret. `$context` is `not_me` or `incident` |
| `axle_sessions_user_signed_out_everywhere` | `( int $user_id, int $count, string $context )` | Every session of one user ended. `$context` includes `not_me` and `incident` |
| `axle_sessions_incident_started` | `( array $job )` | "Sign everyone out" started. `$job` has `by`, `via`, `keep`, `exclude_roles`, `passwords`, `app_passwords` |
| `axle_sessions_incident_finished` | `( array $entry, array $job )` | It visited every user. `$entry` has `time`, `by`, `via`, `users`, `sessions`, `passwords`, `app_passwords`, `excluded`, `skipped`, `exclude_roles`, `kept_own` |
| `axle_sessions_device_swap_offered` | `( WP_User $user, int $max, int $active )` | A refused login was offered the device list |
| `axle_sessions_device_swapped` | `( WP_User $user, array $ended )` | A person ended a device and signed in. The ended session also fires `axle_sessions_session_revoked` with context `swap` |

## Filters added for these features

| Filter | Arguments | Use |
| --- | --- | --- |
| `axle_sessions_not_me_revoke_app_passwords` | `( bool $revoke, int $user_id )` | Whether "This wasn't me" revokes application passwords. Default true |
| `axle_sessions_app_password_preview_limit` | `( int $limit )` | Accounts the incident preview counts keys for. Default 500, 50 to 5000 |
| `axle_sessions_device_swap_enabled` | `( bool $enabled, WP_User $user )` | Whether a refused login offers the device list. Default: the setting, and the rule that it is for Two Factor accounts and accounts that cannot manage options or promote users |
| `axle_sessions_device_swap_lifetime` | `( int $seconds )` | How long the device list stays open. Default 600, 60 to 1800 |
| `axle_sessions_device_swap_attempts` | `( int $attempts )` | Wrong tokens one address may try in 15 minutes. Default 10, at least 3. A 429 keeps the person's own step, so they can finish after the wait |
| `axle_sessions_rate_limit_ip` | `( string $ip, string $feature )` | The address wrong tries on the "Was this you?" page (`not_me`) and the device list (`device_swap`) are counted by. Default `REMOTE_ADDR`. Behind a proxy or CDN, return the visitor's address from a header your proxy sets, only when the request came through it |
| `axle_sessions_rate_limit_window` | `( int $seconds )` | How long wrong tries are counted. Default 900, 60 to 86400 |
| `axle_sessions_uses_two_factor` | `( bool $uses, WP_User $user )` | True for an account with a second step from a plugin other than Two Factor. The limit, the new device email and the history then wait for a session made after that step, and `wp_login` is not fired again after the device list. The device list is only offered on Two Factor's `two_factor_user_authenticated`, so with another plugin a login over the limit in refuse mode is refused instead |

## WP-CLI for these features

- `wp axle-sessions sign-out-everyone [--keep-user=<user>] [--exclude-roles=<roles>] [--require-new-passwords] [--keep-app-passwords] [--yes]`: revokes application passwords unless `--keep-app-passwords`.
- `wp axle-sessions settings --device-swap=<on|off>`.
- `wp axle-sessions reports` has an `app_passwords` column, and a `kind` column (`sign_in` or `app_password`).
- `wp axle-sessions revoked-keys [--for=<user>] [--format=<format>]`: lists revoked application passwords that can still be restored.
- `wp axle-sessions restore-key <user> [<uuid>] [--include-flagged]`: restores one key, or every key that is not flagged.
- `wp axle-sessions changes <user> [--handle=<handle>]`: lists the security changes a session made.
- `wp axle-sessions put-back <user> <id> [--yes]`: shows what Put back does, then does it. Run it with `--user=<administrator>`.
- `wp axle-sessions policy-preview [--role=<role>] [--max-sessions=<n>] [--idle-minutes=<n>] [--limit-mode=<mode>] [--device-swap=<on|off>]`: shows whom a policy would affect, without saving it.
- `wp axle-sessions check [--revoke] [--yes] [--format=<format>]`: lists application passwords and sessions that look wrong, and with `--revoke --yes` revokes the keys into the vault.

## Hooks

| Hook | Type | Use |
| --- | --- | --- |
| `axle_sessions_approval_required` | filter | `( bool $hold, WP_User $user, array $session )`. Whether a sign-in from a new device is held. Default true |
| `axle_sessions_approval_minutes` | filter | `( int $minutes )`. Minutes a held sign-in waits. Default 5, 1 to 60 |
| `axle_sessions_device_held` | action | `( WP_User $user, array $session )`. A sign-in was held for approval |
| `axle_sessions_device_approved` | action | `( WP_User $user, array $session )`. A held sign-in was approved |
| `axle_sessions_device_denied` | action | `( WP_User $user, array $session )`. A held sign-in was denied |
| `axle_sessions_check_stale_days` | filter | `( int $days )`. Days without use that make an application password look forgotten in Check accounts. Default 90, 7 to 3650 |
| `axle_sessions_check_slice` | filter | `( int $size )`. Accounts one slice of Check accounts looks at. Default 100, 10 to 1000 |
| `axle_sessions_check_findings` | filter | `( array $found, WP_User $user, array $sessions )`. What the check found on one account. Each finding has type, user, id, name and detail |
| `axle_sessions_app_vault_days` | filter | `( int $days )`. Days a revoked application password can be restored. Default 7, 0 to 30. 0 keeps nothing |
| `axle_sessions_app_vault_screen_limit` | filter | `( int $limit )`. Accounts with revoked keys the Sessions screen looks at. Default 200, 10 to 2000 |
| `axle_sessions_incident_suspect_days` | filter | `( int $days )`. Keys made this many days before a "Sign everyone out" are not restored in bulk. Default 30, 0 to 365 |
| `axle_sessions_can_restore_keys` | filter | `( bool $allowed, int $user_id, string $context )`. Whether the current user may restore that account's revoked keys. Default: may see and end its sessions, and is not the account itself unless the owner reported the key with "This wasn't me" |
| `axle_sessions_app_password_restored` | action | `( int $user_id, array $row, string $context, bool $flagged )`. A revoked key was put back. `$row` has `uuid`, `name`, `created`, `last_used` |
| `axle_sessions_journal_options` | filter | `( string[] $options )`. Options whose change is listed for the session that made it. Default `admin_email`, `users_can_register`, `default_role` |
| `axle_sessions_journal_meta` | filter | `( string[] $keys )`. User meta keys whose change is listed. Default Two Factor's provider settings |
| `axle_sessions_journal_entry` | filter | `( array|false $entry, int $actor )`. A change before it is listed. Return false to leave it out |
| `axle_sessions_journal_days` | filter | `( int $days )`. Days a listed change is kept. Default 30, 1 to 365 |
| `axle_sessions_journal_max` | filter | `( int $max )`. Changes kept per account. Default 100, 10 to 500 |
| `axle_sessions_journal_scan_limit` | filter | `( int $limit )`. Accounts with a list of changes looked at when someone asks to export or erase their data, to find changes others made to them. Default 500, 10 to 5000 |
| `axle_sessions_journal_recorded` | action | `( array $entry, int $actor )`. A change was listed for its session |
| `axle_sessions_can_put_back` | filter | `( bool $allowed, array $entry )`. Whether the current user may put a listed change back, on top of the per-account checks |
| `axle_sessions_change_put_back` | action | `( array $entry, int $actor )`. A listed change was put back |
| `axle_sessions_policy_preview_slice` | filter | `( int $size )`. Signed-in users one slice of the policy preview looks at. Default 100, 10 to 1000 |
| `axle_sessions_policy_previewed` | action | `( array $state )`. A preview looked at every signed-in user. `$state` has `scanned`, `sessions`, `idle`, `idle_by`, `evicted`, `refused`, `no_way`, `rows` and `more` |
| `axle_sessions_capability` | filter | `( string $capability )`. Who may see everyone's sessions and sign other people out. Default `edit_users`; `list_users` is needed as well, and `edit_user` for the person being signed out |
| `axle_sessions_settings_capability` | filter | `( string $capability )`. Who may change the policies. Default `manage_options`, or `manage_network_options` on multisite |
| `axle_sessions_policy_roles` | filter | `( string[] $roles, WP_User $user )`. The roles whose policies apply. Default the user's roles; on multisite `administrator` for super admins, and the roles on the primary site for a user with no role on the current one |
| `axle_sessions_max_sessions` | filter | `( int $max, WP_User $user )`. Sessions a user may have at once. 0 means no limit |
| `axle_sessions_limit_mode` | filter | `( string $mode, WP_User $user )`. `evict_oldest` or `block`. Anything else falls back to `evict_oldest` |
| `axle_sessions_idle_timeout` | filter | `( int $minutes, WP_User $user )`. 0 turns the idle timeout off |
| `axle_sessions_session_lifetime` | filter | `( int $seconds, WP_User $user, bool $remember )`. Length of a new session. 0 or less keeps the WordPress default |
| `axle_sessions_last_seen_interval` | filter | `( int $seconds )`. How often "last active" is saved per session, at most. Default 300, 0 to 86400 |
| `axle_sessions_track_request` | filter | `( bool $track, int $user_id )`. Whether a request counts as activity. Default true, except Heartbeat and cron |
| `axle_sessions_parse_user_agent` | filter | `( array $parsed, string $ua )`. `browser`, `version`, `os`, `device` (desktop, mobile, tablet, bot or unknown) and `label`. Plug in a parser library here |
| `axle_sessions_mask_ip` | filter | `( bool $mask, string $ip, int $user_id )`. Whether to store a shortened IP address (the last part of IPv4 set to zero, the last 80 bits of IPv6) |
| `axle_sessions_new_device_email` | filter | `( array\|false $email, WP_User $user, array $session )`. `to`, `subject`, `message` and `headers`. Return false or an empty `to` to skip it |
| `axle_sessions_device_memory_days` | filter | `( int $days )`. Days a browser and network stay known. From the setting, 1 to 365 |
| `axle_sessions_device_limit` | filter | `( int $max )`. Browser and network pairs remembered per user. Default 50 |
| `axle_sessions_device_fingerprint` | filter | `( string $hash, array $session )`. The fingerprint that decides whether a sign-in is a new device. Same fingerprint, same device |
| `axle_sessions_device_network_bits` | filter | `( int $bits, string $ip )`. Leading address bits that tell one network from another. Default 24 for IPv4 and 48 for IPv6 |
| `axle_sessions_blocked_login_message` | filter | `( string $message, WP_User $user, int $max, int $active )`. The login form error in refuse mode. It states the limit and the sessions the user has now apart, since a lowered limit can leave someone over it. Basic HTML allowed |
| `axle_sessions_confirm_message` | filter | `( string $message, int[] $users, int $sessions, bool $you )`. The question asked before users are signed out everywhere. `$you` is true when the person asking is one of them, and then the default answer keeps their browser signed in |
| `axle_sessions_notice` | filter | `( string $text, string $code, int $count, string $user )`. The notice after a sign out from a screen. `$code` is `revoked`, `not_found`, `signed_out_others`, `signed_out_user` or `bulk`; `$user` is the login for `signed_out_user` |
| `axle_sessions_shared_login_rules` | filter | `( array $rules, WP_User $user )`. When an account looks shared: `overlap` (seconds, default 900), `max_networks` (2), `max_networks_per_type` (1), `max_countries` (1), `window` (seconds, 86400), `max_devices` (4) and `keep_days` (7). 0 turns a check off |
| `axle_sessions_shared_login_action` | filter | `( string $action, WP_User $user, array $evidence )`. `flag`, `notify` or `sign_out_others`, from the role's setting. Anything else falls back to `flag` |
| `axle_sessions_shared_login_exempt` | filter | `( bool $exempt, WP_User $user )`. True leaves the user out of shared login detection. Default true when one of their roles is set to "Do not check" |
| `axle_sessions_shared_login_country` | filter | `( string $country, string $ip, int $user_id )`. The country of an address, from your own lookup. Default empty, which leaves countries out of the check |
| `axle_sessions_shared_login_email` | filter | `( array\|false $email, WP_User $user, array $flag, string $audience )`. The email about an account that looks shared. `$audience` is `user` or `admin`. Return false or an empty `to` to skip it |
| `axle_sessions_shared_login_evidence_text` | filter | `( string $text, array $evidence )`. How one reason reads on the screens, in WP-CLI and the emails |
| `axle_sessions_hide_core_sessions` | filter | `( bool $hide, int $user_id )`. Whether core's "Log Out Everywhere Else" row is hidden on a profile that shows the sessions table. Default true |
| `axle_sessions_list_per_page` | filter | `( int $per_page )`. Rows per page on Users > Sessions. Default 20 |
| `axle_sessions_max_users_scanned` | filter | `( int $max )`. Signed-in users one listing reads at most. Default 10000 |
| `axle_sessions_prune_batch` | filter | `( int $size )`. Users one run of the hourly clean-up looks at. Default 500 |
| `axle_sessions_session_started` | action | `( WP_User $user, array $session )`. A user signed in and their new session was saved, after the limit was applied. For an account with a second step, only after that step |
| `axle_sessions_session_revoked` | action | `( int $user_id, array $session, string $context )`. One session was signed out. `$context` is `profile`, `admin`, `bulk`, `cli`, `shared` (keep only the newest session), `swap`, `not_me` or `password` (the password changed, so its cookie stopped working) |
| `axle_sessions_session_active` | action | `( int $user_id, array $session )`. "Last active" was saved for a session, at most once per interval |
| `axle_sessions_shared_login_detected` | action | `( WP_User $user, array $sessions, array $evidence )`. An account looks shared, and the reasons involve a session not seen before. Each of `$sessions` has `handle`, `device`, `device_type`, `ip`, `country`, `login` and `last_seen`. Each of `$evidence` has `type` (`networks`, `countries`, `same_type` or `devices`), `count`, `limit`, `handles` and `time` |
| `axle_sessions_user_signed_out_everywhere` | action | `( int $user_id, int $count, string $context )`. Every session of a user was ended. `$context` also can be `privacy` |
| `axle_sessions_session_evicted` | action | `( int $user_id, array $evicted, array $new )`. An old session was signed out to make room for a new login |
| `axle_sessions_login_blocked` | action | `( WP_User $user, int $max, int $active )`. A login was refused over the limit |
| `axle_sessions_idle_session_ended` | action | `( int $user_id, array $session, string $context )`. An idle session was signed out. `$context` is `request`, `login` or `prune` |
| `axle_sessions_new_device_login` | action | `( WP_User $user, array $session )`. A login from a browser and network not seen recently |
| `axle_sessions_before_bulk` | action | `( string $action, string[] $handles )`. Before a bulk sign out on Users > Sessions. `$action` is `revoke` or `sign_out` |
| `axle_sessions_after_bulk` | action | `( string $action, string[] $handles, int $count )`. After a bulk sign out |
| `axle_sessions_pruned` | action | `( array $result )`. After a batch of the clean-up: `users`, `expired`, `idle`, `last` and `done` |
| `axle_sessions_not_me_enabled` | filter | `( bool $enabled )`. Whether the link is added and works. From the setting |
| `axle_sessions_not_me_scope` | filter | `( string $scope, WP_User $user )`. `all` or `session` |
| `axle_sessions_not_me_lifetime` | filter | `( int $seconds )`. How long a link works. Default 7 days, 1 hour to 30 days |
| `axle_sessions_not_me_attempts` | filter | `( int $attempts )`. Wrong keys one address may try in 15 minutes. Default 10, at least 3 |
| `axle_sessions_not_me_recipients` | filter | `( string[] $emails, WP_User $user, array $report )`. Who is told. Default the site administration address |
| `axle_sessions_not_me_alert_email` | filter | `( array\|false $email, WP_User $user, array $report )`. The email to the administrators |
| `axle_sessions_not_me_reset_email` | filter | `( array\|false $email, WP_User $user )`. The email with the reset link. Never sent when the address on the account changed after the new device email |
| `axle_sessions_not_me_log_limit` | filter | `( int $max )`. Reports kept. Default 50 |
| `axle_sessions_not_me_max_links` | filter | `( int $max )`. Links one account keeps; older ones stop working. Default 5, 1 to 50 |
| `axle_sessions_app_password_not_me_enabled` | filter | `( bool $enabled, WP_User $user, array $new_item )`. Whether core's "Application Password Created" email gets a link. From the setting |
| `axle_sessions_history_days` | filter | `( int $days )`. Days history is kept. 0 keeps none |
| `axle_sessions_history_limit` | filter | `( int $limit )`. Entries kept per user. Default 100, 10 to 500 |
| `axle_sessions_history_rows` | filter | `( int $rows )`. Rows on the profile before "Show all sign-ins". Default 20 |
| `axle_sessions_history_reason_label` | filter | `( string $label, string $reason )`. The words for how a session ended |
| `axle_sessions_signed_out_message` | filter | `( string $text, string $reason, int $when )`. The login screen message |
| `axle_sessions_incident_capability` | filter | `( string $capability )`. Needed for Sign everyone out, on top of seeing every session. Default `edit_users` |
| `axle_sessions_incident_confirm_word` | filter | `( string $word )`. The words typed to confirm. Default `SIGN OUT` |
| `axle_sessions_not_me_reported` | action | `( WP_User $user, array $report )`. Someone pressed "This wasn't me" |
| `axle_sessions_history_session_ended` | action | `( int $user_id, array $entry, string $reason )`. The history recorded how a session ended |
| `axle_sessions_incident_started` | action | `( array $job )`. Sign everyone out started |
| `axle_sessions_incident_finished` | action | `( array $entry, array $job )`. Sign everyone out visited every user |
| `axle_sessions_settings_saved` | action | `( array $settings, array $old )`. The policies or settings changed, from the screen or WP-CLI |
| `axle_sessions_works_with` | filter | `( array $pair )`. The "Works well with Axle Agent Approvals" line above the footer: `name`, `url` and `text`, where `%s` becomes the linked name. It is hidden once that plugin is active. Return an empty array to hide it always |
| `axle_sessions_before_footer` | action | Fires above the footer of the plugin's own screens |

Every `$session` array passed to an action has `expiration`, `ip`, `ua`, `login`, `last_seen` and `handle`. Never the token or the verifier.

### Examples

```php
// Administrators: one session at a time, refused rather than evicted, signed out after 20 idle minutes.
add_filter( 'axle_sessions_max_sessions', function ( $max, $user ) {
	return in_array( 'administrator', $user->roles, true ) ? 1 : $max;
}, 10, 2 );
add_filter( 'axle_sessions_limit_mode', function ( $mode, $user ) {
	return in_array( 'administrator', $user->roles, true ) ? 'block' : $mode;
}, 10, 2 );
add_filter( 'axle_sessions_idle_timeout', function ( $minutes, $user ) {
	return in_array( 'administrator', $user->roles, true ) ? 20 : $minutes;
}, 10, 2 );

// Send new device alerts for administrators to the security team as well.
add_filter( 'axle_sessions_new_device_email', function ( $email, $user ) {
	if ( in_array( 'administrator', $user->roles, true ) ) {
		$email['headers'][] = 'Bcc: security@example.com';
	}
	return $email;
}, 10, 2 );

// Countries from your own GeoIP database. The plugin never calls an outside service.
add_filter( 'axle_sessions_shared_login_country', function ( $country, $ip ) {
	return my_geoip_country( $ip ); // Your own lookup.
}, 10, 2 );

// Flag members with more than three devices in a day, not four.
add_filter( 'axle_sessions_shared_login_rules', function ( $rules, $user ) {
	if ( in_array( 'subscriber', $user->roles, true ) ) {
		$rules['max_devices'] = 3;
	}
	return $rules;
}, 10, 2 );

// Log every sign out to your own audit trail.
add_action( 'axle_sessions_session_revoked', function ( $user_id, $session, $context ) {
	error_log( sprintf( 'Session of user %d on %s signed out from %s', $user_id, $session['ip'], $context ) );
}, 10, 3 );
```

## WP-CLI

```sh
wp axle-sessions list [--for=<user>] [--fields=<fields>] [--format=table|csv|json|yaml|ids|count]
wp axle-sessions revoke <handle>...
wp axle-sessions sign-out <user>                 # ID, login or email
wp axle-sessions prune                           # expired and idle sessions, every user
wp axle-sessions shared [--fields=<fields>] [--format=table|csv|json|yaml|ids|count]   # accounts that look shared
wp axle-sessions policies [--format=<format>]
wp axle-sessions set-policy <role> [--max-sessions=<n>] [--idle-minutes=<n>] [--lifetime-hours=<n>] [--remember-hours=<n>] [--shared=off|flag|notify|sign_out_others]
wp axle-sessions history <user> [--fields=<fields>] [--format=<format>]
wp axle-sessions reports [--days=<n>] [--format=<format>]
wp axle-sessions sign-out-everyone [--keep-user=<user>] [--exclude-roles=<roles>] [--require-new-passwords] [--yes]
wp axle-sessions settings [--not-me=on|off] [--not-me-scope=all|session] [--history-days=<n>] [--limit-mode=evict_oldest|block] [--new-device-email=on|off] [--device-days=<n>] [--mask-ip=on|off] [--format=json]
```

`--for` on `list` takes a user ID, login or email address. WP-CLI's own `--user` only sets who runs the command. Extra fields for `--fields`: `user_id`, `device_type` and `ua`.

## Data

| Where | Contents |
| --- | --- |
| `session_tokens` user meta (core's) | The sessions themselves. The plugin adds `last_seen` to each, and shortens `ip` when asked |
| `axle_sessions_devices` user meta | Only with the new device email on: HMAC fingerprints of browser, system and IP address, with the browser label and last seen time. Entries older than 30 days are dropped |
| `axle_sessions_shared` user meta | Only for accounts that look shared: the reasons, a copy of the sessions behind them (browser, IP address as stored, country when a filter gives one, times) and what was done. Dropped 7 days after the last sign |
| `axle_sessions_settings` option (network option on multisite) | Per-role policies, what happens when an account looks shared, over-the-limit mode, new device email, days to remember devices, IP shortening |
| `axle_sessions_history` user meta | Sign-in history: device, IP address as stored, times, how each session ended. Kept for the retention time, 100 entries at most |
| `axle_sessions_not_me` user meta | Hashes of "This wasn't me" links with what each is for (the session handle, or the application password and where it was made), the address the email went to, and the expiry. 5 at most, removed when used or expired |
| `axle_sessions_not_me_events` option | The last 50 reports (not autoloaded) |
| `axle_sessions_incidents` option | The last 20 runs of Sign everyone out (not autoloaded) |
| `axle_sessions_app_vault` user meta | Application passwords revoked by this plugin, kept 7 days so they can be restored: the stored item with its hash, never a secret |
| `axle_sessions_journal` user meta | Security changes a browser session made (email, role, new account, new key, plugin turned on, Two Factor, a few settings) with the values before and after, tagged with the session handle. 30 days, 100 at most |
| `axle_sessions_preview` user meta | The policy preview a person is looking at, for up to an hour |
| `axle_sessions_vault_cursor` option (network option on multisite) | Where the clean-up of revoked keys carries on |
| `axle_sessions_prune_cursor` option (network option on multisite) | Where the hourly clean-up carries on |

The `axle_sessions_prune` cron event runs hourly, on the main site of a network. Each run looks at 500 users with sessions, removes expired ones (core only does that when the user signs in again) and signs out idle ones.

The total shown in Site Health is cached in the object cache until any user's sessions change.

Uninstalling removes the settings, the cron event, the device memory and the shared login flags on every site. The `last_seen` value inside core's sessions stays: core ignores it, and it goes away with each session.

## Privacy

Sessions hold an IP address and a browser string, which are personal data. So:

- **Tools > Export Personal Data** lists a user's sessions (device, browser string, IP address, signed in, last active, expires), remembered devices and the sessions behind a shared login flag
- **Tools > Erase Personal Data** signs the user out everywhere, forgets their devices, history, reports and links, and drops the shared login flag
- The exporter also lists the sign-in history and the "This wasn't me" reports
- **Settings > Privacy** gets suggested text for your privacy policy
- "Store shortened IP addresses" keeps only the first three parts of an IPv4 address (the first 48 bits of IPv6), on new sessions at login and on older ones the next time they are used
- Sessions are deleted when they end, so how long they are kept follows the session length per role. Device memory is kept for 30 days by default, a shared login flag for 7 days after the last sign
- Shared login detection uses only what the sessions already hold. It never looks up where an address is: countries only come into it when your own filter supplies them

## Multisite

Users and their sessions are shared by the whole network. So on multisite:

- the all-sessions screen is **Network Admin > Users > Sessions**, and the settings are **Network Admin > Settings > User Sessions**, stored as network options
- a policy applies through the roles the user has on the site they are using. Super admins get the Administrator policy on every site, and a user with no role on a site gets the policy of their roles on their primary site
- a site admin cannot sign out a super admin: signing someone out also needs `edit_user` for them

## Limits

- Sessions must live in user meta, the WordPress default. A plugin that moves them elsewhere through the `session_token_manager` filter (Redis, a custom table) leaves nothing to read. The screens say so, and Site Health flags it.
- Users > Sessions reads every signed-in user's sessions, 500 users at a time, then sorts and pages them. On a site with more than 10,000 signed-in users it stops there and says so; filter by role or search to narrow it down.
- The IP address is the one PHP sees (`REMOTE_ADDR`), as core records it. Behind a proxy or CDN that does not pass the visitor's address through, it is the proxy's. The rate limits can use the visitor's address through `axle_sessions_rate_limit_ip`.
