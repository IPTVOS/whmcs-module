# IPTV OS – WHMCS module: changelog

One version for both modules in the zip: the provisioning module
(`modules/servers/iptvos`) and the addon IPTV OS Manager
(`modules/addons/iptvos`). Newest first.

## 1.0.0 – unreleased

The first public version. Runs on WHMCS 9.0 and 9.1, PHP 8.2 to 8.4.

- **Two modules, one zip.** The provisioning module and the new addon
  **IPTV OS Manager** share one library (API client, idempotency, masking,
  texts) in `modules/servers/iptvos/lib`. The provisioning module works
  without the addon.
- **Provisioning:** Create, Suspend, Unsuspend, Terminate, Renew, Change
  Package, Change Password and Test Connection on the panel's Reseller API v1;
  Sync from panel (admin) and Reset password (client). Every write carries an
  `Idempotency-Key`, a renewal is keyed to its paid invoice, so a retry never
  charges twice.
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
  fix and import; an admin home widget.
- **Server Sync:** WHMCS' Sync lists the panel's lines (`ListAccounts`, by
  username).
- **Open in panel** signs the admin in with a one-time 60-second link when
  the key has `panel:login`.
- **Client area:** the line's status, package, expiry and connections, the
  Xtream login, the M3U, M3U Plus and Enigma2 links or the MAG portal, copy
  buttons and a QR code made inside WHMCS.
