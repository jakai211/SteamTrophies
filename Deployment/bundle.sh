#!/bin/bash
set -euo pipefail

DIR="$(cd "$(dirname -- "$0")" && pwd)"

echo "Starting bundle upload..."

if OUTPUT=$(php "$DIR/command.php" bundle "$@"); then
    echo "$OUTPUT"
    echo "[PASS] Bundle uploaded successfully."
else
    echo "[FAIL] Bundle upload failed."
    exit 1
fi

ROLE="$2"

VERSION=$(echo "$OUTPUT" | awk '/^Published / {print $3}')

if [[ ! "$VERSION" =~ ^[0-9]+\.[0-9]+\.[0-9]+$ ]]; then
    echo "[FAIL] Could not determine bundle version."
    exit 1
fi

echo "Automatically deploying $ROLE $VERSION to QA..."

if "$DIR/deploy.sh" qa "$ROLE" "$VERSION"; then
    echo "[PASS] Automatic QA deployment successful."
    echo "========================================"
    echo "Role: $ROLE"
    echo "Version: $VERSION"
    echo "Bundle Upload: PASS"
    echo "QA Deployment: PASS"
    echo "========================================"
else
    echo "[FAIL] Automatic QA deployment failed."
    echo "Bundle $VERSION is still saved."
    echo "Retry: ./deploy.sh qa $ROLE $VERSION"
    exit 1
fi
