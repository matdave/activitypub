---
title: Configuration
description: Every activitypub.* system setting, its default, and what breaks when it is wrong — plus where the per-resource state lives.
sidebar_position: 3
---

# Configuration

All settings use the `activitypub` prefix (System Settings → filter by `activitypub`).

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `activitypub.attribution` | textfield | `site` | Which actor owns a published resource's activity: `site`, `author` or `author_with_fallback`. See the [modes](#activitypubattribution). |
| `activitypub.site_user` | number | `1` | The ID of the MODX user that owns the site actor. |
| `activitypub.nodeName` | text | *(empty)* | The name of your ActivityPub node; falls back to `site_name` when empty. |
| `activitypub.nodeDescription` | text | *(empty)* | A short node description for NodeInfo; falls back to the homepage (`site_start`) description field when empty. |
| `activitypub.base_path` | textfield | `/activitypub` | The URI path the ActivityPub endpoints are reached at. See [the base path](#activitypubbase_path). |
| `activitypub.blocklist` | textarea | *(empty)* | Remote domains to block from federation. See [the blocklist](#activitypubblocklist). |
| `activitypub.templates` | textfield | *(empty)* | Which resource templates publish. See [the template filter](#activitypubtemplates). |
| `activitypub.hashtag_page` | number | `0` | The resource hashtag links point to as `?tag=<tag>`; `0` is the site root. Not created automatically. See [the hashtag landing page](./snippets.md#the-hashtag-landing-page). |
| `activitypub.require_signed_requests` | checkbox | `0` | Require a valid HTTP signature on every content endpoint. See [signed requests](#activitypubrequire_signed_requests). |
| `activitypub.delivery_retention_days` | number | `30` | Days to keep resolved (`sent`/`dead`) delivery rows; `0` keeps them forever. See [queue retention](#delivery-queue-retention). |
| `activitypub.delivery_prune_batch` | number | `500` | Maximum resolved rows the job deletes per run. See [queue retention](#delivery-queue-retention). |
| `activitypub.crosspost_retention_days` | number | `365` | Days to keep `sent` cross-post rows, and therefore how long edit/delete propagation to Mastodon survives; `0` keeps them forever. See [cross-post retention](#cross-post-queue-retention). |
| `activitypub.crosspost_dead_retention_days` | number | `30` | Days to keep `dead` cross-post rows; `0` keeps them forever. See [cross-post retention](#cross-post-queue-retention). |
| `activitypub.crosspost_prune_batch` | number | `500` | Maximum `sent` rows and, separately, `dead` rows the job deletes per run. See [cross-post retention](#cross-post-queue-retention). |
| `activitypub.secret_key` | textfield | *(generated)* | The key that encrypts linked-account tokens at rest. Made by the install or upgrade process, never by a package default. See [`activitypub.secret_key`](#activitypubsecret_key). |

## `activitypub.attribution`

Decides which actor the activities of a published resource are attributed to:

| Mode | Actor used |
| --- | --- |
| `site` *(default)* | The site actor — the actor owned by the user in `activitypub.site_user`. It is created on demand if it does not exist yet. |
| `author` | The actor of the resource **creator** (ownership follows `createdby`, not the last editor). The actor is created on demand. When the creator has no usable user record, the activity is skipped (logged as "no actor to attribute resource …"). |
| `author_with_fallback` | The author's actor when available, otherwise the site actor. |

An invalid value falls back to `site` and logs a warning.

**What breaks if it is wrong:** in `author` mode, resources whose creator cannot get an actor never federate. In `site` mode, if the `site_user` does not exist, the site actor cannot be created, so publishing logs a warning instead of a post.

## `activitypub.site_user`

The ID of the MODX user that owns the site actor (the actor every `site`-attributed activity carries). The user must exist. If it does not, the site actor cannot be created, and the extra logs a warning instead of posting.

**What breaks if it is wrong:** a `site_user` pointing at a deleted user means no site actor, and in `site` or fallback mode no activities are recorded at all.

## `activitypub.nodeName` and `activitypub.nodeDescription`

The display name and description of your node in the [NodeInfo](./federation.md#route-map) 2.0 document (`metadata.nodeName` / `metadata.nodeDescription`). `nodeName` falls back to the `site_name` setting; `nodeDescription` falls back to the `description` field of the homepage resource (`site_start`).

**What breaks if they are wrong:** nothing breaks — the NodeInfo document just advertises the fallback values.

## `activitypub.base_path`

The URI path the ActivityPub endpoints are reached at, e.g. `/activitypub`. A leading slash is required, a trailing slash is stripped, and an empty value falls back to `/activitypub`.

Every link the site hands out — actor pages, post links, followers lists — moves together with this setting. Links that remote servers saved before the change keep pointing at the old address, so change it before you start federating, or expect old links to break.

A retired username (see [Renaming an actor](./manager.md#renaming-an-actor)) keeps working: its old URI answers a `301` redirect to the canonical one.

**What breaks if it is wrong:** actor URIs that no page answers, followers lists that remote servers cannot find, and deliveries signed with a key that does not match the actor document the site serves.

## `activitypub.blocklist`

Remote domains this site neither receives activities from nor delivers to.

**Format:** entries separated by newlines, commas or semicolons. An entry can be a bare host (`spam.example`), an `@user@host` handle, or a full address (`https://spam.example/anything`) — only the host is used. Matching is host-based and case-insensitive: an entry matches its host **exactly and every subdomain of it** (`evil.com` blocks `sub.evil.com`, never `notevil.com`). A URI without a host is never blocked.

**Enforcement:**

- the inbox answers `403` to an activity from a blocked host, before any HTTP signature work,
- delivery skips recipients and inboxes on blocked hosts (a batch that is blocked entirely produces no delivery at all).

**What breaks if it is wrong:** a typo in an entry means the host is not blocked; an entry that does not name a host is silently ignored.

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
- The filter is **publication-only**: it decides whether a live resource gets its `Create`/`Update` row. Unpublishing or deleting a resource that was already published still records and delivers its `Delete`/`Tombstone`, so remote servers retract the stale post.
- The warnings (ignored positives, invalid entries) are logged once per request, not once per resource.

The same gate runs in the publication rules on [Publishing](./publishing.md#the-activitypubtemplates-filter) and in the [backfill](./backfill.md), so a backfilled post follows the filter exactly like a published one.

**What breaks if it is wrong:** a template id that does not exist simply never matches (harmless); an allowlist that misses your post templates means those posts silently do not federate — check the resource's template in the manager when a post is missing from the outbox.

## `activitypub.require_signed_requests`

When enabled, every ActivityPub **content** endpoint requires a valid HTTP signature:

- the post object, the post activity and the `replies`/`likes`/`shares` collections (resource posts and standalone statuses alike),
- the `outbox`, `followers` and `liked` collections.

Unsigned or unverifiable requests get `401` with a `WWW-Authenticate: Signature` challenge; signed requests get `200` with `Cache-Control: private, no-store`. **WebFinger, host-meta, NodeInfo and the actor document remain anonymous** — remote servers fetch the actor's public key without a signature, so gating the actor document would break every key fetch.

The default is off. Followers-only posts are already protected without this setting; the setting additionally hides **all** public content from unsigned fetchers.

**What breaks if it is enabled:** servers that do not sign `GET` requests can no longer fetch your posts, outboxes or collections. Enable it only when your peers are known to support authorized fetch. The 401 challenge cannot be answered by a browser, so browser requests for `/posts/{id}` keep redirecting to the unprotected HTML permalink.

## `activitypub.secret_key`

The key that encrypts the tokens of [linked accounts](./manager.md#the-linked-account-tab) at rest. It is **not** a normal setting with a package default: the install or upgrade process fills it in with a long random value only when the setting is missing or empty. An upgrade never overwrites an existing key.

**Never copy the key between sites.** A token encrypted on one site cannot be decrypted with another site's key, and copying the key means one leak compromises both.

**Losing the key requires re-entering every token.** There is no recovery path: delete the credential row (Unlink) and Link again with a fresh token. The page reports the missing key instead of storing a token in the clear.

**What it does not protect against:** the key lives in the same database as the tokens. It protects a partial leak — a database dump that omits system settings, a stray export of the credentials, a backup of one table — but **not a full database dump**, where both the tokens and the key are present. An instance administrator who can read the database can also read the tokens; token theft by an instance admin is out of scope. Store the database and its backups accordingly.

**What breaks if it is wrong:** a blank or malformed key makes every link attempt fail with the "encryption key is missing" message (nothing is stored in the clear), and every existing credential becomes undecryptable until the original key is restored.

## `activitypub.mastodon_character_limit`

The character limit used when composing a cross-posted Mastodon status. The default is `500`, which is Mastodon's own default. Instances set their own limit, so a larger instance accepts more and a smaller one may refuse the status with `422`; set this to the instance's limit when it is not the default. A value of `0` or less falls back to `500`.

When a status is too long, it is shortened with an ellipsis and the URL is appended after it, so the link is never lost. A URL longer than the limit is kept whole, so that one status can go over the limit. See [Manager → What cross-posting mirrors](./manager.md#what-cross-posting-mirrors).

## Delivery queue retention

A background job prunes resolved delivery rows after it drains and purges. Two settings control that:

| Setting | Default | Meaning |
| --- | --- | --- |
| `activitypub.delivery_retention_days` | `30` | Only `sent` and `dead` rows older than this many days are deleted. `0` (or a negative value) disables pruning; rows are kept forever. |
| `activitypub.delivery_prune_batch` | `500` | The maximum rows deleted per job run. The next run continues with the rest. A value of `0` or less falls back to `500`. |

`pending` and `sending` rows are never pruned: they are live deliveries. `dead` rows are kept for diagnosis until the window passes.

**What breaks if it is wrong:** nothing federates differently — pruning only saves space. A retention of `0` means the table grows until rows are deleted by hand; a batch of `0` silently falls back to `500`, and a very large batch can make the first prune of a backlog take a long time.

## Cross-post queue retention

The same job prunes the cross-post queue after the delivery prune. A `sent` row and a `dead` row have their own windows:

| Setting | Default | Meaning |
| --- | --- | --- |
| `activitypub.crosspost_retention_days` | `365` | Only `sent` rows older than this many days are deleted. `0` (or a negative value) keeps them forever. |
| `activitypub.crosspost_dead_retention_days` | `30` | Only `dead` rows older than this many days are deleted. `0` (or a negative value) keeps them forever. |
| `activitypub.crosspost_prune_batch` | `500` | The maximum `sent` rows and, separately, the maximum `dead` rows deleted per job run. The next run continues with the rest. A value of `0` or less falls back to `500`. |

`pending` and `failed` rows are never pruned: they are live work, and a `failed` row is a retry waiting for its next attempt. Only `sent` and `dead` rows are deletable.

**Deleting a `sent` row ends edit/delete propagation.** A `sent` cross-post row stores the id of the Mastodon status it mirrored. While the row exists, a local edit updates that status and a local delete removes it. Once the row is pruned, that id is gone:

- a later local **edit** finds no row and records a new `dead` row with the reason `no_remote` — no duplicate status is posted,
- a later local **delete** finds no row and writes nothing; the mirrored status stays on the instance.

The sent window therefore controls **how long a post can still be edited or deleted on Mastodon**, not just disk space. The default of 365 days keeps that path open for a year; set it long enough for the site's editing habits. A `dead` row only records why a post was not mirrored, so its window is shorter and has no effect on federation.

**What breaks if it is wrong:** a short `crosspost_retention_days` silently ends edit/delete propagation for older posts (their later edits go `dead`/`no_remote`), and a short dead window deletes the record of failures sooner. Neither changes ActivityPub federation. A batch of `0` falls back to `500`, and a very large batch can make the first prune of a backlog take a long time.

## Per-resource state (since 0.6.0)

There are **no template variables** anymore. Since 0.6.0 the per-resource state — the audience, the hashtags and the exclude checkbox — is edited on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) of each resource in the manager. A resource without a row uses the defaults: not excluded, audience `public`, no hashtags. Standalone [statuses](./publishing.md#ad-hoc-statuses) are not resources: their audience is stored on the status, and they have no hashtag store — hashtags come from the plain text itself.

Installs upgrading from a pre-0.6.0 state are **not** auto-migrated (see [Installation → Upgrading](./installation.md#upgrading)): old template variable values are ignored, and a resource without a row reads as the defaults.

**A missing row is the default state:** nothing fails. A resource without a row reads as not excluded, audience `public`, no hashtags. Stale template variables from a pre-0.6.0 install can be deleted by hand.
