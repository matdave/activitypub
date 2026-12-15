---
title: Roadmap
description: What is not implemented yet, and the known technical debt.
sidebar_position: 10
---

# Roadmap

## Not yet implemented

- **Moderation beyond the blocklist.** No approval queues, no per-actor mutes, no report handling, no content filtering — see [Consuming → The moderation stance](./consuming.md#the-moderation-stance).
- **Tag landing pages.** Hashtags link to a plain `?tag=` query on the site root; a tag archive page is a deliberate future nicety.
- **Outbound follows and a remote feed.** A manager can follow a remote actor (`@user@domain` or an actor URL) from the manager's remote-interactions tab — the same surface as the outbound `Like`/`Announce` feature. The `Follow` is delivered signed, an inbound `Accept`/`Reject` resolves the pending state, `Undo/Follow` unfollows, and the `following` collection stops reporting a hardcoded `totalItems: 0`. Posts that followed actors deliver to the inbox (today they are dropped — only activities targeting a local post are stored) are kept in a new remote-post table, and a cached, chunk-based `activitypubFeed` snippet (`&limit`/`&actor`/`&tpl`) renders the latest posts anywhere on the site — so a site can surface, say, its own Mastodon account's timeline. Push-only: the timeline draws from inbox deliveries, not from polling public outboxes.
- **MODX 2.x compatibility layer.** Deliberately deferred to a post wrap-up phase in the project plan — it starts only after every feature works on 3.x. Legacy namespaces vs MODX 3's `MODX\Revolution`, `modx->services` registration differences in the bootstrap.

## Known technical debt

- **Actor username naming.** Usernames are auto-derived (slugified, `-2`/`-3` … on collision) and immutable afterwards: the manager's update processor ignores user and username changes. Renaming an actor would break remote servers' cached URIs and needs a deliberate design.
