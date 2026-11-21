# Slice 3 completion — evaluator ingredient review

Date: 2026-11-21
Status: approved by the product owner in conversation (2026-11-21)
Branch: `slices-1-3-access-formulas-ingredients`

## Intent

Slice 3 is "the central end-to-end prototype slice" (BUILD_SPEC §9). The member side is built:
- members create laboratory ingredients with documents and submit them
- the review freezes a snapshot and fingerprint
- approval stops counting when the ingredient changes
- product readiness uses approvals

But nothing lets an evaluator act on a submission, so an ingredient can never become approved through the app. Demo walkthrough steps 2–5 (BUILD_SPEC §14) can't run.

This work closes that loop:

1. A member creates an ingredient inline from the formula builder, with documents, and it's submitted in one go.
2. An evaluator in `/admin` sees it in the queue, inspects the frozen snapshot, the supplier and the exact reviewed documents, and decides.
3. The member sees the decision. On approval, readiness turns green immediately and the ingredient can be reused in other formulas without another review.

## Goals

- `IngredientReviewDecisionService` with four transitions: start review, request information, approve, refuse (BUILD_SPEC §4.4, §5, §8).
- An ingredient-review queue in `/admin`:
  - tabs Soumises / En revue / Informations demandées / Décidées
  - a review screen showing the snapshot, supplier, company and reviewed documents together
- Members see the review history and decision comments on their ingredient.
- The formula builder's inline ingredient creation accepts documents and submits the ingredient in one transaction (BUILD_SPEC §8 "Formula builder").
- `LabIngredientStatus` aligned with the exact backed values and labels in BUILD_SPEC §12.

## Non-goals

These are later slices:
- **Derogations and the "Create derogation" action:** slice 5.
- **Notifications to the member when a decision is made:** slice 7, French templates through the log mailer.
- **The full document pipeline:** WebP normalization, 20 MB limit, dedup, an authorized download controller (BUILD_SPEC §7). Reviewed documents keep opening through the existing `Storage::disk('local')->temporaryUrl()` signed links.
- **INCI components** (`lab_ingredient_components`).
- **Dashboard widgets / counts:** slice 7. Tab badges on the queue are in scope.

## Anti-goals (failure even if it "works")

- A decision silently mutates an earlier review, or a decided review can be edited afterwards. BUILD_SPEC §2 principle 4: "Decisions are immutable records."
- An approval that doesn't match what the evaluator actually saw. The decided snapshot and fingerprint must be the submitted ones.
- An adherent reaches the queue, or a gestionnaire takes a decision (BUILD_SPEC §3: reviewing is Admin + Évaluateur only).
- Two evaluators decide the same review concurrently and both writes land.

## Approaches considered

1. **Chosen — a dedicated `IngredientReviewResource` in `/admin`, decisions as header actions on its view page that call one service.**
   - Matches BUILD_SPEC §8: a queue with tabs, a review screen, and actions.
   - Keeps workflow changes out of ordinary CRUD (principle 7).
   - Gives evaluators one place to work.
2. **Decision actions on the existing `LabIngredientResource` view page in `/admin`.**
   - Less code, but there's no queue, and the screen mixes the live ingredient with the frozen snapshot. The evaluator could end up judging current data instead of what was submitted.
   - Rejected.
3. **A custom Livewire review page.**
   - More freedom, but BUILD_SPEC §2 principle 1 says use Filament-native UI unless Filament can't express the interaction, and it can.
   - Rejected.

## Design decisions

### Status enum alignment (BUILD_SPEC §12)

`App\Enums\LabIngredientStatus` keeps English case names (the project convention, e.g. `IngredientReviewStatus::Submitted = 'soumise'`). Backed values and labels become exactly §12:

| Case | Value | Label | Colour |
|---|---|---|---|
| `NotSubmitted` | `brouillon` | Brouillon | gray |
| `Submitted` | `soumis` | Soumis | info |
| `UnderReview` | `en_revue` | En revue | warning |
| `InformationRequested` | `info_demandee` | Informations demandées | warning |
| `Approved` | `approuve` | Approuvé | success |
| `Refused` | `refuse` | Refusé | danger |
| `Expired` | `expire` | Expiré | danger |

- `AwaitingReview` splits into `Submitted` and `UnderReview`. `ApprovalExpired` is renamed `Expired`.
- **`ChangedSinceApproval` is removed.** An approved ingredient whose fingerprint no longer matches derives as `NotSubmitted` (Brouillon): it needs a new submission.
- `LabIngredientStatusService` gains `hasChangedSinceApproval(LabIngredient): bool`, true when the latest review is an approval and the fingerprint differs. The UI uses it to show the hint « Modifié depuis l'approbation : à soumettre de nouveau » next to the badge, in the table and the infolist.
- If the fingerprint differs **and** the approval has expired, the status is `NotSubmitted` (the change wins, as before).
- Existing usages: `EditLabIngredient`'s submit-action visibility (submittable when `NotSubmitted`, `InformationRequested`, `Refused` or `Expired`), `LabIngredientStatusTest`, the table and infolist badges.

### `IngredientReviewDecisionService`

New class `App\Services\IngredientReviewDecisionService`. Every method:
- runs in a DB transaction
- reloads the review and applies its change as a **conditional update** (`WHERE id = ? AND status IN (allowed statuses)`), then checks the affected row count. If it's 0, another evaluator acted first: throw `ValidationException` « Cette revue a déjà été traitée par un autre évaluateur. » *(Builder's call: SQLite, the project database, ignores `lockForUpdate()`, so the conditional update is what serializes concurrent decisions.)*
- authorizes the actor through `IngredientReviewPolicy::decide`, throwing `Illuminate\Auth\Access\AuthorizationException`
- checks the allowed source status, throwing `ValidationException` with a French message
- returns the updated review

| Method | Allowed from | Effect |
|---|---|---|
| `startReview(IngredientReview, User $reviewer)` | `Submitted` | status `UnderReview`, `reviewer_id` = reviewer |
| `requestInformation(IngredientReview, User, string $comment)` | `Submitted`, `UnderReview` | status `InformationRequested`, `reviewer_id`, `comment`. `decision` and `decided_at` stay null: it isn't a decision. |
| `approve(IngredientReview, User, ?CarbonInterface $validUntil, ?string $comment)` | `Submitted`, `UnderReview` | status `Decided`, decision `Approved`, `decided_at` now, `reviewer_id`, `valid_until`, optional `comment` |
| `refuse(IngredientReview, User, string $comment)` | `Submitted`, `UnderReview` | status `Decided`, decision `Refused`, `decided_at` now, `reviewer_id`, `comment` |

Rules:
- **Start review does not lock the review** (product-owner decision, 2026-11-21). It only shows other evaluators who is looking at it. Any active admin or evaluator can request information, approve or refuse any open review, including one another evaluator started. `reviewer_id` records whoever acted last; on a decided review, that's the person who decided.
- Deciding directly from `Submitted`, without Start review, is allowed and records the reviewer.
- Comments for request-information and refuse are required: trimmed, non-empty, max 5000 characters.
- `valid_until`, when given, must be today or later.
- **Approve only if the snapshot still matches.** `approve()` recomputes the ingredient's current fingerprint through `IngredientReviewSubmissionService::fingerprintFor()`. If it differs from `submitted_fingerprint`, it refuses with « L'ingrédient a changé depuis la soumission ; une nouvelle soumission est nécessaire. » The model guards make this unlikely while a review is pending; this is defense in depth.
- **Only the latest review can be decided.** A review that isn't the ingredient's latest is rejected with « Seule la dernière soumission peut être décidée. »
- **Document control status is the document's *current* status, not a per-review record.** BUILD_SPEC has the evaluator decide on the whole ingredient, not per document, so no per-review document results are stored. A document refused in round 1 and included again in round 2 can later show « Validé ». The review screen therefore labels that column « Statut actuel du document ». The review's own decision, comment and date are the immutable record. *(Builder's call, raised by the builder check.)*
- **Setting it:** use a query-builder update on the documents in `submitted_document_ids`. This fires no model events, and these columns are the ones a reviewed document allows to change anyway.
  - approve → `valide`, `verified_by` = reviewer, `verified_at` = now
  - refuse → `refuse`, same audit fields
  - request information → unchanged (`a_verifier`)

### Immutable decided reviews

`IngredientReview` gets two model guards:

- `updating`: if the persisted (original) `status` is `Decided` **or `InformationRequested`**, any update throws `ValidationException` « Une revue clôturée ne peut pas être modifiée. » An information request is closed: the member answers it with a new submission (BUILD_SPEC §4.4), so it is never written again.
- `deleting`: always throws `ValidationException` « Une revue ne peut pas être supprimée. » Review rows are history and are never deleted through the app.

Notes:
- Test fixtures that build a decided review by calling `->update([... 'status' => Decided ...])` on a non-decided review still work, because the guard checks the original status.

### Policy

New `App\Policies\IngredientReviewPolicy`, auto-discovered:
- `viewAny` / `view`: active users with role `admin`, `gestionnaire` or `evaluateur`. Adherents see their reviews only through their ingredient's infolist, which is already company-scoped.
- `decide`: active `admin` or `evaluateur`.
- `create`, `update`, `delete`, `restore`, `forceDelete`: false. Reviews are created only by the submission service and changed only by the decision service.

### Queue — `App\Filament\Resources\IngredientReviews\IngredientReviewResource`

- **Registration:** `/admin` only (auto-discovered); not registered in `PortalPanelProvider`. Navigation group `Certification` (BUILD_SPEC §8), label « Revues d'ingrédients », model label « revue d'ingrédient ».
- **Pages:** List and View only (no Create/Edit).
- **List tabs** (`getTabs()`):
  - Soumises (`Submitted`)
  - En revue (`UnderReview`)
  - Informations demandées (`InformationRequested`)
  - Décidées (`Decided`)

  Each tab shows a count badge. The default tab is Soumises.

  **Only open work appears in the first three tabs.** Soumises, En revue and Informations demandées show only reviews that are still their ingredient's latest review (`id` = the max review id for that `lab_ingredient_id`). An information request the member has already answered by resubmitting drops out of « Informations demandées »; the new submission appears in « Soumises ». The badge counts use the same filter. Décidées shows every decided review. *(Builder's call, raised by the builder check.)*
- **Table columns:**
  - ingredient commercial name (from the snapshot)
  - company
  - generic ingredient (snapshot `ingredient_ref.display_name`)
  - supplier (snapshot `supplier.legal_name`)
  - submitted at
  - reviewer
  - status badge
  - decision badge

  Default sort: oldest submitted first. Eager load `labIngredient.company` and `reviewer`.
- **View page infolist** (sections):
  1. **Soumission:** company, submitter, submitted at, status, reviewer, decision, decided at, valid until, comment.
  2. **Ingrédient soumis (figé):** values from `submission_snapshot`: commercial name, generic ingredient + INCI, supplier, supplier reference, grade, organic certification status (label via the enum), organic percentage.
  3. **Documents examinés:** the `Document` rows whose IDs are in `submitted_document_ids`, in that order. For each: type, original name, issuer, valid from/until, control status, and an « Ouvrir » link using the existing `temporaryUrl` pattern from `LabIngredientInfolist`.
  4. **Statut actuel de l'ingrédient:** the live `LabIngredientStatus` badge and the `hasChangedSinceApproval` hint, so the evaluator sees if things moved on.
- **Header actions**, each `visible()` per status and `IngredientReviewPolicy::decide`, each calling the service and sending a success notification:
  - **Démarrer la revue:** visible when `Submitted`.
  - **Demander des informations:** visible when `Submitted`/`UnderReview`; modal with a required `Textarea` « Informations demandées ».
  - **Approuver:** visible when `Submitted`/`UnderReview`; modal with a `DatePicker` « Valable jusqu'au » (optional, `minDate(today())`) and an optional comment. The date defaults to the **earliest non-null `valid_until` among the reviewed documents**, if any.
  - **Refuser:** visible when `Submitted`/`UnderReview`; modal with a required `Textarea` « Motif du refus ».

  Service exceptions (`ValidationException`) must show as a danger notification, not a 500.

### Member side — review history

`LabIngredientInfolist` gets a section « Historique des revues », a `RepeatableEntry` over `reviews` (newest first) with: submitted at, status, decision, decided at, valid until, comment.
- The reviewer's name is shown only when the current panel is `admin`.
- This is what lets a member read an information request and fix the ingredient before resubmitting.

### Inline creation with documents in the formula builder

In `FormulaVersionForm`, the laboratory-ingredient select's `createOptionForm` gains a `Repeater` « Documents » with the same fields as `LabIngredientForm`'s documents repeater (type, file upload to the private `local` disk, received date, issuer, valid from/until), minimum one item.

`createOptionUsing` does all of the following in one `DB::transaction()`:
- creates the `LabIngredient`
- creates its documents
- calls `IngredientReviewSubmissionService::submit()` with the current user

If submission fails (for example no technical sheet or certificate), the whole thing rolls back and the validation message is shown. To avoid duplication, extract the document repeater fields into a shared static method, e.g. `LabIngredientForm::documentFields()`, used by both forms.

## Constraints

- BUILD_SPEC §2:
  - principle 1: Filament-native
  - principle 4: immutable decisions
  - principle 5: approve once, reuse
  - principle 7: transitions through services
  - principle 8: two-layer authorization
- Enum values and labels exactly as in §12 (table above). French UI text, English identifiers.
- No new dependencies. Pest feature tests written first. Pint, PHPStan (0 errors), Filacheck (no new warnings).

## Tests the builder must cover (minimum)

- **Decision service:**
  - each transition from each allowed status
  - rejection from disallowed statuses
  - comments required
  - `valid_until` in the past rejected
  - gestionnaire and adherent can't decide (`AuthorizationException`)
  - an earlier review can't be decided
  - an approval is blocked when the fingerprint changed
  - document control statuses after approve/refuse
- **Decided reviews:** a decided review can't be updated or deleted.
- **End to end:** approval makes `ProductReadinessService` pass `ingredient_approvals` immediately, and the same ingredient in a second formula is ready without another review (BUILD_SPEC §11 item 7).
- **Queue:**
  - admin and evaluator see the queue; the tabs filter correctly
  - a gestionnaire sees it but no decision actions
  - an adherent can't reach any `/admin` queue URL
  - the actions appear per status, and calling them changes the review
- **Infolist:** the review screen shows only the documents in `submitted_document_ids` (not documents added later).
- **Member history:** an adherent sees an information-request comment on their ingredient in `/portal`.
- **Inline create:** creating an ingredient inline with a certificate creates the ingredient, its document and a `Submitted` review. Without a technical sheet or certificate, it rolls back.
- **Status enum:** the updated `LabIngredientStatusTest` checks the new values, the `NotSubmitted` + `hasChangedSinceApproval` behaviour, and `Submitted` vs `UnderReview`.

## Left to the builder

- Exact Filament API calls (tabs, action modals, repeatable entries). Verify them against the Filament 5 docs.
- File placement within the resource folder, following the sibling resources (`Pages/`, `Schemas/`, `Tables/`).
- Exact French notification texts beyond the messages fixed above.
- Whether the queue's View page reuses `ViewRecord` header actions or a dedicated actions class.
