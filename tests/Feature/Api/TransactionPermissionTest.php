<?php

namespace Tests\Feature\Api;

use App\Models\Entities\Account;
use App\Models\Entities\AccountType;
use App\Models\Entities\Currency;
use App\Models\Entities\Transaction;
use App\Models\Entities\TransactionType;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Permisos de cuentas compartidas e IDOR en transacciones personales.
 * Estas pruebas ejercitan los filtros reales: ya no hay bypass por APP_ENV=testing.
 */
class TransactionPermissionTest extends TestCase
{
    use RefreshDatabase;

    private Currency $currency;
    private AccountType $accountType;
    private TransactionType $expenseType;

    protected function setUp(): void
    {
        parent::setUp();
        $this->currency = Currency::factory()->create(['code' => 'VES']);
        $this->accountType = AccountType::factory()->create();
        $this->expenseType = TransactionType::factory()->create(['slug' => 'expense']);
    }

    private function ownedAccount(User $owner, string $name = 'Cuenta compartida'): Account
    {
        $account = Account::factory()->create([
            'name' => $name,
            'currency_id' => $this->currency->id,
            'account_type_id' => $this->accountType->id,
        ]);
        $account->users()->attach($owner->id, ['is_owner' => 1]);
        return $account;
    }

    private function share(Account $account, User $member, string $permission, User $owner): void
    {
        $account->users()->attach($member->id, [
            'is_owner' => 0,
            'permission' => $permission,
            'shared_by_user_id' => $owner->id,
        ]);
    }

    private function makeTransaction(User $owner, Account $account, string $name = 'Gasto compartido'): Transaction
    {
        return Transaction::factory()->create([
            'name' => $name,
            'user_id' => $owner->id,
            'account_id' => $account->id,
            'transaction_type_id' => $this->expenseType->id,
            'amount' => 25,
            'active' => 1,
            'date' => now(),
        ]);
    }

    private function payload(Account $account): array
    {
        return [
            'name' => 'Nuevo gasto',
            'amount' => 10,
            'date' => now()->format('Y-m-d H:i:s'),
            'transaction_type_id' => $this->expenseType->id,
            'payments' => [
                ['account_id' => $account->id, 'amount' => -10, 'rate' => 1],
            ],
        ];
    }

    public function test_view_balance_cannot_list_find_create_update_or_delete_shared_account_transactions(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $account = $this->ownedAccount($owner);
        $this->share($account, $member, 'view_balance', $owner);
        $tx = $this->makeTransaction($owner, $account, 'Secreto view_balance');

        Sanctum::actingAs($member, ['*']);

        $listIds = collect($this->getJson('/api/v1/transactions')->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($listIds->contains($tx->id));

        $activeIds = collect($this->getJson('/api/v1/transactions/active')->assertOk()->json('data'))->pluck('id');
        $this->assertFalse($activeIds->contains($tx->id));

        $this->getJson('/api/v1/transactions/' . $tx->id)->assertStatus(403);
        $this->postJson('/api/v1/transactions/', $this->payload($account))->assertStatus(403);
        $this->putJson('/api/v1/transactions/' . $tx->id, ['name' => 'Hack'])->assertStatus(403);
        $this->patchJson('/api/v1/transactions/' . $tx->id . '/status')->assertStatus(403);
        $this->deleteJson('/api/v1/transactions/' . $tx->id)->assertStatus(403);

        $this->assertEquals('Secreto view_balance', $tx->fresh()->name);
        $this->assertEquals(1, $tx->fresh()->active);
    }

    public function test_view_full_can_see_shared_transactions_but_cannot_mutate(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $account = $this->ownedAccount($owner);
        $this->share($account, $member, 'view_full', $owner);
        $tx = $this->makeTransaction($owner, $account, 'Visible view_full');

        Sanctum::actingAs($member, ['*']);

        $listIds = collect($this->getJson('/api/v1/transactions')->assertOk()->json('data'))->pluck('id');
        $this->assertTrue($listIds->contains($tx->id));

        $this->getJson('/api/v1/transactions/' . $tx->id)
            ->assertOk()
            ->assertJsonPath('data.id', $tx->id);

        $this->postJson('/api/v1/transactions/', $this->payload($account))->assertStatus(403);
        $this->putJson('/api/v1/transactions/' . $tx->id, ['name' => 'Hack'])->assertStatus(403);
        $this->patchJson('/api/v1/transactions/' . $tx->id . '/status')->assertStatus(403);
        $this->deleteJson('/api/v1/transactions/' . $tx->id)->assertStatus(403);

        $this->assertEquals('Visible view_full', $tx->fresh()->name);
    }

    public function test_manage_can_operate_on_shared_account(): void
    {
        $owner = User::factory()->create();
        $member = User::factory()->create();
        $account = $this->ownedAccount($owner);
        $this->share($account, $member, 'manage', $owner);
        $tx = $this->makeTransaction($owner, $account, 'Original manage');

        Sanctum::actingAs($member, ['*']);

        $created = $this->postJson('/api/v1/transactions/', $this->payload($account));
        $created->assertOk()->assertJson(['status' => 'OK']);
        $createdId = $created->json('data.id');

        $this->getJson('/api/v1/transactions/' . $tx->id)->assertOk();
        $this->putJson('/api/v1/transactions/' . $tx->id, ['name' => 'Editado por manage'])->assertOk();
        $this->assertEquals('Editado por manage', $tx->fresh()->name);

        $this->patchJson('/api/v1/transactions/' . $tx->id . '/status')->assertOk();
        $this->assertEquals(0, $tx->fresh()->active);

        $this->deleteJson('/api/v1/transactions/' . $createdId)->assertOk();
        $this->assertSoftDeleted('transactions', ['id' => $createdId]);
    }

    public function test_user_cannot_access_or_reassign_another_users_personal_transaction(): void
    {
        $victim = User::factory()->create();
        $attacker = User::factory()->create();
        $account = $this->ownedAccount($victim, 'Cuenta privada');
        $tx = $this->makeTransaction($victim, $account, 'Privada');

        Sanctum::actingAs($attacker, ['*']);

        $this->getJson('/api/v1/transactions/' . $tx->id)->assertStatus(403);
        $this->putJson('/api/v1/transactions/' . $tx->id, [
            'name' => 'Robada',
            'user_id' => $attacker->id,
        ])->assertStatus(403);
        $this->patchJson('/api/v1/transactions/' . $tx->id . '/status')->assertStatus(403);
        $this->deleteJson('/api/v1/transactions/' . $tx->id)->assertStatus(403);

        $fresh = $tx->fresh();
        $this->assertEquals('Privada', $fresh->name);
        $this->assertEquals($victim->id, $fresh->user_id);
        $this->assertEquals(1, $fresh->active);
        $this->assertNull($fresh->deleted_at);
    }

    public function test_owner_cannot_reassign_user_id_on_update(): void
    {
        $owner = User::factory()->create();
        $other = User::factory()->create();
        $account = $this->ownedAccount($owner, 'Propia');
        $tx = $this->makeTransaction($owner, $account, 'Mia');

        Sanctum::actingAs($owner, ['*']);

        $this->putJson('/api/v1/transactions/' . $tx->id, [
            'name' => 'Mia editada',
            'user_id' => $other->id,
        ])->assertOk();

        $fresh = $tx->fresh();
        $this->assertEquals('Mia editada', $fresh->name);
        $this->assertEquals($owner->id, $fresh->user_id);
    }
}
