#!/bin/sh
# Quick pre-push gate; GitHub Actions still runs the full suite.
set -eu
cd "$(dirname "$0")/.."
if [ -e .git ]; then
    php scripts/check-privacy.php
fi
php scripts/generate-api-reference.php --check
# One process is intentional: separate runs miss shared ViewFile state left by router tests.
php -d ffi.enable=1 tests/run.php api_reference router view_file
