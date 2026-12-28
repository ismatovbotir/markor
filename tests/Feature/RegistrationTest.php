<?php

namespace Tests\Feature;

use App\Domain\Companies\Company;
use App\Http\Livewire\Account\CompanySetup;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Livewire\Livewire;
use Tests\TestCase;

/** Sign-up → company → Telegram bot. */
class RegistrationTest extends TestCase
{
    use RefreshDatabase;

    private function form(array $over = []): array
    {
        return $over + ['name' => 'Ali', 'company' => 'Texno MChJ', 'email' => 'Ali@Firma.uz', 'phone' => '+998 90 111 22 33',
            'password' => 'secret-pass-1', 'password_confirmation' => 'secret-pass-1'];
    }

    public function test_email_letter_case_does_not_matter(): void
    {
        $this->post(route('register.post'), $this->form())->assertSessionHasNoErrors();
        $this->assertSame('ali@firma.uz', User::sole()->email);
        $this->post(route('logout'));

        $this->post(route('register.post'), $this->form(['email' => 'ALI@firma.uz']))->assertSessionHasErrors('email');
        $this->post(route('login.post'), ['email' => 'Ali@Firma.uz', 'password' => 'secret-pass-1']);
        $this->assertAuthenticated();
    }

    public function test_an_account_stored_with_capitals_can_log_in(): void
    {
        User::create(['name' => 'Old', 'email' => 'Old@Firma.uz', 'password' => 'secret-pass-1', 'role' => 'user', 'locale' => 'uz', 'is_active' => true]);
        $this->post(route('login.post'), ['email' => 'old@firma.uz', 'password' => 'wrong-pass'])->assertSessionHasErrors('email');
        $this->assertGuest();
        $this->post(route('login.post'), ['email' => 'old@firma.uz', 'password' => 'secret-pass-1']);
        $this->assertAuthenticated();
    }

    public function test_phone_must_be_a_phone(): void
    {
        foreach (['abc', '12345', '+998 90 11'] as $phone) {
            $this->post(route('register.post'), $this->form(['phone' => $phone]))->assertSessionHasErrors('phone');
        }
        foreach (['901112233', '+998 (90) 111-22-33', '+86 138 0013 8000'] as $phone) {
            $this->assertMatchesRegularExpression(User::PHONE_REGEX, $phone);
        }
    }

    public function test_company_name_is_carried_over_and_the_last_step_is_telegram(): void
    {
        config(['telegram.token' => 'TEST', 'contact.telegram_bot' => 'markor_bot', 'company.lookup_url' => null]);
        Http::fake(['*' => Http::response(['ok' => true, 'result' => []])]);
        $this->post(route('register.post'), $this->form());

        Livewire::test(CompanySetup::class)->assertSet('company.name', 'Texno MChJ')
            ->set('tin', '301234567')->call('save')          // Enter in the number field = check
            ->assertSet('lookedUp', true)->assertHasNoErrors()->assertNoRedirect()
            ->call('save')->assertRedirect(route('telegram.setup'));
        $this->assertSame('Texno MChJ', Company::sole()->name);
        $this->get(route('telegram.setup'))->assertOk()->assertSee('t.me/markor_bot?start=', false);
    }

    public function test_free_month_only_for_the_number_that_was_checked(): void
    {
        config(['company.lookup_url' => 'https://lookup.test/{tin}']);
        Http::fake(['lookup.test/302222222' => Http::response(['inn' => '302222222', 'name' => 'Real Co']), '*' => Http::response([], 404)]);
        $this->post(route('register.post'), $this->form());

        Livewire::test(CompanySetup::class)->set('tin', '302222222')->call('lookup')->assertSet('lookupMessage', 'found')
            ->set('tin', '309999999')->call('save')
            ->assertSet('lookupMessage', 'not_found')->assertSet('company.name', '')
            ->set('company.name', 'Fake')->call('save');

        $company = Company::sole();
        $this->assertSame(['309999999', 'manual', null, null], [$company->tin, $company->source, $company->free_until, $company->lookup_data]);
    }
}
