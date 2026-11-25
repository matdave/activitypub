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
| `ap_hotfix_test.php` | 37 | Hotfix (live-install feedback): the `Service::tableExists()` pre-flight — with the tables absent, `ensureSiteActor()`/`ensureUserActor()` and the publish plugin no-op silently (zero log calls, no rows, no saves, no delivery attempt), the probe memoizes per request (one PDO statement per class) and a fresh service (the next request) boots normally once the resolver ran; with tables present, the plugin and ensure paths behave exactly as before (rows, attribution, dedupe, idempotency). |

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
