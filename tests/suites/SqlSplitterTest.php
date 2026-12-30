<?php
use App\Helpers\SqlSplitter;

test('SqlSplitter keeps the first statement after a comment header', function () {
    $sql = "-- header line\n-- second line\n\nALTER TABLE bookings ADD COLUMN rooms INT NULL;\n\nALTER TABLE x ADD COLUMN y INT;\n";
    $s = SqlSplitter::statements($sql);
    assertSame(2, count($s));
    assertSame('ALTER TABLE bookings ADD COLUMN rooms INT NULL', $s[0]);
});

test('SqlSplitter drops comment-only chunks and handles CRLF', function () {
    $s = SqlSplitter::statements("-- only a comment;\r\n-- another\r\nSELECT 1;\r\n");
    assertSame(['SELECT 1'], $s);
});

test('SqlSplitter strips comment lines inside a statement but keeps its body', function () {
    $s = SqlSplitter::statements("CREATE TABLE t (\n  -- the id\n  id INT\n);\n");
    assertSame(1, count($s));
    assertTrue(str_contains($s[0], 'id INT'));
});

test('SqlSplitter finds the ALTER in 2026_10_bookings_rooms_arrival.sql', function () {
    $s = SqlSplitter::statements(file_get_contents(__DIR__ . '/../../sql/2026_10_bookings_rooms_arrival.sql'));
    assertTrue(str_starts_with($s[0], 'ALTER TABLE bookings'), 'first statement lost');
    assertSame(2, count($s));
});

test('migrate.php never runs the schema dumps (ci_schema_snapshot.sql has DROP TABLE statements)', function () {
    assertTrue(in_array('ci_schema_snapshot.sql', SqlSplitter::NOT_MIGRATIONS, true));
    assertTrue(in_array('baseline_schema.sql', SqlSplitter::NOT_MIGRATIONS, true));
    $runner = file_get_contents(__DIR__ . '/../../sql/migrate.php');
    assertTrue(str_contains($runner, 'SqlSplitter::NOT_MIGRATIONS'), 'runner no longer checks the exclusion list');
});
