---
title: Installation
description: Installing the transport package, first run, and upgrading.
sidebar_position: 2
---

# Installation

## Requirements

- PHP >= 8.1
- MODX 3.x

MODX 2.x is not supported.

## Install the transport package

1. Build or download the transport package (the GPM build packs `_build/`, `core/` and `assets/` — see [Development](./development.md)) and install it through **Package Management**.
2. The install adds the ActivityPub features (they run when resources are saved, published, unpublished or deleted), the system settings and the manager menu entry. It also creates the `activitypub.secret_key` setting by itself (see [Configuration](./configuration.md#activitypubsecret_key)); it is never shipped with a default value.

## First run

Nothing else has to be bootstrapped: **the site actor is created automatically on the first request** after installation. It is owned by the MODX user in the `activitypub.site_user` setting (default `1`). Per-user actors are created the same way the first time a user publishes a resource (or immediately when you create them in the manager).

The onboarding is: **install → set `activitypub.attribution` (and `activitypub.site_user` if the site user is not user 1) → publish**. Per-resource options (audience, hashtags, the opt-out) live on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) of each resource — no template variables to attach.

## Review the settings

The settings use the `activitypub` prefix. The two you normally touch first are `activitypub.attribution` (who owns a published resource's activity) and `activitypub.site_user` (who owns the site actor). Every setting, its default and the failure modes are listed on the [Configuration page](./configuration.md).

## Verify the install

With the package installed on `example.com`, a few curl calls confirm discovery and the served endpoints (the full list is on the [federation page](./federation.md#hand-tests)):

```sh
curl -s 'https://example.com/.well-known/webfinger?resource=acct:admin@example.com'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin'
curl -s -H 'Accept: application/activity+json' 'https://example.com/activitypub/users/admin/outbox'
curl -s 'https://example.com/activitypub/users/admin/inbox'
```

## Enable Delivery Cron

To ensure post delivery, it is recommended to enable the delivery cron:

```sh
# every five minutes
*/5 * * * * php /path/to/site/core/components/activitypub/cli/deliver.php
```

A warning will be shown if you have a growing delivery queue and the cron hasn't run. You can lean more about delivery on the [federation page](./federation.md#delivery).

## Upgrading

See [Development](./development.md) for the upgrade steps for each version.
