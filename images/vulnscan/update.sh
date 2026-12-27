#!/bin/sh
# Updates the Grype database of the server (docs/image-scans.md). The unit
# cf-vulnscan-update (quadlet.VulnScanUnit) runs this script as the Unix user cf-vulnscan, with
# the database directory at /var/lib/grype. Grype downloads a database only when Anchore has a
# newer one.
# SPDX-License-Identifier: AGPL-3.0-only
set -eu
db=/var/lib/grype
# The download and the unpacked database are approximately 3.5 GB. They go to a directory on
# the disk of the database, not to the memory of /tmp.
export GRYPE_DB_CACHE_DIR="$db" GRYPE_CHECK_FOR_APP_UPDATE=false TMPDIR="$db/tmp"
rm -rf "$TMPDIR"
mkdir -p "$TMPDIR"
trap 'rm -rf "$TMPDIR"' EXIT
grype db update
rm -rf "$TMPDIR"
# Grype makes its directories with mode 0700. Each website user reads the database, and only
# cf-vulnscan changes it.
chmod -R go+rX,go-w "$db"
grype db status
