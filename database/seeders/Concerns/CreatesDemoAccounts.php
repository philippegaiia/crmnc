<?php

namespace Database\Seeders\Concerns;

use App\Enums\UserRole;
use App\Models\Company;
use App\Models\User;
use RuntimeException;

/**
 * Demonstration accounts exist only in local and testing, with the password the developer configured.
 */
trait CreatesDemoAccounts
{
    private function ensureDemoAccountsAllowed(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo accounts can only be created in the local and testing environments.');
        }

        if (blank(config('demo.password'))) {
            throw new RuntimeException('Set SEED_USER_PASSWORD in .env before creating the demo accounts.');
        }
    }

    /**
     * An existing account is left exactly as it is, password included.
     */
    private function demoAccount(string $email, string $name, UserRole $role, ?Company $company = null): User
    {
        $this->ensureDemoAccountsAllowed();

        $user = User::query()->where('email', $email)->first();

        if ($user === null) {
            $user = new User([
                'email' => $email,
                'name' => $name,
                'password' => (string) config('demo.password'),
                'role' => $role,
                'company_id' => $company?->getKey(),
                'is_active' => true,
            ]);
            $user->forceFill(['email_verified_at' => now()])->save();
        }

        return $user;
    }
}
