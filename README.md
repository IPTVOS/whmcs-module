<picture>
  <source media="(prefers-color-scheme: dark)" srcset="https://raw.githubusercontent.com/IPTVOS/.github/main/assets/banners/whmcs-module-dark.svg">
  <img alt="IPTVOS WHMCS module: sell IPTV OS lines from WHMCS: provisioning and a management addon." src="https://raw.githubusercontent.com/IPTVOS/.github/main/assets/banners/whmcs-module-light.svg" width="100%">
</picture>

<p align="center">
  <a href="https://github.com/IPTVOS/whmcs-module/releases"><img alt="Release" src="https://img.shields.io/github/v/release/IPTVOS/whmcs-module?style=flat-square&labelColor=0b1220&color=34d399&label=release"></a>
  <a href="LICENSE"><img alt="Licence" src="https://img.shields.io/badge/licence-MIT-34d399?style=flat-square&labelColor=0b1220"></a>
  <a href="https://iptv-os.com"><img alt="Website" src="https://img.shields.io/badge/website-iptv--os.com-34d399?style=flat-square&labelColor=0b1220"></a>
  <a href="https://docs.iptv-os.com/api-and-whmcs"><img alt="Docs" src="https://img.shields.io/badge/docs-docs.iptv--os.com-34d399?style=flat-square&labelColor=0b1220"></a>
</p>

<p align="center"><b>Sell IPTV OS lines from WHMCS 9: a provisioning module and the IPTV OS Manager addon. MIT.</b></p>

<p align="center">
  <a href="https://github.com/IPTVOS/whmcs-module/releases">Download</a> ·
  <a href="https://docs.iptv-os.com/api-and-whmcs">Docs</a> ·
  <a href="CHANGELOG.md">Changelog</a> ·
  <a href="https://iptv-os.com">IPTV OS</a>
</p>

WHMCS modules for IPTV OS panels, in one zip: the **IPTV OS** provisioning
module (`modules/servers/iptvos/`) and the **IPTV OS Manager** addon
(`modules/addons/iptvos/`). Both share one library
(`modules/servers/iptvos/lib/`) and one version (see `CHANGELOG.md`).

## Features

- **Provisioning**: WHMCS creates, suspends, unsuspends, renews, changes and
  deletes lines in your panel through its Reseller API v1.
- **Client area**: your clients see their access details in WHMCS.
- **IPTV OS Manager**: a dashboard of your panels, reconciliation of WHMCS
  against the panels (also daily on WHMCS' cron), import of existing lines,
  the activity record, bulk actions and an admin home widget. The
  provisioning module works without it.
- **Setup wizard** and a **Test Connection** that checks the key's scopes.
- **Five languages**: English, German, Turkish, French and Spanish.
- **Talks only to your panel**: the module never contacts anyone else.

## Requirements

- **WHMCS 9.0 or newer** (9.0 and 9.1 are tested) on **PHP 8.2, 8.3 or 8.4**
  with cURL. Below WHMCS 9.0 or PHP 8.2 the addon does not activate and Test
  Connection fails, each with the reason.
- An IPTV OS panel with the Reseller API v1 (`/api/v1/ping` answers),
  `api_version` 1 or 2.

### API versions and decimal credits

The panel's `GET /api/v1/ping` reports its `api_version`; Test Connection,
the setup wizard and the dashboard show it. The module (1.1.0 and newer)
knows versions 1 and 2:

- **2** (IPTV OS 2.0): every credit amount is a decimal number with one
  decimal place – a package can cost `2.5` credits, a balance be `1240.5`,
  the smallest price for an account below is `0.1`. The module reads,
  shows and compares credits with that one decimal place, never cut to a
  whole credit: 2.4 credits are below an alert at 2.5, a trial of 0.5
  credit is not free (the wizard's test order needs a trial of exactly 0).
- **1**: credits are whole numbers; the module reads them the same way and
  keeps working.

Prices in WHMCS stay WHMCS' own money amounts: the wizard suggests credits
× your factor, to the cent (2.5 credits × 3.996 = 9.99). The low-credit
alert of IPTV OS Manager takes one decimal place too (`2.5` or `2,5`); a
second one is refused, as the panel refuses it. The module sends no credit
amount to the panel.

## Install

1. Download the module in the panel under **Account › API keys › WHMCS
   module** (the version made for that panel; it is also a file of every
   IPTV OS release and of this repository's
   [releases](https://github.com/IPTVOS/whmcs-module/releases)) and unpack `iptvos-whmcs-<version>.zip` into the WHMCS
   folder. It holds `modules/servers/iptvos/` and `modules/addons/iptvos/`.
   To update, unpack the newer zip over both (see *Updates*).
2. In the panel, create an API key under **Account › API keys** with the
   preset **WHMCS / provisioning** (lines, packages and credits). Limit it to
   your WHMCS server's IP address. For **Open in panel** as a one-time sign-in
   link, also tick the scope `panel:login`.
3. In WHMCS, **System Settings › Servers › Add New Server**:
   - Module: **IPTV OS**
   - Hostname: the panel's address, e.g. `panel.example.com` (a scheme, port or
     path such as `https://panel.example.com:8443` also works)
   - Password: the API key (WHMCS keeps it encrypted). Leave Access Hash
     empty: WHMCS keeps that field unencrypted, and the module would take a
     key there first (IPTV OS Manager warns about one).
   - Username (optional): the panel's access code, the part after the domain in
     the panel's address (`https://panel.example.com/x7k2/` → `x7k2`). Only
     used for the **Open in panel** link.
   - Secure: on (https). Off sends the key unencrypted with every call; the
     setup wizard warns about a panel address without https.
   - **Test Connection** calls `/api/v1/ping` and checks that the key may read
     and write lines and read packages, and that the panel's API is not older
     than the module needs.
4. Create a product (type *Other*), then **Module Settings**: choose IPTV OS
   and the server group.
   (Or let the setup wizard do steps 3 and 4, see *Setup wizard*.)
5. Optional, recommended: **System Settings › Addon Modules › IPTV OS
   Manager › Activate**. Activating checks the WHMCS and PHP versions,
   makes the addon's tables and, while no admin role has access yet, gives
   it to the Full Administrator role (and to the activating admin's), so
   **Addons › IPTV OS Manager** is in the menu right away. **Configure ›
   Access Control** adds more roles; Activate and an update never take one
   away.

## Setup wizard

**Addons › IPTV OS Manager** opens the setup on its own while WHMCS has no
IPTV OS server yet; later it is **Run the setup** on the addon's page
(`page=setup`). It does steps 3 and 4 above and more, one page each, and
lists what it will create, update or keep before it does it. Every step looks
first and updates instead of adding, so it can run again at any time; a
second panel is a second run (its own server in the same group). Only a Full
Administrator can change anything; every form carries a CSRF token.

1. **Connect:** the panel's address and an API key, then `GET /api/v1/ping`:
   the account, role, credits, API version and the key's scopes in plain
   words. A scope the module does not need (`account:read`, `account:admin`)
   gets a warning, a missing one stops here. It shows the address the panel
   saw this WHMCS server call from and checks it against the key's allow-list
   (`client_ip`, `allowed_ips` of the ping). Nothing is saved yet; the key
   waits in the admin's session, encrypted by WHMCS.
2. **Server:** the server "IPTV OS – <host>" (the key in its encrypted
   Password; an old Access Hash is emptied, it would win) and the server group
   "IPTV OS" (least full first).
3. **Products:** the panel's packages with duration, connections and credits.
   Tick what to sell: one product per package (billed in the cycle of its
   duration; other durations one-time; trials free) or one product with a
   package per billing cycle. New products are **hidden**, in the product
   group "IPTV", type Other, created on payment, with the price suggested as
   credits × your factor in WHMCS' default currency. A product of an earlier
   run keeps its name, price and visibility and only gets the package, type
   and server group. Each gets the admin-only field **Line ID**, MAG products
   **MAC address** (required at the order).
4. **E-mails:** the product e-mail template **IPTV access details** in
   English, German, Turkish, French and Spanish (a language WHMCS already has
   stays as edited), set as the welcome e-mail of the wizard's products that
   have none. Its merge fields from the module (`hooks.php`, EmailPreSend):
   `{$iptv_server}`, `{$iptv_line_type}` (line/mag), `{$iptv_m3u}` and
   `{$iptv_portal}`; the login is WHMCS' `{$service_username}` and
   `{$service_password}`. WHMCS runs a server module's `hooks.php` only when
   its setting `ModuleHooks` names the module, which WHMCS itself adds only
   when an admin saves a product: the wizard adds `iptvos` there (the other
   entries stay). The text leaves out the password, the playlist and
   the portal (they hold the login): the client area shows them.
5. **Billing:** who bills the customers – **My panel** (the storefront stays
   as it is) or **WHMCS**: `PUT /api/v1/storefront/external-urls` makes the
   storefront sell through WHMCS, with each sold package's order link
   (`cart.php?a=add&pid=…`, with `&billingcycle=` for a per-cycle product;
   other packages keep theirs), WHMCS' client area for renewals and the
   customers' panel sign-in read-only or off. Needs the key scope
   `storefront:write` and an https System URL.
6. **Checklist:** each step's state, a **test order** (a line on a free trial
   package, deleted again at once; off without one) and **Publish**, which
   makes the wizard's products and their group visible: until then nothing is
   on sale.

What the wizard changed is in WHMCS' admin activity log ("IPTV OS Manager
setup: …"); its panel calls are in the module log as `setup-…`.

## Module Settings of a product

| Setting | What it does |
|---|---|
| Package | The panel package of a new line and of every renewal (loaded live from the panel). |
| Package (monthly / quarterly / semi-annually / annually) | Optional: one product sells every duration. A service billed that way gets this package; otherwise **Package**. |
| Line type | *Line* (M3U / Xtream) or *MAG box*. |
| Username | *The service's WHMCS username*, *Random* (the same for a service on every retry) or *The client's e-mail prefix* (on a clash: `prefix.<service id>`). |
| Trial product | A trial package: Renew is refused. |

A MAG line takes the box's MAC from a configurable option or a custom field
named **MAC address**.

The panel accepts usernames of letters, digits and `_ . @ -` (up to 64), and
passwords of 4 to 72 characters without `/ ? # &` or spaces. When WHMCS'
generated password has one of those, the module makes a new one and saves it
in WHMCS before it calls the panel.

## What each function does

| WHMCS | Panel (`/api/v1`) | Notes |
|---|---|---|
| Create | `POST /lines` | `external_ref` = the service id. The line id goes into the service property **Line ID**. |
| Suspend / Unsuspend | `POST /lines/{id}/suspend`, `/unsuspend` | Free; the expiry is not touched. A line banned by the panel's team stays banned (`line_banned`). |
| Terminate | `DELETE /lines/{id}` | Credits come back only inside the panel's refund window. A line already gone counts as done. |
| Renew | `POST /lines/{id}/renew` | The package of the service's billing cycle. One renewal per paid invoice (see below). |
| Change Package | `POST /lines/{id}/change-package` | The expiry stays; an upgrade pays the pro-rated difference, a downgrade is free. |
| Change Password | `POST /lines/{id}/password` | |
| Sync from panel (admin button) | `GET /lines/{id}` or `GET /lines?external_ref=` | Finds the line again and takes its username into WHMCS. |
| Reset password (client, a form on the service page) | `POST /lines/{id}/password` | A new password in the panel and in WHMCS. Only a POST with the session's token: WHMCS' own buttons are links a page elsewhere could open. |

When the saved line id is missing, every function finds the line by its
`external_ref` first.

Errors show the panel's message and its stable code, e.g.
`Not enough credits. [insufficient_credits]`.

### No double charges

Every write sends `Idempotency-Key: whmcs:<serviceid>:<action>:<invoiceid|ts>`.

- **Renew** uses the service's newest paid invoice: a second Renew of the same
  invoice (a retry, a second click) neither charges nor extends. It is a
  success – the line is renewed once for the invoice, so a Renew WHMCS queued
  after a lost answer can be completed – and the activity notes *Already
  renewed for invoice #N*.
- The other writes use the time of the call. Inside one call, a timeout,
  502–504 or `idempotency_in_progress` is retried with the same key, so the
  panel answers the first result instead of running it again. A 429 is
  retried only when its `Retry-After` is at most 5 s; a longer one (the
  panel sends 60 when the key's minute is used up) fails at once with
  `rate_limited` and the wait.
- A **Create** whose answer was lost and that WHMCS (or the admin's **Module
  Create**) runs again gets `username_taken` or `external_ref_taken`; the
  module then looks the service's line up by its `external_ref` and adopts the
  line it made the first time, without a second charge. Only when the service
  has no line is the error shown.

## Client area

`templates/overview.tpl` (Smarty 4, no `{php}`) shows two cards on the
service's page:

- **Summary:** the line's state (Active, Trial, Suspended, Blocked, Expired),
  the package, the expiry with "in N days" and a term bar (amber in the last 7
  days, red once expired) and the connections. **Renew** opens WHMCS'
  on-demand renewal (`index.php?rp=/service-renewals/{id}`) and shows only
  when WHMCS' own Renew button would: on-demand renewals switched on
  (*Settings › Ordering › On-demand renewals*, or the product's override),
  the billing cycle allowed and today inside the renewal period. **Upgrade** WHMCS' upgrade page
  (`upgrade.php?type=package&id={id}`, when the product has upgrade products).
  An open invoice of the service replaces Renew with **Pay invoice**.
- **Set up your device:** tabs Smart TV / IPTV apps (Xtream login), M3U,
  Android & iOS and Enigma2 (install command, playlist link), or one MAG tab
  (portal, the MAC on file) for MAG products, with copy buttons, Show / Hide
  for the password and a QR code made inside WHMCS (no outside service sees
  the login). A tab without values is left out. While the line is suspended or
  expired, a notice with **View invoice** / **Renew now** takes its place.

It uses no Bootstrap class, so it looks the same on Twenty-One (Bootstrap 4),
Six (Bootstrap 3) and Nexus, on a phone too. The look is in
`assets/iptvos-client.css`, every rule under `.iptvos-ca`: it draws from the
theme's text colour, so it follows a light or a dark theme, and from the
theme's accent (Bootstrap's `--primary`). `assets/iptvos-client.js` (no
library, no outside request) runs the tabs (arrow keys, Home / End, the last
tab is remembered), copy and Show, finds a dark page and darkens the accent of
the buttons until white text on it is readable (4.5:1).

There is no IPTV OS name in the client area. Two settings of the addon
(**Addons › Addon Modules › IPTV OS Manager › Configure**) change it:
**Client area accent colour** (e.g. `#0f766e`, for Bootstrap 3 themes like
Six, which have no accent variable) and **Powered by IPTV OS** (off by
default).

Restyle the template freely. Its variables: `error`, `kind` (line/mag),
`state` (active, trial, suspended, expired, terminated), `state_text`,
`package`, `kind_text`, `expires_date`, `expires_rel`, `term_pct` (-1 when the
line never expires), `term_class` (soon/over), `term_label`, `connections`,
`renew_url`, `upgrade_url`, `invoice_url`, `support_url`, `tabs` (each with
`key`, `label`, `icon`, `lead`, `fields` – `id`, `label`, `value`, `secret`,
`copy_label` –, `mac`, `steps`, `qr`, `qr_text`, `no_password`, `tab_id`,
`panel_id`), `tab_first`, `icons`, `uid`, `assets`, `version`, `accent`,
`powered`, `serviceid` and `lang`, the texts (`{$lang.title}`; the `client.*`
keys of the language files). The panel's values stay there too: `status`,
`status_text`, `expired`, `expires`, `exp_date`, `is_trial`,
`max_connections`, `server`, `username`, `password`, `m3u`, `m3u_plus`,
`enigma2`, `enigma2_script`, `player_api`, `portal`, `macs`, `mac_list`,
`qr_svg`.

## Admin area

The service's tab shows the panel line (id, username, type), its live status,
expiry, package and connections, the panel's API version (with a note when the
panel is newer than the module knows, or too old for it) and **Open in panel**,
and a newer module version when the panel offers one (see *Updates*). With IPTV OS
Manager active it also shows whether the service is in sync, **Reset
password** and **Resend welcome e-mail**, and **Open in panel** signs the
admin in with a one-time link valid 60 seconds (the key needs `panel:login`;
without it the link stays as before).

**Server Sync** (System Settings › Servers › the server › Sync) lists the
panel's lines by username, with the package as the product: WHMCS' own tool
can import or link them.

## IPTV OS Manager

**Addons › IPTV OS Manager**, the admin roles WHMCS' Access Control lets in.
WHMCS' sidebar on its pages links each of them: Dashboard, Reconciliation
(with the open count), Import, Activity, Settings, **Run the setup**,
**Updates** (the update notice or "up to date", the version and Roll back)
and the docs, each for the roles that may use it (Import for the roles the
settings let import, the setup for the Full Administrator).

- **Dashboard:** panels reachable, the lowest credit balance, open
  mismatches, active services; per panel its status, latency, API version,
  the key's scopes (missing ones, and ones WHMCS does not need), its allowed
  IPs, the credits against the low-credit threshold, the last error and
  **Test**; the open mismatches and the recent activity.
- **Reconciliation:** WHMCS' services against the panel's lines, through
  `external_ref` (the service id) and the service's **Line ID**:

  | Problem | Fix |
  |---|---|
  | No line: a live service has no line | *Re-link* to a line of the same username, else *Create in panel* (charges credits) |
  | No service: a line is linked to a service that does not exist | *Import* |
  | Link: the saved line has no link, or another service's | *Re-link* / *Sync* |
  | Status: suspended in WHMCS but active in the panel, or the other way | *Suspend* / *Unsuspend in panel* (WHMCS keeps its status) |
  | Expiry: the panel's expiry differs from the due date by more than the tolerance | *Renew in panel* when the line ends first (the invoice's key: never twice) |
  | Package: the line has another package than the product | *Change package* (pro-rated) |
  | Panel charge on WHMCS line: the panel took an order on a line WHMCS bills | none: check it in the panel, then *Mark reviewed* |

  Fixes that may charge credits ask first; **Fix selected** runs one kind of
  fix on many rows; every row can be marked reviewed and stays so. It runs
  on **Run now** and, when on, on WHMCS' daily cron, which e-mails a summary
  to the admins when something is off. Below it the module's services with
  the bulk actions *Sync from panel*, *Resend welcome e-mail* and *Reset
  password*.
- **Import:** brings the panel's lines WHMCS does not have into WHMCS as
  services, without invoice, e-mail or charge: clients are matched by the
  e-mail of the line's customer account (or the first address in its notes)
  or made new; the product is the module's product with the line's package.
  A dry run shows the plan first; the import then runs 25 lines per request
  until it is done, at most one line a second (4 panel calls each, under the
  key's 300 a minute). When the panel still answers 429, the line stays
  planned and the page goes on by itself after the panel's `Retry-After`.
  WHMCS' admin e-mail *New Order Notification* is held back while it runs.
- **Activity:** every module call and fix, searchable by service, key, error
  code, action, result, panel and day, and as CSV.
- **Settings:** the defaults of new products (username, line type), how long
  the package list is kept, the client area's language, the low-credit
  alert and who gets it, the daily reconciliation and its expiry tolerance,
  and which admin roles may run fixes and bulk actions and import (Full
  Administrators always may; only they change the settings).
- **Widget** on the admin home: credits per panel, open mismatches, failed
  calls today, the last error and the update notice.

Every action needs the form's token and the admin's role.

## Languages

The client area, the admin's service tab, the product's Module Settings, the
messages WHMCS shows and the addon come in English, German, Turkish, French
and Spanish (`modules/servers/iptvos/lang/<en|de|tr|fr|es>.php`, IPTV OS
Manager's pages in `lang/manager/`). The client area follows the client's
WHMCS language (else the visitor's choice, else WHMCS' default) unless IPTV
OS Manager's settings fix one, the admin side the admin's. Other languages get English. To
change a text, edit the language file; an update overwrites it, so keep a
copy.

## Module log and activity

Every call goes to WHMCS' module log (**System Logs › Module Log**, when
enabled), with the API key, line passwords and MAG portal URLs masked, also
in the panel's playlist and API links whatever their encoding (the
`/playlist/<user>/<password>/` segment and every `password=` value).

With the addon active, every module function (Create, Renew, Suspend …),
fix, import and sign-in link is also written to the addon's own table `mod_iptvos_activity`, whether the
module log is on or not: the time, service, server, admin, result, the
panel's error code, the `Idempotency-Key` and how long it took. Messages
are masked as in the module log. A failed write never fails the call.

## Updates

The module learns about new versions from **the panel it is connected to**,
never from iptv-os.com: each panel's `/api/v1/ping` tells the module version
it ships (`whmcs_module`), so a module is never newer than its panel's API.
Test Connection and the service tab record what the panel says; the addon's
page and the dashboard widget ask each IPTV OS server at most every 12 hours
and keep the answer in WHMCS' settings.

- **Where it shows:** a banner on **Addons › IPTV OS Manager** with *What's
  new*, the **IPTV OS** widget on the admin dashboard, a *Module update* row
  on the service tab, and the error of a failed Test Connection (on success
  WHMCS shows only its own text). With **E-mail about new versions** on (the
  addon's **Configure**), WHMCS' daily cron e-mails the admins once per new
  version.
- **Update your panel first:** when the panel's API is older than the
  module needs, Test Connection fails and the service tab says so; a new
  version that needs a newer panel is shown but not installed.
- **One-click update** (Full Administrators only): the addon downloads the zip
  from the panel's own address with the server's key, and takes it only when
  the IPTV OS release key's Ed25519 signature of its checksum line verifies
  (`lib/ReleaseKey.php`) and the zip has that SHA-256, which must also be
  ping's. It unpacks only files inside the two module folders, keeps the old
  folders as the backup (`modules/servers/.iptvos-backup`,
  `modules/addons/.iptvos-backup`; only the newest is kept), swaps in the new
  ones, then migrates the addon's tables and shows the result with **Roll
  back**. A step that fails puts back what it renamed. Roll back puts back
  both folders; the tables stay, and the older version works with them.
  It needs PHP's sodium extension (or PHP 8.4's OpenSSL), zlib, and PHP
  write access to `modules/servers`, `modules/addons` and both module folders.
- **By hand:** without one of those the banner lists the reason and the
  steps: download the zip in the panel (**Account › API keys › WHMCS
  module**), compare its SHA-256, back up both folders, unpack the zip over
  them. WHMCS then runs the addon's upgrade once, which migrates its tables
  (`lib/Migrations.php`, one step per version; a step checks what is there
  first, so it can run twice).

Deactivating the addon keeps its tables.

## Not in the module

Adult content and extra connections as configurable options: the Reseller
API v1 has no field for them yet.

## Development

```sh
./test.sh                  # php -l and PHPUnit on each PHP, PHPStan, coverage, the zip
./build.sh                 # dist/iptvos-whmcs-<version>.zip
scripts/ci.sh              # the CI: shellcheck, test.sh on PHP 8.2, 8.3 and 8.4
scripts/release.sh 1.0.2   # the zip and its SHA256SUMS; --publish: the tag and the GitHub release
```

`test.sh` takes the PHPs in `PHP_BINS` (the CI tests 8.2, 8.3 and 8.4),
PHPUnit and PHPStan as phars (`PHPUNIT_PHAR`, `PHPSTAN_PHAR`). It fails
when:

- a file does not parse or a test fails on one of the PHPs;
- PHPStan finds anything at level max (`phpstan.neon`). It checks the code
  against WHMCS' API as `stubs/whmcs.stub` declares it: a new WHMCS call goes
  there first, checked against WHMCS' developer docs;
- the line coverage of `modules/servers/iptvos/lib` is below 85 % (pcov or
  Xdebug);
- the zip lacks a module file, a language or the changelog.

The tests run without WHMCS: `tests/WhmcsFakes.php` stands in for Capsule,
the schema builder and the settings, `tests/Fakes.php` for the panel,
`tests/World.php` makes a small WHMCS (servers, products, clients, services,
admins) for the addon's tests. A new
version: `Module::VERSION` in `lib/Service.php`, a `## <version>` section in
`CHANGELOG.md` (`build.sh` refuses without one) and, when the tables change,
a step in `lib/Migrations.php`.

The API contract is the panel's Reseller API v1, described in the manual's
chapter [API & WHMCS](https://docs.iptv-os.com/api-and-whmcs).

The CI is IPTV OS' own CI server, not GitHub Actions: it runs
`scripts/ci.sh` on every push to a pull request and to `main` and sets the
`local-ci` commit status. A pull request is merged only with it green.

Each version is a tag `v<version>` and a GitHub release with the zip and
its `SHA256SUMS` (`scripts/release.sh <version> --publish`). The IPTV OS
panel pins the release it ships by its checksum, and its release signs that
checksum with the release key, which the one-click update checks.

## Documentation

- [docs.iptv-os.com/api-and-whmcs](https://docs.iptv-os.com/api-and-whmcs): the panel side (API keys, Reseller API).
- [CHANGELOG.md](CHANGELOG.md): what each version changes.

## Contributing

Bug reports and pull requests are welcome. See the organization's
[CONTRIBUTING.md](https://github.com/IPTVOS/.github/blob/main/CONTRIBUTING.md);
security problems go to [SECURITY.md](https://github.com/IPTVOS/.github/blob/main/SECURITY.md), not to issues.

## Licence

[MIT](LICENSE). The IPTV OS panel keeps its own licence. The IPTV OS name and
logo are not covered by the MIT licence.

---

<p align="center">
  <sub>Made by <a href="https://iptv-os.com">IPTV OS</a> ·
  <a href="https://docs.iptv-os.com">Docs</a> ·
  <a href="https://github.com/IPTVOS">GitHub</a> ·
  <a href="https://discord.gg/V3rVVaVP2H">Discord</a></sub>
</p>
