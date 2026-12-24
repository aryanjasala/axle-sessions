=== Axle Sessions ===
Contributors: aryanjasala
Tags: sessions, login, logout, security, concurrent login
Requires at least: 6.6
Tested up to: 7.2
Requires PHP: 7.4
Stable tag: 1.5.0
License: GPLv2 or later
License URI: https://www.gnu.org/licenses/gpl-2.0.html

Lost a phone or shared a password? See every browser signed in to WordPress, sign one out, and limit sessions per role.

== Description ==

WordPress already keeps a record of every login: which browser, which IP address, when it started and when it ends. It just never shows it. The only control is "Log Out Everywhere Else" on your own profile, so nobody can see which devices are signed in, sign out just the lost phone, or see who is signed in across the site.

Axle Sessions shows those sessions and lets you end them.

**For everyone, on their profile:**

* **Your sessions**: every browser signed in to your account, with the device ("Safari on iOS"), IP address, when it signed in, when it was last active and when it expires. The one you are using is marked "This device".
* **Sign out** any one of them, or all of them except this one.
* **Sign-in history**: when and where the account signed in over the last 90 days, and how each session ended: signed out, expired, idle, signed out from another device, signed out by an administrator, device limit reached, reported as "This wasn't me", or password changed.
* A **message on the login screen** that says why you were signed out and when, shown only to the browser that held the session.

**For customers and members, without wp-admin:**

* **Your devices** in WooCommerce's My Account: each device, its IP address and when it was last active, with a button to sign one out or all the others, and the last 10 sign-ins. Off until you turn it on.
* A **Your devices block** for any page, for sites without WooCommerce. Signed-out visitors only see a sign-in link.
* With "Refuse the new login", a customer who is over the limit on the shop's login form can sign out another device and get in.

**For administrators:**

* **Users > Sessions**: every active session on the site, with search by user or IP address, a role filter, sorting and paging. Sign out one session, or sign a user out everywhere, one at a time or in bulk.
* A **Sessions** column on the Users list, with each user's count linked to their sessions.
* **Session limit per role**: how many sessions a user may have at once. A login over the limit signs out the oldest session, or is refused with a clear message, your choice.
* **Idle timeout per role**: sessions left unused for a number of minutes are signed out.
* **Session length per role**, with and without "Remember Me".
* **New device email** (off by default): users get an email when they sign in from a browser and network not seen on their account in the last 30 days.
* **Shared login detection**: when the sessions of an account look like more than one person, such as two computers on different networks at the same time, the account gets a "Possibly shared" badge with the reasons. Per role you choose whether that also emails the user and the site administrator, or keeps only the newest session. A login is never refused on this guess.
* **This wasn't me**: the new device email has a link for the owner of the account. Opening it changes nothing. Pressing the button on the page it opens signs the device out, makes the password stop working, emails a reset link and tells the site administrator. The link works once, for 7 days.
* **This wasn't me for new application passwords**: WordPress 7.2 emails people when an application password is added to their account. Axle Sessions adds a link to that email. Pressing the button on the page it opens revokes that application password, signs out the browser it was added from and tells the site administrator. A key an administrator made for someone is only revoked and reported. On older WordPress versions there is no such email, so nothing changes.
* **Sign everyone out**, for incidents: keep yourself signed in, leave out roles, optionally make every password stop working. You type a confirmation, and large sites are handled in batches.
* **Application passwords too**: signing someone out does not stop an application password, so "This wasn't me" revokes them as well, and so does "Sign everyone out" unless you untick that box. The incident form shows how many will go first.
* **Let me in by ending the other device**: with "Refuse the new login", a refused person sees their other devices after the password (and Two Factor) was accepted, ends one, and is signed in without typing the password again.
* **Undo for revoked application passwords**: a key that "This wasn't me" or "Sign everyone out" revoked is kept for 7 days. Restore it from Users > Sessions and the app that used it works again with the same secret. A key made after a reported sign-in started is only restored on its own.
* **What the reported session changed**: each "This wasn't me" report lists the security changes that browser session made (an email address, a role, a new account, a new application password, a plugin turned on, Two Factor, and a few site settings). Each has Put back, with a preview first. A change that was changed again since is left alone.
* **See whom a policy affects before you save**: on the Policies tab, Preview who this affects shows whose idle sessions would end, who would lose a session or be refused at their next sign-in, and who would have no device list. Nothing is saved or ended until you choose Save anyway.
* **Approve new sign-ins** (off by default): a sign-in from a browser or network the account has not used waits on a page that checks every few seconds. A browser that is already signed in gets Approve and Deny in the admin bar and on its profile. Denied, or unanswered for 5 minutes, it ends. An account with no other signed-in browser is not held.
* **Check my accounts**: Users > Sessions > Check accounts lists application passwords that were never used or not used for 90 days, keys last used from a network none of the account's sessions used, and administrators signed in on several networks. Each key has a Revoke button that goes through Undo, so a wrong guess can be restored for 7 days.
* **Shortened IP addresses**, if you would rather not store the full address.
* A **Site Health** check that warns when administrator sessions never time out.

"Last active" is saved inside each session, at most once every 5 minutes per session, so it costs almost nothing.

Free and open source under the GPL. No pro version, no upsells, no ads in wp-admin, no tracking. And it stays that way.

= Privacy =

Sessions hold an IP address and a browser string. The plugin takes part in Tools > Export Personal Data (it lists a user's sessions) and Tools > Erase Personal Data (it lists sessions, sign-in history and reports, and signs the user out everywhere and forgets them), adds suggested text to Settings > Privacy, and can store shortened IP addresses. The new device email keeps only a scrambled fingerprint of each browser and network, never the address, and forgets it after 30 days. Shared login detection uses only what the sessions already hold and calls no outside service. Sign-in history keeps the device, the IP address as stored, the times and how each session ended for 90 days by default (you can change it, or set 0 to keep none). A "This wasn't me" report keeps the device, address and time for administrators, until the user's data is erased or newer reports push it out of the latest 50. The log of "Sign everyone out" keeps the time, which administrator did it and the counts, not who was signed out, for the latest 20 runs. A session's own record, with its IP address and browser string, is deleted when the session ends. Nothing is sent to any outside service, and the plugin loads no files from outside your site. Application passwords that "This wasn't me" or "Sign everyone out" revoked are kept for 7 days (name, dates and last IP address, with the stored hash, never a secret) so they can be restored. Security changes a browser session made, such as an email address, a role or a plugin turned on, are listed with their old value for 30 days so a reported session can be put back. Both are in the export and erase tools. Deleting the plugin removes its settings, history, reports and flags. When an account looks shared, a copy of the sessions behind it is kept with the reasons for 7 days after the last sign, and the export and erase tools cover it.

= WP-CLI =

* `wp axle-sessions list [--for=<user>]` lists active sessions with their handles.
* `wp axle-sessions revoke <handle>` signs out one session.
* `wp axle-sessions sign-out <user>` signs a user out everywhere.
* `wp axle-sessions prune` removes expired sessions and signs out idle ones.
* `wp axle-sessions history <user>` shows when an account signed in and how each session ended.
* `wp axle-sessions reports` lists "This wasn't me" reports.
* `wp axle-sessions sign-out-everyone` signs every user out, with exclusions.
* `wp axle-sessions shared` lists accounts that look shared, with the reasons.
* `wp axle-sessions policies` and `set-policy <role>` read and change the per-role policies.
* `wp axle-sessions settings` reads and changes the other settings.
* `wp axle-sessions revoked-keys` and `restore-key <user>` list and restore revoked application passwords.
* `wp axle-sessions changes <user>` and `put-back <user> <id>` list what a session changed and put it back.
* `wp axle-sessions policy-preview` shows whom a policy would affect, without saving it.

= For developers =

Every limit and default has a filter, and every sign out fires an action. The full list is in [the reference](https://github.com/aryanjasala/axle-sessions/blob/main/docs/REFERENCE.md).

== Frequently Asked Questions ==

= Can I log out all users at once? =

Yes, for administrators. Users > Sessions, in Network Admin on multisite, has "Sign everyone out". You can keep yourself signed in, leave out roles (single sites) and make passwords stop working. It also revokes application passwords unless you untick that box, keeps your own, and shows how many go first.

= Can a user be limited to one session? =

Yes. Set a session limit of 1 for the role. A new login then signs out the oldest session, or is refused with a message. You choose which, once for the whole site.

= Can I set the limit for one user instead of a role? =

Not from the settings screen, which works per role. A developer can set it per user with the `axle_sessions_max_sessions` filter.

= Can I leave administrators out of the limit? =

Yes. Limits, idle timeout and session length are set role by role, so you can leave Administrator with no limit.

= How do I shorten how long a login lasts? =

Set the session length for the role, with and without "Remember Me". For forgotten tabs, set an idle timeout; the Heartbeat check an open admin tab makes does not count as activity.

= I am locked out by a session limit. What happens? =

With "Refuse the new login", a person who signs in on the WordPress or WooCommerce login form with the right password (and Two Factor code, if used) can end one of their other sessions and get in. This is offered to accounts with Two Factor and to accounts that cannot manage options or promote users, unless you turn it off. The default, signing out the oldest session, locks nobody out. An administrator without Two Factor is never offered it, so a stolen password alone cannot push out their session. The list works once, in that browser, for 10 minutes. With it turned off in the Policies tab, or for an account it is not offered to, a refusal stands until a session ends or an administrator signs one out.

= My customers never see wp-admin. Where do they sign a device out? =

With WooCommerce, tick "Show Your devices in WooCommerce My Account" under Users > Sessions > Policies. They get a "Your devices" page in My Account. Without WooCommerce, or on any other page, add the "Your devices" block. Each person only ever sees and ends their own sessions.

= Does it work if sessions are stored somewhere else? =

It reads sessions from user meta, where WordPress keeps them by default. If another plugin or your host moves them to Redis, sessions cannot be listed, signed out, limited or timed out, and the screens and Site Health say so.

= Does signing out a session log that browser out right away? =

On its next request. The session is deleted at once, so the next page it loads, or the next background check from an open admin tab, lands on the login screen.

= What counts as activity for the idle timeout? =

Any page or REST request made while signed in. The Heartbeat checks an open admin tab makes every minute do not count, so a forgotten tab still times out.

= What happens to people already signed in when I turn on a limit? =

Nothing until they sign in again. The limit is applied at login. An idle timeout applies to existing sessions from their next request.

= Does "This wasn't me" stop an API key someone made? =

Yes. It revokes every application password on the account. "Sign everyone out" also revokes them unless you untick that box, and keeps yours so you can finish the job. A person can make new ones after signing in again.

On WordPress 7.2 and later, the email WordPress sends when an application password is added also gets a "This wasn't me" link. It revokes only that key and signs out the browser it was added from. The password stays the same, so the page suggests choosing a new one if someone else may know it.

= Can I get a revoked application password back? =

Yes, for 7 days. Open Users > Sessions and use Restore next to the key. It comes back with the same secret, so the app that used it works again, and no new email goes out. A key made after a reported sign-in started may belong to the intruder, so "Restore all" skips it and it has its own button.

= Does "This wasn't me" show what the person did before they were signed out? =

It lists the security changes that browser session made: an email address, a role, a new account, a new application password, a plugin turned on, Two Factor, and the site email, "Anyone can register" and default role settings. Each has Put back, with a preview. It only lists changes made in a browser session, not by an application password or WP-CLI.

= Does it work with social login and two-factor plugins? =

Yes, for plugins that sign people in through WordPress's own login functions. With the Two Factor plugin, the session limit, the device list and the new device email wait until the code was accepted, so a password alone signs no one out and sends no email. For another plugin that asks for a code after the password, see the `axle_sessions_uses_two_factor` filter in the reference. A plugin that sets the login cookie itself cannot be refused before the session exists, so in refuse mode that session is ended right after it starts.

= How does it decide that an account looks shared? =

From the sessions it already has: the network of each IP address, the browser and device, and when each session was last used. By default it flags more than two networks at the same time, two computers (or two phones, or two tablets) on different networks at the same time, or more than four different devices in a day. A laptop on Wi-Fi and a phone on mobile data are one person, so they are not flagged. Developers can change every limit with the `axle_sessions_shared_login_rules` filter, and add countries from their own lookup.

= Will it lock out people who share an account on purpose? =

No. By default it only shows a badge. Signing out every session but the newest is a choice per role, and a login is never refused. For accounts meant to be shared, such as a kiosk, set the role to "Do not check" or use the `axle_sessions_shared_login_exempt` filter.

= Is the "This wasn't me" link safe? =

The link holds a random token, and only a hash of it is stored. It is tied to one account and one session, works once, and expires after 7 days. Opening it only shows a page, so mail scanners that follow links do nothing. The reset link only goes to the address the alert was sent to. A wrong or used link gets the same page, and many wrong guesses from one address are slowed down. Behind a proxy or CDN, use the `axle_sessions_rate_limit_ip` filter so visitors are counted apart. You can turn it off in the settings.

= Why does "Sign everyone out" not email people? =

An incident is a bad time for a mass email. People who are signed out see a message on the login screen. If you also require new passwords, they use "Lost your password?". Your own password is left alone so you can still sign in.

= Does it work on multisite? =

Yes. Users and their sessions are shared by the network, so the all-sessions screen and the settings live in Network Admin, and only network administrators change the settings. Device memory, sign-in history and reports are kept per user for the whole network. The hourly clean-up runs from the main site. Policies follow the roles a user has on the site they are using. Super admins get the Administrator policy on every site, and someone with no role on a site gets the policy of their roles on their primary site. People who may not edit other users see only their own sessions, on their profile.

= My host or another plugin stores sessions in Redis. Will this work? =

No. The plugin reads sessions from user meta, where WordPress keeps them by default. When another plugin moves them, the screens and Site Health say so.

== Screenshots ==

1. Profile > Your sessions, with the current device marked.
2. Users > Sessions with every signed-in device on the site.
3. Users > Sessions > Policies with policies per role.
4. A login refused over the session limit, with the other devices to sign out.
5. The "This wasn't me" page, listing the application passwords it will revoke.
6. Sign everyone out, with the application passwords to revoke.

== Changelog ==

= 1.5.0 =
* New: name the plugin it works well with above the footer

= 1.4.0 =
* New: let people see and sign out their devices on the front end

= 1.3.4 =
* Fix: say which application passwords Sign everyone out revokes

= 1.3.3 =
* Fix: stop a translation notice when an idle session ends

= 1.3.2 =
* Fix: put back Two Factor providers whose names hold backslashes
* Fix: keep json and csv output of check and policy-preview clean

= 1.3.1 =
* Fix: hold new sign-ins with any login cookie and any session limit

= 1.3.0 =
* New: approve a new sign-in from a browser already signed in
* New: check accounts for keys and sessions that look wrong
* Fix: a login written during a session change is no longer lost
* Fix: texts name the real number of days, not always 7
* Fix: uninstall also removes the plugin's transients
* Fix: privacy export and erase cover changes others made to you
* Fix: save a policy preview only when it is fresh and current
* Fix: Put back of a role respects who may assign it
* Fix: a new IP address alone no longer sends a new device email
* Fix: wrong tries are counted per account, and one press wins
* Fix: Restore all skips keys made in the weeks before an incident
* Fix: the cut-off account can no longer restore its own keys

= 1.2.0 =
* New: undo for revoked keys, put back, policy preview

= 1.1.0 =
* New: This wasn't me in the new application password email
* Fix: safer This wasn't me, password changes and Sign everyone out
* Fix: match WordPress core layout on every screen size

= 1.0.2 =
* Fix: wait for Two Factor before limits and the device list

= 1.0.1 =
* Fix: longer prefixes, nonce checks, and no remote actions through abilities

= 1.0.0 =
* First release.
