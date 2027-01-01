# PHR interface shell

How PHR's screens are laid out and navigated: the color tokens, the sidebar, the page and
detail-panel layout, URLs, and the phone layout. Keyboard behavior has its own document:
[keyboard navigation](keyboard-navigation.md).

This replaces the Miller-column shell, where every drill-down opened another column to the
right. That design hid the section list once a few columns were open, gave tables whatever
width their column happened to get, and kept location in two places (the URL path and a
`#/…` hash), which broke browser Back.

Status markers: **(shipped)** is in the code; **(planned)** is designed but not built yet.

## Color

Blue replaces gold as the primary color. Only these tokens in `resources/css/app.css`
changed; neutrals, status colors and type are as before. **(shipped)**

| Token | Light | Dark | Checked against |
|---|---|---|---|
| `--primary` | `215 70% 45%` | `213 80% 68%` | 5.7:1 on card (light), 7.4:1 (dark) |
| `--primary-foreground` | `0 0% 98%` | `0 0% 6%` | 5.4:1 / 7.7:1 on primary |
| `--accent` | `215 70% 95%` | `215 50% 16%` | selected and active fill |
| `--accent-foreground` | `215 65% 32%` | `213 80% 68%` | 7.8:1 / 6.2:1 on accent |
| `--ring` | `215 70% 45%` | `213 80% 68%` | same as primary |

Every text pairing must meet 4.5:1. The old light-mode gold did not (3.7:1 on white), which
is part of why it went.

Status colors should carry meaning through a dot next to text in the foreground color, not
through colored text: light-mode `--warning` is only 3.3:1 against white. The review status
is shown that way through the shared `StatusDot`, and only when it needs attention: a warning
dot and "Pending review", or a muted dot and "Rejected" (visible only when rejected rows are
shown). Approved records show nothing, so rows do not repeat "Confirmed". A table's Review
column (`showWhenAnyRow` on the column) appears only while some visible row is pending or
rejected, and approved rows leave their cell empty. Each row's approve and reject actions are
unchanged. **(shipped)** Clinical status in Conditions, Allergies and Procedures, and allergy
criticality and severity, use the same dot with a foreground-colored label. Unknown values keep
their label with a neutral dot, and absent optional values show nothing. **(shipped)**

## Layout

```
┌──────────────────────── top bar ────────────────────────┐
│ PHR   [Search this patient… ⌘K]   Patients · Imports · Data Hub · Config · ⓤ │
├──────────┬───────────────────────────────┬──────────────┤
│ sidebar  │ page                          │ detail panel │
│ (patient │ breadcrumb, title, actions,   │ (optional)   │
│  context)│ full-width list or content    │              │
└──────────┴───────────────────────────────┴──────────────┘
```

At most three panes. Nothing stacks beyond them. **(shipped)**

- **Top bar.** (On a phone, see Phone.) The PHR wordmark, ⌘K search, the top-level sections with the current one
  marked, and the account menu. There is no link out of PHR. Inside a patient's record the
  Patients link is marked as the current location (`aria-current="true"`), because the
  sidebar item carries `aria-current="page"`. **(shipped)**
- **Sidebar.** Shown only in a patient's context. It holds the patient switcher, which keeps
  the page you are on when you switch, then: **(shipped)**
  - Review, Summary, Goals, Health Log
  - Labs, Vitals, Visits, Medications, Conditions, Procedures, Immunizations, Allergies
  - Documents, Imaging
  - Access

  The groups have no headers, only a gap between them. The labels they once had said nothing
  the items did not. Medications opens on Fills; see Medications and fills.

  Each item is a real link with an icon and a label. The current item uses `--accent` with
  `--accent-foreground` and `aria-current="page"`. **(shipped)**

  Counts and dots come from one request per patient, `GET /api/phr/patients/{id}/review/summary`,
  shared by the sidebar and its small-screen sheet. **(shipped)**
  - Review shows how many items wait in all: pending records, AI import proposals and
    reviewable EHI export proposals.
  - A section shows how many records it lists (standing, not rejected), and a `--warning`
    dot when some wait for review: its own records in `pending_review`, plus EHI proposals
    whose records land there (Immunizations, Documents). AI proposals are not records of any
    section yet, so they count only toward Review.
  - The count and the dot are hidden from assistive technology and said in the item's name
    instead, after its visible label ("Conditions, 12 records, 2 waiting for review").
  - Every decision path (a section's review buttons, the Review page, the Imports page's AI
    and EHI reviews) fetches the summary again, so the counts follow without a reload. The
    Review page's own listing carries the summary, so opening it costs no second request.

  Section pages (Patients, Imports, Data Hub, Config) have no patient
  sidebar. **(shipped)**
- **Page.** A breadcrumb (`Patient / Section [/ Item]`), then the page's own title and
  actions, and the content. Page content (breadcrumb, header, toolbar, list) stops at 1280px
  (`max-w-[80rem]`), aligned to the start beside the sidebar rather than centered, so wide
  screens do not stretch it. Full-width viewers (document, imaging study, vitals trend, the 3D
  explorer) are exempt. Wide tables scroll inside their own box rather than squeezing their
  columns. **(shipped)**
- **Detail panel.** Selecting a row opens its detail in a panel to the right of the list, from
  the `lg` breakpoint, `clamp(400px, 32vw, 640px)` wide. When it opens, the list gives up width
  first; list and panel together may exceed 1280px, up to the window. Selecting another row
  swaps the panel's contents, and the row whose record is open is highlighted. While the panel
  is open, moving the active row with the keyboard shows that record (debounced, with
  `replaceState`). The panel has a close link, and Esc closes it and puts focus back on the
  row. Below `lg` the detail opens as its own page instead, with the breadcrumb and the close
  link back to the list. **(shipped)**
  - The panel is a size container. Content with a multi-column table adapts to the width it
    gets: the Lab Panel's results stack below 520px (name and value on the first line, range,
    flag and trend on the second) and are a table above it. **(shipped)**
- **Record lists.** Every section's table or list is the shared record table or its list form
  (`resources/js/components/record-list`), with the keyboard model in
  [keyboard navigation](keyboard-navigation.md). **(shipped)** Its column rules:
  - Short columns (value, unit, flag, date, status, review, actions) are `fit` columns: they
    size to their content and stay on one line (`width: 1%; white-space: nowrap`). The name
    column takes the rest.
  - Text is left-aligned. Only numeric values right-align, with tabular figures; a column can
    decide per row, so a lab value of "Not Detected" sits next to its analyte while "112"
    lines up with the other numbers.
  - The review status sits on the row's line as a dot and a label (beside the review actions,
    or after the name), not as a pill under the name.
  - **A list changes shape with its own width, and nothing is cut off.** Medications, Fills,
    Labs, Vitals, Conditions, Allergies, Immunizations, Visits, Procedures, Documents, Imaging
    and Review use their own container width. **(shipped)** The list's box is a
    size container (`showFrom` on a column), because a detail panel narrows the list without
    changing the window, so a viewport breakpoint would give the wrong answer. Text wraps and
    is never clipped, and the box should not need to scroll sideways. **(shipped)**

    | List width | Shape |
    |---|---|
    | 960px and up | All columns, with the row's actions at the end |
    | 560–960px | Secondary columns go, and so do the row's actions: they are in the detail |
    | Under 560px | Rows of two lines, name then what matters, that open the record's own page |

    Review keeps its selection checkboxes and Open, Compare or Review action at every width;
    the source, section and change context move under the proposed record. Other row actions
    remain available in the record detail, including the selected lab result’s own review
    (a panel is never approved as a whole), vital trends and review, and document metadata,
    review and deletion. Sharing and access cards retain their administrative actions.

    Whatever a column loses at a width must still be reachable: on a line under the name (the
    `RECORD_ONLY_*` classes), or in the record's detail. Only short values get `fit`: a column
    that cannot wrap takes its width from the name column, which is how a Medications details
    column once squeezed names to five lines. A value that should not break at a narrow width
    (a dose, a prescriber) gets a minimum width instead.
  - A row's actions are the review buttons and a ⋯ menu (`RowActionsMenu`) with Edit and Delete.
    The same actions are in the record's detail, with
    Approve and Reject in a bar (`RecordReviewBar`). **(shipped)** A list and its detail load
    their own copies of a record, so each says when it changed one (`recordChanges.ts`) and the
    other reloads. **(shipped)**
  - **Adding, editing and deleting never move the list.** Add and Edit open the record's form in
    a dialog over the page (`RecordFormDialog`), from the list or from the record's detail, and
    a click outside it does not discard what was typed. A problem is reported under its field in
    the form's own words ("Enter the condition's name."), with focus on the first one, and a
    refused save is shown inside the dialog, which keeps what was typed. A new record opens in
    the detail once saved. Delete asks in a dialog (`ConfirmDeleteDialog`) that names the record
    and stays open with the reason if the delete is refused. Conditions, Immunizations,
    Medications, Fills, Allergies, Vitals (adding a reading) and Visits (adding a visit) work
    this way; a visit's own fields have no edit in PHR, and its linked records already attach
    in a dialog. **(shipped)** Procedures still adds and edits in place. **(planned)**
- **Loading.** Nothing moves when data arrives. **(shipped)**
  - On the first load a record list renders skeleton rows in its real columns and row classes
    (8, or the expected count), with `aria-busy="true"` on the region, one visually hidden live
    message ("Loading conditions"), `aria-hidden` skeleton blocks, and no pulse when
    `prefers-reduced-motion` is set.
  - A refetch after a change or a filter keeps the current rows on screen.
  - Detail panels show a skeleton of their heading, fact lines and result rows; a lazily
    loaded page shows a skeleton with its own title. The top bar, sidebar and breadcrumb render
    from the URL at once.
  - Controls that depend on the person's access (the Add buttons) start from the patient list
    the shell already holds, so they do not appear late and push the list down. A Playwright
    check keeps the Conditions page's layout shift under 0.02 between skeleton and table.

### Sidebar sizing

The sidebar's width depends on the context: **(shipped)**

| Mode | Width | When |
|---|---|---|
| Expanded | 248px | Default on desktop |
| Rail | 64px, icons only | Automatic on full-width views (document viewer, imaging study, vitals trend), and when a detail panel is open on a viewport narrower than 1600px, so the list keeps its room beside the panel |
| Hidden | — | Below `md`: a menu button opens the sidebar as a sheet |

A manual toggle (the button at the top of the sidebar) overrides the automatic choice. The
choice is remembered per signed-in person and per context type (a normal page vs a full-width
view), in `localStorage` behind `try`/`catch`; without storage it lasts for the visit. Rail
items keep an `aria-label` and a tooltip. The `[` key toggles it too, as the same manual
choice; see [keyboard navigation](keyboard-navigation.md). **(shipped)**

The 3D imaging explorer is a separate page outside the shell, so it has no sidebar.

### Deeper drill-downs

No view needs more than nav, content and detail. **(shipped)**

- **Visit → Visit detail → linked imaging study.** The study replaces the visit in the detail
  panel, with a "← Visit" link back.
- **Visits timeline entries that are not visits** (allergy-shot procedures, immunizations) open
  in the Visits panel too, so the list you were reading stays in place.
- **Document viewer, imaging study and vitals trend.** These open full-width as their own pages
  under the sidebar, which drops to the rail. They are too cramped in a side panel.
  - The document viewer has **one toolbar row** (`role="toolbar"`), left to right: the title,
    truncated, with type, source, added date, and format and page count as a small line under
    it; page controls; zoom controls; a divider; then the actions. The actions are Send to AI
    (for people who can manage the record), an icon-only "Open in new tab" with an accessible
    name and tooltip, and Download as the primary button.
  - Controls appear only where they apply: page arrows for PDFs with more than one page, zoom
    for PDFs and images, neither for HTML or text.
  - At narrow widths the row wraps, putting the page and zoom controls under the title.
  - The preview and the side column ("Records from this document", links to the records the
    document produced) start at the same height.
- **A goal** also opens full-width, with its own page heading.
- **Cross-section jumps** (Conditions or Immunizations → Documents, Imaging → Imports, Allergy
  detail → Allergies, Medication → one of its fills) are ordinary navigation, each with its own
  history entry.

## URLs

Every view has a real path, so browser Back and Forward, reloads and shared links work:
**(shipped)**

| Path | View |
|---|---|
| `/phr/patients`, `/phr/imports`, `/phr/data-hub`, `/phr/config` | Top-level sections. Their query string is part of the view, e.g. `/phr/imports?patient_id={id}` preselects a patient and `/phr/data-hub?patient_id={id}` opens at that patient's card. The old `/phr/patients/manage` redirects to `/phr/patients` |
| `/phr/patient/{patientId}` | The patient's Summary |
| `/phr/patient/{patientId}/{section}` | A record section. The segment is the section's id: `review`, `summary`, `goals`, `health-log`, `labs`, `vitals`, `office-visits` (Visits), `medications`, `medication-fills` (Fills), `conditions`, `procedures`, `immunizations`, `allergies`, `documents`, `imaging`, `access` |
| `/phr/patient/{patientId}/{section}/{recordId}` | That section with one of its own records open |
| `/phr/patient/{patientId}/{section}/{kind}/{recordId}` | A record the section shows although it is another type: `office-visits/procedure/{id}`, `office-visits/immunization/{id}`, `vitals/trend/{metric}`, `labs/trend/{test}` (a test's key, or a lab result's id), `labs/panel/{panel}` |
| `/phr/patient/{patientId}/office-visits/{visitId}/imaging/{studyId}` | A visit's linked imaging study, in place of the visit |

The URL is the only source of truth for where you are. The patient, the section and the open
record are all read from it on every change, so they can never disagree, and Back and Forward
restore all three together. Every in-app link is a real `href`: opening it in a new tab works,
and a plain click navigates in place without reloading the page (so uploads in progress keep
running). Pages that are separate documents (EOBs, the 3D explorer, downloads) load normally.

The server answers each of these paths with the shell, with the same patient access check as
the patient's record, and only for known section ids.

Old Miller URLs (`/phr/patient/{id}#/…`) are rewritten in the browser to the matching new path
with `replaceState`, so existing bookmarks keep working and Back does not revisit the old form.
Each old column is replayed as the navigation it stood for, so
`#/office-visits/office-visit-detail:4/imaging-study-detail:3` lands on
`/phr/patient/{id}/office-visits/4/imaging/3`.

## Initial data preload

The shell page carries the first responses of the view it opens on, so that view renders without
waiting for its own round trips. **(shipped)**

- **What.** `<script type="application/json" id="phr-preload">` holds a map from each GET URL the
  page sends on first load, written exactly as the browser writes it, to the JSON body that URL
  returns for the signed-in person. On a patient view that is the current page's list request
  (with its default query), the open record's detail, and the Health Log's first log entries.
  Every patient view also gets the sidebar's review counts (`/review/summary`), and Review gets
  its queue. Summary gets the patient record and the lists its cards read (allergies, conditions,
  lab tests, vitals, medications, visits, imaging studies, upcoming items and goals), and Labs gets its
  results and its tests. Imaging also gets the patient record. Patients gets the
  selection cards' overview, Data Hub its inventory, deletions and restores, and Config its
  default AI Providers tab. Nothing is preloaded for
  sections not on screen, nor for the list under a full-width detail (document viewer, imaging
  study, vitals trend). The patient list already ships in `app-initial-data` on every shell page,
  and Imports picks its patient in the browser, so neither is in the map.
- **One serialization path.** `PhrPreloadBuilder` matches each URL against the application's
  routes and runs that route's own controller action, with the page request's user and session,
  and keeps only a 200 JSON response. The action's own authorization (the patient access check,
  the record's patient scope, owner-only exports) decides what is inlined, and tests check every
  entry byte for byte against the API response for an owner, a manager and a viewer. Only routes
  on an explicit allow-list are dispatched, and only when every middleware they declare is one
  the page request already passed (the `web` group and `auth`) or throttling. `PhrPreloadPlan`
  lists the URLs and mirrors `phrRoutes.ts`. If the two drift, a view just loads from the network
  again, and the Playwright spec (`tests/e2e/phr-preload.spec.ts`) fails.
- **Single use.** At boot the client reads the element once into memory and removes it.
  `fetchWrapper.get` and `getRaw` (and so `fetchPhrDetail`) look a URL up by same-origin path plus
  sorted query string. A hit is removed and answered as a 200 JSON `Response`, which callers
  cannot tell from a fetched one; a miss goes to the network. Every unused entry is dropped on an
  in-app navigation, Back or Forward, any `fetchWrapper` write, `reviewStateChanged`, a restore
  from the back/forward cache (`pageshow` with `persisted`), or 30 seconds after boot. A refetch, or a later visit,
  therefore always reaches the network.
- **Security.**
  - The map is encoded with `JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT`, so no
    value can close the element (`</script>`) or open a comment (`<!--`).
  - Shell responses are `Cache-Control: private, no-store, max-age=0` with `Pragma: no-cache`.
  - Someone without access to the patient gets the same 404 page as before, with no preload.
  - An entry that would take the map past 256 KB is left out and loads from the network.

## Summary

`/phr/patient/{id}` answers "how is this person, and what needs doing?" in this order. **(shipped)**

- **Allergies and conditions**, the current ones, side by side. "None recorded" is what the record
  holds, not a finding that there are none.
- **To do**: how many items wait for review, with the way there, then refills that are due and goals
  to measure again.
- **Goals** in progress, as `NumberCard`s that open each goal. With none the section is not there.
- **Latest numbers**: up to six cards. Lab tests that are out of range come first, then those
  measured most often, then blood pressure and weight.
  Each card (`NumberCard`) has the value, its date, how it stands against its range, the change
  since the result before it, and a small trend that opens the full one.
- **Taking now** and **Recent** (labs, visits and imaging, newest first).

Each card loads and fails on its own. Export is a button that opens a dialog, since it is
occasional.

## Goals

`/phr/patient/{id}/goals` lists the goals in progress as cards, then the finished ones; a goal
opens on its own page. **(shipped)** A goal is a target for one measurement: a recognized lab
test, weight, blood pressure, or something named by hand. The server works out how it is going
from the record on every read (`App\Services\PHR\Goals`), and `goals/goals.ts` says it in words.

- **PHR suggests no target.** The form shows today's number and the range the last report
  printed, and leaves the target empty.
- **A number moving away is said as plainly as one moving toward the target**, with the same
  `primary` dot. The warning color is not used for goals, a late recheck included. Green means
  that the newest reading meets the target.
- **An old number is not called on target.** Past its recheck date a goal says when it was last
  measured.
- **Nothing is guessed.** Units are converted only for a lab test PHR knows and between pounds and
  kilograms (to a tenth, as shown). A blood pressure with no unit is in mmHg, as elsewhere in PHR.
  Otherwise the goal says that the newest result cannot be compared, and why.
- **A target counts its own number** for a weight ("160 lb or less") and a range ("between"), and
  not for "under" or "over". A blood pressure needs both its numbers under.
- **Readings are ordinary vitals.** A lab result arrives with its report; for the other goals, Add reading (on a phone, a button fixed at the bottom and a
  screen of its own) writes one, says what it means for the goal, and can undo it. Deleting a goal
  leaves its readings.
- **The chart** (`GoalChart`) draws the target as a dashed line with the side that meets it shaded; a
  blood pressure has a line for each of its two targets and no shading.
  Its accessible name gives the first and last reading and the target.

## Labs

`/phr/patient/{id}/labs` has three views of the same results, kept in the address as `?view=`.
**(shipped)**

| View | Shows |
|---|---|
| Latest (no `view`) | One entry per test: out-of-range tests as cards, then the rest in a table with the value, a range bar, the change and the date. An entry opens the test's trend |
| By report (`reports`) | One fold per lab and collection date, newest open, out-of-range results first |
| Every result (`every`) | Every result under its panel, for sorting, filtering and reviewing one at a time |

- **Out of range is decided in one place** (`labs/labStanding.ts`), which Labs, Summary and Review
  share. "Above 99" or "Below 60" names the limit that was passed.
- **Counts are of tests, by their latest result.** A test that was high once and is back in range
  is not counted as out of range.
- If the tests cannot be loaded, the page shows Every result, so no result is out of reach.

## Documents

The documents come first. **(shipped)** Filters are one row above them, folded behind a Filters button when
the list is narrow, and Add document opens the upload in a dialog. The chosen document is beside
the list when there is room, and under it otherwise.

## Medications and fills

One section with one sidebar item, opening on Fills. A fill is one dispensing, and a server-side
link groups fills under a medication, but a medication is not only its fills. It carries a
schedule, dates, a status and a reason, and it can have no fills at all (typed in, or imported
from a C-CDA). So both records stay, and they share a section: **(shipped)**

- One header row holds the tabs and the view's Add, with no breadcrumb or visible title, because
  the sidebar names the section. Someone who hides the Medications list has no tabs and keeps the title.
- `/medication-fills` is the Fills view, where the sidebar leads. `/medications` is the Medications
  view, every medication with its last fill, filtered by Active (which includes on hold), Ended and
  All. `?status=ended` and `?status=all` keep the filter in the address.
- Fills has a text search that matches anywhere in the name, From and To dates, and checkboxes for
  No insurance, Prescriber and Pharmacy, which are saved on the logged-in user. On a phone the dates
  and the pharmacy choice are in a sheet, and the fill's own page has the rest.
- A fill's panel names the pharmacy and folds its location, the Rx number, refills and source
  documents under More details. Manufacturer and package are in the drug dialog, and the NDC as
  captured is in the edit form when it differs from the normalized one.
- A medication's detail lists its newest five fills, and "Show these fills" opens Fills narrowed to
  it. It says "Product no longer listed" when the product on its latest fill is off the market. That
  is a fact about the product, not the medication: on a medication, "discontinued" means the person
  stopped it.
- Rejected medications and fills are not on these lists. The Review page lists them at its end, read
  when opened, where each can be opened or approved after all.
- A pending record has a dot beside its name with a tooltip, rather than a column saying so. Its name
  says the same to a screen reader, and on a phone the record's own page says it in words.
- The sidebar counts fills, and its dot covers both fills and medications waiting for review.
- G then F goes to Fills, and G then M to the Medications view.

**Display settings** live on the logged-in user, never the patient, under Config. They reach the
page in its initial data, change only what that person sees, and never change an API response or
export. Hide the Medications list removes the tabs from Fills, and a link to a medication still
opens. Never merge columns gives a fill's route, strength and form their own columns on a wide list,
and separate prescriber and pharmacy columns, where by default they share cells to save space, and the list may then scroll in its own box;
below 960px the list's shape is the same either way. The saved Fills columns are the other setting.
The date format (YYYY-MM-DD by default) goes through `lib/dateFormat`: a stored date is sliced, never
parsed, so no timezone moves it to another day, and a moment in time shows on the viewer's own day.
Native date inputs follow the browser and stored or exchanged dates stay ISO. Few things are settings on purpose: a setting is for
two people who want different everyday screens, and each one is another state to test.

**Micrograms read as µg** everywhere a measure is shown, through `lib/measureUnits`, whether stored as `ug`, `mcg` or the Greek-mu spelling. Display only: stored values, API responses and exports keep what they have, because `ug` is the code C-CDA and FHIR exchange, edit forms show the stored text, and FDA label text stays as published. **(shipped)**

**An end date settles the status.** `PhrMedication::status` reads as `completed` once `ended_on`
has arrived, if what is stored is `active` or `on_hold`, for every writer: forms, imports and
agents. `discontinued` is kept. It applies on read, so a date still ahead (the last day of a
course) takes effect by itself and removing the date restores the stored status. The form shows
the status as settled rather than asking. There is no quick End now: ending a medication means
giving its date, in Edit. **(shipped)**

## Phone

- The top bar is one row: the menu button, where you are (the patient, or the section), search
  and the account menu, each a 44px target. The sidebar and the top-level links move into the
  menu, a sheet that also opens on section pages and closes once you go somewhere. A list page
  drops its breadcrumb, because the bar and the page title already say the same. **(shipped)**
- The shell is exactly the height of the visible screen, so the page behind it never scrolls and
  the bar stays put; only the panes scroll. **(shipped)**
- A record opens as its own page, with the breadcrumb and a close link back to its section.
  **(shipped)**
- On Fills and the Medications view a table becomes two-line rows that open the record's own page, and
  a pending row is marked by its dot alone, named for a screen reader, so rows stay two lines.
  Fills' dates collapse to a button that opens them in a sheet, beside the search. **(shipped)**
  The other clinical lists also adapt to their own width, keeping compact summaries and opening
  the record's own page for its details and actions. Review keeps its selection and workflow
  actions directly reachable. **(shipped)**
- Approve and Reject sit in a full-width bar held at the bottom of the screen on a medication's
  or a fill's page. Conditions, Allergies, Immunizations, Procedures, selected lab results and
  vital readings use the same detail bar. **(shipped)** Visits and documents keep their inline
  review buttons. **(planned)**
- Tap targets on those pages are at least 44px: Add, the tabs, the filter sheet, the review
  bar, a detail's Edit, ⋯ and close, and the top bar. **(shipped)** Other sections' controls are
  not there yet. **(planned)**

## Review

`/phr/patient/{id}/review` lists everything waiting for the patient's review on one page.
**(shipped)** It reads `GET /api/phr/patients/{id}/review` and decides nothing itself: each
approve or reject goes to the route that already owns that kind of proposal, with that
route's own authorization and conflict checks.

| Origin | Approve / reject | Conflict check |
|---|---|---|
| Clinical records in `pending_review` (C-CDA, FHIR and MyChart imports; connected apps) | The section's `PATCH …/{record}/review` with `confirmed` / `rejected` | The record's opaque version as listed; a changed record is a 409 |
| AI import proposals | The Imports page's `…/ai-imports/{import}/results/{result}/accept` and `/reject` (`PhrImportReviewService`, as the agent API's `imports.review`) | A proposal already decided is a 409 |
| EHI export proposals | `…/ehi/proposals/{proposal}/review` (`EhiProposalService`) | The proposal's preview digest, the source revisions and the target record |

- **Groups.** By source: records by import source and source document, one group per AI
  import, one per EHI export. A switch groups the same rows by section instead.
- **Group header.** The origin and its name (file, document or source label), the date,
  how it was read ("parsed by PHR, no AI", or where the AI ran), a chip per section with its
  count, **Reject all** and **Approve N selected**.
- **AI proposals are approved one at a time, after they are read.** Accepting an AI
  proposal imports every value it holds (a document's proposal can carry many nested
  records), so the rule is that none is approved before all of its values have been shown.
  An AI row has no checkbox and no Approve of its own; **Review** expands it to the same
  rendering the Imports page's AI review uses (every field and every nested record), and its
  Approve and Reject live there. "Approve N selected" never includes an AI proposal; a group
  of AI proposals has no such button. Reject all may still include them, since rejecting adds
  nothing. AI-read groups carry "AI-read: check against the document. Open each one and
  approve it on its own."

- **Rows.** Each group is the shared record table (`resources/js/phr/review/ReviewPage.tsx`):
  a checkbox, what is proposed, its section, the change with a dot, and an action. **Open**
  goes to the record; **Compare** goes to the EHI export's own review, which shows the
  record already in PHR; **Review** expands an AI proposal (above), with a link to its
  document. The list keyboard model applies: Space checks a row (never an AI proposal, which
  has no checkbox), and Enter does what the row's action does.
- **Change kinds.**
  - **New**: not in the record yet. AI proposals read as New: accepting adds them.
  - **Updates existing**: an EHI proposal shows the changed fields ("Lot number L1 → L2").
    A clinical record whose source changed it after it was added (which reopened its review)
    has no field-level difference to show, because PHR does not keep its earlier values.
  - **Possible duplicate**: only from the EHI export's own duplicate detection; nothing
    else guesses. These start unchecked, since approving one adds a separate record.
  - **Already in PHR** and **Evidence only**: EHI proposals that add the export as evidence
    of an existing record, or keep a row with the export without adding anything.
- **Lab reports.** In By source, results from one lab and collection date are one card
  (`review/LabReportCard.tsx`) inside their source's group: the out-of-range results on top with
  "Above" or "Below" the limit and the change since the last result, and those in range folded
  with their count. **Approve all N** decides the whole report at once, or the rows still
  checked, with the same confirmation as any batch. By section keeps one row per result. **(shipped)**
- **Batches.** Batches are for records and parsed imports, not AI proposals. A batch asks
  for confirmation with its count, then decides each item in turn. A refusal (a record changed since the page loaded, a proposal already decided) does
  not stop the rest; it is shown on its row, and the list reloads.
- **Limits.** Up to 200 rows per section, AI import or EHI export; a group with more says
  so and links to the import's own review.
- **View only.** A reader without write access sees the page with every checkbox and
  button disabled.
- **Empty.** "Nothing waiting for review".
- No single-key approve shortcut exists, by design.

## Patient selection

`/phr/patients` shows a card per patient the signed-in person can open. **(shipped)**

- **Card.** Initials, name, your relationship ("You" for your own profile, "You manage this
  record" for one you own for someone else, "Shared with you" for one shared with you, which
  is also marked "View only" when you cannot edit it), its record count, its last update,
  and "N waiting for review".
- **Card actions.** A ⋯ menu beside each card you can manage, outside the card's link: Edit
  profile, and for a record you own, Sharing and access (the patient's Access page), Export or
  back up and Delete patient… (both open the Data Hub at that patient's card, where the
  deletion preview and typed confirmation live). A view-only card has no menu.
- **Add and edit.** Add patient opens a dialog asking for the name, birth date and
  relationship, with names on documents, sex at birth and notes under More details. Its button,
  Add and open record, opens the new patient's Summary. Edit profile opens the same dialog with
  every field shown. Both write to the shared patient list, so the navbar, sidebar, cards and
  import picker follow without a reload. There is no separate Manage Patients page any more.
  - Relationship stays free text, with suggestions (Self, Child, Spouse or partner, Parent,
    Sibling) that fill it in.
  - Sex at birth is a choice of Not recorded, Female, Male or Intersex, stored as the label,
    which the C-CDA and FHIR exports already map. An older value the choices don't name ("X")
    is kept and shown as its own choice until another is picked; "M" and "F" select Male and
    Female without being rewritten.
  - Names on documents are added one at a time (Enter, Add, or leaving the field), refused
    when already listed regardless of case, and capped at the server's 20.
  - A missing name is reported on the field, not in a banner.
- **Inside the record.** Summary's header names the patient and, under the name, what
  identifies them: relationship, birth date with age (months under two), sex at birth and how
  many names on documents. Someone who can manage the record has Edit profile there, which opens
  the same dialog, and an owner has the card's other actions in a ⋯ menu beside it.
- **Needs your attention.** Below the cards, across patients: records ready to review, EHI
  exports and finished AI extractions with proposals to review, and AI extractions and EHI
  uploads that failed in the last 30 days. Ready items come first and link to the patient's
  Review page; failures link to the Imports page.
- **Data.** Names and access come from the shared patient list. The counts are one request,
  `GET /api/phr/patients/overview`, built from existing import and AI-job state with a fixed
  number of queries however many patients there are (up to 100).

## Planned screens

These are designed (see the design canvas) but not built:

- **Document viewer provenance** (planned). Each record in the viewer's side column shows its
  review status, and a provenance section lists the document's source, who added it, the
  original file, and the file hash.
