<?php

namespace Tests\Feature\Api;

use App\Models\Entities\Account;
use App\Models\Entities\AccountType;
use App\Models\Entities\Business;
use App\Models\Entities\BusinessUser;
use App\Models\Entities\Category;
use App\Models\Entities\Currency;
use App\Models\Entities\Debt;
use App\Models\Entities\Dream;
use App\Models\Entities\Jar;
use App\Models\Entities\Transaction;
use App\Models\Entities\TransactionType;
use App\Models\User;
use App\Services\AI\Contracts\AiProviderInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AiAdvisorContextTest extends TestCase
{
    use RefreshDatabase;

    private function bindCapturingProvider(): object
    {
        $fake = new class implements AiProviderInterface {
            public string $systemPrompt = '';

            public function extract(string $systemPrompt, array $userMessage): array
            {
                return ['content' => '{}', 'usage' => [], 'model' => 'fake'];
            }

            public function streamChat(string $systemPrompt, array $messages, callable $onDelta): array
            {
                $this->systemPrompt = $systemPrompt;
                $onDelta('ok');
                return [
                    'usage' => [
                        'input_tokens' => 1,
                        'output_tokens' => 1,
                        'cache_read_tokens' => 0,
                        'cache_creation_tokens' => 0,
                    ],
                    'model' => 'fake',
                    'provider' => 'fake',
                ];
            }

            public function name(): string { return 'fake'; }
            public function model(): string { return 'fake'; }
        };

        app()->instance('ai.provider.override', $fake);

        return $fake;
    }

    public function test_chat_builds_real_financial_context_when_cache_is_empty(): void
    {
        Cache::flush();
        $fake = $this->bindCapturingProvider();

        $currency = Currency::factory()->create(['code' => 'VES']);
        $accountType = AccountType::factory()->create();
        $user = User::factory()->create(['name' => 'Ana Pérez', 'currency_id' => $currency->id]);
        Sanctum::actingAs($user, ['*']);

        $account = Account::factory()->create([
            'name' => 'Banesco Ahorro',
            'currency_id' => $currency->id,
            'account_type_id' => $accountType->id,
            'balance_cached' => 1500.50,
            'balance' => 1500.50,
        ]);
        $account->users()->attach($user->id, ['is_owner' => 1]);

        $type = TransactionType::factory()->create(['slug' => 'expense']);
        $category = Category::factory()->create(['name' => 'Comida']);
        Transaction::factory()->create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'transaction_type_id' => $type->id,
            'category_id' => $category->id,
            'name' => 'Almuerzo ejecutivo',
            'description' => 'Almuerzo ejecutivo',
            'amount' => 12.5,
            'active' => 1,
            'date' => now(),
        ]);

        Debt::create([
            'user_id' => $user->id,
            'name' => 'Tarjeta Visa',
            'original_amount' => 400,
            'balance' => 180,
            'status' => 'on-track',
        ]);
        Dream::create([
            'user_id' => $user->id,
            'name' => 'Viaje a Margarita',
            'target_amount' => 800,
            'saved_amount' => 200,
            'is_completed' => false,
        ]);
        Jar::factory()->create([
            'user_id' => $user->id,
            'name' => 'Necesidades',
            'percent' => 55,
            'description' => 'Gastos del mes',
            'active' => 1,
        ]);

        $this->assertNull(Cache::get("ai_user_context_{$user->id}"));

        $response = $this->postJson('/api/v1/ai/chat', [
            'message' => '¿cuál fue mi último gasto?',
        ]);
        $response->assertOk();
        $response->streamedContent();

        $prompt = $fake->systemPrompt;
        $this->assertNotSame('', $prompt);
        $this->assertStringContainsString('Banesco Ahorro', $prompt);
        $this->assertStringContainsString('VES', $prompt);
        $this->assertStringContainsString('Almuerzo ejecutivo', $prompt);
        $this->assertStringContainsString('Tarjeta Visa', $prompt);
        $this->assertStringContainsString('Viaje a Margarita', $prompt);
        $this->assertStringContainsString('Necesidades', $prompt);
        $this->assertStringNotContainsString('Balance total cuentas: $', $prompt);

        $this->assertIsArray(Cache::get("ai_user_context_{$user->id}"));
        $this->assertNotEmpty(Cache::get("ai_user_context_{$user->id}")['accounts'] ?? []);
    }

    public function test_personal_advisor_context_excludes_view_balance_transactions_and_business_data(): void
    {
        Cache::flush();
        $fake = $this->bindCapturingProvider();

        $currency = Currency::factory()->create(['code' => 'USD']);
        $accountType = AccountType::factory()->create();
        $owner = User::factory()->create(['currency_id' => $currency->id]);
        $member = User::factory()->create(['name' => 'Luis', 'currency_id' => $currency->id]);

        $ownAccount = Account::factory()->create([
            'name' => 'Mi billetera',
            'currency_id' => $currency->id,
            'account_type_id' => $accountType->id,
            'balance_cached' => 90,
        ]);
        $ownAccount->users()->attach($member->id, ['is_owner' => 1]);

        $shared = Account::factory()->create([
            'name' => 'Cuenta solo saldo',
            'currency_id' => $currency->id,
            'account_type_id' => $accountType->id,
            'balance_cached' => 777,
        ]);
        $shared->users()->attach($owner->id, ['is_owner' => 1]);
        $shared->users()->attach($member->id, [
            'is_owner' => 0,
            'permission' => 'view_balance',
            'shared_by_user_id' => $owner->id,
        ]);

        $type = TransactionType::factory()->create(['slug' => 'expense']);
        Transaction::factory()->create([
            'user_id' => $member->id,
            'account_id' => $ownAccount->id,
            'transaction_type_id' => $type->id,
            'name' => 'Cafe propio',
            'description' => 'Cafe propio',
            'amount' => 3,
            'active' => 1,
            'date' => now(),
        ]);
        Transaction::factory()->create([
            'user_id' => $owner->id,
            'account_id' => $shared->id,
            'transaction_type_id' => $type->id,
            'name' => 'Movimiento oculto view_balance',
            'description' => 'Movimiento oculto view_balance',
            'amount' => 40,
            'active' => 1,
            'date' => now(),
        ]);

        $business = Business::create([
            'owner_user_id' => $member->id,
            'name' => 'Empresa Secreta',
            'color' => Business::PALETTE[0],
        ]);
        BusinessUser::create([
            'business_id' => $business->id,
            'user_id' => $member->id,
            'role' => 'owner',
            'status' => 'active',
        ]);
        $bizAccount = Account::factory()->create([
            'name' => 'Caja empresa secreta',
            'currency_id' => $currency->id,
            'account_type_id' => $accountType->id,
            'business_id' => $business->id,
            'balance_cached' => 9999,
        ]);
        Transaction::factory()->create([
            'user_id' => $member->id,
            'account_id' => $bizAccount->id,
            'business_id' => $business->id,
            'transaction_type_id' => $type->id,
            'name' => 'Gasto empresarial oculto',
            'description' => 'Gasto empresarial oculto',
            'amount' => 500,
            'active' => 1,
            'date' => now(),
        ]);

        Sanctum::actingAs($member, ['*']);

        $response = $this->postJson('/api/v1/ai/chat', [
            'message' => '¿cuánto tengo en cada cuenta?',
        ]);
        $response->assertOk();
        $response->streamedContent();

        $prompt = $fake->systemPrompt;
        $this->assertStringContainsString('Mi billetera', $prompt);
        $this->assertStringContainsString('Cafe propio', $prompt);
        $this->assertStringContainsString('Cuenta solo saldo', $prompt);
        $this->assertStringNotContainsString('Movimiento oculto view_balance', $prompt);
        $this->assertStringNotContainsString('Caja empresa secreta', $prompt);
        $this->assertStringNotContainsString('Gasto empresarial oculto', $prompt);
        $this->assertStringNotContainsString('Empresa Secreta', $prompt);
    }

    public function test_user_context_endpoint_rebuilds_when_cache_empty_and_invalidates_after_transaction(): void
    {
        Cache::flush();
        $currency = Currency::factory()->create(['code' => 'USD']);
        $accountType = AccountType::factory()->create();
        $user = User::factory()->create(['currency_id' => $currency->id]);
        $account = Account::factory()->create([
            'name' => 'Efectivo',
            'currency_id' => $currency->id,
            'account_type_id' => $accountType->id,
        ]);
        $account->users()->attach($user->id, ['is_owner' => 1]);
        Sanctum::actingAs($user, ['*']);

        $first = $this->getJson('/api/v1/ai/user-context')->assertOk();
        $this->assertEquals('Efectivo', $first->json('accounts.0.name'));

        $type = TransactionType::factory()->create(['slug' => 'expense']);
        $this->postJson('/api/v1/transactions/', [
            'name' => 'Farmacia',
            'amount' => 8,
            'date' => now()->format('Y-m-d H:i:s'),
            'transaction_type_id' => $type->id,
            'payments' => [['account_id' => $account->id, 'amount' => -8, 'rate' => 1]],
        ])->assertOk();

        $this->assertNull(Cache::get("ai_user_context_{$user->id}"));

        $second = $this->getJson('/api/v1/ai/user-context')->assertOk();
        $descriptions = collect($second->json('recent_transactions'))->pluck('description');
        $this->assertTrue($descriptions->contains('Farmacia'));
    }
}
