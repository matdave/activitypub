---
title: Manager
description: The five tabs of the ActivityPub manager page — actors, followers, inbound, activities and remote — plus the ActivityPub tab of the resource edit form.
sidebar_position: 8
---

# The manager page

The extra ships one manager page: **manager → ActivityPub** (`/?a=home&namespace=activitypub`). It has five tabs.

## Actors

The list of `ap_actor` rows with type, username, fullname, profile, icon and the `manuallyApprovesFollowers` flag. From here you can:

- **create an actor** — the create window lists only MODX users that do not have an actor yet (a user can own at most one), an actor type (Person, Application, Group, Organization or Service) and the approval checkbox. The username is derived from the user and slugified, with `-2`, `-3` … suffixes on collision; you cannot type the username yourself,
- **edit** inline or through the window — only type, fullname, profile, icon and `manuallyApprovesFollowers` can change; the user and username are fixed,
- **remove** an actor — see [Removing an actor](#removing-an-actor).

Actor documents carry RSA public keys generated on first use; the keys are never accepted from input and never shown in the grid.

## Followers

The list of remote followers, filterable by actor and searchable. From here you can:

- **approve / unapprove** a follower — inline or through the context menu. Approving a follower of a `manuallyApprovesFollowers` actor (the flag going from unapproved to approved) **federates an `Accept`** to the follower's personal inbox; the same shape the automatic approval sends, so a remote server sees one Accept per follow. A failing Accept is logged, it never breaks the manager save,
- **remove** followers (single or selected).

## Inbound

The received activities (from `ap_inbound`): time, type, actor, target and the local resource title. The raw payload is deliberately **not** shown (a payload viewer is on the [roadmap](./roadmap.md#not-yet-implemented)); rows can be removed single or in bulk — removing a row retracts it from the reply/like/share collections and counts.

## Activities

The outbox history (from `ap_activity`): type, time, attributed actor, the local resource. This tab is read-only except for removal: removing an activity row removes the post and its collections from the served outbox.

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

- the **"Summary" column of the Activities grid is always blank** — the grid asks for a `summary` field, but `ap_activity` has no such column,
- the **resource title column of the Activities grid is hidden by default** — it is filled, just collapsed; unhide it through the grid's column menu.

They are cosmetic and listed on the [roadmap](./roadmap.md) with the other pending work.
