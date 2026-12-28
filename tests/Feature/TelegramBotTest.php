<?php

namespace Tests\Feature;

use App\Domain\Companies\Company;
use App\Domain\Marking\Models\ImportBatch;
use App\Domain\Telegram\BotHandler;
use App\Domain\Telegram\TelegramLink;
use App\Http\Livewire\Account\TelegramConnect;
use App\Http\Livewire\Account\TelegramSetup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Livewire\Livewire;
use Tests\TestCase;

class TelegramBotTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array> messages the bot sent */
    private array $sent = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['telegram.token' => 'TEST', 'contact.telegram_bot' => 'markor_bot']);
        Http::fake(function ($request) {
            if (str_contains($request->url(), 'api.telegram.org/botTEST/getFile')) {
                return Http::response(['ok' => true, 'result' => ['file_path' => 'docs/codes.csv']]);
            }
            if (str_contains($request->url(), 'api.telegram.org/file/botTEST/')) {
                return Http::response("0104780000000097" . "21" . str_repeat('A', 20) . "\x1D91ABCD\x1D92" . str_repeat('x', 44) . "\n");
            }
            if (str_contains($request->url(), 'api.telegram.org')) {
                $this->sent[] = $request->data();
                return Http::response(['ok' => true, 'result' => []]);
            }
            return str_contains($request->url(), 'tasnif') ? Http::response(['success' => true, 'data' => []]) : null;
        });
    }

    private function client(string $phone = '+998 90 111 22 33'): User
    {
        $company = Company::create(['tin' => '30' . random_int(1000000, 9999999), 'name' => 'Texno']);

        return User::create(['company_id' => $company->id, 'name' => 'Ali', 'email' => uniqid() . '@t.uz', 'password' => 'secret123', 'role' => 'user', 'locale' => 'ru', 'phone' => $phone, 'is_active' => true]);
    }

    private function update(array $message, string $lang = 'ru'): void
    {
        app(BotHandler::class)->handle(['message' => $message + ['chat' => ['id' => 555, 'type' => 'private'], 'from' => ['id' => 555, 'language_code' => $lang, 'username' => 'ali_tg']]]);
    }

    private function lastText(): string
    {
        return end($this->sent)['text'] ?? '';
    }

    public function test_linked_client_sends_csv_gets_status_and_pdf_button(): void
    {
        Queue::fake();
        $user = $this->client();
        $user->update(['telegram_chat_id' => '555']);

        $this->update(['document' => ['file_id' => 'F1', 'file_name' => 'partiya.csv', 'file_size' => 200]]);
        $batch = ImportBatch::withoutGlobalScope('owner')->firstOrFail();
        $this->assertSame('telegram', $batch->source);
        $this->assertSame('pending', $batch->status);
        $this->assertStringContainsString('partiya.csv', $this->lastText());

        $this->processBatches();
        $done = collect($this->sent)->first(fn ($m) => str_contains($m['text'] ?? '', 'загружен'));
        $this->assertNotNull($done, 'load result is sent');
        $this->assertStringContainsString('1 × 9', $done['text'], 'count × price in the message');
        $this->assertStringContainsString('Скидка 100%', $done['text']);
        $callback = $done['reply_markup']['inline_keyboard'][0][0]['callback_data'];
        $this->assertStringStartsWith("pdf:{$batch->id}:", $callback);

        app(BotHandler::class)->handle(['callback_query' => ['id' => 'q1', 'data' => $callback, 'message' => ['chat' => ['id' => 555]]]]);
        Queue::assertPushed(\App\Jobs\SendBatchPdfToTelegram::class);

        $this->update(['text' => '/status']);
        $this->assertStringContainsString('partiya.csv', $this->lastText());
    }

    public function test_unlinked_chat_cannot_upload(): void
    {
        $this->update(['document' => ['file_id' => 'F1', 'file_name' => 'x.csv', 'file_size' => 10]]);
        $this->assertSame(0, ImportBatch::withoutGlobalScope('owner')->count());
        $this->assertStringContainsString('Markor', $this->lastText());
    }

    public function test_same_file_name_is_refused_for_the_company(): void
    {
        $user = $this->client();
        $user->update(['telegram_chat_id' => '555']);

        $this->update(['document' => ['file_id' => 'F1', 'file_name' => 'partiya.csv', 'file_size' => 200]]);
        $this->update(['document' => ['file_id' => 'F2', 'file_name' => 'PARTIYA.csv', 'file_size' => 200]]);
        $this->assertSame(1, ImportBatch::withoutGlobalScope('owner')->count(), 'second file with the same name is not loaded');
        $this->assertStringContainsString('#' . ImportBatch::withoutGlobalScope('owner')->value('id'), $this->lastText());
    }

    public function test_same_file_name_sent_twice_at_once_loads_only_once(): void
    {
        $user = $this->client();
        $user->update(['telegram_chat_id' => '555']);

        // the first webhook request is still between its name check and the batch creation
        $lock = \Illuminate\Support\Facades\Cache::lock(ImportBatch::nameLockKey($user->company_id, 'Partiya.csv'), 120);
        $this->assertTrue($lock->get());
        $this->update(['document' => ['file_id' => 'F2', 'file_name' => 'partiya.csv', 'file_size' => 200]]);
        $this->assertSame(0, ImportBatch::withoutGlobalScope('owner')->count(), 'the parallel copy is not loaded');
        $this->assertStringContainsString('partiya.csv', $this->lastText());
        $lock->release();

        // the lock is released after each file: the next upload goes through
        $this->update(['document' => ['file_id' => 'F1', 'file_name' => 'partiya.csv', 'file_size' => 200]]);
        $this->assertSame(1, ImportBatch::withoutGlobalScope('owner')->count());
        $this->assertTrue(\Illuminate\Support\Facades\Cache::lock(ImportBatch::nameLockKey($user->company_id, 'partiya.csv'), 1)->get(), 'lock released');
    }

    // ---------- linking: Start → number → matches the profile phone → linked (no codes) ----------

    public function test_start_asks_for_the_number_and_the_own_profile_phone_links_at_once(): void
    {
        $user = $this->client('+998 90 175 40 01');

        $this->update(['text' => '/start']);
        $this->assertStringContainsString('номер', $this->lastText());              // Telegram app language for a new chat
        $this->assertTrue(end($this->sent)['reply_markup']['keyboard'][0][0]['request_contact']);

        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]);
        $this->assertSame('555', $user->fresh()->telegram_chat_id);
        $link = TelegramLink::sole();
        $this->assertSame(['linked', '+998901754001', 'ali_tg'], [$link->status, $link->shared_phone, $link->tg_username]); // history for the admin
        $this->assertStringContainsString('CSV', $this->lastText());
    }

    public function test_someone_elses_contact_is_refused(): void
    {
        $user = $this->client('+998901754001');
        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 777]]);
        $this->assertNull($user->fresh()->telegram_chat_id);
    }

    /** Opens the profile window and returns the token of its QR / link. */
    private function openCabinet(User $user): string
    {
        $this->actingAs($user);
        $token = null;
        Livewire::test(TelegramConnect::class)->call('start')
            ->assertSeeHtml('data:image/png;base64,')
            ->assertSeeHtml('target="_blank"')
            ->assertSee('https://t.me/markor_bot?start=' . ($token = TelegramLink::where('user_id', $user->id)->latest('id')->value('token')));

        return $token;
    }

    public function test_cabinet_link_and_the_matching_phone_connect_without_a_code(): void
    {
        $user = $this->client('90 175 40 01');
        $token = $this->openCabinet($user);

        $this->update(['text' => '/start ' . $token]);
        $this->assertTrue(end($this->sent)['reply_markup']['keyboard'][0][0]['request_contact']);
        $this->assertNull($user->fresh()->telegram_chat_id, 'the link alone connects nothing');

        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]);
        $this->assertSame('555', $user->fresh()->telegram_chat_id);
        $this->assertSame('linked', TelegramLink::sole()->status);
        Livewire::test(TelegramConnect::class)->set('open', true)->assertSee(__('telegram.connected'));
    }

    public function test_two_accounts_with_one_phone_the_link_says_which(): void
    {
        $first = $this->client('+998901754001');
        $second = $this->client('+998901754001');

        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]); // without the link: unclear which one
        $this->assertSame(0, User::whereNotNull('telegram_chat_id')->count());

        $this->update(['text' => '/start ' . $this->openCabinet($second)]);
        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]);
        $this->assertSame([null, '555'], [$first->fresh()->telegram_chat_id, $second->fresh()->telegram_chat_id]);
    }

    public function test_another_number_is_refused_shown_to_the_admin_and_works_after_correcting_the_profile(): void
    {
        $user = $this->client('+998 90 111 22 33');
        $this->update(['text' => '/start ' . $this->openCabinet($user)]);
        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]);

        $this->assertNull($user->fresh()->telegram_chat_id);
        $this->assertStringContainsString('не совпадает', $this->lastText());
        $this->assertTrue(end($this->sent)['reply_markup']['keyboard'][0][0]['request_contact'], 'the button stays');
        $this->assertSame(['phone_mismatch', '+998901754001'], [TelegramLink::sole()->status, TelegramLink::sole()->shared_phone]);

        $user->update(['phone' => '+998901754001']);
        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]);
        $this->assertSame('555', $user->fresh()->telegram_chat_id);
    }

    public function test_expired_or_foreign_tokens_and_digits_connect_nothing(): void
    {
        $user = $this->client('+998 90 111 22 33');
        $token = $this->openCabinet($user);
        $this->travel(TelegramLink::TTL_MINUTES + 1)->minutes();
        $this->update(['text' => '/start ' . $token]);
        $this->update(['text' => '/start ' . str_repeat('x', 32)]);
        $this->update(['text' => '123456']);
        $this->assertSame('pending', TelegramLink::sole()->status);
        $this->assertNull($user->fresh()->telegram_chat_id);
    }

    public function test_company_phone_is_not_the_users_phone(): void
    {
        $user = $this->client('+998 90 111 22 33');
        $user->company->update(['phone' => '+998901754001']);
        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]);
        $this->assertNull($user->fresh()->telegram_chat_id);
    }

    public function test_last_registration_step_shows_the_qr_and_link_and_then_success(): void
    {
        $user = $this->client('+998901754001');
        $this->actingAs($user);
        $page = Livewire::test(TelegramSetup::class)->assertSeeHtml('data:image/png;base64,')->assertSee(__('telegram.skip'));
        $token = TelegramLink::sole()->token;
        $page->assertSeeHtml('href="https://t.me/markor_bot?start=' . $token . '" target="_blank"');
        Livewire::test(TelegramSetup::class);
        $this->assertSame($token, TelegramLink::sole()->token, 'a reload keeps the same QR');

        $this->update(['text' => '/start ' . $token]);
        $this->update(['contact' => ['phone_number' => '998901754001', 'user_id' => 555]]);
        $page->call('$refresh')->assertSee(__('telegram.success'))->assertSee(__('telegram.start_work'));

        $this->actingAs($user->fresh())->get(route('telegram.setup'))->assertRedirect(route('import-batches.index')); // already connected
    }

    // ---------- super admin: connect an old unmatched attempt by hand ----------

    private function unmatched(User $user): TelegramLink
    {
        return TelegramLink::create(['user_id' => $user->id, 'token' => 'tok', 'chat_id' => '555', 'shared_phone' => '+998901754001',
            'status' => 'phone_mismatch', 'expires_at' => now()]);
    }

    public function test_super_admin_links_an_unmatched_attempt_by_hand(): void
    {
        $user = $this->client('+998 90 111 22 33');
        $link = $this->unmatched($user);

        $admin = User::create(['name' => 'Admin', 'email' => 'adm@t.uz', 'password' => 'secret123', 'role' => 'admin', 'locale' => 'uz', 'is_active' => true]);
        $this->actingAs($admin);
        Livewire::test(\App\Http\Livewire\Admin\TelegramPage::class)->set('tab', 'unmatched')
            ->assertSee('+998901754001')->assertSeeHtml('wire:click="link(' . $link->id . ')"')
            ->call('link', $link->id);

        $this->assertSame('555', $user->fresh()->telegram_chat_id);
        $this->assertSame('admin_linked', $link->fresh()->status);
        $this->assertDatabaseHas('audit_logs', ['action' => 'telegram.admin_linked', 'entity_id' => $user->id, 'user_id' => $admin->id]);
        $this->assertTrue(collect($this->sent)->contains(fn ($m) => str_contains($m['text'] ?? '', 'администратор')));

        Livewire::test(\App\Http\Livewire\Admin\TelegramPage::class)->call('link', $link->id); // only once
        $this->assertSame('admin_linked', $link->fresh()->status);
        Livewire::test(\App\Http\Livewire\Admin\TelegramPage::class)->set('tab', 'matched')->assertSee(__('tg_admin.status.admin_linked'));
    }

    public function test_only_the_super_admin_can_link_by_hand(): void
    {
        $user = $this->client();
        $link = $this->unmatched($user);
        $this->actingAs($user);

        Livewire::test(\App\Http\Livewire\Admin\TelegramPage::class)->call('link', $link->id)->assertForbidden();
        $this->assertNull($user->fresh()->telegram_chat_id);
    }

    public function test_the_ad_in_the_link_window_has_a_fixed_height_and_stays_while_the_window_refreshes(): void
    {
        $category = \App\Domain\Offers\Models\OfferCategory::create(['slug' => 'printers-t', 'name_uz' => 'Printerlar', 'is_active' => true]);
        \App\Domain\Offers\Models\Offer::create(['offer_category_id' => $category->id, 'slug' => 'xp-t', 'category' => 'printers-t',
            'title_uz' => 'Xprinter XP-365B juda uzun nom bilan', 'description_uz' => str_repeat('Uzun tavsif. ', 30), 'is_active' => true, 'action' => 'order']);
        $this->actingAs($this->client());

        Livewire::test(TelegramConnect::class)->call('start')
            ->assertSeeHtml('wire:ignore class="mb-5 h-24 overflow-hidden')   // fixed height, not redrawn by the refresh
            ->assertSee('Xprinter XP-365B');
    }
}
