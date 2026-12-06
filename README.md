# LMS Platform

Author: Tim Rice
Version: 1.0.1

A self-contained Learning Management System delivered as a single Docker
container that runs Apache, PHP 8.5, and MariaDB together. Roles are admin,
instructor, and student. Authentication supports local login, local login with
TOTP, and SAML 2.0 single sign-on with SCIM 2.0 user provisioning. The look and
feel is clean and fully re-brandable.

## Features

- Courses organized into chapters and lessons, with student enrollment,
  instructor assignment, drip release, and completion certificates.
- Access requests for invitation-only courses: each course has its own
  application form (Course editor > "Edit the application form"). Add, edit,
  reorder, enable or disable questions, mark each one required or optional, or
  load a ready-made template. A sent application keeps the questions it
  answered, so later edits never change it.
- Lesson types: Video, Text, PDF, Audio, Download, Multimedia, Presentation,
  Quiz, Exam, Survey, Assignment, Guacamole lab, and Meetup (instructor-led
  meeting).
- Media library with uploads (video/audio/PDF/images/presentations/documents, up
  to 3 GB) shown with a live upload progress bar, plus **hyperlink assets** for
  linking courses to external documents or videos. All media is streamed through
  an access-controlled handler, never as static files.
- Graded assessments: a question builder (single/multiple choice, true/false,
  short text, essay), attempt limits, pass thresholds, a gradebook, and score
  and question-difficulty analytics.
- Reports and analytics: sign-in engagement (activity, time, locations) and
  course analytics (completion funnel, at-risk learners, assessment scores),
  filterable by an individual user or a student group via a type-ahead, with a
  per-group learner-progress roster.
- Student groups, instructor-led meetings (day/time scheduling), an in-LMS
  webmail client and system email over SMTP or Microsoft 365 Graph, email
  reminders, and Microsoft Teams integration.
- Role-based access control (admin, instructor, student) with a permissions
  editor, admin view-as impersonation, and ownership-scoped queries throughout.
- Local login, TOTP two-factor, optional self-signup with email verification (off by default), SAML
  single sign-on, and SCIM provisioning.
- Branding: application name, colors, logos, and favicon, all editable in the
  admin console.
- Backup and restore from the admin console: a database-only `.sql` dump or a
  portable `.tar.gz` archive that also bundles the media library and branding for
  one-step migration to another instance (see below).
- Built to OWASP standards and hardened against a professional penetration test:
  prepared statements, CSRF tokens, a strict Content Security Policy, `__Host-`
  secure cookies, HSTS, per-object authorization (no BOLA/IDOR), and a
  configurable web application firewall (see **Security and Lockdown**).

## Security and Lockdown

The admin **Lockdown** console configures a ModSecurity web application firewall
that runs two complementary models:

- **Known-bad filter**: the OWASP Core Rule Set (negative model), enforcing by
  default, with per-path exceptions for rich-content editors.
- **Positive security model (allowlist)**: allow only the application's known
  paths, HTTP methods, and parameter names and deny everything else. The
  allowlist is *learned* from real usage, staged in a detection-only mode until
  no legitimate request is flagged, then enforced. A default allowlist of the
  product's own pages and form fields ships with a fresh install. The model is
  off until you turn it on: run it in detection-only mode on your own site
  first, and enforce it once the detections list stays quiet.

Lockdown also manages IP allow/block rules, Cloudflare Turnstile CAPTCHA, login
and email-enumeration throttling, password policy and self-service reset, and a
detection log beside the searchable, exportable audit log. Rules are generated
to the persistent volume and applied by a privileged watcher that validates the
config before reloading, so a bad rule can never take the site down.

A summary of the security review of this release, written for auditors and
other reviewers, is in [docs/security-review-summary.docx](docs/security-review-summary.docx).
Report a security problem privately to the maintainers, not in a public issue.

## Install (one line)

You need a server running **Ubuntu 22.04 LTS or later** (24.04 and 26.04 are
tested), 2 CPU cores, 4 GB of memory and 20 GB of free disk, and a user that can
run `sudo`. The installer adds everything else that is missing: Docker Engine,
the Compose and Buildx plugins, git, and (if you ask for them) nginx and certbot.

```bash
curl -fsSL https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh | sudo bash
```

Run like that in a terminal, it asks a few questions (port, reverse proxy, host
name, HTTPS). To answer up front instead, put options after `bash -s --`:

```bash
# Public site with HTTPS from Let's Encrypt (the usual choice)
curl -fsSL https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh \
  | sudo bash -s -- --tls --domain lms.example.com --email you@example.com

# Only the app on a port of this server, no proxy, no questions
curl -fsSL https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh \
  | sudo bash -s -- --port 8080 --no-nginx --yes
```

The first build takes 5 to 15 minutes. When it finishes, the installer prints the
address and the **admin password** (user name `admin`). The password is shown on
screen once and is not written to the install log, so save it. The first sign-in
takes you straight to your profile page, and nothing else opens until you choose a
new password there. If you lose the password, run
`sudo bash /data/docker/lms/pass_reset.sh -u admin` (it asks you to confirm, then
prints a new one).

| Option | What it does |
|---|---|
| `--tls` | Get a free Let's Encrypt certificate and serve HTTPS. Needs `--domain` and `--email`. Installs nginx. |
| `--domain <name>` | The public host name, for example `lms.example.com`. Also sets the site address used in emailed links and on the single sign-on, SCIM and API setup pages. Without it that address stays a placeholder: re-run the installer with `--domain` before you set up single sign-on, SCIM or API clients. |
| `--email <address>` | Where Let's Encrypt sends expiry notices. |
| `--staging` | Use Let's Encrypt's staging CA: a test certificate browsers do not trust, with no rate limits. Good for a dry run. |
| `--nginx` / `--no-nginx` | Put an nginx reverse proxy in front, or not (default: not, unless `--tls`). |
| `--port <port>` | Host port the app is published on (default `8080`). |
| `--expose host\|network` | `host` (default) listens on `127.0.0.1` only; `network` listens on every interface. |
| `--version <ref>` | Git branch or tag to install (default `main`). |
| `--commit <sha>` | Refuse to build anything except this exact 40-character commit. |
| `--upgrade` | Upgrade an existing install. This is already what happens when one is found. |
| `--re-install` | Delete the existing install **and all of its data**, then install fresh. Asks you to type `DELETE`, unless `--yes` is also given. |
| `--yes` | Never prompt. With `--re-install` this also skips the `DELETE` confirmation. |

Environment variables: `LMS_DIR` (install directory, default `/data/docker/lms`),
`LMS_REPO_URL` (clone from a fork or mirror), `LMS_COMMIT` (same as `--commit`),
`LMS_ACME_SERVER` (a different ACME certificate authority).

### HTTPS with Let's Encrypt

Before you run the installer with `--tls`:

1. Create a DNS **A record** for your host name that points at the server's
   public IP address, and wait until `ping lms.example.com` shows that address.
2. Make sure ports **80** and **443** reach the server from the internet (cloud
   firewall or security group included). Let's Encrypt connects to port 80 to
   prove you control the name.

The installer then installs nginx and certbot, requests the certificate, turns on
the HTTP to HTTPS redirect, and enables automatic renewal (a systemd timer;
check it with `systemctl list-timers certbot.timer`). If the certificate cannot
be issued, the site still comes up on plain HTTP and the installer tells you
why; fix the cause and run the same command again.

If the app is published without HTTPS (`--no-nginx`), put your own
TLS-terminating proxy or load balancer in front before real users sign in. It
must send `X-Forwarded-Proto: https` and pass WebSocket upgrades (the live lab
console needs them). `deploy/nginx/lms.your-domain.com.conf` is a hardened
sample.

### Check the installer before you run it

The one-line form trusts the download. To verify it first, download the script
and its published SHA-256 checksum, compare, then run it:

```bash
curl -fsSLO https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh
curl -fsSLO https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh.sha256
sha256sum -c install.sh.sha256      # must print: install.sh: OK
sudo bash install.sh
```

The installer also protects the rest of the chain:

- Docker's package signing key is only trusted when it matches Docker's
  published fingerprint.
- The source is fetched with git, which names every file by a hash of its
  content, and is re-checked with `git fsck` before anything is built. The
  commit being built is printed; `--commit <sha>` refuses any other.
- The image build verifies what it downloads: FFmpeg and Composer against pinned
  SHA-256 checksums, the PHP package repository key against a pinned
  fingerprint, and PHP libraries against the hashes in `composer.lock`.

Maintainers: after editing `install.sh`, refresh the checksum with
`sha256sum install.sh > install.sh.sha256` in the same commit.

## Upgrade

Run the installer again. When it finds an existing install it **upgrades in
place** and never re-installs:

```bash
curl -fsSL https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh | sudo bash
```

It fetches the newest code for the version you are on, builds the new image
while the site stays up, takes a database backup, then restarts on the new image
(about 15 seconds of downtime). Users, courses, media, settings and certificates
are kept. Pass options (for example `--tls --domain ... --email ...`) to change
the deployment settings during the same run; with no options the current
settings are kept. `--version <ref>` moves to another branch or tag.

Database changes are applied automatically at start: the base schema
(`src/web/init-db/schema_1.0.1.sql`) loads only into an empty database, and
after that only new or changed idempotent migrations in
`src/web/sql_updates/*.sql` run, tracked by checksum.

## Re-install (start over)

```bash
curl -fsSL https://raw.githubusercontent.com/hackrange/open-lms/main/install.sh | sudo bash -s -- --re-install
```

This **permanently deletes** every account, course, grade, uploaded file and
setting, and the instance's encryption key, then installs an empty LMS with a new
admin password. The installer lists what will be lost and makes you type `DELETE`
first. It saves one last database dump under `/root/` before deleting; uploaded
media is not saved. If you only want the newest version, use the upgrade above.

## Manual install

```bash
sudo git clone https://github.com/hackrange/open-lms.git /data/docker/lms
cd /data/docker/lms
sudo git checkout main
# The compose file joins a network shared with the optional live-lab stack.
sudo docker network create guac-net
# Optional: set the public URL and host port for this deployment
sudo tee docker-compose.override.yml >/dev/null <<'YML'
services:
  lms:
    environment:
      APP_URL: "https://lms.example.com"
    ports: !override
      - "127.0.0.1:8080:8080"
YML
sudo docker compose build
sudo docker compose up -d
sudo docker exec lms grep ADMIN_PASSWORD /persistent/.secrets/passwords   # the generated admin password; the first sign-in must change it
```

This needs Docker Engine with the Compose plugin 2.24.4 or newer. Put a
TLS-terminating reverse proxy in front and forward to the published loopback
port (see the sample in `deploy/nginx/`).

## Persistence and migration

Two volumes hold state:

- `mariadb_data` mounts the live MariaDB data directory.
- `persistent` mounts `/persistent`, which holds configuration, branding,
  uploaded media (`/persistent/images`), and scheduled/shutdown database dumps
  (`/persistent/backups`).

There are two ways to move or recover an instance:

- **Copy the volume.** Copy the `persistent` volume over and start the same
  image. On first boot the entrypoint restores the latest verified dump and
  re-adopts the database password and encryption key from the carried-over config
  so encrypted data still decrypts.
- **Backup and restore in the admin console.** Create a database-only `.sql`
  dump or a full portable `.tar.gz` archive (database plus media and branding),
  download it, and upload-and-restore it on another instance. Restores take an
  automatic pre-restore snapshot first. Encrypted secrets (TOTP seeds, SAML/SCIM
  keys) only decrypt when the target shares the source `encryption.key`; a full
  archive records a key fingerprint and warns on a mismatch. The console page
  includes a step-by-step "migrating to a new instance" guide.

## Live Lab Server

The **Try It Now** button on a lesson boots a fresh, disposable container, drops
the learner into it in the browser through Guacamole (a terminal for SSH labs or
a full desktop for GUI labs), and destroys it when its time limit runs out or
when the same learner starts another lab. Closing the tab does not end it, and
there is no End button for container labs. The LMS never touches Docker itself. All container lifecycle
lives on one or more **lab nodes**; the LMS talks to a node's broker over the
network with a shared secret.

A lab node runs the whole lab stack: Guacamole plus its database, a TLS front, a
docker-socket-proxy, a small PHP broker, and the lab images. A node can run
locally (on the LMS host) or on a dedicated remote machine, and several nodes can
be pooled so the LMS load-balances launches across them (least-loaded first). A
remote node is the safer default: a broken-out lab then has no path to the LMS
host at all.

### Stand up a lab node

The `labs/` directory is the deployable node package, and
`labs/deploy_broker.sh` turns a fresh Ubuntu machine into a ready lab node. It
installs Docker, generates the node's secrets, builds the lab images, creates the
isolated lab networks, initializes the Guacamole database (and rotates its admin
password), and brings up the stack. It is idempotent, so it is safe to re-run.

A lab node needs Ubuntu 22.04 or later, 4 GB of memory or more and at least
40 GB of free disk: the desktop lab image alone is about 8 GB, and building it
needs twice that. The first run builds every image and can take an hour on a
small machine. The script stops early when the disk is too small.

On the remote (or local) lab host, as root:

```bash
# Copy the labs/ package to the node, e.g.
scp -r labs/ root@10.0.0.20:/opt/lms-labs
ssh root@10.0.0.20
cd /opt/lms-labs
sudo ./deploy_broker.sh
```

It publishes two ports, both TLS: `8443` (Guacamole, for the lab proxy and its
token API) and `9443` (the broker API). Lab passwords, Guacamole session tokens
and the broker secret travel over these ports, so nothing is published in plain
HTTP. The node uses a self-signed certificate, and the LMS pins it by its
SHA-256 fingerprint. The pin covers the students' lab screens as well: the LMS
fetches the pinned certificate, and its web server then refuses a lab node that
presents any other one. When the script finishes it prints a connection block
with everything the LMS needs, the fingerprint included.

A fingerprint that is well formed but wrong is still saved. The LMS then shows
a warning with the fingerprint the node actually presented, and **Test** in the
node's row says the same, so compare the two with what the installer printed.

### Getting the secret

`deploy_broker.sh` generates the node's secrets on first run into `labs/.env`,
which is gitignored and never leaves the node (`chmod 600`). The LMS needs two of
them:

- **Broker shared secret** (`BROKER_SECRET`): authenticates the LMS to the
  broker.
- **Guacamole JSON secret** (`JSON_SECRET_KEY`): signs the auth-JSON token that
  logs the learner into Guacamole.

You get both from either place:

- The connection block the script prints at the end of a run, or
- Directly from the node: `sudo cat /opt/lms-labs/.env`

The block looks like this (values are examples). Its labels are the labels of
the form in the LMS:

```
============================================================
  LAB NODE READY on lab-node-1  (10.0.0.20)

  Register it in the LMS:
    Admin -> Integrations -> Live Labs, tab "Lab nodes", card "Add a node"
    (saving under the name of an existing node updates that node)
  ----------------------------------------------------------
    Name:               lab-node-1
    Mode:               Remote server
    Broker URL:         https://10.0.0.20:9443
    Broker shared secret: 3f9c...
    Guacamole URL (TLS front): https://10.0.0.20:8443
    Guacamole API URL:  https://10.0.0.20:8443
    Node certificate fingerprint (SHA-256):
                        4A:1F:...:9C
    Guacamole JSON secret (32 hex): a1b2...
    Capacity (max concurrent labs): 10
  ----------------------------------------------------------
    Leave "Remote broker auth (optional)" blank and "Enabled" ticked.
    Click "Add node", then "Test" in the node's row.

    Guacamole admin console: https://10.0.0.20:8443   (guacadmin / 5e7d...)

  The Guacamole admin console is also on http://127.0.0.1:8082 on this node.
  This block holds three secrets. Do not paste it into a ticket or a chat.
============================================================
```

The block holds three secrets: the broker shared secret, the Guacamole JSON
secret and the Guacamole administrator password. Treat it like a root password
and clear it from your terminal history or logs once the node is registered.

### Register the node in the LMS

In the admin console, go to **Integrations -> Live Labs**, tab **Lab nodes**,
card **Add a node**, and paste the values from the connection block into the
fields with the same labels: **Name**, **Mode** (Remote server), **Broker URL**,
**Broker shared secret**, **Guacamole URL (TLS front)**, **Guacamole API URL**,
**Node certificate fingerprint (SHA-256)**, **Guacamole JSON secret (32 hex)**
and **Capacity (max concurrent labs)**. Leave **Remote broker auth (optional)**
blank and **Enabled** ticked. Adding a node under an existing name overwrites
that node. Repeat to add more nodes to the pool.

Click **Add node**, then click **Test** in the node's row. Test checks the
broker URL, shared secret and certificate fingerprint only; it does not check
the Guacamole URLs or the JSON secret. The real proof is launching a lab. Test
tells these cases apart:

| Test says | Meaning |
|---|---|
| Broker reachable and the shared secret was accepted | The node is ready. The capacity shown is the lower of the LMS value and the broker's own limit. |
| Cannot connect to the broker | Wrong address or port, the node is down, or the node firewall does not list the address the LMS connects from (see `LMS_ADDRS` below). A dropped connection times out after a few seconds. |
| The node's certificate does not match the fingerprint on file | The message shows the fingerprint the node presented and the one on file. Compare them with the installer's block. |
| No certificate fingerprint is set | A self-signed node needs the fingerprint. The message shows the one the node presented. |
| The broker refused the shared secret (HTTP 401) | Type the broker shared secret again. |
| The broker behind its TLS front did not answer (HTTP 502) | The broker container is not running on the node. |

A lesson opts in to a lab from the **Live Lab (Try It Now)** panel in the lesson
editor (**Machine image**, **Access**, **Time limit**, **Internet access**). The
panel also has an **Idle timeout** field: it is saved but not enforced, so an
idle lab is not ended early. Insert the button into the lesson body with the
rich-text editor's **Try-It Lab** control, which drops a `[[trylab]]` shortcode.
The button appears only where `[[trylab]]` is placed; enabling the lab alone
shows nothing to the learner. The shortcode works in the body of a Text lesson
and in the notes of a Video lesson.

A lab attached to a Text or Video lesson is optional practice: the learner can
mark the lesson complete without launching it. Only the **Live Lab** lesson
type requires one launch before it can be completed.

How a lab ends: its time limit runs out (the container is removed within about
a minute), or the same learner starts another lab, which replaces it once the
new one is running. A launch that fails leaves the learner's running lab alone.
There is no End button, closing the tab does not end the lab, and a tab left
open past the limit shows the gateway's own error until it is reloaded.

What the installer does not set up:

- It builds two images, `kali-lab-ssh` and `kali-lab-gui`. The editor's image
  list is only a menu and also offers images the installer does not build, such
  as `rocky-lab-ssh`. Build or pull those on every node first.
- Group (Ansible) labs need the Sysbox runtime on the node
  (`LAB_SYSBOX_RUNTIME=sysbox-runc` in `labs/.env`) plus the
  `rocky-ansible-control` and `rocky-ansible-node` images.
- The "(+ lab services)" option of an internet access rule needs the
  `lab-fwnet` network and the `lab-egress-allowlist` script on the node.
  Without them such a lab still starts, with the rule's allowlist only.

When a launch fails the learner sees one of five fixed sentences, and the
broker's own reason is recorded for staff in the audit log (action
`guac_lab_launch_failed`):

| Learner sees | Cause |
|---|---|
| All lab servers are busy right now. | Every enabled node is at capacity. |
| This lab is not installed on the lab server yet. | The image is missing on the node. |
| This lab needs a feature that is not set up on the lab server yet. | A group lab on a node without Sysbox. |
| The lab server could not be reached. | No enabled node answered, or its certificate or address is wrong. |
| The lab could not be started right now. | Anything else, for example the wrong Access for the image. |

### Create your own lab image (step by step)

A lab image is the template machine that every learner's disposable container is
stamped out from. When you build an image you decide what operating system and
what tools are inside it. This guide assumes no prior Docker experience and walks
through every step. You do all of it on a lab node, meaning the machine you set
up with `deploy_broker.sh`.

**What every lab image must have.** You do not need to build these from scratch,
but it helps to know the three rules an image follows:

1. It runs a login server of exactly one kind: a **terminal** the learner types
   into (SSH), or a **desktop** the learner clicks around in (RDP or VNC).
2. It has a user account named `student`.
3. It has a small startup file that reads the one-time password the LMS hands it
   at launch and sets that password on the `student` account, then starts the
   server. No password is ever baked into the image; the LMS creates a fresh
   random one every time a lab boots.

The good news: two working images already ship, so you copy the one closest to
what you want and change only the list of installed software. You rarely write
any of this yourself.

- `kali-lab-ssh` is a command-line terminal (Kali Linux). Copy this for a
  terminal lab.
- `kali-lab-gui` is a full desktop (Kali Linux with the Xfce desktop). Copy this
  for a point-and-click lab.

The images under `labs/images/` are test images taken from a real install. They
are there as working examples and a starting point, not as course material:

| Image | What it is | Built by the installer |
|---|---|---|
| `kali-lab-ssh` | Kali Linux terminal lab | Yes |
| `kali-lab-gui` | Kali Linux desktop lab (Xfce) | Yes |
| `rocky-lab-ssh` | Rocky Linux terminal lab | No, build it yourself |
| `rocky-ansible-control`, `rocky-ansible-node` | Control node and managed nodes for a group lab (needs Sysbox) | No, build them yourself |
| `guacd` | The remote desktop gateway the lab node itself runs, not a lab | Yes |

To build one the installer skips, run `docker build -t <name>:latest labs/images/<name>`
on every lab node (build `rocky-ansible-node` before `rocky-ansible-control`,
which is made from it). No courses or course-specific labs are included in this
repository; build your own images for your own lessons the same way.

**Step 1. Connect to the lab node.** From your computer:

```bash
ssh root@10.0.0.20            # use your node's address
```

**Step 2. Open the lab images folder** and see what is there:

```bash
cd /opt/lms-labs/images      # the folder you copied the labs/ package into
ls                           # you should see kali-lab-ssh and kali-lab-gui
```

**Step 3. Make your own copy to work on.** Choose a short, all-lowercase name
with no spaces, for example `my-lab`. Copy the terminal starter (or swap in
`kali-lab-gui` for a desktop starter):

```bash
cp -r kali-lab-ssh my-lab
```

**Step 4. Add the tools you want.** Open the recipe file, called a Dockerfile:

```bash
nano my-lab/Dockerfile
```

Find the block that begins with `apt-get install -y --no-install-recommends`.
Every word after it is one program that gets installed. Add the programs you
want to that list, separated by spaces, and keep the backslash (`\`) at the end
of each line. For example, to add `nmap` and `python3`:

```
 && apt-get install -y --no-install-recommends \
      openssh-server openssh-client sshpass ca-certificates tini \
      less nano vim-tiny procps iproute2 iputils-ping \
      coreutils util-linux file binutils bash-completion man-db \
      nmap python3 \
```

Program names are Kali or Debian package names. If you are not sure of a name,
search the web for "kali package" followed by the tool. Do not change the line
that creates the `student` user, the lines that mention `LAB_PASSWORD` or the
entrypoint, or the `EXPOSE` line, because those are what let the LMS log a
learner in. To save in the nano editor, press `Ctrl+O` then `Enter`, then
`Ctrl+X` to exit.

**Step 5. Build the image.** This turns the recipe into a usable template. Give
it a name followed by `:latest`:

```bash
sudo docker build -t my-lab:latest my-lab
```

The first build downloads a lot and can take several minutes. When it finishes
you will see a line ending in `naming to ... my-lab:latest`.

**Step 6. Test that it boots** (optional but wise):

```bash
sudo docker run -d --name testlab -e LAB_PASSWORD=test1234 my-lab:latest
sudo docker ps            # testlab should be listed as running
sudo docker rm -f testlab # clean up the test
```

**Step 7. Register the image in the LMS** so authors can pick it from the menu.
This is done once, in the admin console, by whoever manages the LMS. Open
**Live Labs** from the admin menu and scroll to the **Lab images** section. In
the "Add image" row, enter the Docker tag you built (for example
`my-lab:latest`) on the left and a friendly menu label (for example
`My Custom Lab`) on the right, then click **Add image**. It appears in the lesson
editor's Image menu right away. To stop offering an image, click **Remove** next
to it in the same list.

**Build the same image on every node.** If you run a pool, build your image with
the same name and tag on each lab node. The LMS may send a learner to any node,
and a node can only launch images that exist on it.

**Step 8. Use it in a lesson.** In the lesson editor open the **Live Lab (Try It
Now)** panel, pick your image from the Image menu, choose the matching connection
type (SSH for a terminal image, RDP for a desktop image), set the time limits,
and save. Then insert the launch button into the lesson text with the **Try-It
Lab** toolbar control.

### Give lab screens their own address (recommended)

A lab screen is a web page that comes from a lab server. If it is served
under the LMS's own address, the browser treats it as part of the LMS, so a lab
server that was taken over could act as whoever has a lab open. Serving lab
screens from a second host name makes the browser keep the two apart.

1. Create a second DNS name that points at the same place as the LMS, for
   example `labs.example.org` next to `lms.example.org`, and give it a
   certificate.
2. Have your reverse proxy or load balancer send that name to the same LMS
   container, with WebSocket support on, exactly as it does for the LMS name.
   In the sample nginx site, add the name to `server_name` (and to the
   certificate).
3. Set `LAB_URL=https://labs.example.org` for the LMS container (in `.env`
   next to `docker-compose.yml`) and recreate it.

From then on lab screens open on the lab address. That address serves lab
screens and nothing else (every other path answers 404), and the LMS address no
longer serves lab screens; an old lab link is sent on to the new address. No
LMS cookie is ever sent to the lab address. To go back, clear `LAB_URL` and
recreate the container. A name under a different domain than the LMS gives the
strongest separation; a sibling name such as `labs.example.org` is still a
separate origin.

### Lock the node down

The node's ports (`8443` and `9443`) must only be reachable from the LMS host. `deploy_broker.sh` asks for the LMS address (or takes it from
`LMS_HOST_IP`) and installs `lab-node-guard.sh`, which limits those ports to that
address and cuts the lab networks off from the node itself: the host, the
published ports and the node's own containers. A lab cannot open a connection
to the broker, guacd, the Docker socket proxy or the Guacamole database; the
broker and guacd can still reach the labs. The address lives in
`/etc/lms-lab-guard.conf`:

```bash
LMS_ADDRS="<LMS_HOST_IP>"
```

- `LMS_ADDRS` must be the source address the node actually sees when the LMS
  connects. Behind NAT, a load balancer or a port forwarder that is not the
  LMS's own address. To find it, watch the node while you click **Test**:
  `sudo tcpdump -ni any 'tcp port 9443 and tcp[tcpflags] & tcp-syn != 0'`.
- It can hold several IPv4 addresses or CIDRs, separated by spaces:
  `LMS_ADDRS="10.0.0.10 10.0.0.11 192.168.5.0/24"`. `LMS_HOST_IP` accepts the
  same list (spaces or commas) on the first run. On a later run the file is
  kept as it is and `LMS_HOST_IP` is ignored, so edit the file.
- A change applies by itself: a timer runs the guard every 30 seconds and at
  boot. To apply it at once and see the result, run
  `sudo /usr/local/sbin/lab-node-guard.sh`.
- The symptom of a wrong address is a timeout: **Test** in the LMS says
  "Cannot connect to the broker" after a few seconds, and `curl` from the LMS
  host to port `9443` hangs.
- The guard fails closed. If it cannot be applied, or the filter that keeps
  labs apart cannot be loaded (it needs `nftables`), the installer stops and
  takes ports `8443` and `9443` down again.

Do not rely on `ufw` for this. Docker publishes ports through its own firewall
chains, which are checked before `ufw` rules, so a `ufw` rule alone does not
close them. The guard script uses the `DOCKER-USER` chain instead.

An administrator can approve private networks, by CIDR, that labs may reach
(Admin -> Live Labs -> Internet access rules -> Private networks labs may
reach), for example a network of practice targets. A lab with no internet
reaches them only when its lesson asks to; the same list can limit what a Full
internet lab reaches on your private networks. The node's guard firewall
enforces the list.

Lab containers already run isolated: an internal network with no internet by
default (a lesson opts in per lab), memory/CPU/pid caps, dropped Linux
capabilities, no host bind mounts, a random per-container credential, and
teardown on every session so nothing carries between learners. Labs on a shared
network cannot reach each other, and they cannot open connections to the
node's broker and guacd containers on the lab network (bridge firewall rules
from the guard). With `LAB_ISOLATE=off` or without the guard those rules are
absent, and only the broker secret stands between a lab and the broker.

An "Allow only" lab can use the gateway port of its own rule and no other: the
broker records each lab's address and port, and the gateway refuses a lab on
any other rule's port.

The lab screen address is a bearer link. Anyone who holds a lab's full URL
(the 128-bit random ticket in the path plus the session token in the fragment)
can use that lab without signing in to the LMS until the lab's time limit
ends; the ticket alone only reaches the gateway's sign-in page. The token is
never sent to a server by the browser and the LMS shows the URL only to the
lab's owner, so treat a copied lab URL like a password, keep time limits
short, and serve labs from their own address with `LAB_URL` so a lab page
cannot read the LMS session.

## AI assistant access (MCP)

Instructors can connect their own AI assistant to draft courses through the
Model Context Protocol, at `/api/mcp.php`. It is off by default.

- An administrator turns it on under Administration > RESTful API, and grants
  the "Connect an AI assistant (MCP)" permission to a role.
- Each person creates a personal token on their Profile page. A token acts as
  that one person, can be read-only, can be tied to source addresses, and
  expires in 30 days by default (90 at most).
- An assistant can read and draft the courses its owner manages: chapters,
  text lessons, quizzes, exams, surveys, assignments and glossary terms.
- It cannot publish, enroll, email, manage users, or change a published
  lesson. Lesson HTML is sanitized before it is stored, and every call is in
  the audit log.

The LMS runs no AI model and holds no AI keys. See the guide in
`docs/documentation.docx` for setup steps.

## Layout

```
Dockerfile, docker-compose.yml   Container build and orchestration
install.sh                       Installer and upgrader (Ubuntu 22.04+)
LICENSE                          MIT license
docs/documentation.docx          Full installation, admin and lab guide
docker/                          Entrypoint, Apache, PHP, MariaDB, cron config
deploy/nginx/                    Sample reverse-proxy site
src/web/                         Application code
  config/                        Config template (config.sample.php)
  includes/classes/              One class per file (Lms\ namespace)
  includes/layout/               Shared header, footer, sidebar chrome
  includes/partials/             Reusable view fragments
  auth/                          Login, signup, TOTP, email verification
  courses/                       Course, chapter, lesson management
  lessons/types/                 One small renderer per lesson type
  admin/                         Users, roles, groups, branding, reports and
                                 analytics, media, backup, lockdown, integrations
  saml/                          SAML SP endpoints
  scim/                          SCIM 2.0 router
  init-db/schema_1.0.1.sql       Fresh-install schema and seed data
  sql_updates/                   Idempotent forward migrations
```
