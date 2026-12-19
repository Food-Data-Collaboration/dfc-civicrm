# Changelog

All notable changes to `dfc_civicrm` are recorded here.

The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/) and
this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## Release policy

| Rule | Statement |
|---|---|
| Version source of truth | `<version>` in `info.xml`. Never a `version` field in `composer.json` (Packagist derives it from the git tag for a `civicrm-extension`), never a hand-written number in this file. |
| Release date source of truth | `<releaseDate>` in `info.xml`. Must be the day the tag is pushed. |
| Git tag | A bare SemVer string equal to `<version>`, no `v` prefix — `1.2.0`, matching the example in [Publishing Extensions](https://docs.civicrm.org/dev/en/latest/extensions/publish/). |
| Automated | `tools/check-release-metadata.sh` asserts that `info.xml` and this file agree, and that a release tag agrees with both. It runs in CI on every push and again in `.github/workflows/release.yml`. |
| Stage | `<develStage>` is `alpha` today. CiviCRM does not list non-stable releases in the Extensions Directory, so this is installable from a GitHub release URL but not in-app. |

## Supported CiviCRM versions

`<compatibility><ver>5.74</ver></compatibility>` in `info.xml` means
**CiviCRM 5.74 and later, including all of 6.x**. A single `<ver>` implies
forward compatibility; there is no upper bound element.

That floor is the highest of the four things the extension actually uses:

| Needs | CiviCRM | Why |
|---|---|---|
| `setting-admin@1` | 5.68 | admin settings page and navigation |
| `smarty@1.0.3` | 5.71 | `templates/` |
| `entity-types-php@2.0.0` | 5.73 | `schema/*.entityType.php` |
| `hook_civicrm_permission` `implies` / `implied_by` | 5.74 | permission graph in `dfc_civicrm.php` |

`mgd-php` is deliberately pinned to the 1.x line (`mgd-php@1.1.0`): `mgd-php@2.0.0`
is `@since 6.9` and declaring it would raise the floor to 6.9.

### What "supported" means here, honestly

**Tested: PHP 8.1 only** — the one interpreter available in this project's
environment. The 1429-test unit suite passes there.

**Declared but not yet executed: PHP 8.2, 8.3, 8.4, 8.5.** The CI matrix that
covers them has never run, because the repository has no remote configured. An
earlier version of this file claimed "Tested: PHP 8.1–8.4"; that was false on
both counts — 8.1–8.4 was never run, and the file is not evidence.

**Not tested:** any CiviCRM version. There is no CiviCRM instance in this
project's environment (BLK-005), so nothing has exercised install, upgrade,
disable/re-enable or uninstall, or a single HTTP request through a real
routing layer. The 5.74 floor is a reasoned derivation from the four mixins
above, not a tested claim. Treat it as provisional until CP-2's lifecycle tests
run.

## Supported PHP versions

`8.1`, `8.2`, `8.3`, `8.4`, `8.5`, mirroring `<php_compatibility>` in
`info.xml` exactly. CI runs the unit suite on each — and see the honesty note
above: the matrix has been written but never executed.

`<php_compatibility>` is an **allow-list, not a floor.** CiviCRM's docs give
`<compatibility>` (CiviCRM versions) forward-compatibility semantics — "`<ver>`
elements imply forward compatibility" — and explicitly do **not** give it to
`<php_compatibility>`, where they say "Each `<ver>` child element should only
contain a single compatible version of PHP" and "It is not currently possible to
specify a 'maximum compatible version'". A PHP version absent from the list is
one this extension refuses, so the highest entry is a hard ceiling.

That ceiling was 8.4 until 2026-10-08, because sa-007 copied the reference
`info.xml` from docs.civicrm.org — which itself lists only 8.1–8.4 — without
checking it against what CiviCRM actually supports. `tools/preflight.sh` now
asserts the declared list, the CI matrix and `composer.json`'s PHP floor all
agree, because a comment stating the invariant did not prevent the drift.

---

## [Unreleased]

### Added

- **Real DFC routes: the menu no longer answers with CiviCRM's permission
  page.** Exactly three menu rows remain — `webid` → `PlatformWebId`,
  `organizations` → `OrganizationRoutes`, `persons` → `PersonResource` — each
  with `<access_callback>1</access_callback>` and no `<access_arguments>`.
  CiviCRM's menu layer can express one permission string per route and answers
  a refusal with its own HTML permission page, emitted before the handler runs:
  the client asks for JSON-LD and gets HTML, with no `x-dfc-version` and no
  protocol error code. The access decision therefore moved into `DfcRuntime`
  and `AuthorizationStage`, where it is expressed in the DFC error vocabulary.
  This is not a weakening — `access dfc api` and `read`/`write dfc data` are
  still checked by name, and an anonymous caller still gets 401 with a Bearer
  challenge. `DfcRuntime` also owns enablement (`dfc_enabled`, off by default;
  a disabled surface answers 404 `resource_not_found`) and the read gate
  (`dfc_read_policy`, default `permission_and_allowlist`, an unrecognised value
  failing closed), plus the sub-path parse (`SubPath`, malformed → 400).
  `PlatformWebId` renders the platform WebID as a
  `foaf:PersonalProfileDocument` + `dfc-t:Platform` graph with inline `foaf` /
  `dfc-t` prefixes (the published context defines neither), versions and the
  identity-service link from the release config, and a platform name that
  falls back to the site host rather than a placeholder. `DfcJsonLdSerializer`
  accepts an optional inline prefix map additively: without prefixes the
  context is still the plain string, so existing documents do not move.
  `OrganizationRoutes` is one prefix for the whole organization hierarchy:
  empty sub-path → `ldp:BasicContainer` over the authoritative Organization
  semantic ids; `{id}` → the Organization resource; nested `addresses`,
  `physical-places`, `affiliated-to`, `social-medias`, `customer-categories`
  → containers; `{id}/physical-places/{placeId}[/index]` → the persisted
  resource; anything else → 404. The previous menu declared `/organizations`
  twice and flattened extension paths into their own rows, so
  `CRM_Core_Menu::readXML()` silently overwrote one of them and nested paths
  reached the wrong handler. `WebIdRepository::findByWebId()` added read-only;
  `CiviCrmContactPersistence::organizationSemanticIds()` reads the identity
  table directly (sorted, so the container bytes are deterministic).
  `ProtectedContactResourceSupport::emit()`/`emitError()` now check
  `headers_sent()` before sending headers and emit problem documents for every
  thrown failure.
  **Deferred on purpose, not forgotten:** `/identity-service`,
  `/users/{userId}/webid`, `/users/{userId}/prefs`,
  `/users/{userId}/privateTypeIndex` and `/phone-numbers/{phoneNumberId}/index`
  stay unrouted until a handler exists — a route whose page class does not
  exist is a 500 on every request. `RouteContractTest` asserts they are real
  contract paths that are neither declared nor claimed.
  **Verified live 2026-12-19** on the Jelastic box (CiviCRM 6.16.5, PHP
  8.5.11): with `dfc_enabled=1`, `GET /civicrm/dfc/v2/webid` answered `200
  application/ld+json` with `x-dfc-version: 2.0.0` and the platform graph
  without login, and anonymous `GET /civicrm/dfc/v2/organizations` answered
  `401 application/problem+json` with `WWW-Authenticate: Bearer` — protocol
  answers, not CiviCRM's HTML permission page. The configured site host
  (`https://civi-dev.jcloud-ver-jpe.ik-server.com/...`) answered identically,
  so the emitted WebIDs resolve, and omitting `x-dfc-version` produced `422
  validation_failed` naming `/x-dfc-version`. `/organizations` answers 200
  only when the caller holds `access dfc api` + `read dfc data`; black-box
  conformance remains BLK-005.

- **Protected Organization and Person create/read (CP-3).**
  `OrganizationResource` + `PersonResource` + shared
  `ProtectedContactResourceSupport`; `CiviCrmContactPipelineFactory` wiring
  authenticate → JSON-LD parse → DFC type/schema → SHACL → identity resolution
  → authorization; `DfcTypeSchemaStage`, `IdentityResolutionStage`,
  `AuthorizationStage`; `CiviCrmPermissionCheckerInterface` +
  `CiviCrmPermissionChecker` + `DenyAllCiviCrmPermissions`;
  `ServerAuthorizationHeaderSource`; `OidcSettings` +
  `DfcOidcBearerAuthenticatorFactory`; `SemanticIdConflictException`. Both
  resources require `x-dfc-version` on every method, build the document through
  the one serializer (canonical bytes, release-scoped `@context`, absolute
  `@id`), and check required CiviCRM permissions per request
  (`access dfc api`, then `read`/`write dfc data`) rather than trusting the
  route's `checkMenu`. Semantic identifiers live in `civicrm_dfc_identity`
  (`semantic_id`, `entity_table`, `entity_id`, `dfc_type`) with a unique index,
  so a re-applied Organization or Person is a **409
  `semantic_id_conflict`** — never a match, update, merge or silent second row.
  The conflict check runs *after* authorization so the endpoint is not an
  existence oracle, and `CiviCrmContactPersistence::assertSemanticIdAvailable()`
  repeats it inside the write transaction so a conflict cannot leave a contact
  behind.
  **Verified live** (CiviCRM 6.16.5): Person create → export → reapply refused;
  Organization + `dfc-b:hasMainContact` + inverse `dfc-b:mainContactOf` →
  reapply refused; wire output carries the DFC 2.0.0 `@context`; identity rows
  and contact count restored to 4510 non-deleted contacts (7980 raw
  `civicrm_contact` rows, unchanged) / 0 identity rows / 0 resources
  afterwards. 26-case hermetic contract matrix
  (`Cp3PipelineContractTest`) covers wrong issuer/audience, expiry, `nbf`,
  `alg: none`, HMAC-with-public-key confusion, altered signature, unknown
  `kid`, malformed and absent credentials, insufficient scope, a revoked
  CiviCRM permission, and hostile documents (Product/Order, unknown type,
  missing `@id`/`@type`, placeholder and document-local identifiers, missing
  main contact) asserting that no rejection leaves a context that permits
  mutation.
  **Still not claimed:** matching/reconciliation, update/merge/replace, conflict
  resolution, HTTP end-to-end with a live IdP, upstream SHACL conformance,
  multiple audiences, browser CORS.

- **Validated GeoJSON Feature conversion.** `GeoJsonFeatureMapper` +
  `InvalidGeoJsonException`; `PhysicalPlace.dfc-b:hasGeoJsonFeature`; supported
  **Point + Polygon**; inline GeoJSON + DFC JSON-LD + DjangoLDP referenced
  geometry (`Feature`, `Point`, `Polygon`, `MultiPoint`, LDP coordinate
  containers); polygon holes + ring closure + range checks + optional altitude;
  preserved properties; optional `radiusKm` (numeric / `12km` / `12 km` /
  kilometre forms, normalized to km); canonical DFC round trip; standards
  GeoJSON export; `toDjangoLdp()` expansion into Feature + geometry +
  `MultiPoint` per ring. Rejects generated `PLACEHOLDER-*`, `${…}`, invalid
  numeric coordinates, unsupported/malformed geometry, unclosed/short rings,
  invalid `radiusKm`, `bbox`, `crs`, and unsupported fields; invalid source
  remains explicitly `unmapped`, not silently dropped. Conversion + restricted
  Point/Polygon persistence are provided separately. Unit + conversion
  conformance tests; conversion checked against live DjangoLDP reference
  `geofeatures/1` (Point) and `geofeatures/2` (Polygon) without modifying that
  instance.

- **Extension-owned `DfcResource`, conforming JSON-LD/LDP serialization, and
  GeoJSON persistence.** `civicrm_dfc_resource`; `DfcResource` APIv4 +
  `CRM_Dfc_DAO_DfcResource`; `DfcResourceRepository`; `DfcResourceShape`;
  `GeoJsonFeaturePersistence`; `DfcJsonLdSerializer`; `DfcReleaseContext`;
  `DfcResourcePage`; `LdpContainer`; `CRM_Dfc_Upgrader` revision
  `202612090001`. Create + read raw verified in-scope DFC JSON-LD + GeoJSON
  resources; atomic `PhysicalPlace` + `Address` + `hasAddress` +
  `hasGeoJsonFeature` + `Feature` + `Point` / `Polygon` + per-ring `MultiPoint`
  + LDP container + `radiusKm` + properties + holes; `Point` / `Polygon`
  restricted writer. Conforming single-node + `@graph` + LDP Basic Container
  output with canonical JSON + release-scoped `@context`, `@id`, `@type`;
  `application/ld+json`. Read routes `organizations/physical-places` +
  nested PhysicalPlace + Feature/GeoJSON references under it; `x-dfc-version`;
  `checkMenu` + `access dfc api`. `civicrm_dfc_resource` installed/upgraded/
  disabled/uninstalled/reinstalled in CP-2; real CiviCRM conformance test
  `DfcGeoJsonResourceConformanceTest` covers Point + Polygon + re-import +
  serialization + cleanup. No LWA schema changes.
  **Still not claimed:** matching, reconciliation, provenance,
  update/merge/replace, conflict resolution, canonical selection, non-Point/
  Polygon restricted writing, full HTTP/LDP + OIDC + read-policy + POST/PUT/
  PATCH/DELETE + CORS conformance, product/order.

- **Source-driven DFC/LWA mapping core + explicitly-scoped persistence.**
  `Civi/Dfc/V2/Mapping/` now contains a tested registry and converter for
  verified Organization/Person, address, phone, email, website, conditional
  `Region`, `hasType`, `hasMainContact`, `PhysicalPlace`, `VirtualPlace`, and
  production-type source fields; conservative value normalisation; org/farm
  context resolution; verified `DFC_Main_Contact_Of` direction;
  generated-placeholder rejection; explicit `unmapped`, `map_conditional`,
  `needs_lwa_field`, `needs_decision`, and `out_of_scope` dispositions;
  `dfc-b:Enterprise` → `dfc-b:Organization` alias handling; and
  `CiviCrmContactPersistence`. The persistence class atomically inserts one NEW
  contact + supplied address/phone/email/website rows through APIv4 and exports
  it to DFC JSON-LD; conformance tests verify normalized DFC round trip and
  cleanup. Registered verified custom fields can be passed explicitly; no LWA
  schema changes. Opt-in `$regionTarget` writes/reads one verified Region field;
  a supplied region without `$regionTarget`, contradictory region values, or a
  `$regionTarget` outside verified Region fields is rejected; no
  `state_province`→`region` conflation.
  **Not claimed:** matching, reconciliation, provenance, update/merge/overwrite,
  conflict resolution, canonical selection, full live `hasType`, full CP-4,
  HTTP/LDP conformance, session/shipping scheduling,
  non-Point/Polygon GeoJSON, invented DFC terms, product/order,
  silent conflict resolution. `Organisation_Data`,
  `Farm_or_Project_Data_Individual_membership_`, `Individual_Data`, and
  `Search_fields` verified targets are checked against shipped `lwa-fdc` SQL
  and CiviCRM schema; runtime adapter checks still require active supported
  CiviCRM. Source inventory: `DFC-field-mapping-summary.md` +
  `LWA-field-mapping-report.md`.

### Fixed

- **A live Keycloak token was refused because `azp` was not also an audience.**
  `AccessTokenValidator` required `azp` to appear in `aud` and rejected every
  token whose issued-party claim named a client while the audience named a
  resource — which is Keycloak's normal access-token shape (`aud=account`,
  `azp=<client id>`, and after audience mapping `aud=[<resource>, "account"]`).
  Audience containment remains the security decision; `azp` is still required
  when multiple audiences are present, but it is no longer treated as an
  audience itself. Logged as REG-017; tests now accept both shapes and the
  production factory was exercised live with the moved realm. See
  `Civi/Dfc/V2/Security/AccessTokenValidator.php`.
- **A role configured for two surfaces silently lost the first one.**
  `ScopePermissionRegistry::withRoleGrant()` replaced a role's whole grant list,
  so `withRoleGrant('writer', WRITE_DATA, ORGANIZATION)` followed by
  `withRoleGrant('writer', WRITE_DATA, PERSON)` left only the Person grant. The
  resulting 403 blamed the token for a configuration bug. Role grants are now
  additive (a repeated permission/surface pair is a no-op); scope grants keep
  replace semantics deliberately, because a shipped scope row is a default a
  deployment may want to narrow.
- **A request with no `Authorization` header could read another request's.**
  `ServerAuthorizationHeaderSource` treated an explicitly empty server array as
  "use `$_SERVER`", so a test — or a caller that had already collected one
  request's headers — could not express an anonymous request. `null` now means
  the globals and `[]` means this request carried nothing.
- **Several configured OIDC audiences were silently halved.** The factory used
  the first configured audience, which half-configures authentication without
  any log line. `OidcSettings` now refuses more than one distinct audience, and
  refuses a non-HTTPS issuer at configuration time instead of at request time.
- **The extension could not be enabled on a real CiviCRM instance.** The first
  live install died at `cv ext:enable` with
  `Class "CRM_Dfc_DAO_DfcIdentity" not found`. `schema/*.entityType.php`
  declared `'class' => 'CRM_Dfc_DAO_DfcIdentity'` and `info.xml` promised the
  PSR-0 path for it, but `CRM/` never existed — deferred to lane-3 (sa-009),
  which never delivered it, while `tools/build-release.sh` carried it in
  `RUNTIME_PATHS` as "not present, skipped". Because
  `CRM_Core_DAO_AllCoreTables` instantiates that class *during* enable, this
  was not a partial failure: the schema, managed entities and routes were all
  unreachable because the extension could not be turned on. Logged as REG-008.
- **The hand-off notice describing that gap said the opposite of what happened.**
  `schema/DfcIdentity.entityType.php` asserted that install, enable, disable,
  the settings screen, the routes, the managed entities and the schema would all
  work without the DAO, with only APIv4 reads and writes failing. Every one of
  those claims was wrong, and the notice was the only account of the gap anyone
  would read. Corrected in both schema files and in `managed/README.md`.
- **`CRM/`, `managed/`, `schema/` and `templates/` were never linted.**
  `preflight.sh` linted only `Civi/` and `tests/`, so a syntax error in four of
  the five shipped PHP roots would have reached a release.
- **`tools/preflight.sh` reported three failures caused by the interpreter, not
  by the extension.** It invoked whatever `php` was first on `PATH` for every
  check, and reached phpunit through `vendor/bin/phpunit`'s `#!/usr/bin/env
  php`. On a machine whose default `php` is a CLI build without `ext-dom` and
  `ext-simplexml`, that meant phpunit could not start at all and every
  `info.xml` probe died with a PHP fatal which the script then reported as
  *"info.xml is not well-formed XML"* — naming a defect the file does not have.
  Preflight now resolves a `PHP_BIN` that actually carries the required
  extensions, preferring plain `php` so CI's version matrix behaves exactly as
  before, and reports which binary it chose. A gate that fails for reasons
  unrelated to the thing it gates is worse than no gate: it teaches the reader
  to discount it.

### Added

- **`CRM/Dfc/DAO/{DfcIdentity,DfcWebId}.php`** — the two missing DAO classes.
  Written as stubs extending `CRM_Core_DAO_Base`, which is how CiviCRM has
  modelled schema-declared entities since 5.74 (core's own generated DAOs are the
  same empty stubs); all field, index and table metadata resolves at runtime from
  the `entityType` declaration, so repeating it in PHP would be a second source
  of truth. The `@property` lists were verified against each schema's
  `getFields()` — exact match on both entities.
- **A `DAO layer` gate in `tools/preflight.sh`.** Fails if any entityType
  `'class'` does not resolve to a file declaring that class, and warns if a DAO's
  `@property` docblock has drifted from `getFields()`. The unit suite structurally
  cannot catch this class of defect — it runs without a CiviCRM bootstrap, so
  nothing ever asks the extension system to instantiate an entity — which is why
  every other gate was green while install was impossible. Verified to fire, not
  merely to pass: removing `CRM/Dfc/DAO/DfcWebId.php` makes preflight report the
  missing class by name.
- **The shipped PHP roots are now lint targets.** See Fixed above.

- **PHP 8.5 support declared.** `<php_compatibility>` listed only 8.1–8.4, which
  — because that element is an allow-list rather than a floor — meant a site on
  PHP 8.5 was told this extension was incompatible. Added `<ver>8.5</ver>` and
  `'8.5'` to the CI matrix; the coverage job moved to 8.5 so it measures a
  version people will actually install.
- **The drift that let that happen is now guarded.** `tools/preflight.sh` fails
  if `<php_compatibility>`, the CI matrix and `composer.json`'s PHP floor
  disagree. Verified by reverting `info.xml` alone and confirming preflight
  exits 1 with both version lists printed.
- **A false claim in this changelog.** It said "Tested: PHP 8.1–8.4". Only 8.1
  has ever run anything, because the repository has no remote and GitHub Actions
  has therefore never executed. Corrected above.

### Added

- **`LICENSE`** — the full AGPL-3.0 text. `info.xml` and `composer.json` have
  declared `AGPL-3.0-or-later` since 0.1.0 while the repository contained no
  licence file at all, which is a §4 compliance gap for a distributed work and
  blocks Extensions Directory listing. Taken from the SPDX canonical copy; its
  operative terms were verified byte-identical against a second independent copy
  before adding, and the one `{{ year }}  {{ organization }}` placeholder — in
  the "How to Apply" appendix, not in any operative clause — is filled with
  `2026  Food-Data-Collaboration`.

### Changed

- **`dfc_base_path` now defaults to `civicrm/dfc/v2`.** It defaulted to
  `dfc/v2`, which advertised `https://site.example/dfc/v2/webid` — a URI the
  route table does not answer. The default is now the internal route path, and
  the setting stays overridable for a reverse proxy that rewrites the prefix.
  `DfcReleaseContext` joins `CRM_Utils_System::baseURL()` with the sanitised
  setting (falling back to the internal path when empty, NULL or unsafe) and
  upgrades a public `http://` base to `https://`: `DfcReleaseConfig` refuses to
  mint a WebID over plaintext on a non-loopback host, and a TLS-terminating
  box reports `http://` through `CIVICRM_UF_BASEURL`, so without the upgrade
  every route there would 500 while building its config. Loopback hosts keep
  `http`, so the local and unit suites stay usable. `challengeRealm()` applies
  the same rule to the Bearer `realm`.

- **The DFC dev OIDC realm moved to
  `https://keycloak-markhor-36.pikapod.net/realms/dev`.** Updated the live
  conformance test, discovery fixture, `JwtTestSupport` realm/kid constants,
  `OidcEndpointsTest`, conformance invocation docs and CI failure message; old
  host mentions remain only as dated history. The moved realm still advertises
  16 scopes, but `webid` is replaced by `kc-admin-api`: `ADVERTISED_REALM_SCOPES`
  now records those 16, `webid` keeps its explicit WEBID-only mapping although
  it is no longer advertised, and `kc-admin-api` is mapped to no grant.
- **Maintainer metadata is now real.** `<author>` was `zoro-jiro-san` with an
  RFC 2606 `maintainers@zoro-jiro-san.invalid` address and repository URLs
  pointing at a repository that did not exist. Now `Food Data Collaboration` /
  `hello@fooddatacollaboration.org.uk`, with URLs at
  `Food-Data-Collaboration/dfc-civicrm`, which is the remote this repository
  gained the same day. `composer.json`'s `name` is corrected to
  `food-data-collaboration/dfc-civicrm` to match. This is what made
  `SECURITY.md`'s reporting route non-functional rather than merely untidy.
- `SECURITY.md` now prefers GitHub private advisory reporting over the shared
  inbox, which is a general address rather than a monitored security mailbox.

### Fixed

- **The `import()` defect we reported as DFC-LinkML#36 was fixed upstream in
  v2.0.7** (released 2026-10-08, the same day CI first ran and caught it), so
  `ConnectorContractTest` was asserting the bug rather than the behaviour. It
  now pins the sharper contract v2.0.7 actually provides: malformed input
  *throws* `JsonException`, while well-formed-but-graphless JSON still returns
  `[]`. The second half is the part that remains ours — `JsonLdParseStage` must
  keep its own `@context` checking, because `import()` can catch a syntax error
  but still cannot tell us "you sent JSON, it just was not DFC".
- **`check-release-metadata.sh` no longer fails on CI.** It compared the
  extension key against the *checkout directory name*, which passed locally
  (the working copy is `dfc_civicrm/`) and failed on a GitHub runner, where
  `actions/checkout` names the directory after the repository
  (`dfc-civicrm`). Those are different namespaces: the repository is
  `dfc-civicrm` because GitHub permits only lowercase and hyphens, while the
  key is `dfc_civicrm`, and CiviCRM installs by key regardless of the remote's
  name. The check now asserts what actually matters — key and `<file>` agree,
  and `<key>.php` exists — and both real failures were re-verified against a
  simulated `dfc-civicrm` checkout.

- **`build-release.sh` now writes `SHA256SUMS` and `BUILD-METADATA.txt` to the
  output root as well as to the version directory.** `ci.yml` and `release.yml`
  both read and upload them from `build/`, and both would have silently attached
  nothing — an upload step with a path that never exists does not fail loudly.
- **Three workflow paths that never existed are fixed.** Both workflows assumed a
  flat `build/dfc_civicrm-<version>.tar.gz`, but the script nests the archive
  under `build/<key>-<version>/`. CI failed at the `test -f` on its very first
  run; `release.yml` had the same defect and would have failed *after a tag was
  pushed*. Both now derive the key and version from `info.xml` instead of
  repeating literals, so a version bump cannot break them again.

- **`#[CoversClass(ValidationRun::class)]` had no `use` statement.** The test's own
  namespace is `Civi\Dfc\Test\Validation`, so the bare name resolved to
  `Civi\Dfc\Test\Validation\ValidationRun` — a class that has never existed.
  Every other `CoversClass` on that class is properly imported, so it was one
  omission in a list that otherwise looked uniform. PHPUnit evaluates
  `CoversClass` only when a coverage driver is loaded, which is why 1137 tests
  passed locally and only the coverage job failed. `tools/preflight.sh` now
  resolves every `CoversClass` target by reflection — no driver required — and
  was verified by removing the import again and confirming it reproduces the
  original message and exits 1.

### Notes

- **CI has now run for the first time**, on PHP 8.5.11 among others, and it
  found both bugs above. Nothing about it is green yet in this release; see
  the note on PHPUnit below for the remaining work.
- PHPUnit stays on `10.5` rather than moving to 13. PHPUnit 13 requires
  `php >=8.4.1`, so it cannot run on the 8.1–8.3 legs of the matrix at all.
  PHPUnit 10.5 declares `php >=8.1` with no upper bound, so Composer will
  install it on 8.5; the open question is whether it *runs* cleanly there.
  Static checks found no 8.2–8.5 breakers in `Civi/` (no dynamic properties,
  no implicitly-nullable parameters, no `E_STRICT`), but that is a static check,
  not an execution.

## [0.1.0] - 2026-10-01

First tagged shape of the extension. `develStage` is `alpha`.

This release is **not installable on a CiviCRM site yet.** It installs; it does
not serve anything. What is here is the protocol and identity foundation plus
the extension shell, verified by unit tests only.

### Added

**Extension shell**

- `info.xml` declaring CiviCRM 5.74+, PHP 8.1–8.4, the four DFC permissions and
  the `/civicrm/dfc/v2` namespace, with the compatibility floor derived from
  the mixin versions it uses.
- `dfc_civicrm.php`: the four `hook_civicrm_permission` entries, the
  `dfc_base_path` and `dfc_default_namespace` settings, and a fallback PSR-4
  autoloader for `Civi\Dfc\` that stands down when CiviCRM's own class loader
  is present.
- `schema/DfcIdentity.entityType.php` and `schema/DfcWebId.entityType.php`,
  applied by `CiviMix\Schema\DfcCivicrm\AutomaticUpgrader`. No hand-written SQL
  anywhere in this extension.
- `managed/` — one custom group, one `webId` cache field, and the DFC
  relationship types, reconciled by `mgd-php@1.1.0`.
- `templates/hook/dfc_civicrm_config.tpl.php` — the admin settings form.
- `xml/Menu/dfc_civicrm.xml` — the settings route.

**HTTP protocol layer**

- One error model spanning 400, 401, 403, 404, 409, 412, 415, 422 and 500,
  with a `LeakGuard` that strips internal identifiers and stack detail from
  anything a caller sees.
- Content negotiation, including the 406-vs-415 split (406 when `Accept` has
  nothing acceptable, 415 when the request body is unacceptable).
- Conditional requests: `ETag`, `If-Match` evaluation, and `If-None-Match`.
- LDP basic containers and container paging, `Link rel="next"/"prev"`,
  `Vary: Accept, Authorization`.
- Header policy: which response headers may be emitted at all.

**Identity**

- `DfcReleaseConfig`: the DFC version, JSON-LD context URL and `dfc-b:` / `dfc-t:`
  prefix IRIs, read at runtime from `config/dfc-release.yaml`. Never hardcoded.
  Two rules hold the URI shape together: no DFC version in any minted URI, and
  no display name, email, hostname or CiviCRM integer id in any minted URI.
- `UriFactory` and `RandomIdentifierGenerator` — opaque, stable identifiers.
- `ReleaseDescriptorParser` — a restricted YAML reader, because an extension
  cannot gain a YAML dependency and CiviCRM core ships no YAML parser. It
  rejects anchors, tags, flow collections and block scalars with a line number
  rather than guessing.
- `config/dfc-release.yaml` ships in the release archive. It is the pinned copy
  of upstream's descriptor plus a `dfc_civicrm:` block carrying the prefix IRIs,
  which upstream keeps in `config/dfc-default.yaml`, the schema generator's
  input.

**Security — OAuth 2.0 resource server**

- OIDC discovery resolved at runtime. The published specs' `/auth/realm/dev`
  base returns 404; the live realm is under `/realms/`. Never hardcoded.
- `BearerTokenExtractor`, `BearerAuthenticator`, `AccessTokenValidator`,
  `LocalJwtDecoder`, `HttpJwksFetcher`, `JwksCache`, `JsonWebKeySet`. Access
  tokens only — never an ID token.
- `ScopePermissionRegistry`: OIDC scopes mapped to the four CiviCRM
  permissions in one place, so no controller makes its own auth decision.
- `x-dfc-version` required on every operation and echoed.

**Validation and export policy**

- A staged `ValidationPipeline` whose stage order and invariants are explicit,
  with a syntax/`@context` check that runs *before* anything reaches the
  connector.
- `DefaultExportPolicy` and `PublicFieldPolicy`: an explicit per-field
  allow-list that defaults to not-exported.

**Build and release**

- `.github/workflows/ci.yml`: PHP 8.1–8.4 matrix running the unit suite with
  `failOnWarning`/`failOnRisky` enforced, a separate non-blocking network
  conformance job, and a drift check over `composer.json`/`composer.lock` and
  `info.xml`/`CHANGELOG.md`.
- `.github/workflows/release.yml`: tag-triggered, builds the versioned tarball,
  attaches it to a GitHub release.
- `tools/build-release.sh` — builds `dfc_civicrm-<version>.tar.gz` containing
  the extension files plus the vendored connector runtime, and nothing else.
- `tools/check-release-metadata.sh` — the drift gate described above.
- `tests/phpunit/Connector/ConnectorContractTest.php` — pins the observable
  behaviour of `siol-data/linkml-connector` v2.0.5, including one documented
  upstream defect.

### Known limitations in this release

- **No DFC resource surface is served.** No `Organization`, `Person`,
  relationship or place endpoint exists yet. Success criteria 1–5 and 11–15 of
  PRD-002 are unmet.
- **Never tested against a running CiviCRM.** No install, upgrade or uninstall
  has been performed (BLK-005).
- **`vendor/` is not in the git tree**, so `composer install` is required
  before the unit suite will run at all. See `CONTRIBUTING.md`.
- **Upstream connector defect.** `Connector::import()` in v2.0.5 does not throw
  on malformed input; it returns an empty array. Left unguarded, a malformed
  request body would be a silent no-op returning 2xx. `JsonLdParseStage` must
  validate syntax and `@context` first and treat an empty import as an error.
  Pinned as a test so an upstream fix surfaces (BLK-015).
- **Upstream packaging bloat.** The connector's Composer package root is the
  repository root, so installing it brings 7.7 MB including the Ruby and
  TypeScript connectors. `tools/build-release.sh` copies only the PHP runtime
  subset (BLK-016).
- **Placeholder maintainer metadata.** `info.xml` carries
  `maintainers@zoro-jiro-san.invalid` and a repository URL that does not exist,
  because there is no remote. Both must be replaced before any release or
  Extensions Directory submission.
- **No `LICENSE` file.** `info.xml` and `composer.json` declare
  AGPL-3.0-or-later; the text is not in the repository.
- **Unratified decisions.** 406-vs-415, the product/order unsupported-resource
  status and code, per-caller export visibility, `ldp:contains` shape, and the
  pagination parameter names are all provisional (BLK-008 … BLK-011). They may
  change in a way that breaks clients.

[Unreleased]: https://github.com/Food-Data-Collaboration/dfc-civicrm/compare/0.1.0...HEAD
[0.1.0]: https://github.com/Food-Data-Collaboration/dfc-civicrm/releases/tag/0.1.0