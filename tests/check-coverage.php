<?php
// test.sh: fails when the line coverage in PHPUnit's Clover report is below
// the minimum. php tests/check-coverage.php clover.xml 85

declare(strict_types=1);

[, $file, $min] = $argv + [null, '', '85'];
$xml = @simplexml_load_file((string) $file);
if ($xml === false || !isset($xml->project->metrics)) {
    fwrite(STDERR, "no Clover report in $file\n");
    exit(1);
}
$m = $xml->project->metrics;
$lines = (int) $m['statements'];
$covered = (int) $m['coveredstatements'];
$pct = $lines > 0 ? 100 * $covered / $lines : 0.0;
printf("library lines: %d of %d covered, %.1f %% (minimum %d %%)\n", $covered, $lines, $pct, (int) $min);
exit($pct + 1e-9 >= (float) $min ? 0 : 1);
