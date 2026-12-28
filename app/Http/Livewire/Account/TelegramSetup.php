<?php

namespace App\Http\Livewire\Account;

use App\Domain\Telegram\TelegramLink;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Component;

/** Last step of the registration: what the Telegram bot does and its QR / link. The client may skip it. */
#[Layout('layouts.app')]
class TelegramSetup extends Component
{
    #[Locked] public ?int $linkId = null;

    public function mount(): void
    {
        $user = auth()->user();
        if (!TelegramLink::botReady() || filled($user->telegram_chat_id)) {
            $this->redirectRoute('import-batches.index');
            return;
        }
        $this->linkId = TelegramLink::openFor($user)->id;
    }

    public function render()
    {
        return view('livewire.account.telegram-setup', [
            'link' => $this->linkId ? TelegramLink::where('user_id', auth()->id())->find($this->linkId) : null,
        ]);
    }
}
