# IPTV OS – WHMCS module

A WHMCS server (provisioning) module for IPTV OS panels. WHMCS creates,
suspends, unsuspends, renews, changes and deletes lines in your panel through
its Reseller API v1, and your clients see their access details in the WHMCS
client area. MIT licence (see `LICENSE`); the panel keeps its own licence.

Needs WHMCS 8.x, PHP 8.1 or newer with cURL, and an IPTV OS panel with the
Reseller API v1 (`/api/v1/ping` answers).

## Install

1. Download the module in the panel under **Account › API keys › WHMCS
   module** (the version made for that panel; it is also a file of every
   IPTV OS release) and unpack `iptvos-whmcs-<version>.zip` into the WHMCS
   folder. It holds `modules/servers/iptvos/` only. To update, unpack the
   newer zip over it.
2. In the panel, create an API key under **Account › API keys** with the
   preset **WHMCS / provisioning** (lines, packages and credits). Limit it to
   your WHMCS server's IP address.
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

`error`, `kind` (line/mag), `status`, `expired`, `expires`, `package`,
`max_connections`, `server`, `username`, `password`, `m3u`, `m3u_plus`,
`enigma2`, `enigma2_script`, `player_api`, `portal`, `macs`, `mac_list`,
`qr_svg`, `serviceid`.

## Admin area

The service's tab shows the panel line (id, username, type), its live status,
expiry, package and connections, the panel's API version (with a note when the
panel is newer than the module knows) and **Open in panel**.

## Module log

Every call goes to WHMCS' module log (**System Logs › Module Log**, when
enabled), with the API key, line passwords and MAG portal URLs masked.

## Not in v1

Adult content and extra connections as configurable options (the Reseller API
v1 has no field for them yet), a WHMCS Marketplace listing, an addon with a
credits widget, and importing existing lines into WHMCS.

## Development

```sh
scripts/ci/setup-tools.sh        # php and phpunit for the local CI, no root
integrations/whmcs/test.sh       # php -l, PHPUnit with a mocked panel, the zip
integrations/whmcs/build.sh      # dist/iptvos-whmcs-<version>.zip
```

The API contract is `core/internal/apiv1/openapi.json`.
