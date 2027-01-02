@php
    use App\Services\PublicRegisterSearch;

    $frenchDate = fn (Carbon\CarbonImmutable $date): string => PublicRegisterSearch::date($date);
@endphp

<div>
    @unless ($isOpen)
        <p class="bg-ochre px-5 py-3 text-center text-white">
            <strong class="font-semibold">Non publié.</strong> Seul le personnel de l’association voit cette page. Elle s’ouvre dans Paramètres.
        </p>
    @endunless

    <header class="mx-auto flex max-w-[1120px] items-start gap-x-8 gap-y-4 px-5 py-6 md:items-center md:px-8">
        <a href="{{ config('public_register.association_url') }}" class="shrink-0 rounded-full focus-ring">
            <x-association-seal class="size-16 md:size-21" />
        </a>
        <nav aria-label="Site de l’association" class="flex flex-wrap gap-x-5 gap-y-0.5 md:ml-auto md:gap-x-7">
            <a href="{{ route('public-register') }}" aria-current="page" class="border-b-2 border-sage py-1.5 focus-ring">Nos adhérents</a>
            @foreach (config('public_register.links') as $label => $url)
                <a href="{{ $url }}" class="border-b-2 border-transparent py-1.5 hover:border-forest focus-ring">{{ $label }}</a>
            @endforeach
        </nav>
    </header>

    <main>
        <h1 class="sr-only">Registre des adhérents et des produits</h1>

        <form action="{{ route('public-register') }}" role="search" wire:submit="$refresh" data-register-search class="bg-mist">
            <div class="mx-auto max-w-[1120px] px-5 py-10 md:px-8 md:py-18">
                <label for="q" class="mb-2.5 block text-[19px]">Ce produit est-il enregistré&nbsp;?</label>
                <input
                    id="q"
                    name="q"
                    type="search"
                    value="{{ $q }}"
                    wire:model.live.debounce.300ms="q"
                    maxlength="100"
                    placeholder="Marque, produit ou ville"
                    autocomplete="off"
                    autocapitalize="none"
                    spellcheck="false"
                    enterkeyhint="search"
                    class="w-full appearance-none rounded-none border-b-3 border-forest bg-transparent pt-1 pb-3 font-serif text-[clamp(2rem,5.6vw,4.25rem)]/[1.15] tracking-[-0.02em] placeholder:text-[#5f7165] focus:border-ink focus:shadow-[0_3px_0_var(--color-ink)] focus:outline-hidden [&::-webkit-search-cancel-button]:hidden"
                >
                <p aria-live="polite" class="mt-7 min-h-[2.8em] max-w-[33em] font-serif text-[clamp(1.3rem,2.5vw,1.8rem)]/[1.38] text-pretty wrap-anywhere">{{ $result->answer }}</p>
            </div>
        </form>

        <div class="mx-auto max-w-[1120px] divide-y divide-[#d5ddd2] px-5 md:px-8">
            @foreach ($result->entries as $entry)
                <article wire:key="entry-{{ $loop->index }}" class="grid gap-x-16 gap-y-4 py-8 md:grid-cols-[minmax(0,5fr)_minmax(0,7fr)] md:py-11">
                    <div class="wrap-anywhere">
                        <h2 class="mb-2 font-serif text-[1.7rem]/[1.15] font-medium tracking-[-0.01em] md:text-[1.9rem]/[1.15]">{{ $entry->name }}</h2>
                        @if ($entry->isMember)
                            <p>{{ $entry->place() }}</p>
                        @else
                            <p>Fabriqué par un adhérent de l’association</p>
                        @endif
                        @if ($entry->website !== null)
                            <a href="{{ $entry->website }}" rel="noopener nofollow" class="mt-2.5 inline-block font-medium text-forest underline decoration-1 underline-offset-3 focus-ring">{{ $entry->websiteLabel() }}</a>
                        @endif
                        @if ($entry->attestedUntil !== null)
                            <p class="mt-2.5 text-[15px] text-muted">Attestation valable jusqu’au {{ $frenchDate($entry->attestedUntil) }}</p>
                        @endif
                    </div>

                    @if ($entry->products === [])
                        <p class="text-muted">Aucun produit enregistré pour le moment</p>
                    @else
                        <ul>
                            @foreach ($entry->products as $product)
                                <li wire:key="product-{{ $loop->parent->index }}-{{ $loop->index }}" class="flex flex-col justify-between gap-x-6 py-2 text-lg md:flex-row">
                                    <div class="min-w-0 wrap-anywhere">
                                        @if ($result->matches($product))
                                            <mark class="-mx-0.75 bg-[#dbe5cf] px-0.75 text-inherit">{{ $product->name }}</mark>
                                        @else
                                            {{ $product->name }}
                                        @endif
                                        @if (PublicRegisterSearch::plain($product->brand) !== PublicRegisterSearch::plain($entry->name))
                                            <span class="block text-[15px] text-muted">Marque {{ $product->brand }}</span>
                                        @endif
                                    </div>
                                    @if ($product->hasDerogation)
                                        <span class="shrink-0 pt-0.5 text-[15px] text-ochre md:text-right">{{ $product->derogationUntil === null ? 'Dérogation permanente' : 'Dérogation jusqu’au '.$frenchDate($product->derogationUntil) }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </article>
            @endforeach
        </div>
    </main>

    <footer class="mt-8 bg-mist py-9 text-base">
        <div class="mx-auto max-w-[1120px] px-5 md:px-8">
            <p class="max-w-[68ch] whitespace-pre-line">{{ $explanation }}</p>
        </div>
    </footer>
</div>
