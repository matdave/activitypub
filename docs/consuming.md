---
title: Consuming
description: What happens to activities that arrive at your inbox — storage, collections, mentions and the moderation stance.
sidebar_position: 7
---

# Consuming

Every inbox POST (shared and personal) is verified first — see [Federation → HTTP signatures](./federation.md#http-signatures) and the [response matrix](./federation.md#inbox-response-matrix). Only verified activities are applied.

(The mirror direction — your site liking and boosting remote posts — is the manager's [Remote tab](./manager.md#remote).)

## What is stored

A verified `Create`, `Like` or `Announce` is stored. A `Follow` is not stored as an activity — it becomes a follower entry. `Undo` removes a stored activity (an undone `Like`/`Announce`, or the follower entry for an undone `Follow`). A verified `Delete` either removes everything stored for a remote actor that deleted itself (only the actor's own delete is honoured; the local actor is never touched) or retracts the stored copies of a remote post that was deleted on the remote side.

Redeliveries are skipped: if a stored copy matches the activity's own id, or the same actor + type + target, the activity is not stored again (the inbox answers `202`).

## The inbox collections

`GET /users/{alias}/inbox` and `GET /inbox` return a paged list of the stored activities as compact data (`id`, `type`, `actor`, `object` — not the full activity), newest first.

The listing shows only rows whose target post is **public or unlisted**. Interactions with a followers-only post (a resource or a standalone [status](./publishing.md#ad-hoc-statuses)) are not listed by either the personal or the shared inbox, and rows whose target cannot be resolved to a local post are **excluded** rather than shown, because their visibility cannot be established. So the listing cannot confirm that a restricted post exists (ActivityPub §5.6: a shared inbox must not present objects not addressed to Public).

`totalItems` is the visible count; the collection still shows no per-post counts, only the aggregate of what is already anonymously visible.

When `activitypub.require_signed_requests` is on, the listing needs a valid signature: an unsigned or unverifiable fetch gets `401` with the Signature challenge, a personal inbox is readable by its owner or a local manager (any other verified actor gets `404`), and the shared inbox by any verified actor. Every inbox listing — allowed or denied — is `private`, is not stored, and must be revalidated, because its content depends on who may see the target post.

## Replies, likes and shares

Each published post exposes three collections and their counts: replies, likes and shares — the stored inbound activities for that post. The `totalItems` counts of those collections are also shown in the post's `Note` object (`replies`, `likes`, `shares`).

A remote `Create` that replies to one of your posts is stored against that post; a `Like` or `Announce` is stored against the object it targets. This applies to resource posts and standalone [statuses](./publishing.md#ad-hoc-statuses) alike — an interaction on a status is stored against that status, so it is attributable to that status in the collections and the account page counts.

## Canonical URI normalization

The target of an inbound activity is normalized to the post's canonical URI at storage time. A remote that interacted with an *alias* of the post — a different URI form that points at the same post (such as the activity link, a permalink, a trailing slash, or a collection URI) — still counts toward the same post instead of opening a second target. The resolver maps any alias form back to the canonical post URI (see [Publishing → The canonical post id](./publishing.md#the-canonical-post-id)); the same rules apply to a standalone status.

## Mentions and hashtags

When a post's content is rendered for federation (serving or delivering alike), `@user@domain` handles and `#hashtags` in the text are processed. A standalone status is rendered from plain text first (every HTML character is escaped and blank lines become paragraphs) and then goes through the same pass, so its `#tags` and `@mentions` produce the same links, tags and `cc` entries.

- A remote handle `@user@domain` is resolved through the remote's WebFinger (cached 3600 s, failures included); a bare `@username` resolves against the local actors.
- A resolved handle becomes a mention tag, a link to the remote profile, and a `cc` entry — so the mentioned server sees the post.
- A hashtag becomes a tag entry and a link to a plain `?tag=` query on the site root (no tag landing page exists — a deliberate simple default).
- Matches are never rewritten inside HTML tags (attributes), inside existing `<a>` elements, or inside URL-looking runs of text; emails (`bob@example.com`), URL path segments and HTML-entity hashes (`&#35;`) never match.

## The blocklist

`activitypub.blocklist` applies to inbound traffic too: an activity whose actor lives on a blocked host is answered `403` right away — no remote fetch, no verification, no storage. See [Configuration → the blocklist](./configuration.md#activitypubblocklist) for the format and matching semantics.

## The moderation stance

Besides the blocklist, received interactions can be moderated:

- `activitypub.inbound_require_approval` holds new replies until a moderator approves them in the Inbound tab,
- an actor owner can mute a remote actor, and `activitypub.blocked_terms` hides replies containing a listed term,
- reports are collected for moderators.

Hidden interactions stay stored but are left out of the collections, counts and notifications. Approval does not override a mute or a term. All of these apply on the next request: the responses that carry them must be revalidated by caches (see [Federation](./federation.md)). Removing a row in the Inbound tab still retracts it entirely.

For holding your *own* posts before they federate, see [Publishing → Outbound approval](./publishing.md#outbound-approval).
