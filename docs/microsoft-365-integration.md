# Microsoft 365 Integration Design

Author: Tim Rice

Status: design and setup plan (not yet built). Covers two related goals:

- **SSO** so each student signs in with their existing Office 365 (Entra ID) account, mapped to an LMS student.
- **In-platform communications** so live chat and announcements happen through Microsoft Teams without leaving the LMS.

This builds on what already exists: a working SAML 2.0 service provider (`SamlService`, `saml/*.php`), SCIM 2.0 provisioning, per-user records, and the branded email/notification system.

---

## Part A: Single sign-on with Entra ID (Office 365)

### OAuth/OIDC vs SAML 2.0

Both work with Entra ID. For a new O365 integration, **OpenID Connect (OIDC, which runs on OAuth 2.0) is the simpler choice**:

| Consideration | SAML 2.0 | OIDC / OAuth 2.0 |
| --- | --- | --- |
| Message format | XML, must be signed and canonicalized | JSON (JWT), signed but simpler to validate |
| Entra setup | Enterprise Application + SAML config | App registration + redirect URI |
| Certificates | X.509 signing certs to exchange | JWKS fetched automatically from a URL |
| Token for calling Graph (Teams) | not designed for it | **same login yields an access token** for Microsoft Graph |
| Library | `onelogin/php-saml` (already vendored) | `jumbojett/openid-connect-php` or raw cURL |

The decisive point: **the Teams work in Part B needs OAuth access tokens for Microsoft Graph.** If sign-in already uses OIDC/OAuth, the same consent and token flow serves both SSO and Teams. SAML would still require a separate OAuth app for Graph.

### Recommended approach: an SSO settings page with both options

Add an **SSO** admin page that offers **SAML 2.0** (keep the existing implementation) **and a new OIDC/Entra provider**, choose one as active. This preserves the current SAML support and adds the easier path for O365.

New pieces:

- `OidcService` (mirrors `SamlService`): builds the authorization URL, handles the redirect callback, validates the ID token against Entra's JWKS, and maps claims to a local user.
- `auth/oidc-login.php` (start) and `auth/oidc-callback.php` (redirect URI).
- `oidc_config` table: `tenant_id`, `client_id`, `client_secret` (encrypted at rest via `Encryption`), `default_role`, `auto_activate`, claim mapping, and the Graph scopes to request.

### Entra ID app registration (admin, one time)

1. Entra admin center -> **App registrations** -> **New registration**.
2. Name it (for example "LMS"). Supported account types: **single tenant** (this organization only).
3. Redirect URI: **Web** -> `https://lms.example.org/auth/oidc-callback.php`.
4. **Certificates & secrets** -> new client secret. Copy the value into the LMS SSO settings (stored encrypted).
5. **Token configuration** -> add optional claims: `email`, `preferred_username`, `given_name`, `family_name`. For group-to-role mapping, add the `groups` claim.
6. **API permissions** -> Microsoft Graph delegated: `openid`, `profile`, `email`, `User.Read` (plus the Teams scopes from Part B). Grant admin consent.
7. Copy the **Application (client) ID** and **Directory (tenant) ID** into the LMS.

Discovery document (the LMS reads keys and endpoints from here automatically):
`https://login.microsoftonline.com/{tenant_id}/v2.0/.well-known/openid-configuration`

### Student mapping and provisioning

On each successful login the LMS maps the verified ID-token claims to a local user, reusing the pattern already in `SamlService::provision`:

- **Match key:** `email` (or the `oid`/object id claim, which is stable even if email changes; store `oid` on the user row to make this durable).
- **First login (auto-provision):** create the user with `auth_source = 'oidc'`, `email_verified = 1`, default role **student** (never admin, matching the SCIM rule), active if `auto_activate` is on.
- **Attribute mapping (configurable):** `email`, `preferred_username` -> username, `given_name`/`family_name` -> name.
- **Optional group-to-role mapping:** map named Entra security groups (from the `groups` claim) to instructor/admin, exactly as the SAML config already supports.
- **Anti-abuse:** validate the token signature against JWKS, check `iss`, `aud`, `exp`, and the `nonce` created at login start. Rate-limit the callback like the SAML ACS.

Deliverable order for Part A: `oidc_config` table + `OidcService` + the two endpoints, then the SSO settings admin page, then group-role mapping.

---

## Part B: Teams and in-platform communications

Goal: run live chat and announcements through Microsoft Teams so learners communicate without leaving the LMS, using their O365 identity.

### What Microsoft Graph makes possible

- **Channel messages** in a Team the org owns: create and read messages in a channel with `ChannelMessage.Send` / `ChannelMessage.Read.All`. Good for a per-course announcement or discussion channel.
- **1:1 and group chats:** create/read chat messages with `Chat.ReadWrite`, `ChatMessage.Send`. Good for direct learner-instructor chat.
- **Meetings:** create online meetings with `OnlineMeetings.ReadWrite` (this can also replace the manual join-URL in the existing Meetup lesson type).

### Two integration patterns (can combine)

1. **Embed** the Teams experience. Teams supports embedding via the Teams JS library / iframe for org-internal scenarios, but Microsoft restricts framing the full client. The realistic embed is a **course channel view** rendered by the LMS: the LMS calls Graph to list and post channel messages and draws them in a chat panel styled like the rest of the site. Learners stay on the LMS page; messages land in the real Teams channel.

2. **Provision and deep-link.** The LMS creates a Team (or a channel per course) via Graph, adds enrolled students as members, and offers a "Open in Teams" deep link plus the embedded read/post panel above. Membership stays in sync with LMS enrollment.

Recommended first milestone: **per-course channel, read + post from an LMS panel** using application-permission Graph calls, with a deep link to Teams for the full experience.

### Azure setup for Graph (extends Part A's app registration)

- Add **application** permissions (app-only, admin-consented) for background sync and posting as the app: `Channel.Create`, `ChannelMessage.Send`, `ChannelMember.ReadWrite.All`, `Team.Create`, `Group.ReadWrite.All`. Application permissions need **admin consent** and are powerful, so scope carefully.
- For actions **as the signed-in user** (posting a chat as themselves), use **delegated** permissions and the user's access token from the OIDC login: `Chat.ReadWrite`, `ChannelMessage.Send`.
- App-only token: client-credentials grant against `https://login.microsoftonline.com/{tenant}/oauth2/v2.0/token` with scope `https://graph.microsoft.com/.default`.

### LMS architecture for Teams

- `GraphService`: acquires and caches tokens (app-only via client credentials; delegated via the login's refresh token, stored encrypted), and wraps the Graph REST calls with retry/backoff.
- `TeamsService`: course-to-team/channel mapping (`course_teams` table: course_id -> team_id, channel_id), membership sync on enroll/drop (hook into `EnrollmentService`), and list/post message helpers.
- UI: a "Discussion" panel on the course page (`courses/view.php`) that lists recent channel messages and posts new ones through Graph. Poll on an interval, or use Graph change-notification subscriptions (webhooks to an LMS endpoint) for near-real-time updates.
- Reuse the existing WAF, CSP (add `graph.microsoft.com` to `connect-src` only if calling Graph from the browser; prefer server-side proxying so no token reaches the client), and audit logging.

### Constraints and notes

- Framing the full Teams web client in an iframe is not supported; the supported path is LMS-rendered channel views backed by Graph, plus deep links.
- Guest/external students need to be members of the org tenant or invited as guests to post in a Team.
- Application permissions are broad; a security review and least-privilege scoping are required before enabling app-only posting.
- Message rate limits and Graph throttling (HTTP 429) require backoff in `GraphService`.

---

## Suggested build order

1. **Part A** OIDC provider + SSO settings page + student mapping (unlocks O365 login and the token flow).
2. **Part B milestone 1** per-course Teams channel: provision, membership sync, read + post panel on the course page.
3. **Part B milestone 2** online-meeting creation wired into the Meetup lesson type; optional direct chat; change-notification webhooks for live updates.

Each milestone is independently shippable and testable against a real tenant.
