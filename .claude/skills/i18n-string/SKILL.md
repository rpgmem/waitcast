---
name: i18n-string
description: Add, change or remove a translatable string in this plugin — the English source call, the .pot and pt_BR .po entries, the compiled catalogues and the translation guards. Use whenever a diff touches __(), _e(), esc_html__(), _x(), _n() or a script's localized strings.
---

# Changing a translatable string

The rules behind this are in `CLAUDE.md` "Language" and `CLAUDE.md` "Translations".

## 1. The source string

- English, in the source call, with the text domain `waitcast`. A string the code cannot read as a literal (built at run time) is not extracted; keep every user-facing string a literal.
- An apostrophe inside a single-quoted PHP literal is escaped: `'Point your phone\'s camera'`. Run `php -l` on the file after editing, because a wrong escape breaks the file, not the catalogue.
- Use `_x()` with a context when the same English word needs two translations, and `_n()` for a count.
- Add a `/* translators: */` comment above a call with placeholders, naming what each one is.

## 2. The catalogues

Run `bash bin/i18n.sh` (needs GNU gettext). It re-extracts `languages/waitcast.pot`, merges it into each `.po` keeping the translations already there, and recompiles the `.mo` and the `.l10n.php`. Then translate the new or changed entries in `languages/waitcast-pt_BR.po` and run it again to recompile.

- An empty `msgstr` in the `.po` leaves pt_BR rendering the English; the new entries are the ones the merge added with no translation, or marked `#, fuzzy` when the English changed (a fuzzy entry is not compiled: translate it and delete the flag).
- Never edit the `.mo` or the `.l10n.php` by hand: a fix that reaches one and not the other depends on which file WordPress loaded.

## 3. pt_BR wording

- Write natural Brazilian Portuguese for an operator in a public school network, not a word-for-word copy of the English.
- Use the pt_BR term `CLAUDE.md` "Glossary" gives for each thing; a term it does not list is chosen with the maintainer and added there.
- *Configurações* for "Settings". A path a reader is sent to ("Settings → Tab") names the tab exactly as translated.

## 4. Prove it

```
vendor/bin/phpunit --filter 'TranslationCatalogueAgreement|CommentLanguage|TranslationSourceCoverage'
```
