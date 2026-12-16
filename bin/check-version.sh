#!/usr/bin/env bash
#
# Check that the plugin header "Version:" and the HK_FS_VERSION constant in
# hk-funeral-suite.php both match a release tag, before anything is built
# or published. The release workflow runs it; run it locally before tagging:
#
#   bin/check-version.sh v1.4.25
#
# A leading "v" on the tag is ignored. Exits 1 on any mismatch.

set -euo pipefail

if [ "$#" -ne 1 ] || [ -z "$1" ]; then
	echo "Usage: $0 <tag>   e.g. $0 v1.4.25" >&2
	exit 2
fi

tag="$1"
expected="${tag#refs/tags/}"
expected="${expected#v}"
file="$(cd "$(dirname "$0")/.." && pwd)/hk-funeral-suite.php"

header="$(sed -n 's/^[[:space:]*]*Version:[[:space:]]*\([^[:space:]]*\).*$/\1/p' "$file" | head -n 1)"
constant="$(sed -n "s/^define([[:space:]]*'HK_FS_VERSION',[[:space:]]*'\([^']*\)'[[:space:]]*);.*$/\1/p" "$file" | head -n 1)"

status=0
if [ "$header" != "$expected" ]; then
	echo "::error::Plugin header Version is '${header}', but the tag ${tag} needs '${expected}'" >&2
	status=1
fi
if [ "$constant" != "$expected" ]; then
	echo "::error::HK_FS_VERSION is '${constant}', but the tag ${tag} needs '${expected}'" >&2
	status=1
fi

if [ "$status" -eq 0 ]; then
	echo "Version ${expected} matches the plugin header and HK_FS_VERSION."
fi
exit "$status"
