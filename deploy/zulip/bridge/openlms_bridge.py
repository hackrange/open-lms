#!/usr/bin/env python3
"""
LMS -> Zulip bridge.

Author: Tim Rice

Runs inside the Zulip container under supervisor (see supervisor.conf). Every
PASS_SECONDS it fetches the desired chat state from the LMS
(/api/chat-sync.php), makes Zulip match it, and posts back what it did:

  * accounts: one per LMS user in a channel, with the LMS email and password
    hash. Students are Guests; instructors and admins are Moderators. Zulip
    owners and admins are never changed by the bridge.
  * channels: private, membership exactly the LMS list (owners, admins and
    bots may also stay).

It calls Zulip's action functions, not the REST API, and replaces the email
functions with no-ops so no account email can leave.

The LMS URL comes from LMS_SYNC_URL and the token from the docker secret
openlms_bridge_token.
"""

import json
import logging
import os
import sys
import time
import urllib.error
import urllib.request

DEPLOY = "/home/zulip/deployments/current"
sys.path.insert(0, DEPLOY)
from scripts.lib.setup_path import setup_path  # noqa: E402

setup_path()
os.environ.setdefault("DJANGO_SETTINGS_MODULE", "zproject.settings")

import django  # noqa: E402

django.setup()

from django.db import close_old_connections, transaction  # noqa: E402
from django.db.models import Count  # noqa: E402

import zerver.actions.create_user as create_user_actions  # noqa: E402
from zerver.actions.create_user import do_create_user, do_reactivate_user  # noqa: E402
from zerver.actions.realm_settings import (  # noqa: E402
    do_change_realm_permission_group_setting,
    do_set_realm_property,
)
from zerver.actions.streams import (  # noqa: E402
    bulk_add_subscriptions,
    bulk_remove_subscriptions,
    do_change_stream_description,
    do_change_stream_group_based_setting,
    do_change_stream_permission,
    do_deactivate_stream,
    do_rename_stream,
    do_unarchive_stream,
)
from zerver.actions.user_settings import do_change_full_name, do_change_user_delivery_email  # noqa: E402
from zerver.actions.users import do_change_user_role, do_deactivate_user  # noqa: E402
from zerver.lib.streams import create_stream_if_needed  # noqa: E402
from zerver.lib.types import UserGroupMembersData  # noqa: E402
from zerver.lib.user_groups import (  # noqa: E402
    are_both_group_setting_values_equal,
    get_group_setting_value_for_api,
    get_system_user_group_by_name,
)
from zerver.models import Realm, Recipient, Stream, Subscription, UserMessage, UserProfile  # noqa: E402
from zerver.models.groups import SystemGroups  # noqa: E402
from zerver.models.realms import get_fake_email_domain  # noqa: E402


# No welcome or "account registered" email from this process, ever.
def _no_email(*args, **kwargs):
    return None


create_user_actions.send_account_registered_email = _no_email
create_user_actions.enqueue_welcome_emails = _no_email

PASS_SECONDS = 20
REALM_STRING_ID = ""  # the organization at the root of chat.example.com
BOT_SHORT_NAME = "lms-sync"
BOT_FULL_NAME = "LMS Sync"
ROLES = {"moderator": UserProfile.ROLE_MODERATOR, "guest": UserProfile.ROLE_GUEST}
UNMANAGED_ROLES = (UserProfile.ROLE_REALM_OWNER, UserProfile.ROLE_REALM_ADMINISTRATOR)
# Channel settings that go to the channel's moderators (plus Zulip admins).
MODERATOR_SETTINGS = (
    "can_administer_channel_group",
    "can_delete_any_message_group",
    "can_move_messages_within_channel_group",
    "can_resolve_topics_group",
)

log = logging.getLogger("openlms-bridge")


def read_token() -> str:
    with open("/run/secrets/openlms_bridge_token") as f:
        return f.read().strip()


def call_lms(method: str, body: dict | None = None) -> dict:
    data = json.dumps(body).encode() if body is not None else None
    req = urllib.request.Request(
        os.environ["LMS_SYNC_URL"],
        data=data,
        method=method,
        headers={"X-Chat-Bridge-Token": read_token(), "Content-Type": "application/json"},
    )
    with urllib.request.urlopen(req, timeout=60) as resp:
        out = json.loads(resp.read())
    if not out.get("ok"):
        raise RuntimeError(f"LMS answered {out!r}")
    return out


# ------------------------------------------------------------------ setup


def sync_bot(realm: Realm) -> UserProfile:
    """The bot the bridge acts as, so audit logs say who made a change."""
    email = f"{BOT_SHORT_NAME}-bot@{get_fake_email_domain(realm.host)}"
    bot = UserProfile.objects.filter(realm=realm, delivery_email__iexact=email).first()
    if bot is not None:
        if not bot.is_active:
            do_reactivate_user(bot, acting_user=None)
        return bot
    owner = (
        UserProfile.objects.filter(realm=realm, role=UserProfile.ROLE_REALM_OWNER, is_active=True, is_bot=False)
        .order_by("id")
        .first()
    )
    log.info("creating the %s bot", BOT_FULL_NAME)
    return do_create_user(
        email, None, realm, BOT_FULL_NAME,
        bot_type=UserProfile.DEFAULT_BOT, bot_owner=owner, acting_user=owner,
    )


def ensure_realm(realm: Realm, bot: UserProfile) -> None:
    """Organization settings this design depends on. Applied at start-up."""
    for name, value in (
        ("send_welcome_emails", False),
        # Name and email come from the LMS; an email change would also need
        # a confirmation email.
        ("name_changes_disabled", True),
        ("email_changes_disabled", True),
        ("enable_guest_user_indicator", False),
    ):
        if getattr(realm, name) != value:
            log.info("realm: %s -> %s", name, value)
            do_set_realm_property(realm, name, value, acting_user=bot)
    for name, group in (
        # Guests (students) only see users they share a channel with.
        ("can_access_all_users_group", SystemGroups.MEMBERS),
        # Every account comes from the LMS, never from an invitation.
        ("can_invite_users_group", SystemGroups.ADMINISTRATORS),
    ):
        want = get_system_user_group_by_name(group, realm.id)
        if getattr(realm, name).id != want.id:
            log.info("realm: %s -> %s", name, group)
            do_change_realm_permission_group_setting(realm, name, want, acting_user=bot)


# ------------------------------------------------------------------ users


def sync_user(realm: Realm, bot: UserProfile, u: dict) -> tuple[dict, UserProfile | None]:
    out = {"lms_id": u["lms_id"], "email": u["email"], "zulip_id": None, "pw_fp": None,
           "active": u["active"], "error": None}
    prof = None
    if u.get("zulip_id"):
        prof = UserProfile.objects.filter(realm=realm, id=u["zulip_id"], is_bot=False).first()
    if prof is None:
        prof = UserProfile.objects.filter(realm=realm, delivery_email__iexact=u["email"], is_bot=False).first()

    if prof is None:
        if not u["active"]:
            return out, None
        prof = do_create_user(
            u["email"], None, realm, u["name"] or u["email"],
            role=ROLES[u["role"]], acting_user=bot,
            add_initial_stream_subscriptions=False,
        )
        log.info("created %s as %s", u["email"], u["role"])
    out["zulip_id"] = prof.id

    if prof.role in UNMANAGED_ROLES:
        # Owners and admins look after their own account. Mark the password
        # as handled so the LMS stops sending it.
        out["pw_fp"] = u.get("pw_fp")
        return out, prof if prof.is_active else None

    if prof.delivery_email.lower() != u["email"].lower():
        if UserProfile.objects.filter(realm=realm, delivery_email__iexact=u["email"]).exists():
            raise RuntimeError("another chat account already uses this email")
        do_change_user_delivery_email(prof, u["email"], acting_user=bot)
    if u["name"] and prof.full_name != u["name"]:
        do_change_full_name(prof, u["name"], bot, notify=True)

    if not u["active"]:
        if prof.is_active:
            do_deactivate_user(prof, acting_user=bot)
            log.info("deactivated %s", prof.delivery_email)
        return out, None
    if not prof.is_active:
        do_reactivate_user(prof, acting_user=bot)
        log.info("reactivated %s", prof.delivery_email)

    want_role = ROLES[u["role"]]
    if prof.role != want_role:
        do_change_user_role(prof, want_role, acting_user=bot, notify=True)

    pw = u.get("password")
    if pw:
        if not pw.startswith("argon2$argon2"):
            raise RuntimeError("unsupported password hash")
        prof.password = pw
        prof.save(update_fields=["password"])
        out["pw_fp"] = u["pw_fp"]
    return out, prof


# --------------------------------------------------------------- channels


def find_stream(realm: Realm, c: dict) -> Stream | None:
    if c.get("zulip_id"):
        s = Stream.objects.filter(realm=realm, id=c["zulip_id"]).first()
        if s is not None:
            return s
    return Stream.objects.filter(realm=realm, name__iexact=c["name"]).first()


def set_group_setting(stream: Stream, name: str, want, bot: UserProfile) -> None:
    """want is a NamedUserGroup or a UserGroupMembersData."""
    current = get_group_setting_value_for_api(getattr(stream, name))
    want_api = want if isinstance(want, UserGroupMembersData) else want.id
    if not are_both_group_setting_values_equal(current, want_api):
        do_change_stream_group_based_setting(stream, name, want, old_setting_api_value=current, acting_user=bot)


def sync_channel(realm: Realm, bot: UserProfile, c: dict, profiles: dict[int, UserProfile]) -> dict:
    out = {"id": c["id"], "zulip_id": None, "error": None}
    stream = find_stream(realm, c)

    if c["archived"]:
        if stream is not None:
            out["zulip_id"] = stream.id
            if not stream.deactivated:
                do_deactivate_stream(stream, acting_user=bot)
                log.info("archived #%s", stream.name)
        return out

    if stream is None:
        stream, _ = create_stream_if_needed(
            realm, c["name"], invite_only=True, history_public_to_subscribers=True,
            stream_description=c["description"], acting_user=bot,
        )
        log.info("created #%s", stream.name)
    elif stream.deactivated:
        do_unarchive_stream(stream, c["name"], acting_user=bot)
        stream.refresh_from_db()
        log.info("unarchived #%s", stream.name)
    out["zulip_id"] = stream.id

    if stream.name != c["name"]:
        clash = Stream.objects.filter(realm=realm, name__iexact=c["name"]).exclude(id=stream.id).exists()
        if clash:
            raise RuntimeError("another chat channel already uses this name")
        do_rename_stream(stream, c["name"], bot)
    if stream.description != c["description"]:
        do_change_stream_description(stream, c["description"], acting_user=bot)
    if not stream.invite_only or stream.is_web_public or not stream.history_public_to_subscribers:
        do_change_stream_permission(
            stream, invite_only=True, history_public_to_subscribers=True, is_web_public=False, acting_user=bot,
        )

    admins = get_system_user_group_by_name(SystemGroups.ADMINISTRATORS, realm.id)
    mods = UserGroupMembersData(
        direct_members=sorted(profiles[i].id for i in c["moderators"] if i in profiles),
        direct_subgroups=[admins.id],
    )
    for name in MODERATOR_SETTINGS:
        set_group_setting(stream, name, mods, bot)
    set_group_setting(stream, "can_add_subscribers_group", admins, bot)
    set_group_setting(stream, "can_remove_subscribers_group", admins, bot)
    set_group_setting(stream, "can_subscribe_group", get_system_user_group_by_name(SystemGroups.NOBODY, realm.id), bot)

    want = {profiles[i].id: profiles[i] for i in c["members"] + c["moderators"] if i in profiles}
    have = set(
        Subscription.objects.filter(recipient_id=stream.recipient_id, active=True, is_user_active=True)
        .values_list("user_profile_id", flat=True)
    )
    add = [p for zid, p in want.items() if zid not in have]
    if add:
        bulk_add_subscriptions(realm, [stream], add, acting_user=bot)
        log.info("#%s: added %d", stream.name, len(add))
    extra = [zid for zid in have if zid not in want]
    if extra:
        # Owners, admins and bots may stay in any channel.
        drop = list(
            UserProfile.objects.filter(id__in=extra, is_bot=False).exclude(role__in=UNMANAGED_ROLES)
        )
        if drop:
            bulk_remove_subscriptions(realm, drop, [stream], acting_user=bot)
            log.info("#%s: removed %d", stream.name, len(drop))
    return out


# ------------------------------------------------------------------ loop


def one_pass(realm: Realm, bot: UserProfile) -> None:
    state = call_lms("GET")
    if not state.get("enabled"):
        return
    report = {"users": [], "channels": []}
    profiles: dict[int, UserProfile] = {}
    for u in state["users"]:
        try:
            with transaction.atomic():
                row, prof = sync_user(realm, bot, u)
        except Exception as e:
            log.exception("user %s", u.get("email"))
            row = {"lms_id": u["lms_id"], "email": u["email"], "zulip_id": u.get("zulip_id"),
                   "pw_fp": None, "active": u["active"], "error": str(e)[:300] or type(e).__name__}
            prof = None
        report["users"].append(row)
        if prof is not None:
            profiles[u["lms_id"]] = prof
    for c in state["channels"]:
        try:
            with transaction.atomic():
                report["channels"].append(sync_channel(realm, bot, c, profiles))
        except Exception as e:
            log.exception("channel %s", c.get("name"))
            report["channels"].append({"id": c["id"], "zulip_id": c.get("zulip_id"),
                                       "error": str(e)[:300] or type(e).__name__})
    report["unread"] = unread_counts(state["channels"], report["channels"], profiles)
    call_lms("POST", report)


def unread_counts(channels: list, results: list, profiles: dict[int, UserProfile]) -> list:
    """Unread messages per LMS user: one row per live LMS channel, and one row
    with id 0 for all their direct messages."""
    if not profiles:
        return []
    lms_by_zulip = {p.id: lms_id for lms_id, p in profiles.items()}
    out = []

    live = {c["id"] for c in channels if not c["archived"]}
    stream_ids = {r["zulip_id"]: r["id"] for r in results if r["id"] in live and r.get("zulip_id")}
    if stream_ids:
        recipients = dict(Stream.objects.filter(id__in=stream_ids).values_list("recipient_id", "id"))
        rows = (
            UserMessage.objects.filter(user_profile_id__in=lms_by_zulip, message__recipient_id__in=recipients)
            .extra(where=[UserMessage.where_unread()])
            .values("user_profile_id", "message__recipient_id")
            .annotate(n=Count("id"))
        )
        out += [
            {"lms_id": lms_by_zulip[r["user_profile_id"]],
             "id": stream_ids[recipients[r["message__recipient_id"]]],
             "count": r["n"]}
            for r in rows
        ]

    dms = (
        UserMessage.objects.filter(
            user_profile_id__in=lms_by_zulip,
            # Zulip 12 stores every DM, one-to-one or group, as this type.
            message__recipient__type=Recipient.DIRECT_MESSAGE_GROUP,
        )
        .extra(where=[UserMessage.where_unread()])
        .values("user_profile_id")
        .annotate(n=Count("id"))
    )
    out += [{"lms_id": lms_by_zulip[r["user_profile_id"]], "id": 0, "count": r["n"]} for r in dms]
    return out


def main() -> None:
    logging.basicConfig(level=logging.INFO, format="%(asctime)s %(levelname)s %(message)s", stream=sys.stdout)
    realm = Realm.objects.get(string_id=REALM_STRING_ID)
    bot = sync_bot(realm)
    ensure_realm(realm, bot)
    log.info("bridge started for %s", realm.host)
    while True:
        # A long-lived process must drop a connection the database closed.
        close_old_connections()
        try:
            one_pass(realm, bot)
        except urllib.error.URLError as e:
            log.warning("LMS not reachable: %s", e)
        except Exception:
            log.exception("pass failed")
        time.sleep(PASS_SECONDS)


if __name__ == "__main__":
    main()
