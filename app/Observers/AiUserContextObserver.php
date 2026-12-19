<?php

namespace App\Observers;

use App\Models\Entities\Account;
use App\Models\Entities\Debt;
use App\Models\Entities\Dream;
use App\Models\Entities\Jar;
use App\Models\Entities\Transaction;
use App\Services\AI\AiUserContextService;

class AiUserContextObserver
{
    public function __construct(private readonly AiUserContextService $context) {}

    public function saved(object $model): void
    {
        $this->forget($model);
    }

    public function deleted(object $model): void
    {
        $this->forget($model);
    }

    public function restored(object $model): void
    {
        $this->forget($model);
    }

    private function forget(object $model): void
    {
        try {
            if ($model instanceof Transaction) {
                $this->context->forgetForTransaction($model);
                return;
            }
            if ($model instanceof Account) {
                $this->context->forgetForAccount($model);
                return;
            }
            if (($model instanceof Debt || $model instanceof Dream || $model instanceof Jar) && $model->user_id) {
                $this->context->forgetForUser((int) $model->user_id);
            }
        } catch (\Throwable $e) {
            // la invalidación de caché no debe romper el flujo principal
        }
    }
}
