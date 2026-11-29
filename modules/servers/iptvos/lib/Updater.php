<?php
// The one-click update: the zip from the panel is taken only when the release
// key's signature of its checksum line verifies and the zip has that SHA-256
// (and ping's). It is unpacked next to the module folders, then both folders
// are swapped for the new ones by renaming, the old ones kept as the backup
// (modules/servers/.iptvos-backup, modules/addons/.iptvos-backup) for Roll
// back. A step that fails puts back what was renamed. The addon's tables are
// migrated by the new code on the next page (the old classes are loaded in
// this request); Roll back puts the folders back and leaves the tables, which
// the older version works with.

declare(strict_types=1);

namespace IptvOs\Whmcs;

/** Why the update or roll back did not run: a text key of lang/ and its values. */
final class UpdateError extends \RuntimeException
{
    /**
     * @param array<string,string|int> $vars
     * @param UpdateError|null $cause the step that failed first (its text is {reason})
     */
    public function __construct(public readonly string $key, public readonly array $vars = [], public readonly ?UpdateError $cause = null)
    {
        parent::__construct($key);
    }

    public function text(Lang $l): string
    {
        return $l->t($this->key, $this->vars + ($this->cause !== null ? ['reason' => $this->cause->text($l)] : []));
    }
}

final class Updater
{
    public const LIVE = 'iptvos';
    public const STAGE = '.iptvos-update';
    public const BACKUP = '.iptvos-backup';
    public const OLD = '.iptvos-old';
    /** In modules/servers: when and from which version the backup is. */
    public const MANIFEST = '.iptvos-backup.json';
    public const MAX_ZIP = 20 << 20;
    /** The folders of the zip, under modules/. */
    private const ROOTS = ['servers', 'addons'];
    private const NEEDED = ['servers/iptvos/iptvos.php', 'servers/iptvos/lib/autoload.php', 'servers/iptvos/lib/Service.php', 'addons/iptvos/iptvos.php'];

    /** @var callable():int */
    private $clock;

    /**
     * @param string $modules WHMCS' modules folder
     * @param string $publicKey the release key (base64, raw Ed25519)
     * @param callable():int|null $clock unix time
     */
    public function __construct(private string $modules, private string $publicKey = ReleaseKey::ED25519, ?callable $clock = null)
    {
        $this->modules = rtrim($modules, '/');
        $this->clock = $clock ?? static fn (): int => time();
    }

    /** The modules folder of this WHMCS: lib/ is in modules/servers/iptvos. */
    public static function forWhmcs(): self
    {
        return new self(dirname(__DIR__, 3));
    }

    /**
     * Why this update cannot run by one click; [] when it can.
     *
     * @return list<UpdateError>
     */
    public function blockers(Available $a, bool $fullAdmin): array
    {
        $out = [];
        if ($a->panelFirst()) {
            $out[] = new UpdateError('update.panel_first', ['new' => $a->release->version, 'need' => $a->release->minApiVersion, 'api' => $a->apiVersion]);
        }
        if (!$fullAdmin) {
            $out[] = new UpdateError('update.need_full_admin');
        }
        if (!$a->release->signed()) {
            $out[] = new UpdateError('update.unsigned');
        }
        if (Signature::backend() === '') {
            $out[] = new UpdateError('update.no_crypto');
        }
        if (!function_exists('gzinflate')) {
            $out[] = new UpdateError('update.no_zlib');
        }
        $paths = $this->notWritable();
        if ($paths !== []) {
            $out[] = new UpdateError('update.not_writable', ['paths' => implode(', ', $paths)]);
        }
        return $out;
    }

    /**
     * The folders PHP would have to write to but cannot (modules/…): both
     * module folders and every folder in them (they become the backup that a
     * later update deletes) and the folders they are in.
     *
     * @return list<string>
     */
    public function notWritable(): array
    {
        $out = [];
        foreach (self::ROOTS as $root) {
            $dir = $this->modules . '/' . $root;
            if (!is_dir($dir . '/' . self::LIVE)) {
                $out[] = 'modules/' . $root . '/' . self::LIVE . ' (missing)';
                continue;
            }
            foreach (array_merge([$dir], self::dirs($dir . '/' . self::LIVE)) as $d) {
                if (!is_writable($d)) {
                    $out[] = 'modules/' . substr($d, strlen($this->modules) + 1);
                }
            }
        }
        return array_slice($out, 0, 5);
    }

    /**
     * Checks the zip of $r: the release key's signature of the checksum line,
     * the SHA-256 it lists (and ping's), then the zip itself (only the two
     * module folders, the version $r says, newer than $installed).
     *
     * @return array<string,string> the files, under modules/ ("servers/iptvos/…")
     * @throws UpdateError
     */
    public function check(ModuleRelease $r, string $zip, string $installed = Module::VERSION): array
    {
        if ($r->sums === null || $r->signature === null) {
            throw new UpdateError('update.unsigned');
        }
        if (Signature::backend() === '') {
            throw new UpdateError('update.no_crypto');
        }
        if (!Signature::verify($r->sums, $r->signature, $this->publicKey)) {
            throw new UpdateError('update.bad_signature');
        }
        $listed = null;
        foreach (preg_split('/\r?\n/', $r->sums) ?: [] as $line) {
            if (preg_match('/^([0-9a-f]{64}) [ *](\S+)$/', trim($line), $m) && $m[2] === $r->file) {
                $listed = $m[1];
            }
        }
        if ($listed === null) {
            throw new UpdateError('update.not_listed', ['file' => $r->file]);
        }
        if (!hash_equals($listed, $r->sha256) || !hash_equals($listed, hash('sha256', $zip))) {
            throw new UpdateError('update.bad_hash');
        }
        if (!Updates::newer($r->version, $installed)) {
            throw new UpdateError('update.not_newer', ['new' => $r->version, 'have' => $installed]);
        }
        if (!function_exists('gzinflate')) {
            throw new UpdateError('update.no_zlib');
        }
        try {
            $raw = Zip::read($zip);
        } catch (\RuntimeException $e) {
            throw new UpdateError('update.bad_zip', ['error' => $e->getMessage()]);
        }
        $files = [];
        foreach ($raw as $name => $bytes) {
            if (!self::safe($name)) {
                throw new UpdateError('update.bad_zip', ['error' => 'not in a module folder: ' . $name]);
            }
            $files[substr($name, strlen('modules/'))] = $bytes;
        }
        foreach (self::NEEDED as $f) {
            if (!isset($files[$f])) {
                throw new UpdateError('update.bad_zip', ['error' => 'no modules/' . $f]);
            }
        }
        $found = preg_match("/const VERSION = '([^']*)'/", $files['servers/iptvos/lib/Service.php'], $m) ? $m[1] : '?';
        if ($found !== $r->version) {
            throw new UpdateError('update.wrong_version', ['found' => $found, 'new' => $r->version]);
        }
        return $files;
    }

    /**
     * Checks and installs the zip of $r: unpacked next to the module
     * folders, then swapped in, the old folders kept as the backup.
     *
     * @throws UpdateError nothing changed (what was renamed is back)
     */
    public function install(ModuleRelease $r, string $zip, int $adminId = 0, string $installed = Module::VERSION): void
    {
        $files = $this->check($r, $zip, $installed);
        $this->locked(function () use ($files, $r, $adminId, $installed): void {
            $blocked = $this->notWritable();
            if ($blocked !== []) {
                throw new UpdateError('update.not_writable', ['paths' => implode(', ', $blocked)]);
            }
            foreach (self::ROOTS as $root) {
                $stage = $this->path($root, self::STAGE);
                self::remove($stage);
                foreach ($files as $name => $bytes) {
                    if (!str_starts_with($name, $root . '/' . self::LIVE . '/')) {
                        continue;
                    }
                    $to = $stage . substr($name, strlen($root . '/' . self::LIVE));
                    if ((!is_dir(dirname($to)) && !@mkdir(dirname($to), 0755, true)) || @file_put_contents($to, $bytes) !== strlen($bytes)) {
                        $this->restored([], new UpdateError('update.write_failed', ['path' => 'modules/' . $root . '/' . self::STAGE]));
                    }
                }
            }
            // the backup of an earlier update is set aside, and back should this one fail
            $kept = [];
            foreach (self::ROOTS as $root) {
                self::remove($this->path($root, self::OLD));
                if (is_dir($this->path($root, self::BACKUP))) {
                    if (!@rename($this->path($root, self::BACKUP), $this->path($root, self::OLD))) {
                        $this->restored($kept, new UpdateError('update.move_failed', ['from' => 'modules/' . $root . '/' . self::BACKUP, 'to' => 'modules/' . $root . '/' . self::OLD]));
                    }
                    $kept[] = $root;
                }
            }
            try {
                $this->swap([[self::LIVE, self::BACKUP], [self::STAGE, self::LIVE]]);
            } catch (UpdateError $e) {
                $this->restored($kept, $e);
            }
            // without the manifest the new version would not know its backup (no
            // migrations, no Roll back): the old version goes back in
            if (!$this->writeManifest(['from' => $installed, 'to' => $r->version, 'at' => ($this->clock)(), 'admin' => $adminId, 'migrated' => false])) {
                $e = new UpdateError('update.write_failed', ['path' => 'modules/servers/' . self::MANIFEST]);
                try {
                    $this->swap([[self::LIVE, self::STAGE], [self::BACKUP, self::LIVE]]);
                } catch (UpdateError $back) {
                    throw new UpdateError('update.stuck', ['undo' => Value::str($back->vars['undo'] ?? null, Value::str($back->vars['from'] ?? null) . ' → ' . Value::str($back->vars['to'] ?? null))], $e);
                }
                $this->restored($kept, $e);
            }
            foreach (self::ROOTS as $root) {
                self::remove($this->path($root, self::OLD));
            }
            $this->invalidate();
        });
    }

    /**
     * The backup of the last update: the version in it, the one it was
     * updated to, when, and whether the new version migrated the tables;
     * null without a (whole) backup.
     *
     * @return array{from:string,to:string,at:int,admin:int,migrated:bool}|null
     */
    public function backup(): ?array
    {
        foreach (self::ROOTS as $root) {
            if (!is_dir($this->path($root, self::BACKUP))) {
                return null;
            }
        }
        $service = @file_get_contents($this->path('servers', self::BACKUP) . '/lib/Service.php');
        $from = is_string($service) && preg_match("/const VERSION = '([^']*)'/", $service, $m) ? $m[1] : '?';
        $json = @file_get_contents($this->path('servers', self::MANIFEST));
        $m = Value::map(json_decode(is_string($json) ? $json : '', true));
        return [
            'from' => $from,
            'to' => Value::str($m['to'] ?? null),
            'at' => Value::int($m['at'] ?? null),
            'admin' => Value::int($m['admin'] ?? null),
            'migrated' => Value::bool($m['migrated'] ?? null),
        ];
    }

    /**
     * The new version migrated the tables (the result page runs that once).
     *
     * @throws UpdateError the manifest could not be written (the next page migrates again)
     */
    public function markMigrated(): void
    {
        $b = $this->backup();
        if ($b !== null) {
            $b['migrated'] = true;
            if (!$this->writeManifest($b)) {
                throw new UpdateError('update.write_failed', ['path' => 'modules/servers/' . self::MANIFEST]);
            }
        }
    }

    /**
     * Puts the backup back as the module folders; the folders it replaces
     * are deleted.
     *
     * @return string the version that is back
     * @throws UpdateError nothing changed
     */
    public function rollback(): string
    {
        $b = $this->backup();
        if ($b === null) {
            throw new UpdateError('update.no_backup');
        }
        $this->locked(function (): void {
            foreach (self::ROOTS as $root) {
                self::remove($this->path($root, self::OLD));
            }
            $this->swap([[self::LIVE, self::OLD], [self::BACKUP, self::LIVE]]);
            foreach (self::ROOTS as $root) {
                self::remove($this->path($root, self::OLD));
            }
            @unlink($this->path('servers', self::MANIFEST));
            $this->invalidate();
        });
        return $b['from'];
    }

    /**
     * Renames, for each module folder, every pair in order; when one fails
     * every rename before it is undone.
     *
     * @param list<array{string,string}> $moves
     * @throws UpdateError
     */
    private function swap(array $moves): void
    {
        $done = [];
        foreach (self::ROOTS as $root) {
            foreach ($moves as [$from, $to]) {
                $a = $this->path($root, $from);
                $b = $this->path($root, $to);
                if (file_exists($b) || !@rename($a, $b)) {
                    $failed = new UpdateError('update.move_failed', ['from' => 'modules/' . $root . '/' . $from, 'to' => 'modules/' . $root . '/' . $to]);
                    $left = [];
                    foreach (array_reverse($done) as [$x, $y]) {
                        if (!@rename($y, $x)) {
                            $left[] = $this->rel($y) . ' → ' . $this->rel($x);
                        }
                    }
                    if ($left !== []) {
                        throw new UpdateError('update.stuck', ['undo' => implode(', ', $left)], $failed);
                    }
                    throw $failed;
                }
                $done[] = [$a, $b];
            }
        }
    }

    /**
     * After a failed install: the stages go, the earlier backup set aside
     * (in $roots) comes back, and the install's error $e is thrown – or,
     * when that backup cannot come back, update.stuck with what to rename.
     *
     * @param list<string> $roots
     * @throws UpdateError always
     */
    private function restored(array $roots, UpdateError $e): never
    {
        foreach (self::ROOTS as $root) {
            self::remove($this->path($root, self::STAGE));
        }
        $left = [];
        foreach ($roots as $root) {
            if (!@rename($this->path($root, self::OLD), $this->path($root, self::BACKUP))) {
                $left[] = $this->rel($this->path($root, self::OLD)) . ' → ' . $this->rel($this->path($root, self::BACKUP));
            }
        }
        throw $left === [] ? $e : new UpdateError('update.stuck', ['undo' => implode(', ', $left)], $e);
    }

    /** A path as the messages show it: from modules/. */
    private function rel(string $path): string
    {
        return 'modules' . substr($path, strlen($this->modules));
    }

    /** @param callable():void $fn */
    private function locked(callable $fn): void
    {
        $lock = @fopen($this->path('servers', '.iptvos-update.lock'), 'c');
        if ($lock === false) {
            throw new UpdateError('update.write_failed', ['path' => 'modules/servers/.iptvos-update.lock']);
        }
        // a browser that goes away must not stop PHP between two renames
        $abort = ignore_user_abort(true);
        try {
            if (!flock($lock, LOCK_EX | LOCK_NB)) {
                throw new UpdateError('update.busy');
            }
            $fn();
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
            ignore_user_abort((bool) $abort);
        }
    }

    /** @param array<string,mixed> $m */
    private function writeManifest(array $m): bool
    {
        $json = (string) json_encode($m, JSON_UNESCAPED_SLASHES);
        return @file_put_contents($this->path('servers', self::MANIFEST), $json) === strlen($json);
    }

    /** OPcache may keep the old files' code: it is told they changed. */
    private function invalidate(): void
    {
        clearstatcache();
        if (!function_exists('opcache_invalidate')) {
            return;
        }
        foreach (self::ROOTS as $root) {
            foreach (self::files($this->path($root, self::LIVE)) as $f) {
                if (str_ends_with($f, '.php')) {
                    @opcache_invalidate($f, true);
                }
            }
        }
    }

    private function path(string $root, string $name): string
    {
        return $this->modules . '/' . $root . '/' . $name;
    }

    /** A zip entry inside one of the two module folders, without "..", "." or empty parts. */
    private static function safe(string $name): bool
    {
        if (!str_starts_with($name, 'modules/servers/iptvos/') && !str_starts_with($name, 'modules/addons/iptvos/')) {
            return false;
        }
        if (preg_match('/[\x00-\x1f\\\\:]/', $name)) {
            return false;
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '' || $part === '.' || $part === '..') {
                return false;
            }
        }
        return true;
    }

    /**
     * Deletes one of the updater's own folders (stage, backup, old); a
     * module folder or anything else is never deleted.
     */
    private static function remove(string $dir): void
    {
        if (!in_array(basename($dir), [self::STAGE, self::BACKUP, self::OLD], true) || is_link($dir) || !is_dir($dir)) {
            return;
        }
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($items as $item) {
            if (!$item instanceof \SplFileInfo) {
                continue;
            }
            if ($item->isDir() && !$item->isLink()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($dir);
    }

    /** @return list<string> $dir and every folder in it */
    private static function dirs(string $dir): array
    {
        $out = [$dir];
        $items = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::SELF_FIRST);
        foreach ($items as $item) {
            if ($item instanceof \SplFileInfo && $item->isDir() && !$item->isLink()) {
                $out[] = $item->getPathname();
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function files(string $dir): array
    {
        if (!is_dir($dir)) {
            return [];
        }
        $out = [];
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($dir, \FilesystemIterator::SKIP_DOTS)) as $item) {
            if ($item instanceof \SplFileInfo && $item->isFile()) {
                $out[] = $item->getPathname();
            }
        }
        return $out;
    }
}
