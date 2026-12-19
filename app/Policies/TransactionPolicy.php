<?php

namespace App\Policies;

use App\Models\User;
use App\Models\Entities\Transaction;
use App\Services\AccountAccessService;

class TransactionPolicy
{
    public function __construct(private readonly AccountAccessService $access) {}

    public function viewAny(User $user): bool { return (bool) $user?->id; }

    public function view(User $user, Transaction $transaction): bool
    {
        return $this->access->canViewTransaction($user, $transaction);
    }

    public function create(User $user): bool { return (bool) $user?->id; }

    public function update(User $user, Transaction $transaction): bool
    {
        return $this->access->canWriteTransaction($user, $transaction);
    }

    public function delete(User $user, Transaction $transaction): bool
    {
        return $this->access->canWriteTransaction($user, $transaction);
    }
}
