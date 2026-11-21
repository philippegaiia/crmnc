# Décision : pourcentages explicites, sans QSP

**Date : 21 novembre 2026**  
**Statut : Acceptée**

---

## Contexte

Le `BUILD_SPEC.md` initial autorisait une ligne « QSP » par version de formule : l'ingrédient, généralement l'eau, complétait automatiquement la formule à 100 %. La convention reste courante dans l'écriture des formules (« eau qsp 100 % »), mais le rapport de sécurité exigé par le règlement (CE) n° 1223/2009 (annexe I) indique la concentration réelle de chaque ingrédient.

Les laboratoires adhérents et le référentiel Cosmébio écrivent leurs formules avec le pourcentage exact de chaque ingrédient, eau comprise.

## Décision

- Chaque ligne de composition porte son pourcentage explicite, eau comprise.
- Une version n'est prête à être soumise que si le total est égal à 100 % à ±0,01 près (bornes incluses).
- La QSP n'est pas proposée dans le formulaire ; une ligne marquée QSP (données anciennes) bloque la soumission avec le message « QSP non accepté : indiquez le pourcentage exact ».
- La colonne `formula_lines.is_qsp` est conservée dans le schéma, toujours à faux ; aucune migration n'est nécessaire.

## Conséquences

- `FormulaReadinessService` vérifie la présence de lignes, les pourcentages renseignés, le total à 100 % et l'approbation des ingrédients du laboratoire.
- La composition soumise et figée est exactement celle que l'adhérent a saisie : le comité évalue des valeurs réelles.
- Le `BUILD_SPEC.md` (§4.2, §5, §6 règle 4, §8, §9, §11) et le `CONTEXT.md` sont alignés sur cette décision.
