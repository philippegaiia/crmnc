<?php

namespace App\Livewire;

use App\Enums\UserRole;
use App\Models\User;
use App\Services\PublicRegisterSearch;
use App\Services\PublicRegisterService;
use App\Services\SettingsService;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Facades\RateLimiter;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * The public page /registre. Public properties are sent to the browser, so the search text is the only one.
 */
class PublicRegister extends Component
{
    private const int MAX_QUERY_LENGTH = 100;

    private const int MAX_REQUESTS_PER_MINUTE = 120;

    #[Url(except: '')]
    public string $q = '';

    private bool $isOpen = false;

    /**
     * Runs for page loads and for every search, even several grouped in one request. So the limit cannot be avoided,
     * and a page left open stops answering once the register is closed.
     */
    public function boot(SettingsService $settings): void
    {
        abort_unless(RateLimiter::attempt('public-register:'.request()->ip(), self::MAX_REQUESTS_PER_MINUTE, fn (): bool => true), 429);

        $this->isOpen = $settings->isPublicRegisterOpen();

        abort_unless($this->isOpen || $this->isStaff(), 404);
    }

    public function render(SettingsService $settings, PublicRegisterService $register, PublicRegisterSearch $search): View
    {
        $this->q = mb_substr(mb_scrub($this->q), 0, self::MAX_QUERY_LENGTH);

        return view('livewire.public-register', [
            'result' => $search->search($register->entries(), $this->q),
            'explanation' => $settings->publicRegisterText(),
            'isOpen' => $this->isOpen,
        ])->layout('layouts.public', ['isIndexed' => $this->isOpen]);
    }

    private function isStaff(): bool
    {
        $user = auth()->user();

        return $user instanceof User && $user->is_active && $user->role !== UserRole::Adherent;
    }
}
