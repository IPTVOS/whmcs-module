<?php
// No Composer inside WHMCS: the classes of both modules (the server module
// and the addon load this), in order.

declare(strict_types=1);

require_once __DIR__ . '/Value.php';
require_once __DIR__ . '/Lang.php';
require_once __DIR__ . '/Whmcs.php';
require_once __DIR__ . '/Requirements.php';
require_once __DIR__ . '/Http.php';
require_once __DIR__ . '/Mask.php';
require_once __DIR__ . '/Service.php';
require_once __DIR__ . '/Client.php';
require_once __DIR__ . '/Qr.php';
require_once __DIR__ . '/Provisioner.php';
require_once __DIR__ . '/ClientView.php';
require_once __DIR__ . '/WhmcsStore.php';
require_once __DIR__ . '/Activity.php';
require_once __DIR__ . '/Migrations.php';
require_once __DIR__ . '/ModuleCall.php';
require_once __DIR__ . '/ReleaseKey.php';
require_once __DIR__ . '/Signature.php';
require_once __DIR__ . '/Zip.php';
require_once __DIR__ . '/Update.php';
require_once __DIR__ . '/Updater.php';
require_once __DIR__ . '/UpdatePage.php';
// the addon's management (IPTV OS Manager)
require_once __DIR__ . '/manager/Base.php';
require_once __DIR__ . '/manager/Access.php';
require_once __DIR__ . '/manager/Panels.php';
require_once __DIR__ . '/manager/Reconcile.php';
require_once __DIR__ . '/manager/Import.php';
require_once __DIR__ . '/manager/ActivitySearch.php';
require_once __DIR__ . '/manager/Jobs.php';
require_once __DIR__ . '/manager/Manager.php';
require_once __DIR__ . '/manager/Widget.php';
require_once __DIR__ . '/manager/ServiceTab.php';
// the setup wizard of IPTV OS Manager, and the welcome e-mail it installs
require_once __DIR__ . '/setup/SetupWhmcs.php';
require_once __DIR__ . '/setup/WelcomeMail.php';
require_once __DIR__ . '/setup/SetupWizard.php';
