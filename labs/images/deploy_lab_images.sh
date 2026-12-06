#!/usr/bin/env bash
# Push lab images to the private registry and pull them on every lab node.
#
# Every node needs the image: the scheduler may pick any of them.  Prints the
# image IDs from both nodes so you can confirm they match.
#
# Usage:  bash labs/images/deploy_lab_images.sh <YYYY-MM-DD> <image> [image...]
# Author: Tim Rice
set -euo pipefail

REGISTRY=registry.example.com
NODE=root@10.0.0.20
DATE="${1:?usage: deploy_lab_images.sh <YYYY-MM-DD> <image> [image...]}"
shift
[ "$#" -gt 0 ] || { echo "usage: deploy_lab_images.sh <YYYY-MM-DD> <image> [image...]" >&2; exit 1; }
IMAGES=("$@")

for img in "${IMAGES[@]}"; do
    echo "== ${img} =="
    docker tag "${img}:latest" "${REGISTRY}/${img}:latest"
    docker tag "${img}:latest" "${REGISTRY}/${img}:${DATE}"
    docker push -q "${REGISTRY}/${img}:latest"
    docker push -q "${REGISTRY}/${img}:${DATE}"
    ssh "${NODE}" "docker pull -q ${REGISTRY}/${img}:latest \
        && docker tag ${REGISTRY}/${img}:latest ${img}:latest"
done

echo
echo "== image id check (must match per row) =="
for img in "${IMAGES[@]}"; do
    local_id=$(docker images "${img}:latest" --format '{{.ID}}')
    remote_id=$(ssh "${NODE}" "docker images ${img}:latest --format '{{.ID}}'")
    match="MATCH"
    [ "${local_id}" = "${remote_id}" ] || match="MISMATCH"
    printf '%-20s local=%-14s remote=%-14s %s\n' "${img}" "${local_id}" "${remote_id}" "${match}"
done
