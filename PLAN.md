# ActivityPub MODX Extra — Project Plan

> Written 2026-11-24 to survive session memory loss.
> Branch `main`, last commit `3d212e5` (2025-05-08), clean tree, version 0.0.1.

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
| **1. Discovery** | `OnPageNotFound` plugin (shipped via `gpm.yaml` `plugins:`) mapping `/.well-known/webfinger`, `/.well-known/nodeinfo`, `/.well-known/host-meta` into the Slim app |
| **2. Site actor bootstrap** (no connector) | Programmatic site-actor creation (install/first-run in the Service), `activitypub.attribution` system setting, per-user actor auto-creation on first publish |
| **3. Publish path** | Plugin on `OnDocFormSave`/publish → `Create/Update/Delete` activities; opt-out TV; inbox `Follow` → store follower (dedupe on actor+user), honor `manuallyApprovesFollowers`, reply with signed `Accept` (wires up `MessageSigner`); delivery pipeline: resolve follower inboxes (prefer `sharedInbox`), sign, POST, retry |
| **4. Consume path** | Persist inbound activities (schema addition — coordinate with Phase 3 addressing fields `to/cc`/`inReplyTo`); handle `Create` (replies), `Like`/`Announce` counters + collections, `Undo`/`Delete`; reject unverified signatures (401/403 instead of `200 success:false`), keyId-owner spoofing check, key caching; remote actor/object fetch w/ cache |
| **5. Manager UI** | `connector.php` + Create/Update/Remove processors, wire existing grids, moderation surfaces |
| **6. Polish** | Mentions/hashtags, moderation rules (blocks/allowlist), tests, install docs |
| **7. MODX 2.x compat** | Compatibility layer after 3.x works end to end (2.x legacy namespaces vs 3.x `MODX\Revolution`, `modx->services` registration differences in `bootstrap.php`) |

Phases 3 & 4 can run in parallel once 0–2 land.

## Route map (as built, all under base path `/activitypub`)

`GET /nodeinfo`, `GET /nodeinfo/2.0`, `GET /webfinger[/{params}]`,
`GET /authorize_interactions[/{params}]`, `ANY /inbox`, `ANY /users/{alias}/inbox`,
`GET /users/{alias}`, `GET /users/{alias}/outbox[/{params}]`, `.../followers[/{params}]`,
`.../following[/{params}]`, `.../posts[/{id}]`, `.../posts/{id}/activity`.
Config: `core/components/activitypub/config/routes.php`.

## Next action

Phase 1 is next — build the `OnPageNotFound` plugin shipped via `_build/gpm.yaml` `plugins:` that maps
`/.well-known/webfinger`, `/.well-known/nodeinfo`, and `/.well-known/host-meta` into the Slim app, plus
add a `## Progress log` section at the bottom of the plan recording: `2026-11-24 — Phase 0 complete:
composer requires fixed + vendor repaired (guzzle 7.17.0, psr/http-client 1.0.3), schema APUser→Actor +
unique ap_follower(actor,user) index + maps regenerated, dead code removed,
pagination/NodeInfo/content-type/@context/handleFollow fixed. Uncommitted.`
