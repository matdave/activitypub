---
title: Manager
description: The five tabs of the ActivityPub manager page — actors, followers, inbound, activities and remote — the separate My ActivityPub page, and the ActivityPub tab of the resource edit form.
sidebar_position: 8
---

# The manager page

The extra ships two manager pages: the admin **ActivityPub** page (`/?a=home&namespace=activitypub`) with five tabs, and the self-service **My ActivityPub** page (`/?a=account&namespace=activitypub`) for actor owners. This chapter covers the admin page, the [self-service page](#the-my-activitypub-page), and the ActivityPub tab of the resource form.

## Permissions

The extra declares its own permissions on the `AdministratorTemplate` policy template. A fresh install inserts them and grants every one to the core **Administrator** policy; an upgrade does the same on an existing site. The manager menu entry and the page controller both require `activitypub_admin`.

| Permission | Gates |
| --- | --- |
| `activitypub_admin` | the **ActivityPub** manager menu entry and every tab of the manager page |
| `activitypub_account` | the self-service **My ActivityPub** page and its `Account/*` processors |
| `activitypub_actor_create` | `Actor/Create` — create an actor |
| `activitypub_actor_edit` | `Actor/UpdateFromGrid` — edit an actor; `Actor/Rename` — rename any actor |
| `activitypub_actor_delete` | `Actor/Remove` and `Actor/RemoveMultiple` — delete an actor |
| `activitypub_view_followers` | `Follower/GetList` — read the followers grid |
| `activitypub_authorize_followers` | `Follower/UpdateFromGrid` — approve or unapprove a follower |
| `activitypub_remove_followers` | `Follower/Remove` and `Follower/RemoveMultiple` — remove followers |
| `activitypub_view_inbound` | `Inbound/GetList` and `Inbound/GetPayload` — read received activities and their payloads |
| `activitypub_moderate_inbound` | `Inbound/Remove` and `Inbound/RemoveMultiple` — remove received activities |
| `activitypub_view_activity` | `Activity/GetList`, `Activity/GetPayload`, `Activity/Remove` and `Activity/RemoveMultiple` — read and remove the outbox history |
| `activitypub_view_outbound` | `Outbound/GetList` and `Outbound/GetPayload` — read stored outbound interactions |
| `activitypub_publish` | `Outbound/Like`, `Outbound/Announce`, `Outbound/Undo` and `Outbound/Remove`/`RemoveMultiple` — like, boost, undo and locally remove an interaction |

Every processor also keeps the login requirement: a request without a manager user is denied before the permission is consulted. The permission names live in one place, `Utils\Permissions`, which the installer, the controller and the processors all read. The `Status/*` processors (`Create`, `Update`, `Delete`, `Get`, `GetList`) are gated by `activitypub_account` alone: they always act as the caller's own actor, so no separate posting permission can widen or narrow that.

### The ActivityPub User group

The installer also creates an **ActivityPub User** user group and a policy of the same name on the `AdministratorTemplate`. The policy holds three permissions: `activitypub_account`, `frames` and `components`. The group is given a manager-context ACL with that policy, so every member can load the manager shell and open the account page (a non-Administrator needs `frames` to load the manager frame at all, and `components` to see the core **Extras** container the account menu entry lives under). The policy deliberately grants nothing else: the account page scopes its own actions to the rows the logged-in user owns.

Membership follows the actor lifecycle automatically. Creating an actor adds its owner to the group, reassigning an actor's `user` through `Actor/UpdateFromGrid` moves the membership from the old owner to the new one, and purging a soft-deleted actor drops the membership. The installer still syncs every existing `ap_actor.user` on install and on every upgrade (role 1, skipping users who are already members), so a site upgrading from an older version gets its existing owners enrolled. Every path is idempotent: a repeated create, install or upgrade creates no duplicate permission, group, policy, ACL or membership. A soft-deleted actor keeps its membership until the purge, because the actor can still be restored.

Uninstall deliberately leaves the permissions, group, policy and memberships in place: an administrator may have customised the group's membership, and the rows are inert once the extra is gone.

**Manual follow-up for a non-Administrator user** is only needed for edge cases: a group removed by an administrator, an install or upgrade whose sync failed, or a user who owns an actor from before the group existed. Add the user to the **ActivityPub User** group (or a group with a policy containing `activitypub_account`, `frames` and `components`, plus whichever action permissions the user should have). Without `frames` the manager shell does not load, without `components` the **Extras** container hides the menu entry, and without `activitypub_account` the account page is denied.

## The My ActivityPub page

The self-service page is a separate manager action: **User → My ActivityPub** (`/?a=account&namespace=activitypub`). Its menu entry requires `activitypub_account`, and so does `Controllers\Account`; the two cannot drift. It is deliberately not a tab of the admin page, so an owner never loads the admin tabs (or their processors) at all.

The page is for the logged-in user's **own** actor. The actor is resolved from `ap_actor.user` on every request; no actor id is ever read from the page or accepted from a request. Ownership is strictly one-to-one, so a user owns at most one actor. An actor that is not pending deletion has a **Profile** tab under the configuration cog and a **Rename Actor** button (the same window the admin grid offers); the [rename consequences](#renaming-an-actor) are identical for both callers.

### Who sees it

- an Administrator (the **Administrator** policy grants everything, including `activitypub_account`),
- any member of the **ActivityPub User** group, whose policy carries `activitypub_account`, `frames` and `components`,
- any other user group whose policy carries those two permissions and a manager-context ACL.

A user without `activitypub_account` does not see the menu entry and gets `permission_denied_processor` from every `Account/*` processor. A user with the permission but no actor sees the "no actor yet" message; if they also hold `activitypub_actor_create`, a **Create actor** button opens the actor create window.

An actor that is **pending deletion** (`ap_actor.deletedon` set) still renders, with a warning: its activity and interactions stay readable, while the follower approve/unapprove/remove actions are disabled and the Profile tab is omitted until an administrator restores or purges the actor.

### The Profile tab

The Profile tab under the configuration cog edits the actor's own public details: **Type** (the selector is limited to `Service::ACTOR_TYPES`), **Display Name** (`fullname`, at most 100 characters), **Profile** (the profile URL, at most 255 characters), **Avatar** (`icon`, at most 255 characters) and **Manually Approves Followers**. Values are trimmed and clamped to those bounds, matching actor creation. The username is not edited here: use **Rename Actor**, which keeps the alias and federation rules described in [Renaming an actor](#renaming-an-actor).

Saving posts the five fields to `Account\UpdateActor`, which resolves the caller's own actor from `ap_actor.user` and never reads an actor id, owner, username, soft-delete state or key from the request. The updated fields are stored on the actor row and the response returns the refreshed actor summary. When at least one of the five document fields changed, the save also federates one signed `Update{Person}` to the approved followers through the delivery queue (the same document and queue path a rename uses; failed rows are retried by `cli/deliver.php`). A save that changes nothing sends nothing; an administrator's actor save follows the same rule, and an owner reassignment alone does not federate. A soft-deleted actor is refused.

### The notification box

Above the tabs, the notification box shows the **unread notifications** of the actor, split by type. They live in `ap_notification`: a row is inserted when a like, reply, share or follow arrives for one of the actor's posts (or for the actor itself, for a follow), and deleted when the owner marks all as read (or clears a type) or when the triggering inbound/follower row is removed.

- **Likes** and **Shares** — notifications recorded from an inbound `Like` / `Announce` that resolved to one of the actor's local posts (a resource or a status),
- **Replies** — notifications recorded from an inbound `Create` that resolved to a reply on one of the actor's local posts,
- **Followers** — notifications recorded when a new follower row is created. The separately reported `pending_followers` count still comes from pending follow requests (`ap_follower.approved = 0`) of the actor and is not affected by marking notifications read.

Each notification stores the remote actor URI as its `source`, the canonical target post URI as its `target` (empty for a follow), and the triggering inbound id when there is one. No notification is recorded when the target is external/unresolved or the owner is not a local actor. There is **no backfill**: inbound/follower rows that existed before the 0.17.0 upgrade are not converted into notifications, so the notification box starts empty after the upgrade and only records arrivals from then on.

Each type links to the matching list: follows open **My Followers** filtered to pending, likes/replies/shares open **Interactions on my posts** with the type filter applied. **Mark all read** deletes every notification of the actor; the `Account\MarkSeen` processor also accepts a `types` list and, when given, deletes only those types. The page also reports the raw totals to the UI. The box hides its counts when every enabled type is at zero.

### Notification toggles

The checkboxes (likes, replies, shares, new followers) are stored per user in a `modUserSetting` row with `namespace = activitypub` and key `notifications`, holding JSON of the form:

```json
{"types":{"like":true,"reply":true,"share":true,"follow":true}}
```

Preference rows written by older versions that still carry a `seen` map load fine: the map is ignored and rewritten away on the next save. Disabling a type hides its count and badge but does **not** stop notifications from being recorded — toggling the type back on shows the pending items that arrived while it was off. A missing row means every type on; a malformed value falls back to the same defaults instead of breaking the page. Unknown type keys are refused by `Account\SavePreferences` and `Account\MarkSeen`.

### The Posts section

The **My Posts** tab is a standalone status composer and the caller's own statuses. It is the only place a status is written by hand.

The composer is a plain-text `Ext.form.TextArea` (not `modx-texteditor`): no HTML is accepted, and the server escapes and linkifies the stored text on the way out. The audience select offers the same public/unlisted/followers levels as the resource tab, and a character counter is driven by the server-provided `MAX_LENGTH` (5000). The client refuses an empty or oversized post before sending it; the server remains authoritative and answers with the matching `activitypub.status.err_*` key.

A status is **not** a MODX resource and has **no HTML permalink**. Its canonical object URI is `{owner}/posts/{activity id}`, and the served document omits `url`. The note above the composer says so: the post appears in followers' timelines according to the chosen audience, not as a page on the site. **Posting is always as your own actor** — the processor resolves the actor from `ap_actor.user` and never reads an actor id from the request. An administrator who owns no actor cannot post as someone else (the request fails with `activitypub.status.err_no_actor`); if the caller owns the site actor, the site actor is theirs to post as.

The grid lists only the caller's own statuses, newest first, with an excerpt, the audience and the created/edited dates. It excludes everything retracted by a `Delete` row. The context menu offers:

- **Edit** — reads the full content through `Status\Get` into the composer in update mode. Saving with the same content and audience writes no row and delivers nothing; the page says "nothing changed" instead of claiming an update. An audience-only edit federates exactly one `Update`.
- **Delete** — confirms first, then `Status\Delete` writes one `Delete`/`Tombstone` row and delivers it federatedly. A second delete returns a clear "already deleted" success and writes nothing more. The status row survives so the canonical Create id still resolves to the tombstone; the post disappears from the list.

All calls are short, on-demand requests: no polling. A create, update or delete refreshes the grid and shows a status message; a delete also refreshes the notification box. A soft-deleted actor is refused by the service, so a pending-deletion actor publishes nothing new.

### The Linked account tab

The **Linked account** tab links the actor to an external Mastodon account. There is no OAuth redirect: you paste the instance host and an access token.

1. On the Mastodon instance, open **Preferences → Development → New application**, create an application with the `read:accounts` and `write:statuses` scopes, and copy its **access token**.
2. On this page, enter the instance host (`mastodon.social`, or `https://mastodon.social/`, no path or port) and paste the token. Once the typed host looks like a public instance, a helper link under the **Instance** field opens `{instance}/settings/applications/new` on the instance in a new tab — that is the same page as **Preferences → Development → New application**.
3. **Link account** verifies the token by calling the instance's `GET /api/v1/accounts/verify_credentials`. Only a `200` stores anything: the actor id, `acct`, `username`, `display_name` and `avatar` are kept in the credential's `meta` JSON, the token is encrypted at rest, and `verifiedon` is stamped with the server time.

Once linked, the tab shows `@acct@instance`, the display name, the avatar, the verification date, a **Cross-post new posts to this account** checkbox and **Unlink account** (with a confirmation). The checkbox stores the preference in `meta.enabled` (default on when linking); a `401`/`403` from the instance flips `meta.invalid` and the tab shows a red "re-link" warning until a new token is pasted.

**Re-linking** (pasting a new token for the same service) replaces the single `(actor, service)` row in place, keeping the original `createdon` and the enabled flag. A re-link clears an earlier `meta.invalid` flag, because the new token was just verified. **Unlinking** deletes the row — the token and the account metadata are gone — and is idempotent: a second unlink (or a retry after a dropped response) succeeds. Already-cross-posted statuses stay on the Mastodon instance.

The token is never returned to the page and never logged. The read path (`Credential\Get`) and the write paths (`Link`, `Unlink`, `SetEnabled`) return only the public summary:

```json
{"linked":true,"service":"mastodon","instance":"mastodon.social",
 "handle":"alice@mastodon.social","acct":"alice","username":"alice",
 "display_name":"Alice","avatar":"https://…","verifiedon":1690000000,
 "enabled":true,"invalid":false,"invalid_reason":""}
```

A failed verification shows the classified error inline and stores nothing: `unauthorized` (the instance rejected the token), `invalid_instance` (not a public HTTPS host, or the instance answered 404/422), `rate_limited` (with the `Retry-After` seconds), `unreachable` (timeout or no DNS answer), `server_error` or `invalid_response`. A missing encryption key (`activitypub.secret_key`) also fails the link instead of storing the token in the clear.

All four processors act on the caller's own actor (resolved from `ap_actor.user`), require `activitypub_account`, and refuse a request that names another actor id. See [Configuration → `activitypub.secret_key`](./configuration.md#activitypubsecret_key) for what the key protects and what it does not.

#### What cross-posting mirrors

With the checkbox on, a publish is mirrored **after** the ActivityPub delivery step. The queue is durable: a publish enqueues one `ap_crosspost` row and drains it inside the same request budget; the cron worker retries whatever is left. A publish with no credential, with the checkbox off, or with an invalidated token writes no row and makes no HTTP call.

- **An article (resource)** becomes the pagetitle, a blank line, the canonical permalink (the object `url`), then the resource's clean hashtags when it has any. The composed example is `Hello world` + a blank line + `https://example.com/article` + a blank line + `#modx`.
- **An ad-hoc status** becomes its raw plain-text content.
- **Visibility** maps the ActivityPub audience: `public → public`, `unlisted → unlisted`, `followers → private` (Mastodon's followers-only visibility). The mapping lives in `Utils\CrosspostContent::VISIBILITY`.
- **Truncation** uses Mastodon's default 500-character limit (`activitypub.mastodon_character_limit` overrides it per site). The title is shortened with one ellipsis character, but the permalink is never cut: it is appended on a new line and only the text is shortened. A permalink longer than the limit is kept whole even though the status then exceeds it.
- **Edits** reuse the row and its stored Mastodon status id and call the edit endpoint; Mastodon 3.5 or newer is required. An **Update** with no stored id (the post was published before linking, or the create never succeeded) turns the row `dead` with `no_remote` instead of posting a duplicate. If the remote status was deleted out of band, the edit answers `404` and the row goes `dead` with `gone`.
- **Deletes** issue the API delete for a row that has a status id and settle it as `sent`. A post that was never cross-posted has no row, so a delete writes nothing. A remote status already removed out of band answers `404`, which the delete path treats as success.
- **No backfill:** posts published before the account was linked are never mirrored. Only new publishes, edits and deletes reach Mastodon.

A row is `sent` once the instance accepted it, `failed` while it waits for the retry ladder (1, 5, 15 and 60 minutes), and `dead` after five failures or after a permanent answer: `rejected` (422, the instance refused the content), `gone` (404 on an edit), `token_invalid` (401/403, which also flags the credential and stops later enqueues), `missing` (the local resource or status disappeared) or `no_remote`. A dead row is never retried automatically; it records why that post has no mirror. Re-linking a token does not resurrect dead rows.

**Editing and deleting old posts has a shelf life.** The worker prunes resolved rows: `sent` rows after `activitypub.crosspost_retention_days` (default **365** days) and `dead` rows after `activitypub.crosspost_dead_retention_days` (default **30** days). A `sent` row is what stores the Mastodon status id, so once it is pruned the mirror can no longer be edited or deleted from here — an **Edit** records a new `dead` row with `no_remote` instead of posting a duplicate, and a **Delete** writes nothing and leaves the status on the instance. Set the sent window to cover how long you expect to edit old posts. See [Configuration → Cross-post queue retention](./configuration.md#cross-post-queue-retention).

What the link still cannot do: it does not read the remote timeline or remote replies into the Interactions tab, it does not import older posts (no backfill), and it cannot revoke the token on the instance — deleting the application on the instance (or unlinking here) is the revocation path.

### What a non-admin can and cannot do

With only `activitypub_account` the owner can:

- read the outbox history of their own actor (`Activity/GetList` with an actor filter),
- read the followers of their own actor and approve, unapprove or remove them (`Follower/GetList`, `UpdateFromGrid`, `Remove`, `RemoveMultiple`),
- read inbound interactions on their own posts (`Inbound/GetList` with an `owner` scope),
- open the payload viewer for their own activity and inbound rows (`Activity/GetPayload`, `Inbound/GetPayload`),
- edit their own actor's profile fields (`Account/UpdateActor`, see [The Profile tab](#the-profile-tab)),
- rename their own actor (`Actor/Rename` without an id always acts on the caller's own actor),
- link, re-link, unlink and toggle cross-posting for their own actor's external account (`Credential/Link`, `Unlink`, `Get`, `SetEnabled`),
- create, edit and delete their own statuses (`Status/Create`, `Status/Update`, `Status/Delete`, `Status/Get`, `Status/GetList`).

They cannot:

- read or act on another actor's rows, even by sending that actor's id, a `resource` id or a row id. The server ignores the request scope and pins it to the caller's actor before the query; a row resolved by id is checked against that actor before it is served or written,
- remove activity or inbound rows (those processors keep their granular gates),
- post as another actor: `Status/*` always pins the caller's own actor, and an administrator without an actor cannot post at all,
- read or write the admin page, the queue, delivery or access control.

An Administrator — or any user holding the granular permission for a processor — keeps full visibility: `Permissions::accountScope()` returns "unscoped" only for them.

The ownership matrix:

| Caller | Own activity/followers/inbound | Another actor's rows |
| --- | --- | --- |
| Administrator / granular permission | read, write as permitted | read, write as permitted |
| `activitypub_account` only | read; followers approve/remove; own actor rename; own statuses create/edit/delete | refused (empty on lists, `permission_denied_processor` on a forged id; `status.err_nfs` on a foreign status id) |
| No `activitypub_account` | `permission_denied_processor` | `permission_denied_processor` |

The status matrix is narrower on purpose: `Status/*` ignores `actor` in the request and always writes as the caller's actor, whatever granular permissions the caller holds.

| Caller | Own statuses | Another actor's status id | No actor |
| --- | --- | --- | --- |
| Administrator with their own actor | create, edit, delete | `status.err_nfs`, row unchanged | n/a |
| `activitypub_account` only | create, edit, delete | `status.err_nfs`, row unchanged | lists empty; create fails with `status.err_no_actor` |
| Administrator without an actor | cannot post as another actor (`status.err_no_actor`) | `status.err_nfs` | create fails cleanly |

### Two failure modes an administrator may hit

1. **The page is denied for a legitimate owner.** The user is not in the **ActivityPub User** group (or the group has no manager-context access with the `ActivityPub User` policy). Actor create and reassign now maintain the membership, and the purge drops it; a manual grant is only needed for edge cases such as a group an administrator removed, an install or upgrade whose sync failed, or a pre-existing actor owner who was never synced. Re-running the package upgrade or adding the user to the group fixes it.
2. **The page cannot render at all.** The group's policy is missing `frames` (the manager shell does not load) or `components` (the core **Extras** container, and therefore the child menu entry, stays hidden), or the menu row has not arrived yet. `frames`, `components` and `activitypub_account` are all installed on the group policy by the package upgrade; the page works only after the upgrade has run and the manager menu cache has been flushed.

## Actors

The list of `ap_actor` rows with type, username, fullname, profile, icon and the `manuallyApprovesFollowers` flag. From here you can:

- **create an actor** — the create window lists only MODX users that do not have an actor yet (a user can own at most one), an actor type (Person, Application, Group, Organization or Service) and the approval checkbox. The username is derived from the user and slugified, with `-2`, `-3` … suffixes on collision; you cannot type the username yourself,
- **edit** inline or through the window — type, fullname, profile, icon and `manuallyApprovesFollowers` can change; the username is fixed here. A save that changes one of those document fields federates an `Update{Person}` to the approved followers (see [Federation → Editing the actor profile](./federation.md#editing-the-actor-profile)). The `Actor/UpdateFromGrid` processor also accepts an owner (`user`) reassignment, which moves the self-service group membership to the new owner and does not federate on its own,
- **rename** the username (context menu **Rename Actor**, or the same button on the My ActivityPub page) — see [Renaming an actor](#renaming-an-actor),
- **remove** an actor — see [Removing an actor](#removing-an-actor).

Actor documents carry RSA public keys generated on first use; the keys are never accepted from input and never shown in the grid.

## Renaming an actor

A rename changes the username only. The actor row, its RSA key, its followers and its posts are untouched: **this is not a Move**, no `movedTo` is ever written, and nobody has to follow again.

The confirmation window states the four consequences:

1. **Followers keep following.** The follower rows point at the actor id, which does not change, so no `Follow` is renegotiated.
2. **Old links keep working.** Every retired username stays resolvable: the actor document, outbox, followers, following, liked, post, activity and collection URIs under the old name answer `301` to the canonical URI. The redirect keeps the rest of the path and the query string, so `…/users/old/outbox?page=2` lands on `…/users/new/outbox?page=2`.
3. **The old name stays reserved.** It is stored in `ap_actor_alias`; no other actor can take it again, and the reservation survives the actor's deletion and purge. The actor itself may return to a name it retired: a reclaim deletes its own alias row for that name (the live name must not also be an alias) and retires the name it is leaving, so the alias table keeps exactly the names that are not current.
4. **A signed `Update{Person}` is sent** to every approved follower (one per inbox, shared inboxes collapsed) with the new actor document, including `alsoKnownAs` entries naming the retired URIs.

What a rename does **not** do:

- The old document may keep being served from an HTTP cache for up to an hour (`Cache-Control: max-age=3600`). The `Update` tells every follower to refetch; a peer that never received it (offline at the time, queue row never retried) keeps the cached old document until the cache expires and it fetches the actor again by its old URI, which redirects.
- Signatures are **not** re-verified retroactively. The keyId of every previously delivered activity was the old owner URI, and a peer that checks a stored activity's signature again after the actor moved fetches the old key document. The key material is the same; only the `#main-key` id moved. Peers that follow the `301` get the same key, peers that refuse redirects cannot verify a pre-rename signature, and peers that cached the old document keep it until their cache expires.

The username must be lowercase `[a-z0-9-]`, at most 90 characters. Uppercase, underscores, dots and `@` are refused with a clear message. A case-only change of a legacy mixed-case name is a no-op; other case variants are refused as an invalid charset.

Failure guarantees: the alias row is written **before** the actor row, so a failed actor save can never lose the old name; the processor then removes the fresh alias row and restores the username, leaving exactly the pre-rename state. A reclaim (returning to an own retired name) deletes that alias row first; a failed alias insert or actor save recreates it, so the former name stays reserved. A rename before the package upgrade has created `ap_actor_alias` is refused (`…run the package upgrade first`) instead of half-renaming. A soft-deleted actor (a pending deletion) cannot be renamed until it is restored.

## Followers

The list of remote followers, filterable by actor and searchable. From here you can:

- **approve / unapprove** a follower — inline or through the context menu. Approving a follower of a `manuallyApprovesFollowers` actor (the flag going from unapproved to approved) **federates an `Accept`** to the follower's personal inbox; the same shape the automatic approval sends, so a remote server sees one Accept per follow. A failing Accept is logged, it never breaks the manager save,
- **remove** followers (single or selected).

## Inbound

The received activities (from `ap_inbound`): time, type, actor, target and the local resource title. The raw payload is deliberately **not** shown (a payload viewer is on the [roadmap](./roadmap.md#not-yet-implemented)); rows can be removed single or in bulk — removing a row retracts it from the reply/like/share collections and deletes the notification that references it.

## Activities

The outbox history (from `ap_activity`): type, time, attributed actor, the local resource. A status row has no resource title, so its title column shows a one-line excerpt of the post and an audience hint; the full content stays out of the grid query. This tab is read-only except for removal: removing an activity row removes the post and its collections from the served outbox.

## Remote

The outbound-interactions tab. From here your actors can **like** and **boost** (send an `Announce`) any remote ActivityPub post:

1. paste the **URL of the remote post** into the toolbar field — it must be the URL of an ActivityPub object (a `Note` etc.); the extra fetches it with an `Accept: application/activity+json` request and reads its `attributedTo` (or `actor`) to find the author,
2. pick the **local actor** that sends the interaction — the combo defaults to the site actor,
3. press **Like** or **Boost** and confirm.

What happens then:

- the activity is built with a stable id (`{actor URI}#likes/{md5 of the post URI}`, or `#announces/…`), signed with the actor's key and delivered: a **Like** goes to the remote author's inbox, a **Boost** also goes to the inboxes of your actor's approved followers (it is public-addressed, so it lands in remote timelines),
- the sent activity is stored as a row in `ap_outbound` and listed in the grid below — type, time, actor, the remote post and its author,
- a post this actor already liked or boosted is refused with a message; an Undo frees it for a new Like,
- posts on `activitypub.blocklist` hosts are refused **before any HTTP request**,
- nothing is sent and no row is written while the site's base URL is a placeholder (e.g. `http://localhost` on a CLI run) or before the tables exist.

The grid's context menu offers **Undo** — it re-sends the stored activity as an `Undo` wrapping the exact original, which retracts the Like/Boost federatedly, and removes the row. **Remove** (single or selected) deletes the local record only: nothing is retracted on the remote server, and the post can be liked again afterwards.

Each actor exposes its likes as a real collection at `/users/{alias}/liked` (see [Federation](./federation.md#route-map)), so remote servers can see what the actor liked.

## Removing an actor

Removing an actor is **two-phase**. The actor is marked as deleted (`deletedon`) and every approved follower receives a signed `Delete` through the delivery queue. Its row, followers and activity history stay in place, and every public surface keeps answering until the purge: the actor document (with its public key), outbox, posts, collections and WebFinger all still serve, so a remote server can verify the `Delete` and no existing link breaks. Once no pending or sending delivery remains, the purge removes the actor and its follower/activity history.

While an actor is pending deletion the manager marks it with a "(pending deletion)" suffix in the Actors and ActivityStream grids. Deleted actors are hidden from the Actors grid by default; the toolbar's **Show deleted** filter lists them alongside the active actors.

## The ActivityPub tab of the resource form

A plugin on `OnDocFormPrerender` adds an **ActivityPub** tab to the resource edit form. The tab shows for resources whose state actually federates: it is hidden for a new resource, before the ActivityPub tables exist and for resources of a template filtered out by `activitypub.templates`. **An excluded resource keeps its tab** — the exclude checkbox is how exclusion is undone.

The tab carries the per-resource state and an embedded post-activity viewer:

- **Exclude from ActivityPub** — the checkbox opts the resource out of federation (the [opt-out](./publishing.md#the-opt-out)). When the resource is excluded, the tab shows an "excluded" banner; unchecking re-includes the resource on the next save.
- **Audience** — a select of `Public`, `Unlisted` and `Followers` (the [audience levels](./publishing.md#audience)). It shows the audience stored on the resource and writes back to it on save.
- **Hashtags** — a comma-separated list merged into the post's `tag` array (see [the hashtags of a post](./publishing.md#the-hashtags-of-a-post)). It shows the stored hashtags and writes back to them on save.
- **Interactions & Post Activity viewer** — displays inbound fediverse activity (replies, likes, and announces/shares) scoped to this resource:
  - **Summary counts**: shows a breakdown of replies, likes, and shares alongside total interactions.
  - **Interactions grid**: columns display the interaction **Type** (Reply, Like, Share), the remote **Actor** (with external link), the **Target / Object** URI, and the **Created On** timestamp.
  - **Filters and Search**: filter interactions by type (Reply, Like, Share, or All) or search by remote actor / target URI with instant debounced filtering.
  - **Pagination**: pages through interactions (10 per page) with server-side filtering via `Inbound\GetList`.
  - **Empty state**: displays a friendly empty notice if the post has not yet received remote fediverse activity.

All three fields submit with the resource form (plain field names, serialized with everything else the resource FormPanel sends), so no extra request is involved: save the resource and the values land in the resource's `ap_resource` row, and the recorded `Create`/`Update` row is addressed with the audience in the same request.

Notes:

- The values are persisted **only when the tab posted them** — a publish/unpublish from the resource tree does not change the stored state; the row it records still follows the audience already stored on the resource.
- The audience of **this** save drives the addressing even when the persistence cannot complete (the table is missing on a broken install): the save continues with the choice in the tab and one warning is logged per request.
- A save that changes none of the federated content (title, content, permalink, audience, hashtags) records **no** `Update` row — see [Publishing → The no-op suppression](./publishing.md#the-no-op-suppression).

## Known UI warts

Two display flaws exist in the current UI, both harmless to the data:

- the **"Summary" column of the Activities grid is blank for resource rows** — the grid asks for a `summary` field, but `ap_activity` has no such column. Status rows show their excerpt there (and in the pagetitle column when unhidden),
- the **resource title column of the Activities grid is hidden by default** — it is filled, just collapsed; unhide it through the grid's column menu.

They are cosmetic and listed on the [roadmap](./roadmap.md) with the other pending work.
