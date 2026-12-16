#!/bin/sh
# Build and push the published image: ghcr.io/sberry999/wavelog-dxqso-sync:<tag> (+latest),
# for amd64 and arm64.
#
#   DXQSO_VENDOR_TOKEN_FILE=/path/to/token.txt scripts/build-image.sh 3.2.6-dxqso.1 [builder]
#
# The tag starts with the Wavelog version the image is built on. The token file holds the
# Wavelog vendor token on its own; it is never written into this repository.
set -eu

TAG="${1:?usage: $0 <wavelog-version>-dxqso.<n> [buildx builder]}"
BUILDER="${2:-}"
TOKEN_FILE="${DXQSO_VENDOR_TOKEN_FILE:?set DXQSO_VENDOR_TOKEN_FILE to a file holding the vendor token}"
REPO="$(cd "$(dirname "$0")/.." && pwd)"
IMAGE=ghcr.io/sberry999/wavelog-dxqso-sync
WAVELOG_VERSION="${TAG%%-dxqso*}"

if [ -n "$(git -C "$REPO" status --porcelain)" ]; then
	echo "Uncommitted changes in $REPO: commit them first (the image is built from HEAD)." >&2
	exit 1
fi
TOKEN="$(tr -d ' \n\r' < "$TOKEN_FILE")"
case "$TOKEN" in ey*) ;; *) echo "$TOKEN_FILE does not hold a vendor token." >&2; exit 1 ;; esac

BUILD="$(mktemp -d)"
trap 'rm -rf "$BUILD"' EXIT INT TERM
git -C "$REPO" archive HEAD | tar -x -C "$BUILD"

docker buildx build ${BUILDER:+--builder "$BUILDER"} --platform linux/amd64,linux/arm64 \
	--build-arg WAVELOG_VERSION="$WAVELOG_VERSION" \
	--build-arg DXQSO_VENDOR_TOKEN="$TOKEN" \
	--label org.opencontainers.image.revision="$(git -C "$REPO" rev-parse HEAD)" \
	-t "$IMAGE:$TAG" -t "$IMAGE:latest" --push "$BUILD"

echo "Pushed $IMAGE:$TAG and $IMAGE:latest (Wavelog $WAVELOG_VERSION) from $(git -C "$REPO" rev-parse --short HEAD)."
