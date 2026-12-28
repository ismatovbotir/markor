<div class="w-full" @if($link && !$link->isLinked()) wire:poll.3s @endif>
    <p class="text-xs font-semibold uppercase tracking-wide text-amber-700">{{ __('telegram.setup_step') }}</p>
    <h1 class="text-xl font-semibold mt-1">{{ __('telegram.setup_title') }}</h1>
    <p class="text-sm text-stone-500 mt-1 mb-6">{{ __('telegram.setup_hint') }}</p>

    <div class="bg-white border border-stone-200 rounded-xl p-5 max-w-2xl">
        <ul class="text-sm text-stone-700 space-y-2 mb-6 pb-5 border-b border-stone-100">
            @foreach(['csv' => 'heroicon-o-arrow-up-tray', 'status' => 'heroicon-o-bell', 'pdf' => 'heroicon-o-document-text'] as $key => $icon)
                <li class="flex items-start gap-2">@svg($icon, 'w-5 h-5 shrink-0 text-sky-700') {{ __('telegram.can_' . $key) }}</li>
            @endforeach
        </ul>

        @if($link)
            @include('partials.telegram-link')
        @endif

        <div class="flex justify-end mt-6">
            @if($link?->isLinked())
                <a href="{{ route('import-batches.index') }}" class="px-5 py-2 bg-amber-700 text-white rounded-lg text-sm font-medium hover:bg-amber-800">{{ __('telegram.start_work') }}</a>
            @else
                <a href="{{ route('import-batches.index') }}" class="px-4 py-2 text-sm text-stone-600 hover:text-stone-900">{{ __('telegram.skip') }} →</a>
            @endif
        </div>
    </div>
</div>
