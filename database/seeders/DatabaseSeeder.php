<?php

namespace Database\Seeders;

use Database\Seeders\Concerns\CreatesDemoAccounts;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use CreatesDemoAccounts;

    /**
     * Seed the application's database.
     */
    public function run(): void
    {
        $this->ensureDemoAccountsAllowed();

        $this->call([
            CountrySeeder::class,
            CompanySeeder::class,
            ContactSeeder::class,
            UserSeeder::class,
            ProductCategorySeeder::class,
            IngredientCategorySeeder::class,
            IngredientRefSeeder::class,
            SupplierSeeder::class,
            LabIngredientSeeder::class,
            FormulaSeeder::class,
            FormulaVersionSeeder::class,
            FormulaLineSeeder::class,
            FormulaVersionSubmissionSeeder::class,
            ProductSeeder::class,
            DemoSeeder::class,
        ]);
    }
}
