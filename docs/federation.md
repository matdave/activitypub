---
title: Federation
description: The endpoint map, the JSON shapes, HTTP signatures, delivery and the inbox response matrix.
sidebar_position: 6
---

# Federation

## Route map

All routes are relative to the `activitypub.base_path` mount point (default `/activitypub`). The shipped ActivityPub plugin maps the discovery endpoints into the API through its `OnPageNotFound` handler, so **no webserver rewrite rules are needed**.

| Route | Method | Purpose |
| --- | --- | --- |
| `/.well-known/webfinger` | GET | WebFinger (rewritten into `/webfinger` by the plugin) |
| `/.well-known/host-meta` | GET | host-meta XRD (rewritten into `/host-meta`) |
| `/.well-known/nodeinfo` | GET | NodeInfo discovery link (rewritten into `/nodeinfo`) |
| `/nodeinfo/2.0` | GET | NodeInfo 2.0 document |
| `/authorize_interactions` | GET | Remote subscribe interaction helper |
| `/inbox` | GET, POST | Shared inbox |
| `/users/{alias}` | GET | Actor document (`Accept: application/activity+json`) |
| `/users/{alias}/inbox` | GET, POST | Personal inbox |
| `/users/{alias}/followers`, `/following`, `/liked` | GET | Follower/following/liked collections |
| `/users/{alias}/outbox` | GET | Outbox collection |
| `/users/{alias}/posts[/{id}]` | GET | Post objects (paging); a browser `Accept` redirects to the resource page (a status has no page, so it gets the JSON document) |
| `/users/{alias}/posts/{id}/activity` | GET | The Create activity of a post |
| `/users/{alias}/posts/{id}/replies` / `likes` / `shares` | GET | Interaction collections |

The outbox, per-user inbox, followers/following and `liked` collections are paged `OrderedCollection`s (page size 10); each page is an `OrderedCollectionPage` with `partOf`, `next` and `prev` links. The `liked` collection of an actor lists the ids of the `Like` activities the manager sent to remote posts (see [Manager → Remote](./manager.md#remote)). The outbox includes standalone [statuses](./publishing.md#ad-hoc-statuses) as ordinary `Create` activities next to resource posts.

Query parameters are additionally read back from the request URI, so proxied or rewritten setups that drop the PHP query array (a rewrite without QSA) still page (`?page=`) and resolve (`?resource=`) correctly. The front controller also restores the PHP query array from the request URI before the request is built, because MODX's request hardening (`modX::protect()`) html-encodes the CGI query string — a proxied setup needs no QSA-preserving rewrite for the API to see its parameters correctly.

## JSON shapes

### Actor document

```json
{
  "@context": ["https://www.w3.org/ns/activitystreams",
               {"manuallyApprovesFollowers": "as:manuallyApprovesFollowers"}],
  "id": "https://example.com/activitypub/users/admin",
  "type": "Person",
  "following": "…/users/admin/following",
  "followers": "…/users/admin/followers",
  "inbox": "…/users/admin/inbox",
  "outbox": "…/users/admin/outbox",
  "preferredUsername": "admin",
  "name": "…",
  "manuallyApprovesFollowers": false,
  "published": "…",
  "publicKey": {
    "id": "https://example.com/activitypub/users/admin#main-key",
    "owner": "https://example.com/activitypub/users/admin",
    "publicKeyPem": "-----BEGIN PUBLIC KEY-----…"
  }
}
```

`url` is added when the actor's `profile` field is set; `icon` (an `Image` with its media type) when the `icon` field is set. RSA keys are generated lazily on first use and stored on the actor row.

### Post (Note) object

```json
{
  "id": "https://example.com/activitypub/users/admin/posts/12",
  "type": "Note",
  "url": "https://example.com/blog/my-post",
  "name": "My post",
  "summary": "…",
  "content": "…",
  "published": "…",
  "sensitive": false,
  "to": ["https://www.w3.org/ns/activitystreams#Public"],
  "cc": ["…/users/admin/followers"],
  "contentMap": { "en": "…" },
  "replies":  {"type": "Collection", "totalItems": 2, "first": "…/posts/12/replies"},
  "likes":    {"type": "Collection", "totalItems": 5, "first": "…/posts/12/likes"},
  "shares":   {"type": "Collection", "totalItems": 1, "first": "…/posts/12/shares"},
  "tag": [ {"type": "Mention", "href": "…", "name": "@alice@example.social"} ]
}
```

The `id` is the [canonical post URI](./publishing.md#the-canonical-post-id) — stable across edits, so `Update` and `Delete` activities keep pointing at the object remote servers already know. Deleted, unpublished or missing resources render as a minimal `Tombstone`. The `totalItems` counts come from one grouped query per page.

A standalone [status](./publishing.md#ad-hoc-statuses) is the same `Note`, without `url`, `name` or `summary` (it has no HTML page):

```json
{
  "id": "https://example.com/activitypub/users/admin/posts/13",
  "type": "Note",
  "content": "<p>Hello <a href=\"…\" class=\"hashtag\" rel=\"tag\">#<span>fediverse</span></a></p>",
  "published": "…",
  "sensitive": false,
  "to": ["https://www.w3.org/ns/activitystreams#Public"],
  "cc": ["…/users/admin/followers"],
  "replies":  {"type": "Collection", "totalItems": 0, "first": "…/posts/13/replies"},
  "likes":    {"type": "Collection", "totalItems": 0, "first": "…/posts/13/likes"},
  "shares":   {"type": "Collection", "totalItems": 0, "first": "…/posts/13/shares"},
  "tag": [ {"type": "Hashtag", "name": "#fediverse", "href": "https://example.com?tag=fediverse"} ]
}
```

Its `ap_activity` row carries `status` instead of the resource id; the invariant is *exactly one of resource > 0 or status > 0* (see [Publishing → Ad-hoc statuses](./publishing.md#ad-hoc-statuses)).

The object and the wrapping activity both carry `to`/`cc` from the post's **live** audience — the current `ap_status.audience` or the effective resource audience — not from the stored columns of the row being fetched. An older `Create` row of a post that changed audience therefore renders the new addressing, and a followers-only post never advertises `#Public`.

### NodeInfo usage

`/nodeinfo/2.0` counts what an anonymous fetcher can see. `localPosts` is the number of distinct local posts (resource ids and status ids) whose newest `Create`/`Update` row is public or unlisted — a post with several `Update` rows counts once, a followers-only or deleted post counts zero — not the raw `Create` row count. `users.total` excludes soft-deleted actors (`deletedon` set); on a pre-upgrade install without that column the total keeps its old meaning. The `activeMonth`/`activeHalfyear` windows always exclude soft-deleted actors.

## HTTP signatures

Outgoing requests are signed, incoming requests must be.

**Signing** (every delivered activity and every `Accept`): the signer takes the private key of the delivering actor, adds `Date` and `Digest` (`SHA-256=base64(sha256(body))`) headers, and signs the header list `(request-target) host date digest content-type` with `rsa-sha256`. The `Signature` header carries `keyId`, `algorithm`, `headers` and `signature`; the `keyId` is the actor URI with the `#main-key` fragment (`https://example.com/activitypub/users/admin#main-key`).

**Verification** (every inbox POST): the verifier

1. reads the `keyId` from the `Signature` header — missing → `401`,
2. fetches the key document at the `keyId` (fragment stripped) with `Accept: application/activity+json`, matching the `publicKey` entry by id; unfetchable → `401`; cached for 3600 s,
3. checks the `Date` header (requests older than 24 hours fail) and the `Digest` header against the body hash — mismatch → verification fails → `401`,
4. verifies the signature over the listed headers — failed → `401`,
5. checks that the key's `owner` matches the activity's actor — mismatch → `403` (spoof rejection).

### Key-fetch policy

A signature verification may fetch a remote key document, so both endpoints that verify signatures share one policy:

- **Followers-only GETs are pre-screened.** Before any outbound request, the claimed actor (the `keyId` with its fragment stripped) must be the owning actor, an approved follower, or an actor in the rendered `to`/`cc` (mentions included). A claimant outside that set gets `404` immediately and no key is fetched. This only gates *whether the server spends work verifying*: if a spoofed request names an entitled URI, its signature still has to verify against the fetched key afterwards. The inbox POST path is deliberately **not** pre-screened — any remote actor may legitimately deliver a `Follow` or `Create`.
- **Secure mode cannot pre-screen.** Its reason to require a signature is the setting, not a small audience, so every request that reaches it may fetch. Only the caps below bound that path.
- **The fetch itself is bounded.** `timeout` and `connect_timeout` are 3 s, redirects are off, and a response body over **1 MB** is rejected with a WARN instead of being parsed.
- **Fetches are rate capped.** At most **120** outbound key fetches per minute are allowed across both paths (`MessageVerifier::KEY_FETCH_LIMIT_PER_MINUTE`). When the cap is hit, the GET answers `401` with `Retry-After` (the POST fails verification as a `401` as usual) and no request goes out.
- **Caches sit underneath.** A successful key document stays cached for 3600 s and a failed lookup is remembered for 300 s, so neither a popular key nor a dead one costs a request per delivery.

The cap is global on purpose: junk keyIds can arrive on the inbox POST path just as easily as on a content GET. Its trade-off is that a spike of genuinely new keys within one minute can hit the ceiling; normal load is far below it because successful keys are cached for an hour. The limit is a constant, not a system setting — promoting it is a trivial follow-up if a deployment ever needs a different value. The cap is best effort (the cache increment is not atomic and a broken cache disables it), so it slows an amplifier rather than promising a hard quota.

## Authorized fetch

The content endpoints enforce the post's **effective audience** — the audience of the newest `Create`/`Update` row for that resource and actor. Every row id of a post uses the same gate, so an older public `Create` row cannot leak a post that later turned followers-only.

| Situation | Response |
| --- | --- |
| Post is public or unlisted | `200`, public cache headers (spec §5.6: `#Public` stays anonymous) |
| Post is followers-only, unsigned or unverifiable | `401` + `WWW-Authenticate: Signature realm="ActivityPub",headers="(request-target) host date",algorithm="rsa-sha256"` |
| Post is followers-only, signed by a non-entitled actor | `404` (existence hidden) |
| Post is followers-only, signed by the owner, an approved follower, a mentioned actor or a local manager | `200`, `Cache-Control: private, no-store, must-revalidate` |
| `activitypub.require_signed_requests` is on | every content endpoint needs a valid signature; any verified actor is then entitled to public content |

Exempt from secure mode: WebFinger, host-meta, NodeInfo and the actor document (remotes must fetch the public key unsigned). The `outbox` lists public and unlisted posts to anonymous fetchers; a signed requester in secure mode also sees followers-only posts. The MODX HTML permalink is **not** part of this gate — use resource access groups for the page itself.

## Delivery

When an activity row is saved, delivery expands the activity's audience (`to` + `cc`):

1. the followers collection is expanded into the URIs of the actor's **approved** followers,
2. each follower's remote actor document is fetched (cached 300 s) and its inbox taken — **`sharedInbox` (the endpoints endpoint) wins over the personal inbox**, so a server is POSTed once per batch regardless of how many of its users follow the actor,
3. the inbox list is deduped; recipients and inboxes on `activitypub.blocklist` hosts are skipped,
4. each inbox is POSTed the signed activity with `Content-Type: application/activity+json`.

Constraints:

- the whole publish batch runs under a **5-second time budget**; each POST is clamped to what is left of it,
- every POST reports per inbox: `ok`, the HTTP status and the error string; failures are logged, they never break the document save,
- a batch whose recipients are all blocked produces no delivery at all.

### Delivery queue and retries

Each resolved inbox also gets one `ap_delivery` row holding the JSON document frozen at publish time (the exact bytes that go on the wire). Documents larger than the 16,777,215-byte (mediumtext) limit are not queued: the publish falls back to a direct send and creates no row. The publish drains those rows inside the same 5-second budget; a row the budget does not reach, or a POST that fails, stays `pending` and is retried by a cron worker:

```sh
# every five minutes
*/5 * * * * php /path/to/site/core/components/activitypub/cli/deliver.php
```

- retries back off **1, 5, 15 and 60 minutes**; the fifth failed attempt marks the row `dead` (about 81 minutes of waiting in total),
- the worker claims rows with a guarded `UPDATE ... WHERE status = 'pending'`, so a publish drain and a cron run can overlap without sending a row twice; a crashed worker's `sending` rows are released after a fifteen-minute lease,
- the private key is never stored in the queue: the actor row is read at send time. A row whose actor has been deleted is marked `dead` with the error `actor missing` instead of being retried forever,
- single-inbox interactions (`Accept`/`Undo`/`Reject` for followers and the manager's `Like`/`Announce`) use the same queue, so they are retried too,
- without cron nothing is lost: rows accumulate and drain on the next publish (which drains due backlog after its own rows) or the next worker run. Rows past five attempts are never sent again,
- the payload is frozen: an edit published later is a new activity row and a new payload; the queue never re-renders an old document.

The worker prints one summary line (`claimed`, `sent`, `failed`, `dead`, `skipped`, `released`, `purged`, `pruned`); a failed POST is recorded in the summary, never fatal. It exits non-zero only when MODX/the service cannot start or the worker itself errors. Run it with `--help` for the flags.

### Retention

Every normal worker run ends by pruning resolved queue rows, so `ap_delivery` does not grow forever (`--prune-only` does just that step; `--purge-only` skips it):

- only `sent` and `dead` rows are pruned, and only once they are older than **`activitypub.delivery_retention_days`** (default **30** days; `0` keeps them forever),
- `pending` and `sending` rows are never pruned — a stuck `sending` row is reclaimed by the stale-lease sweep, not deleted,
- at most **`activitypub.delivery_prune_batch`** rows (default **500**) leave per run, so the first prune of a large backlog is a short `DELETE ... LIMIT` rather than one long table lock; the next run continues,
- the summary line and log report the count as `pruned=N` (logged only when N is greater than zero).

`dead` rows are kept until their window passes on purpose: they record why a delivery never succeeded and are what the queue-health banner and manual diagnosis read. To prune immediately once, run `php core/components/activitypub/cli/deliver.php --prune-only`; it skips the drain and the actor purge. It cannot be combined with `--purge-only`.


### Deleting an actor (soft delete, then purge)

Deleting an actor in the manager is a **soft delete**: the `ap_actor` row is stamped with `deletedon`, a signed `Delete{Actor}` goes out to the approved followers through the same queue, and the request returns. The row is deliberately kept:

- its **private key** signs the queued Delete retries, and
- remotes fetch the actor's **public key** to verify the Delete signature.

While `deletedon` is set:

- the actor publishes nothing (the publish plugin resolves no actor and skips the resource),
- new `Follow` activities are ignored (no follower row, no Accept),
- the actor is not auto-created or resolved by the site/author ensure paths,
- the manager actor grid hides it by default (send `showdeleted=1` to the grid connector to list them),
- the actor document endpoint keeps serving the Person document until the row is gone, at which point it returns 404.

The cron worker purges a soft-deleted actor after its drain, when it has **no `pending` or `sending` `ap_delivery` row** left. Sent and dead rows do not block (a dead row can never succeed). The purge removes the actor, its followers and its outbox rows, in one line: `ActivityPub deliver: … purged=N`.

```sh
# only purge eligible actors, do not send anything
php core/components/activitypub/cli/deliver.php --purge-only
```

Clearing `deletedon` (a manual DB update) before the purge restores the actor — the row was never removed. There is no manager action for that; the grid protects `deletedon` from saves. If cron never runs, a soft-deleted actor is never purged; it stays hidden but its row and key remain.

Retention pruning never changes this: only `sent` and `dead` rows are deleted, and only after the retention window. An actor's Delete retries stay `pending`/`sending` and keep blocking the purge exactly as before.

### Detecting a worker that is not running

The manager page shows a standing **"Delivery queue is not draining"** banner when the queue is not draining: at least one `pending` or `sending` row is older than 90 minutes. Every retry is scheduled within that window — the fifth failed attempt turns a row `dead` after about 81 minutes of backoff — so a live row that old proves the worker never ran or cannot claim. A missing crontab entry and a worker that crashes before it can claim look the same here: both leave rows untouched. The banner shows the backlog size and the exact cron line to add, and it is checked once per manager page load (refresh to re-check).

`dead` rows are the normal terminal outcome after five failed attempts and never raise the banner; `sent` rows are done. Before the `ap_delivery` table exists (an install that has not been upgraded) the probe reports the queue as unavailable and the banner stays hidden, so no install sees a false alarm.

The same pipeline carries the manager's outbound interactions: a `Like` of a remote post is POSTed to the remote actor's personal inbox, an `Announce` (boost) additionally fans out to the actor's followers — see [Manager → Remote](./manager.md#remote).

## Follows, Accept and unfollow

- A verified `Follow` activity stores the follower (deduped on actor + follower URI). The stored row is approved automatically unless the actor sets `manuallyApprovesFollowers`; for such actors the manager approves the follower later (see [Manager](./manager.md#followers)).
- A verified `Follow` is answered with a **signed `Accept`** to the remote actor's personal inbox. The Accept id is stable (`{owner}#accepts/followers/{md5 of the follower URI}`), and the manager's manual approval sends the same shape, so a server sees one Accept per follow either way.
- Before the follower row is stored, the follower's URI is **verified against the fetched remote actor document** — the document's `id` must equal the claimed URI (spoof rejection).
- `Undo/Follow` removes the follower row.

## Inbox response matrix

| Situation | Response |
| --- | --- |
| Missing `Signature` header / key unfetchable / verification failed | `401` with `{"success": false, …}` |
| Signing key owner ≠ activity actor (spoof), actor on a blocked host | `403` with `{"success": false, …}` |
| Handled activity with a side effect (`Follow`, `Undo`, `Create`, `Like`, `Announce`, `Delete`) | `202` |
| A redelivered activity (already stored — deduped on `remoteid`, else on actor + type + target) | `202`, not stored twice |
| Unhandled activity type | `200` with the `success` flag |
| Unknown local actor / unusable payload | `200` with `success: false`, logged |

`GET` on an inbox returns a paged `OrderedCollection` of the stored activities (compact JSON — id, type, actor, object — not the raw payload). Only rows whose local target post is public or unlisted are listed — the `ap_inbound.resource` / `ap_inbound.status` column resolved at ingest decides — so a `Like`/`Announce` on a followers-only post (resource or status) is not disclosed by either the personal or the shared inbox (ActivityPub §5.6). A row whose target cannot be resolved to a local post (an interaction with an external object, or an activity addressed at the actor itself) is omitted. In secure mode an anonymous fetch is `401`, a personal inbox is readable by its owner or a manager (`404` for any other verified actor), and the shared inbox by any verified actor.

## Caching

Remote actor documents (TTL 300 s), remote public keys (TTL 3600 s) and WebFinger lookups of mention handles (TTL 3600 s, failures included) are cached in the `activitypub` MODX cache provider.

Public and unlisted responses keep `Cache-Control: public, max-age=3600`. Restricted responses — allowed or denied — are `private, no-store, must-revalidate`, so a proxy never serves a followers-only post (or a denial) from a shared cache. The inbox listing is always `private, no-store, must-revalidate`: its content depends on the target audience and, in secure mode, on the requester identity.

## Hand tests

With the package installed on `example.com` and a published resource:

```sh
# discovery
curl -s 'https://example.com/.well-known/webfinger?resource=acct:admin@example.com'
curl -s 'https://example.com/.well-known/host-meta'
curl -s 'https://example.com/.well-known/nodeinfo'
curl -s 'https://example.com/activitypub/nodeinfo/2.0'

# actor, outbox, followers
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/outbox'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/followers'

# a federated post, its activity and its collections
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/posts/1'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/posts/1/activity'
curl -s 'https://example.com/activitypub/users/admin/posts/1/replies'

# inbox: GET returns stored activities, POST expects a signed activity
curl -s 'https://example.com/activitypub/users/admin/inbox'
```
