<div class="bg-white border border-stone-200 rounded-xl p-5 flex items-center justify-between gap-4 flex-wrap" x-data="{ howto: false }">
    <div class="flex items-center gap-3">
        <span class="flex items-center justify-center w-10 h-10 rounded-xl bg-sky-100 text-sky-700">@svg('heroicon-o-paper-airplane', 'w-5 h-5')</span>
        <div>
            <p class="font-medium">{{ __('telegram.title') }}</p>
            <p class="text-xs text-stone-500">{{ $linked ? __('telegram.linked_hint') : __('telegram.hint') }}</p>
            @unless($linked)
                <button type="button" x-on:click="howto = !howto" class="text-xs text-sky-700 hover:underline mt-0.5" :aria-expanded="howto">{{ __('telegram.howto') }}</button>
            @endunless
        </div>
    </div>
    @if($linked)
        <span class="flex items-center gap-3">
            <span class="inline-flex items-center gap-1 px-2 py-0.5 rounded-full text-xs bg-emerald-100 text-emerald-700">@svg('heroicon-o-check', 'w-3 h-3') {{ __('telegram.connected') }}</span>
            <button wire:click="disconnect" wire:confirm="{{ __('telegram.confirm_disconnect') }}" class="text-xs text-stone-500 hover:text-rose-600">{{ __('telegram.disconnect') }}</button>
        </span>
    @elseif($ready)
        <button wire:click="start" class="px-4 py-2 bg-sky-600 text-white rounded-lg text-sm font-medium hover:bg-sky-700">{{ __('telegram.connect') }}</button>
    @else
        <span class="text-xs text-stone-400">{{ __('telegram.not_configured') }}</span>
    @endif

    @unless($linked)
        <div x-show="howto" x-cloak x-collapse class="basis-full">
            <ol class="text-xs text-stone-600 list-decimal pl-5 space-y-1 bg-stone-50 border border-stone-200 rounded-lg px-3 py-2">
                <li>{{ __('telegram.step_open', ['bot' => '@' . $bot]) }}</li>
                <li>{{ __('telegram.step_phone') }}</li>
            </ol>
        </div>
    @endunless

    @if($open && $link)
        <div class="fixed inset-0 bg-black/40 z-40 flex items-center justify-center px-4" @unless($link->isLinked()) wire:poll.3s @endunless>
            <div class="bg-white rounded-xl shadow-xl w-full max-w-xl max-h-[95vh] overflow-y-auto p-6">
                @include('partials.modal-promo')
                <h2 class="text-lg font-semibold mb-4">{{ __('telegram.title') }}</h2>
                @include('partials.telegram-link')
                <div class="flex justify-end mt-5">
                    <button wire:click="close" class="px-4 py-2 text-sm text-stone-600 hover:text-stone-800">{{ $link->isLinked() ? 'OK' : __('common.cancel') }}</button>
                </div>
            </div>
        </div>
    @endif
</div>
