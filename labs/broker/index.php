<?php
/**
 * Lab broker: starts and stops the disposable lab containers.  Talks to Docker
 * only through docker-socket-proxy, never the raw socket.
 *
 * Endpoints (all require header X-Broker-Secret):
 *   GET  /health              -> {ok, running, capacity}
 *   POST /provision           -> boot a fresh lab, return connection details
 *        {image, protocol, net_mode, proxy_port?, apt_pin?, caps?, private_nets?}
 *        net_mode: none|rule|filtered|full  (legacy: 'apt', allow_internet:bool)
 *          filtered = rule allowlist + native routing to the lab services host
 *        caps: default|offsec(+NET_RAW)|netlab(+NET_RAW,NET_ADMIN; needs net none)
 *   POST /destroy  {labId}    -> stop the lab (AutoRemove cleans it up)
 *   POST /reap     {max_age}  -> stop managed labs older than max_age seconds
 *   POST /net-rules {rules}   -> regenerate the gateway's admin allowlist rules
 *   POST /private-nets {restrict, cidrs} -> private networks a Full internet lab may reach
 *        rules: [{slug, port, domains[]}]; restarts the gateway
 *
 * Author: Tim Rice
 */

declare(strict_types=1);

$SECRET     = (string) (getenv('BROKER_SECRET') ?: '');
$DOCKER     = rtrim((string) (getenv('DOCKER_HOST') ?: 'http://socket-proxy:2375'), '/');
$LAB_NET    = (string) (getenv('LAB_NET') ?: 'lab-net');
$EGRESS_NET = (string) (getenv('EGRESS_NET') ?: 'lab-egress');
$APT_NET    = (string) (getenv('APT_NET') ?: 'lab-aptnet');
// NATed network the host firewall limits to the lab services host
// (lab-egress-allowlist.sh), for kubectl/git traffic a proxy cannot carry.
$FW_NET     = (string) (getenv('FW_NET') ?: 'lab-fwnet');
// NATed network the node's guard firewall limits to the approved private networks.
$PRIV_NET   = (string) (getenv('PRIV_NET') ?: 'lab-privnet');
// Only used to keep this host away from the proxy; the firewall does the limiting.
$LAB_SERVICES_HOST = (string) (getenv('LAB_SERVICES_HOST') ?: '10.0.0.30');
$APT_PROXY_HOST = (string) (getenv('APT_PROXY_HOST') ?: 'aptproxy');
$APT_PROXY  = (string) (getenv('APT_PROXY_URL') ?: ('http://' . $APT_PROXY_HOST . ':3128'));
// Kali's default mirror redirects to community mirrors the allowlist cannot
// cover, so apt-mode labs are pinned to one CDN domain.
$APT_MIRROR = (string) (getenv('APT_MIRROR_URL') ?: 'https://kali.download/kali');
$CAPACITY   = (int) (getenv('CAPACITY') ?: 10);
$MEM_BYTES  = (int) (getenv('LAB_MEM_MB') ?: 512) * 1024 * 1024;
$NANO_CPUS  = (int) ((float) (getenv('LAB_CPUS') ?: 1) * 1_000_000_000);
// RDP desktop labs: the SSH defaults are too small for Xfce plus a browser.
$GUI_MEM_BYTES = (int) (getenv('LAB_GUI_MEM_MB') ?: 3072) * 1024 * 1024;
$GUI_NANO_CPUS = (int) ((float) (getenv('LAB_GUI_CPUS') ?: 2) * 1_000_000_000);
$GUI_PIDS      = (int) (getenv('LAB_GUI_PIDS') ?: 4096);
// Companion (sidecar) containers run a service, not a desktop.
$COMPANION_MEM_BYTES = (int) (getenv('LAB_COMPANION_MEM_MB') ?: 1536) * 1024 * 1024;
$COMPANION_NANO_CPUS = (int) ((float) (getenv('LAB_COMPANION_CPUS') ?: 1) * 1_000_000_000);
$COMPANION_PIDS      = (int) (getenv('LAB_COMPANION_PIDS') ?: 1024);
// Runtime for images labeled lab.init=systemd.  Empty on a node without Sysbox.
$SYSBOX_RUNTIME = (string) (getenv('LAB_SYSBOX_RUNTIME') ?: '');

header('Content-Type: application/json');

function jexit(int $code, array $data): never
{
    http_response_code($code);
    echo json_encode($data);
    exit;
}

/** Whole-node RAM, CPU count and load, for the LMS scheduler. */
function hostResources(): array
{
    $mem = @file_get_contents('/proc/meminfo') ?: '';
    $availMb = preg_match('/MemAvailable:\s+(\d+)/', $mem, $m) ? (int) ($m[1] / 1024) : 0;
    $totalMb = preg_match('/MemTotal:\s+(\d+)/', $mem, $m) ? (int) ($m[1] / 1024) : 0;
    $load1 = 0.0;
    if (($la = @file_get_contents('/proc/loadavg')) !== false) {
        $load1 = (float) (explode(' ', trim($la))[0] ?? 0);
    }
    $cpus = @preg_match_all('/^processor\s*:/m', @file_get_contents('/proc/cpuinfo') ?: '');
    return [
        'memAvailableMb' => $availMb,
        'memTotalMb'     => $totalMb,
        'cpus'           => max(1, (int) $cpus),
        'load1'          => $load1,
    ];
}

/** Whether the image is labeled lab.init=systemd.  A failed lookup counts as no. */
function imageWantsSystemd(string $image): bool
{
    $ref = str_replace(['%2F', '%3A'], ['/', ':'], rawurlencode($image));
    [$st, $r] = docker('GET', '/images/' . $ref . '/json');
    if ($st >= 300) {
        return false;
    }
    $labels = json_decode((string) $r, true)['Config']['Labels'] ?? [];
    return is_array($labels) && ($labels['lab.init'] ?? '') === 'systemd';
}

/** Call the Docker Engine API through the socket-proxy. Returns [status, body]. */
function docker(string $method, string $path, ?array $body = null): array
{
    global $DOCKER;
    $headers = [];
    $opts = ['http' => ['method' => $method, 'timeout' => 30, 'ignore_errors' => true]];
    if ($body !== null) {
        $headers[] = 'Content-Type: application/json';
        $opts['http']['content'] = json_encode($body);
    }
    $opts['http']['header'] = implode("\r\n", $headers);
    $resp = @file_get_contents($DOCKER . $path, false, stream_context_create($opts));
    $respHeaders = http_get_last_response_headers() ?? [];
    // No answer at all must read as a failure to the "status >= 300" tests.
    $status = 599;
    if (isset($respHeaders[0]) && preg_match('#\s(\d{3})\s#', $respHeaders[0], $m)) {
        $status = (int) $m[1];
    }
    return [$status, (string) $resp];
}

/** Run a command in a container as root.  Best-effort; $wait blocks until it exits. */
function dockerExec(string $id, array $cmd, bool $wait = false): void
{
    [$st, $r] = docker('POST', '/containers/' . $id . '/exec', [
        'AttachStdout' => $wait,
        'AttachStderr' => $wait,
        'User'         => 'root',
        'Cmd'          => $cmd,
    ]);
    if ($st >= 300) {
        return;
    }
    $execId = (string) (json_decode($r, true)['Id'] ?? '');
    if ($execId !== '') {
        // Detach:false blocks until the command exits
        docker('POST', '/exec/' . $execId . '/start', ['Detach' => !$wait, 'Tty' => false]);
    }
}

/** Exit code of a command run in a container, or null if it could not be run. */
function dockerExecCode(string $id, array $cmd): ?int
{
    [$st, $r] = docker('POST', '/containers/' . $id . '/exec', [
        'AttachStdout' => true,
        'AttachStderr' => true,
        'User'         => 'root',
        'Cmd'          => $cmd,
    ]);
    if ($st >= 300) {
        return null;
    }
    $execId = (string) (json_decode($r, true)['Id'] ?? '');
    if ($execId === '') {
        return null;
    }
    [$st, ] = docker('POST', '/exec/' . $execId . '/start', ['Detach' => false, 'Tty' => false]);
    if ($st >= 300) {
        return null;
    }
    for ($i = 0; $i < 20; $i++) {
        [$js, $jr] = docker('GET', '/exec/' . $execId . '/json');
        if ($js < 300) {
            $info = json_decode($jr, true) ?: [];
            if (empty($info['Running'])) {
                return isset($info['ExitCode']) ? (int) $info['ExitCode'] : null;
            }
        }
        usleep(250000);
    }
    return null;
}

/**
 * Standard output of a command run in a container as root, or null on failure.
 * Docker frames the stream: 8-byte header (type, 3 zero bytes, 4-byte length).
 */
function dockerExecOut(string $id, array $cmd): ?string
{
    [$st, $r] = docker('POST', '/containers/' . $id . '/exec', [
        'AttachStdout' => true,
        'AttachStderr' => true,
        'User'         => 'root',
        'Cmd'          => $cmd,
    ]);
    if ($st >= 300) {
        return null;
    }
    $execId = (string) (json_decode($r, true)['Id'] ?? '');
    if ($execId === '') {
        return null;
    }
    [$st, $raw] = docker('POST', '/exec/' . $execId . '/start', ['Detach' => false, 'Tty' => false]);
    if ($st >= 300) {
        return null;
    }
    $raw = (string) $raw;
    $out = '';
    $off = 0;
    $len = strlen($raw);
    while ($len - $off >= 8) {
        $type = ord($raw[$off]);
        if ($type > 2 || substr($raw, $off + 1, 3) !== "\0\0\0") {
            return null;   // not a framed stream: do not guess
        }
        $size = unpack('N', substr($raw, $off + 4, 4))[1];
        if ($type === 1) {
            $out .= substr($raw, $off + 8, $size);
        }
        $off += 8 + $size;
    }
    return $out;
}

/** First container id whose name contains $needle, or '' if none. */
function findContainer(string $needle): string
{
    $filter = rawurlencode('{"name":["' . $needle . '"]}');
    [$st, $r] = docker('GET', '/containers/json?filters=' . $filter);
    if ($st >= 300) {
        return '';
    }
    $list = json_decode($r, true) ?: [];
    return (string) ($list[0]['Id'] ?? '');
}

/** Managed lab containers (label lab.managed=1). */
function runningLabs(): array
{
    $filter = rawurlencode('{"label":["lab.managed=1"]}');
    [$st, $r] = docker('GET', '/containers/json?all=1&filters=' . $filter);
    return $st < 300 ? (json_decode($r, true) ?: []) : [];
}

/**
 * Point a lab's apt or dnf/yum at the gateway with config drop-ins (sudo strips
 * the proxy env vars).  $aptPin optionally pins apt to one source; $direct lists
 * hosts apt must reach without the proxy.
 */
function applyRuleProxy(string $id, string $proxyUrl, string $aptPin, string $direct = ''): void
{
    $script = <<<'SH'
    PROXY="$1"; PIN="$2"; DIRECT="$3"
    if command -v apt-get >/dev/null 2>&1; then
      printf 'Acquire::http::Proxy "%s";\nAcquire::https::Proxy "%s";\n' "$PROXY" "$PROXY" > /etc/apt/apt.conf.d/99lab-proxy
      # Hosts this lab reaches directly need a per-host DIRECT exception, or apt
      # sends them to the gateway too and the gateway refuses them: the lab
      # package registry is not on any allowlist, because it is not on the
      # internet.  The shell's no_proxy does not help here, because sudo drops
      # the environment and apt only reads this file.
      for h in $DIRECT; do
        printf 'Acquire::HTTP::Proxy::%s "DIRECT";\nAcquire::HTTPS::Proxy::%s "DIRECT";\n' \
          "$h" "$h" >> /etc/apt/apt.conf.d/99lab-proxy
      done
      if [ -n "$PIN" ]; then
        printf 'Types: deb\nURIs: %s\nSuites: kali-rolling\nComponents: main contrib non-free non-free-firmware\nSigned-By: /usr/share/keyrings/kali-archive-keyring.gpg\n' "$PIN" > /etc/apt/sources.list.d/kali.sources
        : > /etc/apt/sources.list
      fi
    fi
    if command -v dnf >/dev/null 2>&1 || command -v yum >/dev/null 2>&1; then
      CONF=/etc/dnf/dnf.conf; [ -f "$CONF" ] || CONF=/etc/yum.conf
      sed -i '/^proxy=/d' "$CONF" 2>/dev/null || true
      printf 'proxy=%s\n' "$PROXY" >> "$CONF"
    fi
    SH;
    dockerExec($id, ['sh', '-c', $script, 'sh', $proxyUrl, $aptPin, $direct]);
}

/**
 * Rewrite the gateway's lab map: one "address port" line per lab on the proxy
 * network.  The gateway refuses a lab on any port but its own.
 */
function syncGatewayMap(): void
{
    global $APT_NET;
    $map = '';
    foreach (runningLabs() as $c) {
        $port = (int) ($c['Labels']['lab.proxy_port'] ?? 0);
        $addr = (string) ($c['NetworkSettings']['Networks'][$APT_NET]['IPAddress'] ?? '');
        if ($port >= 1 && $port <= 65535 && filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
            $map .= $addr . ' ' . $port . "\n";
        }
    }
    $cid = findContainer('aptproxy');
    if ($cid === '') {
        return;
    }
    // Write then rename, so the gateway never reads half a file.
    dockerExecCode($cid, ['sh', '-c',
        'printf %s "$1" > /etc/squid/lab.d/.labs.map.tmp && chmod 644 /etc/squid/lab.d/.labs.map.tmp'
        . ' && mv -f /etc/squid/lab.d/.labs.map.tmp /etc/squid/lab.d/labs.map', 'sh', $map]);
}

/** Stop both containers of a lab pair and delete their private network.  Best-effort. */
function destroyPair(string $pairId): void
{
    if ($pairId === '' || !preg_match('/^[a-f0-9]+$/', $pairId)) {
        return;
    }
    $filter = rawurlencode('{"label":["lab.pair=' . $pairId . '"]}');
    [$st, $r] = docker('GET', '/containers/json?all=1&filters=' . $filter);
    foreach ((json_decode((string) $r, true) ?: []) as $c) {
        docker('POST', '/containers/' . $c['Id'] . '/stop?t=2');  // AutoRemove cleans it
    }
    usleep(1500000);
    docker('DELETE', '/networks/pair-' . $pairId);
}

// --- auth ---
// Fail closed on an unset secret: hash_equals('', '') is true.
if ($SECRET === '' || !hash_equals($SECRET, (string) ($_SERVER['HTTP_X_BROKER_SECRET'] ?? ''))) {
    jexit(401, ['error' => 'unauthorized']);
}

$path   = (string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = (string) ($_SERVER['REQUEST_METHOD'] ?? 'GET');
$input  = json_decode((string) file_get_contents('php://input'), true) ?: [];

if ($path === '/health' && $method === 'GET') {
    jexit(200, ['ok' => true, 'running' => count(runningLabs()), 'capacity' => $CAPACITY]
                + hostResources());
}

if ($path === '/provision' && $method === 'POST') {
    $image = (string) ($input['image'] ?? '');
    $proto = (string) ($input['protocol'] ?? 'ssh');
    // Legacy callers send 'apt' (the built-in Kali rule on 3128) or allow_internet.
    $netMode = (string) ($input['net_mode'] ?? '');
    if ($netMode === '') {
        $netMode = !empty($input['allow_internet']) ? 'full' : 'none';
    }
    if ($netMode === 'apt') {
        $netMode = 'rule';
        $input['proxy_port'] = $input['proxy_port'] ?? 3128;
        $input['apt_pin']    = $input['apt_pin'] ?? $APT_MIRROR;
    }
    if (!in_array($netMode, ['none', 'rule', 'filtered', 'full'], true)) {
        $netMode = 'none';
    }
    // Capability profile: 'offsec' adds NET_RAW, 'netlab' adds NET_RAW + NET_ADMIN.
    // NET_ADMIN labs must run isolated, never on shared egress.
    $capProfile = (string) ($input['caps'] ?? 'default');
    if (!in_array($capProfile, ['default', 'offsec', 'netlab'], true)) {
        $capProfile = 'default';
    }
    if ($capProfile === 'netlab' && $netMode !== 'none') {
        // Refuse rather than silently downgrade.
        jexit(400, ['error' => 'caps=netlab requires net_mode=none (isolated topology)']);
    }
    $proxyPort = 0;
    $aptPin    = '';
    $proxyUrl  = '';
    if ($netMode === 'rule' || $netMode === 'filtered') {
        $proxyPort = (int) ($input['proxy_port'] ?? 3128);
        if ($proxyPort < 1 || $proxyPort > 65535) {
            $proxyPort = 3128;
        }
        $aptPin   = (string) ($input['apt_pin'] ?? '');
        $proxyUrl = 'http://' . $APT_PROXY_HOST . ':' . $proxyPort;
    }
    if ($image === '') {
        jexit(400, ['error' => 'image required']);
    }
    if (count(runningLabs()) >= $CAPACITY) {
        jexit(429, ['error' => 'capacity reached']);
    }
    $port = $proto === 'rdp' ? 3389 : ($proto === 'vnc' ? 5900 : 22);
    $pass = bin2hex(random_bytes(12));
    $name = 'lab-' . bin2hex(random_bytes(6));

    // Optional companion (sidecar) image, launched beside the primary on a
    // private per-lab network.
    $companionImage = trim((string) ($input['companion_image'] ?? ''));
    if ($companionImage !== '' && !preg_match('#^[A-Za-z0-9._/:-]+$#', $companionImage)) {
        $companionImage = '';  // ignore anything that isn't a plain image ref
    }
    $pairId = $companionImage !== '' ? bin2hex(random_bytes(6)) : '';

    // Proxy env vars for user-run tools (pip, git, curl); apt is set up below.
    $env = ['LAB_PASSWORD=' . $pass];
    if ($netMode === 'rule' || $netMode === 'filtered') {
        foreach (['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY'] as $k) {
            $env[] = $k . '=' . $proxyUrl;
        }
        // A filtered lab reaches the lab services host directly, not via the proxy.
        $bypass = 'localhost,127.0.0.1';
        if ($netMode === 'filtered') {
            $bypass .= ',' . $LAB_SERVICES_HOST . ',.lab,labgit.lab,labrepo.lab';
        }
        $env[] = 'no_proxy=' . $bypass;
        $env[] = 'NO_PROXY=' . $bypass;
    }

    // Per-learner values from the LMS.  Only LAB_ names, length-checked, and no
    // control characters, so nothing else can be injected into the environment.
    foreach ((array) ($input['env'] ?? []) as $k => $v) {
        if (!is_string($k) || !preg_match('/^LAB_[A-Z0-9_]{1,40}$/', $k)) {
            continue;
        }
        if (!is_scalar($v)) {
            continue;
        }
        $v = (string) $v;
        if ($v === '' || strlen($v) > 20000 || preg_match('/[\x00-\x1F]/', $v)) {
            continue;
        }
        if ($k === 'LAB_PASSWORD') {   // the broker owns that one
            continue;
        }
        $env[] = $k . '=' . $v;
    }

    $isGui = $proto === 'rdp';
    // SYS_ADMIN, SYS_PTRACE and SYS_MODULE are never handed back.  NET_RAW is a
    // Docker default, so undropping it is enough; NET_ADMIN needs an explicit CapAdd.
    $capDrop = ['NET_RAW', 'NET_ADMIN', 'SYS_ADMIN', 'SYS_PTRACE', 'SYS_MODULE'];
    $capAdd  = [];
    if ($capProfile === 'offsec') {
        $capDrop = array_values(array_diff($capDrop, ['NET_RAW']));
    } elseif ($capProfile === 'netlab') {
        $capDrop = array_values(array_diff($capDrop, ['NET_RAW', 'NET_ADMIN']));
        $capAdd[] = 'NET_ADMIN';
    }
    $hostConfig = [
        'Memory'      => $isGui ? $GUI_MEM_BYTES : $MEM_BYTES,
        'NanoCpus'    => $isGui ? $GUI_NANO_CPUS : $NANO_CPUS,
        'PidsLimit'   => $isGui ? $GUI_PIDS : 256,
        'AutoRemove'  => true,
        'CapDrop'     => $capDrop,
        'NetworkMode' => $LAB_NET,
    ];
    if ($capAdd !== []) {
        $hostConfig['CapAdd'] = $capAdd;
    }
    // On the routed private network Docker would resolve outside names through
    // the node's resolvers, a DNS tunnel out of a "no internet" lab.  Pointing
    // the upstream resolver at loopback closes that; container names still resolve.
    $wantsPrivate = !empty($input['private_nets']) && in_array($netMode, ['none', 'rule'], true)
        && $capProfile !== 'netlab';
    if ($wantsPrivate) {
        $hostConfig['Dns'] = ['127.0.0.1'];
    }
    // systemd images run under Sysbox where this node has it.
    if ($SYSBOX_RUNTIME !== '' && imageWantsSystemd($image)) {
        $hostConfig['Runtime'] = $SYSBOX_RUNTIME;
    }
    // Browser sandboxes need user namespaces, so desktop labs get Docker's default
    // seccomp filter plus clone/unshare (seccomp-gui.json).  Never disable the
    // filter; an unreadable profile leaves the default in place.
    if ($isGui) {
        $profile = @file_get_contents(__DIR__ . '/seccomp-gui.json');
        if (is_string($profile) && json_decode($profile, true) !== null) {
            $hostConfig['SecurityOpt'] = ['seccomp=' . $profile];
        }
    }

    $labels = ['lab.managed' => '1', 'lab.created' => (string) time()];
    if ($pairId !== '') {
        $labels['lab.pair'] = $pairId;  // ties the primary to its companion + net
    }
    if ($proxyPort > 0) {
        $labels['lab.proxy_port'] = (string) $proxyPort;  // the one gateway port it may use
    }
    $create = [
        'Image'  => $image,
        'Env'    => $env,
        'Labels' => $labels,
        'HostConfig' => $hostConfig,
        'NetworkingConfig' => ['EndpointsConfig' => [$LAB_NET => new stdClass()]],
    ];
    [$st, $r] = docker('POST', '/containers/create?name=' . $name, $create);
    if ($st >= 300) {
        jexit(502, ['error' => 'create failed', 'detail' => $r]);
    }
    $id = (string) (json_decode($r, true)['Id'] ?? '');

    [$st, $r] = docker('POST', '/containers/' . $id . '/start');
    if ($st >= 300) {
        docker('POST', '/containers/' . $id . '/stop?t=1');
        jexit(502, ['error' => 'start failed', 'detail' => $r]);
    }

    // Egress: 'full' joins the open network, 'rule' the proxy-only network,
    // 'filtered' is a rule plus the firewalled lab services network.
    if ($netMode === 'full') {
        docker('POST', '/networks/' . $EGRESS_NET . '/connect', ['Container' => $id]);
    } elseif ($netMode === 'rule' || $netMode === 'filtered') {
        docker('POST', '/networks/' . $APT_NET . '/connect', ['Container' => $id]);
        syncGatewayMap();
        if ($netMode === 'filtered') {
            docker('POST', '/networks/' . $FW_NET . '/connect', ['Container' => $id]);
        }
        // A filtered lab's apt must reach the lab services host directly.
        applyRuleProxy($id, $proxyUrl, $aptPin,
            $netMode === 'filtered' ? 'labrepo.lab labgit.lab ' . $LAB_SERVICES_HOST : '');
    }

    // Approved private networks: the guard firewall allows only those on this
    // network, so 'none' still means no internet.  A node without it skips this.
    $privateJoined = false;
    if ($wantsPrivate) {
        [$pst, ] = docker('POST', '/networks/' . $PRIV_NET . '/connect', ['Container' => $id]);
        $privateJoined = $pst < 300;
    }

    // Companion: primary (alias 'target') and companion (alias 'dast') share a
    // private network.  Best-effort; the primary is returned either way.
    // The pair network must stay internal: a plain bridge would NAT out and
    // override net_mode 'none'.
    if ($companionImage !== '') {
        $pairNet = 'pair-' . $pairId;
        docker('POST', '/networks/create', [
            'Name'     => $pairNet,
            'Driver'   => 'bridge',
            'Internal' => true,
            'Labels'   => ['lab.pair' => $pairId],
        ]);
        docker('POST', '/networks/' . $pairNet . '/connect', [
            'Container'      => $id,
            'EndpointConfig' => ['Aliases' => ['target']],
        ]);
        $cname = 'dast-' . $pairId;
        $ccreate = [
            'Image'  => $companionImage,
            'Labels' => [
                'lab.managed' => '1',
                'lab.created' => (string) time(),
                'lab.pair'    => $pairId,
                'lab.role'    => 'companion',
            ],
            'HostConfig' => [
                'Memory'      => $COMPANION_MEM_BYTES,
                'NanoCpus'    => $COMPANION_NANO_CPUS,
                'PidsLimit'   => $COMPANION_PIDS,
                'AutoRemove'  => true,
                'CapDrop'     => ['NET_RAW', 'NET_ADMIN', 'SYS_ADMIN', 'SYS_PTRACE', 'SYS_MODULE'],
                'NetworkMode' => $pairNet,
            ],
            'NetworkingConfig' => ['EndpointsConfig' => [$pairNet => ['Aliases' => ['dast']]]],
        ];
        [$cs, $cr] = docker('POST', '/containers/create?name=' . $cname, $ccreate);
        if ($cs < 300) {
            $cid = (string) (json_decode((string) $cr, true)['Id'] ?? '');
            docker('POST', '/containers/' . $cid . '/start');
            // The companion gets internet only when the lesson is 'full'.
            if ($netMode === 'full' && $cid !== '') {
                docker('POST', '/networks/' . $EGRESS_NET . '/connect', ['Container' => $cid]);
            }
        }
    }

    // Readiness: the broker is on lab-net, so it can reach the container by name.
    $ready = false;
    for ($i = 0; $i < 30; $i++) {
        $fp = @fsockopen($name, $port, $e, $es, 1);
        if ($fp) { fclose($fp); $ready = true; break; }
        usleep(400000);
    }

    jexit(200, [
        'labId'    => $id,
        'privateNets' => $privateJoined,
        'name'     => $name,
        'host'     => $name,          // guacd resolves this on lab-net
        'port'     => $port,
        'username' => 'student',
        'password' => $pass,
        'protocol' => $proto,
        'ready'    => $ready,
    ]);
}

// Multi-node Ansible lab: one control node plus N managed nodes on a private
// per-lab network, with a key pair of the group's own.
// Without Sysbox, systemd needs the host cgroup tree read-write, so group labs
// are refused unless LAB_GROUP_WITHOUT_SYSBOX=allow-host-cgroup (trusted learners only).
if ($path === '/provision-group' && $method === 'POST') {
    if ($SYSBOX_RUNTIME === '' && getenv('LAB_GROUP_WITHOUT_SYSBOX') !== 'allow-host-cgroup') {
        jexit(503, ['error' => 'group labs need the Sysbox runtime on this lab node',
                    'detail' => 'Install Sysbox and set LAB_SYSBOX_RUNTIME=sysbox-runc.']);
    }
    $controlImage = (string) ($input['control_image'] ?? 'rocky-ansible-control:latest');
    $nodeImage    = (string) ($input['node_image'] ?? 'rocky-ansible-node:latest');
    $nodeCount    = max(1, min(4, (int) ($input['nodes'] ?? 2)));

    // Egress for the whole group, parsed like /provision.
    $netMode = (string) ($input['net_mode'] ?? '');
    if ($netMode === '') {
        $netMode = !empty($input['allow_internet']) ? 'full' : 'none';
    }
    if ($netMode === 'apt') {
        $netMode = 'rule';
        $input['proxy_port'] = $input['proxy_port'] ?? 3128;
    }
    if (!in_array($netMode, ['none', 'rule', 'full'], true)) {
        $netMode = 'none';
    }
    // Only the control node joins the approved private networks.
    $groupPrivate = !empty($input['private_nets']) && in_array($netMode, ['none', 'rule'], true);
    $proxyUrl = '';
    $proxyPort = 0;
    if ($netMode === 'rule') {
        $proxyPort = (int) ($input['proxy_port'] ?? 3128);
        if ($proxyPort < 1 || $proxyPort > 65535) {
            $proxyPort = 3128;
        }
        $proxyUrl = 'http://' . $APT_PROXY_HOST . ':' . $proxyPort;
    }

    if (count(runningLabs()) + $nodeCount + 1 > $CAPACITY) {
        jexit(429, ['error' => 'capacity reached']);
    }

    $gid  = bin2hex(random_bytes(5));
    $net  = 'anslab-' . $gid;
    $pass = bin2hex(random_bytes(9));

    // Must stay internal (no NAT); internet comes only from an egress network.
    [$st, $r] = docker('POST', '/networks/create', [
        'Name' => $net, 'Driver' => 'bridge', 'Internal' => true, 'Labels' => ['lab.group' => $gid],
    ]);
    if ($st >= 300) {
        jexit(502, ['error' => 'network create failed', 'detail' => $r]);
    }

    $groupEnv = [];
    if ($netMode === 'rule') {
        foreach (['http_proxy', 'https_proxy', 'HTTP_PROXY', 'HTTPS_PROXY'] as $k) {
            $groupEnv[] = $k . '=' . $proxyUrl;
        }
        $groupEnv[] = 'no_proxy=localhost,127.0.0.1';
        $groupEnv[] = 'NO_PROXY=localhost,127.0.0.1';
    }

    $groupLabels = ['lab.managed' => '1', 'lab.group' => $net, 'lab.created' => (string) time()];
    if ($proxyPort > 0) {
        $groupLabels['lab.proxy_port'] = (string) $proxyPort;
    }
    $mk = function (string $name, string $alias, string $image) use ($net, $MEM_BYTES, $NANO_CPUS, $netMode, $groupEnv, $groupLabels, $EGRESS_NET, $APT_NET, $SYSBOX_RUNTIME, $groupPrivate): string {
        $hostConfig = [
            'Memory'      => $MEM_BYTES,
            'NanoCpus'    => $NANO_CPUS,
            'PidsLimit'   => 512,
            'AutoRemove'  => true,
            'Tmpfs'       => ['/run' => '', '/run/lock' => '', '/tmp' => ''],
            'NetworkMode' => $net,
        ];
        if ($groupPrivate && $alias === 'control') {
            // No outside DNS on the routed network (see /provision).
            $hostConfig['Dns'] = ['127.0.0.1'];
        }
        if ($SYSBOX_RUNTIME !== '') {
            $hostConfig['Runtime'] = $SYSBOX_RUNTIME;
        } else {
            $hostConfig['CgroupnsMode'] = 'host';
            $hostConfig['Binds']        = ['/sys/fs/cgroup:/sys/fs/cgroup:rw'];
        }
        $create = [
            'Image'    => $image,
            'Hostname' => $alias,
            'Env'      => $groupEnv,
            'Labels'   => $groupLabels,
            'HostConfig' => $hostConfig,
            'NetworkingConfig' => ['EndpointsConfig' => [$net => ['Aliases' => [$alias]]]],
        ];
        [$s, $b] = docker('POST', '/containers/create?name=' . $name, $create);
        if ($s >= 300) {
            return '';
        }
        $id = (string) (json_decode($b, true)['Id'] ?? '');
        docker('POST', '/containers/' . $id . '/start');
        // Under Sysbox, PAM's unix_chkpwd cannot open Rocky's mode-0000 shadow
        // files and every SSH login fails; 0400 is still root-only.
        if ($SYSBOX_RUNTIME !== '') {
            dockerExec($id, ['chmod', '0400', '/etc/shadow', '/etc/gshadow'], true);
        }
        // Same egress for every node in the group.
        if ($netMode === 'full') {
            docker('POST', '/networks/' . $EGRESS_NET . '/connect', ['Container' => $id]);
        } elseif ($netMode === 'rule') {
            docker('POST', '/networks/' . $APT_NET . '/connect', ['Container' => $id]);
        }
        return $id;
    };

    $nodes   = [];
    $nodeIds = [];
    for ($i = 1; $i <= $nodeCount; $i++) {
        $alias = 'node' . $i;
        $nid   = $mk("{$alias}-{$gid}", $alias, $nodeImage);
        if ($nid === '') {
            jexit(502, ['error' => 'managed node create failed']);
        }
        $nodes[]   = $alias;
        $nodeIds[] = $nid;
    }
    $controlId = $mk("control-{$gid}", 'control', $controlImage);
    if ($controlId === '') {
        jexit(502, ['error' => 'control node create failed']);
    }
    // Tear down the half-built group when a later step fails.
    $abort = function (string $why) use ($controlId, $nodeIds, $net): never {
        foreach (array_merge([$controlId], $nodeIds) as $cid) {
            docker('POST', '/containers/' . $cid . '/stop?t=1');
        }
        usleep(1200000);
        docker('DELETE', '/networks/' . $net);
        jexit(502, ['error' => $why]);
    };

    // Per-group key pair, the only key the group's nodes accept; image keys are
    // removed.  Must happen before the control node joins the shared network.
    $keyOut = dockerExecOut($controlId, ['bash', '-c',
        'rm -f /etc/lab_key /etc/lab_key.pub /home/student/.ssh/id_ed25519 /home/student/.ssh/id_ed25519.pub'
      . ' && install -d -m 700 -o student -g student /home/student/.ssh'
      . ' && su - student -c "ssh-keygen -q -t ed25519 -N \'\' -C lab-group -f /home/student/.ssh/id_ed25519" >/dev/null 2>&1'
      . ' && cat /home/student/.ssh/id_ed25519.pub']);
    $pubKey = trim((string) $keyOut);
    if (preg_match('#^ssh-ed25519 [A-Za-z0-9+/]{60,100}={0,2}( [A-Za-z0-9@._-]{1,64})?$#', $pubKey) !== 1) {
        $abort('could not create the lab group key');
    }
    $installKey = 'rm -f /etc/lab_key /etc/lab_key.pub'
        . ' && install -d -m 700 -o student -g student /home/student/.ssh'
        . ' && echo ' . base64_encode($pubKey . "\n") . ' | base64 -d > /home/student/.ssh/authorized_keys'
        . ' && chown student:student /home/student/.ssh/authorized_keys && chmod 600 /home/student/.ssh/authorized_keys';
    foreach (array_merge([$controlId], $nodeIds) as $cid) {
        if (dockerExecCode($cid, ['bash', '-c', $installKey]) !== 0) {
            $abort('could not install the lab group key');
        }
    }

    // Only the control node joins lab-net (for guacd and the broker); managed
    // nodes stay on the private network.
    docker('POST', '/networks/' . $LAB_NET . '/connect', ['Container' => $controlId]);
    if ($groupPrivate) {
        docker('POST', '/networks/' . $PRIV_NET . '/connect', ['Container' => $controlId]);
    }

    if ($netMode === 'rule') {
        syncGatewayMap();
        foreach (array_merge([$controlId], $nodeIds) as $cid) {
            applyRuleProxy($cid, $proxyUrl, '');
        }
    }

    // Student password for the web terminal, then inventory + ansible.cfg
    // (base64 avoids shell quoting).
    dockerExec($controlId, ['bash', '-c', 'echo "student:' . $pass . '" | chpasswd'], true);
    $inv = "[managed]\n" . implode("\n", $nodes) . "\n";
    $cfg = "[defaults]\ninventory=/home/student/inventory\nremote_user=student\nhost_key_checking=false\n"
         . "[privilege_escalation]\nbecome=true\n";
    dockerExec($controlId, ['su', '-', 'student', '-c',
        'echo ' . base64_encode($inv) . ' | base64 -d > ~/inventory; '
      . 'echo ' . base64_encode($cfg) . ' | base64 -d > ~/ansible.cfg'], true);

    $ready = false;
    for ($i = 0; $i < 40; $i++) {
        $fp = @fsockopen("control-{$gid}", 22, $e, $es, 1);
        if ($fp) { fclose($fp); $ready = true; break; }
        usleep(400000);
    }

    jexit(200, [
        'labId'    => "control-{$gid}",
        'groupId'  => $gid,
        'network'  => $net,
        'name'     => "control-{$gid}",
        'host'     => "control-{$gid}",
        'port'     => 22,
        'username' => 'student',
        'password' => $pass,
        'protocol' => 'ssh',
        'nodes'    => $nodes,
        'ready'    => $ready,
    ]);
}

if ($path === '/destroy-group' && $method === 'POST') {
    $gid = (string) ($input['groupId'] ?? '');
    // Goes into a Docker API path and a label filter, so an id and nothing else.
    if (!preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $gid)) {
        jexit(400, ['error' => 'groupId required']);
    }
    $filter = rawurlencode('{"label":["lab.group=anslab-' . $gid . '"]}');
    [$st, $r] = docker('GET', '/containers/json?all=1&filters=' . $filter);
    foreach ((json_decode($r, true) ?: []) as $c) {
        docker('POST', '/containers/' . $c['Id'] . '/stop?t=2');  // AutoRemove cleans it
    }
    usleep(1500000);
    docker('DELETE', '/networks/anslab-' . $gid);
    jexit(200, ['ok' => true]);
}

if ($path === '/destroy' && $method === 'POST') {
    $id = (string) ($input['labId'] ?? '');
    // Goes into a Docker API path, so a container id or name and nothing else.
    if (!preg_match('/^[A-Za-z0-9_.-]{1,128}$/', $id)) {
        jexit(400, ['error' => 'labId required']);
    }
    // Read the pair id before stopping, so a companion goes down with it.
    $pairId = '';
    [$is, $ir] = docker('GET', '/containers/' . $id . '/json');
    if ($is < 300) {
        $pairId = (string) (json_decode((string) $ir, true)['Config']['Labels']['lab.pair'] ?? '');
    }
    docker('POST', '/containers/' . $id . '/stop?t=2');  // AutoRemove cleans it
    if ($pairId !== '') {
        destroyPair($pairId);
    }
    jexit(200, ['ok' => true]);
}

if ($path === '/reap' && $method === 'POST') {
    $maxAge = (int) ($input['max_age'] ?? 3600);
    $now = time();
    $killed = [];
    $pairs  = [];
    foreach (runningLabs() as $c) {
        $created = (int) ($c['Labels']['lab.created'] ?? 0);
        if ($created > 0 && ($now - $created) > $maxAge) {
            docker('POST', '/containers/' . $c['Id'] . '/stop?t=2');
            $killed[] = $c['Id'];
            $pair = (string) ($c['Labels']['lab.pair'] ?? '');
            if ($pair !== '') {
                $pairs[$pair] = true;  // remove its private network below
            }
        }
    }
    // Both halves of a pair share lab.created, so they reap together.
    if ($pairs !== []) {
        usleep(1500000);
        foreach (array_keys($pairs) as $pair) {
            docker('DELETE', '/networks/pair-' . $pair);
        }
    }
    jexit(200, ['ok' => true, 'reaped' => count($killed)]);
}

if ($path === '/private-nets' && $method === 'POST') {
    // The broker cannot touch the host firewall: the list is written to the
    // directory the gateway shares with the host, and lab-node-guard.sh turns it
    // into rules.  Entries are validated here and again by that script.
    $restrict = !empty($input['restrict']);
    // 'all' opens the list to every lab, filtered labs included.
    $allLabs  = !empty($input['all']);
    $cidrs = [];
    foreach ((array) ($input['cidrs'] ?? []) as $c) {
        $c = trim((string) $c);
        if (!preg_match('/^(\d{1,3})\.(\d{1,3})\.(\d{1,3})\.(\d{1,3})\/(\d{1,2})$/', $c, $m)) {
            jexit(400, ['error' => 'not an IPv4 CIDR']);
        }
        if (max((int) $m[1], (int) $m[2], (int) $m[3], (int) $m[4]) > 255 || (int) $m[5] < 8 || (int) $m[5] > 32) {
            jexit(400, ['error' => 'CIDR out of range']);
        }
        $cidrs[$c] = true;
    }
    if (count($cidrs) > 64) {
        jexit(400, ['error' => 'too many networks']);
    }
    $list = "# Generated by the LMS (approved private networks for labs). Do not edit by hand.\n"
          . 'restrict=' . ($restrict ? '1' : '0') . "\n"
          . 'all=' . ($allLabs ? '1' : '0') . "\n"
          . implode('', array_map(static fn ($c) => $c . "\n", array_keys($cidrs)));

    $cid = findContainer('aptproxy');
    if ($cid === '') {
        jexit(502, ['error' => 'gateway container not found']);
    }
    // Write then rename, so the guard never reads half a file.  Not named
    // .conf, or the gateway would try to parse it.
    $code = dockerExecCode($cid, ['sh', '-c',
        'printf %s "$1" > /etc/squid/lab.d/.private-net.tmp && chmod 644 /etc/squid/lab.d/.private-net.tmp'
        . ' && mv -f /etc/squid/lab.d/.private-net.tmp /etc/squid/lab.d/private-net.list', 'sh', $list]);
    if ($code !== 0) {
        jexit(502, ['error' => 'could not store the list']);
    }
    jexit(200, ['ok' => true, 'restrict' => $restrict, 'all' => $allLabs, 'networks' => count($cidrs)]);
}

if ($path === '/net-rules' && $method === 'POST') {
    // Rewrite the gateway's rule config, then restart it (a reconfigure cannot
    // open new ports).
    $rules = is_array($input['rules'] ?? null) ? $input['rules'] : [];
    $conf  = "# Generated by the LMS lab internet-access rules. Do not edit by hand.\n";
    foreach ($rules as $rule) {
        $slug = (string) ($rule['slug'] ?? '');
        $port = (int) ($rule['port'] ?? 0);
        if (!preg_match('/^[a-z0-9-]+$/', $slug) || $port < 1 || $port > 65535) {
            continue;
        }
        $domains = [];
        foreach ((array) ($rule['domains'] ?? []) as $d) {
            $d = strtolower(trim((string) $d));
            if ($d !== '' && preg_match('/^[a-z0-9.*_-]+$/', $d)) {
                $domains[] = $d;
            }
        }
        if ($domains === []) {
            continue;
        }
        $conf .= "http_port {$port} name={$slug}\n"
               . "acl port_{$slug} myportname {$slug}\n"
               . "acl dom_{$slug} dstdomain " . implode(' ', $domains) . "\n"
               . "http_access allow port_{$slug} dom_{$slug}\n\n";
    }

    $cid = findContainer('aptproxy');
    if ($cid === '') {
        jexit(502, ['error' => 'gateway container not found']);
    }
    // Validate before restarting: a config Squid rejects (for example a domain
    // listed as both '.example.com' and 'example.com') would take the gateway
    // down, and a restarting container cannot be exec'd into for repair.
    dockerExec($cid, ['sh', '-c',
        'cp -f /etc/squid/lab.d/rules.conf /etc/squid/lab.d/.rules.conf.last 2>/dev/null || true'], true);

    dockerExec($cid, ['sh', '-c', 'printf %s "$1" > /etc/squid/lab.d/rules.conf', 'sh', $conf], true);

    $code = dockerExecCode($cid, ['squid', '-k', 'parse', '-f', '/etc/squid/squid.conf']);
    if ($code !== 0) {
        // Put the last working ruleset back; the gateway was never restarted.
        dockerExec($cid, ['sh', '-c',
            'cp -f /etc/squid/lab.d/.rules.conf.last /etc/squid/lab.d/rules.conf 2>/dev/null || '
            . ': > /etc/squid/lab.d/rules.conf'], true);
        jexit(422, [
            'error'       => $code === null
                ? 'could not validate the new rules against the gateway'
                : 'the gateway rejected the new rules',
            'rolled_back' => true,
            'hint'        => 'a domain list may contain both ".example.com" and "example.com"',
        ]);
    }

    [$st, $r] = docker('POST', '/containers/' . $cid . '/restart?t=5');
    if ($st >= 300) {
        jexit(502, ['error' => 'gateway reload failed', 'detail' => $r]);
    }

    jexit(200, ['ok' => true, 'rules' => count($rules)]);
}

jexit(404, ['error' => 'not found']);
