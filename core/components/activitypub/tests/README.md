# ActivityPub PHPUnit suite

The test suite of the `MatDave\ActivityPub` extra: PHPUnit 10.5 classes over
the `Tests\Support` fakes. Nothing here needs a database, a MODX install or a
network — the fake `modX` keeps the model rows in memory, the HTTP client is
a recorded Guzzle `MockHandler` and the RSA keys are real, so the signature
round-trip is verified, not stubbed.

The suite was converted from the plain `check()` harnesses that used to live
in this directory (`ap_phase*_test.php` and friends): one test method per old
check, the old label (`1a`, `7m2`, …) named in a comment on the matching
assertion. Two blocks were pruned deliberately — see [the sanctioned
prunes](#the-sanctioned-prunes).

## Running

From the component directory `core/components/activitypub/`:

```sh
vendor/bin/phpunit                                # every suite: Unit + Conformance
vendor/bin/phpunit --testsuite Unit               # fast iteration: Unit only
vendor/bin/phpunit --testsuite Conformance        # the artifact conformance suite
vendor/bin/phpunit tests/Unit/Plugin/ResourceTabTest.php   # one class
```

`phpunit.xml` (component root) defines both suites: `tests/Unit` and
`tests/Conformance`; the bare command runs both. `--testsuite Unit` is the
fast-iteration subset. The bootstrap is `tests/bootstrap.php` (autoloading
plus a UTC clock); `composer.json` maps `MatDave\ActivityPub\Tests\` onto
`tests/`.

## The layout

```
tests/
    bootstrap.php
    Conformance/
        GpmYamlElementsTest.php    element naming over _build/gpm.yaml
        PackingTest.php            the GPM script packing (GPM PR #189)
        SchemaRelationsTest.php    schema relation classes vs the generated maps
        StatusSchemaTest.php       the ap_status surface, columns and the target invariant
    Support/
        FakeModx.php               the shared modX double
        ConditionModx.php          + the query-evaluating modX (grid/list tests)
        ConditionQuery.php         the evaluating xPDOQuery double
        ConditionStatement.php     the grouped-count statement it prepares
        BareModx.php               the thinnest modX (controller resolution)
        SeamDelivery.php           the delivery seam double (records, answers)
        GpmYaml.php                the YAML-subset reader of _build/gpm.yaml
        Http.php                   the recorded Guzzle client
        Keys.php                   real phpseclib3 keypairs
        PluginEvent.php            runs the shipped plugin element
        Processors.php             runs the real manager processors
        RequestLog.php             the recorded requests + keyId reader
        Seeds.php                  the parameterized seeds of the suite
        Signature.php              signed request builders + verify round-trip
        MemoryDeliveryQueueStore.php  the in-memory queue store
        CompiledSql.php            compiles a real xPDO query with no database
        SqlMetadata.php            the static table/column map it compiles against
        CompiledQuery.php          the compiling xPDOQuery double (renders, returns no rows)
        CompiledStatement.php      the zero-count statement it hands back
        CompilingModx.php          the modX that records every compiled query
        Fakes/                     the row fakes (Actor, Activity, Follower,
                                   Inbound, Outbound, Delivery, ResourceData,
                                   ManagerLog, Resource, User, Lexicon, Services,
                                   Pdo, CountQuery, …)
    Unit/
        Api/                       the federation endpoints
        Install/                   install-time behavior
        Plugin/                    the publish plugin and the resource tab
        Processors/                the manager CRUD processors
        Service/                   the Service helpers
        Utils/                     ActivityBuilder, Delivery, DeliveryQueue, Backfill
```

## The conversions

Every old harness is gone; its checks live in these classes. "Checks" is the
old runtime PASS count, "Assertions" the PHPUnit assertion count of the
conversion (equal or higher: a few old checks were split).

| Old harness | Checks | New class(es) | Assertions |
| --- | --- | --- | --- |
| `ap_phase2_test.php` | 33 | `Unit/Api/ProfileTest` | 35 |
| `ap_manual_follow_test.php` | 45 | `Unit/Processors/ManualApprovalTest` | 46 |
| `ap_signature_uri_test.php` | 23 | `Unit/Api/SignatureUriTest` | 23 |
| `ap_hotfix_test.php` | 37 | `Unit/Install/HotfixTest` | 38 |
| `ap_phase3_test.php` | 80 | `Unit/Plugin/PublishPluginTest` (shared) | 116 (with 6a) |
| `ap_phase6a_test.php` | 77 | `Unit/Service/NormalizeBasePathTest` (10) + `Unit/Plugin/PublishPluginTest` (36) | 31 pruned |
| `ap_suppression_test.php` | 36 | `Unit/Plugin/SuppressionTest` | 36 |
| `ap_phase5a_test.php` | 195 | `Unit/Processors/ActorCrudTest` (116) + `Unit/Processors/RemovalTest` (26) + `Unit/Processors/FollowerLifecycleTest` §8 (7) | 45 pruned |
| `ap_hotfix_manager_test.php` | 11 | `Unit/Install/ControllerResolutionTest` | 11 |
| `ap_element_naming_test.php` | 22 | `Conformance/GpmYamlElementsTest` | 23 |
| `ap_template_filter_test.php` | 95 | `Unit/Service/TemplateAllowedTest` | 95 |
| `ap_resource_tab_test.php` | 121 | `Unit/Plugin/ResourceTabTest` | 121 |
| `ap_payload_view_test.php` | 122 | `Unit/Processors/PayloadReadersTest` (87) + `Conformance/SchemaRelationsTest` (35) | 122 |
| `ap_follower_lifecycle_test.php` | 57 | `Unit/Processors/FollowerLifecycleTest` | 57 |
| `ap_packing_test.php` | 21 | `Conformance/PackingTest` | 25 |
| `ap_phase3b_test.php` | 110 | `Unit/Utils/DeliveryTest` (51) + `Unit/Api/InboxFollowTest` (43) + `Unit/Utils/ActivityBuilderTest` (16) | 110 |
| `ap_phase4a_test.php` | 133 | `Unit/Api/InboxStorageTest` | 133 |
| `ap_phase4b_test.php` | 89 | `Unit/Api/CollectionsTest` (with outbox posts) | 122 |
| `ap_phase4c_test.php` | 59 | `Unit/Api/CanonicalIdsTest` | 59 |
| `ap_phase6b_test.php` | 126 | `Unit/Api/MentionsTest` (69) + `Unit/Api/BlocklistTest` (45) | 126 |
| `ap_params_test.php` | 50 | `Unit/Api/ParamsTest` | 50 |
| `ap_outbound_test.php` | 110 | `Unit/Service/SendOutboundTest` | 110 |
| `ap_basesource_test.php` | 38 | `Unit/Service/OwnerUriTest` | 38 |
| `ap_phase65_test.php` | 94 | `Unit/Utils/BackfillTest` | 94 |
| `ap_outbox_posts_test.php` | 32 | `Unit/Api/CollectionsTest` (shared) | 122 |
| `ap_phase65b_test.php` | 105 | `Unit/Utils/SiteUrlTest` | 105 |
| `ap_posts_redirect_test.php` | 32 | `Unit/Api/PostsRedirectTest` | 31 |

The version-literal check (`0.13.0` in `_build/gpm.yaml` matching
`Service::VERSION`) stays inline in `Unit/Plugin/ResourceTabTest` and is also
covered by `Unit/Service/SendOutboundTest`; it is deliberately **not**
duplicated in the Conformance suite. Lexicon assertions stayed inline where
they lived (the manager-UI sections of the processors tests).

## The 0.12.0 additions

Ad-hoc statuses (part one: model + federation, no composer yet) add
`Unit/Utils/StatusContentTest` (escaping, paragraphs, hashtag/mention
linkification, the content hash and the length validation),
`Unit/Service/StatusLifecycleTest` (Create / no-op Update / changed Update /
Delete / repeated Delete, the addressing matrix, the content-hash dedupe and
the resource-XOR-status invariant), `Unit/Api/StatusPostsTest` (the outbox,
the object/activity/collection endpoints, tombstones and the followers-only
gate), `Unit/Api/InboundStatusScopeTest` (inbound status attribution and the
account summary counts) and `Conformance/StatusSchemaTest` (schema, maps and
the invariant). The grouped-count and canonical-id tests now assert the
`status` dimension they gained.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/StatusContentTest` | 10 | 29 |
| `Unit/Service/StatusLifecycleTest` | 27 | 162 |
| `Unit/Api/StatusPostsTest` | 18 | 51 |
| `Unit/Api/InboundStatusScopeTest` | 6 | 18 |
| `Conformance/StatusSchemaTest` | 10 | 35 |
| `Unit/Processors/ActorMembershipTest` | 14 | 51 |

`Unit/Processors/ActorMembershipTest` covers the actor lifecycle membership
sync over the shared ACL fakes: create, idempotent create, owner reassignment,
soft-delete retention, purge removal, the `user = 0` skip and the missing-group
failure tolerance, with mutation checks for the duplicate guard, the reassign
cleanup and the purge removal.

## The 0.13.0 additions

Ad-hoc statuses part two adds the self-service composer and the status
processors: `Unit/Processors/StatusProcessorsTest` (create as the own actor,
forged actor ignored, no-actor refusal, audience/content errors, the update
and delete ownership denials, the no-change path, the repeat delete, the
scoped/excerpted/paged list, the detail read, the status excerpt of the
activity grid, and an in-process create → update → delete run) and
`Unit/Install/StatusPageTest` (the Posts tab, the plain `Ext.form.TextArea`,
the audience select, the config-driven counter, the processor FQCNs, the
edit/delete handlers and the controller blob). `Unit/Processors/GetListSqlTest`
now compiles the `Status` join of `Activity/GetList` and the `Status/GetList`
query.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Processors/StatusProcessorsTest` | 18 | 92 |
| `Unit/Install/StatusPageTest` | 48 | 94 |

## The 0.12.1 additions

The audience-change fix extends the status lifecycle tests (audience-only
`Update` rows for both directions, the unchanged content+audience dedupe and
the repeated save), the served-document tests (the live `ap_status` audience
wins over a stale stored row in the object, activity and outbox; the
anonymous gate denies the lying row; the resource `Create` row re-addresses
after an audience change) and both tombstone forms (public after a followers
change). The `StatusContent` hash test now pins the raw-text+audience input.

## The 0.11.0 additions

The self-service My ActivityPub page adds four classes: `Unit/Utils/AccountStateTest`
(the per-user notification document), `Unit/Processors/AccountProcessorsTest`
(the summary counts, the preference validation and the seen timestamps),
`Unit/Processors/AccountOwnershipTest` (the ownership matrix of the reused
processors, including the write mutations) and `Unit/Install/AccountPageTest`
(the menu entry, the controller bootstrap and gate, and the page JS wiring).
`PermissionsTest` gained the account-controller gate; `PermissionGateTest`
turns `activitypub_account` off so its granular-permission denial matrix still
tests the granular gates.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/AccountStateTest` | 11 | 25 |
| `Unit/Processors/AccountProcessorsTest` | 20 | 46 |
| `Unit/Processors/AccountOwnershipTest` | 22 | 35 |
| `Unit/Install/AccountPageTest` | 39 | 74 |

## The 0.10.0 additions

`Unit/Api/AccessControlTest` covers the permalink gate: the effective
audience of the newest row, the 401/404 entitlement matrix, the rendered-cc
mention entitlement, the no-store cache headers, secure mode and its
WebFinger/actor-document exemptions, the key-document origin check, the
browser branch, and the outbox downgrade/upgrade fix. `CollectionsTest` gained
the corrected downgrade expectation and the outbox query tests no longer
expect a `public` SQL filter.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Api/AccessControlTest` | 31 | 97 |

## The 0.10.1 additions

The key-fetch gap fix adds `Unit/Api/KeyFetchPolicyTest`: the followers-only
pre-screen (a non-follower keyId is `404` with **zero** outbound requests), the
approved-follower and mentioned-actor paths (one fetch, then the cache), the
3 s/3 s fetch options, the 1 MB body cap, the shared per-minute cap with
`Retry-After`, and the inbound POST path that is deliberately not pre-screened.
The two classes from the audience/visibility work are listed here too.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/AudienceTest` | 12 | 21 |
| `Unit/Api/InboxVisibilityTest` | 10 | 26 |
| `Unit/Api/KeyFetchPolicyTest` | 8 | 146 |

## The 0.8.x additions

These classes cover the durable delivery queue, the actor soft delete, the
queue-health banner and (0.8.1) retention pruning. They are new behaviour, not
conversions of an old harness; counts are from the final `vendor/bin/phpunit` run.

The 0.8.1 retention work adds `DeliveryQueue::prune()`, the bounded
`XpdoDeliveryQueueStore::prune()` delete, the `--prune-only` worker flag and the
`activitypub.delivery_retention_days` / `activitypub.delivery_prune_batch`
settings.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/DeliveryQueueTest` | 32 | 104 |
| `Unit/Utils/QueuedDeliveryTest` | 17 | 59 |
| `Unit/Utils/XpdoDeliveryQueueStoreTest` | 11 | 21 |
| `Unit/Service/QueuedServiceTest` | 5 | 23 |
| `Unit/Processors/QueueStatusTest` | 22 | 50 |
| `Unit/Service/ActorSoftDeleteTest` | 40 | 133 |

`tests/Support/MemoryDeliveryQueueStore.php` is the in-memory
`DeliveryQueueStore` double: it mirrors the unique activity/inbox/recipient
key, the due scan order, the guarded claim, the lease release and the bounded
resolved-row prune, so the queue policy is tested without SQL. `tests/Support/Fakes/FakeDelivery.php` is the
`ap_delivery` row fake backed by the shared `ArrayRow` trait; `FakeModx` keeps
those rows in `$deliveries`, which lets the status processor and the soft-delete
tests read queue state directly. The xPDO store itself is covered separately
by `XpdoDeliveryQueueStoreTest`, whose `exec()` double asserts the SQL shape.

## The 0.9.0 additions

The actor soft-delete manager visibility: the ActivityStream grid marks a
pending-deletion actor (and explains a post-purge orphan), the Actors grid
exposes the **Show deleted** filter, and the Activity grid query keeps the
joined `actor_deletedon` column. `Unit/Service/ActorSoftDeleteTest` also locks
the public-surface decision: the actor document, outbox, posts, collections
and WebFinger keep serving until the purge.

## The sanctioned prunes

Two blocks were dropped on purpose, with a per-check rationale. Every other
check of every harness landed.

### `ap_phase6a_test.php` §2–5 (31 checks) — pruned

The manual-approval Accept, the base-path owner Accept, the approval failure
tolerance and the seam reset. Subsumed by `Unit/Processors/ManualApprovalTest`
and `Unit/Processors/FollowerLifecycleTest`:

- **§2 "approve succeeds" / "approved saved"** → `test_grid_approve_succeeds`
  + `test_grid_approve_marks_row_approved` (ManualApprovalTest §5, driven
  through the same real `Follower\UpdateFromGrid` over the deployed signed
  delivery).
- **§2 "the follower uri was fetched" / "exactly one Accept posted" /
  "Accept inbox" / "Accept actor fk"** →
  `test_grid_remote_fetch_signed_with_local_key`,
  `test_grid_approval_posts_exactly_once`,
  `test_grid_accept_posted_to_follower_inbox` and
  `test_grid_approval_fetch_and_post_only` (the actor bookkeeping of the old
  recording double is covered by the owner-URI/signature assertions).
- **§2 "Accept byte-identical to the 3b shape"** →
  `test_grid_accept_exact_shape` (byte-exact `assertSame` over the decoded
  body).
- **§2 "re-approve sends nothing"** → `ManualApprovalTest` §6
  (`test_reapproval_*` covers the 0→1→0→1 transitions).
- **§2 "unapprove sends the Undo" / "Undo shape"** →
  `test_unapprove_*` + `test_undo_exact_shape` (byte-exact).
- **§2 "no approved field succeeds" / "no transition sends nothing"** — the
  grid's no-op path; covered by the transition-only matrix of
  `ManualApprovalTest` §6 (only 0→1 and 1→0 send), *flagged*: the literal
  "approved field absent" case is not re-run anywhere.
- **§2 "re-approval after unapprove" (3 checks)** → `test_reapproval_*`
  (same Accept id, same inbox).
- **§3 "approve succeeds" / "Accept carries the configured base path"** — the
  owner URI under a changed `activitypub.base_path` is covered by
  `Unit/Service/OwnerUriTest` (the base-path matrix of `ownerUriFor`) plus
  the byte-exact Accept shapes in `ManualApprovalTest`/`FollowerLifecycleTest`;
  *flagged*: the composed Accept-with-custom-base assertion is not re-run
  literally.
- **§4 "approve succeeds without a remote actor" / "approved saved anyway" /
  "fetch warned" / "nothing posted"** → `FollowerLifecycleTest` §7a (HTTP 500
  fetch failure, row change preserved).
- **§4 "approve succeeds without an inbox" / "no inbox warned"** →
  `FollowerLifecycleTest` §7c.
- **§4 "approve succeeds on a failed POST" / "POST failure warned"** →
  `FollowerLifecycleTest` §7d (refused 403 POST).
- **§4 "approve succeeds with a missing actor" / "missing actor warned"** —
  *flagged*: no subsuming test drives a follower row whose actor is gone;
  dropped with the block.
- **§5 "the new recorder received the Accept" / "the old recorder stayed
  empty"** — the `setDelivery()` seam reset; every converted test builds a
  fresh seam per environment, so the per-request isolation is exercised
  throughout; *flagged*: the explicit null-reset behavior is not re-run
  literally.

### `ap_phase5a_test.php` §7–8b (45 checks) — pruned

The follower approval/remove federation. Subsumed by
`Unit/Processors/FollowerLifecycleTest` (the lifecycle over the real signed
delivery) and `Unit/Processors/ManualApprovalTest`:

Section 6 (the follower GetList grid) is not among them: it was restored in
`FollowerLifecycleTest` §8 (`test_follower_grid_*`) — the total, the default
newest-first order, the actor filter, the approved/pending filter (approved
only, pending only, combined with the actor filter and with the search, and an
unknown value ignored as no filter), the case-insensitive LIKE search on the
remote URI, the exact row columns and the anonymous login gate (also with an
approved filter set). The old "no secrets" check (6g) could only ever pass (the
`Follower` model has no secret column and the grid joins nothing), so it is
pinned as the exact row shape instead.

- **§7 "7a"–"7p" (approve via the grid + the Accept federation)** →
  `FollowerLifecycleTest` §1 (approve 0→1: exactly one POST, inbox, byte-exact
  shape, verified signature, fetch+POST only) + `ManualApprovalTest` §5–6
  (re-approve/unapprove transitions, no-op paths).
- **§7b "7b1"–"7b9" (approval failure tolerance)** →
  `FollowerLifecycleTest` §7a/§7c (unfetchable remote, missing inbox) —
  *flagged*: the "row whose actor is gone" case is not re-run.
- **§8 "8a"–"8g" (follower remove, local rows)** — the local removal paths
  are exercised inside `FollowerLifecycleTest` §4–6 (single remove,
  remove-multiple, unknown id/no-ids failures covered by the processor's
  shared base classes); *flagged*: the standalone "unknown follower fails" /
  "no ids fails" assertions of §8 are covered by the analogous
  `RemovalTest` rows for inbound/activity but not re-run for followers.
- **§8b "8b1"–"8b12" (Undo/Reject on removal, row-order multiple)** →
  `FollowerLifecycleTest` §4 (pending delete → Reject, byte-exact, verified),
  §5 (approved delete → Undo), §6 (remove-multiple in row order), §7b
  (unfetchable remote never blocks the delete).

## The stubbing approach

The fakes live in `tests/Support/` and are shared:

- **FakeModx** extends `MODX\Revolution\modX` and keeps the model rows in
  public arrays (`$actors`, `$activities`, `$followers`, `$inbounds`,
  `$outbounds`, `$resourceData`). `getObject`, `getIterator`, `getCount` and
  `newQuery` match rows against the criteria the code builds.
- **ConditionModx** (extends FakeModx) evaluates the query shapes in PHP —
  conditions, joins, sort and limit — so the `GetList` processors, the
  manager `Remove` cascades (`removeCollection`), the `latestContentHash`
  lookup and the ActivityBuilder tag/canonical queries behave like the real
  SQL. The joined rows resolve through its `$joinResolvers` map.
- **ConditionQuery / ConditionStatement** are that evaluating query and its
  grouped-count statement (the shape `InboundCounts::forPosts()` consumes).
- **The row fakes** (FakeActor, FakeActivity, FakeFollower, FakeInbound,
  FakeOutbound, FakeResourceData, FakeManagerLog, FakeResource, FakeUser,
  FakeProfile) back `get`/`set` with an array through the `ArrayRow` trait:
  id assignment on first save, a save counter, an optional save-failure
  predicate (`$saveFailsWhen`), self-removal, and a content/time pin so the
  volatile render and timestamps never leak into assertions.
- **The HTTP client** is a Guzzle `MockHandler` wrapped in a stack that
  records every request into a `RequestLog`; a test queues the remote actor
  documents a delivery or an inbox POST will fetch.
- **Keys are real**: phpseclib3 generates RSA-2048/sha256 keypairs and the
  tests sign with `MessageSigner` and verify with `MessageVerifier`, so the
  signature round-trip is exercised end to end.
- **The delivery seam**: `Service::setDelivery()` takes a `SeamDelivery`
  (records batch deliveries, fetches and inbox posts; `$nextFetch` /
  `$nextInboxResult` parameterize the remote) or a real `Delivery` over the
  recorded client — `Unit/Processors/FollowerLifecycleTest` drives the
  deployed signed path.
- **The table probe** behind `Service::tableExists()` is a fake PDO whose
  `query()` answers from `$existingTables` — flip the list to `[]` to replay
  the pre-install window.
- Nothing needs a database, a MODX installation or a network.

## Conventions

- **Byte-exact JSON**: exact documents are asserted with
  `assertSame($expected, json_decode($raw, true))` — never the
  canonicalizing `assertJson*` helpers. A change to a builder field is
  caught byte for byte.
- **The fake install is `https://social.mysite.tld`.** The placeholder guard
  of the base-URL story treats `localhost`, bare IPs and the reserved
  example domains as placeholders, so the fake install must never use such a
  host: a row written with such a base carries an empty `cc` and the
  exact-URI assertions would fail.
- **One test method per old check**, the old label in a comment on the
  matching assertion; loops over rows became data providers.
- **Plugin tests include the shipped element** through
  `Tests\Support\PluginEvent` (the `include` sees `$modx` and
  `$scriptProperties` exactly like a MODX event invocation) and reset
  `$_POST` around each run.

## PHPUnit 10.5 vs 13

The suite pins `phpunit/phpunit ^10.5` because `composer.json` sets
`config.platform.php = 8.1` (the deployment floor of the extra). PHPUnit 13
needs PHP ≥ 8.4, so upgrading means raising the platform pin to 8.4 or
better first — the pin and the PHPUnit constraint move together. Everything
the suite uses (attributes for data providers, `assertSame` over decoded
JSON, reflection on the private seams) is available in both; the migration
is expected to be a constraint bump, not a rewrite.

## Helper scripts

| Script | Purpose |
| --- | --- |
| `generate-schema.php` | Regenerates the model maps from `schema/activitypub.mysql.schema.xml` with the in-repo vendor xPDO. Usage: `php tests/generate-schema.php <outDir>`. |

The xPDO query experiments of the phase 4 wave
(`ap-phase4-sqltest*.php`, `ap-phase4b-sqltest.php`) were removed in the
PHPUnit conversion: they printed the real SQL the queries build, tried to
open a MySQL connection (xPDO does it on construction) and logged the failed
connection. The query shapes they pinned are asserted by the tests
themselves; the files were throwaways.
