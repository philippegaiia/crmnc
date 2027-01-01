<?php

/*
 * Default values for the settings an administrator can change in Paramètres (see SettingsService).
 *
 * The checklist is provisional: the scientific committee still has to supply the official one.
 */
return [
    'sla_days' => 15,
    'total_tolerance' => 0.01,
    'criteria' => [
        ['label' => 'Composition complète et cohérente avec le type de produit', 'is_required' => true],
        ['label' => 'Noms INCI exacts', 'is_required' => true],
        ['label' => 'Justificatifs des ingrédients suffisants', 'is_required' => true],
        ['label' => 'Ingrédients interdits ou soumis à conditions vérifiés', 'is_required' => true],
        ['label' => 'Allégations biologiques justifiées', 'is_required' => true],
        ['label' => 'Remarques sur la stabilité et la conservation', 'is_required' => false],
    ],
];
