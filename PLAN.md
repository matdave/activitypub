# ActivityPub MODX Extra — Project Plan

> Written 2026-11-24 to survive session memory loss.
> Branch `main`, last commit `3d212e5` (2025-05-08), clean tree, version 0.2.0.

## Goal

A MODX Revolution extra (`MatDave\ActivityPub`) that lets a MODX site **publish** and
**consume** ActivityPub data. Target **MODX 3.x first**; a MODX 2.x compatibility layer
comes only after the 3.x build works end to end.

## Decisions (agreed with matdave)

1. **Actor model: dual, functioning side by side.** A site actor always exists
   (owned by a designated "site user" setting, default user 1); per-user actors are
   supported per the existing `ap_actor.user` FK. No hard mode switch — an
   **attribution setting** `activitypub.attribution` controls who owns a published
   resource's activity:
   - `site` — everything attributed to the site actor (satisfies README's "single user mode")
   - `author` — attributed to the author's actor, skipped if none exists
   - `author_with_fallback` — author's actor when available, else the site actor
2. **Publish trigger: auto on publish.** Plugin on doc save/publish creates
   `Create/Update/Delete` activities; a TV opts resources out. (README's "ActivityPub
   tab" manual flow is deferred.)
3. **No connector / manager CRUD in the initial phases.** Actors are created
   programmatically (site-actor bootstrap + auto-create on first publish). The existing
   CMP Home page stays non-functional until the connector lands in Phase 5.
4. **Starting point: Phase 0 (hygiene).**
5. **MODX 3.x only until the federation loop works;** avoid gratuitous 3.x-only
   constructs in Phases 0–6 where free, then add the 2.x compat layer (Phase 7).

## Current state (audit findings, with paths)

All component code lives under `core/components/activitypub/` (PSR-4
`MatDave\ActivityPub\` → `src/`). Slim 4 + php-di standalone API at
`core/components/activitypub/public/index.php`, reached via shim
`assets/components/activitypub/index.php`, base path `/activitypub` (set in
`config/settings.php:14`). Manager CMP: `controllers/home.class.php` →
`src/Controllers/Home.php`, ExtJS grids in `assets/components/activitypub/js/mgr/`.
Build: GPM `_build/gpm.yaml` (+ `_build/scripts/lit.gpm.php` cache-bust setting).

### Exists and looks solid
- Slim API framework: `config/{bootstrap,middleware,routes,settings,dependencies}.php`,
  error handling (`src/Api/Middleware/ErrorHandler.php`, `src/Api/Exceptions/RestfulException.php`,
  `src/Api/Renderers/HttpExceptionRenderer.php`), casting/transformers under `src/Api/{TypeCast,Transformers}/`
- Read-side endpoints (`src/Api/Controllers/`): `ActivityStream/{Actor,Outbox,Followers,Following}.php`,
  `ActivityStream/Posts/{Post,Activity}.php`, `NodeInfo/{NodeInfo,Links}.php`, `WebFinger/Resource.php`
- HTTP signatures: verifier `src/Utils/Signatures/MessageVerifier.php` (wired into Inbox POST);
  signer `src/Utils/Signatures/MessageSigner.php` (**correct but never called — dead**)
- RSA keypairs per actor, lazy-generated via phpseclib3 in `src/Model/Actor.php:82-99`,
  stored in `ap_actor.privatekey/publickey`
- xPDO schema `schema/activitypub.mysql.schema.xml`: `ap_actor`, `ap_activity`, `ap_follower`
- GPM build pipeline; manager dashboard grids (read-only)

### Half-built / stubs
- **Inbox POST** `src/Api/Controllers/ActivityStream/Inbox.php`: `handleFollow()` stub
  (empty-criteria `getObject`, lines ~133-136), `handleUndo()` empty; no `Accept` reply,
  no follower rows, no approval flow; only Follow/Undo dispatched, everything else logged
- **Outbox** GET-only, resource-backed, always `to: [as#Public]`; no addressing persistence
- **Following endpoint**: hardcoded `totalItems: 0`; no outgoing-follow storage at all
- **`WebFinger/Subscribe.php`** (`/authorize_interactions`): logs and returns `[]`

### Entirely absent (the big gaps)
- **Write path**: nothing ever creates an `ap_activity` row — no plugin, no processors,
  `_build/gpm.yaml` `plugins:` is empty. Outbox is permanently empty.
- **Delivery**: no code POSTs to remote inboxes; `MessageSigner` orphaned; no shared-inbox,
  no retry/queue.
- **`.well-known`**: WebFinger/NodeInfo served only at `/activitypub/...`; nothing maps
  `/.well-known/webfinger|nodeinfo`.
- **Inbound activity storage/side effects**: no Create/Like/Announce/Delete/Update handling,
  no counters, no replies; `ap_follower` is never written.
- **Actor/manager CRUD**: only GetList processors (`src/Processors/{Actor,Activity}/GetList.php`);
  grids reference `activitypub.config.connectorUrl` but **no connector.php exists**.
- Tests, CI, install docs; `.well-known` rewrite config; moderation (none whatsoever).

### Known bugs / rot
- Composer: `Psr\Http\Client\ClientInterface` + Guzzle used in `Inbox.php` and
  `config/dependencies.php` but are **dev-only** — `--no-dev` install breaks Inbox.
- Local vendor broken: every file in `core/components/activitypub/vendor/matdave/modxpackage/`
  is **0 bytes**; log dir `core/components/activitypub/var/log/` (referenced in
  `config/settings.php:17`) doesn't exist; `assets/components/activitypub/css/mgr.css` empty.
- Schema: relations reference class `APUser` which doesn't exist (should be `Actor`);
  no unique index on `ap_follower(actor,user)`.
- `Followers.php:47-52`: next/prev hrefs point at `/following` and paging condition inverted;
  `Outbox.php:64` same inverted condition; outbox ordered ASC (oldest first, line 71).
- `NodeInfo.php:39-64`: `getCount()` + `groupby` miscounts active users.
- Content type: always `application/json` (`src/Api/Controllers/Restful.php:157-174`),
  never `application/activity+json`; bogus `@context` entry `http://activitypub.kr/api/v1`
  in `ActivityStream/Actor.php:27`.
- Dead code: `src/Utils/Signature.php` (superseded verifier w/ pasted config fragment in
  docblock ~lines 128-137), `src/Api/Middleware/Secure.php` (imported in `routes.php:19`,
  never used), `src/Api/Exceptions/ServiceException.php`, (note: `src/Api/Configuration.php` was audited as dead but is live DI wiring in `config/dependencies.php` — do not delete),
  stray imports in `Inbox.php` (`ActivityPhp\Server` line 5, `Aws\default_user_agent` line 16).
- README (`README.md`) is a design doc; many claims unimplemented (single-user mode, tab,
  likes/shares, replies, dispatch).

## Phases

| Phase | Work |
|---|---|
| **0. Hygiene** (DONE 2026-11-24) | Move `guzzlehttp/guzzle` + `psr/http-client` to `require` in `core/components/activitypub/composer.json`, re-vendor (fixes 0-byte files); create `var/log/`; schema fixes (`APUser`→`Actor`, unique index on `ap_follower(actor,user)`); remove dead code (`src/Utils/Signature.php`, `Secure` middleware, `ServiceException`, stray imports); fix pagination bugs (`Followers.php`, `Outbox.php`), outbox ordering DESC, NodeInfo distinct counts, emit `application/activity+json` on federation endpoints, drop bogus `@context`; make `handleFollow` not crash (full fix is Phase 3) |
| **1. Discovery** (DONE 2026-11-24) | `OnPageNotFound` plugin (shipped via `gpm.yaml` `plugins:`) mapping `/.well-known/webfinger`, `/.well-known/nodeinfo`, `/.well-known/host-meta` into the Slim app |
| **2. Site actor bootstrap** (no connector) | Programmatic site-actor creation (install/first-run in the Service), `activitypub.attribution` system setting, per-user actor auto-creation on first publish |
| **3. Publish path** (DONE 2026-11-24) | Plugin on `OnDocFormSave`/publish → `Create/Update/Delete` activities; opt-out TV; inbox `Follow` → store follower (dedupe on actor+user), honor `manuallyApprovesFollowers`, reply with signed `Accept` (wires up `MessageSigner`); delivery pipeline: resolve follower inboxes (prefer `sharedInbox`), sign, POST, retry |
| **4. Consume path** (4a+4b+4c DONE 2026-11-24) | Persist inbound activities (schema addition — coordinate with Phase 3 addressing fields `to/cc`/`inReplyTo`); handle `Create` (replies), `Like`/`Announce` counters + collections, `Undo`/`Delete`; reject unverified signatures (401/403 instead of `200 success:false`), keyId-owner spoofing check, key caching; remote actor/object fetch w/ cache |
| **5. Manager UI** (5a+5b DONE 2026-11-24) | `connector.php` + Create/Update/Remove processors, wire existing grids, moderation surfaces |
| **6. Polish** (6a+6b DONE 2026-11-25) | Mentions/hashtags, moderation rules (blocks/allowlist), tests, install docs |
| **7. MODX 2.x compat** | Compatibility layer after 3.x works end to end (2.x legacy namespaces vs 3.x `MODX\Revolution`, `modx->services` registration differences in `bootstrap.php`) |

Phases 3 & 4 can run in parallel once 0–2 land.

## Route map (as built, all under base path `/activitypub`)

`GET /nodeinfo`, `GET /nodeinfo/2.0`, `GET /webfinger[/{params}]`,
`GET /authorize_interactions[/{params}]`, `ANY /inbox`, `ANY /users/{alias}/inbox`,
`GET /users/{alias}`, `GET /users/{alias}/outbox[/{params}]`, `.../followers[/{params}]`,
`.../following[/{params}]`, `.../posts[/{id}]`, `.../posts/{id}/activity`.
Config: `core/components/activitypub/config/routes.php`.

## Next action

User validation on a live MODX 3 install (install transport, manager checklist, curl federation checks, end-to-end follow/post/like/reply with a real fediverse account) before Phase 7 (MODX 2.x compat layer).

## Progress log

- 2026-11-24 — Phase 0 complete: composer requires fixed + vendor repaired (guzzle 7.17.0, psr/http-client 1.0.3), schema APUser→Actor + unique ap_follower(actor,user) index + maps regenerated, dead code removed, pagination/NodeInfo/content-type/@context/handleFollow fixed. committed by user as d6699d4.
- 2026-11-24 — Phase 1 complete: OnPageNotFound plugin (elements/plugins/ActivityPub.php) mapping /.well-known/webfinger, /.well-known/nodeinfo, /.well-known/host-meta into the Slim app + /activitypub/* pass-through; new WebFinger HostMeta controller + GET /host-meta route (XRD, application/xrd+xml); plugin+event shipped via _build/gpm.yaml plugins key. Uncommitted. Follow-ups noted: front controller double-bootstraps modX per hit (future: reuse running instance); base path /activitypub duplicated in plugin (future: activitypub.base_path setting); host-meta template hardcodes https.
- 2026-11-24 — Phase 2 complete: site actor bootstrap — Service.ensureSiteActor()/ensureUserActor()/getAttribution() (idempotent via unique user FK, slugified usernames with collision suffixing), ensureSiteActor() wired into bootstrap.php (null-safe, try/catch); new settings activitypub.attribution (default site) + activitypub.site_user (default 1) in gpm.yaml systemSettings + lexicon. Uncommitted (with Phases 1 and 3).
- 2026-11-24 — Phase 3 complete (3a+3b): ap_activity +to/cc/inReplyTo + maps regenerated; shared ActivityBuilder single-sources activity+object JSON (Outbox, Posts/Activity, Posts/Post all refactored onto it); publish plugin OnDocFormSave/OnDocFormDelete creates Create/Update/Delete rows (Note object, Tombstone for Delete) attributed via activitypub.attribution, activitypubExclude TV opt-out, delivery attached post-save; src/Utils/Delivery.php signs (MessageSigner un-orphaned) + POSTs with sharedInbox dedupe and 5s budget; inbox Follow stores follower + signed Accept, Undo/Follow unfollows. Harness: 68+99 checks incl. sign-verify round-trip. Uncommitted (with Phases 1–2); recommend single commit covering phases 1–3. Known follow-ups: tree Publish/Unpublish processors fire OnDocPublished/OnDocUnPublished (not OnDocFormSave) so tree publish doesn't federate yet; Update row on every manager save; TV ships unattached (installer must attach activitypubExclude to templates).
- 2026-11-24 — Phase 4a complete (consume path): new `ap_inbound` table (actor/type/remoteid/target/resource/payload/createdon, indexes actor, type_target, resource, remoteid) + model/maps regenerated via real xPDO parseSchema; new `src/Utils/TargetResolver.php` resolves `{owner}/posts/{id}[/activity]` to the ap_activity row + modResource; inbox stores Create/Like/Announce with raw payload, deduped on remoteid or actor+type+target; Undo Like/Announce removes the stored row; Delete removes a remote actor's follower+inbound rows (self-delete only, never the local actor) or the retracted rows of a remote post; signature enforcement 401 (missing/unverifiable key, failed verification) and 403 (keyId owner ≠ activity actor) with the {success:false} body kept for clients; MessageVerifier caches key docs (TTL 3600) and Delivery caches remote actor docs (TTL 300) in the `activitypub` MODX cache provider; GET /inbox and /users/{alias}/inbox return a paged OrderedCollection of compact stored activities. Uncommitted. Follow-ups: owner/base-path formula still duplicated (Inbox, Delivery, plugin, TargetResolver); Follow activities are stored in ap_follower only, so they do not appear in the inbox collection yet; 401/403 bodies are rendered inline (not via the error middleware) to keep the {success:false} shape.
- 2026-11-24 — Phase 4b complete: replies/likes/shares collection endpoints (GET /users/{alias}/posts/{id}/{replies|likes|shares}) over ap_inbound; canonical local post URI defined once in ActivityBuilder::postUri() ({site}{base}/users/{user}/posts/{ap_activity.id}) with alias forms (/activity, trailing slash, /replies, /likes, /shares) resolved by TargetResolver; Note object gains replies/likes/shares Collection IRIs with totalItems from ONE grouped query per page (InboundCounts); Outbox primes counts for the whole page. Harnesses: 33+81+110+133+89 checks all green. Known follow-ups: post id not yet stable across edits (Update rows get a new activity id → new object id), inbound target stored verbatim (remotes interacting with object.url not counted), outbound Like/Announce publishing missing, harnesses still live only in /tmp/opencode (Phase 4c moves them into the repo).
- 2026-11-24 — Phase 4c complete: interoperability + harness preservation — canonical post URI now resource-stable (earliest Create row per (resource, actor); Update/Delete rows carry that object.id so remote servers keep one object and its likes), inbound targets normalized to canonical URIs at storage time (permalink/alias forms count), batched one-query-per-page canonical-id map; all 6 harnesses moved from /tmp/opencode into core/components/activitypub/tests/ with path-independent autoloads + README (33+81+110+133+89+59 = 505 checks green). One harness assertion deliberately changed (4b page-query count 3→4 for the new canonical query). Known limitation: likes stored before 4c with alias targets and null resource can't be recounted (read-side only, no migration).
- 2026-11-24 — Phase 5a complete: manager CRUD processors — Actor Create (username slug+suffix, idempotent per user, keys unset), UpdateFromGrid (only type/fullname/profile/icon/manuallyApprovesFollowers; user/username changes ignored), Remove (cascades followers + activities), RemoveMultiple; Follower GetList/UpdateFromGrid (approval toggle)/Remove/RemoveMultiple; Inbound GetList (payload stripped, resource title joined)/Remove/RemoveMultiple; Activity Remove/RemoveMultiple; User combo GetList (users without an actor); ~40 lexicon strings; security fix — Actor GetList no longer leaks joined user_password/cachepwd/remote_key/remote_data. Connector decision: MODX 3 core connector serves namespaced processors natively (runProcessor → isProcessorClass) — NO assets connector.php needed. Harness: 163 new checks (668 total green). Follow-ups: follower approval does not federate an Accept (Phase 5b/6); no Inbound payload viewer (needs Inbound\Get processor); actor removal deletes outbox history by design.
- 2026-11-25 — Phase 5b complete: ExtJS manager wiring — Home panel is a four-tab manager (Actors / Followers / Inbound / Activities); actor create window (remote user combo listing only actor-less users, type combo, approval checkbox), inline + window editing with save_action Actor\UpdateFromGrid, remove/remove-selected context menus; follower grid with actor filter combo + search, inline and context approve/unapprove via Follower\UpdateFromGrid; inbound grid (type/actor/target/resource title, no payload); activity grid read-only with removal; minimal CSS; new widget files (actor/window.js, follower/grid.js, inbound/grid.js) registered in Home.php. node --check green on all 9 JS files; all 16 action strings match the 5a processor table. Manual test checklist in the 5b report; manager UI not yet exercised against a live MODX install.
- 2026-11-25 — Phase 6 complete (6a+6b): 6a — Accept federated on manual follower approval (Service::acceptFollower, falsy→truthy transition only, exact 3b Accept shape, Service::setDelivery test seam); tree OnDocPublished/OnDocUnPublished federation with per-request dedupe marker (form-save + tree-publish in one request = one row); activitypub.base_path (Service::normalizeBasePath; env mirror ACTIVITYPUB_BASE_PATH for the Slim boot) + activitypub.blocklist settings; version 0.1.0; README rewritten to reality. 6b — Utils/Mentions.php (@user@domain via cached WebFinger, local actors, Mastodon markup, cc addressing, email/URL/attribute-safe regex), Utils/Blocklist.php (exact + dot-suffix host match), inbox 403 for blocked actors before any HTTP, delivery skips blocked recipients. Harnesses: 881 checks green (33+81+110+133+89+59+181+69+126). Remaining: outbound Like/Announce publishing, Inbound payload viewer, base_path single-sourcing in Delivery/Inbox, moderation beyond blocklist.
- 2026-11-25 — Hotfix (live-install feedback): install-time noise — ensureSiteActor() ran before the table resolver created ap_actor (xPDO silent mode logged per-request errors). Added Service::tableExists() pre-flight (memoized, direct PDO, silent) guarding ensureActorForUser() and the publish plugin's activity writes; they now no-op quietly until tables exist.
- 2026-11-25 — Hotfix (live-install feedback #2): manager /?a=home&namespace=activitypub showed "No action specified!" — root cause: controllers/home.class.php used the MODX 2.x convention of returning the controller FQCN, but MODX 3.1.2 discards the included file's return value and requires a global class named {ucfirst(namespace)}{action}ManagerController (modManagerResponse.php:249-289), so resolution threw NotFoundException ("action_err_ns"). Fix: home.class.php now defines global ActivityPubHomeManagerController extending the namespaced Home (sibling cspect/mndpayment pattern). Correct URL: manager/?a=home&namespace=activitypub (unchanged — URL was already correct).
- 2026-11-25 — Phase 6.5 complete: backfill — Utils/Backfill.php engine (published/deleted filter, context filter, start_id/limit cursor resume, TV opt-out honoured, attribution-aware, idempotent skip-existing, dry-run, optional delivery), snippet element activitypub:backfill (cron-friendly), cli/backfill.php for SSH runs; activity-row creation + owner-URI formula extracted so the publish plugin and backfill share one implementation.
- 2026-11-25 — Fix (live-install feedback #3): element names may not contain colons — the backfill snippet was registered as activitypub:backfill, which breaks MODX's element-call parsing (root cause: modParser::realname() truncates the element name at the first ':' — vendor/modx/revolution/core/src/Revolution/modParser.php:599-610). Renamed to activitypubBackfill; added an automated no-colon guard over gpm.yaml element names; documented the camelCase convention.
- 2026-11-25 — Fix (live-install feedback #4): backfill cc'd followers of http://localhost — root cause: MODX derives the site_url from the incoming request (core/docs/config.inc.tpl:66-80) and a CLI run has no request, so the base fell back to the install-time http://localhost. Added --site-url=/site_url in-memory override (non-persisted), placeholder-host guard in the shared row creation (no bogus followers cc; delivery skipped), --repair-cc/repair_cc to fix already-written rows, effective-site_url reporting in CLI + snippet summary.
- 2026-11-25 — Fix: backfill snippet properties (site_url, allow_placeholder, repair_cc) declared in the gpm.yaml snippets entry so they appear in the snippet editor.
- 2026-11-25 — Docs restructured: README tightened to a landing page; bulk documentation moved into a Docusaurus site (docs/ content + website/ scaffolding, Docusaurus v3, build-only CI) with pages: intro, installation, configuration, publishing, backfill, federation, consuming, manager, development, roadmap.
- 2026-11-30 — Versioning policy adopted (matdave): 0.x while testing; feature → minor+1, fix → patch+1, one bump per change, version lives in gpm.yaml + Service::VERSION and must always match. Tree aligned to 0.2.0 (retroactive: backfill = the feature since 0.1.0; fixes folded in). Pending gpm.yaml plugins/tvs conformance fix will land as 0.2.1.
- 2026-11-30 — Fix (gpm.yaml conformance): audited plugins/tvs against the real GPM 3.x classes — no keys were silently ignored (plugins.events strings are normalized by Parser::getPlugins() to {name:…} → all 5 events install as modPluginEvent rows; tvs caption/defaultValue/inputOptionValues/type are declared TemplateVar part keys; full-file sweep clean) so no shape change was needed (validated against the local GPM 3.x source at ~/GIT/theboxer/gpm). Version 0.2.1 per the versioning policy (fix → patch+1).
- 2026-11-30 — Feature: per-template publish filter — new activitypub.templates setting (empty = all; positive list = allowlist; any negative = exclusion mode with ignored positives + one-time warning; template 0 supported), shared Service gate wired into the publish plugin and the backfill engine (new skipped_template counter); Create/Update gated, retraction (Delete) never gated. Version 0.3.0 (feature → minor+1).
- 2026-11-30 — Feature (part 1 of 2): ActivityPub resource tab — OnDocFormPrerender-injected tab (mediascanner house pattern) gated to federating resources; activitypubAudience TV (public/unlisted/followers) + activitypubHashtags TV persisted from the tab via setTVValue in OnDocFormSave; audience drives to/cc + the public flag (followers-only = public 0, hidden from the public outbox, still delivered); hashtags merged with content-parsed tags at read time; placeholder-base rules respected on all audience branches. Version 0.4.0. Part 2 (post-activity viewer) follows.
- 2026-11-30 — Feature (part 2 of 2): ActivityPub resource tab post-activity viewer — Inbound\GetList processor supports resource filtering via $dynamicFilter; tab.js embeds interactions grid (replies, likes, announces/shares) scoped to the resource with live summary counts bar, activity type filter combo, debounced search, pagination, and empty state; docs updated in manager.md and publishing.md. Version 0.4.0.
