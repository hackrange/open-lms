#!/bin/bash
# =============================================================================
# LMS Platform - rewrap captioned lesson videos as HLS, for AirPlay captions.
# Author: Tim Rice
#
# PHP cannot exec, so: PHP plans the jobs, ffmpeg remuxes each video here,
# PHP ingests the result.
#
# Run by cron as www-data. Arguments are passed to the planning step:
#   lms-build-hls.sh --limit=50
# =============================================================================
set -uo pipefail

PHP=/usr/bin/php
WORKER=/var/www/html/cron/build-hls.php
FFMPEG=/usr/local/bin/lms-ffmpeg

JOBS="$("${PHP}" "${WORKER}" --plan "$@")" || exit 1
[ -n "${JOBS}" ] || exit 0

while IFS=$'\t' read -r id src work size mtime; do
    [ -n "${id}" ] || continue
    # Stream copy, no re-encode. The ingest step accepts only the
    # single-file layout.
    nice -n 10 "${FFMPEG}" -nostdin -hide_banner -v error -y \
        -i "${src}" -map 0:v:0 -map '0:a:0?' -c copy \
        -f hls -hls_time 6 -hls_playlist_type vod -hls_segment_type fmp4 \
        -hls_flags single_file+independent_segments \
        -master_pl_name master.m3u8 \
        "${work}/video.m3u8" > "${work}/ffmpeg.log" 2>&1
    rc=$?
    "${PHP}" "${WORKER}" --ingest="${id}" --work="${work}" --rc="${rc}" --size="${size}" --mtime="${mtime}"
done <<< "${JOBS}"
exit 0
