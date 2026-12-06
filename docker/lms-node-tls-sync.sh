#!/bin/sh
# =============================================================================
# Build Apache's certificate checks for the /lab proxy from the lab nodes'
# certificates.
#
# Reads /persistent/guacproxy/nodetls/<host>_<port>.pem (written by the app)
# and writes one <Proxy> section per node, pinned to that certificate, to
# /etc/apache2/lms-node-tls. Invalid names or files are skipped.
#
# Run as root at boot and before every config test. Always exits 0.
#
# Author: Tim Rice
# =============================================================================
set -u

SRC=/persistent/guacproxy/nodetls
OUT=/etc/apache2/lms-node-tls
CONF="${OUT}/nodes.conf"
TMP="${OUT}/.nodes.conf.$$"

mkdir -p "${OUT}/certs"
chown root:root "${OUT}" "${OUT}/certs"
chmod 755 "${OUT}" "${OUT}/certs"

: > "${TMP}"
rm -f "${OUT}/certs/"*.pem.new

if [ -d "${SRC}" ]; then
    for f in "${SRC}"/*.pem; do
        [ -f "${f}" ] || continue
        [ -L "${f}" ] && continue
        name=$(basename "${f}" .pem)
        # host_port. Refuse bad characters with case first: grep checks per
        # line, so a line break would slip through it.
        case "${name}" in
            ''|*[!A-Za-z0-9._-]*) continue ;;
        esac
        [ "$(printf '%s' "${name}" | wc -l)" = "0" ] || continue
        printf '%s' "${name}" | grep -Eq '^[A-Za-z0-9]([A-Za-z0-9.-]{0,252})_[0-9]{1,5}$' || continue
        host=${name%_*}
        port=${name##*_}
        [ "${port}" -ge 1 ] 2>/dev/null && [ "${port}" -le 65535 ] || continue
        # exactly one certificate
        [ "$(grep -c 'BEGIN CERTIFICATE' "${f}")" = "1" ] || continue
        openssl x509 -in "${f}" -noout 2>/dev/null || continue
        dest="${OUT}/certs/${name}.pem"
        openssl x509 -in "${f}" -out "${dest}.new" 2>/dev/null || continue
        chmod 644 "${dest}.new"
        mv -f "${dest}.new" "${dest}"
        # 443 also matches the URL with no port.
        auths="${host}:${port}"
        [ "${port}" = "443" ] && auths="${auths} ${host}"
        for scheme in https wss; do
          for auth in ${auths}; do
            cat >> "${TMP}" <<EOF
<Proxy "${scheme}://${auth}/">
    SSLProxyVerify require
    SSLProxyVerifyDepth 1
    SSLProxyCACertificateFile "${dest}"
    SSLProxyCheckPeerName off
    SSLProxyCheckPeerCN off
</Proxy>
EOF
          done
        done
        echo "${name}.pem" >> "${TMP}.keep"
    done
fi

# Drop certificates of nodes that are gone.
for c in "${OUT}/certs/"*.pem; do
    [ -f "${c}" ] || continue
    grep -qxF "$(basename "${c}")" "${TMP}.keep" 2>/dev/null || rm -f "${c}"
done
rm -f "${TMP}.keep"

chmod 644 "${TMP}"
mv -f "${TMP}" "${CONF}"
exit 0
