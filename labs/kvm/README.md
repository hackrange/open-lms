# Red Hat Performance-Exam Lab (KVM)

A disposable-VM platform for **RHCSA/RHCE performance labs**: each student gets a
fresh Rocky Linux VM (real root, real systemd, real disks), does exam-style tasks
against a timer, and is **automatically graded** by SSH checks that verify the VM.

This is separate from the container labs (which stay lightweight for the shell,
scripting, and packet-analysis lessons).  VMs are only for the tasks a container
cannot do: partitioning/LVM/mount/fstab, systemd services and timers, firewalld,
SELinux, swap, boot targets — i.e. the Red Hat exam objectives.

---

## Which Rocky ISO / image to download

The **current EX200 RHCSA exam is based on RHEL 10** (confirmed on Red Hat's exam
page), so use **Rocky Linux 10** (latest point release, `x86_64`) — the closest
free, 1:1 RHEL rebuild.  (AlmaLinux 10 is an equally valid alternative.)  RHEL
proper needs a per-machine subscription, which does not fit disposable labs.
Verify EX294 (RHCE) separately, as exams can transition versions at different
times; set `LMS_KVM_RHEL_VER=9` if you are targeting an older RHEL 9 exam.

> **Hardware note:** RHEL/Rocky 10 requires an **x86-64-v3** CPU baseline.  Any
> modern server is fine, but ensure the Proxmox VM CPU model (`host`, or a v3+
> model) exposes it, or the VM will not boot.

- **To build the host / KVM machine** (a "barebones Rocky box"): the minimal or
  DVD installer, `Rocky-10-latest-x86_64-minimal.iso` (or `-dvd1.iso`).
- **To build the exam-VM golden template**: the **GenericCloud qcow2**
  (`Rocky-10-GenericCloud-Base.latest.x86_64.qcow2`, ~545 MB) — cloud-init ready,
  the right base for templating.  (There is also a `-LVM` variant whose root is on
  LVM, closer to a default RHEL install; either works since students add their own
  spare disks for the storage tasks.)  We then add the desktop + exam tools to it.
- **If you want the exam VM to match the graphical exam environment**: install
  the GNOME desktop (RHEL's default) into the template — `dnf -y groupinstall
  "Server with GUI"` and `systemctl set-default graphical.target`.  Students then
  connect to a graphical console (VNC), same window manager as the real exam.

Get images from `https://rockylinux.org/download` (or a mirror).  Pin a specific
point release if you want every student on an identical build.

## Does the lab need internet access?

The tasks install packages (`dnf install httpd`, etc.), so the VM needs a
**package repository** — but that does **not** have to be the internet:

- **Simple:** give the VM outbound internet (NAT) so `dnf` reaches Rocky mirrors.
  The included lab network (`networks/labnet-rh.xml`) is NAT for this.
- **Faithful + more secure (recommended for real use):** the actual RHCSA exam is
  **offline with a local repo**.  Mirror BaseOS+AppStream once (`reposync`, ~25 GB)
  or serve the DVD as a repo, point the template at it, and run the exam VMs on an
  **isolated** network with no internet.  This matches the exam and keeps disposable
  student VMs off the wider network.

Either way, bake the common exam packages into the golden template so little or
no fetching is needed at exam time.

---

## Safety: the VMID allowlist (read this first)

These VMs run on **your production Proxmox**, so the integration is gated hard:

- `pve-broker.py` **refuses to start** unless you set `PVE_ALLOWED_MIN` /
  `PVE_ALLOWED_MAX` — the only VMID range it may ever touch.
- **Every** clone/config/disk/start/stop/**destroy** passes through
  `assert_allowed(vmid)`; anything outside the range is refused.
- New VMs are allocated only from inside that range (never Proxmox's global
  next-id).
- **Destroy has a second gate:** the VM's name must start with `EXAM_PREFIX`
  (default `exam-`), so the broker can only remove VMs it created.
- The **template VMID must be outside** the allowed range (enforced at startup),
  so it can never be modified or destroyed.
- **Back it with a scoped Proxmox API token:** create a dedicated user + token
  with privileges only on a **resource pool** that contains just the allowed
  VMID range.  Then even a bug here cannot let Proxmox act on other VMs — the
  code gate *and* the token scope must both permit an action.

Nothing in this system runs against Proxmox until you configure that allowlist
and token.

---

## Architecture

```
  LMS (PHP)  ──HTTP(+token)──▶  pve-broker.py  ──Proxmox API(token)──▶  Proxmox
     │                              │  clone template → cloud-init → start → IP
     │                              └─ grade-exam ──SSH(grader key)──▶ exam VM
     │
     └─ exam page: ~70% live console (VNC/console), ~30% task list + timer + Grade
```

- **Template** (one per distro/version): a Rocky 10 cloud-init image, optionally
  with GNOME + exam tools. Cloned per student (linked clone = instant, thin).
- **pve-broker.py**: provision/teardown over the Proxmox REST API, allowlist-gated.
- **cloud-init** (`cloud-init/*.tmpl`): sets up the `student` user (sudo, like the
  real exam) and installs the **grader's SSH key** so grading can log in.
- **grade-exam**: for each task in the exam JSON, runs its `check` over SSH as
  root; exit 0 = points earned. Emits a JSON scorecard (per-task + total +
  pass/fail at the exam's cut score).
- **exams/*.json**: the exam definitions (below).

## Exam definition format

`exams/<id>.json`:

```json
{
  "id": "example-exam", "title": "Example Exam", "cert": "RHCSA",
  "time_limit_minutes": 180,      // matches EX200 (RHCE/EX294 = 240)
  "pass_percent": 70,             // RHCSA cut = 210/300
  "data_disks": 2, "data_size_gb": 2,   // spare disks for storage/LVM tasks
  "tasks": [
    { "id": "...", "title": "...", "points": 20,
      "instructions": "shown to the student on the right panel",
      "check": "bash that exits 0 iff the task is satisfied (run as root on the VM)" }
  ]
}
```

`example-exam.json` ships as a short three-task example (hostname,
users/groups, partition+ext4+mount, LVM, swap, httpd enable, firewalld, SELinux,
setgid dir, cron, SUID search, timezone, tar backup, password aging).

Grade a VM by hand:

```
grade-exam --target <VM_IP> --key <grader_key> --exam exams/example-exam.json --no-hostkey --pretty
```

## Proxmox setup (recommended backend) — runbook

1. **Build the template** on the Proxmox host (once):
   ```
   TEMPLATE_VMID=9000 STORAGE=local-lvm BRIDGE=vmbr0 WITH_GUI=1 \
     bash proxmox/build-rocky-template.sh
   ```
   Downloads the Rocky 10 GenericCloud image, bakes in GNOME + common exam tools,
   attaches cloud-init, enables the guest agent, and converts it to a template.
   Its VMID (9000 here) must be **outside** the student allowlist range.

2. **Reserve the student VMID range** (e.g. `9001–9099`) and create a Proxmox
   **resource pool** containing just that range.

3. **Scoped API token**: create a user (e.g. `lms-exams@pve`) and an API token,
   and grant it `VM.Allocate/Config/PowerMgmt/Audit` **on that pool only** plus
   `Datastore.AllocateSpace` on the storage. Nothing else.

4. **Grader key** on the broker host: `ssh-keygen -t ed25519 -N '' -f
   /opt/lms-kvm/etc/grader_key`. cloud-init installs the `.pub` in each VM so the
   grader can log in; keep the private key on the broker host only.

5. **Run the broker** (on a small mgmt host or the LMS box) — every value is a
   gate; it will not start without the allowlist:
   ```
   PVE_HOST=pve.local:8006 PVE_NODE=pve1 \
   PVE_TOKEN='lms-exams@pve!lab=xxxxxxxx-....' \
   PVE_TEMPLATE_VMID=9000 PVE_ALLOWED_MIN=9001 PVE_ALLOWED_MAX=9099 \
   PVE_STORAGE=local-lvm PVE_BRIDGE=vmbr0 EXAM_PREFIX=exam- \
   EXAM_DIR=/opt/lms-kvm/exams BROKER_TOKEN=$(openssl rand -hex 32) \
   python3 bin/pve-broker.py
   ```

   Keep the broker off the open network. On the LMS host, set `BROKER_BIND` to
   the gateway address of the LMS container's own Docker network, so nothing
   else can reach it. On another host, set `BROKER_ALLOW_FROM` to the LMS host's
   address and `BROKER_TLS_CERT` / `BROKER_TLS_KEY` to a certificate, then enter
   an `https://` broker URL and the certificate's SHA-256 fingerprint in the LMS.
   `deploy-pve-broker.sh` does all of this for you (`--allow-from`).

6. **Exam lifecycle** (what the LMS calls, all with header `X-Broker-Token`):
   - `POST /provision {"exam":"example-exam"}` → clones a VM, returns
     `{vmid, ip, student_user, student_pass, time_limit_minutes, ready}`.
   - open the VM console (VNC) in the exam page; start the countdown.
   - `POST /grade {"vmid":9001,"exam":"example-exam"}` → runs the grader over
     SSH and returns the scorecard (per-task pass/fail, score, pass/fail at cut).
   - `POST /teardown {"vmid":9001}` → stops and destroys the VM (allowlist +
     `exam-` prefix gated).

## Standalone libvirt backend (alternative, no Proxmox)

`deploy_kvm_node.sh` sets up a single Rocky/Debian KVM host with libvirt directly
(downloads the golden image, builds an isolated NAT network, installs
`provision-vm`/`teardown-vm`/`grade-exam`). Good for a dedicated box without
Proxmox. CLI-driven; self-test is printed at the end of the deploy.

## The LMS exam page (to build next)

A performance exam in the LMS = a lesson type that:
- provisions a VM via the broker and shows its **console on ~70%** of the page
  (embedded VNC/console), with the **task list + countdown timer + "Grade" button
  on ~30%**;
- is **timed** to the exam length and auto-submits at zero;
- on Grade/submit, runs `grade-exam` and shows the scorecard (per-task pass/fail,
  score, pass/fail at the cut);
- tears the VM down afterward.

This front-end + `RhelExamService` + Guacamole/console wiring is the next phase.

---

## Status

Built (for review — nothing runs against Proxmox until you set the allowlist):
`pve-broker.py` (allowlist-gated Proxmox integration), `grade-exam` (SSH grader),
`exams/example-exam.json` (a short sample exam), `cloud-init/`, `networks/`,
`deploy_kvm_node.sh` + `provision-vm`/`teardown-vm` (standalone libvirt backend).

Pending: the Proxmox template build script, the local-repo/offline option, GNOME
in the template, and the LMS exam page (70/30 timed UI + scorecard).
