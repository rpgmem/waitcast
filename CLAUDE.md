# CLAUDE.md

Project conventions for Claude (Anthropic CLI / agent sessions) working on this repository. Sessions inherit nothing across cold starts, so the durable rules live here. The workflow mirrors `rpgmem/site-pwa`, `rpgmem/ffcertificate`, `rpgmem/institutional-email`, `rpgmem/email-signature-generator` and `rpgmem/total-mail-queue`. Where this file is silent, Site PWA's is the reference first, because it has the same shape, and Free Form Certificate's after it.

**Where a section lives.** This file loads in every session. A section that only work on certain files needs can move to `.claude/rules/<topic>.md` with a `paths:` list: Claude Code loads that file when a session reads or edits a matching file, and this file keeps a short pointer that names it. A rule that must be known before code is written anywhere — a prohibition, a rule a push can break, a convention across the code — stays here. A rule file without `paths:` loads in every session like this one, so its text belongs here instead.

## What this repository ships

**WaitCast** runs a reception's service tickets and its screens from WordPress: a paired **issuer** (a tablet or totem) issues the ticket, a paired **panel** calls it between scheduled media, and a signed-in operator calls the next one from a **console** placed with a shortcode. A panel can also run content only. Every GitHub release attaches one asset, the plugin zip (`waitcast-X.Y.Z.zip`).

**The design record and the roadmap are issue #1.** Each decision there was closed with the maintainer; a change to one is reopened there before it reaches the code, and the mockups it links are the reference for every screen.

The plugin is independent: it never requires Free Form Certificate or Site PWA. Free Form Certificate is an optional producer of tickets through a hook contract, and Site PWA gives the devices their helpers (fullscreen, screen on, QR, voice) through `site_pwa_device`; without either, WaitCast still works with what the browser gives.

## Language

Every versioned artifact is in **English**:
- code, comments and docblocks;
- i18n source strings, whose translations live in `languages/` (pt_BR first);
- `CHANGELOG.md` and commit messages;
- issue and PR titles and bodies.

The conversation with the maintainer is in Brazilian Portuguese, and that does not decide the language of anything committed. A PR body is composed in the flow of the conversation, so the discipline belongs at the moment of writing it.

## Glossary

One name per thing, in the code and in each language (validated with the maintainer). The English term is the code's and the source strings'; the pt_BR term is what every translated string uses. A stored value (`issuer`, `panel`, `console`, a role slug) never renames; only what people read follows this table.

| English (code, strings) | pt_BR | What it is |
| --- | --- | --- |
| panel | Painel | The screen that shows and speaks the called tickets and plays the content |
| issuer | Emissor | The tablet or totem where a person takes a ticket |
| console | Controle | The operator's screen that calls tickets (shortcode or Site PWA screen) |
| admin, the WaitCast menu | Administração | The WordPress screens a manager uses; never "Painel Administrativo", which collides with Painel |
| device | Aparelho | A paired panel or issuer, which has no account |
| pair, pairing code | Parear, código de pareamento | Tying a device to a location with an 8-character code |
| location | Local | A reception, with its hours and closed days |
| queue | Fila | The calling order inside a location |
| service | Serviço | What a person picks on the issuer; it belongs to a queue |
| desk | Guichê | Where an operator serves |
| shift | Turno | A desk stays with its operator until the end of the day |
| ticket | Senha | The issued code (A012) |
| general / priority service | Atendimento geral / prioritário | The two kinds picked on the issuer |
| call, call again, finish, absent, forward | Chamar, Chamar de novo, Finalizar, Ausente, Encaminhar | The console's ticket actions |
| unattended | Não atendida | A ticket left over at the end of the day |
| follow | Acompanhar | The phone page a ticket's QR opens |
| estimate | Estimativa | The expected wait, always shown as approximate |
| booking | Agendamento | A ticket issued from a booking's QR code |
| content, music | Conteúdo, Música | What a panel plays between calls |
| voice, chime | Voz, Sinal sonoro | What a panel says and plays on a call; "Aviso" is taken by notices |
| notice | Aviso | A push notification on a phone |
| Operator, Manager | Operador, Gestor | The roles; never "atendente" |
| reports | Relatórios | Daily totals, never a name |
| encryption key | Chave de criptografia | What protects the names, deleted after 30 days |

## Branches and pull requests

- **`main`** is production. It changes only through the release PR (`develop → main`) and through `hotfix/*` PRs.
- **`develop`** is the integration branch and the default base for every feature PR.
- Feature branches are `claude/<short-kebab-description>`, cut from `develop`. Always go through a PR, so the commit goes through CI.
- **Opening a PR:**
  - Open it as **draft**, flip it to ready, then enable **auto-merge (SQUASH)**.
  - When a PR completes a pre-agreed unit (a roadmap line of #1), flip it straight to ready.
  - When its scope emerged mid-session, confirm with the maintainer first.
- When `develop` moves under a PR, the PR is `behind`. Update the branch; don't wait it out.
- **Closing issues:** `Closes #NNN` does not auto-close an issue when the PR merges into `develop`, because the default branch is `main`. Close the issue by hand when the work lands, tick its checkboxes or map each one to the PR that shipped it, and tick its line in #1's roadmap.
- **Refs:** an agent's credential can create and update refs but **cannot delete a ref** (HTTP 403). Deleting a branch that survives the merge is the maintainer's job.
- Dependabot targets `develop`. A security update opens against `main`: `dependabot-automerge.yml` retargets it to `develop` before it arms auto-merge.
- `dependabot-automerge.yml` arms squash auto-merge on Dependabot's patch and minor updates; the required checks still gate the merge. Majors stay manual, because a major can change behaviour the checks do not see.

### Rulesets (set by the maintainer in Settings → Rules → Rulesets)

An agent cannot read or change these; the table is the intended configuration, so check the UI before relying on it.

| Ruleset | Rules | Bypass |
| --- | --- | --- |
| `develop-locked` | Restrict deletions | none |
| `develop-ci-gates` | Require a pull request (0 approvals) · Require status checks · branches up to date | Repository admin |
| `main-locked` | Restrict deletions · Block force pushes | none |
| `main-ci-gates` | Require a pull request (0 approvals) · Require status checks · branches up to date | Repository admin |

**Required status checks:** every job in `tests.yml`, `lint.yml` and `assets.yml`, and CodeQL's `Analyze` jobs, by job name.

A required check must run on every PR to that branch: no `paths:` filter, and no job-level `if:` that can skip it. Otherwise every PR waits forever on a check that never reports.

Force push stays allowed on `develop`, because the post-release sync is a reset.

## Issues, pull requests and the merge queue

The same standard as Free Form Certificate (its `CLAUDE.md` → "Issues, pull requests and the merge queue"). The layout lives in the templates — `.github/ISSUE_TEMPLATE/` (bug, feature, task) and `.github/PULL_REQUEST_TEMPLATE.md` (plus `PULL_REQUEST_TEMPLATE/release.md`, reached with `?template=release.md`); the rules around them are here.

- **An issue before the PR.** Every PR names the issue it closes. Exempt, and only these: a trivial docs or chore change, a Dependabot PR, the `release: X.Y.Z` bump and the CHANGELOG SHA backfill. An agent opens the issue itself, in English, from the task template.
- **Titles.** Issue: `Area: the problem in one sentence`. PR: `type(scope): summary`, `type` one of `feat`, `fix`, `docs`, `test`, `refactor`, `chore` — it becomes the squash subject on `develop`. Release titles keep their own shape.
- **Labels: one type, one area.** Type is `bug`, `enhancement`, `task`, `documentation` or `security`; area is `area:queue`, `area:issuer`, `area:panel`, `area:console`, `area:media`, `area:admin` or `area:infra` (CI, tooling and releases). `duplicate`, `invalid` and `wontfix` say why something closed unmerged, and `dependencies` and the ecosystem labels belong to Dependabot, whose config applies them. An agent cannot create a label, only apply one that exists.
- **A PR carries the labels of the issue it closes.** The agent's tool opens a PR with no labels and cannot set them at creation, so the agent applies them as the next step, before marking it ready.
- **One merge at a time.** Only one PR is ready with auto-merge armed; the others wait as drafts. After a merge the next PR takes `develop` by a merge, never a rebase; `CHANGELOG.md` conflicts keep both bullets, translation catalogues are recompiled rather than hand-edited, the touched tests run again, and only then is it flipped to ready and armed.
- **After each merge** the agent closes the issue by hand, ticking or naming each acceptance criterion.
- **Branches.** Settings → General → "Automatically delete head branches" is on, so GitHub deletes a merged PR's branch. Whatever survives, the agent lists at the end of the batch for the maintainer to delete; local worktrees the agent removes itself.

## Versioning and CHANGELOG

- **The version** lives in three places, all updated in the same commit:
  - the `Version:` header in `waitcast.php`;
  - `WAITCAST_VERSION`, defined just below it in the same file. `Plugin::VERSION` reads it, and the unit bootstrap reads it from the file's text;
  - `Stable tag` in `readme.txt` (and in `languages/readme-pt_BR.txt`).
- **The floors** (PHP 8.3, WordPress 6.8) live in the plugin header, `readme.txt`, `Plugin::REQUIRES_PHP` / `REQUIRES_WP` and `phpcs.xml.dist`. `composer.json` declares the PHP floor twice: in `require.php`, and in `config.platform.php`, which makes Composer resolve dev dependencies as if it ran on the floor, so none can quietly require a newer PHP.
- **The licence** is AGPLv3 or later, in `LICENSE`, the header, `readme.txt`, both manifests and `README.md`.
- **`PluginIdentityTest`** fails when any of those disagree.
- **Feature PRs never bump the version.**
  - Their CHANGELOG entry goes under `## [Unreleased]`.
  - Entries are grouped by `Added` / `Changed` / `Fixed` / `Removed` / `Security` / `Deprecated`, and no other heading.
  - Append the bullet at the end of its heading.
- **A bullet** is:
  - a bold lead sentence;
  - the PR or issue reference;
  - then one or two short sentences, aiming for 300 characters.

  A released heading reads `` ## [X.Y.Z] (YYYY-MM-DD) — `<short-sha>` ``, the sha being the release commit on `main`.

## Releases

1. **On `develop`,** through a dedicated `release: X.Y.Z` PR:
   - bump the three version sites;
   - rename `[Unreleased]` to `## [X.Y.Z] (YYYY-MM-DD)` and add a fresh `[Unreleased]` above it;
   - rewrite the `== Upgrade Notice ==` entry of both readmes for the new version (`ReadmeUpgradeNoticeTest`);
   - read `git diff origin/main...origin/develop -- readme.txt languages/readme-pt_BR.txt`: a change on one side only is a translation left behind.
2. **Open the `develop → main` PR.** Keep it draft until the maintainer confirms the production release.
3. **After it lands on `main`,** tag that commit (`vX.Y.Z`) and push the tag. `.github/workflows/release.yml` checks the tag against the header version, builds the zip through `bin/build-release-zip.sh` and `.distignore`, and publishes a GitHub Release whose notes are that CHANGELOG section, marked as the latest. The Lint workflow runs the same build against the newest tag on every PR, so a broken `.distignore` or CHANGELOG section fails there first.

   **Pushing the tag publishes a production release, so an agent hands that command to the maintainer and does not run it.** Verify `HEAD` equals `origin/main` before tagging.
4. **Sync `develop` with `main`:** after a squash merge, reset it (`git reset --hard origin/main`, then a force-with-lease push).
5. **Backfill the sha** through a normal PR to `develop`: append `` — `<short-sha>` `` to the new heading. This must come after step 4, which would discard it.

The zip ships no Composer or npm dependency. Anything new at the repository root that should not ship goes into `.distignore`.

## Deploy to testes

Every push to `develop` goes to the testes site: `.github/workflows/deploy-develop.yml` (#58, ported from Site PWA) rsyncs the working tree over SSH with `--delete`, leaving out what `.distignore` leaves out of the release zip, so testes runs what a release ships. It can also be run by hand (Actions → Deploy develop to testes → Run workflow).

- **Secrets, set in this repository** (GitHub secrets are per repository): `TESTES_SSH_HOST` (host name only), `TESTES_SSH_USER`, `TESTES_SSH_KEY` (a private key with no passphrase, its public half in the host's `authorized_keys`), `TESTES_SSH_PORT` (optional, default 22) and `TESTES_REMOTE_PATH`. The key is read before connecting, and a bad one is named (a public key, a passphrase, missing BEGIN/END lines) without printing any of it.
- **The path is checked before anything is sent.** It must be absolute and end in `/wp-content/plugins/waitcast`, because `--delete` empties whatever directory it is pointed at. Telling testes from production on one hosting account stays the secret's job.
- **After the rsync, `.github/scripts/testes-smoke.php` runs on the host** from a scratch directory and is removed. It boots WordPress and fails when the plugin is not active, when its live `WAITCAST_VERSION` differs from the commit's, when the device page's rewrite rule is missing, or when the stored schema revision is behind `Schema::REVISION` or a table is missing. It also fails when the boot ends before the verdict, because `wp_die()` on an unreachable database exits 0. A timeout (no answer in 120 s) is a warning, the rsync having succeeded; a host whose PHP CLI is below the floor skips with an explanation.
- **The first deploy fails the smoke on purpose until the plugin is activated once** on the testes site; that is the check doing its job, not a broken deploy.
- **It is an alarm, not a gate:** it runs after the merge, and is not a required check. Anything that must block a merge belongs in CI. A merge made with the workflow token (Dependabot's auto-merge) triggers no other workflow, so it reaches testes with the next merge.

## Updates

`Update\GithubUpdater` (ported from Site PWA) feeds WordPress's own update check from `releases/latest`:

- **The asset.** It picks the `waitcast-*.zip` asset and verifies its SHA-256 digest, which GitHub records, before WordPress installs it.
- **"View details".** The tabs come from the offered release's `readme.txt` (or `languages/readme-pt_BR.txt` for a pt_BR administrator), with the banner and icon under `assets/img/brand/` (`PluginDetailsAssetsTest`, `PluginIconAssetsTest`). The icon's PNGs are drawn from `icon.svg`. A screenshot joins `docs/screenshots/`, `GithubUpdater::SCREENSHOTS` and a caption in both readmes together.
- **The release's own metadata.** `Requires at least`, `Tested up to`, `Requires PHP` and the Upgrade Notice come from the offered release's own `readme.txt`.
- **Caching.** It caches for 12 hours in the `waitcast_github_update` site transient, with ETag requests. `uninstall.php` deletes it.
- **Registration.** It is registered outside `is_admin()`, because WordPress also scans from cron.
- **The `releases/latest` consequence.** A release published by hand for an old tag must never be marked latest, which is why `release.yml` sets `make_latest: false` for `workflow_dispatch`.

## Quality gates

These run in CI on every PR and on pushes to `main` and `develop`:
- PHPUnit `unit` suite on PHP 8.3 and 8.4, and the functional suite against a real WordPress and MySQL (`phpunit.functional.xml.dist`). The functional suite runs on the latest WordPress and on **the declared floor**: the `floor` leg reads `Requires at least` from the plugin header, resolves it to that branch's newest patch release and swaps the WordPress test library to the same branch, so moving the floor moves the test. A floor nothing runs is a claim, not a requirement.
- **`PHPUnit (PHP 8.4, reverse order)`** runs both suites with `--order-by=reverse` (#90), as Free Form Certificate does: a test that passes only because an earlier one left a global, an option or a hook behind fails there. Reset what a test changes in `set_up()`, never at the end of the test that changed it. Reproduce with the same command.
- PHPStan level 8, and PHPCS with WPCS and PHPCompatibilityWP.
- ESLint over `assets/js` and Stylelint over `assets/css`.
- **Verify minified assets are up to date**: CI runs `npm run build` and fails when an `assets/**/*.min.*` file changes or appears. Run `npm run build` after editing any file under `assets/css` or `assets/js`, and commit the `.min` and `.map` beside it.
- Vitest over `tests/js`; the JS floor counts every script under `assets/js`.
- `composer validate --strict` and `composer audit --locked`.
- CodeQL over the workflows and the JavaScript.
- Coverage floors. The PHP floor is `COVERAGE_FLOOR_LINES` in `tests.yml`, checked against the merged line coverage of the unit and functional suites (`bin/coverage-merge.php`). The JS floor is `thresholds.lines` in `vitest.config.mjs`, which counts every file in `assets/js`. The rule is the same in the sibling plugins and here: **a floor is the highest of 90%, the measured figure minus 5 points, and its current value.** So it is never below 90%, never more than 5 points behind what is measured, and never lowered — the one exception is an honest re-measure after deleting covered product code, recorded beside the floor. Raise it in the PR that delivers the gain, and only once the measured figure is above it.

Guards that read the code rather than test it:
- `PluginIdentityTest`: the version, the floors and the licence agree everywhere (above).
- `AutoloaderTest`: every class under `src/` sits where the inline autoloader looks.
- `SuppressionTest`: every `phpcs:ignore` or `phpcs:disable` names a sniff and gives a reason after `--`; a `@phpstan-ignore` names an identifier with a reason, and the `-line` forms are refused.
- `UninstallTest`: every option the code writes is listed there and deleted in `uninstall.php`.

Each guard's scan has a self-check that fails when the scan reads nothing, so an empty result never reads as clean.

A browser script under test is loaded so that V8 attributes coverage to its file, never through `new Function()`. A script that exports what it tests (`module.exports` behind a `typeof module` guard) is `require()`d through `createRequire`; one that only runs for its effects is read and run with `vm.runInThisContext()` under its real file name.

Locally:

```bash
composer install && npm ci
vendor/bin/phpunit --testsuite unit
# The functional suite needs MySQL. A cloud session's container has MariaDB with no
# service unit, so `service mariadb start` fails; start it with mysqld_safe and the
# CI credentials (root / root) if it is down:
(nohup mysqld_safe >/dev/null 2>&1 &)
bash bin/install-wp-tests.sh wp_waitcast_tests root root 127.0.0.1 false latest
vendor/bin/phpunit -c phpunit.functional.xml.dist
vendor/bin/phpstan analyse --no-progress
vendor/bin/phpcs
npm run lint
npm run test:coverage
npm run build   # after editing assets/css or assets/js
```

## Translations

`languages/` holds the `.pot`, and per locale the `.po`, `.mo` and `.l10n.php`. After changing a translatable string, run `bin/i18n.sh` (needs GNU gettext): it re-extracts the `.pot`, merges it into each `.po` and recompiles. Translate the new entries in the `.po`, then run it again.

- **Never edit a compiled catalogue by hand**, and never compile one with a tool outside the repository. `msgfmt` writes the `.mo` and `bin/po-to-l10n.php` the `.l10n.php`; a fix that reaches one and not the other depends on which file WordPress loaded.
- **`bin/po-catalogue.php` is the one `.po` reader.** The compiler and the tests both use it, so they cannot disagree about what an entry is. `PoCatalogueTest` exercises the shapes this catalogue does not carry yet (a context, a plural, a fuzzy entry) on a synthetic file.
- **The `.l10n.php` is in `wp i18n make-php`'s shape, byte for byte**, so a catalogue compiled here, saved from Loco or made by WP-CLI is the same file. WP-CLI reads the text domain from the `.po`'s `X-Domain` header; keep it.
- **`TranslationCatalogueAgreementTest`** fails when the three files of a locale disagree, in either direction, or when the `.l10n.php` is not byte for byte what the compiler writes. **`TranslationCoverageTest`** fails when a source string, the header's Description included, has no translation.
- **`languages/readme-pt_BR.txt` is the readme a pt_BR administrator reads.** A PR that changes `readme.txt` updates it in the same PR.

## Code

- Namespace `WaitCast`; no global functions. A class maps to a kebab-case file under `src/`, and `AutoloaderTest` fails when one does not.
- **CSS lives in `assets/css` and JS in `assets/js`, never inline**, each minified by `npm run build` and enqueued as the `.min` build unless `SCRIPT_DEBUG` is on.
- Escape on output; `$wpdb->prepare()` for every query; check a nonce and a capability on every request entry point; sanitize every setting on save.
- **Every option, table, meta key and scheduled event the plugin writes is deleted in `uninstall.php`**, in the same change that adds it; `UninstallTest` fails on an option it was not told about.
- **Personal data is the ticket's name, and it lives 30 days.** A ticket's row is deleted after 30 days; the daily consolidation keeps counts and times per day, location and service, and never a name. A public surface (the panel, the ticket's page) shows the ticket and the desk, and a name only where a panel turns it on, abbreviated.
- **Data lives in the plugin's own tables** (`Database\Schema`, InnoDB). A table change bumps `Schema::REVISION` in the same PR: the migrator applies the schema on `plugins_loaded` when the stored revision is behind, because an update from GitHub runs no activation hook. A configuration table goes through a `Database\TableRepository` subclass, which checks every value against its column; the ticket table through `Queue\Tickets`, never cached.
- **The name is encrypted** by `Privacy\Encryption` (AES-256-GCM) with `WAITCAST_ENCRYPTION_KEY`, falling back to the `secure_auth` salt, and compared by its keyed hash; `WAITCAST_ENCRYPTION_KEY_PREVIOUS` keeps a rotation readable for the 30 days a ticket lives, so a rotation needs no migration, and decryption tries the salt last, so adopting an own key loses nothing (#15). WaitCast → Encryption key (`Admin\SettingsPage`, `manage_options`) reports which of these is in use through `Encryption::keyStatus()`, never a value, and suggests a key made in the browser by `assets/js/admin-key.js`, which no form field carries.
- **Every ticket goes through `Queue\TicketService`**, whatever its source. A state change is a conditional update on the status it leaves (`Tickets::claim()`), which is what keeps two desks from taking the same ticket; never read-then-write a ticket's status.
- **`Queue\DailyJob`** (`waitcast_daily`, 00:15 site time) turns a past day's leftovers into unattended, consolidates every past day still in the table before it deletes anything, deletes tickets past `RETENTION_DAYS`, revokes a device not seen for `Settings::revokeIdle()` days, 1–30, default 7, with `revoked_by` NULL (#78), and deletes a device revoked more than `REVOKED_DAYS` ago (#76); both go through `Model\Devices` (`revokeIdle()`, `purgeRevoked()`), because device authentication reads through the repository's cache and a direct write would leave a revoked token working where an object cache persists, whose date the Devices screen shows on the row.
- **A device (issuer or panel) has no account; its token is its identity** (`Devices\Pairing`, `Devices\DeviceAuth`, #8). A manager creates a pairing; the device claims its 8-character code (10 minutes, spent once, stored as a keyed hash, an address locked out after `Pairing::MAX_FAILURES` wrong codes in an hour) and receives a 256-bit token, stored as its SHA-256. Every device route reads the token from `X-WaitCast-Device` through `DevicesController::device()` and returns `withNext()`, which offers the next token after a day; the replaced one is accepted for `DeviceAuth::GRACE` seconds and only refused afterwards, never a reason to revoke. A token change is a conditional update (`Devices::offer()`, `promote()`). There is no per-request signature, by decision: reconsider it if a device ever records Free Form Certificate attendance.
- **A device's health is written by interval, never per request** (`Devices\DeviceHealth`, #8). `DevicesController::device()` records every authenticated device as seen, through a conditional update that writes `last_seen_at` once per `Settings::seenInterval()` (60–3600 s, `waitcast_settings`); online means seen within twice that. A report holds the app's version, voice, fullscreen and media cache, each field typed by `DeviceHealth::clean()` or null; a new requirement of a device gets a field and a warning there. No address or user agent is stored.
- **The estimate is `Queue\Estimate`, read live** (#11). The people ahead in the ticket's queue (every waiting ticket for a general one; waiting priority and forwarded ones for a priority one) × the larger of the service's and the location's mean service time ÷ the open desks that may call it, at least one. A day's mean counts from `Estimate::MIN_SAMPLE` finished tickets; below that the last earlier day in `waitcast_daily_stats` that had them; with none the estimate is null and the issuer shows nothing rather than guess.
- **The issuer's rules live in `Issuer\Issuer`, not in `TicketService`** (#11), which the console and bookings call with other names. A device issues only for its own location, under a full name (`Issuer::NAME_PATTERN`: two words or more of letters, apostrophes and hyphens), at most `Settings::issueRate()` attempts a minute counted in the `waitcast_issue_<device>` transient; a refused attempt counts too. Its routes (`Rest\IssuerController`) answer only a device of the issuer kind.
- **A device runs at `/waitcast/device/`, a document of its own** (`Devices\Page`, `templates/device.php`, #13). It prints only its own queue of styles and scripts (no `wp_head()`, so no theme), is never cached and holds no data: the token lives in the browser's localStorage, and `assets/js/device.js` pairs, switches to the next token offered, drops the token on a 401 and reports health every 5 minutes. The app of each kind listens for `waitcast:device` on `document` and calls the routes through `window.WaitCast.device.request()`. Bump `Page::REWRITE_REVISION` when the rule changes: an update from GitHub runs no activation hook. Site PWA is optional (`site_pwa_device_api` ≥ `Page::SITE_PWA_API`): with it the page keeps the screen on and enters fullscreen on the first tap.
- **The issuer app is `assets/js/issuer.js`, on the device page** (`templates/issuer.php`, #16). It starts on `waitcast:device` for an issuer and calls the routes through the device controller: `GET issuer` every 30 s, `POST issuer/tickets` with the name checked against `Issuer::NAME_PATTERN` first. Steps 1–3 return to the start after 45 s idle, the ticket after 15 s, and the name leaves the screen the moment the ticket is out. The name keyboard composes accents with the dead keys ´ ~ ^ and keeps the device's keyboard closed. A booking's code (#60) is read on the booking screen from a handheld reader typing into a focused, invisible field, or through `SitePwa.scan()` where `supports( 'scan' )` holds; then the kind step, the service only when no single one is linked, and `POST issuer/booking/ticket`, with no name step. The code and the booked name live in memory only, and leave with the ticket, Back or the idle return.
- **Roles are `Access\Roles`, in Free Form Certificate's pattern** (#20). "WaitCast - Operator" holds `waitcast_call_tickets`; "WaitCast - Manager" adds `waitcast_manage_devices`, `waitcast_manage_content` (#32) and every capability a configuration screen brings. A `manage_options` holder gets every WaitCast capability through `user_has_cap`, so nothing is written onto WordPress's own roles. A role only gains capabilities: bump `Roles::REVISION` when one does, because an update runs no activation hook; taking one away needs a one-shot step of its own. Check the capability, never the role.
- **An operator's desk is `Console\Shift`** (#20). The desk is chosen on the console and holds until the end of that day in the site's timezone: `{desk, day}` in the `waitcast_console_desk` user meta, and the desk's `opened_by` says who holds it. Taking a desk is one conditional update (`Desks::take()`), refused while another operator opened it today; nothing changes desk while a ticket is being served there. The daily job closes a desk opened on an earlier day (`Desks::closeStale()`, #209), and the estimate counts only desks opened today. Which locations an operator may choose from is `Console\OperatorLocations` (#210): location ids in the `waitcast_locations` user meta, set on a location's Desks tab, empty or all deleted meaning every location; `State` lists only those desks and `Shift::choose()` refuses any other with 403. It narrows the console only, never a manager's screens.
- **The console's routes are `Rest\ConsoleController`** (`waitcast/v1/console`, #20): cookie authentication with the REST nonce and `Roles::CALL`, every action at the operator's own desk, a ticket action naming its ticket, and every answer the whole `Console\State`. The console shows the ticket being served with its full name, so the operator confirms whom they called, and every other ticket abbreviated (`Privacy\Names::abbreviate()`, #204); issuing from the console takes a full name under `Issuer::NAME_PATTERN`, as the issuer does. Call again writes `recalled_at` and leaves `called_at`, so the times do not move.
- **The console's screen is `Console\Shortcode`** (`[waitcast_console]`, #22): the template holds nothing about the operator, so a cached page leaks nothing, and the assets load only where an operator sees it. `assets/js/console.js` redraws from each answer, asks again every `poll` seconds while the page is visible, and counts elapsed times on the server's clock (`state.now`). End shift releases the desk, then signs out; inside the app (`AppScreen::inApp()`, the app screen, or a session Site PWA marked `site_pwa`, `Session::APP_MARK`) it only releases the desk, and choosing one sends `app` so `Session::keep()` leaves the sign-in to the app's rule. With Site PWA, `Console\AppScreen` (#66) registers the same markup as the `waitcast-console` app screen (`more`, section `operator`, #136, gated on `waitcast_call_tickets`, contract version 1 only); the app's address is read through `site_pwa_app_prefix` the way Site PWA reads it. Out of sight, a console at a desk asks every 30 s where `SitePwa.supports( 'notify' )` holds, and calls `SitePwa.notify()` (code and service, never a name, tag `waitcast-console`) when a ticket reaches a desk whose queue was empty and that serves nothing (#74); the shortcode fires `site_pwa_device` so the library loads outside the app too.
- **A console session is `Console\Session`** (#24). Choosing a desk stores the day as `waitcast_console` in the session's information, moves the stored session's `expiration` to `Session::dayEnd()` and issues the auth cookie again with the same token, so the REST nonce holds. While the mark is today's, every filter in `Session::FORCED_LOGOUT` (AIOS's `aios_get_last_login_time`) answers empty at `PHP_INT_MAX`, which makes that plugin skip its forced sign-out. A new forced-logout plugin joins that list with its source cited.
- **A panel's poll is `Rest\PanelController`** (#26). Every ticket write stamps `changed_at` (milliseconds) in `Tickets::insert()` and `claim()`, so `Tickets::boardVersion()` is one indexed `MAX()` per location and day; the `ETag` adds the day, the panel's `settings`, the global names setting and the location's name, and a matching `If-None-Match` answers 304. A write to tickets that bypasses those two methods leaves panels stale. `Panel\Config` reads leniently and saves strictly (contrast below 3:1 is refused); `Panel\Board` builds the answer, a name only through `Config::showsName()` and abbreviated.
- **The panel's screen is `assets/js/panel.js` over `templates/panel/`** (#28). A layout is a template file listed by `Panel\Layouts` (`waitcast_panel_layouts`, id => file; `d` always stays as the fallback), printed in a `<template>` on the device page; the script clones the one the configuration names and fills each `data-waitcast-panel` region by replacing the tokens of its text nodes, so a value never lands as markup. `data-waitcast-if` / `-unless` show an element by a token, and `data-waitcast-item` repeats per next ticket. It polls every 2 s with the last `ETag`, marks a new `key` `is-calling` (and fires `waitcast:call`, with the configuration's `repeat`), and shows the `offline` region after `OFFLINE_AFTER` failures. The strings live in the templates, so the script holds none.
- **The panel's voice is `assets/js/panel-voice.js`** (#30). It hears `waitcast:call` and `waitcast:offline` from the panel and nothing else: a chime drawn with Web Audio (no audio file ships; the settings or `waitcast_panel_chime` name a file on this site, any other host refused by `Panel\Voice::chime()`), then the phrase spoken through Site PWA's `SitePwa.speak()`, never `speechSynthesis` directly. The phrases are translatable defaults, replaced by WaitCast → Panels (`call_desk`, `call_alone`, #52) and then by `waitcast_call_phrases`, one with a desk and one without, each kept only with `{{ticket}}` (`Voice::phrase()`); the chime's address comes from the settings, then `waitcast_panel_chime`, and only an address on this site plays (`Voice::local()`). A refused value on the screen keeps the stored one and says why (`add_settings_error`). A panel reads both when it loads its page. A blocked chime or a `denied` voice shows the `data-wc-panel="sound"` button, whose tap plays the waiting call once; offline or a newer call cancels pending repeats. The device's health reports `voice` for a panel from `SitePwa.voice()`, false without the device library. It says `waitcast:speaking` true when a call starts and false when it ends, which the music waits for.
- **A location's content is `Model\ContentItems`** (#32). An item is an image, video or music file from the Media Library (`attachment_id`) or a web page (`url`), never both; with no rule it plays every day on every panel of its location in `position` order. The date range and time window are wall-clock (Category B), weekdays a bitmask on `date( 'w' )`, `panels` a comma list of the location's panels. `Content\Media::check()` holds the epic's format rules against what WordPress read from the file at upload (MIME, `filesize`, the video's `codec`, `length` and frame size): H.264 only, HEVC and an unread codec refused, each refusal naming its rule. WordPress 6.8's getID3 names no codec for an MP4, so `Media::codec()` reads the file again through `wp_read_video_metadata` and keeps its FourCC in the `_waitcast_video_codec` post meta; the fixtures under `tests/fixtures/media` are real files so the codec strings are WordPress's, not a test's. `Content\Schedule::manifest()` gives a panel today's items (date, weekday and panel applied, the time window passed on), each with URL, bytes and a version that changes when the file is replaced; files that no longer pass are left out. `GET panel/content` answers it with an ETag of the manifest; `waitcast/v1/content` is the manager's CRUD and order, behind `waitcast_manage_content`.
- **The panel's content player is `assets/js/panel-content.js`** (#34). The panel hands it the stage in `waitcast:stage` (the `data-waitcast-media` layer over the location's name, and the playlist region unless the configuration hides it). It asks for the manifest every minute with its ETag and keeps the last one in `localStorage`, so a restart without a connection still plays; it downloads one file at a time into Cache Storage (`waitcast-content-v1`, keyed by address plus version) in play order while the total fits `limit`, and deletes what left the manifest. Without Cache Storage (no HTTPS) it plays from the site and nothing offline. Items play in their time window on the site's clock, a video muted to its end, a page live in a sandboxed `iframe`, skipped offline. Music pauses on `waitcast:call` and resumes on `waitcast:speaking` false or after `MUSIC_HOLD`. The device's health takes `cache_bytes` and `pending_items` through `device.report()`, which is how an app of a kind adds a health field.
- **A panel message is `Panel\Messages`** (#88): a title and a short text, plain, in the non-autoloaded `waitcast_panel_messages` option (panel id => message, an expired one dropped on the next write), sent for 1–240 minutes by a holder of `waitcast_manage_content`, checked inside `send()` whoever calls. `Board::view()` carries it with the seconds left on every layout and the ETag carries its id, so it reaches a panel within a poll and leaves on the panel's clock; `panel.js` says `waitcast:message`, on which `panel-content.js` pauses the media and the music and `panel-voice.js` plays the chime once, never the voice. A new message replaces the current one. Another plugin lists and sends through `waitcast_panel_message_panels` and `waitcast_send_panel_message` (`docs/panel-messages.md`, `Messages::API_VERSION`); the content screen's card posts to `admin-post.php` (`Admin\PanelMessagesForm`). Send-now only, by decision.
- **The content screen is `Admin\ContentPage`** (#36), a section of the WaitCast page, gated on `waitcast_manage_content`. The page holds no item: `assets/js/admin-content.js` reads and writes them through `waitcast/v1/content` with the REST nonce, picks files with the Media Library (`wp.media`), and takes its strings from the template. It starts from `ContentPage::data()` (the locations with their panels, the limit, the accepted types); with no location it says so.
- **A ticket is followed at `/waitcast/follow/#<token>`** (`Follow\Page`, `Follow\View`, `Rest\FollowController`, #38). The token is the one `TicketService::issue()` returns, 256 bits stored as its SHA-256, and travels in the fragment, so the server sees it only in the `X-WaitCast-Ticket` header of `GET waitcast/v1/follow`, never in a log or a `Referer`. The route is public, answers only a ticket of today (`Tickets::findByToken()`), and gives an unknown, malformed or old token the same 404. It tells the code, service, state, the people ahead and the estimate, the desk once called and each queue's latest call, never a name; its `ETag` is the board version, so a desk opening refreshes the estimate only at the next ticket change. `assets/js/follow.js` asks every 5 s while visible and vibrates on a new call `key`, through `SitePwa.vibrate()` when the page has the device library. The follow rule is added on `init` at 9, just before the device page's flush at 10, and `Devices\Page::REWRITE_REVISION` covers both rules.
- **The follow QR is `Follow\Qr` and `assets/js/qr.js`** (#40). `WaitCast.qr( text )` returns an `<svg>` built node by node (medium correction, a four-module quiet zone) or null, and a screen without it shows the ticket alone. The issuer clears the QR when it leaves the ticket screen and the console when a new issue starts, so a follow address stays on screen no longer than its ticket.
- **A ticket tied to an account gets push notices** (`Push\Reinforcement`, #68): `waitcast_called` (code and desk) and `waitcast_near` (two or fewer ahead), declared through `site_pwa_push_types` and sent through `site_pwa_push` from `TicketService::callNext()`. They reinforce the panel, never replace it. "Near" is sent once, by a conditional update of `near_sent` that leaves the board version alone; no notice carries a name, because it shows on a locked screen.
- **A device that stops answering is told to its managers** (`Push\DeviceAlert`, #162). `waitcast_device_alert` runs every `DeviceAlert::EVERY` seconds on its own schedule (`waitcast_five_minutes`), added on `init` when missing and cleared on deactivation and uninstall. A device is down after `DeviceAlert::FACTOR` × `Settings::seenInterval()` without a word, and reported only while `OpeningHours::issuing()` holds for its location; one notice down and one back, both with the tag `waitcast-device-<id>`, the reported ones kept in the non-autoloaded `waitcast_device_alerts` option. They go through `site_pwa_push` to the holders of `waitcast_manage_devices` and `manage_options`; the kind `waitcast_device_down` is declared only to a device manager and to the cron (no account), because Site PWA's Preferences list every declared kind to everyone and sends an undeclared one.
- **What the reports read is written by `Reports\Consolidation`** (#206), from the daily job: `waitcast_daily_stats`, `waitcast_hourly_stats` (hour of issue, counted from the day's midnight), `waitcast_operator_stats` (operator, desk and service of every called ticket) and `waitcast_pause_stats` (operator, desk and reason). Every day still in the ticket or pause table is counted again whole, after stale pauses end, so the figures follow a target changed within the 30 days; older days keep theirs. Within target is a call no later than the service's `wait_target` minutes after issue, or `Settings::waitTarget()` where it is 0. The operator tables key on the account id, staff data and never a ticket's name; a deleted account leaves its id.
- **Reports are `Reports\Report` and `Admin\ReportsPage`** (#42, #206), over the figures `Reports\Consolidation` writes, so today never shows until the daily job closes it. Each grouping is one `Report` reader (`rows()`, `hours()`, `operators()`, `desks()`, `pauses()`) and one table in `ReportsPage::table()`, a list of columns each with its screen label, CSV label and kind, so the screen and the CSV print the same table; a share is a fraction (`Report::share()`, null when nothing was measured), printed as a percent. Within target is over the tickets issued, the absent rate over those called; pauses belong to no service, so the service filter skips them, and a deleted account shows as `ReportsPage::operator()`. `Report::filter()` checks whatever the request sends (real `Y-m-d` dates, at most `Report::MAX_DAYS`, ids, one of `Report::GROUPS`); the SQL is built from fixed pieces with every value a placeholder. A mean is the summed seconds over the summed count, never a mean of means. The screen is server-rendered from a GET form, gated on `Roles::VIEW_REPORTS`; the CSV goes through `admin-post.php` with its nonce, separated by `;` with a byte-order mark as Free Form Certificate's, and `ReportsPage::cell()` neutralises a cell that opens like a formula, since names are typed by people.
- **The admin is one page, `admin.php?page=waitcast&section=…`** (`Admin\Menu`, #125): one entry in WordPress's menu, whose mark `assets/css/admin-chrome.css` paints on every admin screen, and a vertical menu of sections by group (Operation, Service, Screens, Settings), each listed only for a holder of its capability; a section asked for without it opens the first one the user may. A section's class keeps its work: `render()` prints it, and where it has them `handle()` runs on the page's `load-` hook and `enqueue()` adds its assets, both for the open section only. A new screen is a section in `Menu::sections()`, never a submenu; a location's parts are tabs at the top of its card, not a second vertical menu.
- **Where operators open the console is `Admin\ConsolePage`** (#127), a section of the Service group gated on `waitcast_manage_locations`. It only reads: the Site PWA app screen (`AppScreen::url()`) where `Devices\Page::sitePwa()` holds, and the published public pages without a password whose content holds the shortcode (`has_shortcode()`, at most `MAX_PAGES`), each with Copy and a QR drawn by `assets/js/admin-console.js`.
- **A management screen is server-rendered and posts back to itself** (`Admin\LocationsPage`, #44). Its forms are handled on the screen's `load-{hook}` action, before anything prints: `process()` checks the capability, then the nonce, and returns where to redirect on success (`&done=` names the message) or null, keeping the errors and what was posted for the render of the same request, so a refused field keeps what was typed. A form that saves several rows saves the valid ones and marks the rest. `bin/i18n.sh` extracts `_x`, `esc_html_x`, `esc_attr_x`, `_n` and `_nx`, and `TranslationCoverageTest` reads context and plural strings too.
- **A location's queues, services and desks are `Admin\LocationStructure`** (#46), the tabs of the same page: each tab saves its rows in one form, a refusal kept under `<kind>.<id>.<column>`, and only rows of the location the form names are written. A delete button inside that form names a form of its own (`form=`), printed after it. The models refuse the deletions that would break today: `Queues::delete()` with services or tickets still waiting in it (a moved service leaves its waiting tickets in the old queue), `Services::delete()` while a desk is narrowed to it or its tickets wait; a desk held today is refused on the screen.
- **Devices are managed at `Admin\DevicesPage`** (#48), gated on `waitcast_manage_devices`, in the same post-back pattern with one exception: a pairing code is rendered on the answer to the post that made it, never through a redirect, because the code is not stored and must not reach an address, a transient or the history. A reload is the browser's "send again?", which costs one more code that expires on its own. The QR of the device address is drawn by `assets/js/admin-devices.js` through `WaitCast.qr()`; a revoked device stays listed, last, until the daily job deletes it `DailyJob::REVOKED_DAYS` after its revocation (#76).
- **A panel's configuration is `Admin\PanelSettings`** (#50), at `?page=waitcast&section=devices&panel=<id>` for an active panel only. It saves through `Config::save()`, so the screen and `PUT devices/{id}/panel` keep one set of rules; `Config::save()` names the refused setting in its error's data (`key`), which is how the form marks the field. An unticked checkbox posts nothing and saves off; no queue ticked means every queue.
- **Documentation travels with the change, in the same PR** (`Admin\Documentation`, #54). WaitCast → Documentation is one partial per topic under `templates/docs/`, listed in `Documentation::topics()`, each naming the screen it documents; a PR that changes what a manager sees or configures updates that topic, with its strings in the pt_BR catalogues, and quotes a field by the label the screen prints. Its Getting started steps are read from the site on each view, never stored. `DocumentationTest` fails when a section of `Admin\Menu` has no topic, a listed topic has no file or a file is not listed; it proves a topic exists, never that it is right. The quick navigation is Free Form Certificate's: a search (`assets/js/admin-docs.js`) and a tree in which `Documentation::tree()` gathers the topics of the page's sections under their menu group; the topics follow the menu's order, and a section's topic wears its menu icon.
- **Bookings are a source of tickets through an action** (`Bookings\Sources`, #56, `docs/bookings.md`). A plugin registers on `waitcast_register_booking_sources` with `Sources::API_VERSION`: its calendars, `resolve()` (null when the scanned text is not its own, a `WP_Error` whose message the issuer shows, or `{ref, name, calendar, day}`) and `attended()`. WaitCast names no producer; a source that throws or answers out of shape is read as "could not be read now" and never breaks the issuer or the desk. A service's `booking_calendar` is `<source>:<calendar>`, saved only from what a source lists or the link already stored. The issuer reads the code again before issuing, so the name and `source_ref` (`<source>:<ref>`) are the source's; a booking with a ticket issued, called or finished today is used, an absent one is not. `TicketService::finish()` tells the source once, because only the call that leaves `called` reaches it.
- **The code the plugin ships from someone else is in `libs/js/`**, named `<library>-<version>.<ext>` with its licence beside it as `<library>-<version>.LICENSE.txt`. Today that is Nayuki's `qrcodegen` 1.8.0, Free Form Certificate's copy byte for byte, so the two plugins audit one file; its path is built from `Qr::QRCODEGEN_VERSION`, so a bump without the renamed file fails loudly. Nothing Dependabot reads names it: `VendoredLibsTest` freezes the directory to its listed files and their SHA-256, and a vulnerability there is noticed by a person.
- **Icons are Free Form Certificate's registry, copied, never required.** `Icons::PATHS` is generated between `// ffc-icons:begin` and `// ffc-icons:end` by `php bin/sync-ffc-icons.php <FFC's includes/core/class-ffc-icons.php>`, never edited by hand; `--check` says whether the copy is stale. A meaning FFC lacks joins FFC's registry first. No emoji, dashicon or one-off SVG in the plugin's markup. WaitCast's own mark is the one exception: `Icons::BRAND`, outside the generated block, is the brand icon's ticket under broadcast waves redrawn in one colour, drawn by `Icons::brand()` on the page title and painted as a mask in WordPress's menu by `assets/css/admin-chrome.css`, whose copy a test holds to `Icons::brandMask()`; it is the product's identity, not a meaning, so it never joins FFC's registry.
- **The settings screen saves through the Settings API** (`register_setting()` on `admin_init`, `options.php`), which checks its nonce and `manage_options`; the sanitizer is `Settings::sanitize()` over the stored values, so a field missing from the post keeps its value.
- **Times are stored as instants** (`BIGINT` Unix UTC seconds from `time()`), rendered with `wp_date()`; a wall-clock value a person picks (opening hours, a schedule window) is stored as `TIME` / `DATE` literally. Free Form Certificate's `CLAUDE.md` "Date / time storage convention" is the reference.
