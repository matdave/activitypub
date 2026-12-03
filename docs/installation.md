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
2. The install creates the plugin (with its document events), the system settings, the `ap_actor`, `ap_activity`, `ap_follower`, `ap_inbound`, `ap_outbound` and `ap_resource` tables and the manager menu entry.

## First run

Nothing else has to be bootstrapped: **the site actor is created automatically on the first request** after installation. It is owned by the MODX user in the `activitypub.site_user` setting (default `1`), and it is idempotent — the bootstrap looks the actor up by user id before creating one. Per-user actors are created the same way the first time a user publishes a resource (or immediately when you create them in the manager).

Before the install has run its table resolver, the plugin's activity writes skip quietly (a table pre-flight keeps the error log clean); from the next request on, everything is recorded normally.

The onboarding is now just: **install → set `activitypub.attribution` (and `activitypub.site_user` if the site user is not user 1) → publish**. Per-resource options (audience, hashtags, the opt-out) live on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) of each resource — no template variables to attach.

## Review the settings

Six settings live in the `activitypub` namespace. The two you normally touch first are `activitypub.attribution` (who owns a published resource's activity) and `activitypub.site_user` (who owns the site actor). Every setting, its default and the failure modes are listed on the [Configuration page](./configuration.md).

## Verify the install

With the package installed on `example.com`, a few curl calls confirm discovery and the API (the full list is on the [federation page](./federation.md#hand-tests)):

```sh
curl -s 'https://example.com/.well-known/webfinger?resource=acct:admin@example.com'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/outbox'
curl -s 'https://example.com/activitypub/users/admin/inbox'
```

## Upgrading

- **Upgrading to 0.6.0 from an install that used the template variables:** the first upgrade to 0.6.0 runs the `migrate.gpm.php` pass, which carries the non-default values of `activitypubExclude`, `activitypubAudience` and `activitypubHashtags` into `ap_resource` rows and then removes the three template variables, their template joins and their stored values. The pass keeps the template variables when a row could not be written (the next successful upgrade retries), so stored values are never destroyed unread. Every save and every backfill also carries a still-unmigrated resource's TV values over lazily, so a resource is never lost even if the upgrade pass could not run. After the upgrade the per-resource state lives on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) and in the `ap_resource` table.
- **Upgrading from an install that predates the element-naming fix:** older transports registered the backfill snippet as `activitypub:backfill` — a name MODX can never call (a colon splits an element call, see [Development → Element naming convention](./development.md#element-naming-convention)). After the upgrade, delete that stale snippet element from the Elements tree if it is still there; the current transport registers the snippet as `activitypubBackfill`.
- **If you backfilled before the `site_url` fix:** the CLI used to derive the site base URL from the request, which a command-line run does not have (it falls back to `http://localhost`). Rows written by such a run carry a bogus followers `cc`. Repair them without a second pass over the resources:

  ```sh
  php core/components/activitypub/cli/backfill.php --site-url=https://example.com --repair-cc
  ```

  `--repair-cc` rewrites the `cc` of the existing rows to the followers collection of the effective base URL and touches nothing else. Details on the [Backfill page](./backfill.md#site_url-placeholder-rules-and---repair-cc).
