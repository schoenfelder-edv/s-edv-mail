#!/usr/bin/env bash
#
# Mail by Schönfelder EDV
# Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de
#
# Refreshes the translation template, updates and compiles all catalogues
# and packs the installable zip into dist/, once with the version in its name
# and once as s-edv-mail.zip for the permanent download link.
# Needs gettext (xgettext, msgmerge, msgfmt), git, rsync and zip.

set -euo pipefail

cd "$(dirname "$0")/.."
slug="s-edv-mail"
version="$(sed -n 's/^ \* Version: *//p' "$slug.php" | tr -d '[:space:]')"
template="languages/$slug.pot"

# Translation template
find . -name '*.php' -not -path './dist/*' -not -path './tests/*' -not -path './vendor/*' | sort | xgettext \
    --files-from=- --language=PHP --from-code=UTF-8 --add-comments=translators: \
    --keyword=__ --keyword=_e --keyword=esc_html__ --keyword=esc_html_e \
    --keyword=esc_attr__ --keyword=esc_attr_e --keyword=_n:1,2 \
    --package-name="Mail by Schönfelder EDV" --package-version="$version" \
    --msgid-bugs-address="https://github.com/schoenfelder-edv/$slug/issues" \
    --copyright-holder="Schönfelder EDV" --no-wrap --sort-by-file \
    --output="$template"
description="$(sed -n 's/^ \* Description: *//p' "$slug.php")"
printf '\n#. Description of the plugin in the plugin list.\nmsgid "%s"\nmsgstr ""\n' "$description" >> "$template"
sed -i.bak \
    -e '1s/.*/# Mail by Schönfelder EDV. Entwicklung: Schönfelder EDV, Marcel Schönfelder, Dresden, schoenfelder-edv.de/' \
    -e '/^# FIRST AUTHOR/d' -e '/^#, fuzzy$/d' \
    -e "s/Copyright (C) YEAR/Copyright (C) $(date +%Y)/" \
    -e '/^"PO-Revision-Date: /d' -e '/^"Last-Translator: /d' -e '/^"Language-Team: /d' -e '/^"Plural-Forms: /d' \
    "$template"
rm -f "$template.bak"

# Catalogues
for catalogue in languages/*.po; do
    msgmerge --quiet --update --backup=none --no-fuzzy-matching --no-wrap "$catalogue" "$template"
    # msgmerge keeps the former version in the header.
    sed -i.bak "s/^\(\"Project-Id-Version: Mail by Schönfelder EDV\) [0-9.]*/\1 $version/" "$catalogue"
    rm -f "$catalogue.bak"
done
for catalogue in languages/*.po; do
    msgfmt --check --output-file="${catalogue%.po}.mo" "$catalogue"
done

# Installable package: only the paths named here go into it, and of those only the files
# that belong to the repository. Without a new file the plugin would not start, so it has to be added first.
paths=("$slug.php" uninstall.php readme.txt LICENSE admin assets includes languages)
missing="$(git ls-files --others --exclude-standard -- "${paths[@]}")"
if [ -n "$missing" ]; then
    printf 'Add these files with git add first:\n%s\n' "$missing" >&2
    exit 1
fi
rm -rf dist
mkdir -p "dist/$slug"
git ls-files -- "${paths[@]}" \
    | rsync -a --files-from=- . "dist/$slug/"
(cd dist && COPYFILE_DISABLE=1 zip -rqX "$slug-$version.zip" "$slug")
rm -rf "dist/$slug"

# Same package under a fixed name: the download link
# releases/latest/download/s-edv-mail.zip stays valid across versions.
# Attach both files to every release.
cp "dist/$slug-$version.zip" "dist/$slug.zip"
echo "dist/$slug-$version.zip"
echo "dist/$slug.zip"
