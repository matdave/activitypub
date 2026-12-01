# MODX ActivityPub

Turns your MODX 3 site into an [ActivityPub](https://activitypub.rocks/) server: your resources federate as posts, remote servers can follow your users, and replies, likes and shares are collected and counted. Version 0.3.0.

Versioning: while the extra is in testing the major version stays `0` — a new feature bumps the minor version, a fix bumps the patch version ([versioning policy](docs/development.md#versioning)).

Requires PHP >= 8.1 and MODX 3.x. MODX 2.x is not supported yet.

**The full documentation lives in [`docs/`](docs/intro.md) and renders as a Docusaurus site ([`website/`](website/README.md)).**

## What works

| Feature | Status |
| --- | --- |
| Publishing — `Create`/`Update`/`Delete` activities on save, publish, unpublish, delete | works |
| Delivery — signed POSTs to follower inboxes, shared inboxes collapsed, 5 s budget | works |
| Discovery — WebFinger, host-meta, NodeInfo without webserver rewrites | works |
| Actors — site actor auto-created, per-user actors in the manager | works |
| Follows — `Accept` (auto + manual approval), unfollow | works |
| Inbox — replies, likes, shares stored and counted | works |
| Signature enforcement — `401`/`403`, spoof rejection, blocklist | works |
| Manager — Actors / Followers / Inbound / Activities tabs | works (two UI warts) |
| Backfill — snippet + CLI, cursor resume, dry run | works |
| Mentions & hashtags; outbound `Like`/`Announce`; moderation beyond the blocklist; MODX 2.x | partial / not yet |

See [`docs/intro.md`](docs/intro.md) for the full table and [`docs/roadmap.md`](docs/roadmap.md) for what is missing.

## Quick start

1. Install the transport package through Package Management. The site actor is created automatically on the first request — nothing else to bootstrap.
2. Set `activitypub.attribution` (`site`, `author` or `author_with_fallback`) and `activitypub.site_user`. All seven settings are described in [`docs/configuration.md`](docs/configuration.md).
3. Attach the `activitypubExclude` TV to the templates you want the opt-out checkbox on (the installer does not attach it). **Every published page federates** unless it opts out — see [`docs/publishing.md`](docs/publishing.md).
4. Publish a resource.

Verify on `example.com`:

```sh
curl -s 'https://example.com/.well-known/webfinger?resource=acct:admin@example.com'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/outbox'
curl -s 'https://example.com/activitypub/users/admin/inbox'
```

More hand tests: [`docs/federation.md#hand-tests`](docs/federation.md#hand-tests).

## Documentation

| Page | Contents |
| --- | --- |
| [`docs/intro.md`](docs/intro.md) | What the extra is, the status table, spec links |
| [`docs/installation.md`](docs/installation.md) | Install, first run, attaching the TV, upgrading |
| [`docs/configuration.md`](docs/configuration.md) | Every system setting, defaults, failure modes |
| [`docs/publishing.md`](docs/publishing.md) | How a resource becomes a post, and the caveats |
| [`docs/backfill.md`](docs/backfill.md) | The `activitypubBackfill` snippet and the CLI |
| [`docs/federation.md`](docs/federation.md) | Endpoint map, JSON shapes, signatures, delivery, inbox matrix |
| [`docs/consuming.md`](docs/consuming.md) | Inbound handling, collections, mentions, moderation stance |
| [`docs/manager.md`](docs/manager.md) | The four manager tabs and the known UI warts |
| [`docs/development.md`](docs/development.md) | Repo layout, harnesses, GPM build, naming convention, contributing |
| [`docs/roadmap.md`](docs/roadmap.md) | Not-yet list and known technical debt |

## Developer quick reference

Run the self-contained check harnesses (no database, no MODX install, no network):

```sh
php core/components/activitypub/tests/ap_phase4b_test.php
```

Backfill resources published before the extra was installed — the `activitypubBackfill` snippet (cron-friendly, dry run by default):

```html
[[!activitypubBackfill?
    &limit=`500`
    &start_id=`412`
    &dry_run=`0`
]]
```

or the CLI over SSH (writes by default):

```sh
php core/components/activitypub/cli/backfill.php --dry-run
php core/components/activitypub/cli/backfill.php --site-url=https://example.com --limit=0
```

Full flags, cursors and the `--repair-cc` pass: [`docs/backfill.md`](docs/backfill.md).

Element names are camelCase and **never** carry a colon (`activitypubBackfill`, not `activitypub:backfill`) — MODX truncates an element call at the first `:`, so a colon-named element is unreachable. The convention is enforced by `core/components/activitypub/tests/ap_element_naming_test.php`. Details: [`docs/development.md#element-naming-convention`](docs/development.md#element-naming-convention).

## Building the documentation site

`docs/` holds the Markdown content; `website/` holds the Docusaurus v3 scaffolding that renders it under `/docs`:

```sh
cd website
npm install && npm run build   # Node >= 18 required; output in website/build
npm run serve                  # preview the build locally
```

CI builds the site on every push (`.github/workflows/docs.yml`, build-only — deploying is a deliberate extra step, see [`docs/development.md#the-documentation-site`](docs/development.md#the-documentation-site)). `docs/` and `website/` never ship in the transport: the GPM build packages `_build/`, `core/` and `assets/` only.

## References

- <https://www.w3.org/TR/activitypub/> — the ActivityPub specification
- <https://activitypub.rocks/>
- <https://github.com/landrok/activitypub>
- <https://github.com/Automattic/wordpress-activitypub>
- <https://git.drupalcode.org/project/activitypub>
- <https://seb.jambor.dev/posts/understanding-activitypub/>
- <https://verify.funfedi.dev>
- <https://github.com/smolblog/smolblog/tree/main/packages/framework/activitypub/src/Signatures>

## License

Licensed under the terms of [`LICENSE.md`](LICENSE.md).

## Attribution

Signature verification is based on the hard work of the [smolblog](https://github.com/smolblog/smolblog/) project.
