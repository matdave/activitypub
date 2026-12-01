---
title: Development
description: Repo layout, the test harnesses, the GPM build, the element-naming convention, the versioning policy and how to contribute.
sidebar_position: 9
---

# Development

## Repo layout

```
/_build/gpm.yaml                       the GPM package definition (elements, settings, tables)
/_build/scripts/lit.gpm.php            build hook: cache-busts the activitypub.lit setting
/core/components/activitypub/          the component proper
    bootstrap.php                      registers the activitypub service in the MODX container
    public/index.php                   the Slim 4 API front controller
    assets shim                        assets/components/activitypub/index.php
    config/                            Slim routes, DI, settings (base path mirror)
    elements/plugins/ActivityPub.php   the plugin (discovery + publish events)
    elements/snippets/backfill.php     the activitypubBackfill snippet
    lexicon/en/                        strings + setting descriptions
    schema/activitypub.mysql.schema.xml  ap_actor / ap_activity / ap_follower / ap_inbound
    src/Api/Controllers/               federation endpoints (ActivityStream, NodeInfo, WebFinger)
    src/Processors/                    manager CRUD processors
    src/Utils/                         ActivityBuilder, Delivery, Backfill, Mentions, Blocklist, signatures
    src/Service.php                    attribution, actor bootstrap, owner URIs, delivery seam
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
| `ap_phase3_test.php` | 81 | The `ActivityBuilder` equivalence and the publish plugin (Create/Update/Delete rows, attribution modes, missing-table edge case). |
| `ap_phase3b_test.php` | 110 | The delivery pipeline, inbox Follow/Accept and Undo, the plugin seam. |
| `ap_phase4a_test.php` | 133 | Inbox storage: the 401/403 signature matrix, inbound rows, dedupe, undo, inbox GET collections. |
| `ap_phase4b_test.php` | 89 | The replies/likes/shares collections, counts, canonical post URI, alias resolution, one-grouped-query-per-page. |
| `ap_phase4c_test.php` | 59 | The stable object id across edits, tombstone ids, inbound target normalization. |
| `ap_phase5a_test.php` | 181 | The manager CRUD processors, security of the actor list, lexicon strings. |
| `ap_phase6a_test.php` | 69 | `normalizeBasePath`, manual-approval Accept, tree publish events and the per-request dedupe. |
| `ap_phase6b_test.php` | 126 | Mentions/hashtags parsing and the blocklist enforcement (inbox 403, delivery skips). |
| `ap_phase65_test.php` | 93 | The backfill engine: selection, cursor, dry run, attribution branches, delivery, snippet element. |
| `ap_phase65b_test.php` | 105 | The `site_url` story: the override, the placeholder guard, the `--repair-cc` pass. |
| `ap_hotfix_test.php` | 37 | The `tableExists()` pre-install guard (silent no-ops before the tables exist). |
| `ap_hotfix_manager_test.php` | 11 | The manager controller class-name resolution (the "No action specified!" fix). |
| `ap_element_naming_test.php` | 22 | The element-naming convention enforced over `_build/gpm.yaml` (see [below](#element-naming-convention)). |
| `ap_template_filter_test.php` | 95 | The per-template publish filter: the `Service::templateAllowed()` gate (allowlist, exclusion with template `0`, empty, mixed lists and invalid entries with one warning per problem, memoized per request), the plugin parity (a filtered `Create`/`Update` skips silently, a retraction is never gated) and the backfill parity (`skipped_template`, dry run, `include_excluded` stays TV-only, the identical-row proof for allowed templates). |
| `ap_resource_tab_test.php` | 107 | The resource tab (part 1): the `OnDocFormPrerender` gating matrix and the injected artifacts (scripts with the `?lit` buster, the config JSON, the tab skeleton), the save-side audience/hashtags persistence (the fallback chain post > TV > public, the sanitized hashtags, one warning per request on a TV-missing install, drafts persist without a row, excluded resources persist nothing), the audience addressing matrix of `Service::audienceFor()`/`createActivityRow()` with the placeholder branches, the backfill public default, the builder's hashtags TV merge (deduped, byte-identical on an empty TV), the Outbox excluding `public=0` rows and the gpm.yaml TV/event/version conformance. |

Run them all before submitting changes; a change to a builder field is caught byte for byte, since several harnesses assert exact JSON.

## The GPM build

`_build/gpm.yaml` defines the package: the menu, the plugin with its events, the TVs, the snippet, the system settings and the database tables. `build.scriptsAfter` runs `_build/scripts/lit.gpm.php`, which writes the `activitypub.lit` setting on install (a cache-bust marker for the manager assets). The transport packages `_build/`, `core/` and `assets/` — nothing else.

## Versioning

The extra is in testing, so the major version stays `0`. Every change bumps the version when it lands — one bump per change:

- a **feature** bumps the minor version and resets the patch to `0` (`0.2.0` → `0.3.0`),
- a **fix** bumps the patch version (`0.2.0` → `0.2.1`).

The version lives in exactly two code locations, and they must always match:

- the `version:` field of `_build/gpm.yaml`,
- the `VERSION` constant in `core/components/activitypub/src/Service.php`.

Update both in the same change.

## Element naming convention

Element names **must** be camelCase or PascalCase and **must not contain a colon or an at-sign**. The shipped elements are `activitypubBackfill` (snippet), `activitypubExclude`, `activitypubAudience` and `activitypubHashtags` (template variables) and `ActivityPub` (plugin); the menu text is `activitypub`.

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
3. run all sixteen harnesses — they must stay green,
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
