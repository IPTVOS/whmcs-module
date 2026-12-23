# IPTV OS – WHMCS module: changelog

One version for both modules in the zip: the provisioning module
(`modules/servers/iptvos`) and the addon IPTV OS Manager
(`modules/addons/iptvos`). Newest first.

## 1.1.0 – 2026-12-19

- **Decimal credits (panel API version 2).** IPTV OS 2.0 counts credits with
  one decimal place (`2.5`) and reports `api_version` 2 in
  `/api/v1/ping`; `/api/v1/packages` and `/api/v1/credits` send decimals.
  The module reads every credit amount with that decimal instead of cutting
  it to a whole credit: the packages' credits in the setup wizard and the
  product's package list (*2.5 credits*), the balance and the low-credit
  threshold on the dashboard, the widget, the low-credit e-mail and its
  check (2.4 credits are below an alert at 2.5).
- **Wizard prices from decimal credits:** credits × factor, to the cent, in
  both product modes (2.5 credits × 3.996 = 9.99 in WHMCS' currency).
- **A trial that costs credits is not free:** the test order uses a trial
  package of exactly 0 credits; one of 0.5 credit no longer counts as free.
- **Low-credit alert with one decimal place** (*Settings*: `2.5` or `2,5`);
  a second decimal is refused, as the panel refuses it.
- **Panels with API version 1 keep working** (whole credits). The wizard and
  the dashboard ask for at least version 1 (they asked for the newest
  version the module knows); version 2 is no longer "newer than this module
  knows".

## 1.0.2 – 2026-11-30

- **Renew in the client area opens WHMCS' renewal.** The button went to
  `index.php?rp=/cart/service/{id}/renew`, a route WHMCS does not have, and
  the client got WHMCS' "Oops" page. It now opens the page WHMCS' own Renew
  button opens (`routePath('service-renewals-service')`, else
  `index.php?rp=/service-renewals/{id}`) (IPT-626).
- **Renew shows only when WHMCS offers the renewal:** WHMCS decides
  (`ServiceOnDemandRenewal::isRenewable()`): on-demand renewals switched on
  under *Settings › Ordering › On-demand renewals* or in the product's
  override, the billing cycle allowed and today inside the renewal period.
  Otherwise there is no Renew; Pay invoice and Upgrade are as before.

## 1.0.1 – 2026-11-30

- **IPTV OS Manager is in the Addons menu after Activate.** WHMCS lists an
  addon under *Addons* only for the roles in its Access Control, and writes
  them only when an admin saves it; activating alone left the menu with
  "Apps & Integrations" and the sidebar empty. Activate now gives the Full
  Administrator role (and the activating admin's) access while no role has
  it, in WHMCS' own two places (the addon's `access` and
  `AddonModulesPerms`); the update to 1.0.1 does the same for an addon
  activated with 1.0.0. Roles an admin chose stay; none is taken away
  (IPT-597).
- **Sidebar links:** on the addon's pages WHMCS' sidebar has Dashboard,
  Reconciliation (with the open count), Import, Activity, Settings, Run the
  setup, Updates and Docs, each for the roles that may use it. **Updates**
  shows the update notice, or that this is the newest version, with the
  status and Roll back.
- **Settings** links the WHMCS Access Control it names (*Open Access
  Control*, for the Full Administrator).

## 1.0.0 – 2026-11-30

The first public version. Runs on WHMCS 9.0 and 9.1, PHP 8.2 to 8.4.

- **Two modules, one zip.** The provisioning module and the new addon
  **IPTV OS Manager** share one library (API client, idempotency, masking,
  texts) in `modules/servers/iptvos/lib`. The provisioning module works
  without the addon.
- **Apps & Integrations card:** each module has a `whmcs.json` and a
  `logo.png`, so WHMCS lists **IPTV OS** and **IPTV OS Manager** under
  *Provisioning* with a description, the developer IPTV OS, the logo and
  links to iptv-os.com and the manual's *API & WHMCS* page, instead of
  "Iptvos" under *Other* with "No description available" (IPT-583).
- **Provisioning:** Create, Suspend, Unsuspend, Terminate, Renew, Change
  Package, Change Password and Test Connection on the panel's Reseller API v1;
  Sync from panel (admin) and Reset password (client). Every write carries an
  `Idempotency-Key`, a renewal is keyed to its paid invoice, so a retry never
  charges twice. A Create whose answer was lost and that runs again (Module
  Create, a new key) adopts the service's line by its `external_ref` on
  `username_taken` too, the error the panel gives first: the service goes
  Active instead of staying Pending with "This username is taken".
- **Fixes from the full test on WHMCS 9.1.2** (IPT-577): the wizard adds
  `iptvos` to WHMCS' `ModuleHooks`, so the welcome e-mail has its access
  details after a wizard-only setup; the import's new clients always get a
  password with a digit (WHMCS refused about 4 %); the import keeps under the
  key's rate limit and waits the panel's `Retry-After` instead of failing
  lines with `rate_limited`, and sends no admin *New Order Notification* per
  line; a Renew the panel answers again for the same invoice is a success
  with a note, so a queued Renew can be completed; the dashboard's **Test**
  refreshes the update notice; the roll-back's page shows the version on
  disk; a foreign ref reads "Linked elsewhere"; **Reset password** has the
  card's indent; "Open in panel" on a panel without `PUBLIC_URL` says so
  (`public_url_missing`) instead of "Internal server error". A server
  without a Port (WHMCS keeps it as `0`) is called without a port instead of
  at `https://host:0`: the welcome e-mail has its Server row again, the
  Manager reaches the panel, and running the wizard again updates the server
  instead of adding a second one (IPT-584).
- **Module log:** the API key, line passwords and MAG portal URLs are masked
  in every form they take, also in the panel's playlist links (Go's path
  escaping: a password with `+ % ! @ = : ;` no longer shows in the `m3u`,
  `m3u_plus` and `enigma2` URLs); the playlist path's password segment and
  every `password=` value are masked by their place too.
- **Setup wizard** (IPTV OS Manager › Setup): connect the panel (ping, the
  key's scopes, the allow-list check), the server and server group, the
  products from the panel's packages (hidden until Publish, prices only
  suggested), the Line ID and MAC address fields, the welcome e-mail "IPTV
  access details" in five languages with the module's merge fields, who bills
  (the panel, or WHMCS through the storefront's order links) and a checklist
  with a test order. Every step shows its plan first and can run again.
- **Version checks:** the addon refuses to activate and Test Connection fails,
  with the reason, below WHMCS 9.0 or PHP 8.2.
- **Languages:** the client area, the admin's service tab, the product's
  Module Settings, the messages and the addon in English, German, Turkish,
  French and Spanish (`modules/servers/iptvos/lang`), in the client's and the
  admin's WHMCS language.
- **Activity:** with the addon active, every module call is recorded in its
  own table `mod_iptvos_activity` (service, result, the panel's error code,
  the Idempotency-Key, duration), whether WHMCS' module log is on or not. The
  addon's activation and upgrades migrate its tables by version;
  deactivating keeps them.
- **IPTV OS Manager:** a dashboard of the panels (reachable, latency, API
  version, the key's scopes and allowed IPs, credits against a low-credit
  threshold, the last errors); the reconciliation of WHMCS' services against
  the panels' lines (no line, no service, link, status, expiry, package, and
  panel orders on lines WHMCS bills) with a one-click fix per row, run by
  hand or on WHMCS' daily cron with a summary e-mail; the import of existing
  panel lines (clients matched by e-mail or made new, a dry run first, 25
  lines per request); the activity, searchable and as CSV; bulk Sync, Resend
  welcome e-mail and Reset password; settings with the admin roles that may
  fix and import; the admin home widget shows them next to the update
  notice.
- **Server Sync:** WHMCS' Sync lists the panel's lines (`ListAccounts`, by
  username).
- **Open in panel** signs the admin in with a one-time 60-second link when
  the key has `panel:login`.
- **Update notices from the panel:** the module reads the version its panel
  ships from `/api/v1/ping` (at most every 12 hours per server, cached) and
  shows *"IPTV OS module 1.1.0 is available (you have 1.0.0) – What's new"*
  on the addon's page, the new dashboard widget, the service tab and a failed
  Test Connection; optionally one e-mail to the admins per new version. It
  never contacts iptv-os.com. A panel whose API is older than the module
  needs gets *"Update your panel first"*.
- **One-click update with Roll back:** Full Administrators update from the
  addon's page. The zip comes from the panel and is taken only with the
  release key's Ed25519 signature and a matching SHA-256; both module
  folders are backed up, swapped, the addon's tables migrated, and **Roll
  back** puts the old folders back. Where PHP cannot write the folders or
  check the signature, the page gives the steps by hand.
- **Client area:** a summary card with the line's state, package, expiry
  (days left and a term bar) and connections, Renew, Upgrade or Pay invoice
  with WHMCS' own pages; device tabs Smart TV / IPTV apps, M3U, Android & iOS
  and Enigma2, or MAG, with copy buttons, Show / Hide and a QR code made inside
  WHMCS; a notice instead of the access data while the line is suspended or
  expired. No Bootstrap class, so it looks the same on Twenty-One, Six and
  Nexus, light or dark, on a phone too; one small script, no outside request.
  No IPTV OS name by default: the addon's settings **Client area accent
  colour** and **Powered by IPTV OS** (off).
