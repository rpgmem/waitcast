---
paths:
  - "src/access/**"
  - "src/rest/access-controller.php"
  - "src/rest/access-audit-controller.php"
  - "templates/admin/access.php"
  - "assets/js/admin-access.js"
  - "assets/js/console-access.js"
---

# Access control

This file holds the access-control rules; the mechanics are in the docblocks of the classes it names (#469).

## Rules

- **An entry is `Access\Capture`** (#377), fields per issuer in `Access\CaptureSettings`; the console's `Rest\AccessController` (`Roles::REGISTER_ACCESS`) always asks the CPF or RF. `prepare()` checks everything first: a refused field stores nothing and issues no ticket. One visitor per document (keyed hash, unique), every value encrypted.
- **Logs carry ids only, never a name or a document.** Every write to FFC's `ffc_log_external_activity` (entry, lookup, reveal, account, erasure, export) names records by id.
- **Without FFC's identity API, nothing is read out**: Reveal, Create user, the report's CSV answer 503 while `Identity::available()` fails; the console form and `Privacy\Policy`'s access paragraphs appear only while it holds.
- **At most two photos** (`Access\PhotoVersions`, #379; file in `Access\PhotoStore`). `KEEP_PREVIOUS` is fixed by an LGPD decision, never a setting. Every read of the previous photo goes through `PhotoVersions::previous()`, so a missed purge never shows it.
- **An issuer's lookup is `Access\Lookup`**: first name, current photo and `photo_due` only, at most `Lookup::PER_HOUR`, every lookup and refusal logged.
- **Retention is `Access\Retention`** (#378): never above what FFC's log keeps (`AUDIT_FILTER`), checked on save and again in `effective()`; a deleted issuer's entries take `Retention::DEFAULT`.
- **A key rotation outlives the tickets here.** `Encryption::hash()` keys on the current secret only, so after a rotation a returning visitor gets a second record, and old values stay readable only while `WAITCAST_ENCRYPTION_KEY_PREVIOUS` holds, up to `Retention::MAX` days. A change that makes rotation routine re-hashes and re-encrypts the visitors first.
- **Who reads records** (#571): `Roles::VIEW_ACCESS` and `CREATE_ACCESS_USERS` are held by the Auditor (audits without managing) and the WaitCast Administrator (the Manager's capabilities plus these), and given to `manage_options` by `Roles::grant()`, a filter, so nothing is written onto WordPress's roles. Neither role holds `create_users`, by decision, so accounts are made only through the record's button. The list (`Admin\AccessPage`) decrypts only the name; Reveal is `Rest\AccessAuditController`, and `assets/js/admin-access.js` keeps nothing.
- **Accounts**: `Access\AccountLink` keeps only the user id; `Access\AccountCreator` uses the name and e-mail only, never the document or the photo, and links through `Records::linkAccount()`, a conditional update on `user_id IS NULL`. `link: true` finds the account by the record's own e-mail, never an id from the request.
- **Privacy tools are `Access\AccessPersonalData`** (#380), matching by `Capture::EMAIL_CONTEXT` hash or linked account (`Records::visitorsOf()`).
- **The report is `Access\EntryReport`** (#380): counts, never a decrypted name; a site calendar day bucketed by `INTERVAL()` (`Records::entriesPerDay()`), at most `EntryReport::MAX_DAYS`; its CSV is neutralised by `ReportsPage::cell()`.
- **The issuer flow** is `accessSteps()`, `knownSteps()` and `lookUp()` in `assets/js/issuer.js`; the console form is `assets/js/console-access.js`. Before the entry step only the lookup reaches the server; both forget the photo and what was typed once the entry is recorded or abandoned.
