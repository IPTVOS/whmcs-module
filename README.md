# IPTV OS – WHMCS module

WHMCS modules for IPTV OS panels, in one zip:

- **IPTV OS** (`modules/servers/iptvos/`), the provisioning module: WHMCS
  creates, suspends, unsuspends, renews, changes and deletes lines in your
  panel through its Reseller API v1, and your clients see their access
  details in the WHMCS client area.
- **IPTV OS Manager** (`modules/addons/iptvos/`), the addon: a dashboard of
  your panels, the reconciliation of WHMCS against the panels (also daily on
  WHMCS' cron), the import of existing lines, the activity record, bulk
  actions, settings and an admin home widget. The provisioning module works
  without it.

Both share one library (`modules/servers/iptvos/lib/`) and one version (see
`CHANGELOG.md`). MIT licence (see `LICENSE`); the panel keeps its own
licence. The module never contacts anyone but your panel.

## Requirements

- **WHMCS 9.0 or newer** (9.0 and 9.1 are tested) on **PHP 8.2, 8.3 or 8.4**
  with cURL. Below WHMCS 9.0 or PHP 8.2 the addon does not activate and Test
  Connection fails, each with the reason.
- An IPTV OS panel with the Reseller API v1 (`/api/v1/ping` answers).

## Install

1. Download the module in the panel under **Account › API keys › WHMCS
   module** (the version made for that panel; it is also a file of every
   IPTV OS release) and unpack `iptvos-whmcs-<version>.zip` into the WHMCS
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
   - Access Hash: the API key (or put it into Password)
   - Username (optional): the panel's access code, the part after the domain in
     the panel's address (`https://panel.example.com/x7k2/` → `x7k2`). Only
     used for the **Open in panel** link.
   - Secure: on (https)
   - **Test Connection** calls `/api/v1/ping` and checks that the key may read
     and write lines and read packages, and that the panel's API is not older
     than the module needs.
4. Create a product (type *Other*), then **Module Settings**: choose IPTV OS
   and the server group.
5. Optional, recommended: **System Settings › Addon Modules › IPTV OS
   Manager › Activate**, then **Configure** to choose the admin roles that
   may open it (Access Control). Activating makes the addon's tables; it
   checks the WHMCS and PHP versions first.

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
| Reset password (client button) | `POST /lines/{id}/password` | A new password in the panel and in WHMCS. |

When the saved line id is missing, every function finds the line by its
`external_ref` first.

Errors show the panel's message and its stable code, e.g.
`Not enough credits. [insufficient_credits]`.

### No double charges

Every write sends `Idempotency-Key: whmcs:<serviceid>:<action>:<invoiceid|ts>`.

- **Renew** uses the service's newest paid invoice: a second Renew of the same
  invoice (a retry, a second click) neither charges nor extends, and WHMCS
  shows *Already renewed for invoice #N*.
- The other writes use the time of the call. Inside one call, a timeout, 429,
  502–504 or `idempotency_in_progress` is retried with the same key, so the
  panel answers the first result instead of running it again.
- A **Create** whose answer was lost and that WHMCS runs again gets
  `external_ref_taken`; the module then adopts the line it made the first time.

## Client area

`templates/overview.tpl` (Smarty) shows the status, package, expiry and
connections, the Xtream login (server, username, password), the M3U Plus, M3U
and Enigma2 links, or the portal URL of a MAG box, with copy buttons and a QR
code (M3U Plus, or the MAG portal). The QR code is made inside WHMCS; no
outside service sees the login. Restyle the template freely. Its variables:

`error`, `kind` (line/mag), `status`, `status_text` (in the client's
language), `expired`, `expires`, `package`, `max_connections`, `server`,
`username`, `password`, `m3u`, `m3u_plus`, `enigma2`, `enigma2_script`,
`player_api`, `portal`, `macs`, `mac_list`, `qr_svg`, `serviceid`, and
`lang`, the texts (`{$lang.title}`; the `client.*` keys of the language
files).

## Admin area

The service's tab shows the panel line (id, username, type), its live status,
expiry, package and connections, the panel's API version (with a note when the
panel is newer than the module knows) and **Open in panel**. With IPTV OS
Manager active it also shows whether the service is in sync, **Reset
password** and **Resend welcome e-mail**, and **Open in panel** signs the
admin in with a one-time link valid 60 seconds (the key needs `panel:login`;
without it the link stays as before).

**Server Sync** (System Settings › Servers › the server › Sync) lists the
panel's lines by username, with the package as the product: WHMCS' own tool
can import or link them.

## IPTV OS Manager

**Addons › IPTV OS Manager**, the admin roles WHMCS' Access Control lets in.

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
  until it is done.
- **Activity:** every module call and fix, searchable by service, key, error
  code, action, result, panel and day, and as CSV.
- **Settings:** the defaults of new products (username, line type), how long
  the package list is kept, the client area's language, the low-credit
  alert and who gets it, the daily reconciliation and its expiry tolerance,
  and which admin roles may run fixes and bulk actions and import (Full
  Administrators always may; only they change the settings).
- **Widget** on the admin home: credits per panel, open mismatches, failed
  calls today and the last error.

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
enabled), with the API key, line passwords and MAG portal URLs masked.

With the addon active, every module function (Create, Renew, Suspend …),
fix, import and sign-in link is also written to the addon's own table `mod_iptvos_activity`, whether the
module log is on or not: the time, service, server, admin, result, the
panel's error code, the `Idempotency-Key` and how long it took. Messages
are masked as in the module log. A failed write never fails the call.

## Updates

Unpack the newer zip over both module folders. WHMCS then runs the addon's
upgrade once, which migrates its tables to the new version
(`lib/Migrations.php`, one step per version; a step checks what is there
first, so it can run twice). Deactivating the addon keeps its tables.

## Not in the module

Adult content and extra connections as configurable options: the Reseller
API v1 has no field for them yet.

## Development

```sh
scripts/ci/setup-tools.sh        # the local CI's tools, no root: php 8.2/8.3/8.4, pcov, phpunit, phpstan
integrations/whmcs/test.sh       # php -l and PHPUnit on each PHP, PHPStan, coverage, the zip
integrations/whmcs/build.sh      # dist/iptvos-whmcs-<version>.zip
```

`test.sh` takes the PHPs in `PHP_BINS` (the local CI and GitHub test 8.2,
8.3 and 8.4), PHPUnit and PHPStan as phars (`PHPUNIT_PHAR`,
`PHPSTAN_PHAR`). It fails when:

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

The API contract is `core/internal/apiv1/openapi.json`.
