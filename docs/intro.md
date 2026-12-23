---
title: Introduction
description: What the MODX ActivityPub extra is, what works today, and where the specs live.
sidebar_position: 1
---

# MODX ActivityPub

The ActivityPub extra turns a MODX 3 site into an [ActivityPub](https://activitypub.rocks/) server:

- your published resources federate as posts, delivered signed to follower inboxes,
- remote servers can follow your users (WebFinger discovery, actor documents, follower collections, an inbox that answers `Follow` with a signed `Accept`),
- replies, likes and shares from the fediverse are collected, counted and served back as per-post collections,
- your actors can like and boost (Announce) posts of the fediverse from the manager, signed and delivered to the remote inboxes.

Version 1.0.0-pl. Requires PHP >= 8.1 and MODX 3.x. MODX 2.x is not supported.

## Specifications and further reading

- The ActivityPub specification: [w3.org/TR/activitypub](https://www.w3.org/TR/activitypub/)
- ActivityPub community site: [activitypub.rocks](https://activitypub.rocks/)
- An approachable walkthrough: [seb.jambor.dev — Understanding ActivityPub](https://seb.jambor.dev/posts/understanding-activitypub/)
- Interoperability checks: [verify.funfedi.dev](https://verify.funfedi.dev)
- Projects this extra learned from or leans on:
  - [landrok/activitypub](https://github.com/landrok/activitypub)
  - [Automattic/wordpress-activitypub](https://github.com/Automattic/wordpress-activitypub)
  - [drupal/activitypub](https://git.drupalcode.org/project/activitypub)
  - [smolblog signature sources](https://github.com/smolblog/smolblog/tree/main/packages/framework/activitypub/src/Signatures)

## Where to go next

- [Installation](./installation.md) — install the transport, first run and upgrades.
- [Manager](./manager.md) — the two manager pages and the ActivityPub tab of the resource form.
- [Configuration](./configuration.md) — every system setting, its default, and what breaks if it is wrong.
- [Publishing](./publishing.md) — how a resource becomes a post, and the caveats.
- [Federation](./federation.md) — the endpoint map, the shapes of the data, signatures and delivery.
- [Consuming](./consuming.md) — what happens to activities that arrive at your inbox.
