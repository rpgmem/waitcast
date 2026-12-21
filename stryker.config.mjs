// Mutation testing of the browser scripts with Stryker (#626): an alarm run
// weekly by .github/workflows/mutation.yml, never a gate. See CLAUDE.md
// "Quality gates".
export default {
	testRunner: 'vitest',
	// The tests load each script by its path (CLAUDE.md "Quality gates"), never
	// through an import, so Vitest cannot find the tests related to a script.
	vitest: { configFile: 'vitest.config.mjs', related: false },
	plugins: [ '@stryker-mutator/vitest-runner' ],
	mutate: [ 'assets/js/**/*.js', '!assets/js/**/*.min.js' ],
	// The sandbox is a copy of the checkout: leave out what no script test reads.
	ignorePatterns: [ 'vendor', 'wordpress', 'bridge', 'build', 'docs', '.phpunit.cache' ],
	coverageAnalysis: 'perTest',
	// A mutant in code that runs while a script loads needs every test that
	// loads the script, which costs more than the rest of the run together.
	ignoreStatic: true,
	concurrency: 4,
	reporters: [ 'clear-text', 'progress', 'html', 'json' ],
	// The table only: the surviving mutants are in the HTML and JSON reports.
	clearTextReporter: { reportMutants: false },
	htmlReporter: { fileName: 'build/mutation/stryker.html' },
	jsonReporter: { fileName: 'build/mutation/stryker.json' },
	tempDirName: 'build/.stryker-tmp',
	// No failing threshold: the run reports, it does not judge (#626).
	thresholds: { high: 80, low: 60, break: null },
};
