<?php

declare(strict_types=1);

/**
 * Generates a big messy CSV and runs the in-file analysis on it, to check time and memory.
 * Usage: php scripts/benchmark_analyse.php [rows]      (default 200000)
 */

require __DIR__ . '/../vendor/autoload.php';

use EnrolmentSync\Import\InFileAnalyser;
use EnrolmentSync\Import\RowOutcome;

$rows = (int) ($argv[1] ?? 200000);
$path = tempnam(sys_get_temp_dir(), 'bench');

$out = fopen($path, 'wb');
fputcsv($out, ['email', 'first_name', 'last_name', 'course_code', 'role', 'starts_at', 'ends_at', 'status', 'source_updated_at'], ',', '"', '');
mt_srand(42);
$roles = ['student', 'teacher', 'assistant'];
for ($i = 1; $i <= $rows; $i++) {
    $person = $i;
    $roll = mt_rand(1, 100);
    if ($roll <= 5 && $i > 10) {
        $person = $i - mt_rand(1, 10);                        // 5%: same person and course as a recent row
    }
    $email = $roll === 6 ? "broken$i@@example.com" : "user$person@example.com";   // 1%: invalid email
    $role = ($roll <= 7 && $roll > 5) ? $roles[mt_rand(0, 2)] : 'student';      // 2%: maybe a different role
    $updated = sprintf('2026-02-%02dT08:00:00', mt_rand(1, 28));
    fputcsv($out, [$email, 'Ann', 'Lee', 'CS' . ($person % 50), $role, '2026-03-11T09:00:00', '2026-11-11T17:00:00', 'active', $updated], ',', '"', '');
}
fclose($out);
printf("File: %d rows, %.1f MB\n", $rows, filesize($path) / 1048576);

$start = microtime(true);
$counts = [];
foreach ((new InFileAnalyser())->analyse($path) as $result) {
    $label = $result instanceof RowOutcome ? $result->action->value . ' / ' . $result->reason->value : 'survives (create/update/unchanged later)';
    $counts[$label] = ($counts[$label] ?? 0) + 1;
}
ksort($counts);
foreach ($counts as $label => $n) {
    printf("  %-48s %7d\n", $label, $n);
}
printf("Time: %.1f s   Peak memory: %.1f MB   (limit %s)\n", microtime(true) - $start, memory_get_peak_usage(true) / 1048576, ini_get('memory_limit'));
unlink($path);
