<?php
/**
 * The mutation run's report, in Markdown, for the job summary (#626).
 *
 * Reads the JSON report Infection writes (`logs.json`) or the one Stryker
 * writes (the mutation-testing-elements schema) and prints the scores, the
 * counts, and the files with the most surviving mutants. It judges nothing:
 * `mutation.yml` is an alarm, so the job never fails on a score.
 *
 * Usage: php mutation-summary.php infection|stryker <report.json> [<top files>]
 * Exit codes: 0 = printed, 1 = the report is missing or unreadable.
 *
 * @package WaitCast
 */

declare(strict_types=1);

$tool   = $argv[1] ?? '';
$report = $argv[2] ?? '';
$top    = max( 1, (int) ( $argv[3] ?? 15 ) );

$raw  = is_readable( $report ) ? file_get_contents( $report ) : false;
$data = false === $raw ? null : json_decode( $raw, true );
if ( ! is_array( $data ) || ! in_array( $tool, array( 'infection', 'stryker' ), true ) ) {
	fwrite( STDERR, "No readable {$tool} report at {$report}.\n" );
	exit( 1 );
}

$root = rtrim( (string) getcwd(), '/' ) . '/';

/**
 * A path relative to the checkout.
 */
$relative = static fn ( string $path ): string => str_starts_with( $path, $root ) ? substr( $path, strlen( $root ) ) : $path;

/**
 * A percentage, or "n/a" when nothing was counted.
 */
$percent = static fn ( int $part, int $whole ): string => 0 === $whole ? 'n/a' : number_format( 100 * $part / $whole, 2 ) . '%';

$survivors = array();
$uncovered = array();

if ( 'infection' === $tool ) {
	$stats = $data['stats'] ?? array();
	$title = 'Infection (PHP)';
	$rows  = array(
		'Mutants'              => (int) ( $stats['totalMutantsCount'] ?? 0 ),
		'Killed'               => (int) ( $stats['killedCount'] ?? 0 ) + (int) ( $stats['killedByStaticAnalysisCount'] ?? 0 ),
		'Escaped (survived)'   => (int) ( $stats['escapedCount'] ?? 0 ),
		'Not covered'          => (int) ( $stats['notCoveredCount'] ?? 0 ),
		'Timed out'            => (int) ( $stats['timeOutCount'] ?? 0 ),
		'Errors'               => (int) ( $stats['errorCount'] ?? 0 ) + (int) ( $stats['syntaxErrorCount'] ?? 0 ),
		'Skipped or ignored'   => (int) ( $stats['skippedCount'] ?? 0 ) + (int) ( $stats['ignoredCount'] ?? 0 ),
	);
	$score   = number_format( (float) ( $stats['msi'] ?? 0 ), 2 ) . '%';
	$covered = number_format( (float) ( $stats['coveredCodeMsi'] ?? 0 ), 2 ) . '%';
	foreach ( (array) ( $data['escaped'] ?? array() ) as $mutant ) {
		$file               = $relative( (string) ( $mutant['mutator']['originalFilePath'] ?? '?' ) );
		$survivors[ $file ] = ( $survivors[ $file ] ?? 0 ) + 1;
	}
	foreach ( (array) ( $data['uncovered'] ?? array() ) as $mutant ) {
		$file               = $relative( (string) ( $mutant['mutator']['originalFilePath'] ?? '?' ) );
		$uncovered[ $file ] = ( $uncovered[ $file ] ?? 0 ) + 1;
	}
} else {
	$title  = 'Stryker (JavaScript)';
	$counts = array();
	foreach ( (array) ( $data['files'] ?? array() ) as $file => $entry ) {
		foreach ( (array) ( $entry['mutants'] ?? array() ) as $mutant ) {
			$status            = (string) ( $mutant['status'] ?? '?' );
			$counts[ $status ] = ( $counts[ $status ] ?? 0 ) + 1;
			if ( 'Survived' === $status ) {
				$survivors[ $file ] = ( $survivors[ $file ] ?? 0 ) + 1;
			} elseif ( 'NoCoverage' === $status ) {
				$uncovered[ $file ] = ( $uncovered[ $file ] ?? 0 ) + 1;
			}
		}
	}
	$detected = ( $counts['Killed'] ?? 0 ) + ( $counts['Timeout'] ?? 0 );
	$survived = $counts['Survived'] ?? 0;
	$nocover  = $counts['NoCoverage'] ?? 0;
	$rows     = array(
		'Mutants'            => array_sum( $counts ),
		'Killed'             => $counts['Killed'] ?? 0,
		'Survived'           => $survived,
		'Not covered'        => $nocover,
		'Timed out'          => $counts['Timeout'] ?? 0,
		'Errors'             => ( $counts['RuntimeError'] ?? 0 ) + ( $counts['CompileError'] ?? 0 ),
		'Skipped or ignored' => ( $counts['Ignored'] ?? 0 ) + ( $counts['Pending'] ?? 0 ),
	);
	$score    = $percent( $detected, $detected + $survived + $nocover );
	$covered  = $percent( $detected, $detected + $survived );
}

arsort( $survivors );
arsort( $uncovered );

$out   = array();
$out[] = "### {$title}";
$out[] = '';
$out[] = "Mutation score **{$score}**, covered-code score **{$covered}**. An alarm, not a gate: nothing here fails the job.";
$out[] = '';
$out[] = '| | Count |';
$out[] = '| --- | ---: |';
foreach ( $rows as $label => $count ) {
	$out[] = "| {$label} | {$count} |";
}
$out[] = '';
$out[] = "Files with the most surviving mutants (top {$top}):";
$out[] = '';
if ( array() === $survivors ) {
	$out[] = '_None._';
} else {
	$out[] = '| File | Survived | Not covered |';
	$out[] = '| --- | ---: | ---: |';
	foreach ( array_slice( $survivors, 0, $top, true ) as $file => $count ) {
		$out[] = '| `' . $file . '` | ' . $count . ' | ' . ( $uncovered[ $file ] ?? 0 ) . ' |';
	}
}
$out[] = '';

echo implode( "\n", $out ), "\n";
