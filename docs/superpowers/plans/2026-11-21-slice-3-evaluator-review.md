# Plan — slice 3 evaluator ingredient review

Design: `docs/superpowers/specs/2026-11-21-slice-3-evaluator-review-design.md` (approved 2026-11-21).
Branch: `slices-1-3-access-formulas-ingredients`. Every task is test-first: write the tests, see them fail for the stated reason, implement, see them pass.

Gate after each task: `vendor/bin/pint --dirty --format agent` and the focused test file. The full gate (whole suite, PHPStan, Filacheck, `graphify update .`) runs after Tasks 2, 3 and 5.

## Task 1 — Align `LabIngredientStatus` with BUILD_SPEC §12

Files:
- `app/Enums/LabIngredientStatus.php`
- `app/Services/LabIngredientStatusService.php`
- `app/Filament/Resources/LabIngredients/{Tables/LabIngredientsTable.php, Schemas/LabIngredientInfolist.php, Pages/EditLabIngredient.php}`
- `tests/Feature/LabIngredientStatusTest.php`
- `tests/Feature/ProductCockpitTest.php` (only if it references removed cases)

Steps:
1. Tests: update `LabIngredientStatusTest` to the new cases and values:
   - `Submitted` vs `UnderReview`
   - changed-after-approval gives `NotSubmitted`, with `hasChangedSinceApproval()` true
   - unchanged approved gives `hasChangedSinceApproval()` false
   - expired gives `Expired`
   - changed + expired gives `NotSubmitted`
   - add `it('uses the exact BUILD_SPEC backed values')`, asserting every case's value and label
2. Enum: cases and values per the design table, labels per §12, colours per the design.
3. Service:
   - map `Submitted`/`UnderReview` separately
   - a fingerprint mismatch returns `NotSubmitted`
   - rename the expired case
   - add `hasChangedSinceApproval(LabIngredient): bool`; share the fingerprint comparison with `status()` through a private helper
4. UI:
   - `EditLabIngredient` submittable statuses become `NotSubmitted`, `InformationRequested`, `Refused`, `Expired`
   - table and infolist badges get the « Modifié depuis l'approbation : à soumettre de nouveau » hint (a `description()` or `tooltip()` on the column/entry) when `hasChangedSinceApproval()` is true

## Task 2 — Review guards, policy, decision service

Files:
- `app/Models/IngredientReview.php`
- `app/Policies/IngredientReviewPolicy.php` (new, `php artisan make:policy IngredientReviewPolicy --model=IngredientReview`)
- `app/Services/IngredientReviewDecisionService.php` (new, `make:class`)
- `tests/Feature/IngredientReviewDecisionTest.php` (new)

Tests first (`IngredientReviewDecisionTest`):
- **Transitions:**
  - `startReview` from Submitted
  - `requestInformation`, `approve` and `refuse` from Submitted and from UnderReview (dataset)
  - each records `reviewer_id`; approve/refuse set `decided_at`; request-information leaves `decision`/`decided_at` null
- **Disallowed sources:** `startReview` from UnderReview, InformationRequested or Decided; decisions from InformationRequested or Decided. All throw `ValidationException`.
- **Validation:** blank or whitespace comments rejected for request-information and refuse; comments over 5000 characters rejected; past `valid_until` rejected; today accepted.
- **Authorization:** gestionnaire and adherent get `AuthorizationException`; an inactive evaluator too; admin and evaluator are allowed.
- **No lock:** evaluator B can approve a review evaluator A started, and `reviewer_id` becomes B.
- **Latest review only:**
  1. Submit, then request information.
  2. Resubmit, so a new review exists.
  3. Deciding the first review throws « Seule la dernière soumission peut être décidée. »
- **Fingerprint guard:** change the ingredient with `forceFill` + `saveQuietly` to bypass its guard. `approve()` then throws « L'ingrédient a changé depuis la soumission… ».
- **Documents:** after approve, the reviewed documents are `Validated` with `verified_by`/`verified_at`; after refuse, `Refused`; after request-information, still `ToVerify`. A document added outside the snapshot is not touched.
- **Stale write:** load the review, have another call decide it, then decide using the stale instance. Throws « Cette revue a déjà été traitée par un autre évaluateur. »
- **Immutability:**
  - a decided review's `update()` throws
  - an InformationRequested review's `update()` throws
  - a Submitted review can still be updated (fixtures rely on it)
  - `delete()` on any review throws
- **End to end** (BUILD_SPEC §11.7):
  1. A product with all lines on one submitted ingredient: readiness `ingredient_approvals` fails.
  2. `approve()`: readiness passes on a fresh product model.
  3. A second formula and product using the same ingredient pass without a new review; the review count stays 1.

Implementation:
- **Model guards:** `updating` checks `getRawOriginal('status')` in [decidee, info_demandee]; `deleting` always throws.
- **Policy:** `viewAny`/`view` for active admin, gestionnaire and evaluateur; `decide` for active admin and evaluateur; everything else false.
- **Service:** constructor-injects `IngredientReviewSubmissionService`. For each method:
  1. `Gate::forUser($actor)->authorize('decide', $review)`
  2. validate inputs
  3. reload the review
  4. check it's the latest review of its ingredient
  5. (approve only) check the fingerprint
  6. inside `DB::transaction`, run a conditional update (`IngredientReview::query()->whereKey($id)->whereIn('status', $allowed)->update([...])`) and throw the "already handled" error when 0 rows changed
  7. update documents with the query builder
  8. return the fresh model
- The conditional update deliberately bypasses the model's `updating` guard; the guard protects against ordinary writes.

## Task 3 — Review queue in `/admin`

Files: `app/Filament/Resources/IngredientReviews/` (new, generated with `php artisan make:filament-resource IngredientReview --view --no-interaction`, then trimmed to List + View), plus `tests/Feature/IngredientReviewQueueTest.php` (new).

Tests first:
- An admin and an evaluator can open the list. A gestionnaire can open the list and view page, but every decision action is hidden. An adherent gets 403 on `/admin/ingredient-reviews` (panel access) and the resource is not in `/portal`.
- **Tabs:** with one review in each status, each tab shows exactly its records. An answered information request (superseded by a resubmission) is absent from « Informations demandées »; its resubmission is in « Soumises ».
- **View page:**
  - shows snapshot values (commercial name, supplier legal name) even after the live supplier is renamed
  - lists the submitted documents' original names, and not a document added after the decision
- **Actions** (`callAction`):
  - Start review on Submitted gives UnderReview
  - Approve with `valid_until` gives Decided/Approved
  - Request information and Refuse without a comment produce form errors and leave the status unchanged
  - visibility per status: Démarrer only on Submitted; none on Decided
- **Approve modal default:** the validity date defaults to the earliest document `valid_until`.

Implementation details: see the design's "Queue" section. Navigation group `Certification`.
- The "latest review" filter is `whereIn('id', IngredientReview::query()->selectRaw('max(id)')->groupBy('lab_ingredient_id'))`, applied to the first three tabs and their badges.
- Wrap service calls so a `ValidationException` becomes a danger `Notification` and halts the action.

## Task 4 — Member review history

Files: `app/Filament/Resources/LabIngredients/Schemas/LabIngredientInfolist.php`, `tests/Feature/LabIngredientReviewHistoryTest.php` (new).

Tests first:
- In `/portal`, an adherent viewing their ingredient after an information request sees the comment text and « Informations demandées », but not the evaluator's name.
- In `/admin`, the evaluator's name is shown.

Implementation: a section « Historique des revues », with a `RepeatableEntry` over `reviews` sorted newest first. Show the reviewer entry only when `Filament::getCurrentPanel()?->getId() === 'admin'`.

## Task 5 — Inline creation with documents

Files:
- `app/Filament/Resources/LabIngredients/Schemas/LabIngredientForm.php` (extract `documentFields()`)
- `app/Filament/Resources/FormulaVersions/Schemas/FormulaVersionForm.php`
- `tests/Feature/FormulaBuilderInlineIngredientTest.php` (new)

Tests first. Use `Storage::fake` (already global) and `UploadedFile::fake()->create('fiche.pdf', 10, 'application/pdf')`.
- Calling the select's create-option action from `EditFormulaVersion`, as the adherent, with supplier, commercial name and one Certificate document creates the ingredient (company = the formula's company), one Document and one `Submitted` review.
- The same with only an `Other` document: no ingredient, no document, no review, plus a visible error.

Check `search-docs` for "testing select create option action" for the exact Filament 5 test call. If the action can't be driven from tests, test `createOptionUsing`'s extracted static handler directly and note this.

Implementation:
- move the repeater item schema to `LabIngredientForm::documentFields(): array` and reuse it in both forms; the inline repeater gets `->minItems(1)`
- `createOptionUsing` wraps create ingredient → create documents → `submit()` in `DB::transaction`

## Task 6 — Finish

1. Full gate: `php artisan test --compact`, PHPStan, Filacheck, `npm run build` (BUILD_SPEC §14 slice-complete check), `graphify update .`.
2. An independent code review subagent on the range since `9e584f9`; fix Critical/Important findings test-first.
3. Commit per task, or as one `feat: complete slice 3 evaluator ingredient review` if the tasks landed together.
