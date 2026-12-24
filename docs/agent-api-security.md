# Agent API security and operations

The versioned agent API is an additional bearer-token boundary around existing PHR
authorization services. It does not grant database, filesystem, shell, or blanket
account access. Every clinical operation must independently require an OAuth scope
and resolve the requested patient through `PhrPatientAccessService`.

Agent routes use the bridge's `Route::operation()` and `GateOperation` to enforce
the registry requirement instead of repeating scopes in route middleware. Existing
authentication, protected-resource binding, account eligibility, throttling, signed
URLs, patient access, and audit controls still apply. Scope refusals include the
operation id, `missing_scope` reason, missing scopes in `detail`, and an RFC 6750
`insufficient_scope` challenge. Self-revocation uses `Requirement::authenticated()`
and remains outside the ordinary traffic bucket.

The HTTP registry is derived from the same declarations used for MCP discovery and
OpenAPI. Its one dependency exception is reconciliation apply: MCP discovery
requires preview access so the client can obtain a digest; REST deliberately accepts
a digest obtained using a separate credential and requires only reconciliation write.
The existing apply controller still verifies that digest and patient write access.
Signed export and native-backup file URLs reuse their download-access operation's
registry requirement; they remain outside the published OpenAPI paths. Public
capabilities advertise implemented REST operations from the registry and preserve the
legacy `mcp.connect` alias and operation/scope response shape.

## Threat model

The primary threats are a stolen access or refresh token, a malicious OAuth client,
cross-patient identifier substitution, excessive enumeration, replayed writes, and
clinical data escaping through logs or diagnostics. The controls are short-lived
access tokens, one-use rotating refresh tokens, explicit user consent, default-deny
scopes, patient grant checks, bounded pagination, per-user throttling, idempotency and
concurrency preconditions on writes, and metadata-only audit records.
The public authorization and token endpoints have dedicated pre-authentication IP
buckets, separate from each other and from protected-resource buckets, so invalid
requests cannot create unbounded session, parsing, or transaction work.
Protected-resource pre-authentication buckets normalize numeric patient and record
path segments, preventing identifier changes from creating fresh parsing budgets.

`identity.get` (`identity:read`) also returns `provider_subject`, the caller's subject
at the trusted identity provider (null for an account not bound to it), so a connecting
application can confirm it reached the account of the person who connected. It is a
stable cross-application identifier, not a secret, but it appears only in that
authorized self-description: never in a public response, a refusal, an audit row or
a log.

Patient discovery deliberately has its own `patients:read` scope. Its response omits
the owner's user id and every grant except the caller's fixed access metadata.
Patient creation requires the separate `patients:write` scope and reuses the same
`StorePatientRequest` validation rules and `owner_user_id` plus owner-level
`PhrPatientUserAccess` grant the browser patient-management flow creates, so a token
holding only `patients:read` can never create a new patient record. It deliberately
carries no deduplication key, and its duplicate is the one that cannot be cleaned up:
a patient is the identity the rest of the surface is scoped by, and nothing in the
application merges two profiles. Its MCP tool therefore declares itself
non-idempotent rather than inheriting the catalog's default hint, so a harness is
told to confirm the person is absent instead of retrying a call whose outcome it does
not know. The
separate `clinical:read` scope permits list/get access to the fixed core-resource
allow-list only after the patient id is resolved through `PhrPatientAccessService`.
Clinical list responses are cursor-bounded to 100 rows, and source/update filters are
validated before query construction. Update windows treat a native restore's ingestion
time as an update without rewriting the archived record's full-fidelity timestamps;
the watermark lives only in the archive-excluded native identity ledger. Restore
publishing uses a short two-transaction handoff: pending identities are always treated
as new, then their ingestion timestamp and terminal restore status become visible
atomically after the patient graph commits. The fixed
catalog maps route slugs to the same
model and JSON Resource classes consumed by the browser API; route input never selects
an arbitrary class or table.

Clinical mutations require the separate `clinical:write` scope plus owner/manager
access. The write surface is a fixed allow-list covering office visits, procedures,
immunizations, medications, conditions, allergies, lab results, and vitals. Their
Laravel validation rules are shared with browser CRUD, while a typed command and write
DAO keep REST and MCP payload handling out of the persistence service. Stable external
IDs are stored under `agent-client:<OAuth client UUID>` so another client cannot claim
the same identity. Source-document IDs are resolved inside the target patient boundary.
Every mutable record exposes a durable review status and an opaque HMAC version derived
from all stored attributes; changed writes require an exact version, while an exact
replay returns `unchanged` before the conflict check. The HMAC prevents low-entropy
clinical values from being tested offline and catches same-second changes that
timestamp-only concurrency misses.

The review status is server-owned on every agent path. Upsert and update both refuse a
client-supplied `review_status` rather than ignoring it, so a caller can never believe
it confirmed a record. A created record is written as `pending_review`, and any
effective agent edit returns the record to `pending_review` — including one a reviewer
had already rejected, since re-asserting changed clinical data is a new claim. An exact
replay is settled as `unchanged` before that reopening, so a client retrying a request
that already succeeded cannot undo a human decision. Only the browser review route may
set `confirmed` or `rejected`, and it cannot return a record to the queue by hand.
Because the version HMAC covers the status column, a review decision invalidates any
version an agent was holding and forces a re-read before its next write.

Clinical exports are the reason this boundary exists: FHIR, C-CDA, and PDF are built
from confirmed records only, at a single query chokepoint, so unreviewed or rejected
machine-written data cannot leave the system. Native backups are deliberately exempt —
a backup is not a clinical export and must stay complete.

Health-log creation and entry append use the same `clinical:write` and patient-grant
boundary. They delegate to the browser's validation and health-log service through a
typed DAO. Their retry ledger stores only domain-separated HMAC external-ID/request
digests, an OAuth client UUID, and a target row reference—never the caller's raw
identifier or clinical payload. A patient row lock serializes concurrent first writes;
an exact retry returns the existing row, while a changed payload or deleted target
conflicts. Mutation identities use a dedicated `AGENT_API_MUTATION_DIGEST_KEY`, not
`APP_KEY`, so application-encryption key rotation cannot invalidate dormant retries.
The SSH deployment provisions this secret once in the persistent `.env`, validates it
on every deploy, and never prints it. The ledger cascades with patient deletion and is intentionally operational,
not part of a native patient archive.

Respiratory-event automation delegates to the same service used by the paired-device
routes. The service owns the fixed event/source allow-lists, per-event validation,
patient-scoped duplicate lookup, and accepted/duplicate/rejected results. OAuth routes
add ordinary agent scopes, bounded cursor reads, audit metadata, and no-store headers;
they do not weaken or replace the legacy device credential boundary.

An event may carry how contested the device's decision was: `runner_up_class` (an event
type, `speech` or `breathing`) with `runner_up_score`, `decision_margin` and `win_source`
(`native` or `prototype`). All four are optional and null on events from a device that does
not report them. An event with a field the service does not know is still rejected, so a
device that sends a new field to an older installation must resend that event without it.

Unified search uses a second fixed catalog of searchable columns and emits only a
concise record envelope; it never serializes raw clinical text. EOB responses likewise
omit raw parser payloads, member and tax identifiers, check numbers, and actor ids.
Evidence links are resolved from direct patient-scoped columns and fixed pivot tables,
not from a client-selected table or join.

Document metadata has an independent `documents:read` scope and omits storage paths,
storage disks, content hashes, extracted text, and actor/job identifiers. Downloading
bytes requires both a current bearer token with that scope and a one-minute signed URL
created for the same patient-scoped document. The file route pins storage to the
declared private document disk, rejects missing bytes, forces attachment disposition,
and applies no-store, sandbox, and content-sniffing protections. The signature is not
a bearer credential, and the bearer token alone cannot call the unsigned file route.

`documents.content.get` (also `documents:read`) returns a document's text inline instead
of its bytes: the file text of plain-text and markdown documents, the extracted text of
any other type, and for HTML the extracted text or the visible text from an HTML5 parse,
never markup, scripts, comments or hidden elements. Windows are counted in characters and
bounded by their JSON-escaped size, so the worst-case MCP response stays well under
`agent_api.mcp_max_response_body_bytes`. Every response marks the content as untrusted
data. A document with no text is refused with a pointer to download access.
`documents.update` needs `documents:read` and `documents:write` and the document's
current opaque version; it edits title, type, date, summary and tags only. Documents
appear in `records.search`, `timeline.list` and `changes.list` only for a token that also
holds `documents:read`, and search matches their title and summary, never their text.

Documents carry the same server-owned review status as clinical records (phr#408). An
agent's upload (multipart, MCP or signed), a document an AI read created, and a FHIR
`DocumentReference` land in `pending_review`; any effective `documents.update` returns
the document there, and an exact repeat leaves it as it is. Accepting an AI proposal does
the same when an agent accepts it through `imports.review` and it changes the document's
content; a person accepting it in the browser reviewed it, so the document keeps its
status. The browser's document payload carries the opaque version, and the Documents page
and Review page both decide against the version they loaded (409 if the document changed
since). A person's own browser upload,
an EHI export document the owner approved, and what the console commands store are
`confirmed`, as were all documents before the column existed. Only the browser review
route (`PATCH /api/phr/patients/{patient}/documents/{document}/review`, from the Review
page or the Documents page) confirms or rejects one, conditionally on a listed version.
`documents.list` filters by `review_status`, and so does `records.search` for documents.
FHIR `DocumentReference`, the C-CDA "Documents" section, the PDF summary and the export
archive's document files carry confirmed, unretracted documents only, and a record citing
a document the export leaves out is exported without its `source_document_id`. No export
marks a document PHR wrote as clinician-authenticated (no C-CDA `legalAuthenticator` or
`authenticator`). A note's cosigner, as its source recorded it, is exported as a FHIR
`authenticator` or a C-CDA Note Activity legal-authenticator participant only for a
document a source wrote (phr#409); text an agent wrote or an AI read (`source` of
`agent_upload` or `genai_import`) stays the agent's, whatever a person approved, and
carries none.

`documents.create_text` (`documents:write`, phr#409) stores an agent's markdown note as a
`.md` object through the same storage path, quota, patient write lock and client-scoped
identity as an upload, with the body as its extracted text and the note's metadata
(LOINC code verbatim, source label, author and role, cosigner, written and signed
times, docStatus, a consent's or estimate's patient signature, and an optional
`relates_to` link to the document it appends to or replaces, which must be another
document of the same patient and never close a loop). The body is at most 180,000 bytes
of UTF-8, inside the MCP request cap, and is stored byte for byte (string trimming is
off for this route). The same `external_id` with the same body is unchanged; a
different body, or the same body under another identifier, conflicts. The note lands in
`pending_review`. `documents.update` edits the same metadata and link, and an effective
change of either reopens review.

Document creation separately requires `documents:write` plus owner/manager access. The
browser and agent controllers share one upload service, validation request, canonical
storage-key builder, and patient artifact write lock. Agent uploads require a stable
external ID namespaced to the OAuth client. Inside the patient lock, an exact identity
and hash is an unchanged retry, while a changed hash for the identity or a second
identity with the same hash in that client namespace conflicts without writing another
row or blob. A composite patient/source/hash index supports that bounded
deduplication lookup. MCP materializes its size-limited base64 input only for the
duration of the internal multipart REST subrequest and removes the temporary file in a
finally block; larger uploads stay on the ordinary multipart endpoint.
Upload responses also preserve scope separation: write-only tokens receive an opaque
document ID and processing state, while title, summary, dates, tags, filenames, and
other document metadata remain behind `documents:read`.

Structured imports retain the same scope split. `imports:write` permits queueing,
bounded retries, and terminal proposal decisions but does not reveal extracted data;
`imports:read` is required to list jobs or inspect proposals. The review response
carries counts only: an import result also holds free-text importer warnings, which
the EOB importers populate with claim numbers and parser exception text, and those
must not cross the agent boundary. The controller allow-lists the four counts and the
closed response envelope refuses anything else, so a warning added to that result
later fails rather than being forwarded. A failed job is represented
by a stable failure code rather than its stored provider error or raw response. Retry
clears stale, unreviewed output before redispatch and refuses exhausted or already
reviewed jobs. Import creation reuses the browser staging service, pins document reads
to the owned document disk, cleans unpublished staging bytes on failure, and relies on
the existing pending-job recovery command if queue dispatch is temporarily unavailable.

Administrative EOB reconciliation has a separate, opt-in privilege boundary. The
`reconciliation:read` scope returns a dry-run plan containing only deterministic
counts and a SHA-256 confirmation digest; it never returns claims, provider names, or
record content. `reconciliation:write` additionally requires owner/manager patient
access and can apply only a supplied digest. The service recalculates that plan inside
the mutation transaction and fails closed with a conflict if it changed, so an agent
cannot apply a plan it did not explicitly preview. Both operations use the existing
Meritain and Delta Dental reconcilers and the ordinary metadata-only agent audit.

Exports and native backups have their own `exports:read` and `exports:write` scopes,
and intentionally remain owner-only like the browser Data Hub. The write scope queues
the existing asynchronous builders; the read scope returns bounded status metadata and
can create a one-minute signed download URL. That URL still requires the same bearer
token and read scope, so it is not a transferable file credential. Agent responses
exclude storage paths, requestor identity, filenames, backend error text, native archive
hashes, and record counts.

`changes.list` is the incremental clinical synchronization surface. It is bounded
to the same fixed clinical resource catalog as search, requires `clinical:read`, and
returns an opaque cursor plus a snapshot watermark. A client retains that watermark
for every following cursor page, avoiding skips caused by writes that arrive mid-sync.
The feed returns the normal concise record projection for current data and a minimal
tombstone for soft-deleted or source-retracted records; it never asks an agent to infer
removal from an absent list item.

External-ID resolution is a read, not a shortcut into the write surface. It matches on
the same composite identity the upsert writes -- patient, client-namespaced import
source, external ID -- so a connection can only ever resolve records it wrote itself. A
record written by another OAuth client, or created in the browser, is reported as
unresolved rather than as a foreign hit: reporting the difference would disclose that
another integration holds that identifier. The response carries record ID, opaque
version, review status, and update timestamp only, which is enough to decide skip,
update, or leave alone without returning clinical content, and is why `clinical:read`
alone is sufficient. The batch is capped so one cheap call cannot scan an unbounded
slice of a patient's records.

Resolution is also how a client honors a human's rejection. A resolved record reporting
`rejected` was refused by a reviewer; re-asserting the same clinical data is a no-op that
preserves that decision, but pushing changed data deliberately reopens review. A sync
loop that ignores `review_status` and re-pushes edited content will reopen review on
every pass, so clients are expected to read the field they are given here.

Records carry a lifecycle beyond present-or-absent. A person deleting a record in
the browser now soft-deletes it, so the removal is recorded rather than erased; an
integration may withdraw a record it wrote through `clinical.retract`, scoped to its
own import namespace, with the same version precondition an update takes. Neither is
`review_status = rejected`, which records a human refusing the content. Retraction is
the source taking back a claim it made in error and never means the record is absent
from a later export -- institutions age data out past their own retention policies,
so absence from a newer import is not evidence about a record's correctness, and an
agent must never infer removal from it. A record another integration wrote, or a
person created in the browser, reports 404 rather than 403, for the same reason
resolution reports foreign hits as unresolved.

Withdrawn records leave the agent list and get, search, timeline, the browser working
list, and clinical exports, including where a human had already confirmed them: a
confirmation is not a licence to keep exporting a claim its source has taken back.
They stay in native backups, which read raw tables so an archive remains complete.
Their identity stays reserved, so an ordinary upsert conflicts instead of reviving a
record a person deleted or a source withdrew, and resolution reports them with their
lifecycle rather than as unresolved -- which is how a re-importing client learns not
to re-add what the patient removed.

### Agent deletes and the delete scopes (#441)

An agent may delete what the person could delete in the browser, by the browser's own
delete. Destructive access is its own consent: `clinical:delete` (clinical records,
health logs and entries, respiratory device events) and `documents:delete` (documents)
are granted apart from `clinical:write` and `documents:write`, so a client allowed to
add and correct records cannot remove them unless the person allowed that too. No
earlier grant includes them: a refresh token keeps the scopes it was issued with, and
without them the delete tools are absent from `tools/list` and the REST routes answer
403. Each delete also needs the matching read scope, because the record ID and version
it requires come from a read.

`clinical.delete` (`DELETE /patients/{patient}/{resource}/{record}`, every writable
clinical type) and `documents.delete` soft-delete (`deleted_at`) a record of the resolved,
writable patient whoever wrote it, a person in the browser included, unlike
`clinical.retract`, which stays within the caller's own import namespace. The record's
current version is checked under its row lock before anything changes (409 otherwise,
disclosing nothing). The model's own delete runs, with its events, and then what the
browser's delete does beyond them (a prescription fill releases the medication only it
kept alive), so both paths leave the same rows; links to the record (encounter links,
episode groupings, transitions naming a deleted medication) stay as the browser leaves
them. The response is the deleted tombstone `changes.list` reports from then on, never
the record's content. A record already deleted answers `unchanged` whatever version is
sent, so a retry after a lost response settles; that answer discloses only the
tombstone the change feed already shows.

Health logs and their entries are soft-deleted too (#444): `health_logs.delete` and
`health_log_entries.delete` answer with a tombstone, a repeat answers `unchanged` (an
entry of a deleted log answers 404: the delete locks the log first, then the entry), and a
log takes every entry still in it with it, at the same moment, so `changes.list` reports
a tombstone for each. A log's name is unique for its patient among standing logs only:
the unique index is `(patient_id, name, name_reserved)`, where `name_reserved` is true
while the log stands and cleared when it is deleted. MariaDB, SQLite and PostgreSQL all
treat NULLs as distinct in a unique index, so a deleted log never blocks its name, while
the database still refuses two standing logs of one name. It is a plain column rather
than a generated one, because SQLite cannot add a stored generated column to an existing
table and a native backup restores plain columns as written; an archive written before
it restores every log as standing.

Respiratory events have no `deleted_at`: the browser removes them outright.
`respiratory_events.delete` does exactly that, by the device's event UUIDs in a batch of
at most 500, each answering `deleted` or `not_found`, as in the browser.
`respiratory_events.ingest` checks the whole call against its input schema first, so one
value outside it refuses the call and stores nothing; `ingest-batch` over REST validates
per event and rejects only that one.

EOBs (#444) are soft-deleted in the browser (the EOB page's delete) and by `eobs.delete`
(`clinical:read` and `clinical:delete`: EOB writes use `clinical:write`, and every clinical
delete is granted apart from it). The claim leaves every read, list and the fill linker,
and `changes.list` reports its tombstone. What hangs off it is kept but no longer counts,
the same rule every soft-deleted record follows, so a native backup holds the claim and
its links exactly as they were:
- its lines and correction history stay stored and leave every read with the claim;
- visit and procedure links (`phr_office_visit_eobs`, `phr_procedure_eobs`) stay, and
  every read leaves the deleted claim out;
- a fill a person or client linked to one of its lines keeps that evidence row, which no
  read reports, and the fill's `updated_at` moves so a syncing client sees the change; the
  fill linker's own automatic links are derived rows, and the linker, which no longer sees
  the claim, withdraws them after the delete commits, freeing the fill for another claim;
- a new link to the claim or one of its lines is refused, and the same claim is not
  brought back: `eobs.upsert` and `eobs.import` answer 409 for it, by external ID,
  fingerprint or claim number, and the console importers skip it.

### What connected apps changed, and restoring deleted records (#468)

Every record a connected app creates, updates, deletes, restores or retracts, every link
it makes or removes, and every review decision it relays (an import proposal accepted or
rejected, a fill's answer about its claim) is written to `phr_agent_record_changes`: one
row per record per request, naming the patient, the record's type and id, the action, the
OAuth client (and its name at the time), the person whose grant it used, the record's
opaque version before and after, and the request id `agent_api_audits` carries. No
clinical value is stored. The rows are written by the records' own model events (links
and decisions by the services that make them), so inside the write's transaction: a write
that is refused (403, 404, 409, 422) or rolls back leaves none. Only requests that came in
through the agent API are recorded, never a person's browser change, a queued job or a
console command. A save that leaves the record's version as it was (a touch) is not a
change. A health log's delete is one row for the log; the entries deleted with it carry
its `deletion_id`, which is how they are attributed to it and brought back with it (#476).
A document's addendum or amendment link is a row of its own; a change to it alone is
recorded where it is made (`PhrDocumentRelations`), as one update of the document with its
versions before and after, even when the document's own columns and `updated_at` do not
move.
`phr:agent-api:prune-record-changes` (daily) deletes rows older than
`AGENT_API_RECORD_CHANGE_RETENTION_DAYS` (730 by default). A native backup carries the rows
without their record ids, which are not portable.

People's access is recorded separately (#492), for the History page's Access view, which
the owner and managers see. `phr_patient_access_events` holds one row per person, patient,
kind (`viewed`, `downloaded`, `exported`, `backed_up`) and resource type and id, within
`PHR_ACCESS_EVENT_DEDUP_MINUTES` (10): no request content, address or user agent. The
`RecordPhrPatientAccess` middleware on the `web` group records the browser's patient-scoped
reads, by route name, after a 2xx answer, and `PhrPreloadBuilder` records the same reads when
a page's first load inlines them (one mapping, `PhrPatientAccessRecorder::recordRead()`); the
document, export and native backup controllers record a file opened or downloaded, an export
and a backup. `/api/v1` is not in the `web` group, and a request `AuthenticateWebOrMcpRequest`
authenticated with a device or MCP token is skipped (a session request is recorded whatever
header it carries), so connected apps and paired devices, audited above, are not counted twice. The owner's own access is recorded only while someone
else has access to the patient. A failed write is logged without its message and never fails
the request. `phr:access-events:prune` (daily) deletes rows older than
`PHR_ACCESS_EVENT_RETENTION_DAYS` (365 by default); deleting the patient removes them, and a
native backup leaves them out.

A deleted tombstone in `changes.list` (and a delete's answer) now carries a `version`: a
keyed hash of the type, id, deletion time and deletion identity. Every soft delete sets a
new `deletion_id` (a UUID) beside `deleted_at`, which resolves only to the second, so the
version changes when a restored record is deleted again, even within the same second, and
a delayed restore carrying the earlier tombstone is refused with 409 (#476). A restore
clears it. A record deleted before the column existed has none, and its tombstone keeps
the version it had. `records.restore` (`POST /patients/{patient}/records/restore`) takes the
type, id and that version and undoes the delete, whoever made it. Restoring is granted
with deleting: `clinical:delete` for every type but documents, `documents:delete` for a
document (the operation accepts either scope and the route checks the one the type
needs). It needs edit access to the patient, as every write does; a viewer is refused
and another patient's id answers 404. A restored record returns pending review,
reappears in every read and in `changes.list` as an upsert; its links were never removed,
so they count again. A health log brings back the entries deleted with it, a fill the
medication its delete released, and an EOB's claim linking runs again as for an import.
What went with a delete is recorded at delete time, not inferred: the log's entries and the
released medication take the delete's `deletion_id`, so an entry or a medication someone
deleted on its own, even in the same second, is not brought back. A deletion made before
`deletion_id` existed has none on either side, and only then are its members read the old
way, as the rows deleted in the same second. A restore is a lifecycle change, not an edit:
a medication a fill created and nobody edited (`phr_medications.edited_at`, set only when
its content changes) is still withdrawn when the restored fill is deleted, retracted or
moved again.
A restore that would clash with a standing record is refused with 409 and a `reason`,
changing nothing: `name_reserved`, `external_id_taken`, `duplicate_file`, or
`parent_deleted` (an entry whose log is deleted). A record that already stands answers
`unchanged`. People who can edit the patient restore from its History page, which also
lists the change rows; the browser restore is not itself recorded as an app's change.

#### Purging deleted records (#469)

A deleted record is restorable only for `PHR_DELETED_RECORD_RETENTION_DAYS` (30 by default)
after its delete. `phr:deleted-records:purge` (daily, through the uptime wrapper) then
removes it for good: the row, and the rows that exist only for it (an EOB's lines,
correction history and visit and procedure links; a document's addendum link, encounter and
EHI evidence links, its stored object and any blob migration copy; a fill's evidence; a
log's entries; a visit's encounter, care team, DICOM and episode links; the other records'
encounter and EHI links), plus a standing fill's evidence row that linked it to a purged
claim line or document. Every type `changes.list` follows is covered, children first. 0
turns it off.

- Each record goes in its own transaction, after its patient row and then the record are
  locked and re-read: one restored since it was listed is left alone, and a patient whose
  native restore is being previewed, queued or applied is skipped until it finishes. So is
  a patient whose native backup is being built (processing, within its 15-minute lease, as
  patient deletion checks it), since the build reads documents' files after its snapshot
  closes (#478). A build moves to processing under the same patient lock, so it cannot
  start while one of that patient's records is being purged.
- A record is held while removing it would remove or change a record that stands or was
  deleted within the window: a medication a transition or a fill names, a visit a
  transition names, a log with such an entry. Pointers from standing records (an addendum's
  original, a fill evidence row's related fill) are cleared by their foreign keys, as for
  any hard delete, and a record's source document (`source_document_id`, which on most
  types has no foreign key) by the purge itself, so no record is left naming one that is
  gone (#489). A record whose source document goes moves its `updated_at` so a syncing
  client sees it, and so does a document whose addendum original goes. So does a standing
  fill that listed a purged document among its `evidence_document_ids` (#478): it appears
  in `changes.list` and `updated_after` again, without the document. That holds as well
  when the evidence row also names a claim line, and so stays without the document (#496).
- At most `PHR_DELETED_RECORD_PURGE_MAX_PER_RUN` (2000) records go per run. Each run logs
  counts per type (due, purged, held, waiting for a restore, failed) and nothing else.
  A record whose purge fails is logged too (#490): its type, id and patient id, the
  exception's class and, for a database error, its SQLSTATE and driver code, never the
  exception's message or the query's bindings. The first 20 of a run are logged one by
  one; the rest are counted and the count is logged once at the end of the run.
- A purged record leaves a row in `phr_purged_records` (patient, type, id, when it was
  deleted and purged). `records.restore` and the History page refuse it with 409 and reason
  `purged`, and so they do a record that is due but not yet reached. The Deleted records
  page shows when each record will be removed (`purge_at`).
- The connected-app change log keeps its rows, which name the record by type and id, and
  the record's native identity is kept, as for any record-level delete.
- `changes.list` reports a tombstone only while the record is stored: a client that syncs
  less often than the window misses the delete of a record purged in between and should
  re-read in full.
- A native backup holds the rows it held, but the purge takes priority over it (#478).
  Restoring a backup into the patient a record was purged from does not recreate it,
  whether the backup was taken before the record was deleted or after: the restore plan
  looks each archived record's native identity up in `phr_purged_records`, leaves out a
  purged one and the rows that existed only for it (a log's entries, a claim's lines, a
  document's file and links), restores an optional link to it as none, and reports how many
  it left out (`purged_count`, a count only). A standing row the purge moved (a record
  whose source document it purged, a document whose addendum original it purged, a fill
  whose document evidence it purged) is recorded in
  `phr_purge_touches` with its `updated_at` before and after (#480), so the plan compares it
  as it was before the purge and an older backup restores over it without a conflict; a
  fill's evidence row from a purged document is not brought back, and one that stayed
  for its claim line is restored without the document. Only that `updated_at`
  is discounted, and only while the row still has the value the purge wrote: an edit before
  or after the purge, or a source a person removed, still conflicts. A record the archive holds deleted and that
  is now past the window but not yet purged is restored deleted, and the restore purges that
  patient's due records as soon as it completes: such a record is never restorable, so it
  is never resurrected.

`changes.list`, `records.search` and `timeline.list` follow EOBs, medication transitions,
health logs and health log entries as well as the clinical types; `resource_type` takes
at most as many types as there are.

Deleting a patient is not an agent operation. It stays the owner-only browser workflow
with a deletion preview digest and a typed confirmation. `patients.update` (`patients:read`
and `patients:write`, owner or manager access) edits the fields the browser's patient
edit allows, except real names, which only a person sets because they route documents
to a chart; it is versioned like every other update. `health_logs.update` and
`health_log_entries.update` (`clinical:read` and `clinical:write`) edit a log or entry by
its current version with the browser's validation. A log's version excludes its entry
count, its latest entry time and its `updated_at`, which an entry moves whenever it is
added, edited or deleted (#446), so no entry change makes a held log version stale; an
edit of the log's own fields still does.

MCP output schemas are the REST response contract rather than a second one. Each
tool declares the versioned operation it mirrors, and its schema is the transitive
closure of that operation's OpenAPI response component packaged into local `$defs`,
so nothing resolves against the published document at runtime. There is no
permissive fallback: an operation with no declared response component fails when
the server is built. Structured content is validated on every successful call and
withheld when it does not match, which makes the document an enforced contract
instead of documentation. A validation failure returns a generic error and records
only the tool name, schema id, and failing keywords -- never the data or the
validator's JSON pointers, which for a map keyed by external ID contain a
caller-chosen identifier.

The agent audit table intentionally excludes request URLs, route parameters, query
strings, request and response bodies, filenames, error messages, IP addresses, and
user agents. It records only an opaque request UUID, actor/client/token references,
the fixed route name, method, status, duration, and timestamp. Application and OAuth
errors must remain generic; operational logs must never include bearer credentials or
clinical payloads. Repeated 429 responses are atomically sampled to one audit per
actor, route, and UTC minute, and metadata audits are pruned after 365 days by default.

## Finance projection (`billing:read`)

A finance consumer receives claim-level financial metadata through `billing:read` instead
of `clinical:read`. Only `eobs.list` and `eobs.get` accept it as an alternative to
`clinical:read`; `patients.list` and `patients.get` accept it instead of `patients:read`.
Capabilities report those alternatives with `any_scopes`. Broader clinical and patient
scopes retain their existing projections.

The billing-only projection is an exact allow-list:

- EOBs: `id`, `public_id`, `patient_public_id`, `updated_at`, `claim_category`,
  `service_start`, `service_end`, `processed_date`, `provider_name`, `total_charges`,
  `total_accepted_fee`, `total_plan_payment`, `total_deductible_applied`,
  `total_copay_applied`, `total_patient_responsibility`, `currency`,
  `source_document_public_id` and `source_document_sha256`.
- `claim_category` is exactly `medical`, `pharmacy` or `dental_vision`. PHR maps dental
  and vision to `dental_vision`, pharmacy to `pharmacy`, and all other claim types to
  `medical`; raw claim types never pass through.
- Dates and totals describe the whole claim, not its service lines. The payee name is
  the only provider attribute. Patient responsibility is an expected amount, never
  evidence that a payment was made. EOBs currently store no currency, so `currency`
  is explicitly null rather than guessed. A consumer must handle that unknown value.
- Patients: `id` and `public_id` only. Labels and access levels stay inside PHR.
  Billing-only lists accept pagination, but refuse archive-state and update-window
  filters so result membership cannot disclose excluded state or timestamps.
- Source documents: their opaque public id and stored SHA-256, never file contents,
  filenames or download access. Both are null without a current source document
  belonging to the same patient; a document without a recorded hash has a null hash.
  Viewing evidence opens the authenticated `/eobs/{public_id}` browser link in PHR.
  Source hash, patient reassignment and restore changes advance the referencing EOB's
  `updated_at`; deletion does so before a permanent delete clears the source foreign
  key. Incremental EOB windows therefore include a changed or missing source without
  exposing unrelated document-title edits. Raw native restores retain the existing
  restore-identity window handling.

`eob_lines.list`, `documents.download_access.create` and signed document downloads
require their broader clinical/document scopes. A signature obtained by another
credential does not grant a billing-only caller document access. EOB list filters
for raw claim type, import source and source-document integer id are refused for
billing-only callers so they cannot reconstruct excluded fields through filtering.
Their date filters use processed date only, without the clinical projection's
submission/print-date fallback.

Procedure and revenue codes, line descriptions, diagnoses, notes, plan, administrator,
carrier and member details are never returned to it, and every other clinical
operation (search, timeline, change feed, evidence links, EOB lines and clinical
records) refuses it. Patient access still applies to every request. The scope is
REST-only: the MCP resource neither advertises nor accepts it. It is granted to an
application-registered (first-party) client only: self-registration refuses it as
`invalid_client_metadata` and leaves it out of the default ceiling, the authorization
endpoint therefore refuses it for such a client, and Passport drops it from any token
issued to a dynamically registered client even if a stored ceiling names it.

### Patient selection and delegated billing consent

A registered authorization-code client requests `patient_select=1` together with
`billing:read`. This forces a patient picker even when the ordinary client consent
could be reused silently. It adds no new OAuth scope. The picker shows names only
inside PHR, and offers patients the signed-in person owns or manages. Viewer grants
cannot authorize onward billing access. The person chooses exactly one patient;
missing, malformed, inaccessible or no-longer-manageable choices are refused before
issuing a code. The selection mode is bound to Passport's authorization session and
approval token, rather than trusted from an approval form flag. A failed approval
consumes that form; retry requires a fresh authorization request, and replaying
the earlier approval is refused.

A successful token response adds `patient`, that patient's opaque `public_id`, without
names or access levels. Clients must retain their ordinary PKCE, state and exact-issuer
checks. Each round trip adds a patient to the same person's client/resource consent
set; existing tokens can read the client's currently selected set, not just the patient
selected in that token's round trip. Only the selected id is returned as OAuth context.
A client cannot select someone merely because another user granted that client access.

`patients.list` filters to that consent set and current owner/manager access.
`patients.get`, `eobs.list` and `eobs.get` return 404 for an unknown, unselected, revoked
or no-longer-manageable patient. These billing-endpoint checks also apply when the
credential has clinical or patient scopes; clinical-only operations retain their
existing access behavior. Legacy billing credentials and personal tokens without
applicable patient consent receive no implicit patient access. The existing exact
billing projection and document-download separation still apply.

`DELETE /api/v1/oauth/consent/patients/{patient_public_id}` withdraws only the calling
client's grant for that patient. It returns 204 for an unknown or already-withdrawn
choice too. Either accepted REST- or MCP-bound credential for that same person and
client withdraws the REST billing grant. Other selected patients and the client's
credentials remain usable.
Refresh returns the original selected context only while that consent and current
access remain valid; otherwise it omits `patient` and keeps the other grants usable.
An authorization code selected before revocation/regrant cannot mint the older
selection. Full-client revocation uses the existing consent-version fence, so later
client reauthorization never revives older patient choices without another selection.

Patient consent is keyed by native public identity, not integer routing id, and thus
survives native restore renumbering. Restored data still needs the current person's
owner/manager access; matching a public id alone grants nothing.

The unauthenticated capabilities response advertises the fixed contract at
`oauth.billing_patient_consent`:

```json
{
  "version": 1,
  "authorization_parameter": "patient_select",
  "token_response_parameter": "patient",
  "patient_identifiers": "public_id",
  "selection_roles": ["owner", "manager"]
}
```

Version 1 guarantees the picker/context, durable per-client patient set and revocation,
stable opaque identifiers, and the minimized claim-level billing projection above
with no document downloads. A consumer can require this signal at connect time and
before syncing; generic `api_version: v1` or OpenAPI `info.version: 1.0.0` does not prove
these guarantees. Missing or unsupported consent-contract versions must be treated
as unsupported by consumers that depend on them. The existing clinical-agent
`workflow.patient_selection` guidance is unchanged.

## Token lifecycle

Interactive clients use Authorization Code with S256 PKCE. Access tokens expire after
15 minutes. Refresh tokens expire after 30 days and are revoked when exchanged, so a
successful refresh rotates the credential. Password and implicit grants are disabled.
Each rotation family has a dedicated database row used as its stable lock. Family-aware
pruning retains that lock plus every parent and consumed refresh row while any successor
can remain active, so long-lived clients keep the advertised refresh behavior and replay
can revoke the entire family, including any successor issued from a stolen token.
Deployment verifies that the persisted signing pair is matching RSA key material
with a modulus of at least 2048 bits before the application is activated.

The client can immediately disconnect itself with `DELETE /api/v1/oauth/token`; any
authenticated token may revoke itself even without an identity scope. This serializes
against refresh rotation and revokes the presented token's entire rotation family.
`DELETE /api/v1/oauth/consent` disconnects the client completely: the person's consent
for it is withdrawn on every resource and all of its codes, access tokens and refresh
tokens for that person are revoked, so reconnecting shows the consent screen again. A
personal API token calling it revokes only itself.

### Durable consent

Approving the consent screen records `oauth_client_consents` (person, client,
protected resource, approved scopes, `version`, `revoked_at`); a later approval adds
scopes, and one after a revocation replaces them. Passport's own "already granted"
shortcut only sees unexpired access tokens, so it is additionally held to an unrevoked
consent covering the request on the same resource. A client listed in
`AGENT_API_FIRST_PARTY_OAUTH_CLIENTS` (confidential, authorization-code only, never
dynamically registered; registered with `phr:agent-api:register-first-party-client`)
skips the screen only when such a consent already covers every requested scope; asking
for more, another resource, or after a revocation shows it again.

The consent `version` is a fence, like `oauth_security_version`: it is stamped on each
authorization code, rotation family and access token, and code exchange and refresh
compare the stamp with the current unrevoked consent before the grant is recorded for
issuance, revoking the code or family on a mismatch. A code without a stamp is never
exchangeable, and a family only matches a grant with the same version. Revocation
(`OAuthCredentialRevoker::revokeClientConsent`) runs in one transaction: lock the
consent rows and bump `version` first, then revoke the client's authorization codes
(waiting out any exchange holding one), then its families and every token. After an
exchange commits, the token endpoint re-reads the consent and revokes a family issued
under an older version that the sweep could not yet see, answering `invalid_grant`.
Live authorization-code families from before consent was recorded were adopted as
version 1 of a consent for their own scopes and resource by the migration.

The token endpoint refuses `grant_type=client_credentials` outright (every PHR
credential acts for a person), and authorization responses carry RFC 9207 `iss`,
advertised as `authorization_response_iss_parameter_supported`.
Disabling or deleting
an account revokes all of its token families, and the bearer/refresh paths also reject
an account that no longer has login permission. An account
operator can also revoke a client token from the application database using Passport's
token models. If a signing key may have escaped, revoke all active OAuth tokens before
replacing the key pair. Key replacement invalidates every outstanding access token and
must be treated as an incident response action, not a routine deploy step.

Dynamic registration is limited to public clients: the endpoint never issues a client
secret and accepts only authorization-code plus refresh grants. Redirects must be HTTPS
or HTTP loopback URLs and remain exact-match inputs to Passport. Registration is
IP-throttled, bounded to small JSON requests, and unused registrations are removed after
24 hours. There are two protected resources, each with its own RFC 9728 document at
its path-inserted URL and its own scope ceiling: REST at `APP_URL/api/v1` (every module
scope; an omitted `resource` means this one) and MCP at `APP_URL/api/v1/mcp` (`mcp:use`
plus the module scopes its tools require). MCP authorization requests must name the MCP
resource, since the REST ceiling never admits `mcp:use`. The audience is persisted on
the authorization code and access-token row, checked again at code exchange and refresh
(a mismatch is refused without consuming the code or refresh token), and never derived
from a bearer token supplied by a different resource server. A credential is accepted
only on routes expecting its resource, with one deliberate exception: the routes an MCP
tool hands to its client to call directly with the connection's credential (OAuth-bound
file downloads, the DICOM multipart upload, the GenAI queue and self-revocation) accept
either audience. Each 401 names the metadata of the route's own resource.

The MCP Streamable HTTP endpoint adds `mcp:use` as an independent connection scope;
every tool call still passes through the underlying REST route's narrower data scope.
Its fixed tool catalog delegates to a typed DAO and cookie-free internal REST transport,
so it reuses route validation, patient authorization, serializers, throttles, and audit
middleware instead of becoming a second clinical implementation. The scoped request
context is restored after each subrequest. Browser session cookies are never copied.
The MCP initialize response also supplies the operational workflow: discover OAuth
metadata with Authorization Code plus S256 PKCE, call `identity.get` and then
`patients.list`, confirm the chosen patient with `patients.get`, and use deterministic
client-scoped identities with read-before-write and version preconditions. It
front-loads the identity, deduplication, version, and review-state rules that a harness
must see before acting. Clients that implement MCP prompts can additionally expose the
guided `safely-update-clinical-record` and `review-import-proposal` workflows. Finding a
patient from a source document (`patients.list` with `name` and `birth_date`) treats the
display name as a possible nickname: it also matches the real names a person listed for
the patient, and a printed birth date is enough on its own unless another patient on the
login shares it or the printed name belongs to someone else. Those checks cover the whole
login, including patients the request cannot see, so a limited client is refused rather
than handed a twin's document, without learning who the other patient is. Real names
decide which chart a document lands on, so only a person sets them; a name an agent sends
when creating a patient is ignored. This
gives an agent enough protocol context to select a patient safely without inferring ids
from an external source. `tools/list`, prompt registration, and initialization guidance
are filtered to the token's OpenAPI-declared scopes, while the delegated REST route
remains the enforcement boundary. Large evidence files use the ordinary authenticated
multipart REST upload; the bounded MCP base64 tool is reserved for small documents.
The same boundary applies to DICOM: `dicom_studies.list/get` and
`dicom_series.list` return only bounded metadata and counts, never pixels, instance
metadata, source paths, or object keys. DICOM writes use the existing
patient-authorized per-file session processor;
large instances stay on its multipart REST endpoint, while MCP can bridge only a
small base64 instance into an already-open session. Agent session responses exclude
uploader identity, manifests, skipped source paths, and parser errors.
The same MCP adapter exposes `reconciliations.preview` and
`reconciliations.apply`; it delegates to those scoped REST endpoints rather than
calling reconcilers or models directly.
It likewise exposes the asynchronous export and native-backup status/request/download
access tools through the typed REST client; raw archive bytes are never returned as MCP
tool content.
The `changes.list` tool uses the same REST feed and tells clients to carry the returned
watermark across all cursor pages, rather than implementing a second synchronization
path in the MCP server.

### MCP toolsets

`tools/list` shows a small core in every session: `identity.get`, `capabilities.get`,
`patients.list`, `patients.get`, `records.search`, `timeline.list`, `changes.list`,
`clinical.get`, `clinical.list`, and `toolsets.list`, `toolsets.enable` and
`toolsets.disable`. Every other tool belongs to exactly one named toolset
(`clinical_writes`, `patients`, `documents`, `labs`, `medications`, `encounters`, `episodes`,
`eobs`, `imports`, `imaging`, `exports`, `health_logs`, `reminders`, `respiratory`, `genai`). One
rule in `App\Services\Mcp\AgentMcpToolsets::toolsetFor()` assigns it by the tool's
resource (its name before the first dot), so a new tool on an existing resource joins
that resource's toolset; a tool on an unmapped resource fails the server build and the
membership test. For a full-scope token this cuts `tools/list` from 97 tools (about
290 KB) to 12 (about 28 KB).

Listing is about context size, never permission. Scope filtering runs first:
`toolsets.list` offers only toolsets holding a tool the token may call, enabling one
grants nothing, and every authorized tool stays registered, so a client that calls a
tool by name from an older list keeps working whether or not the tool is listed. An
unauthorized tool is not registered and its call fails as before.

`toolsets.enable` records the toolset names in the MCP session (the same
token-namespaced, 30-minute cache entry as protocol negotiation, keyed by
`Mcp-Session-Id`; at most the fixed list of toolset names, never tool arguments or
results), returns the enabled tools' names and short descriptions, and, when the
request's `Accept` includes `text/event-stream`, answers on an event stream that carries
`notifications/tools/list_changed` ahead of the result. A client that accepts JSON only
gets the result alone with `notified: false` and should list tools again.
`toolsets.disable` is the reverse. The SDK drops `listChanged` from a handshake-era
`initialize`, so PHR decorates its initialize handler to announce `tools.listChanged`
while the session lists by toolset; `server/discover` reports the same capabilities.

A connection whose tools fall in a single toolset (a GenAI worker token, for example)
lists everything with no toolsets tools, since there is nothing to choose. A client that
cannot refresh its tool list connects to `APP_URL/api/v1/mcp?toolsets=all`, which lists
every authorized tool exactly as before toolsets existed and announces no list changes;
the OAuth resource stays `APP_URL/api/v1/mcp` (the authorization server refuses a
resource with a query). The ChatGPT plugin uses it, because ChatGPT keeps the tool list
it read when the connector was added. `AGENT_API_MCP_TOOL_LISTING=all` does the same for
every connection on a deployment.

The transport is locked to `bherila/mcp-laravel-bridge` v0.7.0 and the official
`mcp/sdk` v0.10.0. Its hardened Laravel edge profile compares a
present browser Origin as an exact scheme/host/port origin, validates the service Host
independently against `APP_URL`, the OAuth resource, or an explicit service-authority
allow-list, rejects query-string credentials before authentication, and applies the
SDK's version-appropriate protocol lifecycle middleware; the deployed handshake and
regression suite exercise MCP protocol `2025-06-18`. Browser origins never expand
the service Host allow-list. Request bodies default to a 256 KiB ceiling and complete
non-streamed responses to 1 MiB; native clients without Origin remain supported. MCP sessions
expire after 30 minutes and use an
irreversible token-derived cache namespace, preventing a session UUID from crossing token
boundaries. Each session is also bound to the credential that opened it (a one-way hash
passed to the SDK as the session principal), so another credential's request is answered
`404` even if it reaches the session; a new access token opens a new session. A JSON-RPC
batch (any JSON array body) is refused with `400` and `-32600` by the bridge edge, before
authentication, and a `tools/call` whose `arguments` is `[]` gets `-32602`. Session state contains protocol negotiation and the names of the toolsets the session enabled, nothing else. The SDK receives a null
logger because its debug logger includes tool arguments and results; application logs and
default traces therefore cannot acquire clinical payloads through the MCP layer.

Production signing keys live only in `storage/app/private/oauth`, outside the deployed
repository contents. Deployment creates them once when both are absent, preserves them
on later rsyncs, rejects a partial key pair, and never prints key material.

## Release invariants

- Declare each route in `AgentRestDocumentation` (its schemas in the OpenAPI document's
  components), regenerate the checked document, and add it to the capabilities response.
- Require the narrowest applicable scope on the route.
- Resolve every patient identifier through the shared patient-access service.
- Keep list responses cursor-paginated with a maximum page size of 100.
- Test unauthorized patients, missing scopes, expired/revoked tokens, rate limits,
  metadata-only audit fields, and PHI-safe failures for each representative flow.
- Never add clinical values, identifiers, filenames, object keys, or token material to
  logs, telemetry, audit rows, tests, or public review artifacts.
- Keep `review_status` off every agent write schema. A new agent-writable resource must
  default to `pending_review` and must be filtered out of clinical exports until a human
  confirms it.
- Keep external-ID resolution scoped to the caller's own import source, and keep its
  response free of clinical content. A resolver that reports foreign hits leaks the
  existence of another integration's records.
- Declare a write tool's idempotency honestly. A create with no deduplication key
  must set `idempotent: false`, because `idempotentHint` is what tells a harness a
  retry after an unknown outcome is safe.
- Give every MCP tool an output schema derived from the REST operation it mirrors,
  and never a permissive one. A new tool needs its operation's response component in
  the OpenAPI document before it can be served at all.
- Describe a response the way it is actually serialized. The agent-owned controllers
  emit RFC 3339; the shared browser resources emit `Y-m-d H:i:s` and must use the
  LocalDateTime component. Labelling the latter `format: date-time` is a false
  contract that only strict validation catches.
- Add a property to a closed response envelope only alongside the release that
  emits it, or reserve it in advance. Clients validating the older schema reject the
  newer response.
- Keep a withdrawn record out of every path that presents current clinical data, and
  out of none of the paths that preserve history. A new read path over an
  agent-writable resource must filter the lifecycle; a new archive path must not.
- Never treat absence from an import as deletion, and never expose an operation that
  would let a client do so.
- Treat `external_id` as an opaque, case-sensitive identifier on every backend. The
  column carries a binary collation so the MySQL family compares it bytewise like
  SQLite; without that, upsert identity and resolution disagree about what "the same
  record" is, and only in production.

### External completion replay authorization review (#145)

Reviewed the delivered-completion exception against `PhrMcpMailboxAccessResolver`,
`PhrMcpCompletionDelivery`, and the locked `bherila/genai-laravel` v0.2.2 source
(`bebc489389ce381dc307fff65d4f1ba361c4957d`). The resolver matches the nominated
job by its id, exact `mcp_request_id`, owner user and external execution mode
before considering replay. A delivered job (`parsed` or `imported`), completed
request, nonempty stored principal/hash/receipt, matching OAuth-family principal,
and acknowledged completed delivery are all required. Partial or inconsistent
terminal metadata fails closed.

The package's `complete()` computes the canonical response-and-executor hash,
then authorizes and locks the request. Its completed branch additionally compares
the lease-token hash and principal before returning the stored receipt, and exits
before request writes, completion events or delivery creation. The delivered
proposal sink also checks request/job identity and prior proposal delivery. Claim,
renew, fail and attachment download retain their live-request/lease requirements;
replay cannot make a terminal request executable again.

The source document must still exist and the caller must retain current patient
write access. Deletion, grant revocation, account disablement or mailbox disablement
deny replay. Losing a receipt after deleting its source is an intentional privacy
tradeoff: the stored receipt includes extraction results, so retaining an old
credential must not recover data after access is withdrawn. A different principal
receives 403; the completing principal's changed payload or lease token receives
409. Database authorization decisions are not claimed to be constant-time, but
no receipt, proposal delivery or patient content becomes available through those
failures.

`ExternalGenAiCompletionReplayTest` covers exact and key-reordered replay, altered
payloads and leases, unrelated principals, current grants and document deletion,
delivery acknowledgement, terminal work refusal, disabled identities, missing
completion metadata and a same-user unlinked job. The 16 tests were run against
the checkout's own sources with the Composer autoloader path verified. No
authorization widening or code change was needed.

### EOB corrections and Delta Dental CSV amounts

`eobs.update` requires `clinical:read`, `clinical:write`, writable patient access,
and the current `expected_version`. It accepts a correction regardless of the
original import source, preserves `import_source` and `external_id`, and reopens
review. Each effective versioned update appends patient-owned immutable correction
metadata and separate before/after line snapshots within the write transaction.
Actor attribution uses an opaque patient-scoped native principal reference; OAuth
client references are explicitly source-only provenance and never authorize or
identify a destination client. Historical documents use remappable native relationships
where identity is known. Legacy embedded IDs with uncertain origin remain opaque
unresolved source references, never guesses based on local row numbers.
No-ops and conflicts add no history. Existing parser provenance is retained.
This clinical history is included in native patient backups; request audit logs
remain metadata-only and API responses do not expose the history.

A Delta Dental CSV can put claim totals in the first procedure row. `eobs.import`
therefore rejects CSV-only imports with 422 and instructions to read the EOB PDF
and use `eobs.upsert`. The directory importer requires an accompanying claim PDF
with a matching claim number and an unambiguous `Cost Breakdown` section, with
standalone `Accepted Fee`, `Claim Deductible`, `Delta Dental Pays`, and `You Pay`
label/value lines (two decimal places, optional colon, dollar sign and thousands
commas). Unfamiliar layouts, missing/ambiguous totals and inconsistent sums are
reported as failures without storing the claim. A first row matching all four
independent totals is derived as PDF total minus the remaining CSV lines; negative
remainders are rejected. The original CSV row, derived amounts, independently
read totals and PDF text digest are retained as provenance. Single-line and zero
remaining-line claims still require independent totals. Existing imports are
not rewritten: read the source EOB and correct them with `eobs.update`.

The read-only `phr:eobs:audit-delta-dental --patient=<id> --actor=<id>` command
screens existing Delta Dental imports. The actor must currently have patient read
access, including a viewer grant. It never updates claims, line values, review
status, provenance, public identities, or source documents. Default output contains
counts only. `--json` produces a structured report; `--details` adds at most 100
existing opaque EOB public IDs and closed finding codes. Missing identities and
additional findings increment `details_omitted` rather than creating identities.

- `line_totals_mismatch` means stored totals and complete line amounts disagree.
- `first_line_equals_header_total` flags the recognizable header/first-line shape
  when other lines add a positive amount; it is a clue for review, not a correction.
- `legacy_csv_first_row_unverified` means an unverified CSV's first row still
  supplies the current first-line amounts and other lines are nonzero. It catches
  old inflated headers even when their line sum is internally consistent.
  `legacy_csv_unverified` reports missing or incomplete row provenance instead.
  Neither code proves the CSV row is a claim total or authorizes a subtraction.
- `incomplete_amounts`, `line_patient_mismatch`, and `line_limit_exceeded` prevent
  unavailable or unsafe line data from appearing clean. Claims are read in batches
  of 50, with at most 1,000 lines materialized for a claim.

`--verify-pdfs` additionally checks the patient-scoped stored source PDF's size and
SHA-256 before extracting its independently stated totals with the same strict
Cost Breakdown reader used at import. PDFs are limited to 20 MiB; extraction stops
at 1 MiB of stdout or 30 seconds. Stored objects are read through `LocalObjectFile`,
including on S3-compatible storage. Missing, oversized, modified, unrecognized, or
unreadable PDFs report `pdf_unavailable`; parser and filesystem exception text is
never printed. `pdf_totals_mismatch` means the current header or line sum disagrees
with the PDF totals; `pdf_totals_match` confirms those aggregates only, not every
procedure's individual amount. A default scan without findings is not independent
source verification. Counts overlap because one claim may have several findings.

Use the report to select claims for private source review, then read the current
record and correct verified values with `eobs.update` and `expected_version`.
The audit has no repair/apply mode, and its successful exit means reporting
completed, not that every claim is correct. All fixtures are synthetic; support for
additional carrier PDF layouts still needs a sanitized representative example.
