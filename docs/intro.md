---
title: Introduction
description: What the MODX ActivityPub extra is, what works today, and where the specs live.
sidebar_position: 1
---

# MODX ActivityPub

The `MatDave\ActivityPub` extra turns a MODX 3 site into an [ActivityPub](https://activitypub.rocks/) server:

- your published resources federate as posts (`Create`/`Update`/`Delete` activities, delivered signed to follower inboxes),
- remote servers can follow your users (WebFinger discovery, actor documents, follower collections, an inbox that answers `Follow` with a signed `Accept`),
- replies, likes and shares from the fediverse are collected, counted and served back as per-post collections.

Version 0.3.0. Requires PHP >= 8.1 and MODX 3.x. MODX 2.x is not supported yet.

## What works today

| Feature | Status |
| --- | --- |
| Publishing — `Create`/`Update`/`Delete` activities recorded on document save, publish, unpublish and delete | works |
| Per-template publish filter — `activitypub.templates` gates publication by template: empty = every template, a positive list = allowlist, any negative entry = exclusion list; retractions are never gated | works |
| Delivery — HTTP-signed POSTs to the inboxes of approved followers, shared inboxes collapsed, 5-second batch budget | works |
| Discovery — `/.well-known/webfinger`, `/.well-known/host-meta`, `/.well-known/nodeinfo` without webserver rewrite rules | works |
| Actors — the site actor is created automatically; per-user actors are created and managed in the manager | works |
| Follows — `Follow` stored and answered with a signed `Accept` (automatic, or on manager approval), `Undo/Follow` unfollows | works |
| Inbox — `Like`, `Announce` (boost) and `Create` (replies) stored per target post, `Undo`/`Delete` retract them | works |
| Signature enforcement — missing or unverifiable signatures get `401`, key/actor mismatch and blocked hosts get `403`, redeliveries get `202` | works |
| Collections — outbox and per-user inbox are paged `OrderedCollection`s; each post exposes `replies`, `likes` and `shares` with counts | works |
| Manager — a four-tab page: Actors, Followers, Inbound, Activities | works, with two known UI warts (see the [manager page](./manager.md)) |
| Backfill — resources published before the extra was installed, via a snippet or the CLI | works (see [Backfill](./backfill.md)) |
| Mentions and hashtags — `@user@domain` handles and `#tags` in content become tags, links and cc addressing | works |
| Blocklist — blocked domains are refused at the inbox (`403`) and skipped in delivery | works |
| Outbound `Like`/`Announce` from your site to remote posts | not yet |
| Inbound payload viewer (the stored JSON is in the database, the manager shows it without the payload) | not yet |
| Moderation beyond the blocklist | not yet |
| Per-post audience control (every post goes to Public / followers) | not yet |
| MODX 2.x support | not yet |

See the [roadmap](./roadmap.md) for the not-yet list and the known technical debt.

## The moving parts

The extra ships one plugin, one snippet, one template variable, seven system settings and four database tables:

- the **ActivityPub plugin** maps the discovery endpoints into the API and records activities when resources are saved,
- the **`activitypubBackfill` snippet** (and its CLI twin) turns resources that were published before installation into posts,
- the **`activitypubExclude` TV** opts a resource out of federation,
- the settings live in the `activitypub` namespace (see [Configuration](./configuration.md)),
- `ap_actor`, `ap_activity`, `ap_follower` and `ap_inbound` hold the actors, the outbox history, the followers and the received activities.

The API itself is a Slim 4 front controller served under `activitypub.base_path` (default `/activitypub`); the plugin routes discovery and API requests to it, so no webserver configuration is needed. The full route map is on the [federation page](./federation.md).

:::note Text placeholder for a screenshot

The manager page (`/?a=home&namespace=activitypub`) shows four tabs — Actors, Followers, Inbound, Activities — described in detail on the [manager page](./manager.md).

:::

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

- [Installation](./installation.md) — install the transport, attach the TV, first run and upgrades.
- [Configuration](./configuration.md) — every system setting, its default, and what breaks if it is wrong.
- [Publishing](./publishing.md) — how a resource becomes a post, and the caveats.
- [Federation](./federation.md) — the endpoint map, the JSON shapes, signatures and delivery.
- [Consuming](./consuming.md) — what happens to activities that arrive at your inbox.
