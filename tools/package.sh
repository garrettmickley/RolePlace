#!/usr/bin/env bash
# Package committed files only. Pass the tag on release builds.
set -euo pipefail
cd "$(dirname "$0")/.."
export TZ=UTC
commit=$(git rev-parse HEAD)
header=$(git show "$commit:roleplace-alpha.php")
version=$(printf '%s\n' "$header" | sed -n 's/^ \* Version: //p')
if [[ ! "$version" =~ ^[0-9]+\.[0-9]+\.[0-9]+(-beta\.[0-9]+)?$ ]] ||
   ! grep -Fqx "define( 'ROLEPLACE_VERSION', '$version' );" <<< "$header" ||
   ! grep -Fqx ' * Update URI: https://github.com/garrettmickley/RolePlace' <<< "$header" ||
   [[ $# -gt 0 && "$1" != "v$version" ]]; then
    echo "Check the RolePlace header, version constant and release tag." >&2
    exit 1
fi

files=(roleplace-alpha.php LICENSE README.md assets/blocks.js assets/roleplace.css)
while IFS= read -r file; do
    if [[ "$file" =~ ^includes/class-roleplace-[a-z-]+\.php$ ]]; then
        files+=("$file")
    fi
done < <(git ls-tree -r --name-only "$commit" -- includes)
mkdir -p dist
cd dist
git -C .. archive --format=zip -0 --prefix=RolePlace_Alpha/ "$commit" -- "${files[@]}" > roleplace.zip
unzip -tq roleplace.zip
unzip -Z1 roleplace.zip | grep -Fx 'RolePlace_Alpha/includes/class-roleplace-updates.php'
shasum -a 256 roleplace.zip | tee roleplace.zip.sha256
