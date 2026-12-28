---
paths:
  - ".github/workflows/**"
  - ".github/scripts/**"
  - "bin/build-release-zip.sh"
  - "src/update/**"
---

# Releases, deploy and updates

The release, deploy and update procedure. Each step here is a rule: it was learned on a release, and the workflow files hold the mechanics (#469).

### Releases

1. **On `develop`,** through a dedicated `release: X.Y.Z` PR:
   - bump every version site (`CLAUDE.md` "Versioning and CHANGELOG"), then run `bin/i18n.sh`, because the `.pot` carries the version and the Lint workflow's catalogue check fails on a stale one;
   - condense `[Unreleased]` by story if it needs it (`CLAUDE.md` "Versioning and CHANGELOG");
   - rename `[Unreleased]` to `## [X.Y.Z] (YYYY-MM-DD)` and add a fresh `[Unreleased]` above it;
   - rewrite the `== Upgrade Notice ==` entry of both readmes for the new version (`ReadmeUpgradeNoticeTest`);
   - read `git diff origin/main...origin/develop -- readme.txt languages/readme-pt_BR.txt`: a change on one side only is a translation left behind.
2. **Open the `develop → main` PR.** Keep it draft until the maintainer confirms the production release.
3. **After it lands on `main`,** tag that commit (`vX.Y.Z`) and push the tag. `.github/workflows/release.yml` checks the tag against the header version, builds the zip through `bin/build-release-zip.sh` and `.distignore`, builds the tag's own local bridge (`bin/build-bridge.sh`, #605) for Windows and Linux with a `.sha256` list, and publishes a GitHub Release whose notes are that CHANGELOG section, marked as the latest. The Lint workflow runs the same build against the newest tag on every PR, so a broken `.distignore` or CHANGELOG section fails there first.

   **Pushing the tag publishes a production release, so an agent hands that command to the maintainer and does not run it.** Verify `HEAD` equals `origin/main` before tagging.
4. **Sync `develop` with `main`:** after a squash merge, reset it (`git reset --hard origin/main`, then a force-with-lease push).
5. **Backfill the sha** through a normal PR to `develop`: append `` — `<short-sha>` `` to the new heading. This must come after step 4, which would discard it.

The zip ships no Composer or npm dependency. Anything new at the repository root that should not ship goes into `.distignore`.

### Deploy to testes

Every push to `develop` goes to the testes site: `.github/workflows/deploy-develop.yml` (#58, ported from Site PWA) rsyncs the working tree over SSH with `--delete`, leaving out what `.distignore` leaves out of the release zip, so testes runs what a release ships. It can also be run by hand (Actions → Deploy develop to testes → Run workflow).

- **Secrets, set in this repository** (GitHub secrets are per repository): `TESTES_SSH_HOST` (host name only), `TESTES_SSH_USER`, `TESTES_SSH_KEY` (a private key with no passphrase, its public half in the host's `authorized_keys`), `TESTES_SSH_PORT` (optional) and `TESTES_REMOTE_PATH`. The key is read before connecting, and a bad one is named (a public key, a passphrase, missing BEGIN/END lines) without printing any of it.
- **The path is checked before anything is sent.** It must be absolute and end in `/wp-content/plugins/waitcast`, because `--delete` empties whatever directory it is pointed at. Telling testes from production on one hosting account stays the secret's job.
- **After the rsync, `.github/scripts/testes-smoke.php` runs on the host** from a scratch directory and is removed. It boots WordPress and fails when the plugin is not active, when its live `WAITCAST_VERSION` differs from the commit's, when the device page's rewrite rule is missing, or when the stored schema revision is behind `Schema::REVISION` or a table is missing. It also fails when the boot ends before the verdict, because `wp_die()` on an unreachable database exits 0. A timeout is a warning, the rsync having succeeded; a host whose PHP CLI is below the floor skips with an explanation.
- **After the smoke, the contract with Free Form Certificate is checked on the host** (#642): the deploy fetches `waitcast-integration-check.php` from that repository's `develop` and runs it `--read-only`. It writes nothing, says SKIPPED where Free Form Certificate is not active, and fails the job like the smoke, a timeout only warning. Free Form Certificate's own deploy runs the same file.
- **The first deploy fails the smoke on purpose until the plugin is activated once** on the testes site; that is the check doing its job, not a broken deploy.
- **It is an alarm, not a gate:** it runs after the merge, and is not a required check. Anything that must block a merge belongs in CI. A merge made with the workflow token (Dependabot's auto-merge) triggers no other workflow, so it reaches testes with the next merge.

### Updates

`Update\GithubUpdater` (ported from Site PWA) feeds WordPress's own update check from `releases/latest`:

- **The asset.** It picks the `waitcast-*.zip` asset, never a `waitcast-bridge-*` program beside it, and verifies its SHA-256 digest, which GitHub records, before WordPress installs it.
- **"View details".** The tabs come from the offered release's `readme.txt` (or `languages/readme-pt_BR.txt` for a pt_BR administrator), with the banner and icon under `assets/img/brand/` (`PluginDetailsAssetsTest`, `PluginIconAssetsTest`). The icon's PNGs are drawn from `icon.svg`. A screenshot joins `docs/screenshots/`, `GithubUpdater::SCREENSHOTS` and a caption in both readmes together. The pictures are taken by `.github/scripts/screenshots/capture.mjs` from a throwaway site that `seed.php` fills with invented people and a day of tickets and `signage.php` with invented media and two content panels, never from a real one; the README's animations (GIF) come from the same run and stay out of `SCREENSHOTS`; the header of each script says how to run it.
- **The release's own metadata.** `Requires at least`, `Tested up to`, `Requires PHP` and the Upgrade Notice come from the offered release's own `readme.txt`.
- **Caching.** It caches in the `waitcast_github_update` site transient, with ETag requests. `uninstall.php` deletes it.
- **Registration.** It is registered outside `is_admin()`, because WordPress also scans from cron.
- **The `releases/latest` consequence.** A release published by hand for an old tag must never be marked latest, which is why `release.yml` sets `make_latest: false` for `workflow_dispatch`.
