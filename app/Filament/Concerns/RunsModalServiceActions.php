<?php

namespace App\Filament\Concerns;

use App\Models\User;
use Closure;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;

/**
 * Runs a modal form through a domain service; on a rejection, shows why and keeps the form open with what was typed.
 */
trait RunsModalServiceActions
{
    /**
     * @param  Closure(User): mixed  $callback
     */
    private function runModalServiceAction(Action $action, Closure $callback, string $successTitle): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        try {
            $callback($user);
        } catch (ValidationException $exception) {
            Notification::make()->title(Arr::flatten($exception->errors())[0] ?? 'Action impossible.')->danger()->send();
            $action->halt();
        }

        if (method_exists($this, 'refreshRecordDisplay')) {
            $this->refreshRecordDisplay();
        }

        Notification::make()->title($successTitle)->success()->send();
    }
}
