<?php

namespace Database\Seeders;

use App\Enums\UserRole;
use App\Models\Company;
use Database\Seeders\Concerns\CreatesDemoAccounts;
use Illuminate\Database\Seeder;

class UserSeeder extends Seeder
{
    use CreatesDemoAccounts;

    public function run(): void
    {
        $this->ensureDemoAccountsAllowed();

        $users = [
            ['name' => 'Phil', 'email' => 'phil@mail.com', 'role' => UserRole::Admin, 'company' => null],
            ['name' => 'Gestionnaire Démo', 'email' => 'gestionnaire@cosmebio.test', 'role' => UserRole::Gestionnaire, 'company' => null],
            ['name' => 'Évaluatrice Démo', 'email' => 'evaluateur@cosmebio.test', 'role' => UserRole::Evaluateur, 'company' => null],
            ['name' => 'Claire Martin', 'email' => 'adherent@mediterranee.test', 'role' => UserRole::Adherent, 'company' => 'Laboratoires Méditerranée SAS'],
            ['name' => 'Julien Roux', 'email' => 'adherent@maison-botanique.test', 'role' => UserRole::Adherent, 'company' => 'Maison Botanique Provence SARL'],
        ];

        foreach ($users as $user) {
            $this->demoAccount(
                $user['email'],
                $user['name'],
                $user['role'],
                $user['company'] === null ? null : Company::query()->where('legal_name', $user['company'])->firstOrFail(),
            );
        }
    }
}
