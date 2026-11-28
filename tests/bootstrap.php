<?php
// The tests run without WHMCS: its few functions the module calls are stubs
// here that record what they got.

declare(strict_types=1);

define('WHMCS', true);

require __DIR__ . '/../modules/servers/iptvos/lib/autoload.php';
require __DIR__ . '/Fakes.php';
require __DIR__ . '/../modules/servers/iptvos/iptvos.php';

/** @var list<array<int,mixed>> */
$GLOBALS['iptvos_test_log'] = [];
/** @var list<array{string,array<string,mixed>}> */
$GLOBALS['iptvos_test_localapi'] = [];

function logModuleCall(string $module, string $action, mixed $request, mixed $response, mixed $processed = '', array $replace = []): void
{
    $GLOBALS['iptvos_test_log'][] = [$module, $action, $request, $response, $processed, $replace];
}

/** @param array<string,mixed> $values */
function localAPI(string $command, array $values, ?string $admin = null): array
{
    $GLOBALS['iptvos_test_localapi'][] = [$command, $values];
    return ['result' => 'success'];
}
