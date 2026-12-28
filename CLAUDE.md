# CLAUDE.md

Project conventions for Claude (Anthropic CLI / agent sessions) working on this repository. Sessions inherit nothing across cold starts, so the durable rules live here. The workflow mirrors `rpgmem/site-pwa`, `rpgmem/ffcertificate`, `rpgmem/institutional-email`, `rpgmem/email-signature-generator` and `rpgmem/total-mail-queue`. Where this file is silent, Site PWA's is the reference first, because it has the same shape, and Free Form Certificate's after it.

**Where a section lives.** This file loads in every session. A section that only work on certain files needs can move to `.claude/rules/<topic>.md` with a `paths:` list: Claude Code loads that file when a session reads or edits a matching file, and this file keeps a short pointer that names it. A rule that must be known before code is written anywhere — a prohibition, a rule a push can break, a convention across the code — stays here. A rule file without `paths:` loads in every session like this one, so its text belongs here instead.

**A number in this file is a claim about a value something else owns, and it goes stale in silence.** The PR that changes the value edits the constant, never the paragraph here, and only `ClaudeRulesReferenceTest`'s section names are checked. So state the invariant, not the reading: "the register is compared exactly" survives a change, "the register holds 17 files" does not. Where a count carries the lesson, write it as history, in the past tense, and say what was counted so the next reader can re-measure it. A count that drifts with every edit and carries nothing (a line count, a number of scripts) is deleted, not refreshed. A number that is a decision named beside its constant (`Turnover::DELAY`) is not this case.

**A cross-reference names the section, never numbers it** (`CLAUDE.md` "Quality gates", `` `.claude/rules/panel.md` ``), in the code and in this file alike, so a reordering breaks nothing. `ClaudeRulesReferenceTest` holds every `` `file` "Section" `` reference to a heading that exists.

**A name that encodes a value or a scope goes false when the value or the scope moves, and nothing reports it.** Before choosing a name, ask what would have to change for it to become false. When the answer is a number, a list of screens or a sibling's spelling, the name borrows something it does not own: prefer the role over the value (`--wc-c-caution`, never a colour's name), the family over the screen (`.wc-admin-actions`, not one class per screen that happens to share it), and the thing's own identity over its neighbour's (`.wc-admin-console-actions` and `.wc-admin-printer-actions` took their own screens' names when two sheets declared one bare class, #772). A name that is a stored value (`issuer`, `panel`, a role slug, an option key) does not rename; only what people read follows a rename.

## What this repository ships

**WaitCast** runs a reception's service tickets and its screens from WordPress: a paired **issuer** (a tablet or totem) issues the ticket, a paired **panel** calls it between scheduled media, and a signed-in operator calls the next one from a **console** placed with a shortcode. A panel can also run content only. Every GitHub release attaches the plugin zip (`waitcast-X.Y.Z.zip`) and the local printer bridge's programs for Windows and Linux with their SHA-256 list (`waitcast-bridge-X.Y.Z-…`, #605), which never ship in the zip.

**The design record and the roadmap are issue #1.** Each decision there was closed with the maintainer; a change to one is reopened there before it reaches the code, and the mockups it links are the reference for every screen.

The plugin is independent: it never requires Free Form Certificate or Site PWA. Free Form Certificate is an optional producer of tickets through a hook contract, and Site PWA gives the devices their helpers (fullscreen, screen on, QR, voice) through `site_pwa_device`; without either, WaitCast still works with what the browser gives. The one feature that needs Free Form Certificate is access control (#375), which keeps its audit and its account link there; it is offered only while FFC answers `ffc_identity_api` (`Access\Identity`), and the queue never depends on it.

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
| Operator, Manager, Administrator, Auditor | Operador, Gestor, Administrador, Auditor | The roles; never "atendente" |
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

## Agent tooling — `.claude/skills/` and `.claude/agents/`

Adapted from Free Form Certificate (#725). The `ship` skill runs the steps of "Issues, pull requests and the merge queue" in order, from the issue to the close-out; the `steward` skill holds this repository's conventions for CI failures, conflicts and the merge queue, and is read on every PR event; the `i18n-string` skill covers a translatable string end to end. The agents run on a cheaper model, and the main session delegates only above a threshold: `code-search` (Haiku) sweeps many files and returns the conclusion with its locations; `mechanical-edit` (Sonnet) applies one fully specified change across many files; `pre-push-check` (Sonnet) runs the checks a diff needs and returns only the failures. A lookup whose target is known, an edit of two or three files or a single test run is done inline, because the brief and the round trip cost more than they save. Nothing delegated is trusted unread: read `git diff` after `mechanical-edit` and open the locations `code-search` names before acting on them. A change to encryption, personal data, capabilities, SQL or the schema is never `mechanical-edit` work, however repetitive. `ClaudeRulesReferenceTest` holds every skill and agent to a `name` matching its file, a `description`, an accepted `model`, and a mention here.

## Versioning and CHANGELOG

- **The version** lives in three places, all updated in the same commit:
  - the `Version:` header in `waitcast.php`;
  - `WAITCAST_VERSION`, defined just below it in the same file. `Plugin::VERSION` reads it, and the unit bootstrap reads it from the file's text;
  - `Stable tag` in `readme.txt`.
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
- **The release PR condenses `[Unreleased]` when it needs it, by story and not by PR.** `release.yml` publishes that section verbatim as the GitHub Release notes, so it is what a reader of the release sees.
  - **When to condense.** Two cheap signals say a condense is due:
    - the median bullet is well above the 300-character target;
    - the same heading appears twice, which shows that batches were appended without anyone re-reading the section.
  - **Check that nothing was lost.** After condensing, verify programmatically that every issue that delivered work is still cited. A reference may leave only when it was a precedent quoted in prose.
  - **A large delivery gets its own `####` heading** under `Added`. Its bullets do not restate the context the heading already gives.
  - **A fix to something no release has shipped belongs to its delivery,** not to `Fixed`. Its reference joins the delivery's bullet. `Fixed` holds only fixes to what a release shipped, and ⚠ marks only what breaks something a release shipped.
  - **A published section is a record.** Its Release body cannot be edited by an agent, so an older version's section changes only to correct a fact, never to be condensed.

  The rule comes from Free Form Certificate (#2989), where condensing the 7.0.0 section took 121 bullets down to 27.

## Releases, deploy and updates — `.claude/rules/release-and-deploy.md`

The release steps, the testes deploy and its smoke, and the updater are in `.claude/rules/release-and-deploy.md`. It loads by itself when a session reads or edits a workflow, a CI script, the zip build or `src/update/`; **read it before any release, tag, sync of `develop` or deploy work**, which usually starts from a request rather than from one of those files. Two rules hold before you open it: **an agent never pushes a release tag** — pushing it publishes a production release, so the agent hands the command to the maintainer — and **the `develop → main` PR stays draft until the maintainer confirms the production release**.

## Quality gates

These run in CI on every PR and on pushes to `main` and `develop`:
- PHPUnit `unit` suite on PHP 8.3 and 8.4, and the functional suite against a real WordPress and MySQL (`phpunit.functional.xml.dist`). The functional suite runs on the latest WordPress and on **the declared floor**: the `floor` leg reads `Requires at least` from the plugin header, resolves it to that branch's newest patch release and swaps the WordPress test library to the same branch, so moving the floor moves the test. A floor nothing runs is a claim, not a requirement.
- **`PHPUnit (PHP 8.4, reverse order)`** runs both suites with `--order-by=reverse` (#90), as Free Form Certificate does: a test that passes only because an earlier one left a global, an option or a hook behind fails there. Reset what a test changes in `set_up()`, never at the end of the test that changed it. Reproduce with the same command.
- **`Fresh install (PHP 8.3)`** (#625), Free Form Certificate's `fresh-install` job: a throwaway WordPress on MariaDB, with the plugin **copied** in (`wp plugin uninstall` deletes the plugin's folder, so never run it against a symlinked checkout), is activated into an empty database, seeded and uninstalled, and `.github/scripts/fresh-install-check.php` fails when `Schema::ALL` is not exactly what was created, when a `dbDelta()` replay changes anything, when a `waitcast_` table, option, transient, role, membership, meta key, event or uploads folder found is one `uninstall.php` does not remove, or when any is left after the uninstall. What stays by decision is its `KEPT` list, each with its reason; its plant phase checks every reader sees what it then expects gone.
- **`suite-order.yml` runs both suites with `--order-by=random`** (#540) on every push to `develop`, weekly and on demand, and never on a pull request: it is an **alarm, not a gate**, because a fixed order only shows the dependencies it happens to break. A failure opens an issue carrying the seed; replay it with `vendor/bin/phpunit --order-by=random --random-order-seed=<seed>` (the functional suite with `-c phpunit.functional.xml.dist`), find the pair, and fix the test that reads state it did not set. **A scheduled alarm runs weekly, on Saturday at 04:00 Brasília** (`0 7 * * 6`, #636), an hour nobody is likely to be changing code, so it never lands on someone's work. **Its failures become issues, never fixes:** the alarm opens one per failing test, or comments on the open one, and each is fixed later in its own pull request, one at a time.
- **`mutation.yml` runs Infection and Stryker** (#626) weekly on the alarms' Saturday schedule above and on demand, never on a pull request: an **alarm, not a gate**, with no threshold. Infection mutates `src/` against the functional suite (the unit suite holds the guards, which run no `src/` code), each parallel slot on its own database, because a mutant whose process dies on a missing database counts as killed and a broken set-up reads as a perfect score. Stryker mutates `assets/js` with `stryker.config.mjs`. Both run as a matrix of shards side by side, because one job per tool does not finish in a job's time limit, and a new file under `src/` or `assets/js` joins a shard. The summary names the files with the most surviving mutants, and the run opens one issue with it ("Mutation: surviving mutants on <date>", or a comment on the one still open); as with every alarm, each finding is then fixed in its own pull request, one at a time, and an equivalent mutant is not a gap. Infection stops its initial run at the first line on STDERR, so `infection.json5` sends that run's error log to a file, and the workflow's `WAITCAST_CHILD_STDERR` has `tests/Functional/bootstrap.php` send what the tests' child processes write there (Ghostscript on a damaged PDF) to another; that handle is held by a shutdown closure, because the WordPress test case clears globals and a freed descriptor 2 goes to the database's socket (#802). Locally, the workflow's steps are the recipe, and `npx stryker run`.
- PHPStan level 8, and PHPCS with WPCS and PHPCompatibilityWP.
- ESLint over `assets/js` and Stylelint over `assets/css`.
- **Verify minified assets are up to date**: CI runs `npm run build` and fails when an `assets/**/*.min.*` file changes or appears. Run `npm run build` after editing any file under `assets/css` or `assets/js`, and commit the `.min` and `.map` beside it.
- Vitest over `tests/js`; the JS floor counts every script under `assets/js`.
- `composer validate --strict` and `composer audit --locked`.
- CodeQL over the workflows, the JavaScript and the bridge's Go.
- **`Bridge (Go)`** (#605): gofmt, `go vet` for Linux and Windows, `go test -race` and the floor `BRIDGE_COVERAGE_FLOOR` (the same rule as the others), and the release build of the bridge's programs.
- Coverage floors. The PHP floor is `COVERAGE_FLOOR_LINES` in `tests.yml`, checked against the merged line coverage of the unit and functional suites (`bin/coverage-merge.php`). The JS floor is `thresholds.lines` in `vitest.config.mjs`, which counts every file in `assets/js`. The rule is the same in the sibling plugins and here: **a floor is the highest of 90%, the measured figure minus 5 points, and its current value.** So it is never below 90%, never more than 5 points behind what is measured, and never lowered — the one exception is an honest re-measure after deleting covered product code, recorded beside the floor. Raise it in the PR that delivers the gain, and only once the measured figure is above it.

**A panel is soaked for days in Vitest** (#705). `tests/js/panel-soak.test.js` drives `createPanel` and `createContent` through two simulated days of changing boards, calls, notices, the dark period, drops and failed downloads, and fails when a later day holds more pending timers, elements or listeners on what is still in the page than the first. It asserts every state it meant to reach, so a run that reaches nothing fails. A new state of the panel or a new kind of item joins its generators.

**A test is seen to fail before it is trusted.** A new test is checked against the code it covers: break that line (drop the guard, flip the comparison, change the constant), run the test and see it fail, then restore the code and see it pass. The PR's Tests section says what was broken and which test caught it. When a change touches existing code, break the changed lines the same way, and a test that stays green is fixed in the same PR; the rest of the suite is not rewritten for its own sake. Two judgements keep this honest: a change that alters no behaviour (an equivalent mutant) is not a gap, and a value is pinned as a literal only when the number is a decision someone made (the turnover's 5-minute `Turnover::DELAY`, the devices' 25-second `REQUEST_TIMEOUT`), never to freeze an incidental one.

**The devices and the console are checked in a real browser** (#538). `browser-smoke.yml` installs a throwaway WordPress, fills it with `.github/scripts/screenshots/seed.php`, serves it with PHP's built-in server (`.github/scripts/browser-smoke/router.php` stands in for the rewrite) and runs `.github/scripts/browser-smoke/smoke.mjs` in Chromium: the panel boots, the issuer issues a ticket, its follow page shows it, the console turns its Next list and calls, the panel shows the call, an issuer on a computer finds a local bridge answered by the script and sends it the test paper (#605), two panels of a sync group opened seconds apart show the same slot (#651), and a panel plays a local HLS stream, natively and through hls.js (#652); a page error or a WaitCast REST answer of 400 or more fails it. Vitest proves each script's decisions; this proves the page, the route and the script together. It runs on pull requests, on `develop` and on demand, and is **not** a required check until it has a clean record; making it required is a change to the ruleset and to this paragraph together. A new device screen or console action that a person relies on gets a check there. Locally, with a site seeded and served the same way and axe-core installed beside Playwright: `NODE_PATH=$(npm root -g) node .github/scripts/browser-smoke/smoke.mjs http://127.0.0.1:8890 tokens.json`.

**The same smoke checks accessibility** (#627). On every screen it stops at (the panel, each issuer step it takes, the follow page, the console, the printer panel) it runs axe-core, pinned in the workflow beside Playwright, and fails on a serious or critical finding; minor and moderate ones are printed, so the log is the audit. A device page and the follow page are checked whole; the console only inside its own root, because the theme's page and the admin bar around it are not the plugin's. A finding that must stay joins `ACCEPTED` in `smoke.mjs` with its rule, screen, a part of the element's selector and its reason, and an entry nothing matches fails the run, so the list cannot outlive what it accepts. A new screen the smoke stops at gets the check too. axe-core sees presence, not truth: a passing run says nothing about reading order, focus or what a voice says.

Guards that read the code rather than test it:
- `PluginIdentityTest`: the version, the floors and the licence agree everywhere (above).
- `AutoloaderTest`: every class under `src/` sits where the inline autoloader looks.
- `SuppressionTest`: every `phpcs:ignore` or `phpcs:disable` names a sniff and gives a reason after `--`; a `@phpstan-ignore` names an identifier with a reason, and the `-line` forms are refused.
- `DistributionRootTest`: the root entries that survive `.distignore` are exactly the listed ones, and `bin/build-release-zip.sh` stages the zip outside the checkout; a new root file is either listed or excluded.
- `TemplateLoaderTest`, Free Form Certificate's under the same name (#465): every file under `templates/` is named by a loader, as a path, or through a family built at run time (the panel layouts `panel/<id>.php`, `docs/<topic>`) whose builder's literal must still exist. It sees presence, never truth.
- `AssetHandleUniquenessTest`, Free Form Certificate's under the same name (#774): one file under `assets/` or `libs/` has one handle, and a handle is declared (named with its file) in one class, because WordPress keeps the first registration and ignores the path and dependencies of every later one. A script several screens use is declared by its owner (`Format::registerScript()`, `Panel\Voice::registerScripts()`, `Admin\Toggle::registerScript()`) and enqueued elsewhere by handle. A call whose handle it cannot read fails; its self-check recounts the calls over comment-free code.
- `RequiredNumericInputTest`, Free Form Certificate's under the same name (#783): every admin `type="number"` input carries `required`, or is in `KNOWN_OPTIONAL` with its reason, compared both ways. A cleared number field posts `''`, which `absint()` turns into a 0 nobody chose, so the save handler still reads empty as "not supplied". Two reasons make the attribute a bug: empty is a documented value ("leave it empty for the usual one"), or a script sets `required` while the field's block shows, because a required field in a hidden block blocks its form.
- `ClaudeRulesReferenceTest`, Free Form Certificate's under the same name (#467): every rule file under `.claude/rules/` declares `paths:` whose every glob matches a file, `CLAUDE.md` names every rule file, and every `` `file` "Section" `` reference names a section that file has. It sees presence, never truth.
- `AssertionCoverageTest`, Free Form Certificate's under the same name (#540): every test method verifies something, an assertion other than `assertTrue( true )` or an expectation. Its self-check counts the test methods a second way, so a scan that reads nothing fails.
- `CommentLanguageTest`, Free Form Certificate's under the same name (#723): no comment in a PHP, JS, CSS or Go file, and no i18n source string, carries two distinct Portuguese words; a Portuguese span that is data the sentence operates on goes in quotes or backticks. Its self-check recounts the files with a second traversal and the i18n calls with a regex, so a scan that reads nothing fails.
- `FakeCredentialStandardTest`, Free Form Certificate's under the same name (#723): every literal given to a credential-like key in `tests/`, `.github/scripts/` and the workflows starts with `fake-` (the scan is `tests/Support/FakeCredentialLiterals.php`), so a pasted real secret fails CI. It sees presence, never truth; its self-check recounts the files in scope.
- `UninstallTest`: every option the code writes is listed there and deleted in `uninstall.php`.
- `ScriptPlaceholderTest` (#689): no script fills a translated placeholder by hand (a `.replace()` or `.split()` on `%s`, `%d`, `%1$s`); every one goes through `WaitCast.format()` (`assets/js/format.js`, PHP's `sprintf()` rules), and a script reads it exactly when it is enqueued with `Format::SCRIPT`.
- `AdminRestTest` (#690): no admin script calls `fetch()` itself; every request to `waitcast/v1` goes through `WaitCast.adminRest.request()` (`assets/js/admin-rest.js`), which carries the nonce, JSON and `_locale=user` and always answers `{ ok, status, data }`, and a script reads it exactly when it is enqueued with `Admin\AdminRest::SCRIPT`.
- `ErrorStatusTest` (#691): every `new WP_Error()` under `src/` names its `status`, because WordPress answers one without a status with a 500 and the issuer shows the site's message only below 500; the few that never reach a request (`TableRepository`'s column checks, the updater's) are listed with their reason, both ways. `Rest\Errors::withStatus()` is the net for an error the plugin did not build.
- `ColorRuleTest` (#693): a colour is checked and inked in one place per language, `WaitCast\Color` and `WaitCast.color` (`assets/js/color.js`): no other file writes a hex colour pattern or the WCAG luminance weights, the two sides give the same answers on `tests/fixtures/colors.json`, which Vitest reads too, and a script reads the helper exactly when it is enqueued with `Color::SCRIPT`.
- `DocumentRuleTest` (#795): a CPF or RF is checked in one place per language, `Access\Capture::kind()` and `WaitCast.document` (`assets/js/document.js`): no other file writes the check-digit sum, the two sides give the same answers on `tests/fixtures/document-cases.json`, which Vitest reads too, and a script reads the helper exactly when it is enqueued with `Document::SCRIPT`.
- `TransientCounterTest` (#703): every transient the plugin writes holds a cached answer and is listed with what it holds, both ways. An attempt limit or a single-use key counts through `Security\RateWindow`, which adds and decides in one statement (`INSERT … ON DUPLICATE KEY UPDATE`), because a transient read, incremented and written back lets parallel requests pass a limit together.
- `DeviceClockTest` (#707): no script reads the time of day from the device: no `new Date()` with no argument, no `new Date( Date.now() )` and no `toLocale*String()`, whose zone is the device's; a time on a device is `WaitCast.device.now()` written in the site's zone, and a line that must keep a shape is listed with its reason, both ways. `Date.now()` alone stays, for elapsed time.
- `OnceMarkTest` (#709): every write that sets a `*_sent` flag to 1 names it `= 0` in the same write and returns whether it changed a row, so the caller that acts is the one that claimed it; its self-check finds a write for every `*_sent` column the schema declares.
- `PublicRoutesTest` (#713): every `waitcast/v1` handler whose permission callback is open is named with how it authenticates (pairing code, device token, ticket header), both ways, and refuses an anonymous empty request with a 4xx; its self-check counts the open callbacks in `src/rest/` from the source.
- `DataLayerWpdbTest`, Free Form Certificate's under the same name (#784): every file under `src/` outside the data layer (`src/model/`, `src/database/`) that uses `$wpdb` is listed in `REGISTER` with its reason, both ways, and each reason opens with one of the kinds in `KINDS`: `table-owner`, `cross-table` or `wordpress-table`. A new query goes to the module's repository; a file is listed only for one of those reasons, never as debt. A use is `$wpdb->` in code, interpolation included; its self-check is the exact register plus a `scandir()` recount of `src/`.
- **The stylesheet guards**, Free Form Certificate's under this plugin's prefix and with its test names (#460). They read `assets/css` through one parser, `tests/Support/CssSelectors.php`, a copy of Free Form Certificate's; the sheets, the order they are enqueued in and the admin's dark block are `tests/Support/CssPalette.php`, where a new sheet is listed.
  - `AdminPageScopeTest` (#771): the admin's one `div.wrap` carries `wc-admin-page`, the anchor for a rule that holds on every screen, and `wc-page-<section>`, the open section's (a tab names itself), the anchor for a rule that belongs to one screen; `MenuTest` renders every section and finds its class. A rule anchors at the level its scope actually is.
  - `CssNamespaceAnchorTest`: every selector names something of the plugin's (`wc-`, `wc_` or `waitcast` as a class, an id or an attribute value), because the console is a guest in the theme's page and the admin in WordPress's. `:root` declares nothing but `--wc-*` properties; `ALLOWED` names the device and follow pages' `html`, which are documents of their own.
  - `ClassNamingIdiomTest` (#773): a class a sheet names is a state (`is-` / `has-`, unprefixed, always compounded with a class of ours), ours (`wc-`, the `waitcast-` page roots), or markup somebody else prints, listed with its reason (`wp-*`, `site-pwa-*`, `screen-reader-text`, `widefat`, …) as a ratchet both ways. A variant the data dictates and an element of a component take `wc-`.
  - `StylesheetOwnershipTest` (#772): a class declared **bare** (`.wc-x`, no ancestor and no second class) in two sheets needs a `wp_enqueue_style()` dependency edge between them, direct or transitive, or the winner is enqueue order and the result a merge of both rules. The fix for a collision is a name of the module's own (the admin's `wc-admin-console-actions`); a shared base is an edge (`device.css` under `issuer.css` and `panel.css`); a copy under each page's root is not bare and is not counted. The graph it reads from the calls must equal `CssPalette::SHEETS`.
  - `CssTokenReferenceTest` (#312): a colour literal lives only in a `--wc-*` property's value, and every `var(--wc-*)` without a fallback is declared by the sheet or one it is enqueued after. A sheet in core's screens with no WaitCast wrapper (the media modal) declares its tokens on `:root`.
  - `DarkModeCssTest` (#312): the admin's dark block redefines every light colour and colours only; every rule that paints text on an opaque ground, or declares both halves of a `TOKEN_PAIRS` entry (the emergency levels), meets 4.5:1 in each theme.
  - `ForcedColorsContourTest`: every button and badge whose only edge is its background has an `@media (forced-colors: active)` rule giving it a border (`ButtonText` for what is clicked, `CanvasText` for what is read), because the system drops the background there.
  - `HiddenDisplayTest` (#558): each page's root class hides `[hidden]` with `!important` (`.waitcast-admin`, `-device`, `-console`, `-follow`), and every template is mapped to one, because a class that sets `display` outranks the browser's own rule for `hidden`.
  - `InlineStyleTest`: every `style=`, `<style>`, `wp_add_inline_style()` and script style assignment under `src/`, `bin/`, `templates/` and `assets/js/` is frozen per file with its reason, both ways (the scan is `tests/Support/InlineStyles.php`).

Each guard's scan has a self-check that fails when the scan reads nothing, so an empty result never reads as clean.

**The contract with Free Form Certificate is checked with both plugins running** (rpgmem/ffcertificate#3290). Both sides answer the hooks defensively (the `ffc` booking source, the panel-message filters, `ffc_resolve_identity_user`, `ffc_log_external_activity`, the audience agenda, the holidays, Dark Mode), so a rename on either side breaks the other in silence, and no test here loads Free Form Certificate. `ffc-integration.yml` installs a throwaway WordPress with this checkout beside Free Form Certificate's `develop` and runs that repository's `.github/scripts/waitcast-integration-check.php --write`, which asks this plugin's own classes what Free Form Certificate gave them; it then checks `src/icons.php` against Free Form Certificate's registry with `bin/sync-ffc-icons.php --check`. The check belongs to the consumer, which knows what it registers, and Free Form Certificate's `waitcast-integration.yml` runs the same file against this repository's `develop`; the inventory of contract points is in its `.claude/rules/waitcast-contract.md`. It runs on pull requests, on `develop`, daily and on demand, and is **not** a required check: a red run can be the other repository. While the script is not on that ref, the step says so and passes. A change that renames a hook, a class or a key the script reads turns it red, which is the point: keep the old shape working until Free Form Certificate ships.

A browser script under test is loaded so that V8 attributes coverage to its file, never through `new Function()`. A script that exports what it tests (`module.exports` behind a `typeof module` guard) is `require()`d through `createRequire`; one that only runs for its effects is read and run with `vm.runInThisContext()` under its real file name.

**The full suites run in CI, not locally.** Before a push, run the tests you touched (`--filter`), the guards the touched paths name, PHPStan and PHPCS on the touched files, and the JS tests and lints when a script or a sheet changed. CI runs every suite in its declared order and reversed, and gates the merge, so a whole local run adds minutes and no evidence; run one only to reproduce a failure CI reported, with the same command. The commands, locally:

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

- **The committed catalogues are what `bin/i18n.sh` writes, byte for byte** (#785). The script sorts in the C locale and keeps the `.pot`'s creation date when no string changed, so a second run leaves the tree clean; the `Catalogues (bin/i18n.sh)` job in the Lint workflow runs it and fails on any difference. So never edit the `.pot` or a `.po` entry's position by hand: write the translation in the `.po` and run the script, or the next run reorders thousands of lines.
- **Never edit a compiled catalogue by hand**, and never compile one with a tool outside the repository. `msgfmt` writes the `.mo` and `bin/po-to-l10n.php` the `.l10n.php`; a fix that reaches one and not the other depends on which file WordPress loaded.
- **`bin/po-catalogue.php` is the one `.po` reader.** The compiler and the tests both use it, so they cannot disagree about what an entry is. `PoCatalogueTest` exercises the shapes this catalogue does not carry yet (a context, a plural, a fuzzy entry) on a synthetic file.
- **The `.l10n.php` is in `wp i18n make-php`'s shape, byte for byte**, so a catalogue compiled here, saved from Loco or made by WP-CLI is the same file. WP-CLI reads the text domain from the `.po`'s `X-Domain` header; keep it.
- **`TranslationCatalogueAgreementTest`** fails when the three files of a locale disagree, in either direction, or when the `.l10n.php` is not byte for byte what the compiler writes. **`TranslationSourceCoverageTest`** fails when a source string, the header's Description included, has no translation.
- **`languages/readme-pt_BR.txt` is the readme a pt_BR administrator reads.** A PR that changes `readme.txt` updates it in the same PR. It carries no header block (`Stable tag`, `Tested up to` and the floors), as in the sibling plugins: the updater reads those from `readme.txt` alone, so a copy here would only be one more place to keep in step.

## Code

- Namespace `WaitCast`; no global functions. A class maps to a kebab-case file under `src/`, in the folder of its namespace, and `AutoloaderTest` fails when one does not. **One declaration per file, no short class name twice, no hand-written `require` of a `src/` file** (`FileNamingTest`, #754): a name says what it is (`DevicePage`, `FollowPage`), never only its kind of thing. `Access\Capture` keeps its name because Free Form Certificate's integration check reads it. A template partial lives in a `partials/` folder beside the templates that include it (`templates/panel/partials/`, `templates/admin/partials/`).
- **CSS lives in `assets/css` and JS in `assets/js`, never inline**, each minified by `npm run build` and enqueued as the `.min` build unless `SCRIPT_DEBUG` is on.
- Escape on output; `$wpdb->prepare()` for every query; check a nonce and a capability on every request entry point; sanitize every setting on save.
- **Every option, table, meta key and scheduled event the plugin writes is deleted in `uninstall.php`**, in the same change that adds it; `UninstallTest` fails on an option it was not told about.
- **Personal data is the ticket's name, and it lives 30 days.** A ticket's row is deleted after 30 days; the daily consolidation keeps counts and times per day, location and service, and never a name. A public surface (the panel, the ticket's page) shows the ticket and the desk, and a name only where a panel turns it on, abbreviated.
- **Data lives in the plugin's own tables** (`Database\Schema`, InnoDB). A table change bumps `Schema::REVISION` in the same PR: the migrator applies the schema on `plugins_loaded` when the stored revision is behind, because an update from GitHub runs no activation hook. A configuration table goes through a `Database\TableRepository` subclass, which checks every value against its column; the ticket table through `Queue\Tickets`, never cached. A query outside `src/model/` and `src/database/` is the exception `DataLayerWpdbTest` lists with its reason; a new one goes to the module's repository.
- **The name is encrypted** by `Privacy\Encryption` (AES-256-GCM) and compared by its keyed hash (#15). `WAITCAST_ENCRYPTION_KEY_PREVIOUS` keeps a rotation readable while a ticket lives, so a rotation needs no migration, and the salt is tried last, so adopting an own key loses nothing. The Privacy settings report which key is in use through `Encryption::keyStatus()`, never a value, and the suggested key is made in the browser (`assets/js/admin-key.js`), never in a form field.
- **Every ticket goes through `Queue\TicketService`**, whatever its source. A state change is a conditional update on the status it leaves (`Tickets::claim()`), which is what keeps two desks from taking the same ticket; never read-then-write a ticket's status.
- **A location's day is decided in one place, `Model\LocationDay`** (#348). Everything that asks "today" for a location (ticket day and numbering, the console, desks, pauses, the panel, the follow page, the estimate) asks it, and never subtracts a day of seconds; opening hours, closed days and content schedules stay on the calendar date. The daily job leaves a location still before its turnover for the next night (`held()`, `closedSql()`).
- **Roles are `Access\Roles`, in Free Form Certificate's pattern** (#20, #326). A `manage_options` holder gets every WaitCast capability through `user_has_cap`, so nothing is written onto WordPress's own roles. A role only gains capabilities: bump `Roles::REVISION` when one does, because an update runs no activation hook; taking one away needs a one-shot step. Check the capability, never the role. An integration's leaked Application Password can never send an emergency: only "WaitCast - Integration - Emergencies" holds `waitcast_send_emergency`.
- **The routes a service may rely on are `docs/api.md`**, held to what is registered by `IntegrationApiTest`: a stable route only gains fields, and a change to one updates that file in the same PR. `Rest\AlertsController` is a thin adapter over `Messages::send()` and `Emergency::sendTo()`, under the capabilities the Alerts section uses. No webhooks, by decision: a service polls `GET devices`.
- **Devices talk to the site over HTTPS only** (#219, `Devices\Transport`). Pairing and every device route go through `DevicesController::pair()` / `device()`, which refuse an insecure request with 426 before reading the token, never 401, because a device drops its token on a 401. A new device route calls `device()`, never `DeviceAuth` directly. `waitcast_devices_require_https` turns it off, by default only in a `local` environment; `TransportTest` takes the functional bootstrap's opt-out off again.
- **Documentation travels with the change, in the same PR** (`Admin\Documentation`, #54). A PR that changes what a manager sees or configures updates its topic under `templates/docs/` (listed in `Documentation::topics()`), with its strings in the pt_BR catalogues, quoting a field by the label the screen prints. `DocumentationTest` fails when a section of `Admin\Menu` has no topic or a topic has no file; it proves a topic exists, never that it is right.
- **The code the plugin ships from someone else is in `libs/js/`**, named `<library>-<version>.<ext>` with its licence beside it, minified (upstream's own minified build, or minified here with terser when upstream publishes none, as qrcodegen is, #804), Free Form Certificate's copy byte for byte so the two plugins audit one file (qrcodegen), or the upstream build byte for byte (hls.js's light build). Each version is declared in the main plugin file (`WAITCAST_<LIBRARY>_VERSION`, with its upstream and licence, as Free Form Certificate lists its own, #805), and its path is built from the class constant that reads it (`Qr::QRCODEGEN_VERSION`, `Streams::HLS_VERSION`), so a bump without the renamed file fails loudly. Nothing Dependabot reads names it: `VendoredBundleInventoryTest` freezes the directory to its files and their SHA-256, and a vulnerability there is noticed by a person.
- **Icons are Free Form Certificate's registry, copied, never required.** `Icons::PATHS` is generated by `php bin/sync-ffc-icons.php <FFC's class-ffc-icons.php>` between its markers, never edited by hand (`--check` says whether it is stale); a meaning FFC lacks joins FFC's registry first. No emoji, dashicon or one-off SVG. The one exception is WaitCast's own mark, `Icons::BRAND`, outside the generated block: it is the product's identity, not a meaning, so it never joins FFC's registry.
- **The settings screen saves through the Settings API** (`register_setting()` on `admin_init`, `options.php`), which checks its nonce and `manage_options`; the sanitizer is `Settings::sanitize()` over the stored values, so a field missing from the post keeps its value.
- **An on/off setting is a toggle** (#356): Free Form Certificate's switch, a native checkbox inside `<label class="wc-toggle">` with a `wc-toggle-track` span and the label in `wc-toggle-label`, so it posts with its form and works without a script. A checkbox that picks items, filters or acknowledges stays a checkbox, named with its reason in `AdminToggleTest::NOT_A_SETTING`. A row that only matters while a toggle is on carries `data-wc-shown-by` (`assets/js/admin-toggle.js`, declared once as `Admin\Toggle::SCRIPT`); a hidden field still posts.
- **Times are stored as instants** (`BIGINT` Unix UTC seconds from `time()`), rendered with `wp_date()`; a wall-clock value a person picks (opening hours, a schedule window) is stored as `TIME` / `DATE` literally. Free Form Certificate's date and time storage convention, in its `CLAUDE.md`, is the reference. A weekday is 0 to 6 with Sunday = 0 (`wp_date( 'w' )`, `getDay()`), as there; never `'N'`, which agrees on six days and fails only on Sundays (#623).

### Module rules — `.claude/rules/`

Each module's rules load by themselves when a session reads or edits a file of that module; **read the file before working on the module from anywhere else**.

- `.claude/rules/devices.md` — Pairing, the device page, the issuer and booking sources.
- `.claude/rules/access.md` — Access entries, visitors, photos, the audit screen and its report.
- `.claude/rules/panel.md` — The panel's poll, screen, voice, content player, messages, emergencies, diagnostics, sound tests and weather.
- `.claude/rules/queue-and-console.md` — Closing the day, the daily job, the estimate, desks and shifts, the console, the follow page, the survey and pushes.
- `.claude/rules/bridge.md` — The local printer bridge in `bridge/` (Go), its API, CI job and release assets.
- `.claude/rules/admin.md` — The admin page and its sections, the post-back pattern, ordering, call order, devices, panel settings, content and reports.
