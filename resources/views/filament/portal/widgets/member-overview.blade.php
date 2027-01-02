@php
    use App\Enums\MembershipStatus;
    use App\Filament\Resources\Products\ProductResource;
@endphp

<x-filament-widgets::widget>
    <style>
        .member-home { display: grid; gap: 1.5rem; }
        .member-home p, .member-home ul { margin: 0; }
        .member-home__facts { display: flex; flex-wrap: wrap; gap: 1rem 3rem; }
        .member-home__label, .member-home__empty { color: rgb(107 114 128); font-size: .875rem; }
        .dark .member-home__label, .dark .member-home__empty { color: rgb(156 163 175); }
        .member-home__value { display: flex; flex-wrap: wrap; align-items: center; gap: .25rem 1rem; font-weight: 600; }
        .member-home__list { list-style: none; padding: 0; }
        .member-home__item { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: .25rem 1rem; padding: .75rem 0; border-top: 1px solid rgb(229 231 235); }
        .dark .member-home__item { border-color: rgb(255 255 255 / .1); }
        .member-home__item:first-child { border-top: 0; padding-top: 0; }
        .member-home__item:last-child { padding-bottom: 0; }
    </style>

    <div class="member-home">
        <x-filament::section heading="Mon adhésion">
            <div class="member-home__facts">
                <div>
                    <p class="member-home__label">Adhésion</p>
                    <p class="member-home__value">
                        @if ($membership === null)
                            Aucune adhésion enregistrée
                        @else
                            {{ match ($membership->currentStatus()) {
                                MembershipStatus::Active => "Active jusqu'au ".$membership->ends_on->format('d/m/Y'),
                                MembershipStatus::Upcoming => 'Commence le '.$membership->starts_on->format('d/m/Y'),
                                MembershipStatus::Pending => "En attente d'activation",
                                MembershipStatus::Terminated => 'Résiliée le '.$membership->terminated_on?->format('d/m/Y'),
                                MembershipStatus::Expired => 'Terminée depuis le '.$membership->ends_on->format('d/m/Y'),
                            } }}
                        @endif
                    </p>
                </div>
                <div>
                    <p class="member-home__label">Attestation</p>
                    <p class="member-home__value">
                        @if ($attestation === null)
                            Aucune attestation en cours
                        @else
                            {{ $attestation->number }}
                            <x-filament::link :href="route('attestations.download', $attestation)">Télécharger</x-filament::link>
                        @endif
                    </p>
                </div>
            </div>
        </x-filament::section>

        <x-filament::section heading="À faire">
            @if ($todo === [])
                <p class="member-home__empty">Rien à faire pour le moment.</p>
            @else
                <ul class="member-home__list">
                    @foreach ($todo as $item)
                        <li class="member-home__item" wire:key="todo-{{ $loop->index }}">
                            <x-filament::link :href="$item['url']">{{ $item['label'] }}</x-filament::link>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>

        <x-filament::section heading="Mes produits">
            @if ($products === [])
                <p class="member-home__empty">
                    Aucun produit pour le moment.
                    <x-filament::link :href="ProductResource::getUrl('index', panel: 'portal')">Ajouter un produit</x-filament::link>
                </p>
            @else
                <ul class="member-home__list">
                    @foreach ($products as $product)
                        <li class="member-home__item" wire:key="product-{{ $loop->index }}">
                            <x-filament::link :href="$product['url']" color="gray">{{ $product['name'] }}</x-filament::link>
                            <x-filament::badge :color="$product['color']">{{ $product['status'] }}</x-filament::badge>
                        </li>
                    @endforeach
                </ul>
            @endif
        </x-filament::section>
    </div>
</x-filament-widgets::widget>
