---
title: Installation
description: Installing the transport package, attaching the opt-out TV, first run, and upgrading.
sidebar_position: 2
---

# Installation

## Requirements

- PHP >= 8.1
- MODX Revolution 3.x (the extra uses the MODX 3 container and namespaced processors)

MODX 2.x is not supported yet.

## Install the transport package

1. Build or download the transport package (the GPM build packs `_build/`, `core/` and `assets/` — see [Development](./development.md)) and install it through **Package Management**.
2. The install creates the plugin (with its document events), the `activitypubExclude` TV, the system settings, the `ap_actor`, `ap_activity`, `ap_follower` and `ap_inbound` tables and the manager menu entry.

## First run

Nothing else has to be bootstrapped: **the site actor is created automatically on the first request** after installation. It is owned by the MODX user in the `activitypub.site_user` setting (default `1`), and it is idempotent — the bootstrap looks the actor up by user id before creating one. Per-user actors are created the same way the first time a user publishes a resource (or immediately when you create them in the manager).

Before the install has run its table resolver, the plugin's activity writes skip quietly (a table pre-flight keeps the error log clean); from the next request on, everything is recorded normally.

## Attach the opt-out TV

The installer does **not** attach the `activitypubExclude` TV to any template. Attach it to the templates you want the "Exclude from ActivityPub" checkbox on. Without the TV attached (or without the checkbox ticked), **every published page federates** — see [Publishing → The every-page-federates caveat](./publishing.md#the-every-page-federates-caveat).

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

- **Upgrading from an install that predates the element-naming fix:** older transports registered the backfill snippet as `activitypub:backfill` — a name MODX can never call (a colon splits an element call, see [Development → Element naming convention](./development.md#element-naming-convention)). After the upgrade, delete that stale snippet element from the Elements tree if it is still there; the current transport registers the snippet as `activitypubBackfill`.
- **If you backfilled before the `site_url` fix:** the CLI used to derive the site base URL from the request, which a command-line run does not have (it falls back to `http://localhost`). Rows written by such a run carry a bogus followers `cc`. Repair them without a second pass over the resources:

  ```sh
  php core/components/activitypub/cli/backfill.php --site-url=https://example.com --repair-cc
  ```

  `--repair-cc` rewrites the `cc` of the existing rows to the followers collection of the effective base URL and touches nothing else. Details on the [Backfill page](./backfill.md#site_url-placeholder-rules-and---repair-cc).
