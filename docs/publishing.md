---
title: Publishing
description: How a MODX resource becomes an ActivityPub post — events, attribution, the opt-out, the template filter, the suppression, and the caveats.
sidebar_position: 4
---

# Publishing

## From resource to post

Four document events each record an activity row and federate it: `OnDocFormSave`, `OnDocFormDelete`, `OnDocPublished` and `OnDocUnPublished`:

| Event on a resource | Recorded activity |
| --- | --- |
| A live (published, not deleted) resource without a prior activity row | `Create` with a `Note` object |
| A re-save of a published resource that changed the federated content | `Update` with the same `Note` shape |
| A re-save of a published resource that changed **nothing relevant** | nothing — the [suppression](#the-suppression) skips the row |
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

A resource opts out of federation through the **Exclude from ActivityPub checkbox on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form)**.

An excluded resource records no activity rows: no `Create`, no `Update`, and no retraction either — an unpublish of an excluded resource sends no `Delete`. Exclusion is reversible from the tab: the tab shows for excluded resources (with an "excluded" banner) and unchecking the box re-includes the resource; the next save federates its `Create` again.

## The `activitypub.templates` filter

The `activitypub.templates` setting filters publication by resource template (the [semantics and examples](./configuration.md#activitypubtemplates) live in Configuration): empty publishes every template, a positive list (`1, 3, 4`) publishes only those templates, and any negative entry (`-0, -2, -5`) publishes every template except the negated ones.

On a document event the publication checks these gates in order:

1. the saved item is a resource,
2. **the tab state** — what the tab posted (audience, hashtags, exclude) is stored; a tree event (no tab POST) reads the stored values, and a missing value means the default,
3. the exclude gate — an excluded resource skips silently (a missing value means not excluded),
4. tables ready — before the package install has created the tables, everything skips quietly,
5. **the template filter** — a live resource whose template is filtered out skips silently (no row, no log line),
6. **the audience** — the audience level of the stored value (or a valid posted one) drives the addressing,
7. attribution (`activitypub.attribution`),
8. the action decision (Create / Update / Delete / nothing),
9. the per-request dedupe marker,
10. the [suppression](#the-suppression),
11. the row and its delivery.

Only **publication** is gated: a resource whose template is filtered out gets no `Create` or `Update` row, but a retraction is never gated. A resource that was published before the filter was configured still records — and delivers — its `Delete`/`Tombstone` when it is unpublished or deleted, so remote servers retract the stale post instead of serving it forever.

The same gate runs in the [backfill](./backfill.md#repeating-resuming-and-delivery), so a backfilled post follows the filter exactly like a published one.

## The suppression

Since 0.6.0 a manager save that changes none of the federated content writes **no row and delivers nothing**. Before saving the `Update` row the check computes the **content signature** of the save — a hash over exactly the inputs that change the federated object: the title, the rendered note content, the permalink URL (so an alias change counts), the audience level, the stored hashtags and the sensitive flag — and compares it with the content hash stored on the newest `Create`/`Update` row of the resource.

- The signature derives from the inputs, never from the built document, so volatile timestamps (`editedon`, the `updated` of the built object) and activity ids never leak into the hash — a save that only touches `editedon` changes nothing.
- An audience change, a hashtag change and an alias change all change the hash and federate.
- **A `Create` is never suppressed** — the first publish always federates, and its row stores the hash the next save compares against.
- **A `Delete` is never suppressed** and carries no hash.
- **Rows written before 0.6.0 carry no hash** — they cannot match, so the first save after the upgrade federates one `Update` (which stores the hash) and from then on the suppression works.

The suppression composes with the per-request dedupe marker: a suppressed form save followed by a tree publish in the same request stays zero rows; a federated form save followed by a tree publish stays one row.

## Content of a post

The `Note` object carries the rendered resource:

- `id` — the canonical post URI (`{site}{base_path}/users/{username}/posts/{activity id}`). The id itself is username-independent (it is the earliest `Create` row of the post). When the actor is renamed the post keeps its id; only the **actor** part of the URI changes, and the pre-rename post URI answers `301` to the new one (see [Federation → Renaming an actor](./federation.md#renaming-an-actor)),
- `url` — the full MODX URL of the resource,
- `name` — the pagetitle, `summary` — the description field,
- `content` — the resource content rendered through the parser (mentions and hashtags rewritten into links and tags; see [Consuming → Mentions and hashtags](./consuming.md#mentions-and-hashtags)), plus a `contentMap` entry for the site's `cultureKey` when set,
- `published` — `publishedon` for a `Create`, `editedon` for an `Update`,
- `sensitive` — always `0` today,
- `replies` / `likes` / `shares` — the per-post collections with their `totalItems` counts,
- `tag` — the Mention/Hashtag tags found in the content, plus the hashtags stored for the resource (see [Audience → The hashtags of a post](#the-hashtags-of-a-post)).

## Audience

Every post carries an **audience level**. A resource post stores it on the resource, chosen through [the ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form); a standalone [status](#ad-hoc-statuses) stores it on its row. The addressing of a row is built in one place, so no writer and no served document can disagree:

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

The hashtags stored for the resource (comma-separated, set through the tab) merge into the `tag` array of the object at read time, next to the hashtags parsed from the content — deduplicated case-insensitively against the parsed ones. The sanitize happens at write time (`#` prefixes stripped, trimmed, whitespace-free, capped at 25 tags of 100 characters); the read side only decodes the stored list. Row hashtags add **no** `cc` entries; only mentions address extra actors.

### Post interactions viewer

Once a resource is published and begins federating, inbound activities from across the fediverse (replies, likes, and announces/shares) targeting the post or its canonical URI are recorded. Editors can review these directly inside the resource edit form on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form), with interaction counts, type filtering, actor search, and links to remote actors.

## Ad-hoc statuses

A **status** is a standalone post that is not backed by a MODX resource: raw plain text composed for the actor, stored on the status (actor, content, audience, `createdon`, `editedon`). It federates as an ordinary `Note` — the same activity rows, outbox, collections, delivery queue and access control as a resource post.

A status follows the same lifecycle as a resource post: create, update and delete.

| Action | Status row | Activity row | Delivery |
| --- | --- | --- | --- |
| Create | new row | one `Create` / `Note` | enqueued |
| Update, identical content and audience | status updated (`editedon`) | **none** — dedupe | **none** |
| Update, audience-only change | audience / `editedon` updated | one `Update` / `Note` with the new addressing | enqueued |
| Update, changed content | content / audience / `editedon` updated | one `Update` / `Note` | enqueued |
| Delete | row kept (the canonical id still resolves) | one `Delete` / `Tombstone` in the public form | enqueued |
| Delete again | untouched | **none** — the newest row is already the `Delete` | **none** |

Rules:

- **Exactly one target per activity row.** An activity row points at one target: the resource or the status, never both, never neither.
- **The hash covers the raw text and the audience level.** The raw plain text exactly as stored and the audience level are hashed (the same 32-character hash format as the resource content hash), so a re-save with identical bytes and the same audience writes no `Update` row and delivers nothing, while an audience-only edit writes one `Update` row and delivers it. The live status row is authoritative for the effective audience, so every served row of the status — including an older `Create` — renders the current `to`/`cc`; an audience-only change therefore cannot leave a `#Public` address on a post that is now followers-only.
- **Plain text only.** The stored content is never parsed as HTML. Rendering turns blank-line separated blocks into paragraphs and single line breaks into breaks within a paragraph, and only then runs the shared [Mentions and hashtags](./consuming.md#mentions-and-hashtags) pass. `#hashtags` and resolved `@mentions` become links/tags/`cc` entries; an unresolved handle stays plain text. Status content must not be empty and can be at most 5000 characters.
- **No HTML page.** A status has no MODX resource and no `url` in its Note; a browser request for `/posts/{id}` therefore receives the plain document instead of the resource redirect (a resource post still redirects).
- **Delete keeps the row.** The status row survives (unlike a resource, which MODX deletes); the newest activity row is the `Delete`, so the canonical `Create` URI renders a tombstone and the post leaves the outbox.
- **Canonical object id.** The object keeps the id of the `Create` row of the status and actor, exactly like a resource post, so remote likes and replies stay attached across edits.

The composer UI ships in the self-service **My ActivityPub** page: **My Posts** creates, edits and deletes the caller's own statuses as plain text. See [Manager → The Posts tab](./manager.md#the-posts-tab).

## Outbound approval

With `activitypub.require_approval` on, a post is reviewed before it reaches the fediverse:

- **Held with a snapshot.** Every `Create` or `Update` of a resource or status is written *pending*, together with a snapshot of the document as it was at that save (the activity, its audience and the cross-post text). Nothing is delivered or cross-posted, and the post is not in the outbox: fetches of its URIs answer `404`.
- **One pending row per post.** Saving again while a review is pending refreshes that row's snapshot instead of adding another row.
- **Approve exactly what was reviewed.** A user with `activitypub_moderate_outbound` approves or rejects the row from the Activities tab. The approval carries the hash of the snapshot that was shown; if the post changed in between, nothing is approved and the moderator reviews again. An approved row is delivered and cross-posted.
- **Only snapshots are served.** The outbox, post, activity and collection endpoints and every delivery and cross-post read the newest approved snapshot, never the live resource or status. A later edit therefore stays invisible until its own review. Queued deliveries and cross-posts whose document does not match an approved snapshot stay queued, untouched.
- **Audience.** A narrowed audience applies at once; a widened one waits for the review.
- **Never held:** retractions (a `Delete`, an unpublished resource, a deleted status; a retraction also drops the pending review), likes, boosts, follows, profile updates.
- **Existing posts.** Rows written before the setting was on have no snapshot. While it is on they are hidden as *not reviewed* until a moderator approves them; approving one freezes the current content without delivering it again.
- **Backfill** is refused while the setting is on.
- **Fails closed.** If the `approved`/`snapshot` columns of `ap_activity` are missing (the upgrade did not run), no post is written or federated and an error is logged.

## Access control of followers-only posts

The ActivityPub content endpoints enforce the **effective audience** of a post. For a resource post it is the audience of the newest `Create`/`Update` row of that resource and actor — every row id of the post is gated the same way, so fetching an older, once-public `Create` row cannot bypass a later followers-only `Update`. For a standalone status it is the status audience (the live status row is authoritative, whether or not the audience-only edit also wrote an `Update` row). The served documents render that same live audience: `to`/`cc` come from the effective level, never from the historical columns of the row being fetched. A `Delete` is never restricted: a tombstone carries no content. A followers-only row is recognised by its `public = 0` flag, not by a `/followers` string in `to`: on a placeholder-base install its `to` is empty.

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

The 401 challenge cannot be answered by an ordinary browser. A browser request (HTML `Accept`) for a **followers-only** post therefore gets the `404` of an unauthorized fetcher — never the `302` that would advertise the page — unless the browser carries an entitled signature or the visitor is a logged-in manager. A browser request for a **public** resource post still redirects to the HTML permalink, even in secure mode: the HTML page is not protected. A standalone status has no HTML page: its browser request receives the plain document (or the same `404` when restricted) instead of a redirect.

### The HTML permalink is not protected

**This access control covers ActivityPub only.** The MODX page itself — the resource rendered on the front end, including the permalink a browser is redirected to — is **not** protected by the audience. A visitor with the page URL can still read the content. Protect the HTML page with MODX resource access groups if it must be private; the audience is an ActivityPub distribution and fetch control, not a web-page ACL. Treat it as such when publishing sensitive material.

## The every-page-federates caveat

Federation is opt-out, not opt-in: **every published page in every context federates** unless something filters it. That includes pages you may not consider "posts" — system pages, landing pages, search results templates.

What to do about it:

1. set the `activitypub.templates` filter to the templates that should post (see [the template filter](#the-activitypubtemplates-filter) and [Configuration](./configuration.md#activitypubtemplates)),
2. or tick **Exclude from ActivityPub** on the [tab](./manager.md#the-activitypub-tab-of-the-resource-form) of the pages that must not federate (or exclude them wholesale when running the [backfill](./backfill.md)).

## The event-driven-only caveat

Federation is event driven: it happens when the four document events fire. A resource changed programmatically — e.g. a snippet save that never fires the document events, or a mass save from an import script — does **not** federate and does not record an activity row.

For resources that missed their event (published before installation, or written programmatically), run the [backfill](./backfill.md) — it writes exactly the row the published path would have written.
