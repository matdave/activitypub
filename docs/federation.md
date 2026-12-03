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
| `/users/{alias}/posts[/{id}]` | GET | Post objects (paging); a browser `Accept` redirects to the resource |
| `/users/{alias}/posts/{id}/activity` | GET | The Create activity of a post |
| `/users/{alias}/posts/{id}/replies` / `likes` / `shares` | GET | Interaction collections |

The outbox, per-user inbox, followers/following and `liked` collections are paged `OrderedCollection`s (page size 10); each page is an `OrderedCollectionPage` with `partOf`, `next` and `prev` links. The `liked` collection of an actor lists the ids of the `Like` activities the manager sent to remote posts (see [Manager → Remote](./manager.md#remote)).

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
  "contentMap": { "en": "…" },
  "replies":  {"type": "Collection", "totalItems": 2, "first": "…/posts/12/replies"},
  "likes":    {"type": "Collection", "totalItems": 5, "first": "…/posts/12/likes"},
  "shares":   {"type": "Collection", "totalItems": 1, "first": "…/posts/12/shares"},
  "tag": [ {"type": "Mention", "href": "…", "name": "@alice@example.social"} ]
}
```

The `id` is the [canonical post URI](./publishing.md#the-canonical-post-id) — stable across edits, so `Update` and `Delete` activities keep pointing at the object remote servers already know. Deleted, unpublished or missing resources render as a minimal `Tombstone`. The `totalItems` counts come from one grouped query per page.

## HTTP signatures

Outgoing requests are signed, incoming requests must be.

**Signing** (every delivered activity and every `Accept`): the signer takes the private key of the delivering actor, adds `Date` and `Digest` (`SHA-256=base64(sha256(body))`) headers, and signs the header list `(request-target) host date digest content-type` with `rsa-sha256`. The `Signature` header carries `keyId`, `algorithm`, `headers` and `signature`; the `keyId` is the actor URI with the `#main-key` fragment (`https://example.com/activitypub/users/admin#main-key`).

**Verification** (every inbox POST): the verifier

1. reads the `keyId` from the `Signature` header — missing → `401`,
2. fetches the key document at the `keyId` (fragment stripped) with `Accept: application/activity+json`, matching the `publicKey` entry by id; unfetchable → `401`; cached for 3600 s,
3. checks the `Date` header (requests older than 24 hours fail) and the `Digest` header against the body hash — mismatch → verification fails → `401`,
4. verifies the signature over the listed headers — failed → `401`,
5. checks that the key's `owner` matches the activity's actor — mismatch → `403` (spoof rejection).

## Delivery

When an activity row is saved, delivery expands the activity's audience (`to` + `cc`):

1. the followers collection is expanded into the URIs of the actor's **approved** followers,
2. each follower's remote actor document is fetched (cached 300 s) and its inbox taken — **`sharedInbox` (the endpoints endpoint) wins over the personal inbox**, so a server is POSTed once per batch regardless of how many of its users follow the actor,
3. the inbox list is deduped; recipients and inboxes on `activitypub.blocklist` hosts are skipped,
4. each inbox is POSTed the signed activity with `Content-Type: application/activity+json`.

Constraints:

- the whole batch runs under a **5-second time budget**; inboxes not reached before the budget are skipped and logged, there is **no retry** and no queue,
- every POST reports per inbox: `ok`, the HTTP status and the error string; failures are logged, they never break the document save,
- a batch whose recipients are all blocked produces no delivery at all.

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

`GET` on an inbox returns a paged `OrderedCollection` of the stored activities (compact JSON — id, type, actor, object — not the raw payload).

## Caching

Remote actor documents (TTL 300 s), remote public keys (TTL 3600 s) and WebFinger lookups of mention handles (TTL 3600 s, failures included) are cached in the `activitypub` MODX cache provider.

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
