<?php
// WHMCS' classes as far as the module uses them, in memory: Capsule (a query
// builder over arrays of rows), Illuminate's schema builder (it records the
// tables and their columns), the settings and the version. The real ones'
// names, so the module's code runs unchanged; PHPStan checks it against
// stubs/whmcs.stub instead.

declare(strict_types=1);

namespace WHMCS\Database {

    use Illuminate\Database\Schema\Builder;
    use IptvOs\Whmcs\Tests\FakeQuery;

    final class Capsule
    {
        /** @var array<string,list<array<string,mixed>>> table → rows */
        public static array $tables = [];
        public static ?Builder $schema = null;
        /** set: every call throws it (a database that is down) */
        public static ?\Throwable $fail = null;

        public static function reset(): void
        {
            self::$tables = [];
            self::$schema = new Builder();
            self::$fail = null;
        }

        public static function table(string $name): FakeQuery
        {
            if (self::$fail !== null) {
                throw self::$fail;
            }
            return new FakeQuery($name);
        }

        public static function schema(): Builder
        {
            if (self::$fail !== null) {
                throw self::$fail;
            }
            return self::$schema ??= new Builder();
        }
    }
}

namespace WHMCS {

    final class Application
    {
        /** "" = as WHMCS before it knew its version */
        public static string $canonical = '';

        public static function getInstance(): self
        {
            return new self();
        }

        public function getVersion(): Version\SemanticVersion
        {
            return new Version\SemanticVersion(self::$canonical);
        }
    }
}

namespace WHMCS\Version {

    final class SemanticVersion
    {
        public function __construct(private string $canonical)
        {
        }

        public function getCanonical(): string
        {
            return $this->canonical;
        }
    }
}

namespace WHMCS\Config {

    final class Setting
    {
        /** @var array<string,string> */
        public static array $values = [];

        public static function getValue(string $name): ?string
        {
            return self::$values[$name] ?? null;
        }

        public static function setValue(string $name, string $value): void
        {
            self::$values[$name] = $value;
        }
    }
}

namespace WHMCS\Module {

    abstract class AbstractWidget
    {
        /** @var string */
        protected $title = '';
        /** @var string */
        protected $description = '';
        /** @var int */
        protected $weight = 100;
        /** @var int */
        protected $columns = 1;
        /** @var bool */
        protected $cache = false;

        /** @return mixed */
        abstract public function getData();

        /** @param mixed $data */
        abstract public function generateOutput($data);

        public function title(): string
        {
            return $this->title;
        }
    }
}

namespace Illuminate\Database\Schema {

    class Builder
    {
        /** @var array<string,Blueprint> */
        public array $tables = [];
        public int $creates = 0;

        public function hasTable(string $table): bool
        {
            return isset($this->tables[$table]);
        }

        public function create(string $table, \Closure $callback): void
        {
            $this->creates++;
            $t = new Blueprint($table);
            $callback($t);
            $this->tables[$table] = $t;
            \WHMCS\Database\Capsule::$tables[$table] ??= [];
        }
    }

    class Blueprint
    {
        /** @var array<string,ColumnDefinition> */
        public array $columns = [];
        /** @var list<string> */
        public array $indexes = [];

        public function __construct(public string $table)
        {
        }

        private function add(string $name, string $type, ?int $length = null): ColumnDefinition
        {
            return $this->columns[$name] = new ColumnDefinition($type, $length);
        }

        public function increments(string $name): ColumnDefinition
        {
            return $this->add($name, 'increments');
        }

        public function dateTime(string $name): ColumnDefinition
        {
            return $this->add($name, 'dateTime');
        }

        public function string(string $name, int $length = 255): ColumnDefinition
        {
            return $this->add($name, 'string', $length);
        }

        public function text(string $name): ColumnDefinition
        {
            return $this->add($name, 'text');
        }

        public function unsignedInteger(string $name): ColumnDefinition
        {
            return $this->add($name, 'unsignedInteger');
        }

        public function index(string $column): void
        {
            $this->indexes[] = $column;
        }
    }

    class ColumnDefinition
    {
        public bool $nullable = false;
        public mixed $default = null;

        public function __construct(public string $type, public ?int $length)
        {
        }

        public function nullable(): static
        {
            $this->nullable = true;
            return $this;
        }

        public function default(mixed $value): static
        {
            $this->default = $value;
            return $this;
        }
    }
}

namespace IptvOs\Whmcs\Tests {

    use WHMCS\Database\Capsule;

    /** Capsule::table(): where (equality), join (on equal columns), max, value, count, get, insert. */
    final class FakeQuery
    {
        /** @var list<array<string,mixed>> rows with "table.column" keys */
        private array $rows;

        public function __construct(private string $table)
        {
            $this->rows = self::prefixed($table, Capsule::$tables[$table] ?? []);
        }

        /**
         * @param list<array<string,mixed>> $rows
         * @return list<array<string,mixed>>
         */
        private static function prefixed(string $table, array $rows): array
        {
            $out = [];
            foreach ($rows as $r) {
                $p = [];
                foreach ($r as $k => $v) {
                    $p[$table . '.' . $k] = $v;
                }
                $out[] = $p;
            }
            return $out;
        }

        private function col(string $c): string
        {
            return str_contains($c, '.') ? $c : $this->table . '.' . $c;
        }

        public function join(string $table, string $a, string $op, string $b): self
        {
            $out = [];
            foreach ($this->rows as $r) {
                foreach (self::prefixed($table, Capsule::$tables[$table] ?? []) as $o) {
                    $row = $r + $o;
                    if (($row[$a] ?? null) == ($row[$b] ?? null)) {
                        $out[] = $row;
                    }
                }
            }
            $this->rows = $out;
            return $this;
        }

        public function where(string $column, mixed $value): self
        {
            $c = $this->col($column);
            $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => ($r[$c] ?? null) == $value));
            return $this;
        }

        public function max(string $column): mixed
        {
            $c = $this->col($column);
            $values = array_map(static fn (array $r): mixed => $r[$c] ?? null, $this->rows);
            return $values === [] ? null : max($values);
        }

        public function value(string $column): mixed
        {
            return $this->rows[0][$this->col($column)] ?? null;
        }

        public function count(): int
        {
            return count($this->rows);
        }

        /** @return list<object> the rows without the table's prefix, as Illuminate's stdClass rows */
        public function get(): array
        {
            $out = [];
            foreach ($this->rows as $r) {
                $row = [];
                foreach ($r as $k => $v) {
                    if (str_starts_with($k, $this->table . '.')) {
                        $row[substr($k, strlen($this->table) + 1)] = $v;
                    }
                }
                $out[] = (object) $row;
            }
            return $out;
        }

        /** @param array<string,mixed> $row */
        public function insert(array $row): bool
        {
            Capsule::$tables[$this->table][] = $row;
            return true;
        }
    }
}
