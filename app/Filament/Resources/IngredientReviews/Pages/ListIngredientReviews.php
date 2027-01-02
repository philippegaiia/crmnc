<?php

namespace App\Filament\Resources\IngredientReviews\Pages;

use App\Enums\IngredientReviewStatus;
use App\Filament\Resources\IngredientReviews\IngredientReviewResource;
use App\Models\IngredientReview;
use App\Services\FollowUpService;
use Filament\Resources\Pages\ListRecords;
use Filament\Schemas\Components\Tabs\Tab;
use Illuminate\Database\Eloquent\Builder;

class ListIngredientReviews extends ListRecords
{
    protected static string $resource = IngredientReviewResource::class;

    /**
     * @return array<string, Tab>
     */
    public function getTabs(): array
    {
        return [
            'submitted' => $this->statusTab('Soumises', IngredientReviewStatus::Submitted, latestOnly: true),
            'under_review' => $this->statusTab('En revue', IngredientReviewStatus::UnderReview, latestOnly: true),
            'information_requested' => $this->statusTab('Informations demandées', IngredientReviewStatus::InformationRequested, latestOnly: true),
            'decided' => $this->statusTab('Décidées', IngredientReviewStatus::Decided, latestOnly: false),
        ];
    }

    public function getDefaultActiveTab(): string|int|null
    {
        return 'submitted';
    }

    private function statusTab(string $label, IngredientReviewStatus $status, bool $latestOnly): Tab
    {
        $scope = function (Builder $query) use ($status, $latestOnly): Builder {
            $query->where('status', $status);

            return $latestOnly ? app(FollowUpService::class)->latestReviews($query) : $query;
        };

        return Tab::make($label)
            ->modifyQueryUsing($scope)
            ->badge(fn (): int => $scope(IngredientReview::query())->count())
            ->badgeColor($status->getColor());
    }
}
