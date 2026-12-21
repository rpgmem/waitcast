<?php
/**
 * The mutation run's report, in Markdown, for the job summary (#626).
 *
 * Reads the JSON reports Infection writes (`logs.json`, one per shard of
 * `src/`) or the one Stryker writes (the mutation-testing-elements schema)
 * and prints the scores, the counts, and the files with the most surviving
 * mutants. It judges nothing: `mutation.yml` is an alarm, so no score fails
 * the job.
 *
 * Usage: php mutation-summary.php infection|stryker <report.json>...
 * Exit codes: 0 = printed, 1 = no report given, or one is missing or unreadable.
 *
 * @package WaitCast
 */

declare(strict_types=1);

$tool    = $argv[1] ?? '';
$reports = array_slice( $argv, 2 );
$top     = 15;

if ( ! in_array( $tool, array( 'infection', 'stryker' ), true ) || array() === $reports ) {
	fwrite( STDERR, "Usage: php mutation-summary.php infection|stryker <report.json>...\n" );
	exit( 1 );
}

$all = array();
foreach ( $reports as $report ) {
	$raw  = is_readable( $report ) ? file_get_contents( $report ) : false;
	$data = false === $raw ? null : json_decode( $raw, true );
	if ( ! is_array( $data ) ) {
		fwrite( STDERR, "No readable {$tool} report at {$report}.\n" );
		exit( 1 );
	}
	$all[] = $data;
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
	$title  = 'Infection (PHP)';
	$counts = array();
	foreach ( $all as $data ) {
		foreach ( (array) ( $data['stats'] ?? array() ) as $key => $value ) {
			if ( str_ends_with( (string) $key, 'Count' ) ) {
				$counts[ $key ] = ( $counts[ $key ] ?? 0 ) + (int) $value;
			}
		}
		foreach ( (array) ( $data['escaped'] ?? array() ) as $mutant ) {
			$file               = $relative( (string) ( $mutant['mutator']['originalFilePath'] ?? '?' ) );
			$survivors[ $file ] = ( $survivors[ $file ] ?? 0 ) + 1;
		}
		foreach ( (array) ( $data['uncovered'] ?? array() ) as $mutant ) {
			$file               = $relative( (string) ( $mutant['mutator']['originalFilePath'] ?? '?' ) );
			$uncovered[ $file ] = ( $uncovered[ $file ] ?? 0 ) + 1;
		}
	}
	$count = static fn ( string $key ): int => $counts[ $key ] ?? 0;
	// Infection's own formulas: a timeout counts as detected, an error too.
	$detected = $count( 'killedCount' ) + $count( 'killedByStaticAnalysisCount' ) + $count( 'timeOutCount' ) + $count( 'errorCount' ) + $count( 'syntaxErrorCount' );
	$rows     = array(
		'Mutants'            => $count( 'totalMutantsCount' ),
		'Killed'             => $count( 'killedCount' ) + $count( 'killedByStaticAnalysisCount' ),
		'Escaped (survived)' => $count( 'escapedCount' ),
		'Not covered'        => $count( 'notCoveredCount' ),
		'Timed out'          => $count( 'timeOutCount' ),
		'Errors'             => $count( 'errorCount' ) + $count( 'syntaxErrorCount' ),
		'Skipped or ignored' => $count( 'skippedCount' ) + $count( 'ignoredCount' ),
	);
	$score    = $percent( $detected, $detected + $count( 'escapedCount' ) + $count( 'notCoveredCount' ) );
	$covered  = $percent( $detected, $detected + $count( 'escapedCount' ) );
} else {
	$title  = 'Stryker (JavaScript)';
	$counts = array();
	// One report per shard of the matrix; each names only the files it mutated.
	foreach ( $all as $data ) {
		foreach ( (array) ( $data['files'] ?? array() ) as $file => $entry ) {
			$file = $relative( (string) $file );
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
