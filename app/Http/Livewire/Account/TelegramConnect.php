<?php

namespace App\Http\Livewire\Account;

use App\Domain\Telegram\TelegramLink;
use Livewire\Component;

/**
 * Profile block: link the account to the Telegram bot. The window shows a QR / link to the bot; there the client
 * presses START and sends the number. It matches the profile phone → linked, and the window says so.
 */
class TelegramConnect extends Component
{
    public bool $open = false;
    #[\Livewire\Attributes\Locked] public ?int $linkId = null;

    public function start(): void
    {
        $this->linkId = TelegramLink::openFor(auth()->user())->id;
        $this->open = true;
    }

    public function close(): void
    {
        $this->open = false;
    }

    public function disconnect(): void
    {
        auth()->user()->update(['telegram_chat_id' => null]);
        $this->dispatch('notify', type: 'success', message: __('telegram.disconnected'));
    }

    public function render()
    {
        return view('livewire.account.telegram-connect', [
            'link'    => $this->linkId ? TelegramLink::where('user_id', auth()->id())->find($this->linkId) : null,
            'bot'     => config('contact.telegram_bot'),
            'linked'  => filled(auth()->user()->fresh()->telegram_chat_id),
            'ready'   => TelegramLink::botReady(),
        ]);
    }
}
