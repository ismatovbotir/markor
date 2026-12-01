{{-- "Biz taklif qilamiz" catalogue. Needs $catalog (OfferCategory::catalog()); optional $templatePreviews [template_id => html].
     $full = false (home, studio, cabinet): each category shows SHOWN_ITEMS cards and an "All (N)" link to /marketplace.
       The page is cached as HTML, so the random pick happens in the browser: the server renders the first cards by
       sort_order (search engines, no-JS), the category's whole pool goes along as JSON (ready card HTML), offerShuffle swaps in a random set.
     $full = true (/marketplace): every item, category chips with counts and a search box. --}}
@php
    $full ??= false;
    $catPhone = config('contact.phone');
    $catTel = $catPhone ? 'tel:' . preg_replace('/[^\d+]/', '', $catPhone) : null;
    $shown = \App\Domain\Offers\Models\OfferCategory::SHOWN_ITEMS;
    $labelTemplates = $catalog->contains(fn ($c) => $c->isTemplates())
        ? \App\Domain\Printing\Models\LabelTemplate::orderByDesc('is_default')->orderBy('name')->limit($shown)->get() : collect();
    $templatePreviews ??= [];
    $marketUrl = \App\Http\Controllers\Guest\HomeController::localizedUrl('marketplace', app()->getLocale());
    $searchText = fn ($o) => mb_strtolower($o->title . ' ' . $o->description);
    $visible = $catalog->filter(fn ($c) => ($c->isTemplates() ? $labelTemplates->isNotEmpty() : $c->offers->isNotEmpty()) || $c->market_url);
@endphp
<div class="space-y-10" @if($full) x-data="{ q: '', match(t) { const q = this.q.trim().toLowerCase(); return !q || t.includes(q) } }" @else x-data @endif>
    @if($full)
        {{-- category chips + search: stays under the site header while scrolling --}}
        <div class="sticky top-16 z-20 -mx-4 px-4 py-3 bg-stone-50/95 backdrop-blur border-b border-stone-200 flex flex-wrap items-center gap-2">
            @foreach($visible as $category)
                <a href="#cat-{{ $category->slug }}" x-show="!q" class="inline-flex items-center gap-1.5 px-3 py-1.5 rounded-full border border-stone-200 bg-white text-sm text-stone-700 hover:border-amber-400 hover:text-amber-800">
                    {{ $category->name }} <span class="text-xs text-stone-500 tabular-nums">{{ $category->isTemplates() ? $labelTemplates->count() : $category->offers->count() }}</span>
                </a>
            @endforeach
            <label class="relative ml-auto w-full sm:w-64">
                <span class="sr-only">{{ __('offers.search') }}</span>
                @svg('heroicon-o-magnifying-glass', 'w-4 h-4 text-stone-400 absolute left-3 top-1/2 -translate-y-1/2')
                <input type="search" x-model="q" placeholder="{{ __('offers.search') }}" class="w-full pl-9 pr-3 py-2 rounded-lg border border-stone-200 bg-white text-sm focus:outline-none focus:ring-2 focus:ring-amber-400">
            </label>
        </div>
        @php $allTexts = $catalog->flatMap(fn ($c) => $c->isTemplates() ? [] : $c->offers)->map($searchText)->values(); @endphp
        <p x-show="q && !@js($allTexts).some(t => match(t))" x-cloak class="text-sm text-stone-600">{{ __('offers.nothing_found') }}</p>
    @endif

    @foreach($visible as $category)
        @php
            $all = $category->isTemplates() ? $labelTemplates : $category->offers;
            $items = $full ? $all : $all->take($shown);
            $shuffle = !$full && !$category->isTemplates() && $all->count() > $shown;
            $texts = $category->isTemplates() ? collect() : $all->map($searchText)->values();
        @endphp
        <section id="cat-{{ $category->slug }}" class="scroll-mt-36"
                 @if($full) x-show="@js($category->isTemplates()) ? !q : @js($texts).some(t => match(t))" @endif>
            <div class="flex items-end justify-between gap-4 flex-wrap mb-4">
                <div class="flex items-center gap-3">
                    <span class="flex items-center justify-center w-10 h-10 rounded-xl bg-amber-100 text-amber-800 shrink-0">@svg($category->icon ?: 'heroicon-o-cube', 'w-5 h-5')</span>
                    <div>
                        <h3 class="font-semibold text-stone-900">{{ $category->name }}</h3>
                        @if($category->description)<p class="text-sm text-stone-500">{{ $category->description }}</p>@endif
                    </div>
                </div>
                @if(!$full && $all->count() > $shown)
                    <a href="{{ $marketUrl }}#cat-{{ $category->slug }}" class="text-sm font-semibold text-amber-700 hover:text-amber-900">{{ __('offers.all_items', ['count' => $all->count()]) }} →</a>
                @endif
            </div>
            @php
                // rows of 4 (2 on tablets): a short row is completed by a "request" card so every section ends at the same edge
                $count = $items->count() + ($category->market_url ? 1 : 0);
                $lgSpan = (4 - $count % 4) % 4;
                $smSpan = $count % 2;
            @endphp
            <div class="grid sm:grid-cols-2 lg:grid-cols-4 gap-4">
                <div class="contents" @if($shuffle) x-data="offerShuffle({{ $shown }})" @endif>
                    @if($shuffle)
                        @php $pool = $all->map(fn ($o) => view('partials.offer-card', ['item' => $o, 'category' => $category, 'catTel' => $catTel])->render())->values(); @endphp
                        <script type="application/json" x-ref="pool">{!! json_encode($pool, JSON_HEX_TAG | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) !!}</script>
                    @endif
                    @foreach($items as $item)
                        @if($category->isTemplates())
                            <article class="bg-white border border-stone-200 rounded-xl p-3 flex flex-col">
                                <img src="{{ route('label-image', ['w' => $item->width_mm, 'h' => $item->height_mm]) }}" alt="{{ $item->width_mm }}×{{ $item->height_mm }} mm" loading="lazy" class="h-28 w-full object-contain rounded-lg">
                                <p class="font-semibold text-sm text-stone-900 mt-3">{{ $item->width_mm }}×{{ $item->height_mm }} mm</p>
                                <p class="text-xs text-stone-500 flex-1">{{ __('offers.label_card_text') }}</p>
                                <button type="button" x-on:click="$dispatch('order-item', { template: {{ $item->id }}, title: @js($item->width_mm . '×' . $item->height_mm . ' mm — ' . __('offers.labels_title')) })"
                                        class="mt-3 text-xs font-semibold text-amber-700 hover:text-amber-900 text-left">{{ __('offers.action.order') }} →</button>
                            </article>
                        @else
                            @include('partials.offer-card', ['item' => $item, 'search' => $full ? $searchText($item) : null])
                        @endif
                    @endforeach
                </div>
                @if($lgSpan || $smSpan)
                    <div @if($full) x-show="!q" @endif @class([
                        'hidden sm:flex border-2 border-dashed border-stone-300 rounded-xl p-5 flex-col items-center justify-center text-center gap-2',
                        'sm:col-span-1' => $smSpan, 'sm:col-span-2' => !$smSpan,
                        'lg:flex' => $lgSpan, 'lg:hidden' => !$lgSpan,
                        'lg:col-span-1' => $lgSpan === 1, 'lg:col-span-2' => $lgSpan === 2, 'lg:col-span-3' => $lgSpan === 3,
                    ])>
                        @svg('heroicon-o-chat-bubble-left-ellipsis', 'w-6 h-6 text-amber-700')
                        <p class="font-semibold text-sm text-stone-900">{{ __('offers.filler_title') }}</p>
                        <p class="text-xs text-stone-500 max-w-xs">{{ __('offers.filler_text') }}</p>
                        <div class="flex flex-wrap items-center justify-center gap-3 mt-1">
                            <button type="button" x-on:click="$dispatch('order-item', { category: {{ $category->id }}, title: @js($category->name) })" class="text-xs font-semibold text-amber-700 hover:text-amber-900">{{ __('offers.filler_button') }} →</button>
                            @if($catTel)<a href="{{ $catTel }}" class="text-xs text-stone-600 hover:text-amber-700">{{ __('offers.action.call') }}</a>@endif
                        </div>
                    </div>
                @endif
                @if($category->market_url)
                    <a href="{{ $category->market_url }}" target="_blank" rel="noopener"
                       class="border-2 border-dashed border-amber-300 rounded-xl p-3 flex flex-col items-center justify-center text-center text-amber-800 hover:bg-amber-50 transition min-h-40">
                        @svg('heroicon-o-arrow-top-right-on-square', 'w-6 h-6')
                        <span class="font-semibold text-sm mt-2">{{ __('offers.more_items') }}</span>
                        <span class="text-xs text-stone-500 mt-1">{{ parse_url($category->market_url, PHP_URL_HOST) }}</span>
                    </a>
                @endif
            </div>
        </section>
    @endforeach
</div>
@include('partials.order-modal')
