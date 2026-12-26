#!/usr/bin/env bash
#
# Refresh the translation catalogues after changing a translatable string.
#
#   bin/i18n.sh
#
# 1. Extracts every string from the PHP sources into languages/*.pot.
# 2. Merges the .pot into each .po, keeping the translations already there.
# 3. Compiles each .po into the .mo and the .l10n.php WordPress reads.
#
# Translate the new or changed entries in the .po files, then run it again
# to recompile. Needs GNU gettext (xgettext, msgmerge, msgfmt).
#
# The output is what the repository commits, byte for byte (#785): the file
# list is sorted in the C locale, so the order does not depend on the
# machine, and the creation date is kept when nothing else in the .pot
# changed, so a run with no new string leaves the tree clean. The Lint
# workflow runs it and fails on any difference.

set -euo pipefail
export LC_ALL=C

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root"

pot="languages/waitcast.pot"
previous=""
[ -f "$pot" ] && previous=$(cat "$pot")
version=$(grep -m1 -E 'Version:' waitcast.php | sed -E 's/.*Version:[[:space:]]*//')

xgettext --force-po --language=PHP --from-code=UTF-8 --sort-by-file --no-wrap \
	--keyword=__ --keyword=_e --keyword=esc_html__ --keyword=esc_html_e \
	--keyword=esc_attr__ --keyword=esc_attr_e --keyword=_x:1,2c --keyword=_ex:1,2c \
	--keyword=esc_html_x:1,2c --keyword=esc_attr_x:1,2c --keyword=_n:1,2 --keyword=_nx:1,2,4c --keyword=_n_noop:1,2 --keyword=_nx_noop:1,2,3c \
	--add-comments=translators: \
	--package-name="WaitCast" --package-version="$version" \
	--msgid-bugs-address="https://github.com/rpgmem/waitcast/issues" \
	-o "$pot" waitcast.php $(find src $( [ -d templates ] && echo templates ) -name "*.php" | sort)

# xgettext leaves the charset as a placeholder; the sources are UTF-8.
sed -i 's/charset=CHARSET/charset=UTF-8/' "$pot"

# The plugin header's description is translated by WordPress on the Plugins
# screen, but it is not a __() call, so xgettext cannot see it.
description=$(grep -m1 -E 'Description:' waitcast.php | sed -E 's/.*Description:[[:space:]]*//')
printf '\n#. Plugin header: Description\nmsgid "%s"\nmsgstr ""\n' "$description" >>"$pot"

# A run that changed no string keeps the date the .pot already carries.
if [ -n "$previous" ] && [ "$(grep -v '^"POT-Creation-Date:' "$pot")" = "$(printf '%s\n' "$previous" | grep -v '^"POT-Creation-Date:')" ]; then
	printf '%s\n' "$previous" >"$pot"
fi

shopt -s nullglob
for po in languages/*.po; do
	msgmerge --quiet --update --backup=none --no-wrap --no-fuzzy-matching "$po" "$pot"
	msgfmt --check -o "${po%.po}.mo" "$po"
	php bin/po-to-l10n.php "$po" >/dev/null
done

echo "Catalogues refreshed."
