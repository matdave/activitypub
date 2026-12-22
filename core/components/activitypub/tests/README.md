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
prunes](#the-sanctioned-prunes) — a later sweep removed presentation-level
assertions — see [the presentation sweep](#the-presentation-sweep) — and the
JavaScript-content tests are gone for good — see [the testing
policy](#testing-policy).

## Testing policy

**PHPUnit does not inspect JavaScript.** A test may assert what PHP does — the
script paths a controller registers and their order, the config blob it hands
to the page, lexicon keys, processors, permissions, HTTP behaviour, SQL shape.
It must not open a `.js` file and assert on its contents: not xtypes, not
FQCN strings, not lexicon literals, not load markers, not the absence of
polling. Those checks coupled every UI edit to a test rewrite while catching
little that the browser does not catch immediately. UI wiring is verified by
running the manager page and by `tests/tools/check-js.sh` — a `node --check`
pass over the manager assets, run with `composer check-js` or `sh
tests/tools/check-js.sh` from this directory; it skips with exit `0` when node
is absent — not by grepping source strings from PHP.

The same rule applies to `.tpl`/`.css`: a test asserts a PHP variable the
controller injects into a template, not the markup around it.

**Fakes mirror the store; the code never compensates for the fake.** When a
lookup relies on a database property — a MySQL `*_ci` collation, a unique
index, a cascade — the fake models that property (see
`FakeModx::CASE_INSENSITIVE` and the fake's `username` matching) instead of the
production path carrying a PHP fallback that never runs on the real store. A
fallback kept only for a fake is dead code everywhere else, and the full-table
scan it once justified was an unauthenticated denial-of-service lever on
`/users/{name}`.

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
    tools/
        check-js.sh                node --check over the manager JS assets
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
| `ap_resource_tab_test.php` | 121 | `Unit/Plugin/ResourceTabTest` | 112 |
| `ap_payload_view_test.php` | 122 | `Unit/Processors/PayloadReadersTest` (82) + `Conformance/SchemaRelationsTest` (35) | 134 |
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

The version-literal check (`0.19.0` in `_build/gpm.yaml` matching
`Service::VERSION`) stays inline in `Unit/Plugin/ResourceTabTest` and is also
covered by `Unit/Service/SendOutboundTest`; it is deliberately **not**
duplicated in the Conformance suite. Lexicon assertions stayed inline where
they lived (the manager-UI sections of the processors tests).

## The 0.19.0 additions

Account posts now exercise media attachment creation and detail reads,
attachment-only edits with older update requests preserving stored media,
unsafe URL rejection, and ActivityStreams attachment output through the
status lifecycle and outbox tests. `Conformance/StatusSchemaTest` also checks
the nullable attachment column and that the package upgrade hook is registered.

## The 0.18.0 additions

The self-service My ActivityPub profile editor adds
`Unit/Processors/AccountUpdateActorTest` (updates the caller's own actor,
ignores forged identity and key fields and another actor id, validates the type
and the approval boolean, clamps long values like `Actor/Create`, refuses
missing or soft-deleted actors, reports a save failure and enforces the
login/account gate), `Unit/Processors/ActorProfileFederationTest` (a profile
edit federates one `Update{Person}` per approved follower inbox through the
shared update document and queue path; no-op saves, owner-only admin saves,
ignored usernames, invalid types and soft-deleted actors send nothing; a failed
delivery keeps the save and logs a warning) and extends
`Unit/Processors/AccountProcessorsTest` with the
raw editable actor fields in the summary. `Unit/Install/AccountPageTest` now
pins the renamed widget load order (`notifications.js`, `grids.js`, `posts.js`,
`profile.js`, `credential.js`, `panel.js`, `sections/account.js`) and the new
`activitypub.account.tab_*` / `count_*` / profile lexicon keys;
`Unit/Install/StatusPageTest` no longer expects the moved `status.tab_posts`.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Processors/AccountUpdateActorTest` | 23 | 94 |
| `Unit/Processors/ActorProfileFederationTest` | 13 | 46 |
| `Unit/Processors/AccountProcessorsTest` | 23 | 64 |
| `Unit/Install/AccountPageTest` | 47 | 57 |

Full suite: 2721 tests, 5097 assertions (Unit 2601/4827, Conformance 120/270).

## The 0.14.0 additions

Actor renames add four classes and one conformance guard:
`Unit/Service/ActorRenameTest` (the alias resolver and its case-insensitive
parity with MySQL, the retired-name allocation rule, the rename state machine
and both half-state failures, the `Update{Person}` fanout with shared-inbox
dedupe and payload shape, and the purge that keeps the reservation),
`Unit/Api/ActorRenameRedirectTest` (the 301 matrix per endpoint with path and
query preserved, the inbox POST that must not redirect, inbound Like and
mention attribution through the retired name, WebFinger and the pre-upgrade
404), `Unit/Processors/ActorRenameProcessorTest` (the owner/admin ownership
matrix and the lexicon/JS wiring) and `Conformance/ActorAliasSchemaTest`
(schema columns and indexes, map parity, the `Aliases` composite and the GPM
table registration). `Unit/Install/HotfixTest` now expects the extra alias
table probe of the allocation path.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Service/ActorRenameTest` | 38 | 131 |
| `Unit/Api/ActorRenameRedirectTest` | 23 | 65 |
| `Unit/Processors/ActorRenameProcessorTest` | 23 | 38 |
| `Conformance/ActorAliasSchemaTest` | 6 | 16 |

Mutation spot-checks were run against the alias insertion order, the
cross-table uniqueness rule, the redirect helper, the `Update{Person}`
payload and the purge retention (see the section at the end of this file).

## The 0.14.1 additions

Two fixes to the 0.14.0 actor-rename work.

**Reclaiming an own retired name.** `ActorDirectory::isTaken()` and
`Service::usernameTaken()` take an optional `$exceptActorId`. The rename passes
it, so an actor may return to a name it retired itself (`alice → alicia →
alice`); allocation passes nothing, so every alias stays reserved for new
actors. The reclaim deletes the actor's own alias row for the target, because
an alias equal to the live username is redundant and would break the rule that
a retired name never shadows a live one; the name being left is retired in its
place. Covered by `test_an_actor_can_reclaim_a_name_it_retired`,
`test_the_reclaim_exemption_covers_only_that_actors_aliases`,
`test_another_actor_cannot_take_a_name_after_a_reclaim`,
`test_a_third_party_alias_is_still_blocked_when_reclaiming` and
`test_an_own_alias_never_releases_another_actors_live_name` and the two
reclaim-rollback tests (a failed alias insert and a failed actor save both
recreate the retired row).

**No scan on a username miss.** `ActorDirectory::current()` and `alias()` are
one indexed `getObject()` each; the `getIterator(..., [])` fallback is gone.
A `forUsername()` miss is two point lookups (ap_actor, then ap_actor_alias),
constant in table size. `FakeModx` folds the `username` columns of
`Actor`/`ActorAlias` the way their MySQL collation does (a per-class column
set, not a blanket `strtolower`), and `ConditionQuery` folds the same columns
for equality comparisons. `test_a_username_miss_is_two_point_lookups_and_no_scan`
asserts the exact read budget through the fake's `$reads` log.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Service/ActorRenameTest` | 46 | 162 |

Full suite after the fixes: 2424 tests, 4028 assertions.

## The 0.16.0 additions

Cross-posting, part B: the `ap_crosspost` durable queue, the Mastodon
post/edit/delete client methods, the deterministic content composer, the
`Service::publishActivity()` hook, the worker drain and the account-page
warning. No real Mastodon instance is exercised; the client runs against the
recorded Guzzle handler and the resolver is stubbed.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/CrosspostContentTest` | 9 | 15 |
| `Unit/Utils/CrosspostQueueTest` | 15 | 59 |
| `Unit/Utils/XpdoCrosspostStoreTest` | 4 | 15 |
| `Unit/Utils/MastodonStatusClientTest` | 15 | 54 |
| `Unit/Service/CrosspostServiceTest` | 15 | 58 |
| `Conformance/CrosspostSchemaTest` | 7 | 57 |

Full suite: 2589 tests, 4654 assertions (Unit 2479/4406, Conformance
110/248).

## The 0.16.1 additions

Cross-post queue retention: `CrosspostQueue::prune()` with the bounded
`XpdoCrosspostStore::pruneSent()` / `pruneDead()` deletes, the
`activitypub.crosspost_retention_days` (365), `activitypub.crosspost_dead_retention_days`
(30) and `activitypub.crosspost_prune_batch` (500) settings, and the
`crosspost_pruned` worker counter. The tests cover both windows, the
never-pruned `pending`/`failed` states, per-category `0` (keep forever), the
blank and non-positive fallbacks, the per-category batch bound, the exact
cutoff, the missing-table and query-error paths, and the documented
consequence: a pruned `sent` row makes the next local Update go `dead` with
`no_remote`.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/CrosspostQueueTest` | 28 | 112 |
| `Unit/Utils/XpdoCrosspostStoreTest` | 10 | 37 |
| `Unit/Service/ActorSoftDeleteTest` | 38 | 137 |

Full suite: 2608 tests, 4736 assertions (Unit 2498/4488, Conformance
110/248).

## The 0.15.0 additions

Linked external accounts, part A: the `ap_credential` table, the generated
`activitypub.secret_key` setting, the authenticated envelope, the Mastodon
verification client and the four self-service processors. No cross-posting
yet.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/SecretBoxTest` | 13 | 33 |
| `Unit/Utils/MastodonClientTest` | 50 | 126 |
| `Unit/Processors/CredentialProcessorsTest` | 16 | 82 |
| `Unit/Processors/CredentialExposureTest` | 4 | 89 |
| `Unit/Install/SecretInstallTest` | 8 | 18 |

`SecretBoxTest` covers the sodium round trip, the versioned envelope shape,
a fresh nonce per encryption, wrong-key and tampered-ciphertext rejection,
the missing/blank/wrong-length key (encrypt null plus a WARN, decrypt null),
garbage and unknown versions, and the AES-GCM fallback format built with
phpseclib against the same key.

`MastodonClientTest` covers the parsed account document, the exact request
options (10 s timeout, 3 s connect, no redirects, `http_errors` off), the
Bearer and Accept headers, the token staying out of the log, every status
classification (401/403, 404/422, 429 with numeric and HTTP-date
`Retry-After`, 5xx, unexpected 4xx), transport failures and broken or
oversized bodies, and the SSRF matrix: non-HTTPS, IP literals, localhost,
paths/queries/fragments, userinfo, ports, single labels, reserved names and
suffixes, every private/loopback/link-local/CGNAT/documentation/multicast
CIDR, a mixed public+private resolution, and an unresolvable host — all
asserted to make no request.

`CredentialProcessorsTest` covers the stored ciphertext (different from the
token and decrypting back), the meta document, the no-token responses, the
in-place re-link that keeps `createdon` and the enabled flag, the Get shape,
idempotent unlink, invalid-token and missing-key storage refusals, the
retry-after error, the persistence of the enabled toggle, the foreign-actor
refusal that changes nothing, the `activitypub_account` gate and the
no-actor refusal.

`CredentialExposureTest` compiles the actor grid SQL (no `ap_credential`,
no `secret`), asserts the grid row shape, scans `src/Processors` for any
credential table reference outside `Processors/Credential`, and pins the
linked-account summary's exact key set.

`SecretInstallTest` invokes the real `_build/scripts/secret.gpm.php` over
`InstallModx`: a fresh install creates 32 base64-decoded bytes with the
right namespace/area/xtype, a re-run and an upgrade preserve the value, an
empty value is filled, uninstall leaves the row (and creates none when
absent), and two installs generate different keys.

Full suite after these additions: 2520 tests, 4387 assertions (Unit 2421 /
4202, Conformance 99 / 185).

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
`Unit/Install/StatusPageTest` (the controller's script registration order,
the server-driven config blob and the lexicon). `Unit/Processors/GetListSqlTest`
now compiles the `Status` join of `Activity/GetList` and the `Status/GetList`
query.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Processors/StatusProcessorsTest` | 18 | 92 |
| `Unit/Install/StatusPageTest` | 33 | 39 |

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
(the menu entry, the controller bootstrap and gate, and the script
registration order).
`PermissionsTest` gained the account-controller gate; `PermissionGateTest`
turns `activitypub_account` off so its granular-permission denial matrix still
tests the granular gates.

| Class | Tests | Assertions |
| --- | --- | --- |
| `Unit/Utils/AccountStateTest` | 11 | 25 |
| `Unit/Processors/AccountProcessorsTest` | 20 | 46 |
| `Unit/Processors/AccountOwnershipTest` | 22 | 35 |
| `Unit/Install/AccountPageTest` | 27 | 37 |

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
| `Unit/Processors/QueueStatusTest` | 17 | 36 |
| `Unit/Service/ActorSoftDeleteTest` | 38 | 127 |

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
joined `actor_deletedon` column. PHPUnit covers the query half and the lexicon
(`activitypub.actor_pending_deletion`, `activitypub.actor_removed` and the
three `filter_showdeleted` keys); the grid-side rendering is a UI contract
verified by hand (see [the testing policy](#testing-policy)).
`Unit/Service/ActorSoftDeleteTest` also locks the public-surface decision: the
actor document, outbox, posts, collections and WebFinger keep serving until
the purge.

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

## The presentation sweep

A test-only sweep (no runtime change, no version bump) removed the assertions
that pinned UI presentation rather than a contract. The rule then was: an
assertion stays when breaking it means a user or a remote server observes a
bug; an assertion goes when it pins a widget choice, markup nesting, quoting
style, source formatting or an exact sentence. The later [JavaScript
sweep](#the-javascript-test-removal) removed the surviving source-string
assertions outright.

**Deleted**

- `Unit/Install/StatusPageTest::test_the_composer_is_a_plain_textarea` — the
  composer is an `Ext.ComponentMgr.isRegistered('modx-texteditor') ?
  'modx-texteditor' : 'textarea'` choice; pinning `textarea` and banning
  `modx-texteditor` forbade a supported editor.
- `Unit/Plugin/ResourceTabTest::test_the_hashtags_hint_is_a_static_desc_
  paragraph_above_the_field` — pinned the hint's DOM: a `<p>` desc block before
  the field. The hint now rides an `ext:qtip` on the field label; the key
  (`activitypub.resource.hashtags_desc`) is still covered.
- `Unit/Plugin/ResourceTabTest::test_no_css_is_registered` — "exactly zero
  CSS" is a UI choice; adding a stylesheet is harmless and no user-visible
  contract depends on the count. (The gating matrix still asserts no injection
  for the new/missing/tables-not-ready cases.)

**Loosened, then removed**

The JS-side assertions that this sweep had loosened (the tab/panel/combo
xtypes and `Ext.reg()` literals, the grid marker renderers, the composer
counter and handler regexes, the queue-banner hide guard, the payload no-op
submit, the account section/panel registration) no longer exist — the
[JavaScript sweep](#the-javascript-test-removal) deleted them rather than
regex-tolerating them. The lexicon keys they referenced stay covered by the
lexicon tests.

**Still in place (text, not source files)**

- `Unit/Conformance/GpmYamlElementsTest` 6a/6b (the README shows the snippet by
  its real name and no colon-named element) — docs text, but a copy-pasted
  colon call would not resolve.
- `Unit/Utils/SiteUrlTest` CLI help tests — the flags are a usage contract,
  the help lines are text.

The two lexicon *wording* tests (`ActorRenameProcessorTest::test_the_
confirmation_states_the_consequences` and
`ActorSoftDeleteTest::test_the_remove_confirmations_describe_the_soft_delete`)
were removed along with this sweep: copy is not a contract, so the strings
stay covered only by the lexicon key-existence tests.

## The JavaScript test removal

Binding rule: **no PHPUnit test reads a `.js` file.** The tests below opened a
manager asset and asserted on its source; each is deleted, not loosened. What
remained of a shared test is quoted.

| File | Deleted test(s) | Was asserting |
| --- | --- | --- |
| `Unit/Install/AccountPageTest` | `test_the_section_registers_the_page_component` | `Ext.extend(activitypub.page.Account, MODx.Component)` and `Ext.reg('activitypub-page-account')` in `sections/account.js` |
| | `test_the_panel_renders_the_page_component` | `Ext.reg('activitypub-panel-account')` in `widgets/account/panel.js` |
| | `test_the_js_calls_the_processor_by_fqcn` (8 provider rows) | each account processor FQCN and `class_exists` in review/panel/grids JS |
| | `test_the_review_box_checks_once_without_polling` | `afterrender → loadSummary`, no `setInterval`/`Ext.TaskManager` in `notifications.js` |
| | `test_the_review_box_encodes_dynamic_values` | `Ext.util.Format.htmlEncode` in `notifications.js` |
| `Unit/Install/StatusPageTest` | `test_the_panel_carries_the_posts_section` | the posts tab lexicon label and `activitypub-account-posts` xtype in `panel.js` |
| | `test_the_composer_has_the_audience_select` | audience combo registration, lexicon label and config reads in `posts.js` |
| | `test_the_counter_uses_the_config_provided_max_length` | `account.maxLength` / `this.maxLength` counter in `posts.js` |
| | `test_the_client_mirrors_the_server_validation` | `content.trim()`, length cap and the two error keys in `posts.js` |
| | `test_the_js_calls_the_processor_by_fqcn` (5 provider rows) | Create/Update/Delete/Get/GetList FQCNs and `class_exists` in `posts.js` |
| | `test_the_edit_and_delete_handlers_are_wired` | `editStatus`/`deleteStatus`/`loadStatus`, `editingId`, confirm box in `posts.js` |
| | `test_no_change_is_reported_without_claiming_an_update` | `object.changed === false` + unchanged key in `posts.js` |
| | `test_the_posts_js_does_not_poll` | no `setInterval`/`setTimeout`/`Ext.TaskManager` in `posts.js` |
| | `test_the_activity_grid_falls_back_to_the_status_excerpt` (2 provider rows) | `status_excerpt` column/renderer and title key in both activity grids |
| `Unit/Plugin/ResourceTabTest` | `test_the_tab_asset_defines_the_resource_activity_grid` | `activitypub-grid-resource-activity` in `tab.js` |
| | `test_the_tab_asset_calls_inbound_getlist` | `Inbound\GetList` FQCN literal in `tab.js` |
| | `test_the_tab_asset_registers_the_type_filter_combo` | `activitypub-combo-resource-activity-type` registration |
| | `test_the_tab_asset_handles_no_activity_empty_text` | `activitypub.resource.no_activity` literal |
| | `test_the_tab_asset_submits_the_exclude_in_a_hidden_input` | `name: 'activitypub_exclude'` in `tab.js` |
| | `test_the_tab_asset_shows_the_excluded_banner` | `activitypub.resource.excluded` literal |
| | `test_the_hashtags_field_keeps_its_form_name` | `name: 'activitypub_hashtags'` in `tab.js` |
| | `test_the_combo_empty_texts_stay_behind_hidden_name_inputs` | `hiddenName` for audience and type filter in `tab.js` |
| `Unit/Processors/QueueStatusTest` | `test_the_panel_renders_the_banner_above_the_tabs` | banner xtype before `modx-tabs` in `home/panel.js` |
| | `test_the_banner_calls_the_implemented_processor` | GetStatus FQCN in `home/banner.js` (the PHP half was `GetStatus::class` asserted against itself — a tautology) |
| | `test_the_banner_stays_hidden_when_the_queue_is_unavailable` | `status.queue`/`status.stale` guard around `hide()` in `banner.js` |
| | `test_the_banner_encodes_the_dynamic_values` | `htmlEncode` in `banner.js` |
| | `test_the_banner_is_checked_once_without_polling` | `afterrender` check, no interval/task manager in `banner.js` |
| `Unit/Processors/PayloadReadersTest` | `test_the_payload_window_exists` | `assertFileExists` on `payload/window.js` |
| | `test_the_grid_wires_the_menu_item` (3 provider rows) | GetPayload FQCN + `viewPayload` in the three grids |
| | `test_the_window_encodes_the_payload_text` | `htmlEncode` in `payload/window.js` |
| | `test_the_window_has_a_no_op_submit` | `submit: function (...) { return false; }` in `window.js` |
| `Unit/Service/ActorSoftDeleteTest` | `test_the_activity_grid_marks_pending_deletion` | `actor_deletedon` read and the two status keys in `activity/grid.js` |
| | `test_the_actor_grid_wires_the_show_deleted_filter` | `baseParams.showdeleted`, pager reset, combo registration, marker read in `actor/grid.js` |

**Kept** (they read PHP): `AccountPageTest::test_the_controller_loads_the_widgets_before_the_section`
(quoted below), `StatusPageTest::test_the_controller_loads_posts_between_grids_and_panel`,
`QueueStatusTest::test_the_banner_widget_is_loaded_before_the_home_panel`,
`PayloadReadersTest::test_the_window_loads_after_the_remote_grid` /
`test_the_window_loads_before_the_home_panel`, and
`ResourceTabTest::test_two_scripts_registered_with_the_lit_buster`.

```php
// AccountPageTest — the scripts Account.php registers, in order
$notifications = strpos($source, 'widgets/account/notifications.js');
$grids         = strpos($source, 'widgets/account/grids.js');
$posts         = strpos($source, 'widgets/account/posts.js');
$profile       = strpos($source, 'widgets/account/profile.js');
$credential    = strpos($source, 'widgets/account/credential.js');
$panel         = strpos($source, 'widgets/account/panel.js');
$section       = strpos($source, 'sections/account.js');
self::assertTrue(
    $notifications !== false && $grids !== false && $posts !== false
    && $profile !== false && $credential !== false && $panel !== false && $section !== false
    && $notifications < $grids && $grids < $posts && $posts < $profile
    && $profile < $credential && $credential < $panel && $panel < $section
);
```

**Now unguarded — smoke-test by hand after UI edits**

- every manager xtype/`Ext.reg()` registration (account page, panel, posts
  composer, status audience combo, resource tab, type filter combo, actor
  show-deleted combo);
- processor FQCN strings in `posts.js`, `notifications.js`, `profile.js`, `panel.js`, `grids.js`,
  the three payload grids and `tab.js` (a typo surfaces as a failing AJAX call
  in the manager, not in PHPUnit);
- the payload-view menu wiring (`viewPayload`), the payload window itself and
  its `htmlEncode` escaping;
- the composer's client-side validation/counter and the unchanged-status
  message;
- the edit/delete handlers and the delete confirmation;
- the no-polling design of the notification box and the queue banner;
- the queue banner's hide guard and load order inside the panel;
- the activity grids' `status_excerpt` fallback and soft-delete marker
  renderers, and the actor grid's show-deleted filter;
- the `activitypub_hashtags` / `activitypub_exclude` form names and the
  `hiddenName` combos the resource-tab POST depends on (the PHP side reads
  these POST keys, so a rename breaks saves without a failing test).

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

## Mutation spot-checks (0.14.0)

Five mutations were applied to `src/` one at a time and the 0.14.0 tests run
against each; every mutation was reverted before the final green run.

| Mutation | Killed by |
| --- | --- |
| write `ap_actor.username` before inserting the alias row, without the rollback | `ActorRenameTest::test_a_failed_alias_insert_changes_nothing` (the actor is renamed, the alias insert fails, no half-state protection) |
| `isTaken()` checks only `ap_actor`, not `ap_actor_alias` | 7 failures in `ActorRenameTest` (retired-name allocation, collision refusal, purge reservation) |
| `canonicalActorRedirect()` returns null | 12 failures in `ActorRenameRedirectTest` (the whole 301 matrix plus the inbox GET and the cache header) |
| drop `alsoKnownAs` from the actor document | 2 failures (`test_the_update_document_shape`, `test_the_queued_payload_is_the_new_document`) |
| purge `ap_actor_alias` rows with the actor | `ActorRenameTest::test_the_purge_keeps_the_alias_rows_reserved` |

## Mutation spot-checks (0.14.1)

Three mutations were applied to `src/` and the test fakes one at a time, with
`Unit/Service/ActorRenameTest` run against each; every mutation was reverted
before the final green run.

| Mutation | Killed by |
| --- | --- |
| `isTaken()` counts an own alias as taken again (blank the `$exceptActorId` exemption) | `test_an_actor_can_reclaim_a_name_it_retired`, `test_the_reclaim_exemption_covers_only_that_actors_aliases` |
| restore the `getIterator(Actor::class, [])` fallback in `current()` | `test_a_username_miss_is_two_point_lookups_and_no_scan` (the reads list gains a `getIterator`) |
| empty `FakeModx::CASE_INSENSITIVE` (a case-sensitive fake again) | `test_the_resolver_is_case_insensitive_on_both_sides` |

## Mutation spot-checks (0.16.1)

Four mutations were applied one at a time and the 0.16.1 tests run against
each; every mutation was reverted before the final green run.

| Mutation | Killed by |
| --- | --- |
| the state filter accepts both `sent` and `dead` (and the memory store ignores the state) | `CrosspostQueueTest::test_pending_and_failed_rows_are_never_pruned_whatever_their_age` (7 failures across the two stores) |
| the dead prune reuses the sent cutoff | `test_each_category_uses_its_own_cutoff`, `test_blank_retention_falls_back_to_the_documented_defaults` |
| the batch limit is ignored (`PHP_INT_MAX` passed to both deletes) | `test_the_batch_size_bounds_each_category_per_run`, `test_non_positive_batch_falls_back_to_the_default` |
| `0` is treated as a cutoff instead of "keep forever" (the `<= 0` guards removed) | `test_sent_retention_zero_keeps_sent_rows_while_dead_still_prunes`, `test_dead_retention_zero_keeps_dead_rows_while_sent_still_prunes` |

## Mutation spot-checks (0.16.0)

Five mutations were applied one at a time and the 0.16.0 tests run against
each; every mutation was reverted before the final green run.

| Mutation | Killed by |
| --- | --- |
| a duplicate Create returns the existing row id instead of `null` | `CrosspostQueueTest::test_a_duplicate_create_keeps_one_row` |
| map `followers` to `public` instead of `private` | `CrosspostContentTest::test_the_audience_map_is_public_unlisted_and_private` and `CrosspostServiceTest::test_a_status_create_posts_its_text_and_maps_the_audience_to_private` |
| truncate the whole `title + url` blob (clip the permalink) | `CrosspostContentTest::test_truncation_never_cuts_the_permalink` |
| drop the 401/403 credential invalidation | `CrosspostServiceTest::test_a_401_invalidates_the_credential_and_dead_letters_the_row` |
| let an Update without a remote id become pending | `CrosspostQueueTest::test_an_update_without_a_remote_id_goes_dead_with_the_reason` |

## Mutation spot-checks (0.15.0)

Four mutations were applied one at a time and the 0.15.0 tests run against
each; every mutation was reverted before the final green run.

| Mutation | Killed by |
| --- | --- |
| store the plaintext token (`set('secret', $token)`) | `CredentialProcessorsTest::test_a_valid_token_is_stored_as_ciphertext` and the re-link decrypt assertion |
| always `newObject()` on Link (no `(actor, service)` upsert) | `CredentialProcessorsTest::test_re_linking_replaces_the_single_row_and_keeps_the_enabled_flag` (2 rows) |
| add `secret` to the summary array | `CredentialProcessorsTest::test_get_never_returns_the_token_or_ciphertext`, the link-response assertion, and `CredentialExposureTest::test_the_linked_account_summary_has_no_secret_fields` |
| drop the resolved-address loop from the SSRF guard | 13 failures in `MastodonClientTest` (every private/CGNAT/loopback/mixed case) |
