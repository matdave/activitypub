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
  arrays (`$actors`, `$activities`, `$followers`, `$inbounds`, `$resources`).
  `getObject`, `getIterator`, `getCount` and `newQuery` match rows against the
  conditions the controllers build, so the real query building is exercised
  while the storage stays in memory.
- **FakeActivity / FakeInbound / FakeFollower / FakeActor / FakeResource**
  extend the model classes and back `get`/`set` with an array, so no database
  is needed.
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
| `ap_phase3_test.php` | 81 | The `ActivityBuilder` refactor equivalence against the pre-refactor Outbox/Posts logic, and the publish plugin (Create/Update/Delete rows, attribution modes, the missing-table edge case). |
| `ap_phase3b_test.php` | 110 | The delivery pipeline (signed POST to follower inboxes, budget, failures), the inbox Follow/Accept and Undo, the plugin seam, and the `Posts/Post` `buildObject` equivalence. |
| `ap_phase4a_test.php` | 133 | The inbox storage: the signature matrix (401/403), the status-code matrix per activity type, `Inbound` rows, redelivery dedupe, the undo of a like/announce, the inbox GET collections and paging. |
| `ap_phase4b_test.php` | 89 | The replies/likes/shares collections of a post, the counts on the post object, the canonical post URI, the alias resolution (`/activity`, trailing slash, collections) and the one-grouped-query-per-page rule. |
| `ap_phase4c_test.php` | 59 | Phase 4c: the stable object id across edits (the Update row carries the publication id), the tombstone id, the canonical id map costing one query per page, the fallback for resources without a Create row, the per-actor scoping, the inbound target normalization (permalink and Update-row aliases) and the undo of a normalized like. |
| `ap_phase5a_test.php` | 181 | The manager CRUD processors on top of the real MODX 3 base classes: actor create (slugified username, idempotent per user, keys never accepted or returned), update from grid (identity and keys protected with a warning), actor remove cascading followers and activities, follower approve/unapprove with the federated Accept (attempted on 0→1 only, delivery-failure tolerant, via the `Service::setDelivery()` seam), inbound and activity removal, the users-without-actors combo, the login check and the lexicon strings the manager UI needs. |
| `ap_phase6a_test.php` | 69 | Phase 6a: `Service::normalizeBasePath()` (the `activitypub.base_path` setting), the manual-approval Accept driven through the real `Follower\UpdateFromGrid` processor (byte-identical to the 3b auto-approval shape, transition-only sending, the base-path owner URI, fetch/no-inbox/transport-failure tolerance, the seam reset) and the publish plugin tree events (OnDocPublished/OnDocUnPublished rows, the per-request dedupe between form and tree events, sequential same-state saves still accumulating, TV opt-out and no-service skips on tree events, the base-path owner). |
| `ap_phase6b_test.php` | 126 | Phase 6b: mention and hashtag parsing out of outbound content (WebFinger-resolved Mention tags, linked HTML, cc addressing, dedupe, the email/URL/attribute safety guards) and the `activitypub.blocklist` enforcement (403 at the inbox before any HTTP, skipped recipients and all-blocked batches in delivery), with byte-identical builder output for mention-free content. |
| `ap_phase65_test.php` | 93 | Phase 6.5: the backfill engine (`Utils/Backfill.php`) over a seeded set of resources — the published/not-deleted selection, the context filter, `start_id`/`limit` and the cursor resume, the `activitypubExclude` TV opt-out (and `include_excluded`), the idempotent re-run, the dry run (writes nothing, reports what it would create), the attribution branches (site / author / author_with_fallback / missing author → `skipped_no_actor`) and the `actor` override, one delivery per created row through the `Service::setDelivery()` seam, a failing resource that does not abort the run, the exact summary counters, the summary line, the pre-install table guard and the snippet element (its properties and its dry-run default) — plus the proof that the publish plugin and the backfill write an identical row. |
| `ap_phase65b_test.php` | 105 | Phase 6.5b: the base URL of the site — the placeholder matrix (localhost, bare IP addresses, the reserved example domains and an empty host are placeholders, a real host is not), the `--site-url=` override driving the `cc`, the owner URI and the URL of the object together, the proof that the `site_url` system setting in the database is not mutated by the override, the placeholder guard (an empty `cc`, one warning per run, the skipped delivery) in the backfill *and* in the publish plugin, the refusal of a run that writes on a placeholder base (and the dry run that still reports), the `cc` repair of the rows of an earlier backfill (the other columns untouched, idempotent, emptied on a placeholder base, a dry run that writes nothing) and the snippet properties. |
| `ap_hotfix_test.php` | 37 | Hotfix (live-install feedback): the `Service::tableExists()` pre-flight — with the tables absent, `ensureSiteActor()`/`ensureUserActor()` and the publish plugin no-op silently (zero log calls, no rows, no saves, no delivery attempt), the probe memoizes per request (one PDO statement per class) and a fresh service (the next request) boots normally once the resolver ran; with tables present, the plugin and ensure paths behave exactly as before (rows, attribution, dedupe, idempotency). |
| `ap_hotfix_manager_test.php` | 11 | Hotfix (live-install feedback #2): the manager controller resolution of MODX 3 — the old MODX 2.x shape (returning the controller FQCN) reproduces the "No action specified!" bug (`NotFoundException`), the shipped shape resolves to `ActivityPubHomeManagerController`, the resolved class extends the component base chain, is instantiable and carries every method the render pipeline calls. |
| `ap_element_naming_test.php` | 22 | The element naming convention: `_build/gpm.yaml` is parsed and every element name (snippets, plugins, TVs, menus, chunks) is printed and checked for a `:` or an `@`, the backfill snippet is checked to be named `activitypubBackfill`, the snippet and plugin source files are checked to resolve, and the parser itself is asked to truncate a colon name — the reason the rule exists. |
| `ap_template_filter_test.php` | 95 | The per-template publish filter (`activitypub.templates`): the `Service::templateAllowed()` gate — empty publishes everything, a positive list is an allowlist, any negative entry makes the list an exclusion (template `0` supported), mixed lists and invalid entries are ignored with one warning per problem, the parse is memoized per request — plus the plugin parity (a filtered `Create`/`Update` skips silently, a retraction of a previously published post is never gated, template `0` covered) and the backfill parity (`skipped_template`, the dry run, `include_excluded` governs the TV only, the identical-row proof for allowed templates and the idempotent re-run). |
| `ap_resource_tab_test.php` | 107 | The resource tab of the resource edit form (part 1 of the tab feature): the `OnDocFormPrerender` gating matrix (new resource, missing resource, tables not ready, TV excluded, filtered template → no injection; the allowed case injects the two manager scripts with the `?lit` cache buster, the config JSON of the resource's TV values and the tab skeleton), the save-side persistence of the tab POST (the audience fallback chain post → TV → `public`, the sanitized hashtags with the 25×100 caps, one warning per request when the TVs cannot be saved, the posted audience still applied to that save's row, a draft persisting without a row, a TV-excluded resource persisting nothing), the audience addressing matrix of `Service::audienceFor()`/`createActivityRow()` (exact `to`/`cc`/`public` per level, invalid level → public, the placeholder branches writing no bogus followers URL on any branch), the backfill keeping the public default (identical to the plugin's default row), the builder's hashtags TV merge (deduped case-insensitively against the content-parsed tags, byte-identical output on an empty TV, an unreadable TV never breaks a post), the Outbox excluding `public=0` rows and the `_build/gpm.yaml` conformance (three unattached TVs with `defaultValue`, the six plugin events, the version matching `Service::VERSION`). |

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
- Since Phase 4c, `ap_phase4b_test.php` expects **four** queries per outbox
  page (the count, the activities, the grouped counts and the canonical id
  map); the assertion was updated deliberately when the canonical id map was
  added.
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
