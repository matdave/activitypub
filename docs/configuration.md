---
title: Configuration
description: Every activitypub.* system setting, its default, and what breaks when it is wrong — plus where the per-resource state lives.
sidebar_position: 3
---

# Configuration

All settings live in the `activitypub` namespace (System Settings → filter by namespace `activitypub`).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `activitypub.attribution` | textfield | `site` | Which actor owns a published resource's activity: `site`, `author` or `author_with_fallback`. See the [modes](#activitypubattribution). |
| `activitypub.site_user` | number | `1` | The ID of the MODX user that owns the site actor. |
| `activitypub.nodeName` | text | *(empty)* | The name of your ActivityPub node; falls back to `site_name` when empty. |
| `activitypub.nodeDescription` | text | *(empty)* | A short node description for NodeInfo; falls back to the homepage (`site_start`) description field when empty. |
| `activitypub.base_path` | textfield | `/activitypub` | The URI path the API is served under. See [the base path](#activitypubbase_path). |
| `activitypub.blocklist` | textarea | *(empty)* | Remote domains to block from federation. See [the blocklist](#activitypubblocklist). |
| `activitypub.templates` | textfield | *(empty)* | Which resource templates publish. See [the template filter](#activitypubtemplates). |
| `activitypub.require_signed_requests` | checkbox | `0` | Require a valid HTTP signature on every content endpoint. See [signed requests](#activitypubrequire_signed_requests). |
| `activitypub.delivery_retention_days` | number | `30` | Days to keep resolved (`sent`/`dead`) `ap_delivery` rows; `0` keeps them forever. See [queue retention](#delivery-queue-retention). |
| `activitypub.delivery_prune_batch` | number | `500` | Maximum resolved rows the worker deletes per run. See [queue retention](#delivery-queue-retention). |

## `activitypub.attribution`

Decides which actor the activities of a published resource are attributed to:

| Mode | Actor used |
| --- | --- |
| `site` *(default)* | The site actor — the actor owned by the user in `activitypub.site_user`. It is created on demand if it does not exist yet. |
| `author` | The actor of the resource **creator** (ownership follows `createdby`, not the last editor). The actor is created on demand. When the creator has no usable user record, the activity is skipped (logged as "no actor to attribute resource …"). |
| `author_with_fallback` | The author's actor when available, otherwise the site actor. |

An invalid value falls back to `site` and logs a warning.

**What breaks if it is wrong:** in `author` mode, resources created by users that cannot get an actor never federate; in `site` mode with a `site_user` that does not exist, the site actor cannot be ensured and publishing logs a warning instead of a post.

## `activitypub.site_user`

The ID of the MODX user that owns the site actor (the actor every `site`-attributed activity carries). The user must exist: if it does not, the site actor cannot be ensured, and the plugin logs a warning instead of creating an actor.

**What breaks if it is wrong:** a `site_user` pointing at a deleted user means no site actor, and in `site` or fallback mode no activities are recorded at all.

## `activitypub.nodeName` and `activitypub.nodeDescription`

The display name and description of your node in the [NodeInfo](./federation.md#route-map) 2.0 document (`metadata.nodeName` / `metadata.nodeDescription`). `nodeName` falls back to the `site_name` context setting; `nodeDescription` falls back to the `description` field of the homepage resource (`site_start`).

**What breaks if they are wrong:** nothing breaks — the NodeInfo document just advertises the fallback values.

## `activitypub.base_path`

The URI path the API is served under, e.g. `/activitypub`. Normalization: the value is trimmed to a leading slash without a trailing slash; an empty value falls back to `/activitypub`.

The actor URIs are built and parsed by one formula: `Service::ownerUriFor()` builds `site_url + activitypub.base_path + /users/{username}` and `Service::usernameFromOwnerUri()` parses such a URI back to its username, strictly (scheme, host, port, site path and base path must match). Everything that names a local actor — the delivery `keyId`s, the inbox `Accept` documents, the target resolution, the plugin, the backfill — goes through those two methods, so a change of `activitypub.base_path` moves all of them together.

**Keep the front controller in sync.** The Slim front controller boots before MODX, so it cannot read this system setting; it mirrors the value through the `ACTIVITYPUB_BASE_PATH` environment variable (or `base_path_manage` in `core/components/activitypub/config/local.php`). The mirror covers the route table boot only — every actor URI, `keyId` and inbox owner derivation after the MODX initialize reads the setting through the shared formula. If the two disagree, the URIs the plugin and the service generate point at a different mount point than the one the API actually serves — actor documents, post URLs and signature `keyId`s all go wrong.

**What breaks if it is wrong:** actor URIs that no route answers, followers collections that remote servers cannot resolve, deliveries signed with a `keyId` that does not match the served actor document.

## `activitypub.blocklist`

Remote domains this site neither receives activities from nor delivers to.

**Format:** entries separated by newlines, commas or semicolons. An entry can be written bare (`spam.example`), as an `@user@host` handle, or with a scheme and a path (`https://spam.example/anything`) — anything that does not reduce to a hostname is dropped. Matching is host-based and case-insensitive: an entry matches its host **exactly and every subdomain of it** (`evil.com` blocks `sub.evil.com`, never `notevil.com`). A URI without a host is never blocked.

**Enforcement:**

- the inbox answers `403` before any HTTP signature work to an activity whose actor lives on a blocked host,
- delivery skips recipients and inboxes on blocked hosts (a batch that is blocked entirely produces no delivery at all).

**What breaks if it is wrong:** a typo in an entry means the host is not blocked; an entry that reduces to an empty hostname is silently ignored.

## `activitypub.templates`

Which resource templates publish to ActivityPub, by template id. Entries are separated by commas and/or whitespace, and an entry is a plain integer with an optional leading minus (`3`, `-0`, `-2`):

| Setting | Templates that publish |
| --- | --- |
| *(empty, the default)* | **Every** template — the filter is off. |
| `1, 3, 4` | Only templates `1`, `3` and `4` (an allowlist). |
| `-0, -2, -5` | Every template **except** `0`, `2` and `5` (an exclusion list). |
| `1, -2, 3` | An exclusion list: everything except `2`. The positive entries are ignored, with a one-time warning. |
| `1, x, 3` | Templates `1` and `3` — `x` is not a template id, so it is ignored, with a one-time warning. |
| `x, y` | Every template — a list with no usable entry filters nothing (a typo never blackholes the whole feed), with a one-time warning. |

Rules:

- **Any negative entry makes the whole list an exclusion list.** `-0, -2, -5` means "all templates except 0, 2 and 5"; positive entries mixed into such a list are ignored and warned about once. A list of positives only (`1, 3, 4`) is an allowlist.
- **Template `0` is a resource without a template.** `-0` excludes those resources; `0` in an allowlist publishes them.
- The filter is **publication-only**: it decides whether a live resource gets its `Create`/`Update` row. A retraction is never gated — unpublishing or deleting a resource that was already published still records and delivers its `Delete`/`Tombstone`, so remote servers retract the stale post.
- The warnings (ignored positives, invalid entries) are logged once per request, not once per resource.

The same gate runs in the [publish plugin](./publishing.md#the-activitypubtemplates-filter) and in the [backfill](./backfill.md), so a backfilled post follows the filter exactly like a published one.

**What breaks if it is wrong:** a template id that does not exist simply never matches (harmless); an allowlist that misses your post templates means those posts silently do not federate — check the resource's template in the manager when a post is missing from the outbox.

## `activitypub.require_signed_requests`

When enabled, every ActivityPub **content** endpoint requires a valid HTTP signature:

- the post object, the post activity and the `replies`/`likes`/`shares` collections (resource posts and standalone statuses alike),
- the `outbox`, `followers` and `liked` collections.

Unsigned or unverifiable requests get `401` with a `WWW-Authenticate: Signature` challenge; signed requests get `200` with `Cache-Control: private, no-store`. **WebFinger, host-meta, NodeInfo and the actor document remain anonymous** — remote servers fetch the actor's public key without a signature, so gating the actor document would break every key fetch.

The default is off. Followers-only posts are already protected without this setting; the setting additionally hides **all** public content from unsigned fetchers.

**What breaks if it is enabled:** servers that do not sign `GET` requests can no longer fetch your posts, outboxes or collections. Enable it only when your peers are known to support authorized fetch. The 401 challenge cannot be answered by a browser, so browser requests for `/posts/{id}` keep redirecting to the unprotected HTML permalink.

## Delivery queue retention

The cron worker prunes resolved delivery rows after it drains and purges. Two settings bound that:

| Setting | Default | Meaning |
| --- | --- | --- |
| `activitypub.delivery_retention_days` | `30` | Only `sent` and `dead` rows whose `createdon` is older than this many days are deleted. `0` (or a negative value) disables pruning; rows are kept forever. |
| `activitypub.delivery_prune_batch` | `500` | The maximum rows deleted per worker run. The next run continues with the rest. A non-positive value falls back to `500`. |

`pending` and `sending` rows are never pruned: they are live deliveries, and a stuck `sending` row is reclaimed by the fifteen-minute lease sweep. `dead` rows are retained for diagnosis until the window passes.

**What breaks if it is wrong:** nothing federates differently — pruning is pure data hygiene. A retention of `0` means the table grows until rows are deleted by hand; a batch of `0` silently falls back to `500`, and a very large batch can make the first prune of a backlog a long `DELETE`.

## Per-resource state (since 0.6.0)

The extra ships **no template variables** anymore. Since 0.6.0 the per-resource state — the audience, the hashtags and the exclude checkbox — lives in the `ap_resource` table and is edited on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) of each resource in the manager. A resource without a row uses the defaults: not excluded, audience `public`, no hashtags. Standalone [statuses](./publishing.md#ad-hoc-statuses) are not resources: their audience lives on the `ap_status` row (the composer writes it), and they have no hashtag store — hashtags come from the plain text itself.

Installs upgrading from a pre-0.6.0 state are **not** auto-migrated (see [Installation → Upgrading](./installation.md#upgrading)): TV values are ignored, and a resource without an `ap_resource` row reads as the defaults.

**A missing row is the default state:** nothing fatals — a resource without a row reads as not excluded, audience `public`, no hashtags. Stale TVs from a pre-0.6.0 install can be deleted by hand.
