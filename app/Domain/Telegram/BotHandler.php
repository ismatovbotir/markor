<?php

namespace App\Domain\Telegram;

use App\Domain\Marking\Models\ImportBatch;
use App\Domain\Marking\Services\ImportBatchService;
use App\Domain\Printing\Models\LabelTemplate;
use App\Jobs\SendBatchPdfToTelegram;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Handles one Telegram update.
 *   linking         → the cabinet shows a QR / link with a one-time token → /start <token> → the bot asks for the
 *                     phone (button) → it matches the phone of that account → linked. No codes to type.
 *                     Without a token (the bot found by name) the number must belong to exactly one active account.
 *                     No match → the client corrects the phone in the profile and sends the number again;
 *                     attempts with a token are kept for the super admin (Admin → Telegram → unmatched).
 *   linked users    → send a CSV (queued like a web upload), /status, PDF buttons, /help.
 * Messages use the language set in the client's cabinet.
 */
class BotHandler
{
    /** Language of a chat not linked yet: the Telegram app language when it is one of ours. */
    private ?string $guestLocale = null;

    public function __construct(private TelegramApi $api, private ImportBatchService $batches) {}

    public function handle(array $update): void
    {
        if (isset($update['callback_query'])) {
            $this->callback($update['callback_query']);
            return;
        }

        $message = $update['message'] ?? null;
        if (!$message || ($message['chat']['type'] ?? '') !== 'private') {
            return;
        }

        $chatId = (string) $message['chat']['id'];
        $text = trim($message['text'] ?? '');
        $lang = substr((string) ($message['from']['language_code'] ?? ''), 0, 2);
        $this->guestLocale = in_array($lang, ['uz', 'ru', 'zh'], true) ? $lang : null;
        $user = User::where('telegram_chat_id', $chatId)->where('is_active', true)->first();

        if (preg_match('/^\/start\s+([A-Za-z0-9]{32})$/', $text, $m) && ($link = TelegramLink::findByToken($m[1])) && $link->user_id !== $user?->id) {
            $this->started($chatId, $link, $message['from'] ?? []);
            return;
        }
        if (isset($message['contact'])) {
            $link = TelegramLink::openForChat($chatId);
            if ($link || !$user) {
                $this->contact($chatId, $message, $link);
                return;
            }
        }
        if (!$user) {
            $this->askPhone($chatId);
            return;
        }

        if (isset($message['document'])) {
            $this->document($chatId, $message['document'], $user);
        } elseif ($text === '/status') {
            $this->status($chatId, $user);
        } else {
            $this->say($chatId, $user, 'bot.instructions', ['name' => e($user->name)]);
        }
    }

    // ---------- linking ----------

    /** The bot was opened from the cabinet QR / link: remember which account it is for and ask for the phone. */
    private function started(string $chatId, TelegramLink $link, array $from): void
    {
        // one open attempt per chat: the last QR scanned wins
        TelegramLink::where('chat_id', $chatId)->where('id', '!=', $link->id)->where('status', 'started')->update(['status' => 'expired']);
        $link->update(['status' => 'started', 'chat_id' => $chatId, 'shared_phone' => null] + $this->sender($from));
        $this->askPhone($chatId, $link->user);
    }

    private function askPhone(string $chatId, ?User $user = null, string $key = 'bot.share_phone', array $replace = []): void
    {
        $this->api->sendMessage($chatId, $this->t($user, $key, $replace), [
            'keyboard'          => [[['text' => $this->t($user, 'bot.share_phone_button'), 'request_contact' => true]]],
            'resize_keyboard'   => true,
            'one_time_keyboard' => true,
        ]);
    }

    /** The client's own number: the phone of the account the link was opened for (or of the only account with it) → linked. */
    private function contact(string $chatId, array $message, ?TelegramLink $link): void
    {
        $from = $message['from'] ?? [];
        if (($message['contact']['user_id'] ?? null) !== ($from['id'] ?? false)) {
            $this->say($chatId, $link?->user, 'bot.own_phone_only');
            return;
        }

        $phone = '+' . ltrim((string) ($message['contact']['phone_number'] ?? ''), '+');
        if ($link) {
            $user = TelegramLink::samePhone($link->user->phone, $phone) ? $link->user : null;
        } else {
            $users = User::where('is_active', true)->where('role', '!=', 'admin')->whereNotNull('phone')->get(['id', 'phone'])
                ->filter(fn (User $u) => TelegramLink::samePhone($u->phone, $phone));
            $user = $users->count() === 1 ? User::find($users->first()->id) : null;
        }

        if (!$user) {
            $link?->update(['status' => 'phone_mismatch', 'shared_phone' => $phone]);
            // the button stays: after correcting the profile the client only presses it again
            $this->askPhone($chatId, $link?->user, 'bot.phone_mismatch', ['phone' => e($phone), 'url' => route('profile')]);
            return;
        }

        $this->linkChat($chatId, $user, $from, $phone, $link);
    }

    /** Links the chat to the account (one chat per account and one account per chat) and says so. */
    private function linkChat(string $chatId, User $user, array $from, string $phone, ?TelegramLink $link): void
    {
        User::where('telegram_chat_id', $chatId)->where('id', '!=', $user->id)->update(['telegram_chat_id' => null]);
        $user->update(['telegram_chat_id' => $chatId]);
        // the attempt stays as history for the super admin (Admin → Telegram)
        $values = ['status' => 'linked', 'chat_id' => $chatId, 'shared_phone' => $phone] + $this->sender($from);
        $link ? $link->update($values) : TelegramLink::create($values + ['user_id' => $user->id, 'token' => Str::random(32), 'expires_at' => now()]);

        $this->say($chatId, $user, 'bot.linked', ['name' => e($user->name)], removeKeyboard: true);
        $this->say($chatId, $user, 'bot.instructions', ['name' => e($user->name)]);
    }

    /** Who wrote to the bot, for the super admin's list. */
    private function sender(array $from): array
    {
        return [
            'tg_username' => $from['username'] ?? null,
            'tg_name'     => trim(($from['first_name'] ?? '') . ' ' . ($from['last_name'] ?? '')) ?: null,
        ];
    }

    // ---------- working with batches ----------

    private function document(string $chatId, array $document, User $user): void
    {
        $name = (string) ($document['file_name'] ?? 'codes.csv');
        if (!preg_match('/\.(csv|txt)$/i', $name)) {
            $this->say($chatId, $user, 'bot.csv_only');
            return;
        }
        if (($document['file_size'] ?? 0) > config('uploads.codes.max_kb') * 1024) {
            $this->say($chatId, $user, 'bot.file_too_big', ['mb' => round(config('uploads.codes.max_kb') / 1024, 1)]);
            return;
        }
        if (!$user->company_id) {
            $this->say($chatId, $user, 'bot.company_first', ['url' => route('company.setup')]);
            return;
        }
        if (!$user->company?->is_active) {
            $this->say($chatId, $user, 'bot.company_blocked');
            return;
        }

        // the same file sent twice at once (two webhook requests in parallel) must not pass the name check twice:
        // the check and the batch creation run under a lock per company + file name
        $lock = Cache::lock(ImportBatch::nameLockKey($user->company_id, $name), 120);
        if (!$lock->get()) {
            $this->say($chatId, $user, 'bot.file_in_progress', ['file' => e($name)]);
            return;
        }
        try {
            if ($duplicate = ImportBatch::loadedWithName($user->company_id, $name)) {
                $this->say($chatId, $user, 'bot.duplicate_file', ['file' => e($duplicate->original_filename), 'date' => $duplicate->created_at->format('d.m.Y H:i'), 'id' => $duplicate->id]);
                return;
            }

            $contents = $this->api->download($document['file_id']);
            if ($contents === null) {
                $this->say($chatId, $user, 'bot.download_failed');
                return;
            }
            if (!\App\Rules\PlainTextFile::isText(substr($contents, 0, 8192))) {
                $this->say($chatId, $user, 'bot.not_text');
                return;
            }

            $batch = $this->batches->createFromContents($user->id, $name, $contents);
        } finally {
            $lock->release();
        }
        $this->say($chatId, $user, 'bot.queued', ['file' => e($name), 'id' => $batch->id]);
    }

    private function status(string $chatId, User $user): void
    {
        $batches = ImportBatch::withoutGlobalScope('owner')->where('company_id', $user->company_id)->latest('id')->limit(5)->get();
        if ($batches->isEmpty()) {
            $this->say($chatId, $user, 'bot.no_batches');
            return;
        }

        $lines = $batches->map(fn ($b) => '• <b>' . e($b->original_filename) . '</b> — ' . $this->t($user, 'import.status.' . $b->status)
            . ($b->status === 'completed' ? ', ' . $b->processed_rows . ' ' . $this->t($user, 'billing.codes') : ''));
        $this->api->sendMessage($chatId, $this->t($user, 'bot.status_title') . "\n" . $lines->implode("\n"));
    }

    private function callback(array $query): void
    {
        $chatId = (string) ($query['message']['chat']['id'] ?? '');
        $user = User::where('telegram_chat_id', $chatId)->where('is_active', true)->first();
        $this->api->call('answerCallbackQuery', ['callback_query_id' => $query['id']]);

        if (!$user || !preg_match('/^pdf:(\d+):(\d+)$/', $query['data'] ?? '', $m)) {
            return;
        }
        if (!$user->company?->is_active) {
            $this->say($chatId, $user, 'bot.company_blocked'); // a blocked company gets no PDFs
            return;
        }

        $batch = ImportBatch::withoutGlobalScope('owner')->where('company_id', $user->company_id)->find($m[1]);
        $template = LabelTemplate::visibleTo($user->company)->find($m[2]); // never another company's private template
        if (!$batch || !$template || $batch->status !== 'completed') {
            return;
        }
        if ($batch->is_locked) {
            $this->say($chatId, $user, 'bot.batch_still_locked', ['url' => route('balance')]);
            return;
        }

        $this->say($chatId, $user, 'bot.pdf_started', ['template' => e($template->name)]);
        SendBatchPdfToTelegram::dispatch($batch->id, $template->id, $chatId);
    }

    // ---------- notifications (called from the batch processor) ----------

    /** Sends the result of a loaded batch to its owner, with a button per label design. */
    public function notifyBatchFinished(ImportBatch $batch): void
    {
        $user = User::find($batch->uploaded_by);
        if (!$user?->telegram_chat_id || !$this->api->enabled()) {
            return;
        }

        if ($batch->is_locked) {
            return; // the "top up your balance" message was sent when it was locked
        }
        if ($batch->status === 'failed' || $batch->processed_rows === 0) {
            $reason = collect($batch->error_log ?? [])->take(3)->map(fn ($e) => '• ' . e($e))->implode("\n");
            $this->api->sendMessage($user->telegram_chat_id, $this->t($user, 'bot.batch_failed', ['file' => e($batch->original_filename)]) . ($reason ? "\n" . $reason : ''));
            return;
        }

        $templates = LabelTemplate::forCompany($user->company)->limit(8)->get(); // the company's "my templates" first
        $buttons = $templates->map(fn ($t) => [['text' => '📄 ' . $t->name . " ({$t->width_mm}×{$t->height_mm})", 'callback_data' => "pdf:{$batch->id}:{$t->id}"]])->values()->all();

        $text = $this->t($user, 'bot.batch_done', ['file' => e($batch->original_filename), 'count' => $batch->processed_rows]);
        $money = fn ($v) => \App\Domain\Billing\Billing::money($v);
        $text .= "\n" . $this->t($user, 'bot.batch_cost', [
            'count' => $batch->processed_rows, 'price' => $money($batch->unit_price),
            'gross' => $money($batch->processed_rows * $batch->unit_price), 'amount' => $money($batch->amount),
        ]);
        if ($batch->discount_percent > 0) {
            $until = \App\Domain\Billing\Billing::discountUntil($batch->company);
            $text .= "\n" . $this->t($user, $until ? 'bot.batch_discount_until' : 'bot.batch_discount', [
                'percent' => \App\Domain\Billing\Billing::percent($batch->discount_percent), 'date' => $until?->format('d.m.Y'),
            ]);
        }
        if ($batch->failed_rows > 0) {
            $text .= "\n" . $this->t($user, 'bot.batch_skipped', ['count' => $batch->failed_rows]);
        }
        $this->api->sendMessage($user->telegram_chat_id, $text . "\n\n" . $this->t($user, 'bot.choose_design'), ['inline_keyboard' => $buttons]);

        // products of this batch the classifier did not know: ask the client to name them
        $unnamed = \App\Domain\Catalog\Models\Product::withoutGlobalScope('owner')
            ->whereIn('id', \App\Domain\Marking\Models\MarkingCode::withoutGlobalScope('owner')->where('import_batch_id', $batch->id)->distinct()->pluck('product_id'))
            ->get()->map(fn ($p) => $p->forCompany($batch->company_id))->filter(fn ($p) => $p->needsName());
        if ($unnamed->isNotEmpty()) {
            $this->api->sendMessage($user->telegram_chat_id, $this->t($user, 'bot.items_need_name', [
                'file'  => e($batch->original_filename),
                'gtins' => $unnamed->map(fn ($p) => '• <code>' . $p->gtin . '</code>')->implode("\n"),
                'url'   => route('import-batches.index'),
            ]));
        }
    }

    // ---------- helpers ----------

    private function say(string $chatId, ?User $user, string $key, array $replace = [], bool $removeKeyboard = false): void
    {
        $this->api->sendMessage($chatId, $this->t($user, $key, $replace), $removeKeyboard ? ['remove_keyboard' => true] : null);
    }

    /** Translation in the user's cabinet language. */
    public function t(?User $user, string $key, array $replace = []): string
    {
        return __($key, $replace, $user?->locale ?: $this->guestLocale ?: config('app.locale'));
    }
}
