<?php

declare(strict_types=1);

$file = dirname(__DIR__) . '/build/clover.xml';
$report = simplexml_load_file($file);
if (!$report || !isset($report->project->metrics)) {
    throw new RuntimeException('Missing Clover metrics');
}

$metrics = $report->project->metrics;
$total = (int) $metrics['statements'];
$covered = (int) $metrics['coveredstatements'];
if ($total <= 0) {
    throw new RuntimeException('No executable lines found');
}
printf("PHP line coverage: %d/%d (%.2f%%), minimum 90%%\n", $covered, $total, 100 * $covered / $total);
exit(100 * $covered >= 90 * $total ? 0 : 1);
