# ActivityPub test harnesses

Self-contained check harnesses for the `MatDave\ActivityPub` extra. They are
plain PHP scripts, not a PHPUnit suite: every one boots a fake `modX` (fake
xPDO objects, a fake Guzzle client, mocked HTTP) and asserts the behaviour of
the controllers and utilities with a `check()` helper that counts PASS/FAIL.
Phase 6 may turn them into a real suite; until then they are the only
regression net for this extra.

## Running

From the repository root:

```sh
php core/components/activitypub/tests/ap_phase4b_test.php
```

Every harness exits `0` when all its checks pass and `1` otherwise, and prints
one `PASS`/`FAIL` line per check plus a final summary.

## The stubbing approach

- **FakeModx** extends `MODX\Revolution\modX` and keeps the model rows in
  arrays (`$actors`, `$activities`, `$followers`, `$inbounds`, `$resources`,
  `$resourceData`). `getObject`, `getIterator`, `getCount` and `newQuery`
  match rows against the conditions the controllers build, so the real query
  building is exercised while the storage stays in memory.
- **FakeActivity / FakeInbound / FakeFollower / FakeActor / FakeResource /
  FakeResourceData / FakeTemplateVar** extend the model classes and back
  `get`/`set` with an array, so no database is needed. The pre-0.6.0 template
  variables live on `FakeResource::getTVValue()` — the harnesses exercise the
  lazy TV migration through it.
- **The HTTP client** is a Guzzle `MockHandler` wrapped in a stack that records
  every request; a harness queues the remote actor documents a delivery or an
  inbox POST will fetch.
- **Keys are real**: phpseclib3 generates RSA keypairs and the harnesses sign
  the inbox requests with `MessageSigner`, so the signature round-trip is
  verified, not stubbed.
- **The table probe** behind `Service::tableExists()` is a fake PDO whose
  `query()` answers from an in-memory table list, so the pre-install guard is
  exercised with the tables absent and present without any database.
- Nothing here needs a database, a MODX installation or a network.

## The harnesses

| Harness | Checks | Covers |
| --- | --- | --- |
| `ap_phase2_test.php` | 33 | The actor document and WebFinger JSON: ids, keys, endpoints, the `@context` block. |
| `ap_phase3_test.php` | 85 | The `ActivityBuilder` refactor equivalence against the pre-refactor Outbox/Posts logic, and the publish plugin (Create/Update/Delete rows, attribution modes, the missing-table edge case, and the ap_resource opt-out: the excluded TV migrating into the row, the stored exclusion holding without the TV, the defaults writing no row, the excluded resource not retracting). |
| `ap_phase3b_test.php` | 110 | The delivery pipeline (signed POST to follower inboxes, budget, failures), the inbox Follow/Accept and Undo, the plugin seam, and the `Posts/Post` `buildObject` equivalence. |
| `ap_phase4a_test.php` | 133 | The inbox storage: the signature matrix (401/403), the status-code matrix per activity type, `Inbound` rows, redelivery dedupe, the undo of a like/announce, the inbox GET collections and paging. |
| `ap_phase4b_test.php` | 89 | The replies/likes/shares collections of a post, the counts on the post object, the canonical post URI, the alias resolution (`/activity`, trailing slash, collections) and the per-page query budget (five queries since 0.6.0: the count, the activities, the grouped counts, the canonical id map and the ap_resource tags). |
| `ap_phase4c_test.php` | 59 | Phase 4c: the stable object id across edits (the Update row carries the publication id), the tombstone id, the canonical id map costing one query per page, the fallback for resources without a Create row, the per-actor scoping, the inbound target normalization (permalink and Update-row aliases) and the undo of a normalized like. |
| `ap_phase5a_test.php` | 182 | The manager CRUD processors on top of the real MODX 3 base classes: actor create (slugified username, idempotent per user, keys never accepted or returned), update from grid (identity and keys protected with a warning), actor remove cascading followers and activities, follower approve/unapprove with the federated Accept (attempted on 0→1 only, delivery-failure tolerant, via the `Service::setDelivery()` seam), inbound and activity removal, the users-without-actors combo, the login check and the lexicon strings the manager UI needs. |
| `ap_phase6a_test.php` | 77 | Phase 6a: `Service::normalizeBasePath()` (the `activitypub.base_path` setting), the manual-approval Accept driven through the real `Follower\UpdateFromGrid` processor (byte-identical to the 3b auto-approval shape, transition-only sending, the base-path owner URI, fetch/no-inbox/transport-failure tolerance, the seam reset) and the publish plugin tree events (OnDocPublished/OnDocUnPublished rows, the per-request dedupe composed with the no-op suppression — unchanged saves federate nothing, a change does, and both rows carry the hash — the TV opt-out migrating into ap_resource on the first event, the tab un-including it, and no-service skips on tree events, the base-path owner). |
| `ap_phase6b_test.php` | 126 | Phase 6b: mention and hashtag parsing out of outbound content (WebFinger-resolved Mention tags, linked HTML, cc addressing, dedupe, the email/URL/attribute safety guards) and the `activitypub.blocklist` enforcement (403 at the inbox before any HTTP, skipped recipients and all-blocked batches in delivery), with byte-identical builder output for mention-free content. |
| `ap_phase65_test.php` | 95 | Phase 6.5: the backfill engine (`Utils/Backfill.php`) over a seeded set of resources — the published/not-deleted selection, the context filter, `start_id`/`limit` and the cursor resume, the ap_resource opt-out (the excluded TV migrating into the row, `include_excluded` governing the opt-out only), the idempotent re-run, the dry run (writes nothing, reports what it would create), the attribution branches (site / author / author_with_fallback / missing author → `skipped_no_actor`) and the `actor` override, one delivery per created row through the `Service::setDelivery()` seam, a failing resource that does not abort the run, the exact summary counters, the summary line, the pre-install table guard and the snippet element (its properties and its dry-run default) — plus the proof that the publish plugin and the backfill write an identical row. |
| `ap_phase65b_test.php` | 105 | Phase 6.5b: the base URL of the site — the placeholder matrix (localhost, bare IP addresses, the reserved example domains and an empty host are placeholders, a real host is not), the `--site-url=` override driving the `cc`, the owner URI and the URL of the object together, the proof that the `site_url` system setting in the database is not mutated by the override, the placeholder guard (an empty `cc`, one warning per run, the skipped delivery) in the backfill *and* in the publish plugin, the refusal of a run that writes on a placeholder base (and the dry run that still reports), the `cc` repair of the rows of an earlier backfill (the other columns untouched, idempotent, emptied on a placeholder base, a dry run that writes nothing) and the snippet properties. |
| `ap_hotfix_test.php` | 37 | Hotfix (live-install feedback): the `Service::tableExists()` pre-flight — with the tables absent, `ensureSiteActor()`/`ensureUserActor()` and the publish plugin no-op silently (zero log calls, no rows, no saves, no delivery attempt), the probe memoizes per request (one PDO statement per class) and a fresh service (the next request) boots normally once the resolver ran; with tables present, the plugin and ensure paths behave exactly as before (rows, attribution, dedupe, idempotency). |
| `ap_hotfix_manager_test.php` | 11 | Hotfix (live-install feedback #2): the manager controller resolution of MODX 3 — the old MODX 2.x shape (returning the controller FQCN) reproduces the "No action specified!" bug (`NotFoundException`), the shipped shape resolves to `ActivityPubHomeManagerController`, the resolved class extends the component base chain, is instantiable and carries every method the render pipeline calls. |
| `ap_element_naming_test.php` | 23 | The element naming convention: `_build/gpm.yaml` is parsed and every element name (snippets, plugins, menus, chunks) is printed and checked for a `:` or an `@`, the build carries no TVs since 0.6.0 and ships the migration script in `build.scriptsBefore`, the backfill snippet is checked to be named `activitypubBackfill`, the snippet and plugin source files are checked to resolve, and the parser itself is asked to truncate a colon name — the reason the rule exists. |
| `ap_template_filter_test.php` | 95 | The per-template publish filter (`activitypub.templates`): the `Service::templateAllowed()` gate — empty publishes everything, a positive list is an allowlist, any negative entry makes the list an exclusion (template `0` supported), mixed lists and invalid entries are ignored with one warning per problem, the parse is memoized per request — plus the plugin parity (a filtered `Create`/`Update` skips silently, a retraction of a previously published post is never gated, template `0` covered) and the backfill parity (`skipped_template`, the dry run, `include_excluded` governs the opt-out only, the identical-row proof for allowed templates and the idempotent re-run). |
| `ap_resource_tab_test.php` | 128 | The resource tab of the resource edit form over the `ap_resource` storage: the `OnDocFormPrerender` gating matrix (new resource, missing resource, tables not ready, filtered template → no injection; a TV-excluded and a row-excluded resource **keep their tab**, with `exclude` in the config), the config JSON of the resource's ap_resource row (audience/hashtags decoded from the row; the pre-migration TV fallback, read-only), the save-side persistence of the tab POST (the audience fallback chain post → stored row → public, the sanitized hashtags with the 25×100 caps, the exclude checkbox round trip both ways, the pre-migration TVs migrating into the row on the first save, one warning per request when the persistence cannot complete, the posted audience still applied to that save's row, a draft persisting without an activity row), the audience addressing matrix of `Service::audienceFor()`/`createActivityRow()` (exact `to`/`cc`/`public` per level, invalid level → public, the placeholder branches writing no bogus followers URL on any branch), the backfill keeping the public default, the builder's ap_resource hashtag merge (deduped case-insensitively against the content-parsed tags, byte-identical output on an empty row, a broken tags column never breaks a post, the per-page prime costing one query and a repeat costing none), the Outbox excluding `public=0` rows and the `_build/gpm.yaml` conformance (no TVs, the ResourceData table, the migration script, the six plugin events, the version matching `Service::VERSION`). |
| `ap_outbound_test.php` | 110 | The outbound `Like`/`Announce` (the manager's Remote tab): `Service::sendLike()`/`sendAnnounce()`/`sendUndo()` — the exact activity JSON with the deterministic md5 ids, the signature round-trip, the fetched document's own id as the canonical object URI, the Announce to/cc fanout (remote inbox + approved followers, no `Public`), the Undo re-embedding the stored payload verbatim and freeing the object — the refusal matrix (duplicate, blocklist before any HTTP, placeholder base, tables not ready, unreachable remote, failed delivery keeps the row), `Utils/RemoteObject` (cache under `objects/`, the canonical id/`attributedTo` helpers, `null` for non-AP documents, 404s, invalid JSON and transport errors) and the real `/users/{alias}/liked` `OrderedCollection` with paging, plus the lexicon/gpm.yaml conformance. |
| `ap_params_test.php` | 37 | The parameter resolution of `Restful::getParams()`: query parameters are also parsed out of the raw request URI, so a host that drops the query string before PHP (a rewrite without QSA) cannot hide `?page` or `?resource` from the API — the merge order (defaults < URI query < `$_GET` < the `{params}` path segment) with `$_GET` still winning when both sources exist and path segments overriding both, unchanged limits and casts on the URI-derived values, the Outbox page branch served from the URI query alone (byte-identical with `$_GET` populated too) and the WebFinger `resource` resolving without the 400, the empty-resource 400 and the unknown-actor 404 intact — plus the CGI query restore of the front controller (`Utils\RequestEnvironment::restoreQueryString()`, called from `config/bootstrap.php`): `modX::protect()` html-encodes `$_SERVER['QUERY_STRING']` on every modX instantiation (once in the manager boot, again in the app's own modX), so the rebuilt FURL query parses as keys like `amp;page` — the helper copies the request URI's query verbatim (single- and double-encoded variants; a request URI without a query leaves the superglobal alone; the encoded copy is replaced, never decoded) and the real slim/psr7 stack (`UriFactory::createFromGlobals` + a real `Request`) parses clean `page`/`activitypub_debug` keys for both encoding levels, which `getQueryParams()` and `getParams()` page on — plus the structural guard that the DI modX factory calls `getRequest()` after `initialize()` (the API never runs `handleRequest()`, so `modX::$request` stays null — the outbox page branch's `makeUrl()` is the first request-aware internal, hence the `getParameters()`-on-null 500) — plus the neutral front-end pair (`Utils\FederationRequest`/`FederationResponse`, wired onto the DI modX after `getRequest()`): the API renders site content through the full MODX parser, so site snippets get a headerless request and a response that writes no page cache and turns redirects into no-ops (the mediascanner pattern, minus its OnWebPagePrerender/cache registration — this extra never writes the MODX page cache from the API). |
| `ap_suppression_test.php` | 36 | The no-op Update suppression (the `contenthash` column): the same-hash save writes no row and delivers nothing (stable across repeats and an `editedon` bump), a changed input federates the Update again (title, rendered content, permalink/alias url, audience, stored hashtags), the pre-0.6.0 NULL-hash rows cannot match (the first save after the upgrade federates one Update and stores the hash, the second is suppressed), a Create is never suppressed and carries the hash the next save compares, a Delete is never suppressed, carries no hash and removes the resource's ap_resource row, the newest Create/Update row decides, the suppression composes with the per-request dedupe marker instead of fighting it, and `ActivityBuilder::contentSignature()` derives from the inputs with the volatile timestamps never leaking (and an unrenderable input hashing as empty). |
| `ap_basesource_test.php` | 38 | The single owner-URI formula: `Service::ownerUriFor()` builds `site_url + activitypub.base_path + /users/{username}` (default, changed, subdirectory site, missing setting) and `Service::usernameFromOwnerUri()` parses such a URI back strictly — the rejection matrix (other base, other host, other scheme, port mismatch, trailing path, bare alias, empty and garbage), the round trip on three base/site combinations, the Delivery `keyId`s and the inbox owner derivation following a changed `activitypub.base_path` from both contexts (and agreeing with each other), the TargetResolver building and resolving through the setting (a stale-base URI does not resolve) and the `ACTIVITYPUB_BASE_PATH` env mirror staying a `config/settings.php`-only read for the Slim route boot. |
| `ap_migration_test.php` | 62 | The 0.6.0 migration out of the template variables: `Service::migrateResourceTvs()` (the TV values authoritative for the one-time pass — the exclude, the audience and the sanitized hashtags into the row, a garbage audience read as the default, an existing row reported untouched, the dry run naming the would-be values without writing anything, a broken TV read = failed and never silently a default, an id-less resource skipped), the read the tree events use (`resourceSettings()`), the bulk `migrateAllResourceTvs()` (the summary counters, the dry run, a failing resource counted without aborting the run and named in the errors, the missing table erroring the run) and the `_build/scripts/migrate.gpm.php` vehicle (a fresh install without TVs is a no-op that creates no table, the uninstall action a no-op, the upgrade action migrating then removing the three template variables with their joins and values, the idempotent second run, a failing row save keeping the template variables, the ap_resource table created when the probe misses it, a failing engine pass keeping the TVs and naming the failure, and a throwing pass caught to one logged error). |
| `ap_packing_test.php` | 26 | The GPM script packing over `_build/scripts/*.gpm.php`, mirroring the patched pipeline of GPM PR #189 — `getGPMScriptContent()`'s extraction regex now carries the `(*ANYCRLF)` modifier, so `use` lines hoist to the packed header from CRLF scripts too. The per-script checks are pipeline-neutral: whatever a script imports is asserted hoisted to the header, and no `use` statement survives outside the header (a closure capture in the body is legal, token-counted), so a script MAY carry `use` — with the pack lint-green, the script embedded verbatim and both packed and standalone lint included. The synthetic CRLF regression fixture (two top-level imports + a closure `use ($modx)` capture) pins the patched behavior — both imports hoisted, the capture preserved, the pack lint-green — with the pre-#189 regex kept as the documented contrast (it extracts none of the CRLF imports; that old failure — `ParseError: unexpected token "use"` inside the wrapper — aborted the 0.6.0 transport install, and pre-#189 builders still fatal on CRLF+`use` scripts, while the three FQCN repo scripts carry no `use` and stay safe under both pipelines). |

## Helper scripts

| Script | Purpose |
| --- | --- |
| `ap-phase3-gen.php` | Regenerates the model maps from `schema/activitypub.mysql.schema.xml` with the in-repo vendor xPDO. Usage: `php ap-phase3-gen.php <outDir>`. |
| `ap-phase4-sqltest.php`, `ap-phase4-sqltest2.php`, `ap-phase4-sqltest3.php` | xPDO query experiments behind the phase 4a inbox collection queries: they print the real SQL the queries build. |
| `ap-phase4b-sqltest.php` | The real SQL of the phase 4b queries (the grouped counts, the replies and the likes collection). |

The SQL helpers print the SQL of the queries; they still try to open a MySQL
connection (xPDO does it on construction) and log the failed connection, which
is expected and harmless.

## Notes

- The harnesses assert exact JSON, so a change to a builder field is caught
  byte for byte.
- Since 0.6.0, `ap_phase4b_test.php` expects **five** queries per outbox page
  (the count, the activities, the grouped counts, the canonical id map and
  the ap_resource hashtags); the assertion was updated deliberately when the
  tags query was added (it was three before Phase 4c, four after).
- **Element names are camelCase or PascalCase and carry no `:`.** MODX's
  parser splits an element call on the first `:` and keeps only what comes
  before it (`modParser::realname()`, `core/src/Revolution/modParser.php:599-610`),
  so a snippet registered as `activitypub:backfill` is unreachable from a
  template, a snippet or a cron job — the call resolves to a snippet named
  `activitypub` and finds nothing. The same truncation applies to `runSnippet()`
  and to an `@`. `ap_element_naming_test.php` parses `_build/gpm.yaml` and
  fails when an element name carries a `:` or an `@`; the backfill snippet is
  `activitypubBackfill` and its source file is
  `core/components/activitypub/elements/snippets/backfill.php` (the GPM `file`
  key, not the element name).
- **The fake install of the harnesses is `https://social.mysite.tld`.** The
  placeholder guard of Phase 6.5b treats `localhost`, a bare IP address and
  the reserved example domains (`example.com`, `example.org`, `example.net`,
  `*.local`, `*.test`, `*.invalid`) as placeholders, so the harnesses cannot
  use `example.test` as the site of the fake install: a row written with such
  a base carries an empty `cc`, and the exact-URI assertions would fail.
