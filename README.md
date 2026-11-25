# MODX ActivityPub

Turns your MODX 3 site into an [ActivityPub](https://activitypub.rocks/) server: your resources federate as posts, remote servers can follow your users, and replies, likes and shares are collected and counted. Version 0.1.0.

Requires PHP >= 8.1 and MODX 3.x. MODX 2.x is not supported yet.

## What works

### Publishing

Saving, publishing, unpublishing or deleting a resource records an `ap_activity` row and federates it:

- publish (form save or tree) → `Create` with a `Note` object,
- re-save of a published resource → `Update`,
- unpublish or delete → `Delete` with a `Tombstone` object; prior rows stay in the outbox history.

The manager form and the resource tree can both fire for one request; a per-request marker on the `modX` instance keeps one activity per resource and state. Every document event branch is wrapped: a federation failure is logged, it never breaks the save.

- **Attribution**: `activitypub.attribution` picks the owning actor — `site` (the site actor), `author` (the resource creator's actor) or `author_with_fallback`.
- **Opt-out**: the `activitypubExclude` TV excludes a resource from federation (missing TV counts as included).
- **Delivery**: saved activities are signed (HTTP Signatures via phpseclib3) and POSTed to the inboxes of the actor's approved followers, collapsing shared inboxes so each server is POSTed once, under a 5-second whole-batch time budget.

### Discovery

The shipped plugin maps the discovery endpoints into the API (no webserver rewrite rules needed):

- `/.well-known/webfinger`, `/.well-known/host-meta` and `/.well-known/nodeinfo` are served through the plugin's `OnPageNotFound` handler,
- the API itself lives under `activitypub.base_path` (default `/activitypub`).

### Actors

- The site actor is created automatically on the first request (owned by the user in `activitypub.site_user`, default 1).
- Per-user actors can be created and managed in the manager; usernames are slugified with collision suffixes.
- Actor documents carry RSA public keys generated on first use.

### Inbox

- `Follow` stores the follower and answers with a signed `Accept` (automatic for open actors, on manager approval for `manuallyApprovesFollowers` actors); `Undo/Follow` removes it.
- `Like`, `Announce` (boost) and `Create` (replies) are stored per target post; `Undo` removes them; a remote `Delete` retracts the stored rows.
- Requests with a missing or unverifiable signature get `401`, a key/actor mismatch gets `403`; a redelivered activity is answered `202` and not stored twice. The follower's URI is verified against the fetched remote actor document before it is stored (spoof rejection).
- Remote actor documents are cached (TTL 300s) in the `activitypub` MODX cache provider.

### Collections

- Outbox and per-user inbox are paged `OrderedCollection`s.
- Each post exposes `replies`, `likes` and `shares` collections and `totalItems` counts (one grouped query per page).
- Post URIs are resource-stable across edits: `Update` and `Delete` rows reuse the `Create` row's object id.

### Manager

The ActivityPub menu page has four tabs: **Actors** (create/edit/remove), **Followers** (approve/unapprove, remove), **Inbound** (received activities, without payloads) and **Activities** (outbox history, removable).

## Installation

1. Install the transport package through Package Management. This installs the plugin, the `activitypubExclude` TV, the system settings, the tables and the menu.
2. The site actor is created automatically on the first request; nothing else to bootstrap.
3. Attach the `activitypubExclude` TV to the templates you want the opt-out checkbox on (the installer does not attach it).
4. Review the settings below.

## Settings

| Key | Type | Default | Description |
| --- | --- | --- | --- |
| `activitypub.nodeName` | text | *site_name* | Name of your ActivityPub node; falls back to `site_name`. |
| `activitypub.nodeDescription` | text | *homepage description* | Short node description for NodeInfo. |
| `activitypub.attribution` | textfield | `site` | `site`, `author` or `author_with_fallback`. |
| `activitypub.site_user` | number | `1` | ID of the MODX user owning the site actor. |
| `activitypub.base_path` | textfield | `/activitypub` | URI path the API is served under; builds actor URIs and the `.well-known` redirects. Normalized to a leading slash without a trailing slash; empty falls back to `/activitypub`. The API front controller boots before MODX and mirrors this value via the `ACTIVITYPUB_BASE_PATH` environment variable (or `base_path_manage` in `config/local.php`) — keep them in sync. |
| `activitypub.blocklist` | textarea | *(empty)* | Remote domains to block from federation, one per line or comma separated. |

## Backfilling existing posts

The plugin is event driven: it records a post when a resource is saved, published, unpublished or deleted. Resources that were published **before** the extra was installed have no `ap_activity` row, so they never show up in the outbox. The backfill reads those resources and creates the missing rows.

The rows are written by the same code the plugin uses, so a backfilled post is identical to a published one (same `Create`/`Note` row, same audience, same owner URI).

Two entry points share one engine (`MatDave\ActivityPub\Utils\Backfill`):

### The snippet

`activitypub:backfill` returns a one-line summary, so it can be run from the snippet editor, from a template or from a cron job:

```html
[[!activitypub:backfill?
    &limit=`500`
    &start_id=`412`
    &dry_run=`0`
]]
```

A cron job (manager → Dashboard → Cron) can run the same snippet; the summary it returns is written to the cron log.

| Property | Type | Default | Description |
| --- | --- | --- | --- |
| `start_id` | textfield | `0` | The cursor: only resources with a greater id are read. |
| `limit` | textfield | `100` | The number of resources to read, `0` for all of them. |
| `context` | textfield | *(empty)* | The context key to read, empty for every context. |
| `deliver` | checkbox | `0` | Federate the created posts. |
| `dry_run` | checkbox | `1` | Report what would be created, write nothing. |
| `include_excluded` | checkbox | `0` | Ignore the `activitypubExclude` TV. |

The snippet returns something like:

```
Scanned 120 · created 118 · skipped_existing 2 · skipped_excluded 0 · skipped_no_actor 0 · failed 0 · next cursor: 412
```

The dry run is the default: the snippet reports first, and the real run is the same call with `dry_run` off.

### The CLI

For a large site, the CLI script over SSH is faster and prints the same summary:

```sh
php core/components/activitypub/cli/backfill.php --limit=500 --start-id=412
php core/components/activitypub/cli/backfill.php --dry-run
php core/components/activitypub/cli/backfill.php --context=web --deliver
```

| Flag | Default | Description |
| --- | --- | --- |
| `--start-id=0` | `0` | The cursor: only resources with a greater id are read. |
| `--limit=100` | `100` | The number of resources to read, `0` for all of them. |
| `--context=` | *(empty)* | The context key to read, empty for every context. |
| `--deliver` | off | Federate the created posts. |
| `--dry-run` | off | Report what would be created, write nothing. |
| `--include-excluded` | off | Ignore the `activitypubExclude` TV. |
| `--actor=0` | `0` | The id of the actor that owns the rows; `0` lets the `activitypub.attribution` setting decide. |
| `--help` | | The help text. |

Unlike the snippet, the CLI **writes** by default: without `--dry-run` it creates the rows. It exits `0` on success and `1` on a fatal error.

### Idempotency, resume and delivery

- **The run is idempotent.** A resource that already has an `ap_activity` row is skipped and counted as `skipped_existing`, so a run can be repeated safely and a re-run never duplicates a post.
- **The run is resumable.** The summary ends with the cursor (`next cursor`), the id of the last resource that was read. Pass it as `start_id` (or `--start-id=`) to continue where the run stopped.
- **The delivery is opt-in.** A fresh install has no followers, and a backfill burst of deliveries is rarely wanted, so neither the snippet nor the CLI federates anything unless `deliver`/`--deliver` is set. The delivery budget is per post, an exhausted budget is logged and the run continues.
- **The opt-out is honoured.** A resource with a truthy `activitypubExclude` TV is skipped, exactly like the plugin does.
- **A failing resource never aborts the run.** It is counted as `failed`, listed in the errors of the summary, and the run continues with the next resource.

The counters of the summary: `scanned` (resources read), `created` (rows written), `skipped_existing`, `skipped_excluded`, `skipped_no_actor` (no actor to attribute the post to), `failed` and the cursor `last_id`.

## Route map

All routes are relative to the `activitypub.base_path` mount point:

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
| `/users/{alias}/followers`, `/following` | GET | Follower/following collections |
| `/users/{alias}/outbox` | GET | Outbox collection |
| `/users/{alias}/posts[/{id}]` | GET | Post objects (paging) |
| `/users/{alias}/posts/{id}/activity` | GET | The Create activity of a post |
| `/users/{alias}/posts/{id}/replies` / `likes` / `shares` | GET | Interaction collections |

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

## Not yet implemented

- Outbound `Like`/`Announce` from your site to remote posts.
- Mentions (`@user@domain`) and hashtags in federated content — landing in the parallel Phase 6b, including enforcement of the `activitypub.blocklist` setting (403 rejections and delivery skips); the setting itself is already registered.
- Moderation beyond the blocklist.
- MODX 2.x support.

## References

- https://github.com/landrok/activitypub
- https://www.w3.org/TR/activitypub/
- https://github.com/Automattic/wordpress-activitypub
- https://git.drupalcode.org/project/activitypub
- https://seb.jambor.dev/posts/understanding-activitypub/
- https://verify.funfedi.dev
- https://github.com/smolblog/smolblog/tree/main/packages/framework/activitypub/src/Signatures

## Attribution

Signature verification is based on the hard work of the [smolblog](https://github.com/smolblog/smolblog/) project.
