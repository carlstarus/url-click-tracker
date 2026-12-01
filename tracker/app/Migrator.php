<?php
declare(strict_types=1);

final class Migrator
{
    private PDO $pdo;
    private string $migrationsDir;

    public function __construct(PDO $pdo, string $migrationsDir)
    {
        $this->pdo = $pdo;
        $this->migrationsDir = rtrim($migrationsDir, '/');
    }

    public function ensureMigrationsTable(): void
    {
        $sql = "
            CREATE TABLE IF NOT EXISTS ta_migrations (
                id INT UNSIGNED NOT NULL AUTO_INCREMENT,
                filename VARCHAR(190) NOT NULL,
                applied_at DATETIME NOT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY uq_ta_migrations_filename (filename)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci
        ";
        $this->pdo->exec($sql);
    }

    public function appliedFilenames(): array
    {
        $this->ensureMigrationsTable();

        $stmt = $this->pdo->query("SELECT filename FROM ta_migrations");
        $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);

        $out = [];
        foreach ($rows as $f) {
            $out[(string)$f] = true;
        }
        return $out;
    }

    public function listMigrationFiles(): array
    {
        if (!is_dir($this->migrationsDir)) {
            return [];
        }

        $files = glob($this->migrationsDir . '/*.sql');
        if ($files === false) {
            return [];
        }

        $out = [];
        foreach ($files as $path) {
            $base = basename($path);
            if (preg_match('/^\d+_.+\.sql$/', $base)) {
                $out[] = $base;
            }
        }

        sort($out, SORT_NATURAL);
        return $out;
    }

    public function runPending(): array
    {
        $this->ensureMigrationsTable();

        $applied = $this->appliedFilenames();
        $files = $this->listMigrationFiles();

        $results = [
            'applied' => [],
            'skipped' => [],
            'errors' => [],
        ];

        foreach ($files as $file) {
            if (isset($applied[$file])) {
                $results['skipped'][] = $file;
                continue;
            }

            $full = $this->migrationsDir . '/' . $file;
            $sql = @file_get_contents($full);
            if ($sql === false) {
                $results['errors'][] = "Could not read migration file: {$file}";
                continue;
            }

            $sql = trim($sql);
            if ($sql === '') {
                $results['errors'][] = "Migration file is empty: {$file}";
                continue;
            }

            try {
                $this->pdo->beginTransaction();

                foreach ($this->splitSqlStatements($sql) as $stmtSql) {
                    $stmtSql = trim($stmtSql);
                    if ($stmtSql === '') {
                        continue;
                    }
                    $this->pdo->exec($stmtSql);
                }

                $ins = $this->pdo->prepare("INSERT INTO ta_migrations (filename, applied_at) VALUES (:f, NOW())");
                $ins->execute([':f' => $file]);

                // CREATE/ALTER statements commit on their own in MySQL and MariaDB.
                if ($this->pdo->inTransaction()) {
                    $this->pdo->commit();
                }

                $results['applied'][] = $file;
            } catch (Throwable $e) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                $results['errors'][] = "Failed migration {$file}: " . $e->getMessage();
            }
        }

        return $results;
    }

    private function splitSqlStatements(string $sql): array
    {
        // Basic splitter for typical CREATE/ALTER/INSERT statements.
        // Avoid stored procedures with custom delimiters in migrations.

        $out = [];
        $buf = '';
        $len = strlen($sql);
        $inSingle = false;
        $inDouble = false;
        $inBacktick = false;

        for ($i = 0; $i < $len; $i++) {
            $ch = $sql[$i];
            $prev = ($i > 0) ? $sql[$i - 1] : '';

            if ($ch === "'" && !$inDouble && !$inBacktick && $prev !== "\\") {
                $inSingle = !$inSingle;
            } elseif ($ch === '"' && !$inSingle && !$inBacktick && $prev !== "\\") {
                $inDouble = !$inDouble;
            } elseif ($ch === '`' && !$inSingle && !$inDouble && $prev !== "\\") {
                $inBacktick = !$inBacktick;
            }

            if ($ch === ';' && !$inSingle && !$inDouble && !$inBacktick) {
                $out[] = $buf;
                $buf = '';
                continue;
            }

            $buf .= $ch;
        }

        if (trim($buf) !== '') {
            $out[] = $buf;
        }

        return $out;
    }
}