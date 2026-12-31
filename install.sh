#!/bin/sh
# Install the DxQSO Sync add-on into a Wavelog folder (Wavelog 3.2.8 or later).
#
#   ./install.sh /path/to/wavelog
#
# Copies the add-on's files into Wavelog. No Wavelog file is changed. Running it again is safe.
set -eu

HERE="$(cd "$(dirname "$0")" && pwd)"
WAVELOG="${1:?usage: $0 /path/to/wavelog}"
WAVELOG="$(cd "$WAVELOG" && pwd)"

if [ ! -f "$WAVELOG/application/models/Logbook_model.php" ]; then
	echo "$WAVELOG does not look like a Wavelog folder (no application/models/Logbook_model.php)." >&2
	exit 1
fi
# 3.2.8 is the first Wavelog that announces edits and deletes, which this version relies on.
if ! grep -q "function qso_event" "$WAVELOG/application/libraries/Mh.php" 2>/dev/null; then
	echo "This add-on needs Wavelog 3.2.8 or later. Please upgrade Wavelog first. Nothing was changed." >&2
	exit 1
fi

(cd "$HERE/src" && find application -type f) | while read -r f; do
	mkdir -p "$WAVELOG/$(dirname "$f")"
	cp "$HERE/src/$f" "$WAVELOG/$f"
done
echo "Copied the DxQSO Sync add-on files."

# Versions before 3.2.8 patched Wavelog and added a QSO events library. Once nothing loads it
# (a Wavelog upgrade replaces the patched files), it is removed.
for f in application/libraries/Qso_events.php application/config/qso_events.php; do
	if [ -f "$WAVELOG/$f" ]; then
		if grep -q "Qso_events" "$WAVELOG/application/config/autoload.php"; then
			echo "Note: Wavelog still has the earlier add-on's patch; $f was left in place." >&2
		else
			rm -f "$WAVELOG/$f"
			echo "Removed $f (no longer needed)."
		fi
	fi
done

# Keep the owner of the files Wavelog already has (www-data, or wavelog in the official image).
OWNER="$(stat -c '%U:%G' "$WAVELOG/application/models/Logbook_model.php" 2>/dev/null || true)"
if [ -n "$OWNER" ] && [ "$(id -u)" = 0 ]; then
	(cd "$HERE/src" && find application -type f) | while read -r f; do chown "$OWNER" "$WAVELOG/$f"; done
fi

echo "Done. In Wavelog, open index.php/dxqso (for example https://your-wavelog/index.php/dxqso)."
