# Patient authorization capability matrix and call-site inventory

Preparatory reference for a staged adoption of a shared privacy/authorization package.
It describes the authorization boundary as the application implements it **today**, for
the first intended pilot scope: `PhrPatient` and `PhrAllergy`. Nothing here proposes a
change; every statement was resolved from the current implementation and the existing
suite rather than from a role name, and the characterization tests named at the end
hold the statements in place.

Scope note: this document covers the patient + allergy pilot. Other clinical resources
share the same traits and services, so most rows generalize, but they were not
separately verified and are not claimed here.

## The three capabilities

`PhrPatientAccessService` (`app/Services/PHR/Access/PhrPatientAccessService.php`) is the
single boundary through which a client-supplied patient id becomes a resolved patient.
It distinguishes exactly three capabilities, and they are not a ladder of one rule.

| Capability | Resolved by | Rule as implemented |
|---|---|---|
| **readable** | `accessiblePatient`, `accessiblePatientWithCurrentGrant`, `accessiblePatientsQuery`, `PhrPatient::scopeAccessibleBy` | `owner_user_id = actor` **or** any `phr_patient_user_access` row for the actor, at any level |
| **writable** | `writablePatient`, `canWrite`, `ensureCanWrite`, `writablePatientsQuery` | `owner_user_id = actor` **or** a grant row at level `owner` or `manager` |
| **actual-owner-only** | `ownedPatient`, `ensureOwner`, `ownedPatientsQuery` | `owner_user_id = actor`, and nothing else |

Delegated `billing:read` has an additional boundary at `OAuthPatientConsents`:
`patients.list/get` and `eobs.list/get` require that client's current patient consent
and current owner/manager access. A viewer's ordinary readable grant cannot authorize
billing delegation. Consent follows the stable public identity after native restore;
unselected or revoked patients return 404. Mixed billing/clinical credentials retain
this billing-endpoint restriction; clinical-only routes keep the levels above. See
[patient selection and delegated billing consent](agent-api-security.md#patient-selection-and-delegated-billing-consent).

Three consequences follow, and each is load-bearing:

- **Read sharing is not write permission.** A `viewer` grant reads and never writes.
- **A grant labelled `owner` is not ownership.** It makes the holder *writable*; it does
  not satisfy `ensureOwner`. Sharing, export, native backup and patient deletion compare
  the actor against `phr_patients.owner_user_id` directly, so the grant label cannot
  stand in for it. No supported writer creates such a row today — the sharing request
  accepts only `manager`/`viewer`, and the native-restore planner blocks an owner-level
  share — but the service's distinction is real and is pinned by test.
- **Patient ownership is the resource boundary, not the actor.** The actor is frequently
  a different authorized person; the patient is what scopes the data.

Not-found versus forbidden is itself part of the contract. An actor with **no** grant is
answered `404` — the patient's existence is not disclosed. An actor with a grant that is
merely insufficient is answered `403`. A record id that does not belong to the resolved
patient is `404`, on reads and on every write verb.

There is **no admin, service or CLI bypass**. No role check appears anywhere in the PHR
controllers, the agent controllers or the access service; console commands take an
explicit `--actor` and go through the same three methods.

## Capability matrix — patient and allergy operations

`R` = readable, `W` = writable, `O` = actual-owner-only.

| Operation | Route / entry point | Needs | Token scope | Status |
|---|---|---|---|---|
| List allergies | `GET api/phr/patients/{patient}/allergies` | R | — (session) | existing-protected |
| Show allergy | `GET .../allergies/{allergy}` | R | — | existing-protected |
| Create allergy | `POST .../allergies` | W | — | existing-protected |
| Update allergy | `PATCH .../allergies/{allergy}` | W | — | existing-protected |
| Delete allergy (soft) | `DELETE .../allergies/{allergy}` | W | — | existing-protected |
| Review allergy | `PATCH .../allergies/{allergy}/review` | W | — | existing-protected; an optional `version` makes the decision conditional on the record being unchanged (409 otherwise, disclosing nothing) |
| List patients | `GET api/phr/patients` | R (query) | — | existing-protected |
| Create patient | `POST api/phr/patients` | — (creates own) | — | existing-protected |
| Show patient | `GET api/phr/patients/{patient}` | R | — | existing-protected |
| Update patient | `PATCH api/phr/patients/{patient}` | W | — | existing-protected |
| Delete patient | `DELETE api/phr/patients/{patient}` | **O** | — | existing-protected |
| Deletion preview | `GET api/phr/data-hub/patients/{patient}/deletion-preview` | **O** | — | existing-protected |
| Grant access | `POST api/phr/patients/{patient}/access` | **O** | — | existing-protected, throttled 10/min |
| Revoke access | `DELETE api/phr/patients/{patient}/access/{access}` | **O** | — | existing-protected |
| Patient search | `GET api/phr/patients/{patient}/search` | R | — | existing-protected |
| Review queue counts | `GET api/phr/patients/{patient}/review/summary` | R | — (session) | existing-protected; counts per section, plus `can_manage` (W) |
| Review queue items | `GET api/phr/patients/{patient}/review` | R | — (session) | existing-protected; read-only, every query scoped to the resolved patient; decisions go to each item's own route (record review, AI import accept/reject, EHI proposal review), which require W |
| Patient overview counts | `GET api/phr/patients/overview` | R (query) | — (session) | existing-protected; only patients `accessibleBy` the actor, capped at 100; counts and import state, no record content |
| Export request | `POST api/phr/patients/{patient}/exports` | **O** | — | existing-protected |
| Native backup | `POST api/phr/patients/{patient}/native-backups` | **O** | — | existing-protected |
| Patient page shell | `GET /phr/patient/{patient}` | R | — | existing-protected |
| Stable EOB deep link | `GET /eobs/{public_id}` | R, resolved through the EOB native identity's patient | — (session) | existing-protected; unknown and inaccessible ids both return 404 |
| Patient-scoped EOB page | `GET /phr/patient/{patient}/eobs/{eob}` | R; EOB must belong to the resolved patient | — (session) | existing-protected; source-less EOBs remain readable |
| Agent: list patients | `GET api/v1/patients` | R (query) | `patients:read`, or `billing:read` (id and public id only) | existing-protected |
| Agent: show patient | `GET api/v1/patients/{patient}` | R | `patients:read`, or `billing:read` (same projection) | existing-protected |
| Agent: list/show EOB | `GET api/v1/patients/{patient}/eobs`, `GET .../eobs/{eob}` | R; child scoped to resolved patient | `clinical:read`, or `billing:read` (claim-level financial fields only) | existing-protected |
| Agent: write EOB | `PUT api/v1/patients/{patient}/eobs`, `PATCH .../eobs/{eob}` | W; patient writable, source document scoped to the resolved patient; an EOB is corrected only by the connection that wrote it | `clinical:write` (`clinical:read` for the full response) | new; lands `pending_review`, idempotent on the claim fingerprint across sources |
| Agent: import EOB document | `POST api/v1/patients/{patient}/eobs/import` | W; document scoped to the resolved patient | `clinical:write` | new; server parsers only, no AI |
| Agent: signed document upload | `POST api/v1/patients/{patient}/documents/upload-access`, `PUT api/v1/document-uploads/{upload}`, `POST .../documents/uploads/{upload}/finalize`, `.../cancel` | W; patient writable; finalize and cancel only for the same OAuth client that opened the session | `documents:write`; the PUT takes no OAuth token and is authorized by its signed, short-lived URL alone (it stages bytes of the declared type and size; no document exists until finalize) | new; the one `api/v1` route outside the registry gate |
| Browser: review EOB | `PATCH api/phr/patients/{patient}/eobs/{eob}/review` | W; EOB scoped to the writable patient | — (session) | new; confirmed or rejected only, optional version precondition |
| Browser: list records a visit could take | `GET api/phr/patients/{patient}/office-visits/{visit}/linkable-records` | W; visit and every listed record scoped to the writable patient | — (session) | new (#449); editors only, since it serves the attach dialog; a record on another visit names only that visit's id, date and type |
| Browser: attach records to a visit | `POST api/phr/patients/{patient}/office-visits/{visit}/links` | W; visit scoped to the writable patient, each record looked up under it (another patient's record is refused as `not_found`) | — (session) | new (#449); at most 100 per request, each through `PhrEncounterLinks::link` as the agent's `office_visits.link_record` |
| Browser: suggest records from a stay's dates | `GET api/phr/patients/{patient}/office-visits/{visit}/link-suggestions` | W; visit and every listed record scoped to the writable patient | — (session) | new (#450); editors only, as the list it feeds is confirmed through `links`; read-only, it links nothing; a record on another visit names only that visit's id, date and type |
| Browser: read a visit's or stay's summary | `GET api/phr/patients/{patient}/office-visits/{visit}/summary` | R; visit and every listed record scoped to the readable patient (another patient's visit, or a withdrawn one, is 404) | — (session) | new (#493); read-only, built by `PhrStaySummary` |
| Browser: download a stay summary PDF | `GET api/phr/patients/{patient}/office-visits/{visit}/summary/pdf` | R; as the summary above | — (session) | new (#493); rendered on request and streamed `private, no-store`, never stored |
| Browser: remove a record from a visit | `DELETE api/phr/patients/{patient}/office-visits/{visit}/links/{type}/{record}` | W; visit scoped to the writable patient, the link row to the patient too | — (session) | new (#449); `PhrEncounterLinks::unlink`, as the agent's `office_visits.unlink_record` |
| Browser: delete EOB (soft) | `DELETE api/phr/patients/{patient}/eobs/{eob}` | W; EOB scoped to the writable patient | — (session) | new (#444); lines, history and links kept but no longer counted |
| Agent: delete EOB (soft) | `DELETE api/v1/patients/{patient}/eobs/{eob}` | W; any author; current version required | `clinical:read` **and** `clinical:delete` | new (#444); the browser's delete, answers with the changes.list tombstone |
| Agent: list EOB lines | `GET api/v1/patients/{patient}/eobs/{eob}/lines` | R | `clinical:read` only | existing-protected; billing-only refused |
| Agent: document download access / bytes | `POST api/v1/patients/{patient}/documents/{document}/download-access`, signed `GET .../file` | R; document scoped to resolved patient | `documents:read` only | existing-protected; billing-only refused even with another credential's signature |
| Agent: create patient | `POST api/v1/patients` | — (creates own) | `patients:write` | existing-protected |
| Agent: update patient | `PATCH api/v1/patients/{patient}` | W; current version required | `patients:read` **and** `patients:write` | new (#441); the browser's fields except real names; deleting a patient has no agent route |
| Agent: list allergies | `GET api/v1/patients/{patient}/allergies` | R | `clinical:read` | existing-protected |
| Agent: show allergy | `GET api/v1/patients/{patient}/allergies/{record}` | R | `clinical:read` | existing-protected |
| Agent: resolve external ids | `POST api/v1/patients/{patient}/allergies/resolve` | R | `clinical:read` | existing-protected |
| Agent: upsert allergy | `PUT api/v1/patients/{patient}/allergies` | W | `clinical:write` | existing-protected |
| Agent: patch allergy | `PATCH api/v1/patients/{patient}/allergies/{record}` | W | `clinical:read` **and** `clinical:write` | existing-protected |
| Agent: retract allergy | `POST api/v1/patients/{patient}/allergies/{record}/retract` | W | `clinical:write` | existing-protected |
| Agent: delete allergy (soft) | `DELETE api/v1/patients/{patient}/allergies/{record}` | W; any author; current version required | `clinical:read` **and** `clinical:delete` | new (#441); the browser's soft delete and its side effects, answers with the changes.list tombstone |
| Agent: delete document (soft) | `DELETE api/v1/patients/{patient}/documents/{document}` | W; any author; current version required | `documents:read` **and** `documents:delete` | new (#441) |
| Agent: update / delete health log or entry | `PATCH`/`DELETE api/v1/patients/{patient}/health-logs/{healthLog}[/entries/{entry}]` | W; current version required | update: `clinical:read` **and** `clinical:write`; delete: `clinical:read` **and** `clinical:delete` | new (#441); a delete is the browser's soft delete since #444 (a log takes its entries), a repeat answers unchanged |
| Agent: delete respiratory events | `DELETE api/v1/patients/{patient}/respiratory-events/batch` | W | `clinical:read` **and** `clinical:delete` | new (#441); the browser's batch delete by device event UUID |
| Agent: restore a deleted record | `POST api/v1/patients/{patient}/records/restore` | W; record scoped to the writable patient (another patient's id answers 404); the tombstone's version required | `clinical:delete`, or `documents:delete` for a document | new (#468); any type changes.list follows, whoever deleted it; returns pending review, refused with a reason (409) when it would clash with a standing record |
| Browser: connected-app changes | `GET api/phr/patients/{patient}/app-changes` | W (editors only, who may also restore) | — (session) | new (#468); the History page's change log, filtered by app and action; names records, never their values |
| Browser: deleted records | `GET api/phr/patients/{patient}/deleted-records` | W (editors only) | — (session) | new (#468); every soft-deleted record with who deleted it (an app, from its change log, or a person) |
| Browser: access history | `GET api/phr/patients/{patient}/access-events` | W (editors only) | — (session) | new (#492); the History page's Access view: who opened the patient's records in PHR, by person, kind and time range; names what was opened, never its values. Recorded by `RecordPhrPatientAccess` on the browser's patient-scoped reads (and by `PhrPreloadBuilder` for those a first load inlines) and by the document, export and native backup controllers, never for `/api/v1`; the owner's own access only once the patient is shared |
| Browser: restore a deleted record | `POST api/phr/patients/{patient}/deleted-records/{type}/{record}/restore` | W; record scoped to the writable patient | — (session) | new (#468); the same restore as `records.restore`; the version is optional (the page sends the one it listed) |
| Agent: suggest records from a stay's dates | `GET api/v1/patients/{patient}/office-visits/{visit}/link-suggestions` | R (current grant); visit and every listed record scoped to the resolved patient | `clinical:read`; documents only with `documents:read` (left out otherwise, as in `office_visits.get_stay`) | new (#450); read-only, it links nothing |
| Agent: read a visit's or stay's summary | `GET api/v1/patients/{patient}/office-visits/{visit}/summary` | R (current grant); visit and every listed record scoped to the resolved patient | `clinical:read`; notes and documents only with `documents:read` (left out otherwise, as in `office_visits.get_stay`) | new (#493); the browser summary's own build |
| Agent: link several records to a visit | `POST api/v1/patients/{patient}/office-visits/{visit}/links/batch` | W; visit scoped to the writable patient, each record looked up under it (another patient's is refused as `not_found`) | `clinical:read` **and** `clinical:write`; a document also needs `documents:read`, else that item alone is refused as `insufficient_scope` | new (#450); at most 100, each through `PhrEncounterLinks::link` as `office_visits.link_record` |
| Browser: upcoming items | `GET api/phr/patients/{patient}/reminders` | R; `can_manage` says whether the reader may decide | — (session) | new (#491); computed from the record on every read (refills, and goals to measure again), never stored |
| Browser: snooze, dismiss or bring back an upcoming item | `PUT`/`DELETE api/phr/patients/{patient}/reminders/{key}` | W; the item must be one the patient's own record yields now (another patient's fill or goal answers 404), re-read under its locks | — (session) | new (#491); stored per patient in `phr_reminder_states`, never changes a record |
| Agent: list upcoming items | `GET api/v1/patients/{patient}/reminders` | R (current grant) | `clinical:read` | new (#491); read-only, `reminders.list`, refills only; snoozing and dismissing stay in the browser |
| Browser: health goals, one goal | `GET api/phr/patients/{patient}/goals`, `.../goals/{goal}` | R; a goal is looked up under the patient (another patient's answers 404); `can_manage` says whether the reader may change it | — (session) | new; progress is computed from the patient's own results and vitals on every read, never stored; the visit a goal lists is one with the doctor it names |
| Browser: what a goal can be set for | `GET api/phr/patients/{patient}/goals/choices` | W; the patient's own measurements and visit providers | — (session) | new; read-only, only for a person who may set a goal |
| Browser: set, change or delete a goal | `POST api/phr/patients/{patient}/goals`, `PATCH`/`DELETE .../goals/{goal}` | W; the goal, the goal it replaces and every medication in its plan must be the patient's own, re-read under its locks | — (session) | new; a delete leaves the readings; there is no agent route for goals |
| Browser: lab tests, one test's trend, a panel across dates | `GET api/phr/patients/{patient}/lab-trends`, `.../lab-trends/{test}`, `.../lab-panels/{panel}` | R; a `{test}` given as a lab result's id must be the patient's own | — (session) | new; computed from the record on every read, never stored; `choices` (tests an unrecognized result could be) only for a reader who may write |
| Browser: say which test an unrecognized lab series is | `PATCH api/phr/patients/{patient}/lab-results/loinc-code` | W; every `result_ids` entry is looked up under the writable patient, and one that is not theirs refuses the whole request (409) | — (session) | new (#531); sets `loinc_code` on all the results shown or on none, checked on the locked rows |
| Agent: lab tests, one test's trend, a panel across dates | `GET api/v1/patients/{patient}/lab-trends`, `.../lab-trends/{test}`, `.../lab-panels/{panel}` | R (current grant); a `{test}` given as a lab result's id must be the patient's own | `clinical:read` | new; read-only, `lab_trends.list`, `lab_trends.get`, `lab_panels.get` |
| Agent: record search / timeline / changes | `GET api/v1/patients/{patient}/{records,timeline,changes}` | R | `clinical:read` | existing-protected |
| MCP allergy tools | `POST api/v1/mcp` | R / W per tool | `mcp:use` + the tool's own scope | existing-protected (re-enters the routes above) |
| Import C-CDA / FHIR / MyChart / EOB / PDF | `php artisan phr:import-*` | W | — | existing-protected, explicit `--actor` |
| Reconcile EOB allergy procedures | `php artisan phr:reconcile-*` | W | — | existing-protected, explicit `--actor` |
| Export / backup commands | `php artisan phr:export` | **O** | — | existing-protected, explicit `--actor` |
| Probe an EHI Tables package | `php artisan phr:ehi:probe` | — (no patient; structure only, never values) | — | planned (#214) |
| Intake an EHI Tables package | `php artisan phr:ehi:intake` | W (`writablePatient`) | — | planned (#214), explicit `--actor`; also the repair path (republishes missing/tampered blobs) and sole writer of blob `verified_at` |
| Bind an EHI package to a declared source | `php artisan phr:ehi:bind` | **O** (`ownedPatient`) | — | planned (#214), explicit `--actor` |
| EHI package status / byte verification | `php artisan phr:ehi:status`, `phr:ehi:verify` | R (`accessiblePatient`) | — | planned (#214), explicit `--actor`; read-only (verify writes nothing, not even `verified_at`) |
| Project an EHI package and persist proposals | `php artisan phr:ehi:preview` | W (`writablePatient`) | — | planned (#213 M2), explicit `--actor`; write access re-checked in every bounded step; no clinical writes |
| List / describe EHI proposals | `php artisan phr:ehi:proposals` | R (`accessiblePatient`) | — | planned (#213 M2), explicit `--actor`; read-only; field names only, values only behind `--values` (prints a health-data warning) |
| Review an EHI proposal (accept, approve update, link, reject, retain) | `php artisan phr:ehi:review` | W (`writablePatient`) | — | planned (#213 M2), explicit `--actor`; write access re-checked under the patient artifact guard; requires the proposal's current preview digest |
| Accept a GenAI extraction | `POST` GenAI import accept | W | — | existing-protected (patient id read from the job's own context, not the client) |
| Export data assembly | `PhrExportDataService` | caller-resolved | — | trusted infrastructure |
| Structured import | `PhrStructuredDataImporter::importPayload` | caller-resolved (`PhrPatient` object) | — | trusted infrastructure |
| Native backup / restore catalog | `PhrNativeBackupCatalog`, `PhrNativeRestorePlanner` | **O** at the controller | — | existing-protected + trusted infrastructure |
| Deletion cleanup job | `CleanupDeletedPhrPatientArtifactsJob` | post-authorization cleanup | — | trusted infrastructure |
| Export / backup generation jobs | `GeneratePhrExportJob`, `GeneratePhrNativeBackupJob` | post-authorization | — | trusted infrastructure |
| Restore preview / apply jobs | `PreviewPhrNativeRestoreJob`, `ApplyPhrNativeRestoreJob` | post-authorization | — | trusted infrastructure |
| Data Hub inventory | `PhrDataInventoryService` | O + R (two queries) | — | existing-protected |
| Serialized allergy payload | `AllergyResource` | — | — | trusted infrastructure (no authorization of its own; callers resolve first) |
| File storage and delivery | signed URLs, disks | separate boundary | `documents:*` / `exports:*` | **not yet verified** — out of pilot scope |

**Token abilities restrict; they never expand.** A `clinical:write` ability on a token
held by a `viewer` still cannot write: the scope check and the grant check are
independent, and both must pass. Equally, the read and write scopes are separate, and a
missing scope is a default deny.

### What a resolved patient does *not* authorize

`resolveClinicalResource` in `HandlesClinicalResourceRequests`, and every agent read and
write path, scope the record query by `patient_id` of the **resolved** patient before
`findOrFail`. The child id is therefore never a client assertion: an allergy requested
under patient A must belong to A, even when the actor holds grants on both A and B.

## Writers of patient grants, ownership, and actor/token validity

Every writer that can change who may reach a pilot patient.

### Grant rows (`phr_patient_user_access`)

| Writer | File | Authorization | Notes |
|---|---|---|---|
| Owner-grant on patient creation | `PatientController::store` | actor becomes owner | one `owner` row, in the same transaction as the patient |
| Owner-grant on agent patient creation | `AgentPatientController::store` | `patients:write`, actor becomes owner | mirrors the browser path |
| Share a patient | `PatientAccessController::store` | **actual-owner-only** | `updateOrCreate` on (patient, user); level restricted to `manager`/`viewer`; self-grant and unknown address are uniform no-ops |
| Revoke a share | `PatientAccessController::destroy` | **actual-owner-only** | refuses to delete a row at level `owner` |
| Native restore | `PhrNativeRestorePlanner` / `PhrNativeRestoreService` | actual-owner-only at the controller | blocks a restored share whose level is `owner`; shares are omitted unless explicitly requested |
| Patient deletion cascade | `PhrPatientDeletionService` + FK `cascadeOnDelete` | **actual-owner-only**, re-checked under a row lock | counts active shares and requires acknowledgement |
| Schema backfill | `2026_05_17_042849_normalize_phr_patient_schema` | migration | historical, one-time |

A grant row `$touches` its patient, so any grant change bumps `phr_patients.updated_at`
and therefore advances the agent API's patient update window.

### Ownership (`phr_patients.owner_user_id`)

Written in exactly two places — `PatientController::store` and
`AgentPatientController::store` — always to the creating actor. There is **no transfer
path**. `owner_user_id` is `$fillable` on the model, so the guard is the validated-field
allow-list: neither `StorePatientRequest` nor `UpdatePatientRequest` declares it, so
`update($request->validated())` can never carry it. The same shape protects the allergy
scope columns: `patient_id`, `user_id`, `review_status`, `import_source`, `external_id`
and `source_document_id` are all `$fillable` on `PhrAllergy`, and all absent from
`AllergyDataRules`, so `storeClinicalResource`'s `[...bound scope, ...$request->validated()]`
spread cannot be overridden by the client. **This makes the rules class, not `$fillable`,
the security boundary for mass assignment.** A future move of these fields into a rules
class would silently open reparenting.

### Actor and token validity

| Writer | File | Effect |
|---|---|---|
| Role change | `User` saved-model hook | a role that can no longer sign in revokes that account's OAuth tokens |
| Login gate on every agent request | `EnsureOAuthUserCanLogin` | re-checks `canLogin()` per request and revokes on failure |
| Self-disconnect | `AgentTokenController::destroy` | revokes one rotation family, outside the ordinary throttle bucket |
| Family revocation | `OAuthCredentialRevoker` | revokes a family or an account's credentials under a lock ordered family-root first |
| Refresh rotation | `AccountAware*Repository`, `OAuthExchangeAccountGuard` | binds credentials to the account that authorized them |
| Scope grant | authorization flow + `AgentApiScopes` | reserved scope names are not registered until the operation ships, so an old refresh token cannot gain future capabilities |
| MCP key lifecycle | `User::mcpTokenIsActive` | a token with no recorded expiry is inactive, failing closed |

Authorization is resolved **per request** from the grant rows; nothing caches a positive
permission, and no durable allow decision is serialized into a queued job. Revocation is
therefore effective on the next request. A revoke racing an in-flight write is **not**
covered by any current locking protocol between the grant writers and the allergy write
path, and no such guarantee is claimed here.

## Review lifecycle (a separate axis from access)

Write permission does not include the power to accept clinical content.

- `pending_review` is server-assigned. Every agent create writes it, and every effective
  agent edit reopens it.
- `review_status` is `prohibited` on both agent write requests — refused, never silently
  dropped, so a caller can never believe it confirmed a record.
- The browser review endpoint accepts only `confirmed` and `rejected`; a reviewer cannot
  put a record back into the queue by hand.
- The review endpoint requires **writable**, not merely readable, and resolves the
  record through the patient pair like every other write.
- Rejected records leave the working list but stay reachable with `include_rejected`.
- Exports emit only `confirmed`, non-retracted records.

## Disclosure rules that constrain any future refactor

- A write-only token receives a **receipt** — `id`, `patient_id`, `review_status`, plus
  the new opaque version — and never record contents, on create, idempotent replay or
  retraction.
- A failed precondition (`409`) discloses neither the record nor its current version.
- A denied lookup returns nothing about what it refused.
- Agent API audit rows are metadata only.
- The sharing endpoint answers identically whether or not the address belongs to an
  account, so it cannot be used to enumerate accounts.
- Retracted and soft-deleted records leave every read surface.

## Paths deliberately labelled *not yet verified*

- **File storage and delivery** — document and export blob paths, signed URLs and disk
  layout. A separate boundary, explicitly out of the pilot; its coverage remains open.
- **DICOM** — imaging routes resolve through the same service, but the viewer, volume
  cache and signed instance URLs were not examined here.
- **Cross-connection revoke/write races** — no coordinated locking protocol exists
  between grant writers and clinical writers; the SQLite suite cannot demonstrate one
  either way.
- **GenAI extraction accept** — the job is looked up before the patient is resolved. The
  patient id used for the check comes from the job's own stored context and the
  `writablePatient` call is the real gate, so no content is reachable; the lookup order
  itself was not examined further here.
- **Per-query cost** — no benchmark yet exists for authorization queries per returned
  allergy; the list path resolves parent access once and filters in SQL, but this was not
  measured.

## Characterization coverage

- `tests/Feature/PHR/PhrPatientAllergyAuthorizationCharacterizationTest.php` — session
  surface: owner, reader, writable manager, owner-labelled grant versus actual ownership,
  revoked and absent grants, wrong patient/child pair with two accessible patients,
  absent context, review restrictions, and mass assignment of scope fields.
- `tests/Feature/PHR/PhrReviewQueueTest.php` — the review queue: owner, manager and
  viewer read it (only writers get `can_manage`), no grant and a revoked grant are 404,
  another patient's rows never appear, decisions go through the owning routes, and the
  query count does not grow with the number of pending items; the patient overview covers
  only readable patients, and its query count does not grow with the number of patients.
- `tests/Feature/PHR/PhrAllergyAgentAuthorizationCharacterizationTest.php` — token
  surface: scopes restrict rather than expand, no grant, revocation, write-only receipts,
  the review lifecycle an agent may not assert, per-patient external-id namespacing, and
  absent or unusable bearers.

Existing suites that already cover neighbouring behaviour and should be run alongside:
`PhrPatientAccessTest`, `PhrPatientCrudTest`, `PhrClinicalDataTest`,
`ClinicalReviewControllerTest`, `AgentApiClinicalReadTest`, `AgentApiClinicalWriteTest`,
`AgentApiRecordLifecycleTest`.
