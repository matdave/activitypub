---
title: Backfill
description: Turn resources published before installation into ActivityPub posts — snippet, CLI, cursors and repairs.
sidebar_position: 5
---

# Backfilling existing posts

The plugin is event driven: it records a post when a resource is saved, published, unpublished or deleted. Resources that were published **before** the extra was installed have no `ap_activity` row, so they never show up in the outbox. The backfill reads those resources and creates the missing rows.

The rows are written by the same code the plugin uses (`Service::createActivityRow()`), so a backfilled post is identical to a published one — same `Create`/`Note` row, same audience, same owner URI.

Two entry points share one engine (`MatDave\ActivityPub\Utils\Backfill`):

## The snippet

`activitypubBackfill` returns a one-line summary, so it can be run from the snippet editor, from a template or from a cron job:

```html
[[!activitypubBackfill?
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
| `include_excluded` | checkbox | `0` | Ignore the per-resource opt-out (the ActivityPub tab). |
| `site_url` | textfield | *(empty)* | The base URL of the site for this run, e.g. `https://example.com`; an in-memory override, never written to the database. |
| `allow_placeholder` | checkbox | `0` | Write the rows even when the base URL is a placeholder (see [below](#site_url-placeholder-rules-and---repair-cc)). |
| `repair_cc` | checkbox | `0` | Rewrite the `cc` of the existing rows, create nothing. |

The dry run is the default: the snippet reports first, and the real run is the same call with `dry_run` off.

The snippet is named `activitypubBackfill`, without a colon: a colon in an element name breaks MODX's element-call parsing, so a snippet called `activitypub:backfill` would never run. See [Development → Element naming convention](./development.md#element-naming-convention).

## The CLI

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
| `--include-excluded` | off | Ignore the per-resource opt-out (the ActivityPub tab). |
| `--actor=0` | `0` | The id of the actor that owns the rows; `0` lets the `activitypub.attribution` setting decide. |
| `--site-url=URL` | *(empty)* | The base URL of the site for this run; drives the actor URIs, the followers collection and the post URLs. An in-memory override, never written to the database. |
| `--allow-placeholder` | off | Write the rows even when the base URL is a placeholder. |
| `--repair-cc` | off | Rewrite the `cc` of the existing rows; no new rows are created. |
| `--help` | | The help text. |

Unlike the snippet, the CLI **writes** by default: without `--dry-run` it creates the rows. It exits `0` on success and `1` on a fatal error (including a refused run).

## Idempotency, resume and delivery

- **The run is idempotent.** A resource that already has an `ap_activity` row is skipped and counted as `skipped_existing`, so a run can be repeated safely and a re-run never duplicates a post.
- **The run is resumable.** The summary ends with the cursor (`next cursor`), the id of the last resource that was read. Pass it as `start_id` (or `--start-id=`) to continue where the run stopped.
- **The delivery is opt-in.** A fresh install has no followers, and a backfill burst of deliveries is rarely wanted, so neither the snippet nor the CLI federates anything unless `deliver`/`--deliver` is set. The delivery budget is per post; an exhausted budget is logged and the run continues.
- **The opt-out is honoured.** A resource excluded on its [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) (the `exclude` flag of its `ap_resource` row) is skipped, exactly like the plugin does. A resource with no row yet has its pre-0.6.0 template variables migrated first — on a dry run the would-be values decide without writing. `include_excluded`/`--include-excluded` ignores the opt-out.
- **The template filter applies.** The `activitypub.templates` setting gates a backfill exactly like it gates the plugin: resources of a filtered-out template are counted as `skipped_template` and get no row (see [Configuration](./configuration.md#activitypubtemplates)). The filter always applies — there is no `include`-style escape for it, `include_excluded`/`--include-excluded` governs the per-resource opt-out only.
- **A failing resource never aborts the run.** It is counted as `failed`, listed in the errors of the summary (capped at 50 entries), and the run continues with the next resource.

The counters of the summary: `scanned` (resources read), `created` (rows written), `skipped_existing`, `skipped_excluded`, `skipped_template` (resources whose template the `activitypub.templates` filter filters out), `skipped_no_actor` (no actor to attribute the post to), `failed` and the cursor `last_id`. The snippet returns something like:

```
Scanned 120 · created 118 · skipped_existing 2 · skipped_excluded 0 · skipped_template 0 · skipped_no_actor 0 · failed 0 · next cursor: 412
```

## `site_url` placeholder rules and `--repair-cc`

MODX derives the `site_url` from the incoming request when the install carries no `site_url` of its own — and a command-line run has no request, so it falls back to the base URL of the install (`http://localhost` on a command-line install). Such a base must never be advertised to a remote server, because every actor URI, followers URL and post URL of the run would point at the wrong host.

Rules:

- **The run refuses to write** while the effective base URL is a placeholder and `--allow-placeholder` is not set. The refusal message names the fix:

  ```sh
  php core/components/activitypub/cli/backfill.php --site-url=https://your-domain.tld
  ```

- A **placeholder** is: no host at all, `localhost`, a bare IP address, or a reserved example domain (`example.com`/`example.org`/`example.net`, `.local`, `.test`, `.invalid`).
- `--site-url=` (or `&site_url=` on the snippet) is an **in-memory override for the run only**; the `site_url` system setting in the database is never touched.
- With `--allow-placeholder`, the rows are written but the followers `cc` is left **empty** and nothing is federated.

### `--repair-cc`

If a run wrote rows under a wrong base URL (typically rows backfilled before the placeholder guard existed, with a `http://localhost` followers `cc`), `--repair-cc` rewrites the `cc` of **all existing rows** to the followers collection of the effective base URL — or empties it when that base is still a placeholder. It creates no rows and touches no other column, so no second pass over the resources is needed:

```sh
php core/components/activitypub/cli/backfill.php --site-url=https://example.com --repair-cc
```

The summary gains `repaired` / `repaired_to_empty` / `repair_failed` counters.
