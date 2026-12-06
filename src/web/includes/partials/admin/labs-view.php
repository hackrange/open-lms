<?php
/**
 * Live Labs admin view. Three tabbed sections: the lab-node pool, the lab-image
 * catalogue, and the internet-access rules. Secrets are write-only (blank keeps
 * the stored value).
 *
 * Author: Tim Rice
 */

declare(strict_types=1);
if (!defined('APP_ROOT')) { return; }

use Lms\LabNodeService;
use Lms\GuacamoleService;
use Lms\LabNetRuleService;
use Lms\PveNodeService;
use Lms\Encryption;

$nodes    = LabNodeService::listNodes();
$editId   = (int) ($_GET['edit'] ?? 0);
$editNode = $editId > 0 ? LabNodeService::getNode($editId) : null;

// Proxmox servers (VM labs / exams).
$pveNodes    = PveNodeService::all();
$pveEditId   = (int) ($_GET['editpve'] ?? 0);
$pveEditNode = $pveEditId > 0 ? PveNodeService::getNode($pveEditId) : null;
$pv   = static fn (string $k, $d = '') => $pveEditNode !== null ? (string) ($pveEditNode[$k] ?? $d) : (string) $d;
// Stored secrets are never sent to the browser; a blank field keeps the stored value.
$pdec = static fn (string $f) => $pveEditNode !== null && trim((string) ($pveEditNode[$f] ?? '')) !== ''
    ? "\0stored" : '';

/** Value helper for the node form (empty for the add form). */
$v = static fn (string $k, $default = '') => $editNode !== null ? (string) ($editNode[$k] ?? $default) : (string) $default;

/** Whether a secret is on file. The value itself is never sent to the page. */
$dec = static fn (string $encField) => $editNode !== null && trim((string) ($editNode[$encField] ?? '')) !== ''
    ? "\0stored" : '';

/** A password input with a reveal (eye) toggle. */
$secretField = static function (string $id, string $name, string $value): void {
    $onFile = $value === "\0stored";
    $value  = '';
    ?>
    <div style="position:relative;">
        <input class="form-control" id="<?= e($id) ?>" type="password" name="<?= e($name) ?>"
               value="<?= e($value) ?>" autocomplete="new-password" style="padding-right:40px;"
               placeholder="<?= $onFile ? 'On file. Leave blank to keep it.' : '' ?>">
        <button type="button" class="secret-eye" tabindex="-1" aria-label="Show or hide value"
                style="position:absolute; right:8px; top:50%; transform:translateY(-50%); background:none;
                       border:none; cursor:pointer; color:var(--muted); padding:0; line-height:1;">
            <i class="bi bi-eye"></i>
        </button>
    </div>
    <?php
};

// Lab image being edited: pre-fills the image form with its current tag + label.
$labImages = GuacamoleService::labImages();
$editImg   = trim((string) ($_GET['editimg'] ?? ''));
$editImgLabel = ($editImg !== '' && array_key_exists($editImg, $labImages))
    ? (string) $labImages[$editImg] : '';

// Which tab to open first: follow the edit flows and the #net-rules anchor.
$editRule    = LabNetRuleService::rules()[(string) ($_GET['editrule'] ?? '')] ?? null;
$initialTab  = $pveEditNode !== null ? 'pve'
             : ($editImg !== '' ? 'images'
             : ($editRule !== null ? 'rules' : 'nodes'));
?>
<div class="tab-nav" style="display:flex; gap:6px; border-bottom:2px solid var(--border); margin-bottom:18px;">
    <?php foreach (['nodes' => 'Lab nodes', 'images' => 'Lab images', 'pve' => 'Proxmox servers', 'rules' => 'Internet access rules'] as $key => $label): ?>
        <button type="button" class="lab-tab-btn" data-tab="<?= e($key) ?>"
                style="background:none; border:none; border-bottom:3px solid transparent; padding:8px 14px;
                       cursor:pointer; font-weight:600; color:var(--muted);">
            <?= e($label) ?>
        </button>
    <?php endforeach; ?>
</div>

<!-- ============================================================ Lab nodes -->
<div class="lab-tab-panel" data-tab="nodes">
<div class="card">
    <h3><i class="bi bi-hdd-network"></i> Lab nodes</h3>
    <p class="muted">
        Servers that run disposable live-lab containers.  A <strong>Local</strong> node runs on this host;
        a <strong>Remote</strong> node points at another machine's broker.  Add several to form a pool that
        the LMS load-balances across.  <strong>Capacity</strong> is the maximum concurrent labs a node will run.
    </p>
    <?php if ($nodes !== []): ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <thead><tr>
                <?php foreach (['Name', 'Mode', 'Broker', 'Guacamole', 'Capacity', 'Enabled', ''] as $h): ?>
                    <th style="text-align:left; border-bottom:1px solid var(--border); padding:6px;"><?= e($h) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($nodes as $n): ?>
                <tr<?= $editNode !== null && (int) $n['id'] === (int) $editNode['id'] ? ' style="background:var(--box);"' : '' ?>>
                    <td style="padding:6px;"><?= e((string) $n['name']) ?></td>
                    <td style="padding:6px;"><?= $n['mode'] === 'remote' ? 'Remote server' : 'Local (this host)' ?></td>
                    <td style="padding:6px;"><code><?= e((string) $n['broker_url']) ?></code>
                        <?php if (\Lms\NodeTls::isPlainRemote((string) $n['broker_url']) || \Lms\NodeTls::isPlainRemote((string) ($n['guac_api_url'] ?? ''))): ?>
                            <br><small style="color:var(--warning, #b26a00);"><i class="bi bi-unlock"></i> Unencrypted to another host. Use https:// and the certificate fingerprint.</small>
                        <?php elseif (!empty($n['tls_fingerprint'])): ?>
                            <br><small class="muted"><i class="bi bi-lock"></i> Certificate pinned</small>
                        <?php endif; ?></td>
                    <td style="padding:6px;"><code><?= e((string) $n['guac_base_url']) ?></code></td>
                    <td style="padding:6px; text-align:center;"><?= (int) $n['capacity'] ?></td>
                    <td style="padding:6px; text-align:center;"><?= $n['enabled'] ? 'yes' : 'no' ?></td>
                    <td style="padding:6px; white-space:nowrap;">
                        <a class="btn btn-secondary" href="/admin/labs.php?edit=<?= (int) $n['id'] ?>">Edit</a>
                        <form method="post" style="display:inline;"<?= $n['enabled'] ? ' data-confirm="Disable this node? New labs will go to the other enabled nodes."' : '' ?>><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="toggle_node">
                            <input type="hidden" name="node_id" value="<?= (int) $n['id'] ?>">
                            <input type="hidden" name="enable" value="<?= $n['enabled'] ? '0' : '1' ?>">
                            <button class="btn btn-secondary" type="submit"><?= $n['enabled'] ? 'Disable' : 'Enable' ?></button>
                        </form>
                        <form method="post" style="display:inline;"><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="test_node">
                            <input type="hidden" name="node_id" value="<?= (int) $n['id'] ?>">
                            <button class="btn btn-secondary" type="submit">Test</button>
                        </form>
                        <form method="post" style="display:inline;" data-confirm="Remove this node?" data-confirm-danger><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="delete_node">
                            <input type="hidden" name="node_id" value="<?= (int) $n['id'] ?>">
                            <button class="btn btn-secondary" type="submit">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php else: ?>
        <p class="muted">No lab nodes yet. Add one below.</p>
    <?php endif; ?>
</div>

<div class="card">
    <h3><?= $editNode !== null ? 'Edit node: ' . e((string) $editNode['name']) : 'Add a node' ?></h3>
    <p class="muted" style="font-size:0.85rem;">Leave secret fields blank to keep the stored value.</p>

    <details style="margin:8px 0 14px;">
        <summary style="cursor:pointer; color:var(--brand); font-weight:600;">Where do these values come from?</summary>
        <div class="muted" style="font-size:0.88rem; margin-top:8px; line-height:1.55;">
            <p style="margin-top:0;">You do not make these up.  When you turn a server into a lab node by
            running <code>deploy_broker.sh</code> on it, the installer generates every secret for you and prints
            a <strong>"LAB NODE READY"</strong> block at the end.  Copy each line from that block into the
            matching field below; the block uses the same labels as this form.  Leave
            <strong>Remote broker auth (optional)</strong> blank.  Saving under the name of an existing node
            updates that node.  A new installation has no node until you add one; the values of a node on
            this server are in <code>labs/.env</code> in its lab folder.</p>
            <p>After saving, click <strong>Test</strong> in the node's row.  Test checks the Broker URL, the
            shared secret and the certificate fingerprint.  It does not check the two Guacamole addresses or
            the JSON secret; launching a lab from a lesson is the real proof.</p>
        </div>
    </details>
    <form method="post">
        <?= csrfField() ?>
        <input type="hidden" name="lab_action" value="save_node">
        <?php if ($editNode !== null): ?><input type="hidden" name="id" value="<?= (int) $editNode['id'] ?>"><?php endif; ?>
        <div class="card-grid">
            <div class="form-group"><label for="ln_name">Name</label>
                <input class="form-control" id="ln_name" name="name" required value="<?= e($v('name')) ?>" placeholder="local"></div>
            <div class="form-group"><label for="ln_mode">Mode</label>
                <select class="form-control" id="ln_mode" name="mode">
                    <option value="local" <?= $v('mode', 'local') === 'local' ? 'selected' : '' ?>>Local (this host)</option>
                    <option value="remote" <?= $v('mode') === 'remote' ? 'selected' : '' ?>>Remote server</option>
                </select></div>
            <div class="form-group"><label for="ln_broker">Broker URL</label>
                <input class="form-control" id="ln_broker" name="broker_url" value="<?= e($v('broker_url')) ?>" placeholder="http://broker:9000  or  https://10.0.0.5:9443"></div>
            <div class="form-group"><label for="ln_secret">Broker shared secret</label>
                <?php $secretField('ln_secret', 'broker_secret', $dec('broker_secret_enc')); ?></div>
            <div class="form-group"><label for="ln_guac">Guacamole URL (TLS front)</label>
                <input class="form-control" id="ln_guac" name="guac_base_url" value="<?= e($v('guac_base_url')) ?>" placeholder="https://guac-tls"></div>
            <div class="form-group"><label for="ln_api">Guacamole API URL</label>
                <input class="form-control" id="ln_api" name="guac_api_url" value="<?= e($v('guac_api_url')) ?>" placeholder="http://guacamole:8080  or  https://10.0.0.5:8443"></div>
            <div class="form-group"><label for="ln_fp">Node certificate fingerprint (SHA-256)</label>
                <input class="form-control" id="ln_fp" name="tls_fingerprint" value="<?= e($v('tls_fingerprint')) ?>" placeholder="AB:CD:EF:..." autocomplete="off" spellcheck="false">
                <small class="muted">Paste the fingerprint the installer printed. The LMS then accepts only that certificate from this node, for its own calls and for the students' lab screens. Leave blank only for a certificate signed by a public authority; the lab screens are then not checked.</small></div>
            <div class="form-group"><label for="ln_json">Guacamole JSON secret (32 hex)</label>
                <?php $secretField('ln_json', 'json_secret', $dec('json_secret_enc')); ?></div>
            <div class="form-group"><label for="ln_cap">Capacity (max concurrent labs)</label>
                <input class="form-control" id="ln_cap" type="number" name="capacity" min="1" value="<?= e($v('capacity', '10')) ?>"></div>
        </div>
        <fieldset style="border:1px solid var(--border); border-radius:6px; padding:10px; margin:10px 0;">
            <legend style="font-size:0.85rem; padding:0 6px;">Remote broker auth (optional)</legend>
            <div class="card-grid">
                <div class="form-group"><label for="ln_user">Username</label>
                    <input class="form-control" id="ln_user" name="broker_user" value="<?= e($v('broker_user')) ?>"></div>
                <div class="form-group"><label for="ln_pass">Password</label>
                    <?php $secretField('ln_pass', 'broker_pass', $dec('broker_pass_enc')); ?></div>
                <div class="form-group"><label for="ln_totp">TOTP secret</label>
                    <?php $secretField('ln_totp', 'broker_totp', $dec('broker_totp_enc')); ?></div>
            </div>
        </fieldset>
        <div class="form-group"><label><input type="checkbox" name="enabled" value="1" <?= ($editNode === null || $editNode['enabled']) ? 'checked' : '' ?>> Enabled</label></div>
        <button class="btn" type="submit"><i class="bi bi-save"></i> <?= $editNode !== null ? 'Save changes' : 'Add node' ?></button>
        <?php if ($editNode !== null): ?>
            <a class="btn btn-secondary" href="/admin/labs.php">Cancel</a>
        <?php endif; ?>
    </form>
</div>
</div><!-- /nodes -->

<!-- =========================================================== Lab images -->
<div class="lab-tab-panel" data-tab="images" hidden>
<div class="card">
    <h3><i class="bi bi-disc"></i> Lab images</h3>
    <p class="muted">
        The machine images an author may attach to a lesson's <strong>Try It Now</strong> lab.
        The value on the left is the image's Docker tag; the label on the right is what authors
        pick from in the lesson editor.  This list is only a menu: the lab node installer builds
        <code>kali-lab-ssh</code> and <code>kali-lab-gui</code> and no other image.  Each image must be present on <strong>every</strong> lab node
        under the same tag &mdash; the recommended way is to build/commit it once and distribute it
        through the image registry (<code>docker push</code> once, then <code>docker pull</code> on
        each node and retag), so all nodes run byte-identical images.
    </p>
    <?php $registry = trim((string) \Lms\Settings::get('labs.registry')); ?>
    <p class="muted" style="margin-top:-6px;">
        <i class="bi bi-hdd-stack"></i> Image registry:
        <?php if ($registry !== ''): ?><code><?= e($registry) ?></code><?php else: ?>
            <span>not set</span> &mdash; set one below to record where these images are distributed from.
        <?php endif; ?>
    </p>
    <?php if ($labImages !== []): ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <thead><tr>
                <?php foreach (['Image (Docker tag)', 'Menu label', ''] as $h): ?>
                    <th style="text-align:left; border-bottom:1px solid var(--border); padding:6px;"><?= e($h) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($labImages as $tag => $label): ?>
                <tr<?= $tag === $editImg ? ' style="background:var(--surface-2, rgba(215,17,5,.06));"' : '' ?>>
                    <td style="padding:6px;"><code><?= e((string) $tag) ?></code></td>
                    <td style="padding:6px;"><?= e((string) $label) ?></td>
                    <td style="padding:6px; white-space:nowrap; text-align:right;">
                        <a class="btn btn-secondary" href="/admin/labs.php?editimg=<?= e(rawurlencode((string) $tag)) ?>#lab-image-form">Edit</a>
                        <form method="post" style="display:inline;" data-confirm="Remove this image from the allowlist?" data-confirm-danger><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="remove_image">
                            <input type="hidden" name="image_tag" value="<?= e((string) $tag) ?>">
                            <button class="btn btn-secondary" type="submit">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php endif; ?>

    <form method="post" style="margin-top:14px;" id="lab-image-form">
        <?= csrfField() ?>
        <input type="hidden" name="lab_action" value="add_image">
        <input type="hidden" name="orig_image_tag" value="<?= e($editImg) ?>">
        <h4 style="margin:0 0 8px;"><?= $editImg !== '' ? 'Edit image' : 'Add image' ?></h4>
        <div class="card-grid">
            <div class="form-group"><label for="li_tag">Image (Docker tag)</label>
                <input class="form-control" id="li_tag" name="image_tag" required placeholder="my-lab:latest"
                       value="<?= e($editImg) ?>"></div>
            <div class="form-group"><label for="li_label">Menu label</label>
                <input class="form-control" id="li_label" name="image_label" placeholder="My Custom Lab"
                       value="<?= e($editImgLabel) ?>"></div>
        </div>
        <button class="btn" type="submit">
            <i class="bi bi-<?= $editImg !== '' ? 'save' : 'plus-lg' ?>"></i> <?= $editImg !== '' ? 'Save changes' : 'Add image' ?>
        </button>
        <?php if ($editImg !== ''): ?>
            <a class="btn btn-secondary" href="/admin/labs.php#lab-image-form">Cancel</a>
        <?php endif; ?>
    </form>

    <form method="post" style="margin-top:16px; border-top:1px solid var(--border); padding-top:14px;">
        <?= csrfField() ?>
        <input type="hidden" name="lab_action" value="save_registry">
        <div class="form-group" style="max-width:520px;">
            <label for="li_registry">Image registry (for distribution notes)</label>
            <input class="form-control" id="li_registry" name="labs_registry"
                   value="<?= e($registry) ?>" placeholder="dockerregistry.example.com">
        </div>
        <button class="btn btn-secondary" type="submit"><i class="bi bi-hdd-stack"></i> Save registry</button>
    </form>
</div>
</div><!-- /images -->

<!-- ============================================== Internet access rules -->
<div class="lab-tab-panel" data-tab="rules" hidden>
<div class="card" id="net-rules">
    <h3><i class="bi bi-shield-lock"></i> Internet access rules</h3>
    <p class="muted">
        Egress policies an author can pick for a lesson's <strong>Try It Now</strong> lab.  A rule lets the
        lab reach <strong>only</strong> the domains you list (through each node's filtered gateway) and nothing
        else, so learners can, say, run <code>apt update</code> or <code>pip install</code> without the box
        getting open internet.  <strong>None</strong> and <strong>Full</strong> are always available too.
        Saving a rule pushes it to every enabled node's gateway automatically.
    </p>

    <?php $rules = LabNetRuleService::rules(); ?>
    <div style="overflow-x:auto;">
    <table style="width:100%; border-collapse:collapse;">
        <thead><tr>
            <?php foreach (['Rule', 'Allowed domains', 'Gateway port', ''] as $h): ?>
                <th style="text-align:left; border-bottom:1px solid var(--border); padding:6px;"><?= e($h) ?></th>
            <?php endforeach; ?>
        </tr></thead>
        <tbody>
        <?php foreach ($rules as $slug => $rule): ?>
            <tr>
                <td style="padding:6px;">
                    <?= e((string) $rule['name']) ?>
                    <?php if (!empty($rule['builtin'])): ?><span class="muted" style="font-size:0.78rem;">(built-in)</span><?php endif; ?>
                </td>
                <td style="padding:6px;"><code style="font-size:0.82rem;"><?= e(implode(' ', (array) $rule['domains'])) ?></code></td>
                <td style="padding:6px; text-align:center;"><?= (int) $rule['port'] ?><?php if (!empty($rule['nat'])): ?><br><span class="muted" style="font-size:0.72rem;">+ lab services</span><?php endif; ?></td>
                <td style="padding:6px; white-space:nowrap; text-align:right;">
                    <a class="btn btn-secondary" href="/admin/labs.php?editrule=<?= e((string) $slug) ?>#net-rules">Edit</a>
                    <?php if (empty($rule['builtin'])): ?>
                        <form method="post" style="display:inline;" data-confirm="Remove this rule?" data-confirm-danger><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="delete_net_rule">
                            <input type="hidden" name="rule_slug" value="<?= e((string) $slug) ?>">
                            <button class="btn btn-secondary" type="submit">Remove</button>
                        </form>
                    <?php endif; ?>
                </td>
            </tr>
        <?php endforeach; ?>
        </tbody>
    </table>
    </div>

    <?php $editIsBuiltin = $editRule !== null && !empty($editRule['builtin']); ?>
    <form method="post" style="margin-top:14px;">
        <?= csrfField() ?>
        <input type="hidden" name="lab_action" value="save_net_rule">
        <?php if ($editRule !== null): ?><input type="hidden" name="rule_slug" value="<?= e((string) $editRule['slug']) ?>"><?php endif; ?>
        <h4 style="margin:0 0 8px;"><?= $editRule !== null ? 'Edit rule: ' . e((string) $editRule['name']) : 'Add a rule' ?></h4>
        <div class="card-grid">
            <div class="form-group"><label for="nr_name">Rule name</label>
                <input class="form-control" id="nr_name" name="rule_name" <?= $editIsBuiltin ? 'readonly' : 'required' ?>
                       value="<?= e($editRule !== null ? (string) $editRule['name'] : '') ?>" placeholder="Python packages (PyPI)"></div>
            <div class="form-group"><label for="nr_pin">Apt mirror pin (optional)</label>
                <input class="form-control" id="nr_pin" name="rule_apt_pin"
                       value="<?= e($editRule !== null ? (string) $editRule['apt_pin'] : '') ?>" placeholder="https://kali.download/kali">
                <span class="muted" style="font-size:0.78rem;">Only for package-manager rules that need apt pinned to one mirror.  Leave blank otherwise.</span></div>
        </div>
        <div class="form-group">
            <label style="font-weight:normal;">
                <input type="checkbox" name="rule_nat" value="1"
                       <?= ($editRule !== null && !empty($editRule['nat'])) ? 'checked' : '' ?>
                       <?= $editIsBuiltin ? 'disabled' : '' ?>>
                Also allow direct access to the lab services host
            </label>
            <span class="muted" style="font-size:0.78rem; display:block;">
                For course labs that use Kubernetes, the lab Git server or the lab package registry.
                Those speak TLS on ports the gateway cannot carry, so the lab reaches that one host
                directly; the host firewall still blocks every other destination.  This needs extra setup
                on every lab node (the <code>lab-fwnet</code> network and the <code>lab-egress-allowlist</code>
                script), which the node installer does not do.  Without it the lab starts with the allowlist only.
            </span>
        </div>
        <div class="form-group"><label for="nr_domains">Allowed domains</label>
            <textarea class="form-control" id="nr_domains" name="rule_domains" rows="3"
                      placeholder="pypi.org files.pythonhosted.org .pythonhosted.org"><?= e($editRule !== null ? implode(' ', (array) $editRule['domains']) : '') ?></textarea>
            <span class="muted" style="font-size:0.78rem;">Space, comma or newline separated.  A leading dot (<code>.kali.org</code>) matches all subdomains.</span></div>
        <button class="btn" type="submit"><i class="bi bi-save"></i> <?= $editRule !== null ? 'Save rule' : 'Add rule' ?></button>
        <?php if ($editRule !== null): ?><a class="btn btn-secondary" href="/admin/labs.php#net-rules">Cancel</a><?php endif; ?>
    </form>
    <form method="post" style="margin-top:10px;"><?= csrfField() ?>
        <input type="hidden" name="lab_action" value="sync_net_rules">
        <button class="btn btn-secondary" type="submit"><i class="bi bi-arrow-repeat"></i> Re-sync rules to all nodes</button>
    </form>
</div>

<div class="card" id="private-nets">
    <h3><i class="bi bi-diagram-3"></i> Private networks labs may reach</h3>
    <p class="muted">
        List the private networks learners are meant to reach from a lab, for example a practice target network.
        A lesson whose lab has <strong>no internet</strong> or an <strong>Allow only</strong> rule reaches them when its
        author ticks <em>Also allow the approved private networks</em>; that lab still gets no other private address
        and no extra internet.  A lab with <strong>Full</strong> internet access is routed through its lab node, so it
        can reach every private network the node can reach, unless you turn the limit on below.
    </p>
    <?php $privRestricted = \Lms\LabPrivateNetService::restricted(); ?>
    <?php if (!$privRestricted): ?>
        <p class="alert alert-warning">The limit is off. Full internet labs can reach every private network their lab node can reach.</p>
    <?php endif; ?>
    <form method="post" action="/admin/labs.php#private-nets">
        <?= csrfField() ?>
        <input type="hidden" name="lab_action" value="save_private_nets">
        <label style="display:flex; gap:8px; align-items:center;">
            <input type="checkbox" name="lab_private_restrict" value="1"<?= $privRestricted ? ' checked' : '' ?>>
            Limit Full internet labs to the approved private networks (they keep the public internet)
        </label>
        <label style="display:flex; gap:8px; align-items:center; margin-top:8px;">
            <input type="checkbox" name="lab_private_all" value="1"<?= \Lms\LabPrivateNetService::allLabs() ? ' checked' : '' ?>>
            Let every lab reach the approved private networks, not only lessons that ask for them
        </label>
        <label for="lab_private_cidrs" style="display:block; margin-top:10px;">Approved private networks, one per line (IPv4 CIDR, /8 to /32)</label>
        <textarea class="form-control" id="lab_private_cidrs" name="lab_private_cidrs" rows="5" maxlength="4000"
                  placeholder="10.50.0.0/16&#10;192.168.40.25" style="max-width:420px; font-family:monospace;"><?= e(implode("\n", \Lms\LabPrivateNetService::cidrs())) ?></textarea>
        <p class="muted">
            The lab node's own broker and Guacamole ports stay closed to labs whatever is listed here.
            A node applies a change within a minute; labs that are already running are covered too.
        </p>
        <button class="btn" type="submit"><i class="bi bi-save"></i> Save</button>
    </form>
</div>
</div><!-- /rules -->

<!-- ====================================================== Proxmox servers -->
<div class="lab-tab-panel" data-tab="pve">
<div class="card">
    <h3><i class="bi bi-server"></i> Proxmox servers</h3>
    <p class="muted">
        Proxmox hosts that run pooled Rocky VMs for RHCSA practice labs and graded exams, each reached
        through its own <code>pve-broker</code>.  Add more servers here as the lab grows &mdash; a VM is
        allowed only if it is a member of the server's <strong>resource pool</strong>.  Secrets are
        write-only: leave a token blank when editing to keep the stored value.
    </p>
    <?php if ($pveNodes !== []): ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse;">
            <thead><tr>
                <?php foreach (['Name', 'Broker URL', 'Proxmox host', 'Pool', 'Template', 'Snapshot', 'VMs', 'On', ''] as $h): ?>
                    <th style="text-align:left; border-bottom:1px solid var(--border); padding:6px;"><?= e($h) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($pveNodes as $n): ?>
                <tr<?= $pveEditNode !== null && (int) $n['id'] === (int) $pveEditNode['id'] ? ' style="background:var(--box);"' : '' ?>>
                    <td style="padding:6px;"><?= e((string) $n['name']) ?></td>
                    <td style="padding:6px;"><code><?= e((string) $n['broker_url']) ?></code></td>
                    <td style="padding:6px;"><code><?= e((string) ($n['pve_host'] ?? '')) ?></code></td>
                    <td style="padding:6px;"><?= e((string) ($n['pool'] ?? '')) ?></td>
                    <td style="padding:6px; text-align:center;"><?= $n['template_vmid'] !== null ? (int) $n['template_vmid'] : '&mdash;' ?></td>
                    <td style="padding:6px;"><?= e((string) $n['snapshot']) ?></td>
                    <td style="padding:6px; font-size:0.82rem; white-space:nowrap;">
                        <?php $lc = PveNodeService::labelCounts((int) $n['id']); ?>
                        <?php if ($lc === []): ?>&mdash;<?php else: foreach ($lc as $lbl => $cnt): ?>
                            <div><?= e($lbl) ?>: <strong><?= (int) $cnt ?></strong></div>
                        <?php endforeach; endif; ?>
                    </td>
                    <td style="padding:6px; text-align:center;"><?= $n['enabled'] ? 'yes' : 'no' ?></td>
                    <td style="padding:6px; white-space:nowrap;">
                        <a class="btn btn-secondary" href="/admin/labs.php?editpve=<?= (int) $n['id'] ?>">Edit</a>
                        <form method="post" style="display:inline;"><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="test_pve_node">
                            <input type="hidden" name="pve_node_id" value="<?= (int) $n['id'] ?>">
                            <button class="btn btn-secondary" type="submit">Test</button>
                        </form>
                        <form method="post" style="display:inline;" title="Register this server's Proxmox-pool VMs (as Rocky RHCSA) into the allocation pool"><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="sync_pve_pool">
                            <input type="hidden" name="pve_node_id" value="<?= (int) $n['id'] ?>">
                            <input type="hidden" name="sync_label" value="rocky-rhcsa">
                            <button class="btn btn-secondary" type="submit">Sync pool</button>
                        </form>
                        <form method="post" style="display:inline;" data-confirm="Remove this Proxmox server?" data-confirm-danger><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="delete_pve_node">
                            <input type="hidden" name="pve_node_id" value="<?= (int) $n['id'] ?>">
                            <button class="btn btn-secondary" type="submit">Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
    <?php else: ?>
        <p class="muted">No Proxmox servers yet. Add one below.</p>
    <?php endif; ?>
</div>

<div class="card">
    <h3><?= $pveEditNode !== null ? 'Edit server: ' . e((string) $pveEditNode['name']) : 'Add a Proxmox server' ?></h3>
    <form method="post"><?= csrfField() ?>
        <input type="hidden" name="lab_action" value="save_pve_node">
        <?php if ($pveEditNode !== null): ?><input type="hidden" name="id" value="<?= (int) $pveEditNode['id'] ?>"><?php endif; ?>

        <div class="form-group"><label for="pn_name">Name</label>
            <input class="form-control" id="pn_name" name="name" value="<?= e($pv('name')) ?>" placeholder="pve1" required></div>

        <h4 style="margin:14px 0 6px;">LMS &rarr; broker</h4>
        <div class="form-group"><label for="pn_burl">Broker URL</label>
            <input class="form-control" id="pn_burl" name="broker_url" value="<?= e($pv('broker_url')) ?>" placeholder="https://10.0.0.5:9440" required>
            <small class="muted">Plain http:// is fine only when the broker runs on this host. For another host, use https:// and the fingerprint below.</small></div>
        <div class="form-group"><label for="pn_fp">Broker certificate fingerprint (SHA-256)</label>
            <input class="form-control" id="pn_fp" name="tls_fingerprint" value="<?= e($pv('tls_fingerprint')) ?>" placeholder="AB:CD:EF:..." autocomplete="off" spellcheck="false">
            <small class="muted">Paste the fingerprint the installer printed. The LMS then accepts only that certificate from this broker. Leave blank for a certificate signed by a public authority.</small></div>
        <div class="form-group"><label for="pn_cfp">Proxmox certificate fingerprint (SHA-256), for the exam console</label>
            <input class="form-control" id="pn_cfp" name="console_fingerprint" value="<?= e($pv('console_fingerprint')) ?>" placeholder="AB:CD:EF:..." autocomplete="off" spellcheck="false">
            <small class="muted">The exam console connects from the LMS to the Proxmox server itself. Paste the SHA-256 fingerprint Proxmox shows under the node's System, Certificates (pveproxy-ssl.pem, or pve-ssl.pem if that is the only one). The console then accepts only that certificate, or one issued by the same Proxmox cluster CA. Leave blank only when Proxmox has a certificate signed by a public authority; with neither, the console will not connect.</small></div>
        <div class="form-group"><label for="pn_btok">Broker token (X-Broker-Token)<?= $pveEditNode !== null ? ' <span class="muted">(blank keeps stored)</span>' : '' ?></label>
            <?php $secretField('pn_btok', 'broker_token', $pdec('broker_token_enc')); ?></div>

        <h4 style="margin:14px 0 6px;">Broker &rarr; Proxmox</h4>
        <div class="form-group"><label for="pn_host">Proxmox API host</label>
            <input class="form-control" id="pn_host" name="pve_host" value="<?= e($pv('pve_host')) ?>" placeholder="pve1.example.com:8006"></div>
        <div class="form-group"><label for="pn_node">Proxmox node name</label>
            <input class="form-control" id="pn_node" name="pve_node" value="<?= e($pv('pve_node')) ?>" placeholder="pve1"></div>
        <div class="form-group"><label for="pn_ptok">Proxmox API token (PVEAPIToken)<?= $pveEditNode !== null ? ' <span class="muted">(blank keeps stored)</span>' : '' ?></label>
            <?php $secretField('pn_ptok', 'pve_token', $pdec('pve_token_enc')); ?></div>
        <div class="form-group"><label for="pn_pool">Resource pool (the VM allowlist)</label>
            <input class="form-control" id="pn_pool" name="pool" value="<?= e($pv('pool')) ?>" placeholder="LMS"></div>
        <div class="form-group"><label for="pn_tmpl">Template VMID</label>
            <input class="form-control" id="pn_tmpl" type="number" name="template_vmid" value="<?= e($pv('template_vmid')) ?>" placeholder="872"></div>
        <div class="form-group"><label for="pn_snap">Baseline snapshot</label>
            <input class="form-control" id="pn_snap" name="snapshot" value="<?= e($pv('snapshot', 'clean-baseline')) ?>"></div>
        <div class="form-group"><label for="pn_cuser">Console user (PVE-realm, for noVNC)</label>
            <input class="form-control" id="pn_cuser" name="console_user" value="<?= e($pv('console_user')) ?>" placeholder="lms@pve"></div>
        <div class="form-group"><label for="pn_cpass">Console password<?= $pveEditNode !== null ? ' <span class="muted">(blank keeps stored)</span>' : '' ?></label>
            <?php $secretField('pn_cpass', 'console_pass', $pdec('console_pass_enc')); ?></div>
        <div class="form-group"><label><input type="checkbox" name="verify_ssl" value="1" <?= $pv('verify_ssl') === '1' ? 'checked' : '' ?>> Verify Proxmox TLS certificate</label></div>
        <div class="form-group"><label><input type="checkbox" name="enabled" value="1" <?= ($pveEditNode === null || $pv('enabled') === '1') ? 'checked' : '' ?>> Enabled</label></div>

        <button class="btn" type="submit"><i class="bi bi-save"></i> <?= $pveEditNode !== null ? 'Save server' : 'Add server' ?></button>
        <?php if ($pveEditNode !== null): ?><a class="btn btn-secondary" href="/admin/labs.php?tab=pve">Cancel</a><?php endif; ?>
    </form>
    <p class="muted" style="font-size:0.78rem; margin-top:10px;">
        The broker pulls its Proxmox + console credentials from the LMS using its token, so these values are
        the single source of truth.  Adding a server also requires its <code>pve-broker</code> to be running
        (see <code>labs/kvm/deploy-pve-broker.sh</code>).
    </p>

    <?php if ($pveEditNode !== null): ?>
        <hr style="border:none; border-top:1px solid var(--border); margin:16px 0;">
        <h4 style="margin:0 0 8px;">Registered VMs on <?= e((string) $pveEditNode['name']) ?></h4>
        <?php $pvms = PveNodeService::poolVms((int) $pveEditNode['id']); ?>
        <?php if ($pvms === []): ?>
            <p class="muted">No VMs registered yet &mdash; use "Register / relabel VMs" below, or "Sync pool".</p>
        <?php else: ?>
        <div style="overflow-x:auto;">
        <table style="width:100%; border-collapse:collapse; font-size:0.9rem;">
            <thead><tr>
                <?php foreach (['VMID', 'Label (edit + Save)', 'Status', ''] as $h): ?>
                    <th style="text-align:left; border-bottom:1px solid var(--border); padding:6px;"><?= e($h) ?></th>
                <?php endforeach; ?>
            </tr></thead>
            <tbody>
            <?php foreach ($pvms as $vm): $inUse = $vm['assignment_id'] !== null; ?>
                <tr>
                    <td style="padding:6px;"><?= (int) $vm['vmid'] ?></td>
                    <td style="padding:6px;">
                        <form method="post" style="display:flex; gap:6px;"><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="register_pve_vms">
                            <input type="hidden" name="reg_node_id" value="<?= (int) $pveEditNode['id'] ?>">
                            <input type="hidden" name="reg_vmids" value="<?= (int) $vm['vmid'] ?>">
                            <input class="form-control" name="reg_label" value="<?= e((string) $vm['label']) ?>"
                                   list="pool-labels" style="max-width:200px;">
                            <button class="btn btn-secondary" type="submit">Save</button>
                        </form>
                    </td>
                    <td style="padding:6px;"><?php // Holder closed or gone: the reaper resets it first, or the next sweep frees it. ?>
                        <?php $holderClosed = $inUse && in_array((string) ($vm['assignment_state'] ?? 'gone'), ['expired', 'ended', 'gone'], true); ?>
                        <?= !$inUse ? 'free' : '<span style="color:var(--brand,#d71105);">'
                            . ($holderClosed ? (\Lms\RhelExamService::reaperEnabled() ? 'waiting for reset' : 'being released') : 'in use') . '</span>' ?></td>
                    <td style="padding:6px;">
                        <form method="post" data-confirm="Remove VM <?= (int) $vm['vmid'] ?> from the allocation pool? (The Proxmox VM itself is not touched.)" data-confirm-danger><?= csrfField() ?>
                            <input type="hidden" name="lab_action" value="unregister_pve_vm">
                            <input type="hidden" name="reg_node_id" value="<?= (int) $pveEditNode['id'] ?>">
                            <input type="hidden" name="vmid" value="<?= (int) $vm['vmid'] ?>">
                            <button class="btn btn-secondary" type="submit" <?= $inUse ? 'disabled' : '' ?>>Remove</button>
                        </form>
                    </td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>
        </div>
        <p class="muted" style="font-size:0.78rem; margin-top:6px;">
            "Remove" only unregisters the VM from the LMS allocation pool; it does not delete the Proxmox VM.
        </p>
        <?php endif; ?>
    <?php endif; ?>
</div>

<div class="card">
    <h3><i class="bi bi-key"></i> VM console login</h3>
    <p class="muted">
        The password learners type on the console of a pooled VM. It is shown to them beside the console.
        Enter the same value the pool was seeded with (<code>STUDENT_PASSWORD</code> in the broker's settings).
        A lesson can still show its own login, for example for a Windows pool.
    </p>
    <form method="post" action="/admin/labs.php" style="display:flex; gap:8px; align-items:center; flex-wrap:wrap;">
        <?= csrfField() ?>
        <input type="hidden" name="lab_action" value="save_vm_console">
        <span class="muted">student /</span>
        <input class="form-control" type="text" name="vm_console_password" maxlength="64" autocomplete="off"
               value="<?= e(\Lms\RhelExamService::consolePass()) ?>" style="max-width:260px;">
        <button class="btn btn-secondary" type="submit"><i class="bi bi-save"></i> Save</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-recycle"></i> Automatic VM cleanup</h3>
    <?php $vmReaperOn = \Lms\RhelExamService::reaperEnabled(); ?>
    <p class="muted">
        When on, a scheduled job closes exam and practice sessions whose time has run out, then has the broker
        stop each VM and roll it back to its baseline before the VM returns to the pool. A VM that cannot be
        reset stays out of the pool and is tried again every 10 minutes. When off, a timed-out VM keeps
        running until the next learner is given it.
        Currently <strong><?= $vmReaperOn ? 'on' : 'off' ?></strong>.
    </p>
    <form method="post" action="/admin/labs.php">
        <?= csrfField() ?>
        <input type="hidden" name="lab_action" value="save_vm_reaper">
        <input type="hidden" name="enable" value="<?= $vmReaperOn ? '0' : '1' ?>">
        <button class="btn btn-secondary" type="submit">
            <i class="bi bi-power"></i> <?= $vmReaperOn ? 'Turn off' : 'Turn on' ?>
        </button>
    </form>
</div>

<?php if ($pveNodes !== []): ?>
<div class="card">
    <h3><i class="bi bi-hdd-stack"></i> Seed a VM pool</h3>
    <p class="muted">
        Clone and baseline new pooled Rocky VMs on a server (background job on its broker).  When they finish,
        click <strong>Sync pool</strong> on that server to register them.  VM identity is scoped per server,
        so each Proxmox host can use its own VMIDs (they need not be unique across servers).
    </p>
    <form data-confirm="Start cloning and baselining these VMs on the selected server?" data-confirm-button="Start seeding" method="post"><?= csrfField() ?>
        <input type="hidden" name="lab_action" value="seed_pve_pool">
        <div class="form-group"><label for="sd_node">Server</label>
            <select class="form-control" id="sd_node" name="seed_node_id">
                <?php foreach ($pveNodes as $n): ?>
                    <option value="<?= (int) $n['id'] ?>"><?= e((string) $n['name']) ?></option>
                <?php endforeach; ?>
            </select></div>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <div class="form-group" style="flex:1; min-width:110px;"><label for="sd_count">How many</label>
                <input class="form-control" id="sd_count" type="number" name="seed_count" value="5" min="1" max="50"></div>
            <div class="form-group" style="flex:1; min-width:130px;"><label for="sd_vmid">First VMID</label>
                <input class="form-control" id="sd_vmid" type="number" name="seed_start_vmid" placeholder="9100"></div>
            <div class="form-group" style="flex:1; min-width:130px;"><label for="sd_ipp">IP prefix</label>
                <input class="form-control" id="sd_ipp" name="seed_ip_prefix" placeholder="10.0.20." value="10.0.20."></div>
            <div class="form-group" style="flex:1; min-width:110px;"><label for="sd_ips">First octet</label>
                <input class="form-control" id="sd_ips" type="number" name="seed_ip_start" placeholder="101" min="2" max="254"></div>
        </div>
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <div class="form-group" style="flex:1; min-width:150px;"><label for="sd_np">Name prefix</label>
                <input class="form-control" id="sd_np" name="seed_name_prefix" value="rhcsa-"></div>
            <div class="form-group" style="flex:1; min-width:130px;"><label for="sd_ix">First name index</label>
                <input class="form-control" id="sd_ix" type="number" name="seed_index_start" value="1" min="1"></div>
        </div>
        <button class="btn" type="submit">
            <i class="bi bi-play-fill"></i> Start seeding</button>
    </form>
</div>

<div class="card">
    <h3><i class="bi bi-tags"></i> Register / relabel VMs</h3>
    <p class="muted">
        Register existing Proxmox VMs into the allocation pool with a <strong>label</strong> (what they are), or
        relabel ones already registered.  Use this for VMs you built yourself &mdash; for example Windows Server
        2022 or Windows 11 evals that you have snapshotted as <code>clean-baseline</code>.  The VMs must be members
        of the server's Proxmox resource pool and share the server's baseline snapshot name; a lesson then asks for
        this label.
    </p>
    <form method="post"><?= csrfField() ?>
        <input type="hidden" name="lab_action" value="register_pve_vms">
        <div style="display:flex; gap:10px; flex-wrap:wrap;">
            <div class="form-group" style="flex:1; min-width:150px;"><label for="rg_node">Server</label>
                <select class="form-control" id="rg_node" name="reg_node_id">
                    <?php foreach ($pveNodes as $n): ?>
                        <option value="<?= (int) $n['id'] ?>"><?= e((string) $n['name']) ?></option>
                    <?php endforeach; ?>
                </select></div>
            <div class="form-group" style="flex:1; min-width:170px;"><label for="rg_label">Label (what they are)</label>
                <input class="form-control" id="rg_label" name="reg_label" list="pool-labels" placeholder="win-2022"></div>
            <datalist id="pool-labels">
                <?php foreach (PveNodeService::poolLabels() as $k => $v): ?><option value="<?= e($k) ?>"><?= e($v) ?></option><?php endforeach; ?>
            </datalist>
        </div>
        <div class="form-group"><label for="rg_vmids">VMIDs</label>
            <input class="form-control" id="rg_vmids" name="reg_vmids" placeholder="9100-9105, 9110">
            <span class="muted" style="font-size:0.78rem;">Ranges and lists, space/comma separated.</span></div>
        <button class="btn" type="submit"><i class="bi bi-tag"></i> Register / relabel</button>
    </form>
</div>
<?php endif; ?>
</div><!-- /pve -->

<script nonce="<?= e(cspNonce()) ?>">
(function () {
    // Secret reveal toggles.
    document.querySelectorAll('.secret-eye').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = btn.parentNode.querySelector('input');
            var icon  = btn.querySelector('i');
            if (!input) { return; }
            var reveal = input.type === 'password';
            input.type = reveal ? 'text' : 'password';
            icon.className = reveal ? 'bi bi-eye-slash' : 'bi bi-eye';
        });
    });

    // Tabs.
    var btns   = document.querySelectorAll('.lab-tab-btn');
    var panels = document.querySelectorAll('.lab-tab-panel');
    function show(tab) {
        panels.forEach(function (p) { p.hidden = (p.getAttribute('data-tab') !== tab); });
        btns.forEach(function (b) {
            var on = b.getAttribute('data-tab') === tab;
            b.style.color = on ? 'var(--text)' : 'var(--muted)';
            b.style.borderBottomColor = on ? 'var(--brand, #d71105)' : 'transparent';
        });
    }
    btns.forEach(function (b) {
        b.addEventListener('click', function () { show(b.getAttribute('data-tab')); });
    });
    show(<?= json_encode($initialTab) ?>);
})();
</script>
