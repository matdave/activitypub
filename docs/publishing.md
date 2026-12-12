---
title: Publishing
description: How a MODX resource becomes an ActivityPub post — events, attribution, the opt-out, the template filter, the no-op suppression, and the caveats.
sidebar_position: 4
---

# Publishing

## From resource to post

The shipped ActivityPub plugin listens to four document events: `OnDocFormSave`, `OnDocFormDelete`, `OnDocPublished` and `OnDocUnPublished`. On each, it records an `ap_activity` row and federates it:

| Event on a resource | Recorded activity |
| --- | --- |
| A live (published, not deleted) resource without a prior activity row | `Create` with a `Note` object |
| A re-save of a published resource that changed the federated content | `Update` with the same `Note` shape |
| A re-save of a published resource that changed **nothing relevant** | nothing — the no-op [suppression](#the-no-op-suppression) skips the row |
| Unpublish or delete of a resource that has activity rows | `Delete` with a `Tombstone` object; the prior rows stay in the outbox history |
| A resource that was never published goes non-live | nothing (there is nothing to announce or retract) |

The manager form and the resource tree can both fire for one request (a form save also fires `OnDocPublished`, tree publish fires `OnDocPublished` without `OnDocFormSave`). A per-request marker on the `modX` instance keeps **one activity per resource and state** per request; repeating the same event in sequence records a row only when the content changed.

Every document-event branch is wrapped: a federation failure is logged, it never breaks the save.

## The canonical post id

Post URIs are resource-stable across edits. The canonical id of a post is the id of the `Create` row that published the resource (the earliest `Create` row of the same actor; a resource without a `Create` row falls back to its earliest row). Later `Update` and `Delete` rows carry **that same object id**, so a remote server updates the object it already knows instead of collecting a new one — and its likes and replies stay attached to it.

## Attribution

`activitypub.attribution` (see [Configuration](./configuration.md#activitypubattribution)) picks the owning actor:

- `site` — the site actor (default),
- `author` — the resource creator's actor, skipped with a log line when there is none,
- `author_with_fallback` — the author's actor, else the site actor.

Ownership follows the resource **creator** (`createdby`), not the last editor.

## The opt-out

A resource opts out of federation through the **Exclude from ActivityPub checkbox on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form)** — stored in the resource's `ap_resource` row since 0.6.0.

An excluded resource records no activity rows: no `Create`, no `Update`, and no retraction either — an unpublish of an excluded resource sends no `Delete`. Exclusion is reversible from the tab: the tab shows for excluded resources (with an "excluded" banner) and unchecking the box re-includes the resource; the next save federates its `Create` again.

## The `activitypub.templates` filter

The `activitypub.templates` setting filters publication by resource template (the [semantics and examples](./configuration.md#activitypubtemplates) live in Configuration): empty publishes every template, a positive list (`1, 3, 4`) publishes only those templates, and any negative entry (`-0, -2, -5`) publishes every template except the negated ones.

On a document event the plugin walks these gates in order:

1. the resource is a `modResource`,
2. **the tab state** — what the tab posted (audience, hashtags, exclude) is persisted to the resource's `ap_resource` row; a tree event (no tab POST) reads the stored row, a missing row being the default state,
3. the exclude gate — an excluded resource skips silently (a missing row means not excluded),
4. `tablesReady()` — before the package install has created the tables, everything skips quietly,
5. **the template filter** — a live resource whose template is filtered out skips silently (no row, no log line),
6. **the audience** — the audience level of the stored row (or a valid posted one) drives the addressing,
7. attribution (`activitypub.attribution`),
8. the action decision (Create / Update / Delete / nothing),
9. the per-request dedupe marker,
10. the [no-op suppression](#the-no-op-suppression),
11. the row and its delivery.

Only **publication** is gated: a resource whose template is filtered out gets no `Create` or `Update` row, but a retraction is never gated. A resource that was published before the filter was configured still records — and delivers — its `Delete`/`Tombstone` when it is unpublished or deleted, so remote servers retract the stale post instead of serving it forever.

The same gate runs in the [backfill](./backfill.md#idempotency-resume-and-delivery), so a backfilled post follows the filter exactly like a published one.

## The no-op suppression

Since 0.6.0 a manager save that changes none of the federated content writes **no row and delivers nothing**. Before saving the `Update` row the plugin computes the **content signature** of the save — a hash over exactly the inputs that change the federated object: the title, the rendered note content, the permalink URL (so an alias change counts), the audience level, the stored hashtags and the sensitive flag — and compares it with the content hash stored on the newest `Create`/`Update` row of the resource.

- The signature derives from the inputs, never from the built JSON, so volatile timestamps (`editedon`, the `updated` of the built object) and activity ids never leak into the hash — a save that only touches `editedon` is a no-op.
- An audience change, a hashtag change and an alias change all change the hash and federate.
- **A `Create` is never suppressed** — the first publish always federates, and its row stores the hash the next save compares against.
- **A `Delete` is never suppressed** and carries no hash.
- **Rows written before 0.6.0 carry no hash** — they cannot match, so the first save after the upgrade federates one `Update` (which stores the hash) and from then on the suppression works.

The suppression composes with the per-request dedupe marker: a suppressed form save followed by a tree publish in the same request stays zero rows; a federated form save followed by a tree publish stays one row.

## Content of a post

The `Note` object carries the rendered resource:

- `id` — the canonical post URI (`{site}{base_path}/users/{username}/posts/{activity id}`),
- `url` — the full MODX URL of the resource,
- `name` — the pagetitle, `summary` — the description field,
- `content` — the resource content rendered through the parser (mentions and hashtags rewritten into links and tags; see [Consuming → Mentions and hashtags](./consuming.md#mentions-and-hashtags)), plus a `contentMap` entry for the site's `cultureKey` when set,
- `published` — `publishedon` for a `Create`, `editedon` for an `Update`,
- `sensitive` — always `0` today,
- `replies` / `likes` / `shares` — the per-post collections with their `totalItems` counts,
- `tag` — the Mention/Hashtag tags found in the content, plus the hashtags stored on the resource's `ap_resource` row (see [Audience → The hashtags of a post](#the-hashtags-of-a-post)).

## Audience

Every post carries an **audience level** — the audience stored on the resource's `ap_resource` row, chosen through [the ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form). The addressing of the row is built in one place (`Service::audienceFor()`), so no writer can disagree:

| Level | `to` | `cc` | `public` flag | In the public outbox | Delivered to |
| --- | --- | --- | --- | --- | --- |
| `public` *(default)* | `https://www.w3.org/ns/activitystreams#Public` | the followers collection | 1 | yes | the followers |
| `unlisted` | the followers collection | `https://www.w3.org/ns/activitystreams#Public` | 1 | yes | the followers |
| `followers` | the followers collection | *(empty)* | 0 | **no** | the followers |

Rules:

- **`public` is byte-compatible with the pre-0.4.0 addressing** — every post written before the tab existed is a `public` post.
- **A `followers` post never appears in the anonymous outbox** but is still delivered to the inboxes of the actor's approved followers — the followers collection in `to` expands at delivery time (see [Federation → Delivery](./federation.md#delivery)). The outbox picks the newest `Create`/`Update` row of each post first and then filters on that row's effective audience, so a public post downgraded to followers disappears and a followers post upgraded to public reappears. Unlisted is the Mastodon shape: readable by everyone who has the URI, pushed only to the followers.
- **An invalid or missing value falls back to `public`** — the tab POST wins over the stored value, the stored value wins over `public`.
- **A retraction (the `Delete`/`Tombstone` row) keeps the minimal public form** — an unpublish must be publicly visible, whatever audience the post had.
- **The backfill always writes `public`** — backfilled posts are public by definition; the tab is where the audience is set going forward.
- **The placeholder rule applies on every branch**: on a placeholder base URL (`http://localhost`, a bare IP, a reserved domain — see [the backfill](./backfill.md)) the followers URL is omitted everywhere, so a `followers` post on such a base carries `to: []`, `cc: []` and delivers nothing. A bogus followers URL is never written.

### The hashtags of a post

The hashtags stored on the resource's `ap_resource` row (comma-separated, set through the tab) merge into the `tag` array of the object at read time, next to the hashtags parsed from the content — deduplicated case-insensitively against the parsed ones. The sanitize happens at write time (`#` prefixes stripped, trimmed, whitespace-free, capped at 25 tags of 100 characters); the read side only decodes the stored list. Row hashtags add **no** `cc` entries; only mentions address extra actors.

### Post interactions viewer

Once a resource is published and begins federating, inbound activities from across the fediverse (replies, likes, and announces/shares) targeting the post or its canonical URI are recorded in `ap_inbound`. Editors can review these directly inside the resource edit form on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form), complete with interaction counts, type filtering, actor search, and links to remote actors.

## Access control of followers-only posts

The ActivityPub content endpoints enforce the **effective audience** of a post: the audience of the newest `Create`/`Update` row of that resource and actor. Every row id of the post is gated the same way, so fetching an older, once-public `Create` row cannot bypass a later followers-only `Update`. A followers-only row is recognised by its `public = 0` flag, not by a `/followers` string in `to`: on a placeholder-base install its `to` is empty.

| Endpoint | Anonymous | Signed, not entitled | Entitled |
| --- | --- | --- | --- |
| `/users/{actor}/posts/{id}` (object) | `401` + `WWW-Authenticate: Signature` | `404` | `200`, `private, no-store` |
| `/users/{actor}/posts/{id}/activity` | `401` + challenge | `404` | `200`, `private, no-store` |
| `/users/{actor}/posts/{id}/replies`, `/likes`, `/shares` | `401` + challenge | `404` | `200`, `private, no-store` |
| `/users/{actor}/outbox` | lists public and unlisted only | n/a | — |
| `/users/{actor}/followers`, `/liked` | anonymous unless [signed requests are required](#signed-requests) | — | — |

Entitled requesters are: the owning actor, an approved follower of that actor, a locally logged-in manager, or an actor named in the **rendered** `to`/`cc` (mentions are merged into `cc` at render time). A signed request must carry a `Date` header within the verifier tolerance and a signature over `(request-target)` and `date`. The `401` challenge is `Signature realm="ActivityPub",headers="(request-target) host date",algorithm="rsa-sha256"`; browsers ignore the unknown scheme, but ActivityPub clients use it.

Public and unlisted posts stay anonymously readable — anything addressed `#Public` must remain public (ActivityPub §5.6) — and keep the public cache headers. Only restricted responses are `private, no-store`.

### Signed requests

The `activitypub.require_signed_requests` setting (default off) gates **every** content endpoint, including public posts and the `followers`/`liked` collections. Unsigned or unverifiable requests get `401`; a valid signature from any actor is enough. WebFinger, host-meta, NodeInfo and the actor document stay anonymous, because remote servers fetch the actor's public key without a signature.

The 401 challenge cannot be answered by an ordinary browser. A browser request (HTML `Accept`) for a **followers-only** post therefore gets the `404` of an unauthorized fetcher — never the 302 that would advertise the page — unless the browser carries an entitled signature or the visitor is a logged-in manager. A browser request for a **public** post still redirects to the HTML permalink, even in secure mode: the HTML page is not protected.

### The HTML permalink is not protected

**This access control covers ActivityPub only.** The MODX page itself — the resource rendered on the front end, including the permalink a browser is redirected to — is **not** protected by the audience. A visitor with the page URL can still read the content. Protect the HTML page with MODX resource access groups if it must be private; the audience is an ActivityPub distribution and fetch control, not a web-page ACL. Treat it as such when publishing sensitive material.

## The every-page-federates caveat

The plugin is opt-out, not opt-in: **every published page in every context federates** unless something filters it. That includes pages you may not consider "posts" — system pages, landing pages, search results templates.

What to do about it:

1. set the `activitypub.templates` filter to the templates that should post (see [the template filter](#the-activitypubtemplates-filter) and [Configuration](./configuration.md#activitypubtemplates)),
2. or tick **Exclude from ActivityPub** on the [tab](./manager.md#the-activitypub-tab-of-the-resource-form) of the pages that must not federate (or exclude them wholesale when running the [backfill](./backfill.md)).

## The event-driven-only caveat

Federation is event driven: it happens when the four document events fire. A resource changed programmatically — e.g. `$resource->save()` in a snippet that never fires the document events, or a mass `save()` from an import script — does **not** federate and does not record an activity row.

For resources that missed their event (published before installation, or written programmatically), run the [backfill](./backfill.md) — it writes exactly the row the plugin would have written.
