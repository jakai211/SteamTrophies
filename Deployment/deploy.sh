#!/bin/bash
set -euo pipefail
exec php "$(dirname -- "$0")/command.php" deploy "$@"
