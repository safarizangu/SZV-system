<?php
namespace App\Helpers;

/**
 * Splits a migration file into executable statements for sql/migrate.php.
 *
 * The runner used to split on ";\n" and then skip every chunk that
 * *started* with "--". A migration that opens with a comment header (most
 * of them do) therefore lost its first real statement, while the file was
 * still recorded in schema_migrations as applied. This strips comment-only
 * lines from each chunk instead, and only drops a chunk that is nothing
 * but comments.
 *
 * Still deliberately simple: no stored procedures or triggers with
 * embedded semicolons, matching how this project writes migrations.
 */
class SqlSplitter
{
    /** Files in sql/ that are whole-schema dumps and must never be run as migrations. */
    public const NOT_MIGRATIONS = ['ci_schema_snapshot.sql', 'baseline_schema.sql'];

    /** @return string[] */
    public static function statements(string $sql): array
    {
        $sql = str_replace("\r\n", "\n", $sql);
        $out = [];
        foreach (explode(";\n", $sql . "\n") as $chunk) {
            $lines = [];
            foreach (explode("\n", $chunk) as $line) {
                $t = ltrim($line);
                if ($t === '' || str_starts_with($t, '--') || str_starts_with($t, '#')) continue;
                $lines[] = $line;
            }
            $stmt = trim(implode("\n", $lines));
            $stmt = rtrim($stmt, "; \t\n");
            if ($stmt !== '') $out[] = $stmt;
        }
        return $out;
    }
}
