<?php
// IPTV OS – WHMCS modules: English (the fallback of every other language).
// {name} is filled in; every language file has the same keys (LangTest).

return [
    // the client area (templates/overview.tpl as $lang, without "client.")
    'client.title' => 'Your TV access',
    'client.status' => 'Status',
    'client.package' => 'Package',
    'client.expires' => 'Expires',
    'client.connections' => 'Connections',
    'client.unlimited' => 'unlimited',
    'client.portal' => 'Portal URL',
    'client.mac' => 'MAC address',
    'client.xtream' => 'Xtream Codes login',
    'client.server' => 'Server',
    'client.username' => 'Username',
    'client.password' => 'Password',
    'client.show' => 'Show',
    'client.hide' => 'Hide',
    'client.copy' => 'Copy',
    'client.copied' => 'Copied',
    'client.playlists' => 'Playlists',
    'client.m3u_plus' => 'M3U Plus',
    'client.m3u' => 'M3U',
    'client.enigma2' => 'Enigma2',
    'client.enigma2_script' => 'Enigma2 script',
    'client.qr_mag' => 'Scan for the portal URL.',
    'client.qr_m3u' => 'Scan with your player app for the M3U Plus playlist.',
    'client.private' => 'Keep these details private: anyone with them can watch on your account. "Reset password" in the menu gives you a new password.',
    'client.not_ready' => 'The line is not set up yet.',
    'client.btn_reset' => 'Reset password',

    // the line's status (client area and the admin's service tab)
    'status.active' => 'active',
    'status.expired' => 'expired',
    'status.suspended' => 'suspended',
    'status.banned' => 'banned',
    'common.never' => 'never',

    // the product's Module Settings
    'opt.package' => 'Package',
    'opt.package_desc' => 'The panel package of a new line and of every renewal.',
    'opt.package_monthly' => 'Package (monthly)',
    'opt.package_monthly_desc' => 'Optional: when the service is billed monthly.',
    'opt.package_quarterly' => 'Package (quarterly)',
    'opt.package_semiannually' => 'Package (semi-annually)',
    'opt.package_annually' => 'Package (annually)',
    'opt.package_cycle_desc' => 'Optional: when the service is billed this way.',
    'opt.kind' => 'Line type',
    'opt.kind_line' => 'Line (M3U / Xtream)',
    'opt.kind_mag' => 'MAG box',
    'opt.kind_desc' => 'MAG: the box\'s MAC comes from the configurable option or custom field "MAC address".',
    'opt.username_style' => 'Username',
    'opt.username_whmcs' => 'The service\'s WHMCS username',
    'opt.username_random' => 'Random',
    'opt.username_email' => 'The client\'s e-mail prefix',
    'opt.trial' => 'Trial product',
    'opt.trial_desc' => 'A trial package: the line is not renewed.',

    // the package dropdowns
    'pkg.as_package' => '— as "Package" —',
    'pkg.option' => '{name} – {length}, {connections}, {credits} credits',
    'pkg.days' => '{days} days',
    'pkg.days_trial' => '{days} days trial',
    'pkg.trial_hours' => '{hours} h trial',
    'pkg.conn_unlimited' => 'unlimited connections',
    'pkg.conn_one' => '1 connection',
    'pkg.conn_n' => '{n} connections',

    // the admin's service tab and buttons
    'admin.line' => 'Panel line',
    'admin.none_yet' => 'None yet. "Sync from panel" finds a line whose external_ref is {ref}.',
    'admin.status' => 'Panel status',
    'admin.expiry' => 'Panel expiry',
    'admin.package' => 'Panel package',
    'admin.trial' => '(trial)',
    'admin.connections' => 'Connections',
    'admin.unlimited' => 'unlimited',
    'admin.mac' => 'MAC',
    'admin.api' => 'Panel API',
    'admin.api_newer' => '– newer than this module knows (v{known}): v1 keeps working, update the module from the panel (Account › API keys › WHMCS module).',
    'admin.open' => 'Open in panel',
    'admin.open_hint' => 'Enter the panel\'s access code as the server\'s Username in WHMCS to get a link here.',
    'admin.btn_sync' => 'Sync from panel',

    // what the module functions answer (WHMCS shows it to the admin)
    'err.no_package' => 'No package is chosen in the product\'s Module Settings.',
    'err.mac' => 'A MAG line needs the box\'s MAC address (configurable option or custom field "MAC address").',
    'err.username' => 'The username "{username}" is not allowed in the panel (letters, digits and _ . @ -, at most 64).',
    'err.trial_renew' => 'This is a trial product: trial lines are not renewed.',
    'err.renewed' => 'Already renewed for invoice #{invoice}: the panel did not charge or extend again.',
    'err.password' => 'The panel does not take this password: 4 to 72 characters, without / ? # & or spaces.',
    'err.no_line' => 'The panel has no line for this service (create it first, or "Sync from panel").',
    'err.no_line_ref' => 'The panel has no line for this service (external_ref {ref}).',
    'err.whmcs_save' => 'WHMCS did not save the username and password: {error}',

    // the panel's answers the module words itself
    'api.no_answer' => 'The panel did not answer ({error})',
    'api.not_json' => 'The panel answered something that is not JSON (is the hostname the panel?)',
    'api.not_found' => 'Not found (is this an IPTV OS panel with the Reseller API, version 1.1 or newer?)',
    'api.http' => 'The panel answered HTTP {status}',

    // Test Connection
    'test.api_old' => 'The panel speaks API v{api}, this module needs v{need}. Update the panel, or use the module the panel offers (Account › API keys › WHMCS module).',
    'test.scopes' => 'The API key lacks the scopes {scopes}. Create a key with the "WHMCS / provisioning" preset in the panel (Account › API keys).',

    // what the module runs on
    'req.whmcs' => 'The IPTV OS module needs WHMCS {min} or newer; this is WHMCS {version}.',
    'req.php' => 'The IPTV OS module needs PHP {min} or newer; this server runs PHP {version}.',

    // the addon (IPTV OS Manager)
    'addon.name' => 'IPTV OS Manager',
    'addon.description' => 'Setup, management and update notices for the IPTV OS provisioning module.',
    'addon.activated' => 'IPTV OS Manager is active: its activity table is ready.',
    'addon.activate_failed' => 'IPTV OS Manager could not make its tables: {error}',
    'addon.deactivated' => 'IPTV OS Manager is off. Its activity table is kept, and the provisioning module works without the addon.',
    'addon.status' => 'Status',
    'addon.version' => 'Module version',
    'addon.whmcs' => 'WHMCS',
    'addon.php' => 'PHP',
    'addon.supported' => 'supported',
    'addon.unknown' => 'unknown',
    'addon.activity' => 'Activity table',
    'addon.activity_ready' => 'ready ({n} entries)',
    'addon.activity_missing' => 'missing: deactivate and activate the addon again',
];
