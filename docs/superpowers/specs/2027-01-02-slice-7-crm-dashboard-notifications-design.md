# Slice 7: follow-up, dashboards, notifications and demo data

Date: 2027-01-02
Status: approved by the product owner on 2027-01-02
Branch: `slices-1-3-access-formulas-ingredients`

## Intent

Slices 1 to 6 record the work. Slice 7 tells each person what to do next: whom to call back, which memberships end soon, which files are waiting, and, for a member, what the association has decided.

**Failure would be** a dashboard that says all is well when something is late, a member seeing the association's notes about them, or a decision blocked because a message couldn't be sent.

## Approaches

**Deadlines**
- **Worked out from the dates each time a page opens (chosen).** Always right, and nothing to run in the background.
- **A nightly job that creates reminders.** Rejected for now: it needs a scheduler on the server, and if it stops, nobody notices. It becomes useful once real emails go out.

**Messages**
- **A bell in both areas, with the French emails written but switched off (chosen).** Members are told today, with no mail provider.
- **Emails only.** Rejected: the prototype sends no real email, so nobody would be told anything.

**Demo data**
- **Created through the real services, at past dates (chosen).** It obeys every rule, and the seed doubles as a test.
- **Written directly into the tables**, like today's seeders. Rejected: it can show situations the application forbids.

## 1. Demo data

Built first, so every later screen has something to show.

**Security fix.** The current `UserSeeder` creates an administrator whose password is written in the code, and nothing stops it from running on a live server. BUILD_SPEC §10 and the README already forbid this. Seeders that create accounts will:
- refuse to run outside `local` and `testing`;
- take the password from `SEED_USER_PASSWORD`, and stop with a clear message if it is empty;
- never change the password of an account that already exists.

The four accounts named in the README are added. The existing local accounts stay.

**The story.** Dates are relative to the day of seeding.

| Company | Shows |
|---|---|
| Savonnerie des Alpilles | Previous membership with its attestation; current one partly paid, ending within 60 days; one accepted soap formula used by two products, one of them white-label; a derogation on one formula line, ending in 45 days |
| A cream laboratory | A hand-cream formula under study, due in 6 days; a second formula blocked by an ingredient awaiting review; no attestation yet |
| A Spanish laboratory | Prospect, campaign « Développement Espagne », an overdue follow-up |
| A LinkedIn contact | New information request |

It also covers two coconut oils from different suppliers, an active member whose attestation is ready to prepare, and an information request awaiting a member's answer.

- `DemoSeeder` only adds records. Running it twice creates nothing twice.
- **Your local database is not reset.** It is backed up, then the story is added beside what is there.

**BUILD_SPEC §10 contradicts §6 on one point:** it asks for a cream formula under evaluation that has a pending ingredient, but the application refuses to submit such a formula. The story uses two formulas instead.

## 2. Following up companies

### Commercial status

The status is no longer a field on the edit form. An action « Changer le statut » records who, when, from, to and why.

- A reason is required to move to « Sans suite » and to leave it. Otherwise it is optional.
- Any other move is allowed, including backwards.
- A new company's first status is recorded too. It can only be one of the four prospect statuses: « Converti » comes from a membership, and « Sans suite » needs a reason.
- Activating a membership moves the company to « Converti », recorded as « Adhésion activée ».
- History rows can't be edited or deleted. The model refuses a status change made any other way.

### Activities and tasks

One list per company, holding two kinds of entry:

| | Activité | Tâche |
|---|---|---|
| Meaning | something done | something to do |
| Required | type, date (not in the future) | type, due date, person responsible |
| Status | Terminée | À faire, En cours, Terminée, Annulée |

- Types are those in BUILD_SPEC §12: call, email, kit sent, backlink checked, meeting, and so on.
- Both can carry a contact, a product, a campaign and a comment. The contact and product must belong to the company.
- The person responsible is an active admin or gestionnaire.
- « Terminer » on a task asks for the date and a comment, and can create the next task in the same step.
- A task is late when its due date is before today in Paris.
- Entries can be corrected. A task is cancelled rather than deleted; only an admin can delete an entry.

The company page shows the date of the last marketing kit, backlink check and booklet participation, worked out from the activities. Campaign is free text that suggests the names already used.

### Who can do what

| | Admin | Gestionnaire | Évaluateur | Adhérent |
|---|---|---|---|---|
| Change a commercial status | yes | yes | no | no |
| Activities and tasks | manage | manage | read | **never sees them** |
| Status history | read | read | read | **never sees it** |

## 3. Lists that show what needs attention

No new screens for these: tabs with counters on the existing lists.

| List | New tabs |
|---|---|
| Sociétés | Prospects, Adhérents actifs, Anciens adhérents, Espagne (country or language) |
| Tâches (new list) | Les miennes, En retard, Toutes |
| Adhésions | En attente, À renouveler, Solde à régler, Attestation à préparer |
| Attestations | À compléter (staff only) |
| Évaluations | Incomplètes, separated from « À contrôler »; « En étude » sorted by due date |
| Versions de formule | Ingrédients à associer |
| Ingrédients du laboratoire | Échéance proche |
| Dérogations | Échéance proche |

- **À renouveler:** the membership is active, ends within the alert period, and the company has no later one. One that ended during the last alert period without a renewal also stays listed, so a late renewal doesn't vanish.
- **Solde à régler:** pending or active, with less received than due.
- **Attestation à préparer:** active today, at least one eligible product, and no attestation in force for that membership.
- **À compléter:** the attestation is in force, its membership is active today, and an eligible product is missing from it or listed with an older formula version. A product left out on purpose stays listed until it is no longer eligible.
- **Échéance proche:** an approval or document (ingredients), or a derogation, that ends within the alert period. What ended during the last alert period stays listed, as for memberships. A document is ignored when another of the same kind and issuer is valid longer, and a derogation when another covers the same use and composition for longer, without a gap.

**New setting in Paramètres:** « Alerter avant une échéance », in days. Default 60, from 1 to 365. It drives all the lists above.

## 4. Home pages

**Staff, `/admin`.** Each counter opens the matching list. Roles see only their own work.

```text
À traiter
  Gestionnaire   Tâches en retard 2 | À renouveler 1 | Soldes à régler 1 | Attestations à préparer 1 | Attestations à compléter 1
  Évaluateur     Ingrédients à revoir 3 | Dossiers à contrôler 1 | En étude 1, 0 en retard | Dérogations proches 1
  Admin          both rows

Mes prochaines tâches            Dernières activités
  15 janv.  Relance  Alpilles      2 janv.  Appel  Dermalab

Prospects   Demande d'information 2 | Prospect qualifié 1 | Dossier envoyé 1 | Relance 0
```

Evaluators see neither the prospects row nor the tasks. The Filament promotional block is removed.

**Members, `/portal`.** Their own company only.

```text
Mon adhésion      Active jusqu'au 14 février 2027      Attestation NC-2027-0003  Télécharger

À faire
  Compléter : Huile de coco vierge (informations demandées)
  Compléter : Crème mains, version 1 (dossier incomplet)

Mes produits
  Savon au miel       Accepté, sur l'attestation
  Crème mains         En étude, réponse prévue avant le 8 janvier
```

« À faire » also lists an unfinished or refused formula, a product without a formula, and a product still on an older version than the accepted one.

Members aren't shown staff counters, tasks or notes. A counter at zero stays visible as zero. When nothing needs doing, the page says so.

## 5. Notifications

A bell in both areas. Each message is a short French sentence with a link to the record.

| When | Who is told |
|---|---|
| A member submits or resubmits an ingredient, or submits a formula | active evaluators; active admins if there are none |
| An ingredient is approved, refused, or needs information | the company's active users |
| A formula is accepted, refused, incomplete or needs information | the company's active users |
| A derogation is granted or lifted | the company's active users |
| A membership is activated | the company's active users |
| An attestation is issued, replaced or revoked | the company's active users |
| A task is assigned to someone else | that person |

- Whoever did the action isn't notified.
- A message is sent only after the change is saved. If sending fails, the error is logged and the decision stands.
- A derogation message links to the ingredient, since members have no derogations screen.
- The evaluator's comment isn't copied into the message: the link leads to it, behind sign-in.
- **Emails:** every message also has a French email. They stay off through `FEATURE_EMAILS=false` and, when switched on, go to the log file until the association has chosen a mail provider.
- The bell works without a background worker. Emails will need one.

## Technical notes for the builder

- Tables: `commercial_status_histories`, `activities`, `notifications`. Migrations only add. Existing companies get one opening history row.
- `activities` stores a task's due date as a plain date, like memberships, and not as a time.
- Services: `CompanyStatusService`, `ActivityService`, `FollowUpService` (every list definition, used by both tabs and counters so that they can't disagree), `MemberDashboardService`. Notifications are sent from the services that make the decisions.
- All day comparisons use `ParisCalendar`.
- « Attestation à préparer » filters in SQL first, then asks `ProductReadinessService`, with relations loaded in advance.
- A user named in an activity or a status change is deactivated, never deleted (`User::hasRecordedActions()`).
- `config/features.php` is created, as BUILD_SPEC §1 requires.

## Build order

1. Account seeding fix and demo data.
2. Commercial status, activities and tasks.
3. Lists and home pages.
4. Notifications.
5. The complete journey as one test, full checks, independent review, browser walkthrough with each role.

Each step is test-first and committed separately. Demo activities and tasks are added to the story in step 2.

## Tests that must exist

- Account seeding refuses other environments and an empty password, and keeps existing passwords; the story seeds twice without duplicates.
- Status history for every path, the required reasons, and refusal of a direct change.
- Members can't reach activities, tasks or history through pages, relations or forged requests. Evaluators can read but not write.
- A contact or product from another company is refused.
- Every list at its boundary days, in Paris time; each counter equals the number of rows in its list.
- The member home page never shows another company's data.
- Each notification reaches exactly the right people, never the person who acted or an inactive user, and never after a cancelled transaction; a sending failure leaves the decision in place.
- The whole journey: member enters a formula, evaluator approves and accepts, staff issue the attestation, and the home pages follow at each step.

## Not in this slice

- Real email, automatic reminders to members, and translated messages.
- Acknowledgements of receipt: the screen already confirms a submission. To be added with real emails.
- INCI components of blends, image conversion of uploaded documents, and label mock-ups. BUILD_SPEC asks for the first two, including in the demo data, but no slice has built them.
- Import of the association's existing contacts.

## Spec updates, made as each step is built

BUILD_SPEC §4.6 (due date as a day), §8 (alert setting), §10 (the cream formula, the added accounts, what the demo leaves out) and §13; CONTEXT.md (Activité, Tâche, and the outdated « à venir » notes on derogations and evaluations); README (accounts).
