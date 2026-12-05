<?php

declare(strict_types=1);

error_reporting(E_ALL);
set_error_handler(static function (int $severity, string $message, string $file, int $line): bool {
    if (!(error_reporting() & $severity)) {
        return false;
    }

    throw new \ErrorException($message, 0, $severity, $file, $line);
});

$paymosLpPluginDirEnv = getenv('PAYMOS_LP_TEST_PLUGIN_DIR');
if (!is_string($paymosLpPluginDirEnv) || trim($paymosLpPluginDirEnv) === '' || !is_dir($paymosLpPluginDirEnv)) {
    throw new \RuntimeException(
        'PAYMOS_LP_TEST_PLUGIN_DIR must be set to the extracted built LearnPress plugin ZIP directory.'
    );
}

$paymosLpPluginDirResolved = realpath($paymosLpPluginDirEnv);
if ($paymosLpPluginDirResolved === false || !is_dir($paymosLpPluginDirResolved)) {
    throw new \RuntimeException('PAYMOS_LP_TEST_PLUGIN_DIR could not be resolved: ' . $paymosLpPluginDirEnv);
}
$paymosLpPluginDir = rtrim(str_replace('\\', '/', $paymosLpPluginDirResolved), '/') . '/';

$paymosLpScopedSdkClient = $paymosLpPluginDir . 'vendor/paymos/php-sdk/src/Client.php';
if (!is_file($paymosLpScopedSdkClient)) {
    throw new \RuntimeException(
        'PAYMOS_LP_TEST_PLUGIN_DIR is missing the bundled scoped PHP SDK: ' . $paymosLpScopedSdkClient
    );
}

$paymosLpBootstrapFile = is_file($paymosLpPluginDir . 'paymos-stablecoin-payments-for-learnpress.php')
    ? $paymosLpPluginDir . 'paymos-stablecoin-payments-for-learnpress.php'
    : $paymosLpPluginDir . 'paymos-learnpress.php';
if (!is_file($paymosLpBootstrapFile)) {
    throw new \RuntimeException('PAYMOS_LP_TEST_PLUGIN_DIR is missing main plugin bootstrap PHP file.');
}

if (!defined('ABSPATH')) {
    define('ABSPATH', $paymosLpPluginDir);
}
if (!defined('DB_NAME')) {
    define('DB_NAME', 'paymos_lp_test');
}
if (!defined('ARRAY_A')) {
    define('ARRAY_A', 'ARRAY_A');
}
if (!defined('OBJECT')) {
    define('OBJECT', 'OBJECT');
}
if (!defined('LP_VERSION')) {
    define('LP_VERSION', '4.5.1');
}
if (!defined('LEARNPRESS_VERSION')) {
    define('LEARNPRESS_VERSION', '4.5.1');
}
if (!defined('LP_ORDER_PENDING')) {
    define('LP_ORDER_PENDING', 'pending');
}
if (!defined('LP_ORDER_PROCESSING')) {
    define('LP_ORDER_PROCESSING', 'processing');
}
if (!defined('LP_ORDER_COMPLETED')) {
    define('LP_ORDER_COMPLETED', 'completed');
}
if (!defined('LP_ORDER_CANCELLED')) {
    define('LP_ORDER_CANCELLED', 'cancelled');
}
if (!defined('LP_ORDER_FAILED')) {
    define('LP_ORDER_FAILED', 'failed');
}
if (!defined('LP_ORDER_REFUNDED')) {
    define('LP_ORDER_REFUNDED', 'refunded');
}

$GLOBALS['paymos_lp_options'] = [];
$GLOBALS['paymos_lp_hooks'] = [];
$GLOBALS['paymos_lp_cron'] = [];
$GLOBALS['paymos_lp_rest_routes'] = [];
$GLOBALS['paymos_lp_submenu_pages'] = [];
$GLOBALS['paymos_lp_enqueued_scripts'] = [];
$GLOBALS['paymos_lp_localized_scripts'] = [];
$GLOBALS['paymos_lp_enqueued_styles'] = [];
$GLOBALS['paymos_lp_settings_errors'] = [];
$GLOBALS['paymos_lp_orders'] = [];
$GLOBALS['paymos_lp_post_meta'] = [];
$GLOBALS['paymos_lp_blog_id'] = 1;
$GLOBALS['paymos_lp_currency'] = 'USD';
$GLOBALS['paymos_lp_capabilities'] = ['manage_options' => true];
$GLOBALS['paymos_lp_cart_emptied'] = false;
$GLOBALS['paymos_lp_activation_hooks'] = [];
$GLOBALS['paymos_lp_deactivation_hooks'] = [];
$GLOBALS['paymos_lp_is_admin'] = true;

/**
 * Deterministic in-memory $wpdb double supporting WordPressOrderLock (GET_LOCK/IS_USED_LOCK/RELEASE_LOCK),
 * SHOW TABLES LIKE, and full CRUD/SELECT/ORDER/LIMIT/UNIQUE semantics across the 3 LearnPress tables.
 */
final class PaymosLpTestWpdb
{
    /** @var string */
    public $prefix = 'wp_';

    /** @var string */
    public $options = 'wp_options';

    /** @var int */
    public $insert_id = 0;

    /** @var string */
    public $last_error = '';

    /** @var string */
    public $connectionId = '41';

    /** @var bool */
    public $failLocks = false;

    /** @var array<string, bool> */
    public $tables = [];

    /** @var array<string, array<int, array<string, mixed>>> */
    public $rows = [];

    /** @var array<string, int> */
    public $autoIncrement = [];

    /** @var array<string, string> */
    public $locks = [];

    /** @var array<int, string> */
    public $queries = [];

    /** @var array<string, array{template: string, args: array<int, mixed>}> */
    private $preparedMeta = [];

    /** @var array<string, bool> */
    private const INT_COLUMNS = [
        'id' => true,
        'blog_id' => true,
        'order_id' => true,
        'generation' => true,
        'manual_review' => true,
        'paid_late_noted' => true,
        'projected' => true,
    ];

    public function get_charset_collate(): string
    {
        return 'DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci';
    }

    public function esc_like($text): string
    {
        return addcslashes((string) $text, '_%\\');
    }

    public function registerTable(string $table): void
    {
        $this->tables[$table] = true;
        if (!isset($this->rows[$table])) {
            $this->rows[$table] = [];
        }
        if (!isset($this->autoIncrement[$table])) {
            $this->autoIncrement[$table] = 1;
        }
    }

    /**
     * @param string $query
     * @param mixed ...$args
     */
    public function prepare($query, ...$args): string
    {
        if (count($args) === 1 && is_array($args[0])) {
            $args = array_values($args[0]);
        }

        $argIndex = 0;
        $formatted = (string) preg_replace_callback('/%(?:%|d|f|s)/', static function (array $match) use ($args, &$argIndex): string {
            $token = $match[0];
            if ($token === '%%') {
                return '%';
            }
            if (!array_key_exists($argIndex, $args)) {
                throw new \InvalidArgumentException('Not enough arguments supplied to $wpdb->prepare().');
            }
            $value = $args[$argIndex];
            $argIndex++;

            if ($token === '%d') {
                return (string) (int) $value;
            }
            if ($token === '%f') {
                return (string) (float) $value;
            }

            $escaped = str_replace(['\\', "'"], ['\\\\', "\\'"], (string) $value);
            return "'" . $escaped . "'";
        }, (string) $query);

        $this->preparedMeta[$formatted] = [
            'template' => (string) $query,
            'args' => $args,
        ];

        return $formatted;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<int, string>|string|null $format
     * @return int|false
     */
    public function insert(string $table, array $data, $format = null)
    {
        $this->last_error = '';
        $this->ensureTableInitialized($table);

        $id = isset($data['id']) && (int) $data['id'] > 0
            ? (int) $data['id']
            : $this->autoIncrement[$table];

        $row = $data;
        $row['id'] = $id;
        $row = $this->normalizeRowTypes($row);

        if (!$this->checkUniqueConstraints($table, $row, null)) {
            $this->last_error = 'Duplicate entry for unique key in ' . $table;
            return false;
        }

        $this->rows[$table][$id] = $row;
        $this->insert_id = $id;
        if ($id >= $this->autoIncrement[$table]) {
            $this->autoIncrement[$table] = $id + 1;
        }

        return 1;
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $where
     * @param array<int, string>|string|null $format
     * @param array<int, string>|string|null $whereFormat
     * @return int|false
     */
    public function update(string $table, array $data, array $where, $format = null, $whereFormat = null)
    {
        $this->last_error = '';
        $this->ensureTableInitialized($table);

        $matchedIds = [];
        foreach ($this->rows[$table] as $id => $row) {
            if ($this->rowMatchesWhereArray($row, $where)) {
                $matchedIds[] = $id;
            }
        }

        foreach ($matchedIds as $id) {
            $candidate = $this->normalizeRowTypes(array_merge($this->rows[$table][$id], $data));
            if (!$this->checkUniqueConstraints($table, $candidate, $id)) {
                $this->last_error = 'Duplicate entry on update in ' . $table;
                return false;
            }
        }

        foreach ($matchedIds as $id) {
            $this->rows[$table][$id] = $this->normalizeRowTypes(array_merge($this->rows[$table][$id], $data));
        }

        return count($matchedIds);
    }

    /**
     * @param array<string, mixed> $where
     * @param array<int, string>|string|null $whereFormat
     * @return int
     */
    public function delete(string $table, array $where, $whereFormat = null): int
    {
        $this->last_error = '';
        $this->ensureTableInitialized($table);

        $deleted = 0;
        foreach ($this->rows[$table] as $id => $row) {
            if ($this->rowMatchesWhereArray($row, $where)) {
                unset($this->rows[$table][$id]);
                $deleted++;
            }
        }

        return $deleted;
    }

    /**
     * @param string|null $query
     * @return mixed
     */
    public function get_var($query = null, int $x = 0, int $y = 0)
    {
        if (!is_string($query) || trim($query) === '') {
            return null;
        }

        $this->queries[] = $query;
        $trimmed = trim($query);

        // WordPressOrderLock: GET_LOCK
        if (stripos($trimmed, 'GET_LOCK(') !== false) {
            $lockName = $this->extractPreparedArgOrQuote($trimmed, 0);
            if ($this->failLocks || $lockName === null) {
                return null;
            }
            if (isset($this->locks[$lockName])) {
                return '0';
            }
            $this->locks[$lockName] = $this->connectionId;
            return $this->connectionId;
        }

        // WordPressOrderLock: RELEASE_LOCK + IS_USED_LOCK
        if (stripos($trimmed, 'RELEASE_LOCK(') !== false && stripos($trimmed, 'IS_USED_LOCK(') !== false) {
            $args = $this->extractPreparedArgsOrQuotes($trimmed);
            $owner = isset($args[0]) ? (string) $args[0] : '';
            $lockName = isset($args[1]) ? (string) $args[1] : '';
            $expectedOwner = isset($args[2]) ? (string) $args[2] : '';

            $owned = $owner === $this->connectionId
                && isset($this->locks[$lockName])
                && $this->locks[$lockName] === $expectedOwner;
            if ($owned) {
                unset($this->locks[$lockName]);
                return '1';
            }
            return '0';
        }

        // WordPressOrderLock: IS_USED_LOCK assertion
        if (stripos($trimmed, 'IS_USED_LOCK(') !== false) {
            $args = $this->extractPreparedArgsOrQuotes($trimmed);
            $owner = isset($args[0]) ? (string) $args[0] : '';
            $lockName = isset($args[1]) ? (string) $args[1] : '';
            $expectedOwner = isset($args[2]) ? (string) $args[2] : '';

            $owned = $owner === $this->connectionId
                && isset($this->locks[$lockName])
                && $this->locks[$lockName] === $expectedOwner;
            return $owned ? '1' : '0';
        }

        // SHOW TABLES LIKE ...
        if (preg_match('/\ASHOW\s+TABLES\s+LIKE\s+/i', $trimmed) === 1) {
            $pattern = $this->extractPreparedArgOrQuote($trimmed, 0);
            if ($pattern === null) {
                return null;
            }
            $tableName = str_replace(['\\_', '\\%', '\\\\'], ['_', '%', '\\'], $pattern);
            return isset($this->tables[$tableName]) ? $tableName : null;
        }

        $rows = $this->executeSelect($trimmed);
        if (!isset($rows[$y])) {
            return null;
        }
        $values = array_values($rows[$y]);
        if (!array_key_exists($x, $values)) {
            return null;
        }

        return is_int($values[$x]) ? (string) $values[$x] : $values[$x];
    }

    /**
     * @param string|null $query
     * @return array<string, mixed>|object|null
     */
    public function get_row($query = null, string $output = OBJECT, int $y = 0)
    {
        if (!is_string($query) || trim($query) === '') {
            return null;
        }

        $this->queries[] = $query;
        $rows = $this->executeSelect(trim($query));
        if (!isset($rows[$y])) {
            return null;
        }

        return $output === ARRAY_A ? $rows[$y] : (object) $rows[$y];
    }

    /**
     * @param string|null $query
     * @return array<int, array<string, mixed>|object>
     */
    public function get_results($query = null, string $output = OBJECT): array
    {
        if (!is_string($query) || trim($query) === '') {
            return [];
        }

        $this->queries[] = $query;
        $rows = $this->executeSelect(trim($query));
        if ($output === ARRAY_A) {
            return $rows;
        }

        return array_map(static function (array $row): object {
            return (object) $row;
        }, $rows);
    }

    /**
     * @param string $query
     * @return int|bool
     */
    public function query($query)
    {
        $trimmed = trim((string) $query);
        $this->queries[] = $trimmed;

        if (preg_match('/\ACREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $trimmed, $m) === 1) {
            $this->registerTable($m[1]);
            return 0;
        }

        if (preg_match('/\ADROP\s+TABLE\s+(?:IF\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $trimmed, $m) === 1) {
            unset($this->tables[$m[1]], $this->rows[$m[1]], $this->autoIncrement[$m[1]]);
            return 0;
        }

        if (preg_match('/\ADELETE\s+FROM\s+`?([A-Za-z0-9_]+)`?(?:\s+WHERE\s+(.+))?\s*;?\z/is', $trimmed, $m) === 1) {
            $table = $m[1];
            $whereSql = isset($m[2]) ? trim($m[2]) : '';
            $this->ensureTableInitialized($table);
            $deleted = 0;
            foreach ($this->rows[$table] as $id => $row) {
                if ($whereSql === '' || $this->rowMatchesWhereSql($row, $whereSql)) {
                    unset($this->rows[$table][$id]);
                    $deleted++;
                }
            }
            return $deleted;
        }

        throw new \RuntimeException('Unhandled SQL in PaymosLpTestWpdb::query(): ' . $trimmed);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function executeSelect(string $sql): array
    {
        $pattern = '/\ASELECT\s+(.+?)\s+FROM\s+`?([A-Za-z0-9_]+)`?(?:\s+WHERE\s+(.+?))?(?:\s+ORDER\s+BY\s+(.+?))?(?:\s+LIMIT\s+([0-9]+))?\s*;?\z/is';
        if (preg_match($pattern, $sql, $m) !== 1) {
            throw new \RuntimeException('Unhandled SELECT SQL in PaymosLpTestWpdb: ' . $sql);
        }

        $selectClause = trim($m[1]);
        $table = $m[2];
        $whereSql = isset($m[3]) ? trim($m[3]) : '';
        $orderSql = isset($m[4]) ? trim($m[4]) : '';
        $limit = isset($m[5]) && $m[5] !== '' ? (int) $m[5] : null;

        $this->ensureTableInitialized($table);
        $matched = [];
        foreach ($this->rows[$table] as $row) {
            if ($whereSql === '' || $this->rowMatchesWhereSql($row, $whereSql)) {
                $matched[] = $row;
            }
        }

        if (preg_match('/\ACOUNT\s*\(\s*\*\s*\)\z/i', $selectClause) === 1) {
            return [['COUNT(*)' => count($matched)]];
        }

        if ($orderSql !== '') {
            $orderSpecs = [];
            foreach (explode(',', $orderSql) as $part) {
                $part = trim($part);
                if (preg_match('/\A`?([A-Za-z0-9_]+)`?(?:\s+(ASC|DESC))?\z/i', $part, $om) === 1) {
                    $orderSpecs[] = [
                        'col' => $om[1],
                        'dir' => isset($om[2]) && strtoupper($om[2]) === 'DESC' ? -1 : 1,
                    ];
                }
            }

            if ($orderSpecs !== []) {
                usort($matched, static function (array $a, array $b) use ($orderSpecs): int {
                    foreach ($orderSpecs as $spec) {
                        $col = $spec['col'];
                        $dir = $spec['dir'];
                        $va = array_key_exists($col, $a) ? $a[$col] : '';
                        $vb = array_key_exists($col, $b) ? $b[$col] : '';
                        if (isset(self::INT_COLUMNS[$col])) {
                            $cmp = ((int) $va) <=> ((int) $vb);
                        } else {
                            $cmp = strcmp((string) $va, (string) $vb);
                        }
                        if ($cmp !== 0) {
                            return $cmp * $dir;
                        }
                    }
                    return 0;
                });
            }
        }

        if ($limit !== null) {
            $matched = array_slice($matched, 0, $limit);
        }

        if ($selectClause === '*') {
            return array_values($matched);
        }

        $columns = array_map(static function (string $col): string {
            return trim($col, " \t\n\r\0\x0B`");
        }, explode(',', $selectClause));

        $projected = [];
        foreach ($matched as $row) {
            $item = [];
            foreach ($columns as $col) {
                $item[$col] = array_key_exists($col, $row) ? $row[$col] : null;
            }
            $projected[] = $item;
        }

        return $projected;
    }

    /**
     * @param array<string, mixed> $row
     */
    private function rowMatchesWhereSql(array $row, string $whereSql): bool
    {
        foreach ($this->splitTopLevelAnd($whereSql) as $predicate) {
            $predicate = trim($predicate);
            if ($predicate === '') {
                continue;
            }

            if (preg_match('/\A`?([A-Za-z0-9_]+)`?\s+IN\s*\((.+)\)\z/is', $predicate, $m) === 1) {
                $col = $m[1];
                $literals = $this->parseSqlLiteralList($m[2]);
                if (!array_key_exists($col, $row)) {
                    return false;
                }
                $found = false;
                foreach ($literals as $lit) {
                    if ($this->valuesEqual($col, $row[$col], $lit)) {
                        $found = true;
                        break;
                    }
                }
                if (!$found) {
                    return false;
                }
                continue;
            }

            if (preg_match('/\A`?([A-Za-z0-9_]+)`?\s*(>=|<=|!=|<>|=|>|<)\s*(.+)\z/s', $predicate, $m) === 1) {
                $col = $m[1];
                $op = $m[2];
                $expected = $this->parseSqlLiteral(trim($m[3]));
                $actual = array_key_exists($col, $row) ? $row[$col] : null;
                if ($op === '=' || $op === '!=' || $op === '<>') {
                    $eq = $this->valuesEqual($col, $actual, $expected);
                    if ($op === '=' && !$eq) {
                        return false;
                    }
                    if (($op === '!=' || $op === '<>') && $eq) {
                        return false;
                    }
                    continue;
                }
                $cmp = isset(self::INT_COLUMNS[$col])
                    ? (((int) $actual) <=> ((int) $expected))
                    : strcmp((string) $actual, (string) $expected);
                if ($op === '>=' && $cmp < 0) {
                    return false;
                }
                if ($op === '<=' && $cmp > 0) {
                    return false;
                }
                if ($op === '>' && $cmp <= 0) {
                    return false;
                }
                if ($op === '<' && $cmp >= 0) {
                    return false;
                }
                continue;
            }

            throw new \RuntimeException('Unhandled WHERE predicate in PaymosLpTestWpdb: ' . $predicate);
        }

        return true;
    }

    /**
     * @return array<int, string>
     */
    private function splitTopLevelAnd(string $where): array
    {
        $parts = [];
        $len = strlen($where);
        $inQuote = false;
        $depth = 0;
        $buffer = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $where[$i];
            if ($inQuote) {
                $buffer .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $buffer .= $where[$i];
                } elseif ($ch === "'") {
                    $inQuote = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inQuote = true;
                $buffer .= $ch;
                continue;
            }
            if ($ch === '(') {
                $depth++;
                $buffer .= $ch;
                continue;
            }
            if ($ch === ')') {
                $depth = max(0, $depth - 1);
                $buffer .= $ch;
                continue;
            }

            if ($depth === 0 && preg_match('/\A\s+AND\s+/i', substr($where, $i), $am) === 1) {
                $parts[] = $buffer;
                $buffer = '';
                $i += strlen($am[0]) - 1;
                continue;
            }

            $buffer .= $ch;
        }

        if (trim($buffer) !== '') {
            $parts[] = $buffer;
        }

        return $parts;
    }

    /**
     * @return array<int, mixed>
     */
    private function parseSqlLiteralList(string $list): array
    {
        $items = [];
        $len = strlen($list);
        $inQuote = false;
        $buffer = '';

        for ($i = 0; $i < $len; $i++) {
            $ch = $list[$i];
            if ($inQuote) {
                $buffer .= $ch;
                if ($ch === '\\' && $i + 1 < $len) {
                    $i++;
                    $buffer .= $list[$i];
                } elseif ($ch === "'") {
                    $inQuote = false;
                }
                continue;
            }

            if ($ch === "'") {
                $inQuote = true;
                $buffer .= $ch;
                continue;
            }

            if ($ch === ',') {
                $items[] = $this->parseSqlLiteral(trim($buffer));
                $buffer = '';
                continue;
            }

            $buffer .= $ch;
        }

        if (trim($buffer) !== '') {
            $items[] = $this->parseSqlLiteral(trim($buffer));
        }

        return $items;
    }

    /**
     * @return mixed
     */
    private function parseSqlLiteral(string $token)
    {
        if (strlen($token) >= 2 && $token[0] === "'" && $token[strlen($token) - 1] === "'") {
            $inner = substr($token, 1, -1);
            return str_replace(["\\'", '\\\\'], ["'", '\\'], $inner);
        }

        if (preg_match('/\A-?[0-9]+\z/', $token) === 1) {
            return (int) $token;
        }

        if (strtoupper($token) === 'NULL') {
            return null;
        }

        return $token;
    }

    /**
     * @param mixed $actual
     * @param mixed $expected
     */
    private function valuesEqual(string $col, $actual, $expected): bool
    {
        if (isset(self::INT_COLUMNS[$col])) {
            return (int) $actual === (int) $expected;
        }

        return (string) $actual === (string) $expected;
    }

    /**
     * @param array<string, mixed> $row
     * @param array<string, mixed> $where
     */
    private function rowMatchesWhereArray(array $row, array $where): bool
    {
        foreach ($where as $col => $val) {
            if (!array_key_exists($col, $row)) {
                return false;
            }
            if (!$this->valuesEqual((string) $col, $row[$col], $val)) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function normalizeRowTypes(array $row): array
    {
        foreach (self::INT_COLUMNS as $col => $_true) {
            if (array_key_exists($col, $row)) {
                $row[$col] = (int) $row[$col];
            }
        }

        return $row;
    }

    /**
     * @param array<string, mixed> $candidate
     */
    private function checkUniqueConstraints(string $table, array $candidate, ?int $ignoreId): bool
    {
        $suffix = strncmp($table, $this->prefix, strlen($this->prefix)) === 0
            ? substr($table, strlen($this->prefix))
            : $table;

        $uniqueSets = [];
        if ($suffix === 'paymos_lp_attempts') {
            $uniqueSets = [
                ['blog_id', 'order_id', 'generation'],
                ['blog_id', 'invoice_id'],
                ['blog_id', 'external_order_id'],
            ];
        } elseif ($suffix === 'paymos_lp_events') {
            $uniqueSets = [
                ['blog_id', 'event_id'],
            ];
        } elseif ($suffix === 'paymos_lp_refunds') {
            $uniqueSets = [
                ['blog_id', 'external_order_id'],
            ];
        }

        foreach ($uniqueSets as $columns) {
            foreach ($this->rows[$table] as $existingId => $existingRow) {
                if ($ignoreId !== null && $existingId === $ignoreId) {
                    continue;
                }
                $allEqual = true;
                foreach ($columns as $col) {
                    $a = array_key_exists($col, $candidate) ? $candidate[$col] : null;
                    $b = array_key_exists($col, $existingRow) ? $existingRow[$col] : null;
                    if (!$this->valuesEqual($col, $a, $b)) {
                        $allEqual = false;
                        break;
                    }
                }
                if ($allEqual) {
                    return false;
                }
            }
        }

        return true;
    }

    private function ensureTableInitialized(string $table): void
    {
        if (!isset($this->rows[$table])) {
            $this->rows[$table] = [];
        }
        if (!isset($this->autoIncrement[$table])) {
            $this->autoIncrement[$table] = 1;
        }
    }

    private function extractPreparedArgOrQuote(string $sql, int $index): ?string
    {
        $args = $this->extractPreparedArgsOrQuotes($sql);
        return array_key_exists($index, $args) ? (string) $args[$index] : null;
    }

    /**
     * @return array<int, mixed>
     */
    private function extractPreparedArgsOrQuotes(string $sql): array
    {
        if (isset($this->preparedMeta[$sql])) {
            return $this->preparedMeta[$sql]['args'];
        }

        $matches = [];
        if (preg_match_all("/'((?:\\\\.|[^'\\\\])*)'/", $sql, $matches) > 0) {
            return array_map(static function (string $s): string {
                return str_replace(["\\'", '\\\\'], ["'", '\\'], $s);
            }, $matches[1]);
        }

        return [];
    }
}

class WP_Error
{
    /** @var array<string, array<int, string>> */
    public $errors = [];

    /** @var array<string, mixed> */
    public $error_data = [];

    /**
     * @param string|int $code
     * @param mixed $data
     */
    public function __construct($code = '', string $message = '', $data = '')
    {
        if ($code !== '') {
            $this->add($code, $message, $data);
        }
    }

    /**
     * @param string|int $code
     * @param mixed $data
     */
    public function add($code, string $message, $data = ''): void
    {
        $key = (string) $code;
        $this->errors[$key][] = $message;
        if ($data !== '') {
            $this->error_data[$key] = $data;
        }
    }

    public function get_error_code(): string
    {
        $codes = array_keys($this->errors);
        return $codes !== [] ? (string) $codes[0] : '';
    }

    public function get_error_message(string $code = ''): string
    {
        if ($code === '') {
            $code = $this->get_error_code();
        }
        return isset($this->errors[$code][0]) ? $this->errors[$code][0] : '';
    }

    /**
     * @return mixed
     */
    public function get_error_data(string $code = '')
    {
        if ($code === '') {
            $code = $this->get_error_code();
        }
        return array_key_exists($code, $this->error_data) ? $this->error_data[$code] : null;
    }

    public function has_errors(): bool
    {
        return $this->errors !== [];
    }
}

class WP_REST_Server
{
    public const READABLE = 'GET';
    public const CREATABLE = 'POST';
    public const EDITABLE = 'POST, PUT, PATCH';
    public const DELETABLE = 'DELETE';
    public const ALLMETHODS = 'GET, POST, PUT, PATCH, DELETE';
}

class WP_REST_Request
{
    /** @var string */
    private $method;

    /** @var string */
    private $route;

    /** @var string */
    private $body = '';

    /** @var array<string, string> */
    private $headers = [];

    /** @var array<string, mixed> */
    private $params = [];

    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(string $method = 'POST', string $route = '', array $attributes = [])
    {
        $this->method = strtoupper($method);
        $this->route = $route;
        if (isset($attributes['body']) && is_string($attributes['body'])) {
            $this->body = $attributes['body'];
        }
        if (isset($attributes['headers']) && is_array($attributes['headers'])) {
            $this->set_headers($attributes['headers']);
        }
        if (isset($attributes['params']) && is_array($attributes['params'])) {
            $this->params = $attributes['params'];
        }
    }

    public function get_method(): string
    {
        return $this->method;
    }

    public function get_route(): string
    {
        return $this->route;
    }

    public function set_body(string $body): void
    {
        $this->body = $body;
    }

    public function get_body(): string
    {
        return $this->body;
    }

    public function set_header(string $key, string $value): void
    {
        $this->headers[self::canonicalizeHeader($key)] = $value;
    }

    /**
     * @param array<string, string> $headers
     */
    public function set_headers(array $headers): void
    {
        foreach ($headers as $key => $value) {
            $this->set_header((string) $key, (string) $value);
        }
    }

    public function get_header(string $name): ?string
    {
        $canonical = self::canonicalizeHeader($name);
        return array_key_exists($canonical, $this->headers) ? $this->headers[$canonical] : null;
    }

    /**
     * @return array<string, array<int, string>>
     */
    public function get_headers(): array
    {
        $result = [];
        foreach ($this->headers as $k => $v) {
            $result[$k] = [$v];
        }
        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    public function get_json_params(): array
    {
        if ($this->body === '') {
            return [];
        }
        $decoded = json_decode($this->body, true);
        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param mixed $value
     */
    public function set_param(string $key, $value): void
    {
        $this->params[$key] = $value;
    }

    /**
     * @return mixed
     */
    public function get_param(string $key)
    {
        if (array_key_exists($key, $this->params)) {
            return $this->params[$key];
        }
        $json = $this->get_json_params();
        if (array_key_exists($key, $json)) {
            return $json[$key];
        }
        return null;
    }

    /**
     * @return array<string, mixed>
     */
    public function get_params(): array
    {
        return array_merge($this->get_json_params(), $this->params);
    }

    private static function canonicalizeHeader(string $name): string
    {
        return strtolower(str_replace('-', '_', trim($name)));
    }
}

class WP_REST_Response
{
    /** @var mixed */
    public $data;

    /** @var int */
    public $status;

    /** @var array<string, string> */
    public $headers;

    /**
     * @param mixed $data
     * @param array<string, string> $headers
     */
    public function __construct($data = null, int $status = 200, array $headers = [])
    {
        $this->data = $data;
        $this->status = $status;
        $this->headers = $headers;
    }

    /**
     * @return mixed
     */
    public function get_data()
    {
        return $this->data;
    }

    /**
     * @param mixed $data
     */
    public function set_data($data): void
    {
        $this->data = $data;
    }

    public function get_status(): int
    {
        return $this->status;
    }

    public function set_status(int $status): void
    {
        $this->status = $status;
    }

    /**
     * @return array<string, string>
     */
    public function get_headers(): array
    {
        return $this->headers;
    }

    public function header(string $key, string $value, bool $replace = true): void
    {
        if ($replace || !isset($this->headers[$key])) {
            $this->headers[$key] = $value;
        }
    }
}

// ---------------------------------------------------------------------------
// WordPress Core Function Stubs
// ---------------------------------------------------------------------------

function add_filter(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    $GLOBALS['paymos_lp_hooks'][$tag][$priority][] = [$callback, $acceptedArgs];
    return true;
}

function add_action(string $tag, callable $callback, int $priority = 10, int $acceptedArgs = 1): bool
{
    return add_filter($tag, $callback, $priority, $acceptedArgs);
}

/**
 * @param mixed $value
 * @param mixed ...$args
 * @return mixed
 */
function apply_filters(string $tag, $value, ...$args)
{
    if (empty($GLOBALS['paymos_lp_hooks'][$tag])) {
        return $value;
    }
    $callbacks = $GLOBALS['paymos_lp_hooks'][$tag];
    ksort($callbacks);
    foreach ($callbacks as $atPriority) {
        foreach ($atPriority as $entry) {
            [$callback, $acceptedArgs] = $entry;
            $pass = array_slice(array_merge([$value], $args), 0, max(1, (int) $acceptedArgs));
            $value = call_user_func_array($callback, $pass);
        }
    }

    return $value;
}

/**
 * @param mixed ...$args
 */
function do_action(string $tag, ...$args): void
{
    if (empty($GLOBALS['paymos_lp_hooks'][$tag])) {
        return;
    }
    $callbacks = $GLOBALS['paymos_lp_hooks'][$tag];
    ksort($callbacks);
    foreach ($callbacks as $atPriority) {
        foreach ($atPriority as $entry) {
            [$callback, $acceptedArgs] = $entry;
            $pass = array_slice($args, 0, max(0, (int) $acceptedArgs));
            call_user_func_array($callback, $pass);
        }
    }
}

function has_filter(string $tag): bool
{
    return !empty($GLOBALS['paymos_lp_hooks'][$tag]);
}

function has_action(string $tag): bool
{
    return has_filter($tag);
}

/**
 * @param mixed $default
 * @return mixed
 */
function get_option(string $option, $default = false)
{
    if (array_key_exists($option, $GLOBALS['paymos_lp_options'])) {
        return $GLOBALS['paymos_lp_options'][$option];
    }

    return $default;
}

/**
 * @param mixed $value
 * @param string|bool|null $autoload
 */
function update_option(string $option, $value, $autoload = null): bool
{
    $oldValue = array_key_exists($option, $GLOBALS['paymos_lp_options'])
        ? $GLOBALS['paymos_lp_options'][$option]
        : false;

    $filtered = apply_filters('pre_update_option_' . $option, $value, $oldValue, $option);
    $filtered = apply_filters('pre_update_option', $filtered, $option, $oldValue);

    $GLOBALS['paymos_lp_options'][$option] = $filtered;
    return true;
}

/**
 * @param mixed $value
 */
function add_option(string $option, $value = '', string $deprecated = '', $autoload = 'yes'): bool
{
    if (array_key_exists($option, $GLOBALS['paymos_lp_options'])) {
        return false;
    }
    $GLOBALS['paymos_lp_options'][$option] = $value;
    return true;
}

function delete_option(string $option): bool
{
    unset($GLOBALS['paymos_lp_options'][$option]);
    return true;
}

function wp_salt(string $scheme = 'auth'): string
{
    return 'paymos-learnpress-test-salt-' . $scheme . '-0123456789abcdef0123456789abcdef';
}

function get_current_blog_id(): int
{
    return (int) ($GLOBALS['paymos_lp_blog_id'] ?? 1);
}

function is_multisite(): bool
{
    return false;
}

function is_admin(): bool
{
    return (bool) ($GLOBALS['paymos_lp_is_admin'] ?? true);
}

function home_url(string $path = '', ?string $scheme = null): string
{
    $base = 'https://courses.example.test';
    if ($path === '') {
        return $base;
    }
    return $base . '/' . ltrim($path, '/');
}

function site_url(string $path = '', ?string $scheme = null): string
{
    return home_url($path, $scheme);
}

function admin_url(string $path = '', string $scheme = 'admin'): string
{
    return 'https://courses.example.test/wp-admin/' . ltrim($path, '/');
}

function rest_url(string $path = ''): string
{
    return 'https://courses.example.test/index.php?rest_route=/' . ltrim($path, '/');
}

function plugins_url(string $path = '', string $plugin = ''): string
{
    return 'https://courses.example.test/wp-content/plugins/paymos-stablecoin-payments-for-learnpress/' . ltrim($path, '/');
}

function plugin_dir_url(string $file): string
{
    return 'https://courses.example.test/wp-content/plugins/paymos-stablecoin-payments-for-learnpress/';
}

function plugin_dir_path(string $file): string
{
    return rtrim(str_replace('\\', '/', dirname($file)), '/') . '/';
}

function plugin_basename(string $file): string
{
    return basename(dirname($file)) . '/' . basename($file);
}

/**
 * @return int|string
 */
function current_time(string $type, $gmt = 0)
{
    if ($type === 'mysql') {
        return gmdate('Y-m-d H:i:s');
    }
    if ($type === 'timestamp' || $type === 'U') {
        return time();
    }
    return gmdate($type);
}

/**
 * @param mixed ...$args
 */
function current_user_can(string $capability, ...$args): bool
{
    return !empty($GLOBALS['paymos_lp_capabilities'][$capability]);
}

function wp_create_nonce($action = -1): string
{
    return hash_hmac('sha256', 'nonce|' . (string) $action, wp_salt('nonce'));
}

/**
 * @param mixed $nonce
 * @return int|false
 */
function wp_verify_nonce($nonce, $action = -1)
{
    if (!is_string($nonce) || trim($nonce) === '') {
        return false;
    }

    return hash_equals(wp_create_nonce($action), $nonce) ? 1 : false;
}

function wp_kses_post($data): string
{
    return (string) $data;
}

/**
 * @param array<string, mixed> $allowedHtml
 */
function wp_kses($data, array $allowedHtml = []): string
{
    return (string) $data;
}

function sanitize_text_field($str): string
{
    $clean = strip_tags((string) $str);
    $clean = (string) preg_replace('/[\r\n\t ]+/', ' ', $clean);
    return trim($clean);
}

function sanitize_textarea_field($str): string
{
    $clean = strip_tags((string) $str);
    return trim($clean);
}

function sanitize_key($key): string
{
    $key = strtolower((string) $key);
    return (string) preg_replace('/[^a-z0-9_\-]/', '', $key);
}

function esc_html($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function esc_attr($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function esc_textarea($text): string
{
    return htmlspecialchars((string) $text, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function esc_url($url): string
{
    return trim((string) $url);
}

function esc_url_raw($url): string
{
    return trim((string) $url);
}

function esc_js($text): string
{
    return addslashes((string) $text);
}

function __($text, string $domain = 'default'): string
{
    return (string) $text;
}

function esc_html__($text, string $domain = 'default'): string
{
    return esc_html(__($text, $domain));
}

function esc_attr__($text, string $domain = 'default'): string
{
    return esc_attr(__($text, $domain));
}

function esc_html_e($text, string $domain = 'default'): void
{
    echo esc_html__($text, $domain);
}

function esc_attr_e($text, string $domain = 'default'): void
{
    echo esc_attr__($text, $domain);
}

function _e($text, string $domain = 'default'): void
{
    echo __($text, $domain);
}

function add_settings_error(string $setting, string $code, string $message, string $type = 'error'): void
{
    $GLOBALS['paymos_lp_settings_errors'][] = [
        'setting' => $setting,
        'code' => $code,
        'message' => $message,
        'type' => $type,
    ];
}

/**
 * @return array<int, array<string, string>>
 */
function get_settings_errors(string $setting = ''): array
{
    if ($setting === '') {
        return $GLOBALS['paymos_lp_settings_errors'];
    }
    return array_values(array_filter($GLOBALS['paymos_lp_settings_errors'], static function (array $e) use ($setting): bool {
        return $e['setting'] === $setting;
    }));
}

/**
 * @param array<int, mixed> $args
 * @return int|false
 */
function wp_next_scheduled(string $hook, array $args = [])
{
    return isset($GLOBALS['paymos_lp_cron'][$hook]) ? (int) $GLOBALS['paymos_lp_cron'][$hook]['timestamp'] : false;
}

/**
 * @param array<int, mixed> $args
 */
function wp_schedule_event(int $timestamp, string $recurrence, string $hook, array $args = [], bool $wpError = false): bool
{
    $GLOBALS['paymos_lp_cron'][$hook] = [
        'timestamp' => $timestamp,
        'recurrence' => $recurrence,
        'args' => $args,
    ];
    return true;
}

/**
 * @param array<int, mixed> $args
 */
function wp_clear_scheduled_hook(string $hook, array $args = [], bool $wpError = false): int
{
    if (isset($GLOBALS['paymos_lp_cron'][$hook])) {
        unset($GLOBALS['paymos_lp_cron'][$hook]);
        return 1;
    }
    return 0;
}

function register_activation_hook(string $file, callable $callback): void
{
    $GLOBALS['paymos_lp_activation_hooks'][$file] = $callback;
}

function register_deactivation_hook(string $file, callable $callback): void
{
    $GLOBALS['paymos_lp_deactivation_hooks'][$file] = $callback;
}

/**
 * @param array<string, mixed> $args
 */
function register_rest_route(string $namespace, string $route, array $args = [], bool $override = false): bool
{
    $key = '/' . trim($namespace, '/') . '/' . ltrim($route, '/');
    $GLOBALS['paymos_lp_rest_routes'][$key] = $args;
    return true;
}

/**
 * @param callable|string $callback
 * @param int|float|null $position
 */
function add_submenu_page(
    string $parentSlug,
    string $pageTitle,
    string $menuTitle,
    string $capability,
    string $menuSlug,
    $callback = '',
    $position = null
): string {
    $GLOBALS['paymos_lp_submenu_pages'][$menuSlug] = [
        'parent_slug' => $parentSlug,
        'page_title' => $pageTitle,
        'menu_title' => $menuTitle,
        'capability' => $capability,
        'menu_slug' => $menuSlug,
        'callback' => $callback,
        'position' => $position,
    ];

    return 'learnpress_page_' . $menuSlug;
}

/**
 * @param array<int, string> $deps
 * @param string|bool|null $ver
 * @param bool|array<string, mixed> $args
 */
function wp_enqueue_script(string $handle, string $src = '', array $deps = [], $ver = false, $args = false): void
{
    $GLOBALS['paymos_lp_enqueued_scripts'][$handle] = [
        'src' => $src,
        'deps' => $deps,
        'ver' => $ver,
        'args' => $args,
    ];
}

/**
 * @param array<string, mixed> $l10n
 */
function wp_localize_script(string $handle, string $objectName, array $l10n): bool
{
    $GLOBALS['paymos_lp_localized_scripts'][$handle] = [
        'object_name' => $objectName,
        'data' => $l10n,
    ];
    return true;
}

/**
 * @param array<int, string> $deps
 * @param string|bool|null $ver
 */
function wp_enqueue_style(string $handle, string $src = '', array $deps = [], $ver = false, string $media = 'all'): void
{
    $GLOBALS['paymos_lp_enqueued_styles'][$handle] = [
        'src' => $src,
        'deps' => $deps,
        'ver' => $ver,
        'media' => $media,
    ];
}

/**
 * @param string|array<int, string> $queries
 * @return array<int, string>
 */
function dbDelta($queries = '', bool $execute = true): array
{
    global $wpdb;
    $list = is_array($queries) ? $queries : [$queries];
    $results = [];
    foreach ($list as $sql) {
        if (!is_string($sql)) {
            continue;
        }
        if (preg_match('/CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?([A-Za-z0-9_]+)`?/i', $sql, $m) === 1) {
            if ($execute && $wpdb instanceof PaymosLpTestWpdb) {
                $wpdb->registerTable($m[1]);
            }
            $results[] = 'Created table ' . $m[1];
        }
    }

    return $results;
}

/**
 * @param mixed $data
 * @return string|false
 */
function wp_json_encode($data, int $options = 0, int $depth = 512)
{
    return json_encode($data, $options, $depth);
}

/**
 * @param mixed $url
 * @return mixed
 */
function wp_parse_url($url, int $component = -1)
{
    return parse_url((string) $url, $component);
}

/**
 * @param mixed $value
 * @return mixed
 */
function wp_unslash($value)
{
    return $value;
}

function absint($maybeint): int
{
    return abs((int) $maybeint);
}

/**
 * @param mixed $thing
 */
function is_wp_error($thing): bool
{
    return $thing instanceof WP_Error;
}

function wp_die($message = '', $title = '', array $args = []): void
{
    throw new \RuntimeException((string) $message);
}

function __return_true(): bool
{
    return true;
}

function __return_false(): bool
{
    return false;
}

function __return_empty_string(): string
{
    return '';
}

/**
 * @param int|string $postId
 * @param mixed $value
 */
function update_post_meta($postId, string $metaKey, $value): bool
{
    $GLOBALS['paymos_lp_post_meta'][(int) $postId][$metaKey] = $value;
    return true;
}

/**
 * @param int|string $postId
 * @return mixed
 */
function get_post_meta($postId, string $key = '', bool $single = false)
{
    $id = (int) $postId;
    if ($key === '') {
        return isset($GLOBALS['paymos_lp_post_meta'][$id]) ? $GLOBALS['paymos_lp_post_meta'][$id] : [];
    }
    if (!isset($GLOBALS['paymos_lp_post_meta'][$id][$key])) {
        return $single ? '' : [];
    }
    $val = $GLOBALS['paymos_lp_post_meta'][$id][$key];
    return $single ? $val : [$val];
}

function get_edit_post_link(int $postId = 0, string $context = 'display'): string
{
    return admin_url('post.php?post=' . $postId . '&action=edit');
}

// ---------------------------------------------------------------------------
// LearnPress 4.5.1 Contract Stubs
// ---------------------------------------------------------------------------

class LP_Settings
{
    /** @var self|null */
    private static $instance = null;

    /** @var string|null */
    private $optionName;

    public function __construct(?string $optionName = null)
    {
        $this->optionName = $optionName;
    }

    public static function instance(): self
    {
        if (self::$instance === null) {
            self::$instance = new self(null);
        }
        return self::$instance;
    }

    public static function resetInstance(): void
    {
        self::$instance = null;
    }

    public function get_group(string $id, string $prefix = ''): self
    {
        $cleanId = ltrim($id, '_');
        if (strpos($cleanId, 'learn_press_') === 0) {
            $opt = $cleanId;
        } elseif ($prefix !== '' && strpos($prefix, 'learn_press_') === 0) {
            $opt = $prefix . $cleanId;
        } else {
            $opt = 'learn_press_' . $cleanId;
        }

        return new self($opt);
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get(string $key = '', $default = null)
    {
        if ($this->optionName !== null) {
            $data = get_option($this->optionName, []);
            if (!is_array($data)) {
                $data = [];
            }
            if ($key === '') {
                return $data;
            }
            return array_key_exists($key, $data) ? $data[$key] : $default;
        }

        if (strpos($key, '.') !== false) {
            [$group, $field] = explode('.', $key, 2);
            return $this->get_group($group)->get($field, $default);
        }

        return get_option('learn_press_' . $key, $default);
    }
}

abstract class LP_Gateway_Abstract
{
    /** @var string */
    public $id = '';

    /** @var LP_Settings */
    public $settings;

    /** @var bool */
    public $enabled = false;

    /** @var string */
    public $method_title = '';

    /** @var string */
    public $method_description = '';

    /** @var string */
    public $title = '';

    /** @var string */
    public $description = '';

    /** @var string */
    public $icon = '';

    /** @var LP_Order|null */
    public $order = null;

    public function __construct()
    {
        $this->settings = LP_Settings::instance()->get_group($this->id, '');
        $this->enabled = $this->settings->get('enable', 'no') === 'yes';

        $storedTitle = $this->settings->get('title', '');
        if (is_string($storedTitle) && $storedTitle !== '') {
            $this->title = $storedTitle;
        }

        $storedDesc = $this->settings->get('description', '');
        if (is_string($storedDesc) && $storedDesc !== '') {
            $this->description = $storedDesc;
        }
    }

    /**
     * Untyped signatures mirror real LearnPress 4.5.1 LP_Gateway_Abstract so both
     * untyped and covariantly typed subclass overrides remain LSP-compatible.
     *
     * @return string
     */
    public function get_id()
    {
        return (string) $this->id;
    }

    /**
     * @return string
     */
    public function get_title()
    {
        return (string) $this->title;
    }

    /**
     * @return string
     */
    public function get_description()
    {
        return (string) $this->description;
    }

    /**
     * @return string
     */
    public function get_icon()
    {
        return (string) $this->icon;
    }

    /**
     * @return bool
     */
    public function is_enabled()
    {
        $this->enabled = $this->settings->get('enable', 'no') === 'yes';
        return $this->enabled;
    }

    /**
     * Mirrors LearnPress 4.5.1 AJAX toggle: updates learn_press_{id}['enable'] without secret fields.
     *
     * @param bool|string|int $status
     * @return bool
     */
    public function enable($status)
    {
        $optionKey = 'learn_press_' . $this->id;
        $options = get_option($optionKey, []);
        if (!is_array($options)) {
            $options = [];
        }
        $isEnabled = $status === true || $status === 'yes' || $status === 1 || $status === '1';
        $options['enable'] = $isEnabled ? 'yes' : 'no';
        update_option($optionKey, $options);
        $this->enabled = $isEnabled;

        return $this->enabled;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get_settings()
    {
        return [];
    }

    /**
     * @return string
     */
    public function get_payment_form()
    {
        return '';
    }

    /**
     * @param int $order
     * @return array<string, mixed>
     */
    public function process_payment($order)
    {
        return [];
    }

    /**
     * @param LP_Order|null $order
     * @return string
     */
    public function get_return_url($order = null)
    {
        if ($order instanceof LP_Order) {
            return $order->get_checkout_order_received_url();
        }
        return home_url('/');
    }
}

class LP_Order
{
    /** @var int */
    private $id;

    /** @var string|int|float */
    private $total;

    /** @var string */
    private $currency;

    /** @var string */
    private $status;

    /** @var string */
    private $transactionId = '';

    /** @var array<string, mixed> */
    private $meta = [];

    /** @var array<int, string> */
    private $notes = [];

    /** @var int */
    private $paymentCompleteCalls = 0;

    /** @var array<int, array<string, mixed>> */
    private $statusTransitions = [];

    /**
     * @param string|int|float $total
     */
    public function __construct(int $id, $total = '0.00', string $currency = 'USD', string $status = LP_ORDER_PENDING)
    {
        $this->id = $id;
        $this->total = $total;
        $this->currency = strtoupper(trim($currency));
        $this->status = self::normalizeStatus($status);
    }

    public function get_id(): int
    {
        return $this->id;
    }

    public function get_order_number(): string
    {
        return '#' . $this->id;
    }

    /**
     * @return string|int|float
     */
    public function get_total()
    {
        return $this->total;
    }

    /**
     * Test helper for simulating live order total mutations after invoice creation.
     *
     * @param string|int|float $total
     */
    public function set_total($total): void
    {
        $this->total = $total;
    }

    public function get_currency(): string
    {
        return $this->currency;
    }

    public function set_currency(string $currency): void
    {
        $this->currency = strtoupper(trim($currency));
    }

    public function get_status(): string
    {
        return $this->status;
    }

    /**
     * @param string|array<int, string> $status
     */
    public function has_status($status): bool
    {
        $candidates = is_array($status) ? $status : [$status];
        foreach ($candidates as $candidate) {
            if (is_string($candidate) && self::normalizeStatus($candidate) === $this->status) {
                return true;
            }
        }
        return false;
    }

    /**
     * Exact LearnPress 4.5.1 contract: second argument ($manual) MUST be bool (never a note string).
     *
     * @param string $new_status
     * @param mixed $manual
     */
    public function update_status($new_status = 'pending', $manual = false): bool
    {
        if (!is_bool($manual)) {
            throw new \InvalidArgumentException(
                'LP_Order::update_status() second argument ($manual) must be bool, got ' . gettype($manual)
            );
        }
        if (!is_string($new_status) || trim($new_status) === '') {
            throw new \InvalidArgumentException('LP_Order::update_status() requires a non-empty status string.');
        }

        $normalized = self::normalizeStatus($new_status);
        $this->statusTransitions[] = [
            'from' => $this->status,
            'to' => $normalized,
            'manual' => $manual,
        ];
        $this->status = $normalized;

        return true;
    }

    /**
     * Exact LearnPress 4.5.1 contract: transitions ONLY if status is pending or processing,
     * sets status to completed, and persists _transaction_id.
     */
    public function payment_complete($transaction_id = ''): bool
    {
        if (!$this->has_status([LP_ORDER_PENDING, LP_ORDER_PROCESSING])) {
            return false;
        }

        $this->paymentCompleteCalls++;
        if (is_string($transaction_id) && $transaction_id !== '') {
            $this->transactionId = $transaction_id;
            $this->meta['_transaction_id'] = $transaction_id;
            update_post_meta($this->id, '_transaction_id', $transaction_id);
        }

        $this->statusTransitions[] = [
            'from' => $this->status,
            'to' => LP_ORDER_COMPLETED,
            'manual' => false,
            'via' => 'payment_complete',
        ];
        $this->status = LP_ORDER_COMPLETED;

        do_action('learn-press/payment-complete', $this->id, $this->transactionId);

        return true;
    }

    public function add_note($note): int
    {
        $this->notes[] = (string) $note;
        return count($this->notes);
    }

    /**
     * @return array<int, string>
     */
    public function get_notes(): array
    {
        return $this->notes;
    }

    public function get_checkout_order_received_url(): string
    {
        return home_url('/lp-checkout/lp-order-received/' . $this->id . '/');
    }

    public function get_transaction_id(): string
    {
        return $this->transactionId;
    }

    /**
     * @param mixed $default
     * @return mixed
     */
    public function get_meta(string $key, $default = '')
    {
        return array_key_exists($key, $this->meta) ? $this->meta[$key] : $default;
    }

    public function get_payment_complete_calls(): int
    {
        return $this->paymentCompleteCalls;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function get_status_transitions(): array
    {
        return $this->statusTransitions;
    }

    public function save(): int
    {
        return $this->id;
    }

    private static function normalizeStatus(string $status): string
    {
        $normalized = strtolower(trim($status));
        if (strncmp($normalized, 'lp-', 3) === 0) {
            $normalized = substr($normalized, 3);
        }
        return $normalized;
    }
}

class LP_Cart
{
    public function empty_cart(): void
    {
        $GLOBALS['paymos_lp_cart_emptied'] = true;
    }
}

class LP_App
{
    /** @var LP_Cart */
    public $cart;

    public function __construct()
    {
        $this->cart = new LP_Cart();
    }

    public function get_cart(): LP_Cart
    {
        return $this->cart;
    }

    public function settings(): LP_Settings
    {
        return LP_Settings::instance();
    }
}

function LP(): LP_App
{
    if (!isset($GLOBALS['paymos_lp_app']) || !($GLOBALS['paymos_lp_app'] instanceof LP_App)) {
        $GLOBALS['paymos_lp_app'] = new LP_App();
    }
    return $GLOBALS['paymos_lp_app'];
}

function learn_press_get_cart(): LP_Cart
{
    return LP()->get_cart();
}

/**
 * @return LP_Order|false
 */
function learn_press_get_order($orderId)
{
    $id = (int) $orderId;
    return isset($GLOBALS['paymos_lp_orders'][$id]) ? $GLOBALS['paymos_lp_orders'][$id] : false;
}

function learn_press_get_currency(): string
{
    return (string) ($GLOBALS['paymos_lp_currency'] ?? 'USD');
}

// Initialize DB and load the built plugin (with real scoped vendor/paymos/php-sdk/src/)
$GLOBALS['wpdb'] = new PaymosLpTestWpdb();
require_once $paymosLpBootstrapFile;

// ---------------------------------------------------------------------------
// Test Helpers & Independent Oracles
// ---------------------------------------------------------------------------

/**
 * Routing test transport delegating every HTTP call to real scoped PaymosLearnPressVendor\Paymos\Http\MockTransport
 * instances while allowing pre-response assertions (e.g. intent-first DB checks).
 */
final class PaymosLpRoutingMockTransport implements \PaymosLearnPressVendor\Paymos\Http\TransportInterface
{
    /** @var array<string, \PaymosLearnPressVendor\Paymos\Http\MockTransport> */
    private $routeTransports;

    /** @var callable|null */
    private $beforeRequest;

    /** @var array<int, array<string, mixed>> */
    private $requests = [];

    /**
     * @param array<string, array<int, \PaymosLearnPressVendor\Paymos\Http\HttpResponse>> $responsesByRouteKey
     *        Route keys take the form "METHOD /path" (e.g. "POST /v1/refunds", "GET /v1/refunds/wdr_1").
     */
    public function __construct(array $responsesByRouteKey, ?callable $beforeRequest = null)
    {
        $this->routeTransports = [];
        foreach ($responsesByRouteKey as $key => $responses) {
            $this->routeTransports[$key] = new \PaymosLearnPressVendor\Paymos\Http\MockTransport($responses);
        }
        $this->beforeRequest = $beforeRequest;
    }

    public function request($method, $url, array $headers, $body, $timeoutSeconds)
    {
        $record = [
            'method' => strtoupper((string) $method),
            'url' => (string) $url,
            'headers' => $headers,
            'body' => (string) $body,
            'timeoutSeconds' => (int) $timeoutSeconds,
        ];
        $this->requests[] = $record;

        if ($this->beforeRequest !== null) {
            ($this->beforeRequest)($record);
        }

        $parsedPath = (string) (parse_url((string) $url, PHP_URL_PATH) ?: '');
        $routeKey = strtoupper((string) $method) . ' ' . $parsedPath;

        if (!isset($this->routeTransports[$routeKey])) {
            throw new \RuntimeException('No mock route registered for ' . $routeKey . ' (' . $url . ')');
        }

        return $this->routeTransports[$routeKey]->request($method, $url, $headers, $body, $timeoutSeconds);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    public function requests(): array
    {
        return $this->requests;
    }
}

function paymos_lp_test_reset(): void
{
    $GLOBALS['paymos_lp_options'] = [];
    $GLOBALS['paymos_lp_hooks'] = [];
    $GLOBALS['paymos_lp_cron'] = [];
    $GLOBALS['paymos_lp_rest_routes'] = [];
    $GLOBALS['paymos_lp_submenu_pages'] = [];
    $GLOBALS['paymos_lp_enqueued_scripts'] = [];
    $GLOBALS['paymos_lp_localized_scripts'] = [];
    $GLOBALS['paymos_lp_enqueued_styles'] = [];
    $GLOBALS['paymos_lp_settings_errors'] = [];
    $GLOBALS['paymos_lp_orders'] = [];
    $GLOBALS['paymos_lp_post_meta'] = [];
    $GLOBALS['paymos_lp_blog_id'] = 1;
    $GLOBALS['paymos_lp_currency'] = 'USD';
    $GLOBALS['paymos_lp_capabilities'] = ['manage_options' => true];
    $GLOBALS['paymos_lp_cart_emptied'] = false;
    $GLOBALS['paymos_lp_is_admin'] = true;
    $GLOBALS['paymos_lp_app'] = new LP_App();

    LP_Settings::resetInstance();
    $GLOBALS['wpdb'] = new PaymosLpTestWpdb();

    \PaymosLearnPress\CredentialStore::setTransportFactory(null);
    \PaymosLearnPress\CredentialStore::resetValidationError();
    \PaymosLearnPress\Plugin::registerHooks();
    \PaymosLearnPress\Install::activate(false);
}

function paymos_lp_test_register_order(LP_Order $order): LP_Order
{
    $GLOBALS['paymos_lp_orders'][$order->get_id()] = $order;
    return $order;
}

/**
 * @param string|int|float $total
 */
function paymos_lp_test_create_order(
    int $id,
    $total,
    string $currency = 'USD',
    string $status = LP_ORDER_PENDING
): LP_Order {
    return paymos_lp_test_register_order(new LP_Order($id, $total, $currency, $status));
}

function paymos_lp_test_set_can_manage(bool $allowed): void
{
    $GLOBALS['paymos_lp_capabilities']['manage_options'] = $allowed;
}

/**
 * Seeds a complete valid Paymos credential set through the real WordPress option + AES-GCM filter pipeline.
 *
 * @param array<string, mixed> $overrides
 * @return array<string, mixed>
 */
function paymos_lp_test_seed_credentials(string $environment = 'live', array $overrides = []): array
{
    $isSandbox = $environment === 'sandbox';
    $prefix = $isSandbox ? 'sandbox' : 'live';

    $defaults = [
        'environment' => $prefix,
        'project_id' => $isSandbox ? 'prj_test_lp_001' : 'prj_live_lp_001',
        'api_key' => $isSandbox ? 'pk_test_lp_key_001' : 'pk_live_lp_key_001',
        'api_secret' => $isSandbox ? 'sk_test_lp_secret_001' : 'sk_live_lp_secret_001',
        'webhook_secret' => $isSandbox ? 'whsec_test_lp_secret_001' : 'whsec_live_lp_secret_001',
        'enable' => 'yes',
        'is_test' => $isSandbox,
    ];
    $cfg = array_merge($defaults, $overrides);

    $existing = get_option(\PaymosLearnPress\CredentialStore::OPTION_NAME, []);
    if (!is_array($existing)) {
        $existing = [];
    }

    $payload = array_merge($existing, [
        'enable' => $cfg['enable'],
        'title' => 'Pay with Stablecoins (Paymos)',
        'description' => 'Pay with USDT, USDC, USD1, DAI, or XAUT.',
        'environment' => $cfg['environment'],
        $prefix . '_project_id' => $cfg['project_id'],
        $prefix . '_api_key' => $cfg['api_key'],
        $prefix . '_api_secret' => $cfg['api_secret'],
        $prefix . '_webhook_secret' => $cfg['webhook_secret'],
    ]);

    update_option(\PaymosLearnPress\CredentialStore::OPTION_NAME, $payload);

    return $cfg;
}

/**
 * Generates a canonical Paymos X-Webhook-Signature header (supporting dual-v1 rotation).
 */
function paymos_lp_test_sign_webhook(
    string $rawBody,
    string $secret,
    ?int $timestamp = null,
    ?string $oldSecret = null
): string {
    $ts = $timestamp === null ? time() : $timestamp;
    $sigCurrent = hash_hmac('sha256', (string) $ts . '.' . $rawBody, $secret);

    if ($oldSecret !== null && $oldSecret !== '') {
        $sigOld = hash_hmac('sha256', (string) $ts . '.' . $rawBody, $oldSecret);
        return 't=' . $ts . ',v1=' . $sigOld . ',v1=' . $sigCurrent;
    }

    return 't=' . $ts . ',v1=' . $sigCurrent;
}

/**
 * @param array<string, mixed> $payload
 * @param array<string, string> $headers
 */
function paymos_lp_test_json_response(
    int $status,
    array $payload,
    array $headers = []
): \PaymosLearnPressVendor\Paymos\Http\HttpResponse {
    $encoded = json_encode($payload, JSON_UNESCAPED_SLASHES);
    if (!is_string($encoded)) {
        throw new \RuntimeException('Failed to encode mock JSON response.');
    }

    return new \PaymosLearnPressVendor\Paymos\Http\HttpResponse(
        $status,
        $encoded,
        array_merge(['content-type' => 'application/json'], $headers)
    );
}

/**
 * @param array<int, \PaymosLearnPressVendor\Paymos\Http\HttpResponse> $responses
 */
function paymos_lp_test_use_mock_transport(array $responses): \PaymosLearnPressVendor\Paymos\Http\MockTransport
{
    $transport = new \PaymosLearnPressVendor\Paymos\Http\MockTransport($responses);
    \PaymosLearnPress\CredentialStore::setTransportFactory(
        static function (array $creds) use ($transport): \PaymosLearnPressVendor\Paymos\Http\TransportInterface {
            return $transport;
        }
    );

    return $transport;
}

/**
 * @param array<string, string> $headers
 */
function paymos_lp_test_rest_request(
    string $method,
    string $route,
    string $rawBody = '',
    array $headers = []
): WP_REST_Request {
    $request = new WP_REST_Request($method, $route);
    $request->set_body($rawBody);
    $request->set_headers($headers);
    return $request;
}

function paymos_lp_assert(bool $condition, string $message): void
{
    if (!$condition) {
        throw new \RuntimeException('Assertion failed: ' . $message);
    }
}

/**
 * @param mixed $expected
 * @param mixed $actual
 */
function paymos_lp_assert_same($expected, $actual, string $message): void
{
    if ($expected !== $actual) {
        throw new \RuntimeException(
            'Assertion failed: ' . $message
            . ' (expected ' . var_export($expected, true)
            . ', got ' . var_export($actual, true) . ')'
        );
    }
}

function paymos_lp_assert_contains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) === false) {
        throw new \RuntimeException(
            'Assertion failed: ' . $message
            . ' (expected substring ' . var_export($needle, true)
            . ' in ' . var_export($haystack, true) . ')'
        );
    }
}

function paymos_lp_assert_not_contains(string $needle, string $haystack, string $message): void
{
    if (strpos($haystack, $needle) !== false) {
        throw new \RuntimeException(
            'Assertion failed: ' . $message
            . ' (unexpected substring ' . var_export($needle, true)
            . ' in ' . var_export($haystack, true) . ')'
        );
    }
}
