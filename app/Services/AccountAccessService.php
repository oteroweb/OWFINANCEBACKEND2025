<?php

namespace App\Services;

use App\Models\Entities\Account;
use App\Models\Entities\Business;
use App\Models\Entities\Transaction;
use Illuminate\Support\Collection;

/**
 * Permisos de cuentas personales compartidas (account_user.permission)
 * y alcance personal vs empresa.
 *
 * view_balance: ve la cuenta y el saldo, no los movimientos ni puede operar.
 * view_full: ve movimientos, no puede crear/editar/borrar.
 * manage / is_owner: puede operar.
 */
class AccountAccessService
{
    public function canViewAccount($user, Account $account): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if ($account->business_id) {
            return Business::roleOf($account->business_id, $user->id) !== null;
        }
        return $account->users()->where('users.id', $user->id)->exists();
    }

    public function canViewTransactions($user, Account $account): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if ($account->business_id) {
            return Business::roleOf($account->business_id, $user->id) !== null;
        }
        $pivot = $account->users()->where('users.id', $user->id)->first();
        if (!$pivot) {
            return false;
        }
        if ($pivot->is_owner) {
            return true;
        }
        return in_array($pivot->permission, ['manage', 'view_full'], true);
    }

    public function canOperate($user, Account $account): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if ($account->business_id) {
            return in_array(Business::roleOf($account->business_id, $user->id), ['owner', 'accountant'], true);
        }
        $pivot = $account->users()->where('users.id', $user->id)->first();
        if (!$pivot) {
            return false;
        }
        if ($pivot->is_owner) {
            return true;
        }
        return $pivot->permission === 'manage';
    }

    /** @return int[] */
    public function viewableTransactionAccountIds($user, ?int $businessId = null): array
    {
        if ($businessId) {
            if (!$user->isAdmin() && Business::roleOf($businessId, $user->id) === null) {
                return [];
            }
            return Account::where('business_id', $businessId)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
        }

        return $user->accounts()
            ->whereNull('accounts.business_id')
            ->get()
            ->filter(fn (Account $account) => $this->canViewTransactions($user, $account))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Cuentas visibles en el contexto financiero (incluye view_balance: el saldo sí se ve).
     */
    public function accountsForContext($user, ?int $businessId = null): Collection
    {
        if ($businessId) {
            if (!$user->isAdmin() && Business::roleOf($businessId, $user->id) === null) {
                return collect();
            }
            return Account::with(['accountType', 'currency'])
                ->where('business_id', $businessId)
                ->get();
        }

        return $user->accounts()
            ->with(['accountType', 'currency'])
            ->whereNull('accounts.business_id')
            ->get();
    }

    /**
     * Cuentas sobre las que se puede registrar un movimiento (extracción IA / save).
     */
    public function operableAccounts($user, ?int $businessId = null): Collection
    {
        if ($businessId) {
            if (!$user->isAdmin() && !in_array(Business::roleOf($businessId, $user->id), ['owner', 'accountant'], true)) {
                return collect();
            }
            return Account::with('currency')->where('business_id', $businessId)->get();
        }

        return $user->accounts()
            ->with('currency')
            ->whereNull('accounts.business_id')
            ->get()
            ->filter(fn (Account $account) => $this->canOperate($user, $account))
            ->values();
    }

    /** @param  int[]  $accountIds */
    public function deniedOperateAccountIds($user, array $accountIds): array
    {
        $accountIds = array_values(array_unique(array_filter(array_map('intval', $accountIds))));
        if (empty($accountIds)) {
            return [];
        }
        $allowed = Account::whereIn('id', $accountIds)
            ->get()
            ->filter(fn (Account $account) => $this->canOperate($user, $account))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_diff($accountIds, $allowed));
    }

    /** @return int[] */
    public function transactionAccountIds(Transaction $transaction): array
    {
        $ids = [];
        if ($transaction->account_id) {
            $ids[] = (int) $transaction->account_id;
        }
        try {
            $ids = array_merge(
                $ids,
                $transaction->paymentTransactions()->pluck('account_id')->filter()->map(fn ($id) => (int) $id)->all()
            );
        } catch (\Throwable $e) {
            // relación no disponible
        }

        return array_values(array_unique(array_filter($ids)));
    }

    public function canViewTransaction($user, Transaction $transaction): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if ($transaction->business_id) {
            return Business::roleOf($transaction->business_id, $user->id) !== null;
        }

        $accountIds = $this->transactionAccountIds($transaction);
        if (empty($accountIds)) {
            return (int) $transaction->user_id === (int) $user->id;
        }

        $accounts = Account::whereIn('id', $accountIds)->get();
        foreach ($accounts as $account) {
            if ($this->canViewTransactions($user, $account)) {
                return true;
            }
        }

        return false;
    }

    public function canWriteTransaction($user, Transaction $transaction): bool
    {
        if ($user->isAdmin()) {
            return true;
        }
        if ($transaction->business_id) {
            return in_array(Business::roleOf($transaction->business_id, $user->id), ['owner', 'accountant'], true);
        }

        if ((int) $transaction->user_id === (int) $user->id) {
            return true;
        }

        $accountIds = $this->transactionAccountIds($transaction);
        $accounts = Account::whereIn('id', $accountIds)->get();
        foreach ($accounts as $account) {
            if ($this->canOperate($user, $account)) {
                return true;
            }
        }

        return false;
    }
}
