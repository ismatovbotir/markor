{{-- One Marketplace item card. Needs $item (Offer), $category, $catTel; optional $search (lower-case text: shown only while it matches the search box). --}}
<article class="bg-white border border-stone-200 rounded-xl p-3 flex flex-col" @if($search ?? null) x-show="match(@js($search))" @endif>
    @php $itemUrl = \App\Http\Controllers\Guest\HomeController::localizedUrl('marketplace.item', app()->getLocale(), ['offer' => $item->slug]); @endphp
    <a href="{{ $itemUrl }}" class="block group">
        @if($item->image_url)
            <img src="{{ $item->image_url }}" alt="{{ $item->title }}" loading="lazy" class="h-28 w-full object-contain rounded-lg bg-white">
        @else
            <div class="h-28 rounded-lg bg-amber-50 text-amber-700 flex items-center justify-center">@svg($item->icon ?: $category->icon ?: 'heroicon-o-cube', 'w-9 h-9')</div>
        @endif
        <h4 class="font-semibold text-sm text-stone-900 mt-3 leading-snug group-hover:text-amber-700">{{ $item->title }}</h4>
    </a>
    <p class="text-xs text-stone-600 mt-1 leading-relaxed flex-1">{{ $item->description }}</p>
    @if($faq = $item->localizedFaq())
        <details class="mt-2 text-xs group">
            <summary class="cursor-pointer text-amber-700 hover:text-amber-900 list-none flex items-center gap-1">@svg('heroicon-o-question-mark-circle', 'w-3.5 h-3.5') {{ __('ai.faq_public', ['n' => count($faq)]) }}</summary>
            <dl class="mt-2 space-y-2">
                @foreach($faq as $f)
                    <div><dt class="font-medium text-stone-800">{{ $f['q'] }}</dt><dd class="text-stone-600 mt-0.5">{{ $f['a'] }}</dd></div>
                @endforeach
            </dl>
        </details>
    @endif
    <div class="flex items-center justify-end gap-2 mt-3">
        @if($item->action === 'call' && $catTel)
            <a href="{{ $catTel }}" class="text-xs font-semibold text-amber-700 hover:text-amber-900">{{ __('offers.action.call') }}</a>
        @else
            <button type="button" x-on:click="$dispatch('order-item', { offer: {{ $item->id }}, title: @js($item->title) })" class="text-xs font-semibold text-amber-700 hover:text-amber-900">{{ __('offers.action.order') }} →</button>
        @endif
    </div>
</article>
