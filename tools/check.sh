#!/usr/bin/env bash
# Source checks only. Never load the WordPress integration bootstrap here.
set -euo pipefail
cd "$(dirname "$0")/.."

php --version
node --version
git ls-files -z -- '*.php' | xargs -0 -n 1 php -l
git ls-files -z -- '*.js' | xargs -0 -n 1 node --check
COMPOSER_DISABLE_NETWORK=1 composer validate --strict --no-plugins --no-scripts

# Comparing the whole tree also covers initial pushes and shallow clones.
git diff --check "$(git hash-object -t tree /dev/null)" --
git diff --cached --check

git ls-files -z -- 'tools/checks/*.php' | while IFS= read -r -d '' check; do
    php "$check"
done
