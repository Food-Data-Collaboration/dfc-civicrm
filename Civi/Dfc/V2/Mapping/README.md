# `Civi/Dfc/V2/Mapping/`

Source-driven **mapping + explicitly-scoped insert/export** for the verified LWA/CiviCRM ↔ DFC field inventory in `DFC-field-mapping-summary.md`. The original long inventory is `LWA-field-mapping-report.md`; shipped `lwa-fdc` SQL and live CiviCRM schema are evidence, not a second mapping source.

## What is implemented

- `PropertyMapping`: one DFC predicate per CiviCRM target, with direction, cardinality, transform, context, conditions, status and provenance.
- `MappingRegistry`: supported **and explicitly unsupported** fields; `dfc-b:Enterprise` ↔ `dfc-b:Organization` alias; no invented custom fields.
- `ContactMapper`: non-destructive Organization + Person + Address + Phone + Email + Website shaping; separate address lines; conservative placeholder/email checks; explicit `region_candidate` rather than silently choosing LWA Region vs County; address country references for a persistence adapter to resolve; DFC round trip for simple mapped fields.
- `ContextResolver`: `Organisation_Data`, `Farm_or_Project_Data_Individual_membership_`, ordinary `Individual_Data`, related-organization and contradictory-context decisions.
- `ProductionTypeNormaliser`: exact shipped production values only; spec-only/missing values and unknown values remain `unmapped`; reviewed aliases must explicitly name an existing target; `SPEC_MISSING`, `BUILD_ONLY`, `BUILD_PRIMARY`, `BUILD_SECONDARY`.
- `ValueNormaliser`: trim, list, scalar, email, phone/website preservation, optional floats, generated `PLACEHOLDER-*` / `${…}` rejection; no invented scheme, hostname, country code, DFC `dfc-pt:*` term or county.
- `UnmappedReport`: scans DFC JSON-LD recursively; mapped, conditional, unsupported, out-of-scope and unknown predicates are not silently dropped.
- `GeoJsonFeatureMapper` + `InvalidGeoJsonException`: validated **Point + Polygon** conversion for `PhysicalPlace.dfc-b:hasGeoJsonFeature`. Supports inline GeoJSON, DFC JSON-LD, DjangoLDP references + expanded `Feature` / `Point` / `Polygon` / `MultiPoint`, properties, polygon holes, closed rings, optional altitude, `radiusKm` in `12`, `12km`, `12 km`, or kilometre-word forms. Preserves properties; rejects generated `PLACEHOLDER-*`, invalid numeric/range input, unclosed/short polygons, placeholder radius, unsupported geometry, `bbox`, `crs`, and unsupported fields. `toDjangoLdp()` expands to `Feature` + geometry + per-ring `MultiPoint`; `exportFeature()` emits standards GeoJSON.
- `DfcResourceShape` + `DfcResourceRepository` + `GeoJsonFeaturePersistence`: raw conforming JSON-LD persistence in extension-owned `civicrm_dfc_resource`; atomic **CREATE + READ**; **PhysicalPlace + required Address + `hasAddress` + `hasGeoJsonFeature` + Feature + Point/Polygon + per-ring `MultiPoint` + LDP container**; `radiusKm`, properties, holes; Point + Polygon restricted writer. No matching, update/merge, silent replacement, conflict resolution, reconciliation, non-Point/Polygon restricted-writer support. Raw repository accepts verified in-scope + GeoJSON nodes only; product/order rejected.
- `DfcJsonLdSerializer` + `DfcReleaseContext`: canonical JSON-LD + LDP Basic Container output; release-scoped `@context`, no hardcoded DFC version; content type `application/ld+json; charset=UTF-8`.
- `DfcResourcePage` + `LdpContainer`: read-only JSON-LD + container endpoints on contract `organizations/physical-places` + nested PhysicalPlace route; `x-dfc-version` required; access permission checks. **Not full HTTP conformance:** no invalid OIDC, read-policy, POST/PUT/PATCH/DELETE, full contract route, or CORS implementation claimed.
- `CiviCrmContactPersistence`: explicitly-scoped **atomic insert + export** through CiviCRM APIv4 for one NEW Contact + supplied address/phone/email/website rows. Registered verified custom fields can be passed explicitly; no matching, update, merge, replacement, deletion or conflict resolution. Opt-in `$regionTarget` writes/reads one verified LWA Region field; contradictory region values or a region without an explicitly chosen target are rejected, not silently discarded. CiviCRM permissions are caller-controlled.
- `tests/conformance/CiviCrmContactRoundTripTest`: real CiviCRM **DFC JSON-LD → insert → export → DFC re-import → normalized canonical comparison**, including opt-in `Cymru` Region round trip; disposable contacts are deleted and contact invariant restored. Organization + Person pure round trips are in unit tests.
- CP-4 **direction contract** for `dfc-b:hasMainContact`. The verified `DFC_Main_Contact_Of` relationship type has `contact_id_a=Person`, `contact_id_b=Organization`, `name_a_b`, `name_b_a`. Organization `hasMainContact` uses `name_b_a`; Person inverse is `dfc-b:mainContactOf`. Persistence/registry wiring is not implemented.
- Remaining explicit dispositions for `dfc-b:hasType`, `affiliatedTo`, `turnoverBand`, `what3words`, session scheduling, session places/shipping, non-Point/Polygon GeoJSON, product/order. Conditional fields are **not** claimed as lossless.

## LWA fields verified in shipped `lwa-fdc`

Native: `Contact.first_name`, `Contact.last_name`, `Contact.organization_name`, `Contact.birth_date`, `Contact.gender_id`, `Email.email`, `Phone.phone`, `Address.street_address`, `Address.supplemental_address_1`, `Address.supplemental_address_2`, `Address.supplemental_address_3`, `Address.city`, `Address.postal_code`, `Address.country_id`, `Address.state_province_id`, `Address.geo_code_1`, `Address.geo_code_2`, `Website.url`, `Country`.

Custom groups/fields used as verified targets include `Individual_Data.Region`, `Individual_Data.Nationality`, `Individual_Data.Ethnic_Origin`, `Individual_Data.Gender`, `Individual_Data.Disability`, `Individual_Data.Economic_Background`, `Individual_Data.Welsh_speaker`, `Individual_Data.Communication_in_Welsh`, `Individual_Data.BPOC_member_led_group`, `Individual_Data.LGBTQIA_member_led_group`, `Individual_Data.LGTBQIA_Community`, `Individual_Data.New_entrant`, `Individual_Data.Support_six_pillars`, `Individual_Data.Support_agroecology`, `Individual_Data.Privacy_policy`, `Individual_Data.Things_to_offer`, `Individual_Data.Reason_Causes`, `Member_Data.Public_map`, `Member_Data.Members_map`, `Member_Data.Annual_Report`, `Member_Data.Member_Type`, `Organisation_Data.*`, `Farm_or_Project_Data_Individual_membership_.*`, `Search_fields.*`, `Organisation_details.Type_of_organisation`. The actual `MappingRegistry` is authoritative for which are currently targets.

Stable custom group + field names are runtime lookups, **not numeric IDs**. Conditional runtime checks still required: `is_active`, correct group/contact context, type/serialize/options, permissions, `is_view`, `is_required`, location type, canonical selection, existing value, conflict policy. `civicrm_county` / `county_id` must not receive County; LWA County is `Address.state_province_id`. `civicrm_dfc_webid` is authoritative identity; `dfc_identity.webId` is cache only. Never use `dfc_identity.webId` as source of truth.

## Deliberately not implemented

No LWA schema changes; no LWA-owned field created; no turnover/what3words/affiliation/session/shipping invention; no invented coordinates; no silently discarding unsupported GeoJSON; no silent merge or overwrite; no product/order; no numeric Civi ID or invented public IRI output; no comma-guessing for address-line boundaries; no `state_province`→`region` conflation; no production-type fuzzy match; no OIDC shortcut.

**Not yet:** contact reconciliation/provenance, matching, conflict resolution, update/merge/overwrite, canonical selection beyond explicit region target, full HTTP/LDP conformance, CORS (BLK-021), CP-4 session/present full CP-4, CP-5, CP-6, CP-7. WebID public access (BLK-019) is resolved: the menu rows use `access_callback=1`, `/webid` is public and data routes require `access dfc api` + `read dfc data` (BLK-019). The tested **create/export** path does not claim full rebuilt extension or complete CP-3.

## Tests

```bash
phpunit tests/phpunit/Mapping
phpunit --testsuite unit
```

Current mapping tests: 57 tests / 494 assertions. Full suite currently: 1,194 tests + 1 pre-existing incomplete; original repo baseline was 1,137 tests + 1 incomplete.

**Source references:** `dfc-onboarding-mapping/out/onboarding-sequence`; generated `mapping-report.md`; DFC connector `php-connector`; `RelationshipType_DFC.mgd.php`; `CustomGroup_DFCIdentity.mgd.php`; PRD-002 CP-3/CP-4.
