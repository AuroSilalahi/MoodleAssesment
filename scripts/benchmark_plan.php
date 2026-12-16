<?php

declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use EnrolmentSync\Config;
use EnrolmentSync\Database\Connection;
use EnrolmentSync\Database\Schema;
use EnrolmentSync\Import\ImportPlanner;

$rows = (int) ($argv[1] ?? 200000);
$path = tempnam(sys_get_temp_dir(), 'bench');

$out = fopen($path, 'wb');
fputcsv($out, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'], ',', '"', '');
mt_srand(42);
for ($i = 1; $i <= $rows; $i++) {
    $roll = mt_rand(1, 100);
    $person = ($roll <= 5 && $i > 10) ? $i - mt_rand(1, 10) : $i;
    $email = $roll === 6 ? "broken$i@@example.com" : "user$person@example.com";
    $role = ($roll === 7) ? 'teacher' : 'student';
    $updated = sprintf('2026-02-%02dT08:00:00', ($person % 28) + 1);
    fputcsv($out, [$email, 'Ann', 'Lee', 'CS' . ($person % 50), $role, '2026-03-11T09:00:00', '2026-11-11T17:00:00', 'active', $updated], ',', '"', '');
}
fclose($out);
printf("File: %d rows, %.1f MB\n", $rows, filesize($path) / 1048576);

$pdo = Connection::create(Config::fromEnv());
$schema = 'bench_' . bin2hex(random_bytes(4));
$pdo->exec("CREATE SCHEMA $schema");

try {
    $pdo->exec("SET search_path TO $schema");
    Schema::create($pdo);
    $pdo->exec(<<<SQL
        INSERT INTO enrolments (email, first_name, last_name, course_code, role, starts_at, ends_at, status, source_updated_at)
        SELECT 'user' || g || '@example.com', 'Ann', 'Lee', 'CS' || (g % 50), 'student',
               TIMESTAMP '2026-03-11 09:00:00' AT TIME ZONE 'Pacific/Auckland',
               TIMESTAMP '2026-11-11 17:00:00' AT TIME ZONE 'Pacific/Auckland',
               'active',
               (TIMESTAMP '2026-02-01 08:00:00' + (g % 28) * interval '1 day'
                   + CASE g % 4 WHEN 2 THEN interval '-1 day' WHEN 3 THEN interval '1 day' ELSE interval '0' END)
                   AT TIME ZONE 'Pacific/Auckland'
        FROM generate_series(1, $rows) AS g
        WHERE g % 4 <> 0
        SQL);
    printf("Database: %d rows stored before the run\n", $pdo->query('SELECT count(*) FROM enrolments')->fetchColumn());

    $start = microtime(true);
    $counts = [];
    foreach (ImportPlanner::forConnection($pdo)->plan($path) as $planned) {
        $label = $planned->outcome->action->value . ' / ' . $planned->outcome->reason->value;
        $counts[$label] = ($counts[$label] ?? 0) + 1;
    }
    ksort($counts);
    foreach ($counts as $label => $n) {
        printf("  %-40s %7d\n", $label, $n);
    }
    printf("Rows planned: %d\n", array_sum($counts));
    printf("Time: %.1f s   Peak memory: %.1f MB   (limit %s)\n", microtime(true) - $start, memory_get_peak_usage(true) / 1048576, ini_get('memory_limit'));
} finally {
    $pdo->exec('RESET search_path');
    $pdo->exec("DROP SCHEMA $schema CASCADE");
    unlink($path);
}
