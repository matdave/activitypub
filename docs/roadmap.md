---
title: Roadmap
description: What is not implemented yet, and the known technical debt.
sidebar_position: 10
---

# Roadmap

## Not yet implemented

- **Outbound `Like`/`Announce`** from your site to remote posts. Inbound likes and boosts are collected; your own likes and boosts are not sent.
- **Inbound payload viewer.** The raw JSON of every stored inbound activity is in `ap_inbound.payload`, but the manager shows the rows without the payload — a viewer needs an `Inbound\Get` processor.
- **Post-activity viewer on the resource tab.** The [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) of the resource form announces it already: the replies, likes and shares of the post belong there as part two of the tab feature.
- **Permalink access control for followers-only posts.** The [audience level](./publishing.md#audience) controls distribution: a `followers` post is absent from the public outbox, but the post permalink (`Posts/Post.php`) still serves its content to anyone with the URI and an ActivityPub `Accept` header — it does not check the `public` flag. Real access control on the permalink is the follow-up that would make the audience a true access control (see [the permalink caveat](./publishing.md#the-permalink-caveat-of-followers-only-posts)).
- **Moderation beyond the blocklist.** No approval queues, no per-actor mutes, no report handling, no content filtering — see [Consuming → The moderation stance](./consuming.md#the-moderation-stance).
- **MODX 2.x compatibility layer** (Phase 7 of the project plan): legacy namespaces vs MODX 3's `MODX\Revolution`, `modx->services` registration differences in the bootstrap.
- **Tag landing pages.** Hashtags link to a plain `?tag=` query on the site root; a tag archive page is a deliberate future nicety.

## Known technical debt

- **The hashtags TV is read per built post.** `ActivityBuilder::buildObject()` reads the `activitypubHashtags` TV of the resource once per post it builds — an O(page) cost on outbox pages and deliveries (one parser-backed TV read each). Denormalizing the tags into `ap_activity` (written at save time) would make the read side free; the read-time merge is the deliberate v0.4.0 shape because it needs no schema change and no backfill of stored rows.
- **`base_path` is not single-sourced everywhere.** `Service::ownerUri()` builds owner URIs from the `activitypub.base_path` setting, but `Delivery` and the inbox handlers each keep their own copy of the base-path/owner-URI formula (synced by comment, not by code). A change to the formula must touch every copy.
- **An update row per save.** Every manager save of a published resource appends an `Update` activity row (and federates it), even when nothing relevant changed — busy editing sessions leave a long update trail in the outbox.
- **Actor username naming.** Usernames are auto-derived (slugified, `-2`/`-3` … on collision) and immutable afterwards: the manager's update processor ignores user and username changes. Renaming an actor would break remote servers' cached URIs and needs a deliberate design.
