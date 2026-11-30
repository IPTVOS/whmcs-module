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

namespace WHMCS\Service {

    /** WHMCS' on-demand renewal of a service: whether it offers it now, per service id. */
    final class ServiceOnDemandRenewal
    {
        /** @var array<int,bool> service id → renewable now; a service not here is unknown (null) */
        public static array $renewable = [];
        public static ?\Throwable $fail = null;

        private function __construct(private bool $now)
        {
        }

        public static function factoryByServiceId(int $serviceId): ?self
        {
            if (self::$fail !== null) {
                throw self::$fail;
            }
            return isset(self::$renewable[$serviceId]) ? new self(self::$renewable[$serviceId]) : null;
        }

        public function isRenewable(): bool
        {
            return $this->now;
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

        /** @param string|list<string> $columns */
        public function index(string|array $columns): void
        {
            $this->indexes[] = implode(',', (array) $columns);
        }

        /** @param string|list<string> $columns */
        public function unique(string|array $columns): void
        {
            $this->indexes[] = 'unique:' . implode(',', (array) $columns);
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

namespace Illuminate\Support {

    /**
     * A query's rows (Illuminate's Collection as far as the module uses it).
     *
     * @implements \IteratorAggregate<int,object>
     */
    final class Collection implements \IteratorAggregate, \Countable
    {
        /** @param list<object> $items */
        public function __construct(private array $items)
        {
        }

        /** @return list<object> */
        public function all(): array
        {
            return $this->items;
        }

        public function getIterator(): \ArrayIterator
        {
            return new \ArrayIterator($this->items);
        }

        public function count(): int
        {
            return count($this->items);
        }
    }
}

namespace IptvOs\Whmcs\Tests {

    use Illuminate\Support\Collection;
    use WHMCS\Database\Capsule;

    /**
     * Capsule::table() over arrays of rows: select (with "t.col as alias"),
     * join (on equal columns), where (=, !=, <>, <, <=, >, >=, like), whereIn,
     * whereNull, orderBy, limit, offset, get, first, max, value, count,
     * insert, insertGetId, update and delete.
     */
    final class FakeQuery
    {
        /** @var list<array<string,mixed>> rows with "table.column" keys, "#" = the row's index in its table */
        private array $rows;
        /** @var list<string> */
        private array $select = [];
        /** @var list<array{string,string}> */
        private array $order = [];
        private ?int $limit = null;
        private int $offset = 0;
        /** @var list<string> the joined tables */
        private array $joined = [];

        public function __construct(private string $table)
        {
            $this->rows = self::prefixed($table, Capsule::$tables[$table] ?? [], true);
        }

        /**
         * @param list<array<string,mixed>> $rows
         * @return list<array<string,mixed>>
         */
        private static function prefixed(string $table, array $rows, bool $index = false): array
        {
            $out = [];
            foreach ($rows as $i => $r) {
                $p = $index ? ['#' => $i] : [];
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

        public function select(string ...$columns): self
        {
            $this->select = array_values($columns);
            return $this;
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
            $this->joined[] = $table;
            return $this;
        }

        public function where(string $column, mixed $op = null, mixed $value = null): self
        {
            if (func_num_args() === 2) {
                [$op, $value] = ['=', $op];
            }
            $c = $this->col($column);
            $this->rows = array_values(array_filter($this->rows, static function (array $r) use ($c, $op, $value): bool {
                $v = $r[$c] ?? null;
                return match ($op) {
                    '=' => $v == $value,
                    '!=', '<>' => $v != $value,
                    '<' => $v < $value,
                    '<=' => $v <= $value,
                    '>' => $v > $value,
                    '>=' => $v >= $value,
                    'like' => (bool) preg_match('/^' . str_replace('%', '.*', preg_quote((string) $value, '/')) . '$/is', (string) $v),
                    default => throw new \LogicException('operator ' . (string) $op),
                };
            }));
            return $this;
        }

        /** @param list<mixed> $values */
        public function whereIn(string $column, array $values): self
        {
            $c = $this->col($column);
            $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => in_array($r[$c] ?? null, $values, false)));
            return $this;
        }

        public function whereNull(string $column): self
        {
            $c = $this->col($column);
            $this->rows = array_values(array_filter($this->rows, static fn (array $r): bool => ($r[$c] ?? null) === null));
            return $this;
        }

        public function orderBy(string $column, string $direction = 'asc'): self
        {
            $this->order[] = [$this->col($column), strtolower($direction)];
            return $this;
        }

        public function limit(int $n): self
        {
            $this->limit = $n;
            return $this;
        }

        public function offset(int $n): self
        {
            $this->offset = $n;
            return $this;
        }

        /** @return list<array<string,mixed>> */
        private function picked(): array
        {
            $rows = $this->rows;
            if ($this->order !== []) {
                usort($rows, function (array $x, array $y): int {
                    foreach ($this->order as [$c, $dir]) {
                        $cmp = ($x[$c] ?? null) <=> ($y[$c] ?? null);
                        if ($cmp !== 0) {
                            return $dir === 'desc' ? -$cmp : $cmp;
                        }
                    }
                    return 0;
                });
            }
            return array_slice($rows, $this->offset, $this->limit);
        }

        /** @param array<string,mixed> $r */
        private function shape(array $r): object
        {
            $out = [];
            if ($this->select === []) {
                foreach (array_reverse(array_merge([$this->table], $this->joined)) as $t) {
                    foreach ($r as $k => $v) {
                        if (str_starts_with($k, $t . '.')) {
                            $out[substr($k, strlen($t) + 1)] = $v;
                        }
                    }
                }
                return (object) $out;
            }
            foreach ($this->select as $spec) {
                $parts = preg_split('/\s+as\s+/i', $spec) ?: [$spec];
                $c = $this->col(trim($parts[0]));
                $name = isset($parts[1]) ? trim($parts[1]) : substr($c, (int) strrpos($c, '.') + 1);
                $out[$name] = $r[$c] ?? null;
            }
            return (object) $out;
        }

        public function get(): Collection
        {
            return new Collection(array_map(fn (array $r): object => $this->shape($r), $this->picked()));
        }

        public function first(): ?object
        {
            $rows = $this->picked();
            return $rows === [] ? null : $this->shape($rows[0]);
        }

        public function max(string $column): mixed
        {
            $c = $this->col($column);
            $values = array_map(static fn (array $r): mixed => $r[$c] ?? null, $this->rows);
            return $values === [] ? null : max($values);
        }

        public function value(string $column): mixed
        {
            $rows = $this->picked();
            return $rows[0][$this->col($column)] ?? null;
        }

        public function count(): int
        {
            return count($this->rows);
        }

        /** @param array<string,mixed> $row a table made with increments('id') numbers it */
        public function insert(array $row): bool
        {
            $t = Capsule::schema()->tables[$this->table] ?? null;
            if ($t !== null && ($t->columns['id']->type ?? '') === 'increments' && !isset($row['id'])) {
                $ids = array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), Capsule::$tables[$this->table] ?? []);
                $row = ['id' => ($ids === [] ? 0 : max($ids)) + 1] + $row;
            }
            Capsule::$tables[$this->table][] = $row;
            return true;
        }

        /** @param array<string,mixed> $row */
        public function insertGetId(array $row): int
        {
            $ids = array_map(static fn (array $r): int => (int) ($r['id'] ?? 0), Capsule::$tables[$this->table] ?? []);
            $row = ['id' => ($ids === [] ? 0 : max($ids)) + 1] + $row;
            Capsule::$tables[$this->table][] = $row;
            return (int) $row['id'];
        }

        /** @param array<string,mixed> $values */
        public function update(array $values): int
        {
            $n = 0;
            foreach ($this->rows as $r) {
                if (isset($r['#'])) {
                    Capsule::$tables[$this->table][(int) $r['#']] = $values + Capsule::$tables[$this->table][(int) $r['#']];
                    $n++;
                }
            }
            return $n;
        }

        public function delete(): int
        {
            $n = 0;
            foreach ($this->rows as $r) {
                if (isset($r['#'])) {
                    unset(Capsule::$tables[$this->table][(int) $r['#']]);
                    $n++;
                }
            }
            Capsule::$tables[$this->table] = array_values(Capsule::$tables[$this->table] ?? []);
            return $n;
        }
    }
}

namespace {
    // the fake is Illuminate's query builder by name, so type hints accept it
    class_alias(\IptvOs\Whmcs\Tests\FakeQuery::class, 'Illuminate\Database\Query\Builder');
}
