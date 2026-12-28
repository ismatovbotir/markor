<?php

namespace App\Domain\Telegram;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class TelegramLink extends Model
{
    protected $fillable = ['user_id', 'token', 'chat_id', 'tg_username', 'tg_name', 'shared_phone', 'code', 'attempts', 'status', 'expires_at'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime'];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    /** Minutes a cabinet QR / link works; opening the cabinet page again extends it. */
    public const TTL_MINUTES = 60;
    /** An attempt the client can still finish (after a mismatch: correct the phone and send the number again). */
    public const OPEN = ['pending', 'started', 'phone_mismatch'];

    /** The user's open attempt, or a new one: the QR stays the same while the page is reloaded. */
    public static function openFor(User $user): self
    {
        $link = static::open()->where('user_id', $user->id)->latest('id')->first()
            ?? new static(['user_id' => $user->id, 'token' => Str::random(32), 'status' => 'pending']);
        $link->fill(['expires_at' => now()->addMinutes(self::TTL_MINUTES)])->save();

        return $link;
    }

    /** The open attempt behind a /start token. */
    public static function findByToken(string $token): ?self
    {
        return static::open()->where('token', $token)->first();
    }

    /** The open attempt this chat started from a cabinet QR / link. */
    public static function openForChat(string $chatId): ?self
    {
        return static::open()->where('chat_id', $chatId)->latest('updated_at')->first();
    }

    public function scopeOpen($query)
    {
        return $query->with('user')->whereIn('status', self::OPEN)->where('expires_at', '>', now())
            ->whereHas('user', fn ($q) => $q->where('is_active', true)->where('role', '!=', 'admin'));
    }

    /** Address of the bot that opens it for this attempt; null while the bot is not set up. */
    public function url(): ?string
    {
        return self::botReady() ? 'https://t.me/' . config('contact.telegram_bot') . '?start=' . $this->token : null;
    }

    public static function botReady(): bool
    {
        return filled(config('contact.telegram_bot')) && filled(config('telegram.token'));
    }

    public function isLinked(): bool
    {
        return in_array($this->status, ['linked', 'admin_linked'], true);
    }

    /** Phones are compared by their last 9 digits (Uzbek numbers with or without +998). */
    public static function samePhone(?string $a, ?string $b): bool
    {
        $a = substr(preg_replace('/\D/', '', (string) $a), -9);
        $b = substr(preg_replace('/\D/', '', (string) $b), -9);

        return strlen($a) === 9 && $a === $b;
    }
}
