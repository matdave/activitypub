---
title: Roadmap
description: What is not implemented yet, and the known technical debt.
sidebar_position: 10
---

# Roadmap

## Not yet implemented

- **No moderation beyond the blocklist.** There are no approval steps, per-actor mutes, reports or content filtering — see [Consuming → The moderation stance](./consuming.md#the-moderation-stance).
- **Tag landing pages.** Hashtags link to a plain `?tag=` query on the site root. A tag archive page may be added later.
- **Outbound follows and a remote feed.** You will be able to follow a remote actor from the manager's remote-interactions tab, the same surface as the outbound `Like`/`Announce` feature. The follow is sent with a valid signature, and an Accept or Reject from the remote side settles it. You can undo or unfollow a follow later. The following list stops showing a wrong total count. Posts from followed actors currently are not delivered to your inbox (only activities that target a local post are stored), but they will be kept in a new list of remote posts, and a cached feed snippet will show the latest posts anywhere on the site — so a site can show, for example, its own Mastodon account's timeline. The feed is fed by inbox deliveries only; it does not poll public outboxes.
- **MODX 2.x compatibility layer.** It is deferred until the project wraps up: it will start only after every feature works on MODX 3, and it covers the differences between the old MODX 2 setup and MODX 3.

## Known technical debt

- **Actor username naming.** Usernames are set once (auto-derived, with `-2`/`-3` … added on collision). Editing an actor never changes its username; renaming exists and keeps the old name reserved (see [Manager → Renaming an actor](./manager.md#renaming-an-actor)).
