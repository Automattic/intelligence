#!/usr/bin/env bash
set -euo pipefail

ROOT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
BUILD_ROOT="${ROOT_DIR}/build"
PACKAGE_DIR="${BUILD_ROOT}/intelligence"
ZIP_PATH="${BUILD_ROOT}/intelligence.zip"

cd "${ROOT_DIR}"

composer install --no-dev --prefer-dist --classmap-authoritative --no-interaction

php -r 'require "vendor/autoload.php"; exit(class_exists("Automattic\\PhpMcpClient\\Client\\McpClient") ? 0 : 1);'

rm -rf "${PACKAGE_DIR}" "${ZIP_PATH}"
mkdir -p "${PACKAGE_DIR}"

git archive HEAD | tar -x -C "${PACKAGE_DIR}"
cp -R vendor "${PACKAGE_DIR}/vendor"

(
	cd "${BUILD_ROOT}"
	zip -qr "${ZIP_PATH}" intelligence
)

echo "Built ${ZIP_PATH}"
