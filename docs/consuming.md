---
title: Consuming
description: What happens to activities that arrive at your inbox — storage, collections, mentions and the moderation stance.
sidebar_position: 7
---

# Consuming

Every inbox POST (shared and personal) is verified first — see [Federation → HTTP signatures](./federation.md#http-signatures) and the [response matrix](./federation.md#inbox-response-matrix). Only verified activities are applied.

(The mirror direction — your site liking and boosting remote posts — is the manager's [Remote tab](./manager.md#remote).)

## What is stored

A verified `Create`, `Like` or `Announce` is stored as a row in `ap_inbound`:

| Column | Content |
| --- | --- |
| `actor` | The URI of the remote actor that sent the activity |
| `type` | `Create`, `Like` or `Announce` |
| `remoteid` | The activity's own `id` (when the sender provided one) |
| `target` | The canonical URI of the local post the activity targets |
| `resource` | The local resource id the target resolved to, when it resolves |
| `status` | The local `ap_status` id the target resolved to, when it resolves |
| `payload` | The JSON exactly as it was received |
| `createdon` | When it was stored |

`Follow` is not stored here — it becomes a row in `ap_follower`. `Undo` removes a stored row (an undone `Like`/`Announce`, or the follower row for an undone `Follow`), and a verified `Delete` either removes everything stored for a remote actor that deleted itself (only the actor's own delete is honoured; the local actor is never touched) or retracts the stored copies of a retracted remote post (rows are matched against the deleting actor, so a verified sender can only retract what they sent).

Redeliveries are skipped: a stored copy matched by `remoteid`, else by actor + type + target, makes the activity a no-op (answered `202`).

## The inbox collections

`GET /users/{alias}/inbox` and `GET /inbox` return a paged `OrderedCollection` of the stored activities as compact JSON (`id`, `type`, `actor`, `object` — not the raw payload), newest first.

The listing discloses only rows whose local target post is **public or unlisted**. The `resource` / `status` column — the local target resolved at ingest — is the mapping used: it is unambiguous, while `target` may name a local post, an actor or an external object alike. A `Like` or `Announce` whose object is a followers-only post (a resource or a standalone [status](./publishing.md#ad-hoc-statuses)) is therefore not listed by either the personal or the shared inbox, so the listing cannot confirm that a restricted post exists (ActivityPub §5.6: a shared inbox must not present objects not addressed to Public). A row whose target cannot be resolved to a local post — an interaction with an external object, or an activity addressed at the actor itself — is **excluded** rather than shown, because its visibility cannot be established.

`totalItems` is the visible count; the collection still leaks no per-post counts, only the aggregate of what is already anonymously visible.

In `activitypub.require_signed_requests` mode the listing is gated: an unsigned or unverifiable fetch gets `401` with the Signature challenge, a personal inbox is readable by its owner or a local manager (any other verified actor gets `404`), and the shared inbox by any verified actor. Every inbox listing — allowed or denied — is `private, no-store, must-revalidate`, because its content depends on the target audience and the requester.

## Replies, likes and shares

Each published post exposes three collections and their counts:

- `GET /users/{alias}/posts/{id}/replies`, `…/likes`, `…/shares` — the stored inbound activities for that post,
- the `totalItems` counts of those collections are also embedded in the post's `Note` object (`replies`/`likes`/`shares`), computed with **one grouped query per page**.

A remote `Create` whose object replies to one of your posts (via `inReplyTo`) is stored against that post; a `Like` or `Announce` against the object it targets. This applies to resource posts and standalone [statuses](./publishing.md#ad-hoc-statuses) alike — an interaction on a status is stored with `ap_inbound.status`, so it is attributable to that status in the collections and the account page counts.

## Canonical URI normalization

The target of an inbound activity is normalized to the post's canonical URI at storage time. A remote that interacted with an *alias* of the post — its `…/posts/{id}/activity` URI, the MODX permalink, a trailing-slash form, or the collection URIs — still counts toward the same post instead of opening a second target. The resolver maps any alias form back to the canonical post URI (see [Publishing → The canonical post id](./publishing.md#the-canonical-post-id)); the same rules apply to a standalone status.

## Mentions and hashtags

When a post's content is rendered for federation (serving or delivering alike), `@user@domain` handles and `#hashtags` in the HTML are processed. A standalone status is rendered from plain text first — every HTML character is escaped and blank lines become paragraphs — and then goes through the same pass, so its `#tags` and `@mentions` produce the same links, tags and `cc` entries:

- a **remote handle** `@user@domain` is resolved through the remote's WebFinger (cached 3600 s, failures included); a **bare `@username`** resolves against the local actors,
- a resolved handle becomes a `Mention` tag, a linked `<a class="u-url mention">`, and a `cc` entry — so the mentioned server sees the post,
- a hashtag becomes a `Hashtag` tag and a link to a plain `?tag=` query on the site root (no tag landing page exists — a deliberate simple default),
- matches are never rewritten inside HTML tags (attributes), inside existing `<a>` elements, or inside URL-looking runs of text; emails (`bob@example.com`), URL path segments and HTML-entity hashes (`&#35;`) never match.

## The blocklist

`activitypub.blocklist` applies to inbound traffic too: an activity whose actor lives on a blocked host is answered `403` **before any HTTP signature work happens** — no remote fetch, no verification, no storage. See [Configuration → the blocklist](./configuration.md#activitypubblocklist) for the format and matching semantics.

## The moderation stance

What the blocklist covers is what exists. The extra ships **no moderation beyond it**:

- no moderation UI for inbound content (no approval queues, no per-actor mutes, no reports),
- no content filtering of replies (a valid, verified reply is stored and counted),
- no automatic removal of content from actors you keep following.

The manager's Inbound tab is the only moderation surface today: individual received activities (and their counts) can be removed there — removing a row retracts it from the collections and counts.
