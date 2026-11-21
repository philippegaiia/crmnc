# Slice 4 — formula submission and freeze

Date: 2026-11-21
Status: approved to proceed by the product owner (2026-11-21, "continue" after the no-QSP decision)
Branch: `slices-1-3-access-formulas-ingredients`

## Intent

A member builds a formula progressively (slice 2), links laboratory ingredients that the committee approves (slice 3), and must then be able to **submit** a version for scientific evaluation. From that moment the submitted composition is the reference the committee judges: it must never change. A correction is a new version (BUILD_SPEC §2 principle 7, §6 rules 3–5). Demo walkthrough step 7: "Submit the ready formula and prove technical editing is blocked."

Slice 5 (evaluation) works on submitted, frozen versions, so this slice is what it builds on.

## Product-owner decision: no QSP (2026-11-21)

Members write their formula **exactly**: every line, water included, carries its own percentage, and the total must equal 100 %. That is how Cosmébio and the member laboratories work, and it matches the EU safety report, which states each ingredient's actual concentration (Regulation 1223/2009, Annex I).

This replaces BUILD_SPEC §6 rule 4 ("With one QSP line … the QSP remainder is calculated"). The `formula_lines.is_qsp` column stays in the database, unused and always false. No migration in this slice.

## Goals

- `FormulaReadinessService`: one place deciding whether a version can be submitted, with precise per-line messages. The product cockpit reuses it.
- `FormulaVersionSubmissionService`: readiness gate, submission and freeze.
- **Freeze** enforced in three layers (BUILD_SPEC §6 rule 5: "UI, policies and services"):
  - the policy denies editing and deleting
  - model guards block changes to lines and technical fields
  - the Edit page is unavailable, so a submitted version opens read-only
- **New version** copies an existing version's lines into a fresh draft, so a correction doesn't mean re-entering the formula.
- **Spec alignment:** BUILD_SPEC, CONTEXT.md and a decision record updated for the no-QSP decision.

## Non-goals (later slices)

- **Creating the formula evaluation on submission, the completeness check and the SLA:** slice 5.
- **Derogation coverage as an alternative to approval:** slice 5. This slice keeps the line check in one method so slice 5 can extend it.
- **Moving a product to a new version automatically**, and marking older versions `remplace`: slice 5, when a version is accepted.
- **The cockpit's label-mockup ("maquette à plat") check:** unchanged; it isn't part of BUILD_SPEC's formula readiness.
- **Withdrawing a submission:** not in BUILD_SPEC. A member who wants a change creates a new version.

## Anti-goals

- A submitted version's lines, percentages or laboratory-ingredient links change by any path: form, Livewire state tampering, model save, or the new-version copy writing into the wrong version. *(The laboratory ingredient **records** themselves are not frozen by this slice. An adherent can still edit an approved ingredient; that turns it into « Modifié depuis l'approbation », and slice 5's acceptance gate (BUILD_SPEC §6 rule 6) checks that the frozen version is still covered. Builder's call, raised by the builder check.)*
- A version is submitted while not ready, or submitted twice concurrently.
- Readiness messages that say "not ready" without saying which line and why.

## Approaches considered

1. **Chosen: readiness and submission as services; a Submit action on the version's Edit page; freeze through policy plus model guards.** It matches BUILD_SPEC §5 (it names both services) and §8 ("a Submit action enabled only when readiness passes", "a disabled technical form after submission"). The same pattern as slice 3.
2. **Submit from the product cockpit.** That's where members look, but a product points to one version and a formula can serve several products (BUILD_SPEC §10: one soap formula for two products). Submission belongs to the version. The cockpit links to the version instead.
3. **A `frozen` flag column.** Redundant: `submitted_at` already marks the freeze (BUILD_SPEC §6 rule 5), and principle 3 says derived state isn't stored twice.

## Design

### Readiness rules (`FormulaReadinessService`)

Signature:
```php
assess(FormulaVersion $version): FormulaReadiness
```
`FormulaReadiness` is a small readonly value object, or an array shape if the builder prefers, following `ProductReadinessService`'s array style. It returns:

- `isReady: bool`
- `total: float`, the sum of line percentages
- `checks`: a list of `{key, label, passed, detail}`, in this order:
  1. `lines_present`, « Lignes de composition »: at least one line.
  2. `percentages_complete`, « Pourcentages renseignés »: every line has a percentage > 0. A line without one is listed.
  3. `total_100`, « Total à 100 % »: the total is within **±0.01 of 100, inclusive at both ends** (99.99 and 100.01 pass; 99.98 and 100.02 fail). Compare in integer ten-thousandths (percentages have 4 decimals: `abs(round(total × 10000) − 1 000 000) ≤ 100`), not with floats, so 100.01 doesn't fail on rounding error. *(Builder's call.)* The detail shows the current total, formatted in French ("Total actuel : 98,5 %"), and the gap ("Il manque 1,5 %" / "Excédent de 0,3 %").
  4. `ingredients_assigned`, « Ingrédients du laboratoire affectés »: every line has a laboratory ingredient.
  5. `ingredients_approved`, « Ingrédients approuvés »: every assigned ingredient has a valid approval (`LabIngredientStatusService::hasValidApproval`).
- `lineIssues`: for each line with a problem, `{position, ingredient (generic display name), message}`. Messages:
  - « Pourcentage manquant »
  - « Ingrédient du laboratoire à sélectionner »
  - otherwise the laboratory ingredient's status label: « Ingrédient en revue », « Informations demandées », « Ingrédient refusé », « Ingrédient à soumettre », « Approbation expirée »
  - « Modifié depuis l'approbation : à soumettre de nouveau » when `hasChangedSinceApproval`

  Line order is `position`, then `id`.
- A line marked `is_qsp` (only possible through old data) is reported as « QSP non accepté : indiquez le pourcentage exact » and blocks submission.

Approval checks reuse `LabIngredientStatusService`. Lines are eager-loaded (`lines.ingredient`, `lines.labIngredient.latestReview`, `lines.labIngredient.documents`) to avoid N+1 queries.

The line check sits in one method, `isLineReady(FormulaLine)` / `lineIssue(FormulaLine)`, so slice 5 can add "or an active covering derogation".

### Product cockpit

`ProductReadinessService` keeps its current check keys (`product_details`, `formula_selected`, `formula_total`, `ingredient_assignments`, `ingredient_approvals`, `flat_label`) and labels, so existing tests and the Blade view keep working. The three formula checks now take their pass/fail and detail from `FormulaReadinessService` instead of recomputing.

New stage: when the product's current version is submitted, the stage is `submitted` and the label « Formule soumise », shown instead of « Brouillon » / « Prêt à soumettre ».

### Submission (`FormulaVersionSubmissionService`)

Signature:
```php
submit(FormulaVersion $version, User $submitter): FormulaVersion
```

1. Authorize with `FormulaVersionPolicy::submit` and throw `AuthorizationException` if denied. Allowed: an active user who can view the version (company boundary) and isn't an evaluateur: the adherent of the formula's company, an admin or a gestionnaire (BUILD_SPEC §3).
2. Reload the version and its lines fresh. If it's already submitted, throw `ValidationException` « Cette version a déjà été soumise. »
3. Run `FormulaReadinessService::assess()`. If not ready, throw `ValidationException` with key `formula` and one message per failing check, keeping the per-line detail.
4. A conditional update `WHERE id = ? AND submitted_at IS NULL` sets `submitted_at = now()` and `workflow_status = soumis`. If 0 rows change, throw « Cette version a déjà été soumise. » (concurrent submission). This is the same pattern as slice 3's decisions.
5. Return the fresh version.

### Freeze

- **`FormulaVersionPolicy`:**
  - `update` and `delete` return false when `submitted_at` is set. Filament then hides the Edit and Delete actions and forbids the Edit page.
  - New `submit` ability (above), true only for unsubmitted versions.
  - New `createVersion(User, FormulaVersion)`: view access and not evaluateur.
- **`FormulaVersion` model guards:**
  - `updating`: if the persisted `submitted_at` is not null, only `workflow_status` (and `updated_at`) may change; anything else throws « Une version soumise ne peut plus être modifiée ; créez une nouvelle version. »
  - `deleting`: a submitted version can't be deleted.
- **`FormulaLine` model guards:** `saving` and `deleting` throw the same message when the line's version is submitted. Check the version's persisted `submitted_at` fresh from the database, not a cached relation, and check both the original and the new `formula_version_id` so a line can't be moved into or out of a submitted version.
- **UI:**
  - A submitted version opens on its View page: an infolist showing status, submitted date, note, the lines (generic ingredient, laboratory ingredient, percentage) and the total.
  - The versions table and relation manager open the View page for submitted versions; their Edit actions are hidden by the policy.

### Submit action and readiness display

- **Readiness panel on the Edit page:** a section « Préparation à la soumission » listing the checks (passed / blocking) and the line issues for the **saved** version, with the note « Enregistrez vos modifications pour mettre à jour ce contrôle. »
- **Submit action:** a header action « Soumettre la formule » on `EditFormulaVersion`.
  - Visible when the policy allows `submit`.
  - Disabled, with a tooltip « La formule n'est pas prête : voir la préparation à la soumission », when readiness fails **on the saved version**. Readiness doesn't follow unsaved form edits; the panel says so. *(Builder's call, raised by the builder check.)*
  - Clicking it opens a confirmation (« Après soumission, la composition ne pourra plus être modifiée. Une correction passera par une nouvelle version. »), then:
    1. saves pending form changes (`$this->save(shouldRedirect: false, shouldSendSavedNotification: false)`)
    2. calls the service
    3. on success, notifies and redirects to the View page
    4. on `ValidationException`, shows a danger notification with the first message and stays on the page

### New version (copying lines)

`FormulaVersionCreationService::createDraft(Formula, User, ?string $versionNote = null, ?FormulaVersion $copyFrom = null)`:
- When `$copyFrom` is given (it must belong to the same formula, otherwise `ValidationException`), copy each of its lines into the new draft: `ingredient_ref_id`, `lab_ingredient_id`, `percentage`, `position`, `technical_comment`; `is_qsp` is always false.
- This happens in the same transaction as the version-number allocation.
- Copied laboratory ingredients keep their links; their approval status is re-evaluated live, as for any draft.

Actions:
- **ViewFormulaVersion** (for submitted versions): « Nouvelle version », with a confirmation. It copies this version, then redirects to the new draft's Edit page. Visible when the policy allows `createVersion`.
- **EditFormula:** the existing « Nouvelle version » now copies the formula's **latest** version (highest `version_number`). It still creates an empty draft if the formula has no versions.
- **CreateFormula** keeps creating an empty v1, and **CreateFormulaVersion** stays an empty draft. Both are unchanged.

### Demo seed

`FormulaVersionSeeder` creates versions that are already submitted, and `FormulaLineSeeder` writes lines into them, so the new guards would break `migrate:fresh --seed`. `ActivitySeederTest` also seeds twice, so the seed must stay re-runnable.

- `FormulaVersionSeeder` creates each version as a draft (`firstOrCreate` on formula + number) and no longer sets status or `submitted_at`.
- `FormulaLineSeeder` skips versions that are already submitted, so a re-run doesn't touch frozen lines.
- A new `FormulaVersionSubmissionSeeder`, run right after the lines, sets the seeded status and `submitted_at` with a query-builder update `WHERE submitted_at IS NULL`. It deliberately bypasses the readiness gate: these are historical demo records, and some reference ingredients that aren't approved. Slice 7 rebuilds the French demo narrative through the real services.

*(Builder's call, raised by the builder check.)*

### Spec and vocabulary updates

- **BUILD_SPEC:**
  - §6 rule 4 becomes: "Every line carries an explicit percentage; the sum must equal 100.00 ± 0.01. QSP is not used (product-owner decision 2026-11-21, see ADR)."
  - §5 `FormulaReadinessService`: "percentage calculation and line readiness".
  - §8 formula builder: drop "→ QSP" and "/QSP".
  - §11 item 8: "percentage validation and submission blocking".
  - §4.2 `formula_lines`: note that the QSP flag is unused.
- **CONTEXT.md:** the **QSP** entry is marked "non utilisé : chaque ligne porte son pourcentage exact".
- **New decision record** `docs/decisions/formula-explicit-percentages.md`, in French, styled like `adherent-portal-panel.md`.

## Constraints

- BUILD_SPEC §2 principles 3, 7 and 8, §3 access matrix, §6 rules 3 and 5. French UI text, English identifiers. No new dependencies, no migration. Pest feature tests written first. Pint, PHPStan (0 errors), Filacheck (no new warnings), `npm run build`.

## Tests the builder must cover (minimum)

- **Readiness:**
  - empty version
  - a line without a percentage
  - totals of 99.99, 100.00 and 100.01 pass; 99.98 and 100.02 fail
  - an unassigned line
  - each non-approved status gives its line message
  - an approved ingredient changed since approval gives the « Modifié… » message
  - an `is_qsp` line blocks
  - a ready version passes
  - the line issues name the generic ingredient and follow line order
- **Submission:**
  - a ready version is submitted (`submitted_at`, `soumis`)
  - a non-ready version is rejected with its messages
  - an already-submitted version is rejected
  - a stale second submission is rejected
  - an evaluateur, an adherent of another company, and an inactive user are denied
  - admin and gestionnaire are allowed
- **Freeze:**
  - after submission, these all throw: updating a line's percentage, creating a line, deleting a line, moving a line into or out of the version, changing `version_note` or `formula_id`, deleting the version
  - changing `workflow_status` still works
  - in Filament: the Edit page of a submitted version is forbidden, the View page shows the lines, and the Delete action is hidden
- **Submit action:**
  - disabled when not ready
  - submits and redirects when ready
  - saves pending edits first: on a ready saved version, change the version note in the form and submit; the note is saved and the version is submitted
  - pending edits that break readiness are rejected: on a ready saved version, change a percentage so the total is 90 and submit; the service rejects it after the save, and the version stays a draft
- **New version:**
  - copies all lines with their values into the next version number, as a draft with no `submitted_at`
  - the source version is unchanged
  - copying from another formula's version is rejected
  - « Nouvelle version » on EditFormula copies the latest version
- **Cockpit:**
  - the existing `ProductCockpitTest` cases still pass
  - a product whose current version is submitted shows « Formule soumise »
- **End to end** (BUILD_SPEC §11 items 8 and 9):
  1. Build a formula with a pending ingredient: Submit is disabled.
  2. Approve the ingredient through the decision service: Submit becomes enabled.
  3. Submit: technical editing is blocked.

## Left to the builder

- Whether `FormulaReadiness` is a value object or an array shape.
- The exact Filament API for a disabled action with a tooltip, the readiness section and the View infolist. Verify against the Filament 5 docs.
- Exact French wording beyond the messages fixed above.
