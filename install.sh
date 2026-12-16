#!/bin/sh
# Install the DxQSO Sync add-on into a Wavelog folder.
#
#   ./install.sh /path/to/wavelog
#
# Copies the add-on's files into Wavelog and applies patches/wavelog-core-hooks.patch, the small
# change to three Wavelog files that lets the add-on hear when a QSO is added, edited or deleted.
# Running it again is safe: an already-patched Wavelog is left as it is.
set -eu

HERE="$(cd "$(dirname "$0")" && pwd)"
WAVELOG="${1:?usage: $0 /path/to/wavelog}"
WAVELOG="$(cd "$WAVELOG" && pwd)"

if [ ! -f "$WAVELOG/application/models/Logbook_model.php" ]; then
	echo "$WAVELOG does not look like a Wavelog folder (no application/models/Logbook_model.php)." >&2
	exit 1
fi
command -v patch >/dev/null 2>&1 || { echo "The 'patch' command is needed." >&2; exit 1; }

if grep -q "qso_events->fire" "$WAVELOG/application/models/Logbook_model.php"; then
	echo "Wavelog is already patched for QSO events."
else
	if ! patch -d "$WAVELOG" -p1 --forward --dry-run -s < "$HERE/patches/wavelog-core-hooks.patch" >/dev/null; then
		echo "The patch does not apply to this Wavelog version. Nothing was changed." >&2
		echo "It is made for Wavelog 3.2.6; please open an issue with your version." >&2
		exit 1
	fi
	patch -d "$WAVELOG" -p1 --forward -s --no-backup-if-mismatch < "$HERE/patches/wavelog-core-hooks.patch"
	echo "Patched Wavelog for QSO events."
fi

(cd "$HERE/src" && find application -type f) | while read -r f; do
	mkdir -p "$WAVELOG/$(dirname "$f")"
	cp "$HERE/src/$f" "$WAVELOG/$f"
done
echo "Copied the DxQSO Sync add-on files."

# Keep the owner of the files Wavelog already has (www-data, or wavelog in the official image).
OWNER="$(stat -c '%U:%G' "$WAVELOG/application/models/Logbook_model.php" 2>/dev/null || true)"
if [ -n "$OWNER" ] && [ "$(id -u)" = 0 ]; then
	(cd "$HERE/src" && find application -type f) | while read -r f; do chown "$OWNER" "$WAVELOG/$f"; done
fi

echo "Done. In Wavelog: your callsign menu > Third-Party Services > DxQSO Sync."
