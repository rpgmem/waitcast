# Contributing to WaitCast

Thanks for your interest in improving the plugin. This page covers the local setup, the conventions and the checks a pull request must pass. The full conventions, written for every contributor and for AI-assisted sessions alike, are in [`CLAUDE.md`](CLAUDE.md).

## Requirements

- PHP 8.3 or later and WordPress 6.8 or later (the plugin's floor)
- Composer 2
- Node.js 22, only to rebuild or test what is under `assets/`
- MySQL or MariaDB, only for the functional suite

## Setup

```bash
composer install
npm ci
bash bin/install-wp-tests.sh <db-name> <db-user> <db-password> 127.0.0.1 true latest   # the functional suite's WordPress
```

## Branches and pull requests

- **`develop`** is the integration branch and the base of every pull request. **`main`** only receives the release pull request `develop → main` and hotfixes from `hotfix/*`.
- Open an issue first, from one of the templates, so the problem and its acceptance criteria are written down before the diff argues for one answer. A trivial docs or chore change, and Dependabot, are exempt.
- Name the branch after the change (`fix/short-description`); AI-assisted branches use `claude/short-description`.
- Title the pull request `type(scope): summary`, with `type` one of `feat`, `fix`, `docs`, `test`, `refactor` or `chore`: it becomes the squash commit on `develop`. Fill in the template and name the issue it closes.
- Add one bullet under `## [Unreleased]` in `CHANGELOG.md`, citing the issue, and leave the version alone: it moves once, in the release pull request.
- Every versioned artifact is in **English**: code, comments, i18n source strings, the changelog, commits, issues and pull requests. Translations live in `languages/`.

## Local checks

CI runs these and more; run the ones your change touches before pushing.

```bash
vendor/bin/phpunit                                   # unit suite, including the repository's guards
vendor/bin/phpunit -c phpunit.functional.xml.dist    # functional suite, against a real WordPress
vendor/bin/phpstan analyse                           # static analysis
vendor/bin/phpcs                                     # WordPress Coding Standards (vendor/bin/phpcbf fixes most)
npm run lint && npm test                             # ESLint, Stylelint and Vitest
npm run build                                        # after editing assets/: commit the rebuilt *.min.* files
bash bin/i18n.sh                                     # after changing a translatable string: regenerate the catalogues
```

A new test is seen to fail before it is trusted: break the line it covers, watch it fail, then restore the line.

The local bridge is Go: `cd bridge && go vet ./... && go test ./...`.

## Releasing

The maintainer releases. The release pull request renames `[Unreleased]` to the version, bumps the version where the plugin declares it, and after the merge a `vX.Y.Z` tag on `main` makes the Release workflow build `waitcast-X.Y.Z.zip` and publish it with that changelog section as the notes. Installs then update from the WordPress update screen.

## AI-assisted contributions

Much of this repository is written with [Claude Code](https://claude.ai/code). AI-assisted commits carry a `Claude-Session` footer linking the session that produced them, and they go through the same pull request, review and CI as any other change; the maintainer reviews and merges them.

## Reporting security issues

Do not open a public issue for a vulnerability: see [SECURITY.md](SECURITY.md).

## Code of conduct

Everyone taking part is expected to follow the [Code of Conduct](CODE_OF_CONDUCT.md).
