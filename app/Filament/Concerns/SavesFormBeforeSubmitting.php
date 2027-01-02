<?php

namespace App\Filament\Concerns;

use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Illuminate\Validation\ValidationException;

/**
 * Saves an edit form before its record is submitted, so that what the user sees is what gets submitted.
 */
trait SavesFormBeforeSubmitting
{
    /**
     * Without this, field errors would stay hidden behind the open confirmation dialog.
     */
    private function saveFormOrCancel(Action $action): void
    {
        try {
            $this->save(shouldRedirect: false, shouldSendSavedNotification: false);
        } catch (ValidationException $exception) {
            $this->setErrorBag($exception->validator->errors());

            Notification::make()->title('Corrigez les champs signalés avant de soumettre.')->danger()->send();

            $action->cancel();
        }
    }
}
