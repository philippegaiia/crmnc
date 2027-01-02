<?php

namespace App\Notifications;

use App\Models\User;
use App\Services\SettingsService;
use Filament\Actions\Action;
use Filament\Notifications\Notification as BellNotification;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A short message in the bell, and the same one by email when emails are switched on.
 */
class FollowUpNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly string $title,
        public readonly string $body,
        public readonly string $url,
    ) {}

    /**
     * @return list<string>
     */
    public function via(): array
    {
        return config('features.emails') ? ['database', 'mail'] : ['database'];
    }

    /**
     * The bell is written at once, so that it works without a queue worker.
     *
     * @return array<string, string>
     */
    public function viaConnections(): array
    {
        return ['database' => 'sync'];
    }

    /**
     * @return array<string, mixed>
     */
    public function toDatabase(): array
    {
        return BellNotification::make()
            ->title($this->title)
            ->body(htmlspecialchars($this->body, ENT_NOQUOTES))
            ->actions([
                Action::make('open')->label('Ouvrir')->url($this->url)->markAsRead(),
            ])
            ->getDatabaseMessage();
    }

    public function toMail(User $notifiable): MailMessage
    {
        return (new MailMessage)
            ->subject($this->title)
            ->greeting("Bonjour {$notifiable->name},")
            ->line($this->body)
            ->action('Ouvrir', $this->url)
            ->salutation('Cordialement, '.app(SettingsService::class)->association()['name']);
    }
}
