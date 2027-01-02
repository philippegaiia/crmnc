# Slice 5: formula evaluation, derogations and settings

Date: 2027-01-01
Status: the product owner gave the go-ahead on the approach and its five choices, and asked that variables can be changed in settings (2027-01-01)
Branch: `slices-1-3-access-formulas-ingredients`

## Intent

The committee evaluates a submitted, frozen formula against a checklist and a deadline, then accepts or refuses it. When an ingredient can't be approved, the committee can still allow one precise use of it through a separate derogation. The values the committee may want to change live on a settings page, not in code.

## Choices

Proposed by Claude and covered by the go-ahead:

1. The checklist is provisional until the committee supplies the real one. Each evaluation records the version of the list it used.
2. The deadline starts when the evaluator marks the file complete.
3. Line, version and all-uses derogations count for submission and acceptance. A product-scoped derogation counts only for that product's technical eligibility.
4. Line and version derogations don't carry over to a new version. All-uses and product ones do.
5. Accepting a version marks the previously accepted one `remplace`. Products keep their current version until the member switches.

## Settings

An admin-only « Paramètres » page in `/admin`, group Administration.

| Setting | Default | Bounds | Applies to |
|---|---|---|---|
| Evaluation deadline, calendar days | 15 | 1 to 365 | files marked complete from now on |
| Tolerance on the 100 % total | 0.01 | 0 to 1 | every readiness check from now on |
| Checklist: label and required flag per criterion | provisional list | at least one criterion | evaluations opened from now on |

- Stored in a `settings` table (key, JSON value, last editor). Defaults live in `config/evaluation.php`, so the app works with an empty table.
- **Changing a setting never rewrites an evaluation already under way.** The number of days is copied onto the evaluation when the file is marked complete, and the criteria are copied as rows when it opens.
- Changing the checklist increases its version number. Saving it unchanged doesn't.

## Data

- **`formula_evaluations`**: as BUILD_SPEC §4.5, one per version, plus `sla_days` (copied setting) and `status_comment` (why the file is incomplete or waiting).
- **`evaluation_checks`**: as §4.5, plus `is_required` and `position`. `result` is null until answered.
- **`derogations`**: as §4.5, plus `lifted_by` and `ingredient_fingerprint`.
- Actor and subject foreign keys restrict deletion, so the record of who decided can't be erased.

## Evaluation workflow

| Action | From | To | Version status |
|---|---|---|---|
| Submission opens it | | `a_controler` | `soumis` |
| Mark incomplete (comment required) | `a_controler` | `incomplet` | `incomplet` |
| Mark complete | `a_controler`, `incomplet` | `en_etude` | `en_etude` |
| Pause (comment required) | `en_etude` | `en_attente` | `attente_info` |
| Resume | `en_attente` | `en_etude` | `en_etude` |
| Accept | `en_etude` | `decide` | `accepte` |
| Refuse (summary required) | `en_etude` | `decide` | `refuse` |

- Active admins and evaluators only. No locking; the evaluator recorded is whoever acted last.
- Each action is a conditional update in a transaction, as in slice 3.
- Checks are answered while `en_etude`.
- **Accept** requires every line to be covered, every required check to be `conforme` or `non_applicable`, and no more recent version already accepted.
- A decided evaluation and its checks can't be changed. Evaluations are never deleted.
- A submitted version's status follows only the transitions above, enforced in the model.

Deadline: `due_at = complete_at + sla_days + total_paused_seconds`. While paused, the remaining time is `due_at - paused_at`.

## Versions submitted before this slice

A migration opens an evaluation for each, at the matching stage. Files under study get a fresh deadline. Past decisions are kept with no name or date, because the application never recorded them.

## Derogations

- Granted by an admin or evaluator from the ingredient review screen. It never touches the review.
- The chosen line, version or product must belong to the ingredient's company; a line or version must use the ingredient.
- Derived status: lifted, upcoming, expired or active.
- A granted derogation can't be edited or deleted. It can be lifted once, with a reason.
- **It covers the ingredient as it was when granted.** If the supplier, grade or another essential field changes, it stops covering. Otherwise a member could swap the material behind an all-uses derogation. Added documents don't matter.
- Draft lines, versions and products with a derogation can't be deleted.
- **Line and version derogations cover the agreed amount, or less.** The line's percentage, or the ingredient's total in the version, is stored when granted (`max_percentage`). If the member raises it, the derogation stops covering. *(Added after the independent review.)*
- It can only be granted while the review on screen still describes the ingredient. If the member has changed it since, they must submit it again. *(Added after the independent review.)*
- An ingredient with reviews, derogations or formula lines can't move to another company.

## Screens

- `/admin`: evaluation queue with tabs, evaluation screen, derogation list and detail, settings page.
- `/portal`: members see the evaluation's status, deadline, comment and decision on their version, and derogations on their ingredient.
- The product cockpit follows the real stage (submitted, in review, accepted, refused) and shows technical eligibility.

## Not in this slice

Notifications, dashboard widgets and demo narrative (slice 7), attestations (slice 6), evidence documents attached to a check (the column exists, no upload yet).

## Spec updates

BUILD_SPEC §6 rules 4 and 11 and §4.5: 15 days and ±0.01 become defaults that an admin can change.
