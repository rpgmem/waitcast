import { defineConfig } from 'vitest/config';

export default defineConfig( {
	test: {
		environment: 'jsdom',
		include: [ 'tests/js/**/*.test.js' ],
		// Under Stryker (#626) every script runs instrumented, several times
		// slower: the loudness analysis outlasts the default 5 seconds there.
		...( process.env.STRYKER_MUTATOR_WORKER ? { testTimeout: 60000 } : {} ),
		coverage: {
			provider: 'v8',
			// Every script, so one no test loads counts as uncovered rather
			// than vanishing from the figure.
			include: [ 'assets/js/**/*.js' ],
			// The `.min.js` build outputs are the same code, minified.
			exclude: [ 'assets/js/**/*.min.js' ],
			reporter: [ 'text-summary' ],
			// The floor rule of CLAUDE.md ("Quality gates"): the highest of 90%, the
			// measured figure minus 5 points, and its current value. Raised to 92.2
			// after #310 measured 97.28% of lines, to 92.8 after #539 measured
			// 97.89%, and to 93 after #599 measured 98.09%.
			thresholds: { lines: 93 },
		},
	},
} );
