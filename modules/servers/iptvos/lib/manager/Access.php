<?php
// Who sees IPTV OS Manager in WHMCS' Addons menu. WHMCS keeps it twice: the
// addon's "access" setting (tbladdonmodules, role ids "1,2") and the setting
// AddonModulesPerms (tblconfiguration, serialized role id → module → name),
// which the admin area's top menu and sidebar read. WHMCS writes both only
// when an admin saves the addon's Access Control; activating alone leaves
// the menu without the addon. Activate and Upgrade call grant(): it gives
// the Full Administrator role (and the activating admin's) access when no
// role has it yet, and adds the roles of one place to the other. It never
// takes a role away.

declare(strict_types=1);

namespace IptvOs\Whmcs;

final class Access
{
    public const MODULE = 'iptvos';
    public const PERMS = 'AddonModulesPerms';

    /**
     * The new access setting and AddonModulesPerms, null when both are
     * right already.
     *
     * @param list<int> $grant the roles when no role has access yet
     * @return array{access:string,perms:string}|null
     */
    public static function merge(string $access, string $perms, array $grant, string $name): ?array
    {
        $map = @unserialize($perms, ['allowed_classes' => false]);
        $map = is_array($map) ? $map : [];
        $roles = array_map('intval', array_filter(array_map('trim', explode(',', $access)), static fn (string $r): bool => ctype_digit($r)));
        foreach ($map as $role => $modules) {
            if (is_array($modules) && isset($modules[self::MODULE])) {
                $roles[] = (int) $role;
            }
        }
        $roles = array_values(array_unique(array_filter($roles, static fn (int $r): bool => $r > 0)));
        if ($roles === []) {
            $roles = array_values(array_unique(array_filter($grant, static fn (int $r): bool => $r > 0)));
        }
        sort($roles);
        foreach ($roles as $role) {
            $modules = is_array($map[$role] ?? null) ? $map[$role] : [];
            if (!isset($modules[self::MODULE])) {
                $modules[self::MODULE] = $name;
                $map[$role] = $modules;
            }
        }
        $out = ['access' => implode(',', $roles), 'perms' => serialize($map)];
        return $out['access'] === $access && $out['perms'] === $perms ? null : $out;
    }

    /**
     * Writes merge()'s answer to WHMCS. false when it could not (no
     * database): the admin then saves the Access Control by hand.
     */
    public static function grant(int $adminId, string $name): bool
    {
        try {
            $q = static fn () => \WHMCS\Database\Capsule::table('tbladdonmodules')->where('module', self::MODULE)->where('setting', 'access');
            $access = Value::str($q()->value('value'));
            $new = self::merge($access, Whmcs::setting(self::PERMS), [Roles::FULL_ADMIN, Roles::of($adminId)], $name);
            if ($new === null) {
                return true;
            }
            if ($q()->count() > 0) {
                $q()->update(['value' => $new['access']]);
            } else {
                \WHMCS\Database\Capsule::table('tbladdonmodules')->insert(['module' => self::MODULE, 'setting' => 'access', 'value' => $new['access']]);
            }
            return Whmcs::saveSetting(self::PERMS, $new['perms']);
        } catch (\Throwable) {
            return false;
        }
    }
}
