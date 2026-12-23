<?php
// The tests run without WHMCS: its few functions the module calls are stubs
// here that record what they got, its classes are fakes (WhmcsFakes.php).
// Both modules are loaded into one PHP, as WHMCS may do: a function name
// they share would stop here.

declare(strict_types=1);

define('WHMCS', true);

require __DIR__ . '/../modules/servers/iptvos/lib/autoload.php';
require __DIR__ . '/WhmcsFakes.php';
require __DIR__ . '/Fakes.php';
require __DIR__ . '/World.php';
require __DIR__ . '/UpdateFixtures.php';
require __DIR__ . '/../modules/servers/iptvos/iptvos.php';
require __DIR__ . '/../modules/addons/iptvos/iptvos.php';

/** @var list<array<int,mixed>> */
$GLOBALS['iptvos_test_log'] = [];
/** @var array<string,list<array<string,mixed>>> what localAPI answers per command, in order (the last one repeats) */
$GLOBALS['iptvos_test_localapi_answers'] = [];
/** @var list<array{string,array<string,mixed>}> */
$GLOBALS['iptvos_test_localapi'] = [];
/** @var array<string,mixed> what localAPI answers */
$GLOBALS['iptvos_test_localapi_answer'] = ['result' => 'success'];
/** @var array<string,list<array<string,mixed>>> what localAPI answers per command, in order (the last one repeats) */
$GLOBALS['iptvos_test_localapi_answers'] = [];

function logModuleCall(string $module, string $action, mixed $request, mixed $response, mixed $processed = '', array $replace = []): void
{
    $GLOBALS['iptvos_test_log'][] = [$module, $action, $request, $response, $processed, $replace];
}

/** @param array<string,mixed> $values */
function localAPI(string $command, array $values, ?string $admin = null): array
{
    $GLOBALS['iptvos_test_localapi'][] = [$command, $values];
    $queue = &$GLOBALS['iptvos_test_localapi_answers'][$command];
    if (is_array($queue) && $queue !== []) {
        return count($queue) > 1 ? array_shift($queue) : $queue[0];
    }
    return $GLOBALS['iptvos_test_localapi_answer'];
}

/** @var array<string,list<callable>> hook point → its functions (the addon's hooks.php) */
$GLOBALS['iptvos_test_hooks'] = [];
/** @var list<string> */
$GLOBALS['iptvos_test_activity'] = [];
/** what generate_token('plain') answers ("" = as outside a session) */
$GLOBALS['iptvos_test_token'] = 'tok3n';

function add_hook(string $point, int $priority, callable $fn): void
{
    $GLOBALS['iptvos_test_hooks'][$point][] = $fn;
}

function generate_token(string $type = 'form'): string
{
    return $GLOBALS['iptvos_test_token'];
}

/** @var array<string,string> route → its path, "%s" the first argument (WHMCS throws for any other route) */
$GLOBALS['iptvos_test_routes'] = [];

function routePath(string $route, mixed ...$args): string
{
    $path = $GLOBALS['iptvos_test_routes'][$route] ?? throw new \RuntimeException('no route ' . $route);
    return sprintf($path, ...$args);
}

function logActivity(string $message, int $userId = 0): void
{
    $GLOBALS['iptvos_test_activity'][] = $message;
}

require __DIR__ . '/../modules/addons/iptvos/hooks.php';
require __DIR__ . '/../modules/servers/iptvos/hooks.php';
