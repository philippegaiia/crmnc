<?php

namespace App\Filament\Resources\Memberships\RelationManagers;

use App\Enums\PaymentMethod;
use App\Enums\PaymentType;
use App\Filament\Concerns\RunsModalServiceActions;
use App\Filament\Resources\Memberships\Pages\ViewMembership;
use App\Filament\Resources\Memberships\Schemas\MembershipForm;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Services\ParisCalendar;
use App\Services\PaymentService;
use Filament\Actions\Action;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

class PaymentsRelationManager extends RelationManager
{
    use RunsModalServiceActions;

    protected static string $relationship = 'payments';

    protected static ?string $title = 'Paiements';

    public function isReadOnly(): bool
    {
        return false;
    }

    public function table(Table $table): Table
    {
        return $table
            ->modelLabel('paiement')
            ->pluralModelLabel('paiements')
            ->defaultSort('paid_on', 'desc')
            ->emptyStateHeading('Aucun paiement')
            ->columns([
                TextColumn::make('paid_on')->label('Date')->date('d/m/Y')->sortable(),
                TextColumn::make('type')->label('Type')->badge(),
                TextColumn::make('amount')->label('Montant')->money('EUR', locale: 'fr'),
                TextColumn::make('method')->label('Mode')->badge()->color('gray'),
                TextColumn::make('reference')->label('Référence')->placeholder('-'),
                TextColumn::make('cancelled_at')
                    ->label('Annulé le')
                    ->dateTime('d/m/Y H:i')
                    ->placeholder('-')
                    ->description(fn (Payment $record): ?string => $record->cancel_reason),
            ])
            ->headerActions([
                Action::make('recordPayment')
                    ->label('Enregistrer un paiement')
                    ->authorize('create', Payment::class)
                    ->modalSubmitActionLabel('Enregistrer')
                    ->schema([
                        DatePicker::make('paid_on')->label('Date')->default(fn (): string => ParisCalendar::today()->toDateString())->required(),
                        Select::make('type')->label('Type')->options(PaymentType::class)->default(PaymentType::Receipt->value)->selectablePlaceholder(false)->required(),
                        MembershipForm::amount('amount')->label('Montant'),
                        Select::make('method')->label('Mode')->options(PaymentMethod::class)->required(),
                        TextInput::make('reference')->label('Référence')->helperText("L'adhérent verra cette référence.")->maxLength(255),
                    ])
                    ->action(function (array $data, Action $action, PaymentService $payments): void {
                        $this->runModalServiceAction(
                            $action,
                            fn (User $user): Payment => $payments->record($this->membership(), $user, $data),
                            'Paiement enregistré',
                        );
                        $this->dispatch(ViewMembership::PAYMENTS_CHANGED);
                    }),
            ])
            ->recordActions([
                Action::make('cancelPayment')
                    ->label('Annuler')
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->visible(fn (Payment $record): bool => $record->cancelled_at === null)
                    ->authorize('cancel')
                    ->modalHeading('Annuler ce paiement')
                    ->modalDescription('Le paiement reste visible mais ne compte plus. Cette action est définitive.')
                    ->modalSubmitActionLabel('Annuler le paiement')
                    ->modalCancelActionLabel('Fermer')
                    ->schema([
                        Textarea::make('cancel_reason')->label('Motif')->helperText("L'adhérent verra ce motif.")->required()->maxLength(5000)->rows(3),
                    ])
                    ->action(function (array $data, Payment $record, Action $action, PaymentService $payments): void {
                        $this->runModalServiceAction(
                            $action,
                            fn (User $user): Payment => $payments->cancel($record, $user, (string) $data['cancel_reason']),
                            'Paiement annulé',
                        );
                        $this->dispatch(ViewMembership::PAYMENTS_CHANGED);
                    }),
            ]);
    }

    private function membership(): Membership
    {
        $record = $this->getOwnerRecord();

        if (! $record instanceof Membership) {
            abort(404);
        }

        return $record;
    }
}
