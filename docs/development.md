---
title: Development
description: Repo layout, the test suite, the GPM build, the element-naming convention, the versioning policy and how to contribute.
sidebar_position: 9
---

# Development

## Repo layout

```
/_build/gpm.yaml                       the GPM package definition (elements, settings, tables)
/_build/scripts/lit.gpm.php            build hook (scriptsAfter): cache-busts the activitypub.lit setting
/_build/scripts/secret.gpm.php         build hook (scriptsAfter): creates the token encryption key
/_build/scripts/permissions.gpm.php    build hook (scriptsAfter): provisions the permissions
/_build/scripts/clear_compiled.gpm.php build hook (scriptsAfter): clears the compiled DI container cache
/core/components/activitypub/          the component proper
    bootstrap.php                      registers the activitypub service in the MODX container
    public/index.php                   the Slim 4 API front controller
    assets shim                        assets/components/activitypub/index.php
    config/                            Slim routes, DI, settings (base path mirror)
    elements/plugins/ActivityPub.php   the plugin (discovery + publish events)
    elements/snippets/backfill.php     the activitypubBackfill snippet
    lexicon/en/                        strings + setting descriptions
    schema/activitypub.mysql.schema.xml  ap_actor / ap_activity / ap_follower / ap_inbound / ap_outbound / ap_resource / ap_status / ap_delivery
    src/Api/Controllers/               federation endpoints (ActivityStream, NodeInfo, WebFinger)
    src/Processors/                    manager CRUD processors
    src/Utils/                         ActivityBuilder, Delivery, Backfill, Mentions, Blocklist, signatures
    src/Service.php                    attribution, actor bootstrap, the one owner-URI formula, per-resource state, delivery seam
    tests/                             the PHPUnit suite (Unit + Conformance)
/assets/components/activitypub/        manager CSS + ExtJS widgets
/docs/                                 this documentation (Docusaurus content — plain Markdown)
/website/                              the Docusaurus site scaffolding that renders docs/
```

`docs/` and `website/` are documentation only — the GPM build packages `_build/`, `core/` and `assets/`, so the docs never ship in the transport and the `docs/` folder is not a MODX component folder.

## The test suite

`core/components/activitypub/tests/` is a PHPUnit 10.5 suite. The classes share the fakes in `tests/Support/` (a fake `modX` with in-memory rows, a recorded Guzzle client, real RSA keys), assert behaviour with `assertSame` over decoded JSON and need no database, MODX install or network. `tests/README.md` describes the layout, the stubbing approach and the per-harness conversion table.

Run it from the component directory:

```sh
cd core/components/activitypub
vendor/bin/phpunit                      # every suite: Unit + Conformance
vendor/bin/phpunit --testsuite Unit     # fast iteration: Unit only
vendor/bin/phpunit --testsuite Conformance
```

The bare command runs both suites; `--testsuite Unit` is the fast-iteration
subset.

Every pull request runs the same thing in CI (`.github/workflows/tests.yml`):
PHP 8.1 (the composer platform pin), `composer install`, the bare
`vendor/bin/phpunit`, then `composer check-js` for the JavaScript syntax.

| Suite / class | Covers |
| --- | --- |
| `Unit/Api/*` (`ProfileTest`, `SignatureUriTest`, `ParamsTest`, `InboxStorageTest`, `InboxFollowTest`, `CollectionsTest`, `CanonicalIdsTest`, `MentionsTest`, `BlocklistTest`, `StatusPostsTest`, `InboundStatusScopeTest`) | The actor document and WebFinger JSON, the signed request target, the parameter resolution, the inbox storage matrix, the follow/Accept pipeline, the post collections and their per-page query budget, the stable canonical ids, mention/hashtag parsing, the blocklist, the status object/activity/collection endpoints with their audience gate, and the inbound attribution of interactions on a status. |
| `Unit/Install/*` (`HotfixTest`, `ControllerResolutionTest`) | The `tableExists()` pre-install guard and the manager controller class-name resolution (the "No action specified!" fix). |
| `Unit/Plugin/*` (`PublishPluginTest`, `SuppressionTest`, `ResourceTabTest`) | The `ActivityBuilder` equivalence and the publish plugin (Create/Update/Delete rows, attribution modes, tree events, the per-request dedupe composed with the no-op suppression, the ap_resource opt-out), the suppression itself, and the resource tab (prerender gating, tab persistence, the `audienceFor()`/`createActivityRow()` addressing matrix, the hashtag merge, the Outbox `public` filter). |
| `Unit/Processors/*` (`ActorCrudTest`, `RemovalTest`, `ManualApprovalTest`, `FollowerLifecycleTest`, `PayloadReadersTest`, `QueueStatusTest`, `StatusProcessorsTest`) | The manager CRUD processors (actor create/update/remove with the cascade, the user combo, the inbound/activity grids and removals, the login gate, the lexicon strings), the manual-approval Accept and the follower lifecycle over the deployed signed delivery (Accept/Undo/Reject, failure tolerance), the payload viewers, the delivery-queue health probe behind the manager banner, and the self-service status processors including attachment persistence and update semantics. |
| `Unit/Service/*` (`OwnerUriTest`, `TemplateAllowedTest`, `SendOutboundTest`, `NormalizeBasePathTest`, `QueuedServiceTest`, `ActorSoftDeleteTest`, `StatusLifecycleTest`) | The one owner-URI formula, the per-template publish filter, the outbound `Like`/`Announce`/`Undo` with their refusal matrix and `Utils/RemoteObject`, the `activitypub.base_path` normalization, the service interactions that enqueue and retry through the queue, the two-phase actor soft delete/purge, and the status lifecycle (attachment federation and update dedupe, tombstone retraction, the resource-XOR-status invariant). |
| `Unit/Utils/*` (`ActivityBuilderTest`, `DeliveryTest`, `BackfillTest`, `DeliveryQueueTest`, `QueuedDeliveryTest`, `XpdoDeliveryQueueStoreTest`, `StatusContentTest`, `InboundCountsTest`, `AudienceTest`) | The delivery pipeline, the backfill engine, the builder equivalence, the queue policy over the in-memory store, the queued publish/worker path over the recorded HTTP client, the xPDO store SQL shape, status rendering (escape, paragraphs, linkification, hash, length), the grouped counts and the resource/status audience resolution. |
| `Conformance/GpmYamlElementsTest` | The element-naming convention over `_build/gpm.yaml` (see [below](#element-naming-convention)), the no-TVs build and the snippet-name consistency. |
| `Conformance/PackingTest` | The GPM script packing over `_build/scripts/*.gpm.php`, mirroring the patched pipeline of GPM PR #189 (`(*ANYCRLF)`), with the synthetic CRLF regression fixture. |
| `Conformance/SchemaRelationsTest` | Every schema relation class must be an FQCN the autoloader can load (xPDO 3.1.5 silently nulls `getOne()` otherwise) and the generated `Model/mysql` maps must agree with the schema. |
| `Conformance/StatusSchemaTest` | The `ap_status` columns/indexes/relations, the two new `status` columns, the metadata class map and the resource-XOR-status invariant. |

Run it before submitting changes; a change to a builder field is caught byte for byte, since several tests assert exact JSON.

### JavaScript syntax check

The manager assets under `assets/components/activitypub/js/` are not covered by PHPUnit — no test may read a `.js` file (see the testing policy in `core/components/activitypub/tests/README.md`). Instead `tests/tools/check-js.sh` parses every one of them with `node --check`:

```sh
cd core/components/activitypub
composer check-js                  # the script through the composer scripts block
sh tests/tools/check-js.sh         # or run it directly
```

It walks the JS root in a deterministic order, keeps going after a failing file and exits `1` if any file does not parse, printing the path and node's error. It checks **syntax only** — behaviour, xtypes and manager wiring are verified by running the manager page. When `node` is not on `PATH` the script prints `SKIP: node not installed; JavaScript syntax was not checked` and exits `0`, so a machine without Node never reports a false failure; run it by hand or in CI where Node is available.

## The GPM build

`_build/gpm.yaml` defines the package: the menu, the plugin with its events, the snippet, the system settings and the database tables. There are **no template variables** since 0.6.0 — the per-resource state lives in the `ap_resource` table and the manager tab; installs upgrading from pre-0.6.0 states are not auto-migrated (see [Installation → Upgrading](./installation.md#upgrading)). `build.scriptsAfter` runs `_build/scripts/lit.gpm.php` (writes the `activitypub.lit` setting on install — a cache-bust marker for the manager assets), `_build/scripts/secret.gpm.php` (creates the token encryption key), `_build/scripts/permissions.gpm.php` (provisions the permissions), and `_build/scripts/clear_compiled.gpm.php` (clears the compiled PHP-DI container cache, so stale compiled wiring never survives an upgrade). The transport packages `_build/`, `core/` and `assets/` — nothing else.

## Versioning

The extra follows semantic versioning from `1.0.0-pl`, the first public release. Every change bumps the version when it lands — one bump per change:

- a **breaking change** (removed or renamed settings, snippet properties, endpoints or behaviour an upgrade cannot carry over) bumps the major version (`1.4.2` → `2.0.0`),
- a **feature** bumps the minor version and resets the patch to `0` (`1.0.0` → `1.1.0`),
- a **fix** bumps the patch version (`1.0.0` → `1.0.1`).

The release suffix is `-pl` (MODX's "public launch"), as in `1.1.0-pl`.

The version lives in exactly two code locations, and they must always match:

- the `version:` field of `_build/gpm.yaml`,
- the `VERSION` constant in `core/components/activitypub/src/Service.php`.

Every release gets an entry at the top of `CHANGELOG.md`, and the same text in `core/components/activitypub/docs/changelog.txt` (the copy the transport package ships, shown in the MODX package manager). An entry names the version and lists what changed for site owners, including any upgrade step.

Update both in the same change.

## Element naming convention

Element names **must** be camelCase or PascalCase and **must not contain a colon or an at-sign**. The shipped elements are `activitypubBackfill` (snippet) and `ActivityPub` (plugin); the menu text is `activitypub`.

Why: MODX owns those characters. The parser splits an element call on the first `:` and keeps only what comes before it (`modParser::realname()`, `core/src/Revolution/modParser.php:599-610`), because the colon separates the element from its output filter and property set (`[[ElementName@PropertySetName:FilterCommand=...]]`, `modElement::getPropertySet()`, `core/src/Revolution/modElement.php:725-752`). A snippet registered under a colon name is therefore unreachable: a call to `activitypub:backfill` looks up a snippet named `activitypub`, finds nothing and prints the raw tag back. The same truncation applies to `runSnippet()` and to every other parser-based call, and an `@` is truncated the same way.

`Conformance/GpmYamlElementsTest` parses `_build/gpm.yaml` and fails when a name carries a `:` or an `@` — the convention is checked on every suite run, together with the consistency of the snippet name across the README, the docs and the lexicon.

## Adding a processor

Manager processors are namespaced classes under `src/Processors/` — the MODX 3 core connector serves them natively through `runProcessor()`, no `assets/components/activitypub/connector.php` is needed:

1. create `src/Processors/<Entity>/<Action>.php` extending `MODX\Revolution\Processors\Model\…` (see `Actor/Create.php`, `Inbound/Remove.php` for the patterns),
2. guard it: `checkPermissions()` must require a logged-in manager user (every shipped processor does),
3. set `languageTopics = ['activitypub']` and add the lexicon strings to `lexicon/en/default.inc.php`,
4. strip anything sensitive in `prepareRow()` (the inbound processor drops the raw payload; the actor processor drops key material and joined user columns),
5. register the action in the grid JS under `assets/components/activitypub/js/mgr/widgets/` if it needs a UI,
6. extend or add a test class — the processors are exercised with real base classes over the fakes in `tests/Support/`.

The package `GetList` trait always ends `prepareQueryBeforeCount()` with `$c->where($where)`, even when `$where` is `[]`. That empty call is recorded as a parsed group, so a later `$c->where(...)` inherits its conjunction and compiles to `WHERE (  AND ... )` — the malformed shape fixed in 0.8.2:

```php
$c = $this->packagePrepareQueryBeforeCount($c);
$c->where(['deletedon' => null]); // WHERE ( AND `deletedon` IS NULL )
```

Do not add your own condition straight after the trait. Either declare it through the trait's `staticFilter`/`dynamicFilter` (the trait builds the single `where` array), or drop the empty group before calling `where` yourself, as `Processors/Actor/GetList.php` does with `dropEmptyTraitCondition()`:

```php
$c = $this->packagePrepareQueryBeforeCount($c);
$this->dropEmptyTraitCondition($c);
$c->where(['deletedon' => null]); // WHERE `deletedon` IS NULL
```

`Unit/Processors/GetListSqlTest` compiles the real xPDO builder without a database and rejects an empty group or a leading conjunction, so the regression fails the suite.

## Contributing

There is no `CONTRIBUTING.md` yet; the working loop is:

1. fork the repository and branch,
2. make the change, keeping the element names colon-free (`Conformance/GpmYamlElementsTest` enforces it),
3. run the PHPUnit suite — `vendor/bin/phpunit` in `core/components/activitypub/` — it must stay green,
4. bump the version in `_build/gpm.yaml` and `Service::VERSION` and add the changelog entry (see [Versioning](#versioning)),
5. build the transport from the GPM config and install it on a MODX 3 test site,
6. open a pull request describing the behaviour change and the test coverage.

## The documentation site

This documentation renders through [Docusaurus v3](https://docusaurus.io):

- the Markdown content lives in `docs/` (the pages of this site),
- the site scaffolding lives in `website/` (`docusaurus.config.js` mounts `../docs` under the `/docs` route).

Build and preview locally:

```sh
cd website
npm install
npm run build      # static build into website/build
npm run serve      # serve the build locally
```

Docusaurus v3 needs Node >= 18. CI builds the site on every push (`.github/workflows/docs.yml`, build-only) — deploying it (GitHub Pages, Vercel, Netlify or `docusaurus deploy`) is a deliberate extra step: point `url`/`baseUrl` in `website/docusaurus.config.js` at the real target and wire up the deployment of your choice.

## Upgrading

From `1.0.0-pl` on, upgrade notes live in `CHANGELOG.md`. The notes below cover the `0.x` testing releases.

- **Upgrading to 0.20.1:** two security fixes, no schema change. (1) An inbox signature now only vouches for an actor on the key's own origin: a key document on another host that claims a different owner, a key without an owner and an activity without an actor are refused with `403`, so a remote server can no longer like, reply, undo or delete as somebody else. (2) Every federation request (key and actor fetches, deliveries, mentions, remote objects) refuses non-public addresses — loopback, private networks, link-local/cloud metadata and reserved ranges — and pins the checked address, so remote documents can no longer point the server at internal services. Federating with a server on a private network no longer works. See [Federation → Verification](./federation.md).
- **Upgrading to 0.19.0:** account posts can include up to four media attachments, each with a description, and attachment-only edits federate an `Update`. The package upgrade adds a nullable JSON-text `ap_status.attachments` column; existing statuses read as having no attachments, and no existing content or audience data changes. Attachment URLs are validated without fetching remote resources, relative media URLs are resolved against `site_url`, and descriptions are sent as ActivityStreams attachment names.
- **Upgrading to 0.18.0:** the self-service profile editor and account page widget cleanup, with no schema change. The Profile tab under the configuration cog now edits the actor's type, display name, profile URL, avatar and manually-approves-followers flag through `Account\UpdateActor`; username changes stay in the Rename Actor window. The profile save updates the local actor row and sends the actor's `Update{Person}` to approved followers when a document field changed (no-op saves send nothing; delivery failures are retried by `cli/deliver.php`). The page widgets are renamed (`review.js` → `notifications.js`, `linked.js` → `credential.js`) and `profile.js` is added; their xtypes, ids and the `activitypub.account.tab_*` / `count_*` lexicon keys follow the new naming. Clear the manager cache (or let the upgrade's `activitypub.lit` bump do it) so the new widget files are fetched. See [Manager → The Profile tab](./manager.md#the-profile-tab).
- **Upgrading to 0.17.0:** the notification box and its `ap_notification` table. The package upgrade creates the new `ap_notification` table (one row per recorded like, reply, share or follow; recipient actor, type, source actor URI, target post URI, optional inbound id, createdon) through the normal table resolver — no manual SQL. No backfill: historical `ap_inbound` and `ap_follower` rows are not converted, so the notification box starts empty and fills from arrivals after the upgrade. Disabled notification types still record rows and are only hidden in the summary; marking all read deletes every notification of the actor (or only the requested types). Before the upgrade runs, the notification writers/deletes/counts no-op quietly (a table probe), so ingest and the account page keep working without errors. The `notifications` user setting now stores only `types`; existing values with `seen` timestamps are read without breaking and the old map is ignored. See [Manager → The notification box](./manager.md#the-notification-box).
- **Upgrading to 0.16.1:** cross-post queue retention. The package upgrade adds three system settings — `activitypub.crosspost_retention_days` (default `365`), `activitypub.crosspost_dead_retention_days` (default `30`) and `activitypub.crosspost_prune_batch` (default `500`) — under the retention area. The code defaults apply immediately, even before the settings are saved. The cron worker `cli/deliver.php` now prunes resolved `ap_crosspost` rows after the delivery prune, and `--prune-only` prunes both queues. No schema change. Note that pruning a `sent` row deletes the stored Mastodon status id, so a later edit of that post goes `dead` with `no_remote` and a later delete writes nothing; the sent window is how long edit/delete propagation remains possible. See [Configuration → Cross-post queue retention](./configuration.md#cross-post-queue-retention) and [Federation → Retention](./federation.md#retention).
- **Upgrading to 0.16.0:** cross-posting to the linked Mastodon account. The package upgrade creates the new `ap_crosspost` table (one row per actor, service, kind and target, unique `(actor, service, kind, target)`) through the normal table resolver; no manual SQL. The cron worker `cli/deliver.php` now drains this queue after the `ap_delivery` batch, so an existing crontab line needs no change (add `--crosspost-limit=20` only if you want a different batch). Nothing changes for the existing tables, the delivery queue or publishing when no account is linked. The app on the Mastodon instance needs the `write:statuses` scope: re-link with a token that has it before enabling cross-posting. Clear the manager cache (or the upgrade's `activitypub.lit` bump) so the updated `widgets/account/credential.js` is fetched. See [Manager → What cross-posting mirrors](./manager.md#what-cross-posting-mirrors) and [Federation → Cross-post queue](./federation.md#cross-post-queue).
- **Upgrading to 0.15.0:** linked accounts (part A — no cross-posting yet). The package upgrade creates the new `ap_credential` table (one row per actor and service, unique `(actor, service)`) through the normal table resolver, and the `secret.gpm.php` script creates the `activitypub.secret_key` system setting if it is missing or empty. The script **never overwrites an existing key**; it is what decrypts the stored tokens, so replacing it would silently invalidate every linked account. Nothing changes for the existing tables, the delivery queue or publishing. Clear the manager cache (or the upgrade's `activitypub.lit` bump) so the new `widgets/account/credential.js` is fetched. See [Manager → The Linked account tab](./manager.md#the-linked-account-tab) and [Configuration → `activitypub.secret_key`](./configuration.md#activitypubsecret_key).
- **Upgrading to 0.14.0:** actor renames. The package upgrade creates the new `ap_actor_alias` table (retired usernames; one indexed `actor` column, a unique `username`) through the normal table resolver — no manual SQL. Nothing else changes schema-wise. Before the upgrade runs, every old-name lookup simply resolves nothing (the `aliasesReady()` probe skips the missing table) and the rename processor refuses with "run the package upgrade first"; current usernames, WebFinger, inbox deliveries and the content endpoints work exactly as before. Clear the manager cache (or the upgrade's `activitypub.lit` bump) so the new `widgets/actor/rename.js` is fetched. See [Manager → Renaming an actor](./manager.md#renaming-an-actor) and [Federation → Renaming an actor](./federation.md#renaming-an-actor).
- **Upgrading to 0.13.0:** a feature release with no schema change — run the normal package upgrade. The self-service **My ActivityPub** page gains a **My Posts** section: a plain-text composer and the owner's own statuses with edit and delete. Nothing changes for the resource posts, the admin tabs or the existing account sections. `Home::loadCustomCssJs()` is untouched; the new `widgets/account/posts.js` is loaded by `Controllers\Account` between `grids.js` and `panel.js`. Clear the manager cache (or the package upgrade's `activitypub.lit` bump does it) so the new JS is fetched.
- **Upgrading to 0.12.1:** a fix release with no schema change — run the normal package upgrade. Audience-only status edits now federate an `Update` and served documents render the live audience; stored `to`/`cc`/`public` columns remain the historical record and the input to delivery at write time. The next save of a status compares the live content and audience, so an unchanged save still writes nothing and an audience-only edit writes exactly one `Update`.
- **Upgrading to 0.12.0:** the package upgrade applies the new `ap_status` table and the nullable, indexed `ap_activity.status` and `ap_inbound.status` columns through the normal table resolver — run the upgrade, no manual SQL. Before the upgrade runs, the status writers no-op quietly (the `ap_status` pre-flight) and every existing resource post keeps working unchanged.
- **Upgrading to the delivery queue:** the version bump creates the `ap_delivery` table on install. Until then delivery stays on the synchronous path (nothing is dropped differently than before). After the upgrade, add the cron worker so retries run even when nobody publishes:

  ```cron
  */5 * * * * php /path/to/site/core/components/activitypub/cli/deliver.php
  ```

  Without cron nothing is lost: queued rows drain on the next publish or worker run. See [Federation → Delivery queue and retries](./federation.md#delivery-queue-and-retries).
  The worker also prunes resolved (`sent`/`dead`) rows older than `activitypub.delivery_retention_days` (default `30`; `0` keeps them forever), at most `activitypub.delivery_prune_batch` rows (default `500`) per run. See [Retention](./federation.md#retention). To prune without draining or purging, run `php core/components/activitypub/cli/deliver.php --prune-only`; since 0.16.1 it prunes both the delivery and cross-post queues (it cannot be combined with `--purge-only`).
- **Upgrading to soft-deleted actors:** the version bump adds the nullable `ap_actor.deletedon` column on install. Until the upgrade runs, the code treats every actor as active and the manager delete keeps its old hard-delete behaviour, so nothing breaks in the window between deploying the files and running the package upgrade. After the upgrade, a manager delete is a soft delete; the cron worker purges the row once its Delete has drained. See [Federation → Deleting an actor](./federation.md#deleting-an-actor-soft-delete-then-purge).
- **Upgrading from an install that used the template variables (pre-0.6.0):** installs upgrading to 0.6.2 are **no longer auto-migrated** — the migration machinery is removed. The per-resource state lives in the `ap_resource` table and on the [ActivityPub tab](./manager.md#the-activitypub-tab-of-the-resource-form) since 0.6.0, and TV values are ignored: a resource without an `ap_resource` row reads as the defaults (not excluded, audience `public`, no hashtags). Set the tab by hand on resources that carried non-default TV values.
- **Upgrading from an install that predates the element-naming fix:** older transports registered the backfill snippet as `activitypub:backfill` — a name MODX can never call (a colon splits an element call, see [Development → Element naming convention](#element-naming-convention)). After the upgrade, delete that stale snippet element from the Elements tree if it is still there; the current transport registers the snippet as `activitypubBackfill`.
- **If you backfilled before the `site_url` fix:** the CLI used to derive the site base URL from the request, which a command-line run does not have (it falls back to `http://localhost`). Rows written by such a run carry a bogus followers `cc`. Repair them without a second pass over the resources:

  ```sh
  php core/components/activitypub/cli/backfill.php --site-url=https://example.com --repair-cc
  ```

  `--repair-cc` rewrites the `cc` of the existing rows to the followers collection of the effective base URL and touches nothing else. Details on the [Backfill page](./backfill.md#site_url-placeholder-rules-and---repair-cc).
