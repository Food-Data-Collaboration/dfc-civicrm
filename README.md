# dfc_civicrm

Native CiviCRM extension exposing the DFC v2 JSON-LD / LDP / WebID HTTP
interface, mapping DFC v2 identities and relationships onto native CiviCRM
entities.

> **Status: pre-alpha. Three routes answer HTTP.**
>
> The protocol, identity, security and validation layers exist and are covered
> by 1429 unit tests. Three DFC routes are registered — `/webid`,
> `/organizations` and `/persons/{personId}/index` — all behind `dfc_enabled`
> (off by default, and a disabled surface answers 404) and, for data,
> `access dfc api` + `read dfc data`. The extension installs, enables,
> disables and uninstalls on CiviCRM 6.16.5 (CP-2), and protected
> Organization/Person create → export → re-apply-conflict has been verified
> against it (CP-3). **Live HTTP 2026-12-19:** `/webid` answers `200
> application/ld+json` without login; anonymous `/organizations` answers
> `401 application/problem+json` with a Bearer challenge — protocol
> refusals, not CiviCRM's HTML permission page. **Not claimed:** full
> black-box HTTP/LDP conformance (BLK-005), a live authorising IdP token
> (BLK-023), CORS (BLK-021), upstream SHACL conformance (BLK-022).
> `<develStage>alpha`, so CiviCRM will not list it in the Extensions
> Directory.
>
> Read [`CHANGELOG.md`](./CHANGELOG.md) before forming an opinion about what
> works. It is specific about what does not.

Tracked at
[`Food-Data-Collaboration/dfc-civicrm`](https://github.com/Food-Data-Collaboration/dfc-civicrm);
no release tag exists yet, so there is nothing to install from a release URL.
See [Before the first release](#before-the-first-release).

## What gets built here

Per [`PRD-002.md`](../PRD-002.md) and the source plan
(`~/.opencode/plan/DFC-CiviCRM-v2-implementation-plan.md`):

- CiviCRM extension skeleton (`info.xml`, managed entities, permissions, config
  screen, release packaging) — plan Phase 1 / `lane-2`
- DFC v2 JSON-LD HTTP routes under `/civicrm/dfc/v2/...` with LDP containers,
  WebID discovery and the DFC Identity Service — plan Phase 0 / `lane-1`
- Organization/Person mapping onto native CiviCRM `Contact` records, plus
  extension-owned semantic-ID and WebID entities — plan Phase 2 / `lane-3`
- Relationships, places, remaining in-scope v2 classes, reconciliation and
  operational safety limits — plan Phases 3-5 / `lane-4`
- Conformance suite, security review and release packaging — plan Phase 6 / `lane-5`

Out of scope, permanently for now: `Order`, `OrderLine` and all product classes.
Those must return a deterministic unsupported-resource error, never a partial
persist.

## Try it

```bash
composer install                              # vendor/ is not committed
./vendor/bin/phpunit --testsuite unit         # 1429 tests, no CMS needed
```

The unit suite needs no CiviCRM, no database and no site. That is deliberate:
the protocol layer is designed so its services can be tested in isolation, which
is why the whole thing runs in about 25 seconds on a laptop.

```bash
./vendor/bin/phpunit --testsuite conformance  # ONE network test, see below
```

`conformance` is a single class, `tests/conformance/LiveJwksTest.php`, which
dereferences the DFC dev realm
`https://keycloak-markhor-36.pikapod.net/realms/dev` (moved there on 2026-12-15;
previously on `login.fooddatacollaboration.org.uk`) and asserts its
published key set is shaped the way this extension assumes. It is a separate
CI job, non-blocking on pull requests. See
[`CONTRIBUTING.md`](./CONTRIBUTING.md#the-conformance-suite-is-not-in-the-gate).

It is `build/dfc_civicrm-<version>.tar.gz`, unpacked into the CiviCRM extensions
directory and enabled with `cv ext:enable dfc_civicrm`, then
`cv upgrade:db --mode=ext` for the schema. There is no release tag yet: the
archive is built by `tools/build-release.sh`.

## Layout

| Path | What it is |
|---|---|
| `Civi/Dfc/V2/` | Protocol, identity, security, validation and export-policy services. The bulk of the code. |
| `Civi/Api4/` | APIv4 entity classes for the three extension-owned tables. |
| `schema/` | `*.entityType.php`. Column and table declarations. **No SQL anywhere in this repository** — DDL is derived from these by the upgrader. |
| `managed/` | Managed custom data and relationship types, reconciled on install/upgrade/uninstall. See `managed/README.md`. |
| `xml/`, `templates/` | Routes and the admin settings form. |
| `config/dfc-release.yaml` | The pinned DFC release descriptor. Source of the DFC version, JSON-LD context URL and `dfc-b:`/`dfc-t:` prefix IRIs. **Read at runtime, never hardcoded.** Refresh procedure in the file header. |
| `tools/` | Release build and release-metadata check. Development only; excluded from the release archive. |
| `tests/phpunit/` | The unit suite. |
| `tests/conformance/` | The live JWKS check. |

`vendor/` is not committed. `composer install` first.

## How the DFC namespace is decided

The DFC version, the `@context` URL and the two ontology prefix IRIs come from
`config/dfc-release.yaml` at runtime. Nothing in the code hardcodes a DFC
version or a context URL, so a DFC release bumps the namespace without a code
change.

Two rules hold URI stability together:

- **No DFC version in any minted URI.** The version travels in `@context`.
  Upgrading 2.0.0 → 2.0.1 changes the `@context` of every document and changes
  not one `@id` this deployment has ever minted. The upstream prefix IRIs are
  unversioned, which is what makes this true.
- **No display name, email, hostname or CiviCRM integer id in any minted URI.**
  Only opaque identifiers, minted once and stored.

A hostname change swaps the authority and mints a new set of URIs. That layer
cannot keep the old ones alive — see
`Civi/Dfc/V2/Identity/UriFactory.php` and `UriFactoryStabilityTest.php`, which
assert the behaviour rather than the wish.

## Security

This extension is an **OAuth 2.0 resource server**. It validates access tokens
and never issues them. It never logs an `Authorization` header, an access or ID
token, or a personal-data payload — correlation IDs and stable error codes
instead. [`SECURITY.md`](./SECURITY.md) has the rules and the reporting route.

Two things worth knowing before you read the code:

- Export visibility is an **explicit allow-list that defaults to
  not-exported** (`Civi/Dfc/V2/Policy/PublicFieldPolicy.php`). A predicate that
  is not on the list is not published, whatever the underlying contact contains.
- Token validation runs in the **validation pipeline before any write**, not
  inside the handler that writes. That is why `ValidationPipeline` exists and why
  its stage order is asserted by a test rather than documented in a comment.

## Contributing

[`CONTRIBUTING.md`](./CONTRIBUTING.md). The short version:

```bash
./vendor/bin/phpunit --testsuite unit
tools/check-release-metadata.sh       # when info.xml or CHANGELOG.md changed
bash -n tools/*.sh && shellcheck tools/*.sh
```

`CONTRIBUTING.md` also covers the generated-vs-handwritten boundary (there is
**no** generator in this project) and the rules for adding a dependency — which
is the hard one, because a CiviCRM extension must install without an
administrator running Composer in the checkout.

## Before the first release

Checked means verified, not "believed". The left column is what a release
needs; the right is the state today.

| Item | State | Blocker |
|---|---|---|
| `civix` scaffold generated here | ✅ done — `info.xml`, `dfc_civicrm.php`, `managed/`, `schema/`, `xml/`, `templates/` are all present and wired | — |
| Connector dependency resolved | ✅ done — `siol-data/linkml-connector` **v2.0.5** is installed, pinned by `composer.lock`, working, and its observable behaviour is pinned by `tests/phpunit/Connector/ConnectorContractTest.php`. BLK-004 resolved | — |
| Connector runtime ships in the release archive | ✅ done — `tools/build-release.sh` vendors `php-connector/{src,contexts,vocabularies,LICENSE}` and asserts the Ruby/TypeScript connectors and the Python test suite are absent. BLK-016 mitigated (the bloat is upstream's) | — |
| `config/dfc-release.yaml` shipped and pinned | ✅ done — present in `config/`, asserted present by the packaging script, parsed at runtime by `ReleaseDescriptorParser` | — |
| `composer.lock` tracked | ⚠️ **not committed** — see [`CONTRIBUTING.md`](./CONTRIBUTING.md#should-composerlock-be-committed). Recommendation: commit it; the decision is `.gitignore`'s | — |
| `api-coverage-manifest.yaml` moved in and wired to a two-pass generator | ❌ **not done** — the manifest is still outside this directory (`../api-coverage-manifest.yaml`). The generator does not exist, so the manifest remains a scaffold claiming no coverage | BLK-003 |
| A git remote | ✅ **done 2026-10-08** — `Food-Data-Collaboration/dfc-civicrm`. Public, untagged: no release tag exists yet, so there is nothing to install until CP-7 | BLK-001 closed |
| Real maintainer name and email in `info.xml` | ✅ **done 2026-10-08** — `Food Data Collaboration` / `hello@fooddatacollaboration.org.uk` (the org's shared inbox, not a dedicated security address; `SECURITY.md` prefers GitHub private advisory reporting). `composer.json` `name` corrected to `food-data-collaboration/dfc-civicrm` | BLK-001 closed |
| `LICENSE` file | ✅ **added 2026-10-08** — full AGPL-3.0 text, from the SPDX canonical copy, with the appendix `{{ year }}  {{ organization }}` placeholder filled (`2026  Food-Data-Collaboration`). Verified byte-identical operative terms against a second independent copy before adding | — |
| CiviCRM dev instance | ⚠️ **partly done** — a CiviCRM 6.16.5 Standalone instance exists on Jelastic. CP-2 lifecycle (install, enable, disable, re-enable, uninstall, reinstall) and CP-3 protected create/read/conflict have been run against it, and the DFC routes answer HTTP since 2026-12-19: `/civicrm/dfc/v2/webid` returns `200 application/ld+json` with `x-dfc-version: 2.0.0`, anonymous `/civicrm/dfc/v2/organizations` returns `401 application/problem+json` with `WWW-Authenticate: Bearer` (no CiviCRM HTML). **Not yet done:** the API role lacks `access dfc api` + `read dfc data`, so `/organizations` cannot answer 200 anonymously, and the black-box LDP/WebID conformance suite is still outstanding | BLK-005 |
| OIDC test IdP with a `client_credentials` client | ✅ **live 2026-12-15** — the dev realm moved to `https://keycloak-markhor-36.pikapod.net/realms/dev`; discovery, JWKS and `client_credentials` were verified with the existing `dev.civicrm.php` client (credential kept outside the repo). The token carries `aud=account` and only `profile email`; the IdP still needs a DFC audience mapper and DFC client scopes before a live token authorises a DFC read (live verification through the production factory accepted the token when configured with that audience) | BLK-023 |
| Conformance suite beyond the live JWKS check | ❌ one test class only — no cross-connector parity assertions, no HTTP/LDP/WebID black-box suite | CP-7 |
| Ruling on the undecided protocol questions | ❌ open — 406-vs-415, the product/order unsupported-resource status and code, per-caller export visibility, `ldp:contains` shape, pagination parameter names | BLK-008…011 |

### The remote, specifically

The extension is pushed to `Food-Data-Collaboration/dfc-civicrm` (BLK-001 closed
2026-10-08) and has no release tag. Consequences still standing:

1. `SECURITY.md`'s preferred route (a GitHub private advisory) now resolves;
   the `info.xml` maintainer address is an org shared inbox, not a dedicated
   security address.
2. `.github/workflows/release.yml` is written and syntax-checked but has never
   executed — see the header comment in that file.
3. Nothing has been tagged, so no install URL exists for the Extensions
   Directory. `<develStage>alpha` excludes it from the directory anyway.

## Conventions

Follow the parent project's conventions: SemVer releases, managed entities for
all schema-level assets, APIv4 as the internal persistence API only, and an
export visibility allow-list that defaults to not-exported.