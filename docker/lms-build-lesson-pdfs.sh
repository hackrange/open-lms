#!/bin/bash
# =============================================================================
# LMS Platform - rebuild the printable PDF of any lesson whose text changed.
# Author: Tim Rice
#
# PHP cannot exec, so: PHP plans a queue directory, WeasyPrint renders it
# here, PHP ingests the PDFs.
#
# Run by cron as www-data. Arguments are passed to the planning step:
#   lms-build-lesson-pdfs.sh --limit=100 --force --course=3
# =============================================================================
set -uo pipefail

# fontconfig cache; www-data has no home directory.
export XDG_CACHE_HOME=/var/cache/lms

PHP=/usr/bin/php
WORKER=/var/www/html/cron/build-lesson-pdfs.php
RENDERER=/usr/local/lib/lms/render_queue.py

QUEUE="$("${PHP}" "${WORKER}" --plan "$@")" || exit 1

# nothing to render
[ -n "${QUEUE}" ] || exit 0
[ -d "${QUEUE}" ] || exit 0

# Failures are per lesson (result.json), so ingest runs either way.
python3 "${RENDERER}" "${QUEUE}"
rc_render=$?
if [ ${rc_render} -ne 0 ]; then
    echo "[$(date '+%Y-%m-%d %H:%M:%S')] lesson-pdf: renderer exited ${rc_render}." >&2
fi

"${PHP}" "${WORKER}" --ingest="${QUEUE}"
rc_ingest=$?

rm -rf "${QUEUE}"
exit ${rc_ingest}
