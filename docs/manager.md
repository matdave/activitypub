---
title: Manager
description: The four tabs of the ActivityPub manager page — actors, followers, inbound and activities — plus the ActivityPub tab of the resource edit form.
sidebar_position: 8
---

# The manager page

The extra ships one manager page: **manager → ActivityPub** (`/?a=home&namespace=activitypub`). It has four tabs.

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

## Removing an actor

Removing an actor **cascades**: its follower rows and its whole activity (outbox) history are deleted with it, so no rows are left pointing at a gone actor id. The outbox history is not preserved — plan a removal accordingly (e.g. keep the actor and let it sit unused instead).

## The ActivityPub tab of the resource form

A plugin on `OnDocFormPrerender` adds an **ActivityPub** tab to the resource edit form. The tab shows only for resources that will actually federate: it is hidden for a new resource, before the ActivityPub tables exist, for resources ticked with the `activitypubExclude` TV and for resources of a template filtered out by `activitypub.templates`.

The tab carries two configuration fields and an embedded post-activity viewer:

- **Audience** — a select of `Public`, `Unlisted` and `Followers` (the [audience levels](./publishing.md#audience)). It shows the resource's current `activitypubAudience` value and writes back to that TV on save.
- **Hashtags** — a comma-separated list merged into the post's `tag` array (see [the hashtags of a post](./publishing.md#the-hashtags-of-a-post)). It shows the current `activitypubHashtags` value and writes back to that TV on save.
- **Interactions & Post Activity viewer** — displays inbound fediverse activity (replies, likes, and announces/shares) scoped to this resource:
  - **Summary counts**: shows a breakdown of replies, likes, and shares alongside total interactions.
  - **Interactions grid**: columns display the interaction **Type** (Reply, Like, Share), the remote **Actor** (with external link), the **Target / Object** URI, and the **Created On** timestamp.
  - **Filters and Search**: filter interactions by type (Reply, Like, Share, or All) or search by remote actor / target URI with instant debounced filtering.
  - **Pagination**: pages through interactions (10 per page) with server-side filtering via `Inbound\GetList`.
  - **Empty state**: displays a friendly empty notice if the post has not yet received remote fediverse activity.

Both audience and hashtags fields submit with the resource form (plain field names, serialized with everything else the resource FormPanel sends), so no extra request is involved: save the resource and the values land in the TVs, and the recorded `Create`/`Update` row is addressed with the audience in the same request.

Notes:

- The values are persisted **only when the tab posted them** — a publish/unpublish from the resource tree does not change the TVs; the row it records still follows the audience already stored on the resource.
- The audience of **this** save drives the addressing even when the TV cannot be persisted (the TV is missing on an exotic install): the save continues with the choice in the tab and one warning is logged per request.

## Known UI warts

Two display flaws exist in the current UI, both harmless to the data:

- the **"Summary" column of the Activities grid is always blank** — the grid asks for a `summary` field, but `ap_activity` has no such column,
- the **resource title column of the Activities grid is hidden by default** — it is filled, just collapsed; unhide it through the grid's column menu.

They are cosmetic and listed on the [roadmap](./roadmap.md) with the other pending work.
