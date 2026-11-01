<?php
// Preview DB bootstrap: applies the repo's master schema + every migration once, statement by statement.
$host = getenv('DB_HOST'); $port = getenv('DB_PORT'); $db = getenv('DB_NAME');
$pdo = new PDO("mysql:host={$host};port={$port};dbname={$db};charset=utf8mb4", getenv('DB_USER'), getenv('DB_PASS'), [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

function split_sql(string $sql): array
{
    $out = []; $buf = ''; $delim = ';'; $len = strlen($sql); $i = 0;
    while ($i < $len) {
        $atLineStart = ($i === 0 || $sql[$i - 1] === "\n");
        if ($atLineStart && preg_match('/\GDELIMITER[ \t]+(\S+)[^\n]*\n?/Ai', $sql, $m, 0, $i)) {
            if (trim($buf) !== '') { $out[] = trim($buf); }
            $buf = ''; $delim = $m[1]; $i += strlen($m[0]);
            continue;
        }
        $c = $sql[$i]; $two = substr($sql, $i, 2);
        if ($two === '--' || $c === '#') {
            $end = strpos($sql, "\n", $i); $i = $end === false ? $len : $end + 1; $buf .= "\n";
            continue;
        }
        if ($two === '/*') {
            $end = strpos($sql, '*/', $i + 2); $i = $end === false ? $len : $end + 2;
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            $j = $i + 1;
            while ($j < $len) {
                if ($sql[$j] === '\\' && $c !== '`') { $j += 2; continue; }
                if ($sql[$j] === $c) {
                    if (($sql[$j + 1] ?? '') === $c) { $j += 2; continue; }
                    break;
                }
                $j++;
            }
            $buf .= substr($sql, $i, $j - $i + 1); $i = $j + 1;
            continue;
        }
        if (substr($sql, $i, strlen($delim)) === $delim) {
            if (trim($buf) !== '') { $out[] = trim($buf); }
            $buf = ''; $i += strlen($delim);
            continue;
        }
        $buf .= $c; $i++;
    }
    if (trim($buf) !== '') { $out[] = trim($buf); }
    return $out;
}

$pdo->exec("CREATE TABLE IF NOT EXISTS `_migrations` (
    `id` INT AUTO_INCREMENT PRIMARY KEY,
    `migration` VARCHAR(255) NOT NULL UNIQUE,
    `applied_at` TIMESTAMP DEFAULT CURRENT_TIMESTAMP
) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
$applied = $pdo->query("SELECT `migration` FROM `_migrations`")->fetchAll(PDO::FETCH_COLUMN);

$root = dirname(__DIR__) . '/database';
$migrations = glob($root . '/migrations/*.sql');
sort($migrations);
$files = array_merge([$root . '/arniya_master_production.sql'], $migrations, [__DIR__ . '/preview_schema_fixes.sql']);

foreach ($files as $file) {
    $name = basename($file);
    if (in_array($name, $applied, true)) { continue; }
    $ok = 0; $failed = [];
    foreach (split_sql(file_get_contents($file)) as $stmt) {
        try {
            $q = $pdo->query($stmt);
            if ($q) { do { try { $q->fetchAll(); } catch (Throwable $e) {} } while ($q->nextRowset()); $q->closeCursor(); }
            $ok++;
        } catch (Throwable $e) {
            $failed[] = substr(preg_replace('/\s+/', ' ', $stmt), 0, 140) . ' => ' . $e->getMessage();
        }
    }
    $pdo->prepare("INSERT IGNORE INTO `_migrations` (`migration`) VALUES (?)")->execute([$name]);
    echo "[{$name}] ok={$ok} failed=" . count($failed) . "\n";
    foreach ($failed as $f) { echo "   ! {$f}\n"; }
}

// The repo's schema files disagree (e.g. master `orders` lacks columns the code and later
// CREATE TABLE IF NOT EXISTS definitions expect). Add any column defined anywhere but missing here.
function split_top_level(string $body): array
{
    $parts = []; $depth = 0; $buf = ''; $q = null;
    for ($i = 0, $n = strlen($body); $i < $n; $i++) {
        $c = $body[$i];
        if ($q !== null) { $buf .= $c; if ($c === $q) { $q = null; } continue; }
        if ($c === "'" || $c === '"' || $c === '`') { $q = $c; $buf .= $c; continue; }
        if ($c === '(') { $depth++; }
        if ($c === ')') { $depth--; }
        if ($c === ',' && $depth === 0) { $parts[] = trim($buf); $buf = ''; continue; }
        $buf .= $c;
    }
    if (trim($buf) !== '') { $parts[] = trim($buf); }
    return $parts;
}

$definitions = [];
$schemaFiles = array_merge([$root . '/arniya_master_production.sql'], $migrations, [$root . '/schema.sql']);
foreach ($schemaFiles as $file) {
    foreach (split_sql(file_get_contents($file)) as $stmt) {
        if (!preg_match('/^CREATE\s+TABLE\s+(?:IF\s+NOT\s+EXISTS\s+)?`?(\w+)`?\s*\((.*)\)[^)]*$/is', $stmt, $m)) { continue; }
        $table = strtolower($m[1]);
        $definitions[$table]['create'] ??= $stmt;
        foreach (split_top_level($m[2]) as $part) {
            if (!preg_match('/^`?(\w+)`?\s+(.+)$/s', $part, $cm)) { continue; }
            if (preg_match('/^(PRIMARY|KEY|INDEX|UNIQUE|CONSTRAINT|FOREIGN|FULLTEXT|SPATIAL|CHECK)$/i', $cm[1])) { continue; }
            $def = preg_replace(['/\bAUTO_INCREMENT\b/i', '/\bPRIMARY\s+KEY\b/i', '/\bUNIQUE(\s+KEY)?\b/i', '/\bREFERENCES\b.*$/is'], '', $cm[2]);
            $definitions[$table]['columns'][strtolower($cm[1])] ??= [$cm[1], trim($def)];
        }
    }
}

// Product columns documented in DATABASE.md but created by no schema file
foreach (['price' => 'DECIMAL(10,2) DEFAULT NULL', 'moq' => 'INT DEFAULT 1', 'color' => 'VARCHAR(100) DEFAULT NULL', 'image' => 'VARCHAR(255) DEFAULT NULL'] as $col => $def) {
    $definitions['products']['columns'][$col] ??= [$col, $def];
}

$existing = [];
foreach ($pdo->query("SELECT LOWER(TABLE_NAME) t, LOWER(COLUMN_NAME) c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()") as $row) {
    $existing[$row['t']][$row['c']] = true;
}
$added = 0;
foreach ($definitions as $table => $info) {
    if (!isset($existing[$table])) {
        try { $pdo->exec($info['create']); $added++; echo "   + table {$table}\n"; } catch (Throwable $e) { echo "   ! table {$table}: {$e->getMessage()}\n"; }
        continue;
    }
    foreach ($info['columns'] ?? [] as $col => [$colName, $def]) {
        if (isset($existing[$table][$col])) { continue; }
        try {
            $pdo->exec("ALTER TABLE `{$table}` ADD COLUMN IF NOT EXISTS `{$colName}` {$def}");
            $added++;
            echo "   + {$table}.{$colName}\n";
        } catch (Throwable $e) {
            echo "   ! {$table}.{$colName}: {$e->getMessage()}\n";
        }
    }
}
echo "schema reconcile: {$added} changes\n";

try {
    $pdo->exec("UPDATE `products` SET `price` = `retail_price` WHERE (`price` IS NULL OR `price` = 0) AND `retail_price` > 0");
    $pdo->exec("UPDATE `products` SET `image` = `primary_image` WHERE `image` IS NULL AND `primary_image` IS NOT NULL");
} catch (Throwable $e) {
    echo "   ! products.price backfill: {$e->getMessage()}\n";
}
echo "done\n";
