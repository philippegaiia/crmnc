# Slice 6: memberships, payments and attestations

Date: 2027-01-01
Status: approved by the product owner on 2027-01-01, including the 12-month membership period
Branch: `slices-1-3-access-formulas-ingredients`

## Intent

Staff follow each laboratory's yearly membership and its payments, then issue an official PDF that lists the laboratory's accepted products. An issued attestation must stay exactly as it was, whatever changes later in the application.

**Failure would be** an issued attestation that changes, a payment that silently activates a membership, or one laboratory seeing another's data.

## Approaches

- **Save the PDF and a snapshot of its data when it is issued (chosen).** It takes storage space, but the document can never change.
- **Recreate the PDF on each download.** Rejected: a later change to the template, a product or the signatory would alter an official document.
- **Membership period:** calendar year or 12 months from joining. The product owner chose **12 months from joining**.

## What the 12-month period changes

BUILD_SPEC assumed one membership and one attestation per company per calendar year. That no longer fits, because a period covers parts of two years.

- A membership is identified by its start and end dates. "One per company per year" becomes "a company's memberships never overlap". A terminated membership counts only up to its termination date.
- A period from 15 March 2027 ends on 14 March 2028.
- Staff pick a membership, not a year, when they issue an attestation.
- The attestation is valid from its issue date to the end of the membership, and the PDF shows both dates.
- The number `NC-YYYY-####` uses the Paris year of **issue**, and restarts at 0001 each year.

## Memberships

| Action | From | To | Rule |
|---|---|---|---|
| Create | | `en_attente` | Start date proposed: the day after the company's latest membership ends (a pending one counts; one terminated before it began doesn't), otherwise today |
| Edit dates and amount | `en_attente` | | The end date follows from the start date and the duration setting |
| Activate | `en_attente` | `active` | By hand; records who and when |
| Terminate | `active` | `resiliee` | Date and reason required; the date falls within the period and is not in the future |
| Delete | `en_attente` | | Only without payments |

- Stored statuses are `en_attente`, `active` and `resiliee`. « Expirée » and « À venir » are worked out from the dates, using `ParisCalendar`.
- After activation the dates are fixed. The amount due can still be corrected until termination.
- A company is an active member when an active membership covers today.
- Activation doesn't change the company's commercial status. Its history belongs to slice 7.

## Payments

- Date (not in the future), positive amount, `encaissement` or `remboursement`, method, optional reference.
- A refund can't exceed the net amount received.
- A payment is never edited or deleted. A mistake is cancelled with a reason and stays visible, but no longer counts. A receipt can't be cancelled if that would leave refunds above receipts.
- Payments can be recorded on a membership in any status, so a terminated one can be refunded.
- Amounts are compared in whole cents, never as floats.

Payment status, in this order:

| Status | When |
|---|---|
| Payé | the net amount received covers the amount due, including when nothing is due |
| Remboursé | there was a refund and the net amount is zero |
| Non payé | the net amount is zero |
| Partiel | otherwise |

Money received above the amount due is shown as « Trop-perçu ». Currency is EUR only.

## Attestations

**Issuing requires**
- a membership that is active and covers today;
- at least one product, all from that company, technically eligible (`ProductReadinessService`) and neither `suspendu` nor `retire`;
- no attestation currently issued for that membership; otherwise staff replace it;
- the association's address and signatory filled in under Paramètres.

An unpaid or partly paid membership shows a warning but doesn't block.

**Issuing does this in one transaction:** rechecks everything above, takes the next number, saves the snapshots, creates the PDF, stores it privately and records it as a document with its SHA-256. If a step fails, nothing remains, including the file and the number. A unique constraint guards the number, and a partial unique index guarantees one issued attestation per membership.

**Snapshots**
- On the attestation: company name and address, association details, signatory, wording, and validity dates.
- On each product row: name, brand, white-label client, category, formula code and version, decision and date, and active derogations with their expiry dates.

**Preview:** the same PDF marked « APERÇU », without a number and never stored.

**Replacing:** same conditions, plus a reason. It creates a new number and a fresh snapshot; the old attestation becomes `remplacee` and links to the new one. Both happen together.

**Revoking:** reason required, allowed even after the membership ends. It can't be undone, but a new attestation can be issued if the conditions are met.

- An issued attestation, its product rows and its document can't be edited or deleted. Only its status, replacement link and revocation fields can change, and only through these actions. This is enforced in the models.
- A product that has been attested can't be deleted.
- A later derogation expiry, membership termination or product change doesn't affect an issued attestation.
- `brouillon` isn't used: the preview replaces drafts.

**The PDF** is in French, A4, made with Dompdf: association, number, company, validity period, product table, wording, issue date and signatory. A product relying on a derogation reads « Accepté avec dérogation », with the expiry date if there is one. **The ingredient isn't named**, because laboratories may show this document to customers. Dompdf runs without remote files, PHP or JavaScript, and all text is escaped.

## Settings

Added to « Paramètres », admin only. A change applies to new memberships and attestations, never to existing ones.

| Setting | Default | Bounds |
|---|---|---|
| Default membership fee | empty; staff enter the amount | 0 or more, 2 decimals |
| Membership duration, months | 12 | 1 to 24 |
| Association name | Nouvelle Cosmétique | required |
| Association address | empty | required before issuing |
| Signatory name and role | empty | required before issuing |
| Attestation wording | provisional text | required |

## Who can do what

| | Admin | Gestionnaire | Évaluateur | Adhérent |
|---|---|---|---|---|
| Memberships and payments | manage | manage | read | read own |
| Issue, replace, revoke | yes | yes | no | no |
| Download an issued attestation | yes | yes | yes | own |
| Download a replaced or revoked one | yes | yes | yes | no |

Inactive users can do none of this. BUILD_SPEC §3 gives members "own company only" under managing memberships; this design reads that as viewing, since members shouldn't activate themselves.

## Screens

- **`/admin`, company page:** membership status, and tabs for memberships and attestations.
- **`/admin`, Adhésions:** list with period, status, amount due, amount received and payment status. The detail page holds the payments and the actions, including « Émettre une attestation ».
- **`/admin`, Attestations:** list and detail with the products as attested, download, replace and revoke.
- **`/portal`:** « Mon adhésion » (period, status, amount due, payments) and « Mes attestations » (download; replaced or revoked ones stay listed with their status and the revocation reason).
- Downloads go through a signed-in route that checks the policy. Files are never public.

## Build order

1. Settings, memberships and payments, with screens in both areas.
2. Attestation data and issuing, PDF, replacement and revocation.
3. Attestation screens and downloads.
4. Full checks, independent review, browser walkthrough.

Each step is test-first and committed separately. `dompdf/dompdf:^3.1` is added in step 2, as BUILD_SPEC §1 authorises. The migrations only add tables. The local database is backed up before they run.

## Tests that must exist

- Payment never activates a membership; activation records who and when.
- Overlaps are refused, including at the exact boundary days; periods starting on 29 February and the last day in Paris time are covered.
- Every payment status, over-refunds and cancellations.
- Renaming a product, company or signatory leaves the snapshot and the PDF's SHA-256 unchanged.
- Numbers run in sequence, restart each Paris year, and a failed issue leaves no number or file.
- Ineligible products, or products from another company, are refused even if the form is bypassed.
- Replacing, revoking, and refusal to edit or delete.
- Access and downloads for each role and across companies.

## Not in this slice

Renewal reminders, "attestations to prepare", dashboard and commercial-status history (slice 7). Logo on the PDF, invoices, online payment, other currencies, and the image-processing document pipeline.

## Spec updates, made in step 1

BUILD_SPEC §4.1, §4.5, §5, §8 and §12, and CONTEXT.md (Adhésion, Attestation): 12-month periods instead of calendar years, the derived « À venir » status, cancelled payments, and the unused draft status.
