# Handoff: slice 5, formula evaluation and derogations

Status: needs-info (design not written yet; see "Open questions")
Branch: `slices-1-3-access-formulas-ingredients`, pushed at `921b104`. `main` still holds only the scaffold and there is no PR.

## Where the project stands

Slices 1 to 4 are built. Last full run at `921b104`: 189 tests pass, PHPStan 0 errors, Filacheck 2 known `Placeholder` warnings, `npm run build` succeeds. Nothing has been clicked through in a browser yet.

| Slice | State | Main pieces |
|---|---|---|
| 1. Access | done | roles, `CompanyAccessService`, `/portal` for members, `/admin` for staff |
| 2. Products and formulas | done | products, formulas, versions, lines |
| 3. Ingredient review | done | `IngredientReviewSubmissionService`, `IngredientReviewDecisionService`, `LabIngredientStatusService`, review queue in `/admin` |
| 4. Submission and freeze | done | `FormulaReadinessService`, `FormulaVersionSubmissionService`, guards on `FormulaVersion` and `FormulaLine` |
| 5. Evaluation and derogations | **next** | nothing built: no tables, models or enums |

Slices 6 (memberships, payments, attestations) and 7 (CRM, notifications, demo data) come later.

## Product-owner decisions already made

Don't reopen these.

- Two panels: members enter data in `/portal`, staff review and approve in `/admin` (`docs/decisions/adherent-portal-panel.md`).
- No QSP: every line has an exact percentage and the total is 100 % ± 0.01 (`docs/decisions/formula-explicit-percentages.md`).
- Starting an ingredient review doesn't lock it: any active admin or evaluator can decide it.

## What slice 5 must deliver

Sources: BUILD_SPEC §3, §4.5, §5, §6 rules 6, 7 and 11, §8 "Formula evaluation", §11 items 11 to 13, §12 (exact enum values and labels); functional spec §4.16 to §4.18.

- Tables, models and factories: `formula_evaluations`, `evaluation_checks`, `derogations`.
- `DerogationCoverageService`: whether an active derogation covers one exact formula-line usage.
- `FormulaEvaluationSlaService`: 15 calendar days from `complete_at`, paused in `en_attente`, remaining time preserved across repeated pauses.
- `FormulaEvaluationDecisionService`: accept or refuse. Accepting requires every line of the frozen version to be covered by an approval or an active derogation, and every required check to be compliant or not applicable.
- An evaluation is created when a version is submitted.
- Evaluation screens in `/admin`: checklist, due date, suspended time, blocking lines, coverage, decision history.
- « Create derogation » from the ingredient review screen. It never changes the review decision.
- Only active admins and evaluators evaluate or grant and lift derogations.

## Where it plugs in

- `FormulaReadinessService::lineIssue()` is the single line check, written so derogation coverage can be added. The separate `ingredients_approved` check calls `hasApprovedIngredient()` and must change with it, or the two will disagree.
- `FormulaVersionSubmissionService::submit()` already runs in a transaction. Create the evaluation inside it.
- The `FormulaVersion` guard lets `workflow_status` change to anything after submission. Slice 5 should restrict it to valid transitions made by services.
- `ProductReadinessService` takes its ingredient check from `FormulaReadinessService`.
- `FormulaVersionSubmissionSeeder` marks demo versions as submitted without going through the service, so they will have no evaluation unless the seed is extended. The seed must stay re-runnable (`ActivitySeederTest` seeds twice).
- `IngredientReviewDecisionService` is the pattern to copy for decisions: policy check, allowed source statuses, then a conditional update so two people can't both decide.

## Open questions for Philippe

Ask before writing the design. The suggestions are mine, not decisions.

1. **What does the scientific grid contain?** The functional spec says the committee still has to supply it. Suggestion: a short provisional list in a config file, clearly labelled as provisional, with a grid version stored on each evaluation.
2. **How does a product-scoped derogation count at submission?** A version can serve several products, and submission has no product in context. Suggestion: line, version and all-uses derogations count toward submission; a product-scoped one counts only for that product's eligibility.
3. **When does the 15-day clock start?** It runs from `complete_at`, so someone has to mark the dossier complete. Suggestion: the evaluator does, with a « Dossier complet » action.
4. **Does a derogation follow into a new version?** Line and version scopes point at one exact version. Suggestion: no, it has to be granted again; only all-uses and product scopes carry over.
5. **What happens when a version is accepted?** Slice 4 left two things to slice 5: marking older versions `remplace`, and moving products to the accepted version. Suggestion: mark the previously accepted version as replaced, and leave the product's current version for the member to change.

## Known issues, not blocking

- Deleting a user blanks `reviewer_id` on decided reviews (`nullOnDelete`). Don't repeat this on evaluation and derogation actor columns.
- On SQLite, two truly simultaneous decisions could show an error page instead of the friendly message. No double decision is possible.
- The version edit page runs the readiness check about 4 times per load.
- The main ingredient form doesn't block tampered file paths. The inline form does. Turning it on in the main form made its upload test fail.
- `IngredientReviewSubmissionService` accepts an unchanged, already approved ingredient; only the interface hides the action.

## Practical notes

- **Don't run `migrate:fresh` on the local database without asking Philippe.** It wipes the data. Tests use an in-memory database.
- Dates are immutable app-wide: type-hint `CarbonInterface`, not `Carbon`.
- PHPStan rejects `find($id)` and `findOrFail($id)` with an untyped ID. Use `whereKey($id)->first()` or `firstOrFail()`.
- In tests that fill a repeater inside a form or modal, call `Repeater::fake()` first so item keys are predictable.
- Feature tests fake the `local` disk globally in `tests/Pest.php`.
- `graphify-out/` is git-ignored. Run `graphify update .` after each batch of code changes.

## How slices 3 and 4 were worked

1. Write a design in `docs/superpowers/specs/` and get Philippe's approval.
2. Build in small commits, each with failing tests first.
3. Have a reviewer with no prior context check the whole range, then fix what it finds, test-first.

The two existing designs in that folder show the expected level of detail.

Gate before each commit:

```bash
vendor/bin/pint --dirty --format agent
php artisan test --compact
vendor/bin/phpstan analyse --no-progress --memory-limit=1G
vendor/bin/filacheck
```

Also run `npm run build` before calling the slice complete.
