<?php

namespace App\Services\AI;

use App\Models\Entities\Account;
use App\Models\Entities\AiUserSetting;
use App\Models\Entities\BusinessUser;
use App\Models\Entities\Debt;
use App\Models\Entities\Dream;
use App\Models\Entities\Jar;
use App\Models\Entities\Transaction;
use App\Services\AccountAccessService;
use App\Services\JarBalanceService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class AiUserContextService
{
    public const CACHE_TTL_SECONDS = 600;

    public function __construct(
        private readonly AccountAccessService $access,
        private readonly JarBalanceService $jarBalance,
    ) {}

    public function cacheKey(int $userId, ?int $businessId = null): string
    {
        return $businessId
            ? "ai_user_context_{$userId}_business_{$businessId}"
            : "ai_user_context_{$userId}";
    }

    public function remember($user, ?int $businessId = null): array
    {
        return Cache::remember(
            $this->cacheKey($user->id, $businessId),
            self::CACHE_TTL_SECONDS,
            fn () => $this->build($user, $businessId)
        );
    }

    public function forgetForUser(int $userId): void
    {
        Cache::forget($this->cacheKey($userId));
        $businessIds = BusinessUser::where('user_id', $userId)->pluck('business_id');
        foreach ($businessIds as $businessId) {
            Cache::forget($this->cacheKey($userId, (int) $businessId));
        }
    }

    public function forgetForAccount(?Account $account): void
    {
        if (!$account) {
            return;
        }
        $userIds = [];
        try {
            $userIds = DB::table('account_user')->where('account_id', $account->id)->pluck('user_id')->all();
        } catch (\Throwable $e) {
            // ignore
        }
        if ($account->business_id) {
            $userIds = array_merge(
                $userIds,
                BusinessUser::where('business_id', $account->business_id)->pluck('user_id')->all()
            );
        }
        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            $this->forgetForUser($userId);
        }
    }

    public function forgetForTransaction(Transaction $transaction): void
    {
        $userIds = [];
        if ($transaction->user_id) {
            $userIds[] = (int) $transaction->user_id;
        }
        foreach ($this->access->transactionAccountIds($transaction) as $accountId) {
            $account = Account::find($accountId);
            if ($account) {
                try {
                    $userIds = array_merge(
                        $userIds,
                        DB::table('account_user')->where('account_id', $account->id)->pluck('user_id')->all()
                    );
                } catch (\Throwable $e) {
                    // ignore
                }
                if ($account->business_id) {
                    $userIds = array_merge(
                        $userIds,
                        BusinessUser::where('business_id', $account->business_id)->pluck('user_id')->all()
                    );
                }
            }
        }
        if ($transaction->business_id) {
            $userIds = array_merge(
                $userIds,
                BusinessUser::where('business_id', $transaction->business_id)->pluck('user_id')->all()
            );
        }
        foreach (array_unique(array_map('intval', $userIds)) as $userId) {
            $this->forgetForUser($userId);
        }
    }

    public function build($user, ?int $businessId = null): array
    {
        $now        = Carbon::now();
        $monthStart = $now->copy()->startOfMonth();
        $currency   = $this->resolveCurrency($user);

        $context = [
            'user' => [
                'id'       => $user->id,
                'name'     => $user->name,
                'email'    => $user->email,
                'currency' => $currency,
            ],
            'scope' => [
                'business_id' => $businessId,
                'personal'    => $businessId === null,
            ],
            'generated_at' => $now->toIso8601String(),
            'period'       => [
                'current_month' => $now->format('Y-m'),
                'month_start'   => $monthStart->toDateString(),
                'today'         => $now->toDateString(),
            ],
        ];

        $accounts = collect();
        try {
            $accounts = $this->access->accountsForContext($user, $businessId);
            $context['accounts'] = $accounts->map(fn ($a) => [
                'id'         => $a->id,
                'name'       => $a->name,
                'type'       => optional($a->accountType)->name ?? 'unknown',
                'balance'    => (float) ($a->balance_cached ?? $a->balance ?? 0),
                'currency'   => optional($a->currency)->code ?? $currency,
                'permission' => $a->permission ?? ($a->is_owner ? 'owner' : null),
            ])->values()->toArray();
            $context['total_balance'] = (float) $accounts->sum(fn ($a) => (float) ($a->balance_cached ?? $a->balance ?? 0));
        } catch (\Throwable $e) {
            $context['accounts']      = [];
            $context['total_balance'] = 0;
        }

        $viewableAccountIds = $this->access->viewableTransactionAccountIds($user, $businessId);

        try {
            $currentMonthTxns = $this->scopedTransactions($businessId, $viewableAccountIds)
                ->with('transactionType', 'category', 'provider')
                ->whereBetween('date', [$monthStart, $now])
                ->get();

            $expenses = $currentMonthTxns
                ->filter(fn ($t) => optional($t->transactionType)->slug === 'expense')
                ->sum('amount');
            $incomes = $currentMonthTxns
                ->filter(fn ($t) => optional($t->transactionType)->slug === 'income')
                ->sum('amount');

            $context['current_month_summary'] = [
                'total_expenses'    => (float) $expenses,
                'total_incomes'     => (float) $incomes,
                'net'               => (float) ($incomes - $expenses),
                'transaction_count' => $currentMonthTxns->count(),
            ];

            $context['top_categories_this_month'] = $currentMonthTxns
                ->filter(fn ($t) => optional($t->transactionType)->slug === 'expense')
                ->groupBy('category_id')
                ->map(fn ($group) => [
                    'category_id'   => $group->first()->category_id,
                    'category_name' => optional($group->first()->category)->name ?? 'Sin categoría',
                    'total'         => (float) $group->sum('amount'),
                    'count'         => $group->count(),
                ])
                ->sortByDesc('total')
                ->values()
                ->take(5)
                ->toArray();
        } catch (\Throwable $e) {
            $context['current_month_summary'] = [
                'total_expenses'    => 0,
                'total_incomes'     => 0,
                'net'               => 0,
                'transaction_count' => 0,
            ];
            $context['top_categories_this_month'] = [];
        }

        try {
            $recent = $this->scopedTransactions($businessId, $viewableAccountIds)
                ->with('transactionType', 'category', 'account', 'provider')
                ->orderByDesc('date')
                ->orderByDesc('id')
                ->limit(10)
                ->get();

            $context['recent_transactions'] = $recent->map(fn ($t) => [
                'date'        => optional($t->date)->toDateString() ?? (string) $t->date,
                'type'        => optional($t->transactionType)->slug,
                'amount'      => (float) $t->amount,
                'description' => $t->description ?? $t->name,
                'category'    => optional($t->category)->name,
                'account'     => optional($t->account)->name,
                'merchant'    => optional($t->provider)->name,
            ])->toArray();
        } catch (\Throwable $e) {
            $context['recent_transactions'] = [];
        }

        try {
            $aiSettings = AiUserSetting::where('user_id', $user->id)->first();
            if ($aiSettings) {
                $context['ai_preferences'] = [
                    'advisor_name'          => $aiSettings->advisor_name,
                    'advisor_personality'   => $aiSettings->advisor_personality,
                    'context_window_months' => $aiSettings->context_window_months,
                    'preferred_currency'    => $aiSettings->preferred_currency,
                ];

                if ($aiSettings->onboarding_profile_completed) {
                    $context['user_financial_profile'] = array_filter([
                        'occupation'         => $aiSettings->occupation,
                        'income_range'       => $aiSettings->income_range,
                        'living_situation'   => $aiSettings->living_situation,
                        'debt_situation'     => $aiSettings->debt_situation,
                        'emergency_fund'     => $aiSettings->emergency_fund,
                        'money_relationship' => $aiSettings->money_relationship,
                        'main_goal'          => $aiSettings->main_goal,
                        'dream'              => $aiSettings->dream,
                        'emotional_keyword'  => $aiSettings->emotional_keyword,
                    ], fn ($v) => $v !== null);
                }
            }
        } catch (\Throwable $e) {
            // no ai settings yet
        }

        if ($businessId === null) {
            $context['jars_context'] = $this->jarsContext($user, $currency);
            $context['debts']        = $this->debtsContext($user);
            $context['dreams']       = $this->dreamsContext($user);
        } else {
            $context['jars_context'] = [];
            $context['debts']        = [];
            $context['dreams']       = [];
        }

        return $context;
    }

    private function scopedTransactions(?int $businessId, array $viewableAccountIds)
    {
        $query = Transaction::query()->where('active', 1);

        if ($businessId) {
            $query->where('transactions.business_id', $businessId);
        } else {
            $query->whereNull('transactions.business_id');
        }

        if (empty($viewableAccountIds)) {
            $query->whereRaw('1=0');
            return $query;
        }

        $query->where(function ($q) use ($viewableAccountIds) {
            $q->whereIn('account_id', $viewableAccountIds)
                ->orWhereHas('paymentTransactions', function ($p) use ($viewableAccountIds) {
                    $p->whereIn('account_id', $viewableAccountIds);
                });
        });

        return $query;
    }

    private function resolveCurrency($user): string
    {
        try {
            $preferred = AiUserSetting::where('user_id', $user->id)->value('preferred_currency');
            if (!empty($preferred)) {
                return strtoupper((string) $preferred);
            }
        } catch (\Throwable $e) {
            // ignore
        }

        return optional($user->currency)->code ?? 'USD';
    }

    private function jarsContext($user, string $currency): array
    {
        try {
            $jars = Jar::where('user_id', $user->id)->where('active', true)->get();
            return $jars->map(function (Jar $jar) use ($currency) {
                $balance = null;
                try {
                    $balance = (float) $this->jarBalance->getAvailableBalance($jar);
                } catch (\Throwable $e) {
                    $balance = null;
                }
                return [
                    'name'        => $jar->name,
                    'percent'     => $jar->percent,
                    'description' => $jar->description,
                    'balance'     => $balance,
                    'currency'    => $currency,
                ];
            })->values()->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function debtsContext($user): array
    {
        try {
            return Debt::where('user_id', $user->id)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'paid');
                })
                ->orderBy('priority')
                ->get()
                ->map(fn (Debt $d) => [
                    'name'            => $d->name,
                    'balance'         => (float) $d->balance,
                    'original_amount' => (float) $d->original_amount,
                    'next_due_amount' => (float) $d->next_due_amount,
                    'next_due_date'   => optional($d->next_due_date)->toDateString(),
                    'status'          => $d->status,
                    'progress'        => $d->progress,
                ])
                ->values()
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }

    private function dreamsContext($user): array
    {
        try {
            return Dream::where('user_id', $user->id)
                ->where('is_completed', false)
                ->orderBy('priority')
                ->get()
                ->map(fn (Dream $d) => [
                    'name'          => $d->name,
                    'target_amount' => (float) $d->target_amount,
                    'saved_amount'  => (float) $d->saved_amount,
                    'progress'      => $d->progress,
                ])
                ->values()
                ->toArray();
        } catch (\Throwable $e) {
            return [];
        }
    }
}
