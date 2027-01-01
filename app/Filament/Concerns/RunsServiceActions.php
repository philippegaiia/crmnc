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
 * Runs a page action through a domain service and shows its rejection as a notification.
 */
trait RunsServiceActions
{
    /**
     * @param  Closure(User): mixed  $callback
     */
    private function runServiceAction(Action $action, Closure $callback, string $successTitle, ?string $failureTitle = null): void
    {
        $user = Filament::auth()->user();

        if (! $user instanceof User) {
            abort(403);
        }

        try {
            $callback($user);
        } catch (ValidationException $exception) {
            $messages = Arr::flatten($exception->errors());
            $notification = Notification::make()->danger();

            $failureTitle === null
                ? $notification->title($messages[0] ?? 'Action impossible.')
                : $notification->title($failureTitle)->body(e(implode(' ', array_map(fn (string $message): string => rtrim($message, '.').'.', $messages))))->persistent();

            $notification->send();
            $this->refreshRecordDisplay();
            $action->cancel();
        }

        $this->refreshRecordDisplay();
        Notification::make()->title($successTitle)->success()->send();
    }

    /**
     * Filament may have built the page details before the action ran; without this they would show the old values.
     */
    private function refreshRecordDisplay(): void
    {
        $this->getRecord()->refresh();
        $this->cacheSchema('infolist', null);
    }

    private function userCan(string $ability, mixed $subject): bool
    {
        $user = Filament::auth()->user();

        return $user instanceof User && $user->can($ability, $subject);
    }
}
