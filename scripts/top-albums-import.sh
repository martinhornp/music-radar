#!/usr/bin/env bash
# Import of your most played albums (the "Import top albums" workflow): builds
# the list with api/bin/top-albums.php (Last.fm + MusicBrainz) and sends it to
# the server (POST /api/internal/top-albums), which adds the albums it does not
# have yet - a new run never changes or removes one. Then it looks up the TIDAL
# link of every album on the list that was never looked up (new and old ones,
# api/bin/top-albums-tidal.php) and stores them. The token goes in a header
# (never in a URL or the log); files live in a private temp dir that is removed
# afterwards.
#
#   IMPORT_TOKEN=... LASTFM_API_KEY=... [TIDAL_CLIENT_ID=... TIDAL_CLIENT_SECRET=...] \
#     scripts/top-albums-import.sh https://musik.hornpedersen.dk [limit]
set -euo pipefail

SITE="${1:?usage: top-albums-import.sh <site-url> [limit]}"
SITE="${SITE%/}"
LIMIT="${2:-250}"
[[ "$LIMIT" =~ ^[0-9]+$ ]] || { echo "limit must be a number" >&2; exit 1; }
: "${IMPORT_TOKEN:?IMPORT_TOKEN is not set}"
: "${LASTFM_API_KEY:?LASTFM_API_KEY is not set}"

work="$(mktemp -d)"
chmod 700 "$work"
trap 'rm -rf "$work"' EXIT

php api/bin/top-albums.php --limit="$LIMIT" > "$work/albums.json"
# Whatever was found is uploaded, also a short list (e.g. when MusicBrainz is
# overloaded): the server only adds albums, so the next run adds the rest.
found="$(php -r 'echo count(json_decode(file_get_contents($argv[1]), true)["albums"] ?? []);' "$work/albums.json")"
if [ "$found" -gt 0 ]; then
  curl -sS -f -X POST -H "X-Import-Token: $IMPORT_TOKEN" -H 'Content-Type: application/json' \
    --data-binary "@$work/albums.json" "$SITE/api/internal/top-albums"
  echo
else
  echo "No albums found this time (MusicBrainz?) - nothing to add"
fi

# TIDAL links (nc= bypasses the site's cache).
curl -sS -f -H "X-Import-Token: $IMPORT_TOKEN" "$SITE/api/internal/top-albums/tidal?nc=$(date +%s)" > "$work/unchecked.json"
php api/bin/top-albums-tidal.php < "$work/unchecked.json" > "$work/tidal.json"
curl -sS -f -X POST -H "X-Import-Token: $IMPORT_TOKEN" -H 'Content-Type: application/json' \
  --data-binary "@$work/tidal.json" "$SITE/api/internal/top-albums/tidal"
echo
