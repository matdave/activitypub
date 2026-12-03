---
title: Development
description: Repo layout, the test harnesses, the GPM build, the element-naming convention, the versioning policy and how to contribute.
sidebar_position: 9
---

# Development

## Repo layout

```
/_build/gpm.yaml                       the GPM package definition (elements, settings, tables)
/_build/scripts/migrate.gpm.php        upgrade migration (scriptsBefore): carries the pre-0.6.0 TVs into ap_resource, then removes them
/_build/scripts/lit.gpm.php            build hook (scriptsAfter): cache-busts the activitypub.lit setting
/core/components/activitypub/          the component proper
    bootstrap.php                      registers the activitypub service in the MODX container
    public/index.php                   the Slim 4 API front controller
    assets shim                        assets/components/activitypub/index.php
    config/                            Slim routes, DI, settings (base path mirror)
    elements/plugins/ActivityPub.php   the plugin (discovery + publish events)
    elements/snippets/backfill.php     the activitypubBackfill snippet
    lexicon/en/                        strings + setting descriptions
    schema/activitypub.mysql.schema.xml  ap_actor / ap_activity / ap_follower / ap_inbound / ap_outbound / ap_resource
    src/Api/Controllers/               federation endpoints (ActivityStream, NodeInfo, WebFinger)
    src/Processors/                    manager CRUD processors
    src/Utils/                         ActivityBuilder, Delivery, Backfill, Mentions, Blocklist, signatures
    src/Service.php                    attribution, actor bootstrap, the one owner-URI formula, per-resource state, delivery seam
    tests/                             the check harnesses
/assets/components/activitypub/        manager CSS + ExtJS widgets
/docs/                                 this documentation (Docusaurus content — plain Markdown)
/website/                              the Docusaurus site scaffolding that renders docs/
```

`docs/` and `website/` are documentation only — the GPM build packages `_build/`, `core/` and `assets/`, so the docs never ship in the transport and the `docs/` folder is not a MODX component folder.

## The test harnesses

`core/components/activitypub/tests/` holds self-contained check harnesses — plain PHP scripts, not a PHPUnit suite. Each boots a fake `modX` (in-memory rows, a mocked Guzzle client, real RSA keys), asserts behaviour with a `check()` helper and exits `0` on green. Nothing needs a database, a MODX install or a network. `tests/README.md` describes the stubbing approach and the helper scripts.

Run one from the repository root:

```sh
php core/components/activitypub/tests/ap_phase4b_test.php
```

| Harness | Checks | Covers |
| --- | --- | --- |
| `ap_phase2_test.php` | 33 | The actor document and WebFinger JSON. |
| `ap_phase3_test.php` | 85 | The `ActivityBuilder` equivalence and the publish plugin (Create/Update/Delete rows, attribution modes, missing-table edge case, the ap_resource opt-out with the lazy TV migration). |
| `ap_phase3b_test.php` | 110 | The delivery pipeline, inbox Follow/Accept and Undo, the plugin seam. |
| `ap_phase4a_test.php` | 133 | Inbox storage: the 401/403 signature matrix, inbound rows, dedupe, undo, inbox GET collections. |
| `ap_phase4b_test.php` | 89 | The replies/likes/shares collections, counts, canonical post URI, alias resolution, the per-page query budget (five queries since 0.6.0: count, page, grouped counts, canonical ids, ap_resource tags). |
| `ap_phase4c_test.php` | 59 | The stable object id across edits, tombstone ids, inbound target normalization. |
| `ap_phase5a_test.php` | 182 | The manager CRUD processors, security of the actor list, lexicon strings. |
| `ap_phase6a_test.php` | 77 | `normalizeBasePath`, manual-approval Accept, tree publish events, the per-request dedupe composed with the no-op suppression, the TV opt-out migrating into ap_resource and the tab un-including it. |
| `ap_phase6b_test.php` | 126 | Mentions/hashtags parsing and the blocklist enforcement (inbox 403, delivery skips). |
| `ap_phase65_test.php` | 95 | The backfill engine: selection, cursor, dry run, attribution branches, the ap_resource opt-out (with the lazy TV migration), delivery, snippet element. |
| `ap_phase65b_test.php` | 105 | The `site_url` story: the override, the placeholder guard, the `--repair-cc` pass. |
| `ap_hotfix_test.php` | 37 | The `tableExists()` pre-install guard (silent no-ops before the tables exist). |
| `ap_hotfix_manager_test.php` | 11 | The manager controller class-name resolution (the "No action specified!" fix). |
| `ap_element_naming_test.php` | 23 | The element-naming convention enforced over `_build/gpm.yaml` (see [below](#element-naming-convention)), the no-TVs build and the migration script shipping. |
| `ap_template_filter_test.php` | 95 | The per-template publish filter: the `Service::templateAllowed()` gate (allowlist, exclusion with template `0`, empty, mixed lists and invalid entries with one warning per problem, memoized per request), the plugin parity (a filtered `Create`/`Update` skips silently, a retraction is never gated) and the backfill parity (`skipped_template`, dry run, `include_excluded` governs the opt-out only, the identical-row proof for allowed templates). |
| `ap_resource_tab_test.php` | 128 | The resource tab over `ap_resource`: the `OnDocFormPrerender` gating matrix (an excluded resource KEEPS its tab) and the injected artifacts, the tab POST persisting audience/hashtags/exclude into the row, the exclude checkbox round trip, the pre-migration TV fallback in the config JSON, the missing-table install (one warning, the posted audience still applies), the drafts, the audience addressing matrix of `Service::audienceFor()`/`createActivityRow()` with the placeholder branches, the backfill public default, the builder's ap_resource hashtag merge (deduped, byte-identical on an empty row, one query per page), the Outbox excluding `public=0` rows and the gpm.yaml no-TV/table/migration/version conformance. |
| `ap_outbound_test.php` | 110 | The outbound `Like`/`Announce` (the manager's Remote tab): `Service::sendLike()`/`sendAnnounce()`/`sendUndo()` — the exact activity JSON with the deterministic md5 ids, the signature round-trip, the fetched document's own id as the canonical object URI, the Announce to/cc fanout (remote inbox + approved followers, no `Public`), the Undo re-embedding the stored payload verbatim and freeing the object — the refusal matrix (duplicate, blocklist before any HTTP, placeholder base, tables not ready, unreachable remote, failed delivery keeps the row), `Utils/RemoteObject` (cache under `objects/`, the canonical id/`attributedTo` helpers, `null` for non-AP documents, 404s, invalid JSON and transport errors) and the real `/users/{alias}/liked` `OrderedCollection` with paging, plus the lexicon/gpm.yaml conformance. |
| `ap_params_test.php` | 37 | The parameter resolution of `Restful::getParams()`: query parameters are also parsed out of the raw request URI, so a host that drops the query string before PHP (a rewrite without QSA) cannot hide `?page` or `?resource` from the API — the merge order (defaults < URI query < `$_GET` < the `{params}` path segment) with `$_GET` still winning when both sources exist and path segments overriding both, unchanged limits and casts on the URI-derived values, the Outbox page branch served from the URI query alone (byte-identical with `$_GET` populated too) and the WebFinger `resource` resolving without the 400, the empty-resource 400 and the unknown-actor 404 intact — plus the CGI query restore of the front controller (`Utils\RequestEnvironment::restoreQueryString()`, called from `config/bootstrap.php`): `modX::protect()` html-encodes `$_SERVER['QUERY_STRING']` on every modX instantiation (once in the manager boot, again in the app's own modX), so the rebuilt FURL query parses as keys like `amp;page` — the helper copies the request URI's query verbatim (single- and double-encoded variants; a request URI without a query leaves the superglobal alone; the encoded copy is replaced, never decoded) and the real slim/psr7 stack (`UriFactory::createFromGlobals` + a real `Request`) parses clean `page`/`activitypub_debug` keys for both encoding levels, which `getQueryParams()` and `getParams()` page on — plus the structural guard that the DI modX factory calls `getRequest()` after `initialize()` (the API never runs `handleRequest()`, so `modX::$request` stays null — the outbox page branch's `makeUrl()` is the first request-aware internal, hence the `getParameters()`-on-null 500) — plus the neutral front-end pair (`Utils\FederationRequest`/`FederationResponse`, wired onto the DI modX after `getRequest()`): the API renders site content through the full MODX parser, so site snippets get a headerless request and a response that writes no page cache and turns redirects into no-ops (the mediascanner pattern, minus its OnWebPagePrerender/cache registration — this extra never writes the MODX page cache from the API). |
| `ap_suppression_test.php` | 36 | The no-op Update suppression: the same-hash save writes no row and delivers nothing, a changed input (title, content, permalink/alias, audience, hashtags, sensitive) federates the Update, the `editedon` bump alone never does, the pre-0.6.0 NULL-hash rows cannot match (the first save after the upgrade federates one Update and stores the hash), Create and Delete are never suppressed (the Delete carries no hash, and it removes the resource's ap_resource row), the newest row decides, the suppression composes with the per-request dedupe marker, and the signature derives from the inputs with the volatile timestamps never leaking. |
| `ap_basesource_test.php` | 38 | The single owner-URI formula: `Service::ownerUriFor()`/`usernameFromOwnerUri()` in both directions (default base, changed base, subdirectory site, the strict-rejection matrix — other base, other host, other scheme, port mismatch, trailing path, bare alias, garbage), the Delivery keyIds and the inbox owner derivation following a changed `activitypub.base_path` from both contexts, TargetResolver routing through the setting, and the `ACTIVITYPUB_BASE_PATH` env mirror staying the Slim route boot only. |
| `ap_migration_test.php` | 62 | The 0.6.0 migration out of the template variables: `Service::migrateResourceTvs()` (the TV values authoritative, sanitized hashtags, garbage audience = default, existing rows untouched, the dry run naming the would-be values without writing, a broken TV read = failed), the bulk `migrateAllResourceTvs()` (summary counters, dry run, a failing resource counted without aborting, the missing table error) and the `_build/scripts/migrate.gpm.php` vehicle (fresh-install and uninstall no-ops, migrate-then-remove on upgrade, idempotent re-run, a failing pass keeping the template variables, the ap_resource table created when missing, and a throwing pass logging one error). |
| `ap_packing_test.php` | 26 | The GPM script packing over `_build/scripts/*.gpm.php`, mirroring the patched pipeline of GPM PR #189 — `getGPMScriptContent()`'s extraction regex now carries the `(*ANYCRLF)` modifier, so `use` lines hoist to the packed header from CRLF scripts too. The per-script checks are pipeline-neutral: whatever a script imports is asserted hoisted to the header, and no `use` statement survives outside the header (a closure capture in the body is legal, token-counted), so a script MAY carry `use` — with the pack lint-green, the script embedded verbatim and both packed and standalone lint included. The synthetic CRLF regression fixture (two top-level imports + a closure `use ($modx)` capture) pins the patched behavior — both imports hoisted, the capture preserved, the pack lint-green — with the pre-#189 regex kept as the documented contrast (it extracts none of the CRLF imports; that old failure — `ParseError: unexpected token "use"` inside the wrapper — aborted the 0.6.0 transport install, and pre-#189 builders still fatal on CRLF+`use` scripts, while the three FQCN repo scripts carry no `use` and stay safe under both pipelines). |

Run them all before submitting changes; a change to a builder field is caught byte for byte, since several harnesses assert exact JSON.

## The GPM build

`_build/gpm.yaml` defines the package: the menu, the plugin with its events, the snippet, the system settings and the database tables. There are **no template variables** since 0.6.0 — the per-resource state lives in the `ap_resource` table and the manager tab. `build.scriptsBefore` runs `_build/scripts/migrate.gpm.php`, the upgrade migration that carries the pre-0.6.0 template-variable values into `ap_resource` rows and then removes the three template variables (see [Installation → Upgrading](./installation.md#upgrading) for the semantics). `build.scriptsAfter` runs `_build/scripts/lit.gpm.php`, which writes the `activitypub.lit` setting on install (a cache-bust marker for the manager assets). The transport packages `_build/`, `core/` and `assets/` — nothing else.

## Versioning

The extra is in testing, so the major version stays `0`. Every change bumps the version when it lands — one bump per change:

- a **feature** bumps the minor version and resets the patch to `0` (`0.2.0` → `0.3.0`),
- a **fix** bumps the patch version (`0.2.0` → `0.2.1`).

The version lives in exactly two code locations, and they must always match:

- the `version:` field of `_build/gpm.yaml`,
- the `VERSION` constant in `core/components/activitypub/src/Service.php`.

Update both in the same change.

## Element naming convention

Element names **must** be camelCase or PascalCase and **must not contain a colon or an at-sign**. The shipped elements are `activitypubBackfill` (snippet) and `ActivityPub` (plugin); the menu text is `activitypub`.

Why: MODX owns those characters. The parser splits an element call on the first `:` and keeps only what comes before it (`modParser::realname()`, `core/src/Revolution/modParser.php:599-610`), because the colon separates the element from its output filter and property set (`[[ElementName@PropertySetName:FilterCommand=...]]`, `modElement::getPropertySet()`, `core/src/Revolution/modElement.php:725-752`). A snippet registered under a colon name is therefore unreachable: a call to `activitypub:backfill` looks up a snippet named `activitypub`, finds nothing and prints the raw tag back. The same truncation applies to `runSnippet()` and to every other parser-based call, and an `@` is truncated the same way.

`ap_element_naming_test.php` parses `_build/gpm.yaml`, prints the element inventory and fails when a name carries a `:` or an `@` — the convention is checked on every harness run, together with the consistency of the snippet name across the README, the docs and the lexicon.

## Adding a processor

Manager processors are namespaced classes under `src/Processors/` — the MODX 3 core connector serves them natively through `runProcessor()`, no `assets/components/activitypub/connector.php` is needed:

1. create `src/Processors/<Entity>/<Action>.php` extending `MODX\Revolution\Processors\Model\…` (see `Actor/Create.php`, `Inbound/Remove.php` for the patterns),
2. guard it: `checkPermissions()` must require a logged-in manager user (every shipped processor does),
3. set `languageTopics = ['activitypub']` and add the lexicon strings to `lexicon/en/default.inc.php`,
4. strip anything sensitive in `prepareRow()` (the inbound processor drops the raw payload; the actor processor drops key material and joined user columns),
5. register the action in the grid JS under `assets/components/activitypub/js/mgr/widgets/` if it needs a UI,
6. extend or add a harness — the processors are exercised with real base classes and a fake `modX`.

## Contributing

There is no `CONTRIBUTING.md` yet; the working loop is:

1. fork the repository and branch,
2. make the change, keeping the element names colon-free (the harness enforces it),
3. run all twenty-two harnesses — they must stay green,
4. bump the version in `_build/gpm.yaml` and `Service::VERSION` (see [Versioning](#versioning)),
5. build the transport from the GPM config and install it on a MODX 3 test site,
6. open a pull request describing the behaviour change and the harness coverage.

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
