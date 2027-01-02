# Public register of members and products

Date: 2027-01-01
Status: approved by the product owner on 2027-01-01
Mockup: `.scratch/public-directory/mockups/1-registre.html` (« Le registre », chosen by the product owner)

## Intent

Anyone can check whether a cosmetic product is registered with the association, who its members are, and which products have a derogation. The page replaces the hand-kept « Nos Adhérents » list on nouvellecosmetique.org and is always up to date, because it reads the CRM.

**Main visitor:** a shopper holding a product and wondering whether the logo on it is genuine.

**Failure would be** a visitor told "yes" about a product that is no longer covered, or any internal or confidential information reaching the public.

## Approaches

- **A public page in this application (chosen by the product owner).** No copy of the data to keep in step. The main website links to it from its menu.
- **Send the data to the WordPress website.** Rejected: a second copy can fall behind, and it needs a plugin to maintain.

For the search:

- **Livewire (chosen).** The stack already in use; the rules are written once in PHP and tested with Pest. The search is kept in the address, so a result can be shared, and the form still works without JavaScript.
- **Filtering in the browser, like the mockup.** Rejected: every rule would also exist in JavaScript, which this project has no tests for.

## Who and what appears

**A member** appears when all of these are true:
- an active membership covers today (Paris date);
- the company isn't deleted;
- « Afficher dans le registre public » is on for that company.

A member without a registered product still appears, with « Aucun produit enregistré pour le moment ».

**A product** is "registered" when all of these are true:
- its company appears in the register under the rules above;
- it is on an issued attestation of the current membership, whose validity covers today;
- it is not currently suspended or withdrawn;
- every derogation recorded for it on that attestation is still in force: neither expired nor lifted.

Consequences staff should know:
- A product leaves the register when its derogation ends, even though the attestation itself stays valid. The attestation already states that end date. After a renewed derogation, staff replace the attestation to bring the product back.
- At renewal, products disappear until the new period's attestation is issued.

## What visitors see

| Shown | Source |
|---|---|
| Member name | usual name, otherwise legal name |
| Town and département, or country outside France | company address; the département comes from the postcode |
| Link to the member's website | company; only `http` and `https` links |
| Attestation end date | attestation |
| Product name and brand | attestation snapshot, so the page matches the PDF |
| « Dérogation jusqu'au … » or « Dérogation permanente »; only « Dérogation » for a white-label product | attestation snapshot, earliest end date |

**Never shown:** street address, phone, e-mail, contacts, notes, commercial status, payments, attestation number or PDF, formula codes, ingredients, and the reason or conditions of a derogation.

### White-label products

The brand on a white-label product is usually the client's, so listing it under its maker would reveal who makes it. Leaving it out would be wrong too: a shopper would be told a registered product isn't there.

So a product with a white-label client is listed under **its brand**, as a separate entry with « Fabriqué par un adhérent de l'association ». The maker's name, town and website are not in the page, and the client's name field is never shown.

Added while building: this entry shows no attestation end date. The maker's own entry has the same date, so the two could be matched. For the same reason it says that there is a derogation, but never until when or that it is permanent. A client recorded after the attestation also counts, which protects the maker without waiting for a new attestation. One product with a client is enough to keep the company's whole brand apart.

## The page

Address: `/registre`. Layout, type and colours follow the mockup: Spectral and Work Sans, forest green on white, pale green search area, the association's seal. On phones it becomes a single column.

The search ignores accents, capitals and apostrophes, and looks in product names, brands, member names, towns and départements. The page answers in a sentence:

| Result | Answer |
|---|---|
| Nothing typed | « Le registre compte 12 adhérents et 31 produits. » |
| One product | « Oui. Savon au miel, de la marque L'Atelier du Rucher, figure au registre jusqu'au 14 mars 2028. » |
| One product with a derogation | « Oui. Baume à la propolis, de la marque L'Atelier du Rucher, figure au registre avec une dérogation jusqu'au 30 septembre 2027. » |
| Several products | « 4 produits correspondent à « miel », chez 2 adhérents. » |
| One member, no product match | « L'Atelier du Rucher, à Cahors, est adhérent de l'association. 3 produits enregistrés. » |
| Nothing found | « « xyz » ne figure pas au registre. Vérifiez l'orthographe sur l'emballage, ou cherchez seulement le nom de la marque. » |

Singular, plural and white-label entries get their own correct wording. The full list stays below, in alphabetical order ignoring « Le », « La », « Les » and « L' ».

The header links back to the association's website. The short text at the bottom explaining the register and derogations is provisional and can be edited in Paramètres.

## Opening the page, and control by staff

- **Paramètres → Registre public** (admin only): an « Ouvrir le registre au public » switch, **off at first**, and the explanatory text. While it is off, visitors get "page not found". Signed-in staff see the page with a « Non publié » banner, so it can be checked with real data first.
- **Company form** (staff only): « Afficher dans le registre public », on by default. Members see its value but can't change it.
- **Suspended and withdrawn products:** a member can still suspend or withdraw a product, but only staff can undo it. Otherwise a member could put a product suspended by staff back in the register.
- **Company names become staff-only.** Today a member can edit its own legal and usual name, and the change would appear publicly at once. Members can still edit their town and website.
- `/` currently shows Laravel's default welcome page. It will lead to the register when it is open, and otherwise to the member sign-in page.

## Structure

- `App\Services\PublicRegisterService` is the only place that decides what is public. It returns small read-only objects holding only the fields in the table above, never models.
- `App\Services\PublicRegisterSearch` does the matching and writes the answer sentence.
- `App\Livewire\PublicRegister` keeps only the search text as public state, because Livewire sends public state to the browser.
- `config/departments.php` maps postcode prefixes to départements, including Corsica and overseas.
- Migration: `companies.is_listed_publicly`, boolean, default true.
- Fonts are served from our own server through the existing Vite font plugin, so visitors' browsers never contact a third party. No new package.
- No cookies beyond Laravel's session, and no tracking.
- Each visitor can make 120 requests a minute, counted per search even when several are grouped. Search engines may index the page only when it is open.

## Tests

- Each condition for a member and for a product, one at a time, including the last day and the day after, in Paris time.
- Replaced, revoked and expired attestations; a lifted derogation; a permanent one.
- A confidentiality test fills every private field with a recognisable value and checks that none is in the page or its Livewire data, including the maker of a white-label product.
- Every answer sentence, accents and apostrophes, and text typed by a visitor being escaped.
- Closed: not found for visitors and members, visible to staff. Open: visible to all.
- Members can't change their names or the listing switch, even with a forged request.
- A website such as `javascript:…` never becomes a link.
- A fixed number of database queries, however many members there are.
- In the browser: computer, phone, keyboard only, 200 % zoom, and contrast.

## Left out

Map, product photos, logos of members, contact details, a page per member, languages other than French, and an export to WordPress. The map could be added later as a second way in.

## Needed from the association before opening

1. The original seal, ideally as an SVG file.
2. The address of the page, for example `registre.nouvellecosmetique.org`, and a link to it in the main website's menu.
3. The explanatory text, approved.
4. Members told that their name, town, website and registered products will be public.
5. For whoever hosts the site: if it runs behind a proxy or load balancer, trusted proxies must be configured. Otherwise all visitors share one rate limit (120 requests a minute).

## Build order

1. Public rules and search, test-first.
2. Settings, company switch and staff-only names.
3. The page.
4. Full checks, independent review, browser walkthrough. Update BUILD_SPEC §13, which currently excludes a public directory, and CONTEXT.md.
