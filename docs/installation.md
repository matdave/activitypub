---
title: Installation
description: Installing the transport package, first run, and upgrading.
sidebar_position: 2
---

# Installation

## Requirements

- PHP >= 8.1
- MODX Revolution 3.x (the extra uses the MODX 3 container and namespaced processors)

MODX 2.x is not supported yet.

## Install the transport package

1. Build or download the transport package (the GPM build packs `_build/`, `core/` and `assets/` — see [Development](./development.md)) and install it through **Package Management**.
2. The install creates the plugin (with its document events), the system settings, the `ap_actor`, `ap_activity`, `ap_follower`, `ap_inbound`, `ap_notification`, `ap_outbound`, `ap_delivery`, `ap_resource`, `ap_status`, `ap_credential` and `ap_crosspost` tables and the manager menu entry. It also generates the `activitypub.secret_key` system setting (see [Configuration](./configuration.md#activitypubsecret_key)) and never declares it with a package default.

## First run

Nothing else has to be bootstrapped: **the site actor is created automatically on the first request** after installation. It is owned by the MODX user in the `activitypub.site_user` setting (default `1`), and it is idempotent — the bootstrap looks the actor up by user id before creating one. Per-user actors are created the same way the first time a user publishes a resource (or immediately when you create them in the manager).

Before the install has run its table resolver, the plugin's activity writes skip quietly (a table pre-flight keeps the error log clean); from the next request on, everything is recorded normally.

The onboarding is now just: **install → set `activitypub.attribution` (and `activitypub.site_user` if the site user is not user 1) → publish**. Per-resource options (audience, hashtags, the opt-out) live on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) of each resource — no template variables to attach.

## Review the settings

The settings live in the `activitypub` namespace. The two you normally touch first are `activitypub.attribution` (who owns a published resource's activity) and `activitypub.site_user` (who owns the site actor). Every setting, its default and the failure modes are listed on the [Configuration page](./configuration.md).

## Verify the install

With the package installed on `example.com`, a few curl calls confirm discovery and the API (the full list is on the [federation page](./federation.md#hand-tests)):

```sh
curl -s 'https://example.com/.well-known/webfinger?resource=acct:admin@example.com'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/outbox'
curl -s 'https://example.com/activitypub/users/admin/inbox'
```

## Upgrading

- **Upgrading to 0.18.0:** the self-service profile editor and account page widget cleanup, with no schema change. The Profile tab under the configuration cog now edits the actor's type, display name, profile URL, avatar and manually-approves-followers flag through `Account\UpdateActor`; username changes stay in the Rename Actor window. The profile save updates the local actor row and sends the actor's `Update{Person}` to approved followers when a document field changed (no-op saves send nothing; delivery failures are retried by `cli/deliver.php`). The page widgets are renamed (`review.js` → `notifications.js`, `linked.js` → `credential.js`) and `profile.js` is added; their xtypes, ids and the `activitypub.account.tab_*` / `count_*` lexicon keys follow the new naming. Clear the manager cache (or let the upgrade's `activitypub.lit` bump do it) so the new widget files are fetched. See [Manager → The Profile tab](./manager.md#the-profile-tab).
- **Upgrading to 0.17.0:** the notification box and its `ap_notification` table. The package upgrade creates the new `ap_notification` table (one row per recorded like, reply, share or follow; recipient actor, type, source actor URI, target post URI, optional inbound id, createdon) through the normal table resolver — no manual SQL. No backfill: historical `ap_inbound` and `ap_follower` rows are not converted, so the notification box starts empty and fills from arrivals after the upgrade. Disabled notification types still record rows and are only hidden in the summary; marking all read deletes every notification of the actor (or only the requested types). Before the upgrade runs, the notification writers/deletes/counts no-op quietly (a table probe), so ingest and the account page keep working without errors. The `notifications` user setting now stores only `types`; existing values with `seen` timestamps are read without breaking and the old map is ignored. See [Manager → The notification box](./manager.md#the-notification-box) and [Manager → Notification toggles](./manager.md#notification-toggles).
- **Upgrading to 0.16.1:** cross-post queue retention. The package upgrade adds three system settings — `activitypub.crosspost_retention_days` (default `365`), `activitypub.crosspost_dead_retention_days` (default `30`) and `activitypub.crosspost_prune_batch` (default `500`) — under the retention area. The code defaults apply immediately, even before the settings are saved. The cron worker `cli/deliver.php` now prunes resolved `ap_crosspost` rows after the delivery prune, and `--prune-only` prunes both queues. No schema change. Note that pruning a `sent` row deletes the stored Mastodon status id, so a later edit of that post goes `dead` with `no_remote` and a later delete writes nothing; the sent window is how long edit/delete propagation remains possible. See [Configuration → Cross-post queue retention](./configuration.md#cross-post-queue-retention) and [Federation → Retention](./federation.md#retention).
- **Upgrading to 0.16.0:** cross-posting to the linked Mastodon account. The package upgrade creates the new `ap_crosspost` table (one row per actor, service, kind and target, unique `(actor, service, kind, target)`) through the normal table resolver; no manual SQL. The cron worker `cli/deliver.php` now drains this queue after the `ap_delivery` batch, so an existing crontab line needs no change (add `--crosspost-limit=20` only if you want a different batch). Nothing changes for the existing tables, the delivery queue or publishing when no account is linked. The app on the Mastodon instance needs the `write:statuses` scope: re-link with a token that has it before enabling cross-posting. Clear the manager cache (or the upgrade's `activitypub.lit` bump) so the updated `widgets/account/credential.js` is fetched. See [Manager → What cross-posting mirrors](./manager.md#what-cross-posting-mirrors) and [Federation → Cross-post queue](./federation.md#cross-post-queue).
- **Upgrading to 0.15.0:** linked accounts (part A — no cross-posting yet). The package upgrade creates the new `ap_credential` table (one row per actor and service, unique `(actor, service)`) through the normal table resolver, and the `secret.gpm.php` script creates the `activitypub.secret_key` system setting if it is missing or empty. The script **never overwrites an existing key**; it is what decrypts the stored tokens, so replacing it would silently invalidate every linked account. Nothing changes for the existing tables, the delivery queue or publishing. Clear the manager cache (or the upgrade's `activitypub.lit` bump) so the new `widgets/account/credential.js` is fetched. See [Manager → The Linked account tab](./manager.md#the-linked-account-tab) and [Configuration → `activitypub.secret_key`](./configuration.md#activitypubsecret_key).
- **Upgrading to 0.14.0:** actor renames. The package upgrade creates the new `ap_actor_alias` table (retired usernames; one indexed `actor` column, a unique `username`) through the normal table resolver — no manual SQL. Nothing else changes schema-wise. Before the upgrade runs, every old-name lookup simply resolves nothing (the `aliasesReady()` probe skips the missing table) and the rename processor refuses with "run the package upgrade first"; current usernames, WebFinger, inbox deliveries and the content endpoints work exactly as before. Clear the manager cache (or the upgrade's `activitypub.lit` bump) so the new `widgets/actor/rename.js` is fetched. See [Manager → Renaming an actor](./manager.md#renaming-an-actor) and [Federation → Renaming an actor](./federation.md#renaming-an-actor).
- **Upgrading to 0.13.0:** a feature release with no schema change — run the normal package upgrade. The self-service **My ActivityPub** page gains a **My Posts** section: a plain-text composer and the owner's own statuses with edit and delete. Nothing changes for the resource posts, the admin tabs or the existing account sections. `Home::loadCustomCssJs()` is untouched; the new `widgets/account/posts.js` is loaded by `Controllers\Account` between `grids.js` and `panel.js`. Clear the manager cache (or the package upgrade's `activitypub.lit` bump does it) so the new JS is fetched.
- **Upgrading to 0.12.1:** a fix release with no schema change — run the normal package upgrade. Audience-only status edits now federate an `Update` and served documents render the live audience; stored `to`/`cc`/`public` columns remain the historical record and the input to delivery at write time. The next save of a status compares the live content and audience, so an unchanged save still writes nothing and an audience-only edit writes exactly one `Update`.
- **Upgrading to 0.12.0:** the package upgrade applies the new `ap_status` table and the nullable, indexed `ap_activity.status` and `ap_inbound.status` columns through the normal table resolver — run the upgrade, no manual SQL. Before the upgrade runs, the status writers no-op quietly (the `ap_status` pre-flight) and every existing resource post keeps working unchanged.
- **Upgrading from an install that used the template variables (pre-0.6.0):** installs upgrading to 0.6.2 are **no longer auto-migrated** — the migration machinery is removed. The per-resource state lives in the `ap_resource` table and on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) since 0.6.0, and TV values are ignored: a resource without an `ap_resource` row reads as the defaults (not excluded, audience `public`, no hashtags). Set the tab by hand on resources that carried non-default TV values.
- **Upgrading from an install that predates the element-naming fix:** older transports registered the backfill snippet as `activitypub:backfill` — a name MODX can never call (a colon splits an element call, see [Development → Element naming convention](./development.md#element-naming-convention)). After the upgrade, delete that stale snippet element from the Elements tree if it is still there; the current transport registers the snippet as `activitypubBackfill`.
- **If you backfilled before the `site_url` fix:** the CLI used to derive the site base URL from the request, which a command-line run does not have (it falls back to `http://localhost`). Rows written by such a run carry a bogus followers `cc`. Repair them without a second pass over the resources:

  ```sh
  php core/components/activitypub/cli/backfill.php --site-url=https://example.com --repair-cc
  ```

  `--repair-cc` rewrites the `cc` of the existing rows to the followers collection of the effective base URL and touches nothing else. Details on the [Backfill page](./backfill.md#site_url-placeholder-rules-and---repair-cc).
- **Upgrading to the delivery queue:** the version bump creates the `ap_delivery` table on install. Until then delivery stays on the synchronous path (nothing is dropped differently than before). After the upgrade, add the cron worker so retries run even when nobody publishes:

  ```cron
  */5 * * * * php /path/to/site/core/components/activitypub/cli/deliver.php
  ```

  Without cron nothing is lost: queued rows drain on the next publish or worker run. See [Federation → Delivery queue and retries](./federation.md#delivery-queue-and-retries).
  The worker also prunes resolved (`sent`/`dead`) rows older than `activitypub.delivery_retention_days` (default `30`; `0` keeps them forever), at most `activitypub.delivery_prune_batch` rows (default `500`) per run. See [Retention](./federation.md#retention). To prune without draining or purging, run `php core/components/activitypub/cli/deliver.php --prune-only`; since 0.16.1 it prunes both the delivery and cross-post queues (it cannot be combined with `--purge-only`).
- **Upgrading to soft-deleted actors:** the version bump adds the nullable `ap_actor.deletedon` column on install. Until the upgrade runs, the code treats every actor as active and the manager delete keeps its old hard-delete behaviour, so nothing breaks in the window between deploying the files and running the package upgrade. After the upgrade, a manager delete is a soft delete; the cron worker purges the row once its Delete has drained. See [Federation → Deleting an actor](./federation.md#deleting-an-actor-soft-delete-then-purge).
