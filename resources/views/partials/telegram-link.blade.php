{{-- QR and link of the Telegram bot for one link attempt ($link), with the steps. Used on the last registration
     step and in the profile window; the parent refreshes it (wire:poll) until the bot has linked the account. --}}
@php
    $bot = config('contact.telegram_bot');
    $url = $link->url();
    $qr = $url ? 'data:image/png;base64,' . base64_encode(app(\App\Domain\Studio\BarcodeImage::class)->png('qr', $url, 6)) : null;
@endphp
@if($link->isLinked())
    <p class="text-emerald-700 flex items-center justify-center gap-2 font-medium" role="status">@svg('heroicon-o-check-circle', 'w-6 h-6') {{ __('telegram.success') }}</p>
    <p class="text-sm text-stone-600 mt-2 text-center">{{ __('telegram.success_hint') }}</p>
@elseif($url)
    <div class="flex flex-col sm:flex-row items-center gap-6">
        <div class="shrink-0 text-center">
            <img src="{{ $qr }}" alt="{{ __('telegram.qr_alt', ['bot' => '@' . $bot]) }}" width="192" height="192" class="w-48 h-48 p-3 bg-white border border-stone-200 rounded-xl" style="image-rendering: pixelated">
            <p class="text-xs text-stone-500 mt-2">{{ __('telegram.qr_hint') }}</p>
        </div>
        <div class="flex-1 min-w-0 text-left">
            <ol class="text-sm text-stone-600 space-y-1.5 list-decimal pl-5">
                <li>{{ __('telegram.step_open', ['bot' => '@' . $bot]) }}</li>
                <li>{{ __('telegram.step_phone') }}</li>
            </ol>
            <p class="text-sm text-stone-600 mt-3">{{ __('telegram.your_phone') }}: <span class="font-medium text-stone-900 whitespace-nowrap">{{ auth()->user()->phone ?: '—' }}</span>
                <a href="{{ route('profile') }}" class="text-amber-700 hover:underline ml-1">{{ __('telegram.change_phone') }}</a></p>
            @if($link->status === 'phone_mismatch')
                <p class="text-sm text-rose-600 mt-2" role="alert">{{ __('telegram.mismatch', ['phone' => $link->shared_phone]) }}</p>
            @endif
            <a href="{{ $url }}" target="_blank" rel="noopener" class="inline-flex items-center gap-2 mt-4 px-4 py-2 bg-sky-600 text-white rounded-lg text-sm font-medium hover:bg-sky-700">@svg('heroicon-o-paper-airplane', 'w-4 h-4') {{ __('telegram.open_bot', ['bot' => '@' . $bot]) }}</a>
        </div>
    </div>
@endif
