<?php

namespace Tests;

use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Sanctum\Sanctum;
use App\Models\User;
use App\Models\Role;
use App\Models\Entities\Account;

abstract class TestCase extends BaseTestCase
{
    protected ?User $authUser = null;

    protected function setUp(): void
    {
        parent::setUp();
        try {
            $this->authUser = User::factory()->create();
            Sanctum::actingAs($this->authUser, ['*']);
        } catch (\Throwable $e) {
            // continue without auth if factories unavailable
        }
    }

    /**
     * Create and authenticate a user with the given role slug.
     * Returns the authenticated User instance.
     */
    protected function actingAsRole(string $slug): User
    {
        $role = Role::firstOrCreate(['slug' => $slug], ['name' => ucfirst($slug)]);
        $user = User::factory()->create(['role_id' => $role->id]);
        Sanctum::actingAs($user, ['*']);
        return $user;
    }

    /**
     * Create and authenticate an admin user.
     */
    protected function actingAsAdmin(): User
    {
        return $this->actingAsRole('admin');
    }

    /**
     * Vincula una cuenta al usuario autenticado del test (is_owner).
     * Necesario ahora que save()/listados ya no omiten permisos en APP_ENV=testing.
     */
    protected function attachOwnedAccount(Account $account, ?User $user = null): Account
    {
        $owner = $user ?? $this->authUser;
        if ($owner) {
            $owner->accounts()->syncWithoutDetaching([
                $account->id => ['is_owner' => 1],
            ]);
        }
        return $account;
    }
}
