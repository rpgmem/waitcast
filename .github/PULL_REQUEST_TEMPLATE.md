<!--
Title: `type(scope): summary` — type is feat, fix, docs, test, refactor or chore;
scope is the area (updater, app, ci, …). It becomes the squash subject on
`develop`. Base branch: `develop`. Write in English.
Release PRs use the release template: append `?template=release.md` to the
compare URL.
-->

Closes #

<!-- Every PR names its issue. Exempt: trivial docs or chore, Dependabot, the
`release: X.Y.Z` bump and the CHANGELOG SHA backfill. `Closes` does not
auto-close on `develop`: the issue is closed by hand after the merge. -->

## Problem

<!-- What was wrong or missing, as measured. -->

## Change

<!-- What the diff does, and what it deliberately leaves alone. -->

## Tests

<!-- What proves it, and that it bites (`CLAUDE.md` "Quality gates"):
- each line broken (guard dropped, comparison flipped, constant changed) and
  the test that caught it — e.g. "reverting X makes test Y fail";
- for changed existing code, its changed lines broken the same way, and any
  test that stayed green fixed in this PR;
- a surviving mutation that changes no behaviour (an equivalent mutant) named
  as such.
Name any gate that was run only in CI. -->

## Risk

<!-- Stored data, options, anything an install upgrades into. Delete if none. -->

## Screenshots

<!-- For a change an administrator sees: before / after. Delete if none. -->

## Checklist

- [ ] Base is `develop`; no version bump
- [ ] `CHANGELOG.md` — one bullet at the end of its heading under `[Unreleased]`, citing the issue, ≤300 characters
- [ ] `languages/readme-pt_BR.txt` updated with `readme.txt`, if the readme changed
- [ ] Catalogues regenerated with `bin/i18n.sh` and the new entries translated
- [ ] Fast checks run locally: PHPUnit for the touched tests, PHPStan, PHPCS, and `npm run lint` / `npm test` if JS or CSS changed
