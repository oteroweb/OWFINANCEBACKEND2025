<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Repositories\TransactionRepo;
use App\Services\TransactionBulkService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use App\Models\Entities\ItemTransaction;
use App\Models\Entities\SharedTransactionCategory;
use App\Models\Entities\PaymentTransaction;
use App\Models\Entities\PaymentTransactionTax;
use App\Models\Entities\Tax;
use App\Models\Entities\UserCurrency;
use App\Models\Entities\Account;
use App\Models\Entities\Tag;
use App\Models\Entities\OfficialRate;

class TransactionController extends Controller
{
    private $transactionRepo;
    public function __construct(TransactionRepo $transactionRepo) {
        $this->transactionRepo = $transactionRepo;
    }
    /**
     * @group Transaction
     * Post
     *
     * uploadAttachment — OWF-284: sube el "Foto / soporte" (recibo/comprobante) de una
     * transacción al disco 'public' y devuelve la URL para guardar en transactions.url_file.
     */
    public function uploadAttachment(Request $request) {
        $validator = Validator::make($request->all(), [
            'file' => 'required|file|mimes:jpg,jpeg,png,webp,pdf|max:5120',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status'  => 'FAILED',
                'code'    => 400,
                'message' => __('Incorrect Params'),
                'data'    => $validator->errors()->getMessages(),
            ], 400);
        }
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status'  => 'FAILED',
                'code'    => 401,
                'message' => __('Unauthenticated'),
                'data'    => null,
            ], 401);
        }
        $path = $request->file('file')->store('attachments/' . $user->id, 'public');
        return response()->json([
            'status'  => 'OK',
            'code'    => 200,
            'message' => __('Success'),
            'data'    => [
                'url_file' => Storage::disk('public')->url($path),
            ],
        ], 200);
    }

    /** OWF-370: si viene business_id, el usuario debe ser miembro activo de esa empresa. */
    private function denyUnlessBusinessMember(Request $request, $businessId)
    {
        if ($businessId === null || $businessId === '') {
            return null;
        }
        $business = \App\Models\Entities\Business::find((int) $businessId);
        if (!$business || !$request->user() || $request->user()->cannot('view', $business)) {
            return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
        }
        return null;
    }

    /**
     * OWF-370: deriva el contexto contable de las cuentas del movimiento. Todas deben ser
     * personales o todas de la MISMA empresa (no se mezclan contabilidades).
     * @return array{0:?int,1:?\Illuminate\Http\JsonResponse} [business_id, error]
     */
    private function resolveBusinessContext(Request $request, array $accountIds): array
    {
        if (empty($accountIds)) {
            return [null, null];
        }
        $found = \App\Models\Entities\Account::whereIn('id', $accountIds)->pluck('business_id')
            ->map(fn($b) => $b === null ? null : (int) $b)->unique()->values()->all();
        if (count($found) > 1) {
            return [null, response()->json([
                'status' => 'FAILED', 'code' => 422,
                'message' => __('No se pueden mezclar cuentas personales y de empresa (ni de empresas distintas) en un movimiento'),
            ], 422)];
        }
        $businessId = $found[0] ?? null;
        if ($businessId !== null) {
            $business = \App\Models\Entities\Business::find($businessId);
            if (!$business || $request->user()->cannot('write', $business)) {
                return [null, response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403)];
            }
        }
        return [$businessId, null];
    }

    /**
     * @group Transaction
     * Get
     *
     * all
     */
    public function all(Request $request) {
        // return json
        try {
            // Collect pagination, sorting, search and filter parameters
            $params = $request->only([
                'page', 'per_page', 'sort_by', 'descending',
                'search', 'provider_id', 'rate_id', 'user_id', 'account_id', 'transaction_type', 'transaction_type_id', 'date_from', 'date_to',
                // top-level category filters
                'category_id', 'category',
                // nuevos filtros
                'account_ids', 'transaction_ids', 'payments_account_id',
                // periodos (extendidos)
                'period_type', 'month', 'quarter', 'semester', 'year', 'week', 'fortnight',
                // tags filter
                'tag_ids', 'business_id'
            ]);
            // Support multiple and single payment account filters
            // Preferred: payment_account_ids=1,2,3 (or payments_account_ids)
            $paymentsAccountIdsRaw = $request->input('payment_account_ids')
                ?? $request->input('payments_account_ids');
            if (!empty($paymentsAccountIdsRaw)) {
                $list = is_array($paymentsAccountIdsRaw)
                    ? $paymentsAccountIdsRaw
                    : preg_split('/[\s,]+/', (string)$paymentsAccountIdsRaw, -1, PREG_SPLIT_NO_EMPTY);
                $params['payments_account_id'] = array_values(array_filter(array_map('intval', $list)));
            } else {
                // Also tolerate single-value aliases or nested param
                $paymentsAccountId = $request->input('payments_account_id')
                    ?? $request->input('payment_account_id')
                    ?? $request->input('transactions.payments.account_id')
                    ?? $request->input('payments.account_id');
                if (!empty($paymentsAccountId)) {
                    if (is_array($paymentsAccountId)) {
                        $params['payments_account_id'] = array_values(array_filter(array_map('intval', $paymentsAccountId)));
                    } else {
                        // If comma-separated in a single param, split it
                        $parts = preg_split('/[\s,]+/', (string)$paymentsAccountId, -1, PREG_SPLIT_NO_EMPTY);
                        $params['payments_account_id'] = count($parts) > 1
                            ? array_values(array_filter(array_map('intval', $parts)))
                            : $paymentsAccountId;
                    }
                }
            }
            $authUser = $request->user();
            if ($denied = $this->denyUnlessBusinessMember($request, $params['business_id'] ?? null)) {
                return $denied;
            }
            $inBusiness = !empty($params['business_id']);
            if ($authUser && !$authUser->isAdmin() && !$inBusiness) {
                unset($params['user_id']);
                $allowedAccountIds = app(\App\Services\AccountAccessService::class)
                    ->viewableTransactionAccountIds($authUser);
                if (!empty($params['account_ids'])) {
                    $incoming = is_array($params['account_ids']) ? $params['account_ids'] : explode(',', $params['account_ids']);
                    $incoming = array_filter(array_map('trim', $incoming));
                    $filtered = array_values(array_intersect($incoming, $allowedAccountIds));
                    $params['account_ids'] = $filtered; // si queda vacío no retornará nada
                }
            }
            // Parse tag_ids filter: accept comma-separated string or array
            if (!empty($params['tag_ids'])) {
                $tagIds = is_array($params['tag_ids'])
                    ? $params['tag_ids']
                    : preg_split('/[\s,]+/', (string)$params['tag_ids'], -1, PREG_SPLIT_NO_EMPTY);
                $params['tag_ids'] = array_values(array_filter(array_map('intval', $tagIds)));
            }
            $transaction = $this->transactionRepo->all($params, $authUser);
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Transaction Obtained Correctly'),
                'data'    => $transaction,
            ];
            return response()->json($response, 200);
        } catch (\Exception $ex) {
            Log::error($ex);
            $response = [
                'status'  => 'FAILED',
                'code'    => 500,
                'message' => __('An error has occurred') . '.',
            ];
            return response()->json($response, 500);
        }
    }
    /**
     * @group Transaction
     * Get
     *
     * all active
     */
    public function allActive(Request $request) {
        try {
            // Collect pagination, sorting, search and filter parameters
            $params = $request->only([
                'page', 'per_page', 'sort_by', 'descending',
                'search', 'provider_id', 'rate_id', 'user_id', 'account_id', 'transaction_type', 'transaction_type_id', 'payments_account_id',
                // top-level category filters
                'category_id', 'category', 'business_id'
            ]);
            // Support multiple and single payment account filters (active list)
            $paymentsAccountIdsRaw = $request->input('payment_account_ids')
                ?? $request->input('payments_account_ids');
            if (!empty($paymentsAccountIdsRaw)) {
                $list = is_array($paymentsAccountIdsRaw)
                    ? $paymentsAccountIdsRaw
                    : preg_split('/[\s,]+/', (string)$paymentsAccountIdsRaw, -1, PREG_SPLIT_NO_EMPTY);
                $params['payments_account_id'] = array_values(array_filter(array_map('intval', $list)));
            } else {
                $paymentsAccountId = $request->input('payments_account_id')
                    ?? $request->input('payment_account_id')
                    ?? $request->input('transactions.payments.account_id')
                    ?? $request->input('payments.account_id');
                if (!empty($paymentsAccountId)) {
                    if (is_array($paymentsAccountId)) {
                        $params['payments_account_id'] = array_values(array_filter(array_map('intval', $paymentsAccountId)));
                    } else {
                        $parts = preg_split('/[\s,]+/', (string)$paymentsAccountId, -1, PREG_SPLIT_NO_EMPTY);
                        $params['payments_account_id'] = count($parts) > 1
                            ? array_values(array_filter(array_map('intval', $parts)))
                            : $paymentsAccountId;
                    }
                }
            }
            $authUser = $request->user();
            if ($denied = $this->denyUnlessBusinessMember($request, $params['business_id'] ?? null)) {
                return $denied;
            }
            $inBusiness = !empty($params['business_id']);
            if ($authUser && !$authUser->isAdmin() && !$inBusiness) {
                unset($params['user_id']);
                $allowedAccountIds = app(\App\Services\AccountAccessService::class)
                    ->viewableTransactionAccountIds($authUser);
                if (!empty($params['account_ids'])) {
                    $incoming = is_array($params['account_ids']) ? $params['account_ids'] : explode(',', $params['account_ids']);
                    $incoming = array_filter(array_map('trim', $incoming));
                    $filtered = array_values(array_intersect($incoming, $allowedAccountIds));
                    $params['account_ids'] = $filtered;
                }
            }

            $transaction = $this->transactionRepo->allActive($params, $authUser);
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Data Obtained Correctly'),
                'data'    => $transaction,
            ];
            return response()->json($response, 200);
        } catch (\Exception $ex) {
            Log::error($ex);
            $response = [
                'status'  => 'FAILED',
                'code'    => 500,
                'message' => __('An error has occurred') . '.',
            ];
            return response()->json($response, 500);
        }
    }
    /**
     * @group Transaction
     * Get
     * @urlParam id integer required The ID of the transaction. Example: 1
     *
     * find
     */
    public function find(Request $request, $id) {
        try {
            $transaction = $this->transactionRepo->find($id);
            if ($transaction && isset($transaction->id)) {
                if ($request->user() && $request->user()->cannot('view', $transaction)) {
                    return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
                }
                // Ensure payment rate relation is present in payload
                try {
                    $transaction->load(['paymentTransactions.account','paymentTransactions.userCurrency','paymentTransactions.rate']);
                } catch (\Throwable $e) { Log::error($e); }
                $response = [
                    'status'  => 'OK',
                    'code'    => 200,
                    'message' => __('Transaction Obtained Correctly'),
                    'data'    => $transaction,
                ];
                return response()->json($response, 200);
            }
            $response = [
                'status'  => 'FAILED',
                'code'    => 404,
                'message' => __('Not Data with this Transaction') . '.',
            ];
            return response()->json($response, 200);
        } catch (\Exception $ex) {
            $response = [
                'status'  => 'FAILED',
                'code'    => 500,
                'message' => __('An error has occurred') . '.',
            ];
            return response()->json($response, 500);
        }
    }
    /**
     * @group Transaction
     * Post
     *
     * save
     * @bodyParam name string required The name of the transaction. Example: Payment
     * @bodyParam amount number required The amount. Example: 100.50
     * @bodyParam description string optional The description. Example: invoice payment
     * @bodyParam date datetime required The date of the transaction. Example: 2025-07-14 12:00:00
     * @bodyParam provider_id integer optional The ID of the provider. Example: 1
     * @bodyParam url_file string optional File URL. Example: https://example.com/file.pdf
     * @bodyParam rate_id integer optional The rate id. Example: 1
     * @bodyParam transaction_type_id integer optional The transaction type id. Example: 1
     * @bodyParam amount_tax number optional The tax amount. Example: 10.00
     */
    public function save(Request $request) {
    $validator = Validator::make($request->all(), [
            'name' => 'required|max:100',
            // Amount can be omitted if items are provided; we will derive it
            'amount' => 'nullable|numeric',
            'description' => 'max:255',
            'date' => 'required|date',
            // Optional: if provided, must exist. Do not require presence.
            'provider_id' => 'nullable|exists:providers,id',
            'url_file' => 'nullable|string',
            'rate_id' => 'nullable|integer',
            'transaction_type_id' => 'nullable|exists:transaction_types,id',
            'amount_tax' => 'nullable|numeric',
            'commission_type' => 'nullable|string|max:50',
            'commission_value' => 'nullable|numeric',
            'commission_amount' => 'nullable|numeric',
            'category_id' => 'nullable|exists:categories,id',
            'active' => 'sometimes|boolean',
            'include_in_balance' => 'sometimes|boolean',
            // Tags
            'tags' => 'nullable|array',
            'tags.*' => 'integer|exists:tags,id',
            // Nested: items and payments
            'items' => 'nullable|array',
            'items.*.item_id' => 'nullable|exists:items,id',
            'items.*.name' => 'nullable|string|max:150',
            'items.*.quantity' => 'nullable|numeric',
            'items.*.amount' => 'required_with:items|numeric',
            'items.*.tax_id' => 'nullable|exists:taxes,id',
            'items.*.rate_id' => 'nullable|exists:rates,id',
            'items.*.description' => 'nullable|string|max:255',
            'items.*.jar_id' => 'nullable|exists:jars,id',
            'items.*.date' => 'nullable|date',
            'items.*.category_id' => 'nullable|exists:categories,id',
            'items.*.item_category_id' => 'nullable|exists:item_categories,id',
            'items.*.user_id' => 'nullable|exists:users,id',
            'items.*.custom_name' => 'nullable|string|max:150',
            'items.*.tags' => 'nullable|array',
            'items.*.tags.*' => 'integer|exists:tags,id',
            'items.*.is_fee' => 'nullable|boolean',
            'items.*.fee_type' => 'nullable|string|max:50',
            // OWF-326: split por categoría del panel "Gasto compartido" — a diferencia de
            // items[], acá el monto de la transacción NO se deriva de la suma, se valida
            // que coincida (ver chequeo más abajo, después de la validación de reglas).
            'shared_categories' => 'nullable|array',
            'shared_categories.*.category_id' => 'required_with:shared_categories|exists:categories,id',
            'shared_categories.*.amount' => 'required_with:shared_categories|numeric|min:0.01',
            'shared_categories.*.jar_id' => 'nullable|exists:jars,id',
            // Payments (siempre requeridos)
            'payments' => 'required|array|min:1',
            'payments.*.account_id' => 'required_with:payments|exists:accounts,id',
            'payments.*.amount' => 'required_with:payments|numeric',
            'payments.*.rate' => 'nullable|numeric',
            'payments.*.is_current' => 'nullable|boolean',
            'payments.*.is_official' => 'nullable|boolean',
            // deprecated: rate_is_official removed in favor of is_official
            'payments.*.current_rate' => 'nullable|boolean',
            // OWF-353: impuesto por fila en "Pago múltiple" — reusa el catálogo `taxes` +
            // `payment_transaction_taxes` (ya existían, nunca conectados al flujo real),
            // mismo patrón que `items.*.tax_id` de arriba.
            'payments.*.tax_id' => 'nullable|exists:taxes,id',
        ], $this->custom_message());
        if ($validator->fails()) {
            $response = [
                'status'  => 'FAILED',
                'code'    => 400,
                'message' => __('Incorrect Params'),
                'data'    => $validator->errors()->getMessages(),
            ];
            return response()->json($response, 400);
        }
        try {
            // Authenticated user (via Sanctum). Required to bind ownership and authorize accounts.
            $user = $request->user();
            if (!$user) {
                return response()->json([
                    'status' => 'FAILED', 'code' => 401,
                    'message' => __('Unauthenticated')
                ], 401);
            }

            $items = $request->input('items', []);
            $payments = $request->input('payments', []);

            // Reglas de cardinalidad por modo (inferido por payments)
            $paymentsCount = is_array($payments) ? count($payments) : 0;
            $hasPos = false; $hasNeg = false;
            foreach ($payments as $pm) {
                $accAmt = isset($pm['amount']) ? (float) $pm['amount'] : 0.0;
                if ($accAmt > 0) $hasPos = true;
                if ($accAmt < 0) $hasNeg = true;
            }
            $isTransferLike = $hasPos && $hasNeg;
            // Transferencia: exactamente 2 payments con signos opuestos
            if ($isTransferLike && $paymentsCount !== 2) {
                return response()->json([
                    'status' => 'FAILED','code' => 422,
                    'message' => __('Transfers must have exactly 2 payments with opposite signs')
                ], 422);
            }
            // Modo simple: 1 payment => se espera 1 item genérico
            // if (!$isTransferLike && $paymentsCount === 1) {
            //     $itemsCount = is_array($items) ? count($items) : 0;
            //     if ($itemsCount !== 1) {
            //         return response()->json([
            //             'status' => 'FAILED','code' => 422,
            //             'message' => __('Simple transactions must contain exactly one item')
            //         ], 422);
            //     }
            // }

            // Authorization: ensure the user can operate on the target account(s)
            $accountsToCheck = [];
            if (!empty($payments)) {
                foreach ($payments as $pm) {
                    if (isset($pm['account_id'])) {
                        $accountsToCheck[] = (int) $pm['account_id'];
                    }
                }
            } elseif ($request->filled('account_id')) {
                $accountsToCheck[] = (int) $request->input('account_id');
            }
            $accountsToCheck = array_values(array_unique(array_filter($accountsToCheck)));
            [$businessId, $ctxError] = $this->resolveBusinessContext($request, $accountsToCheck);
            if ($ctxError) {
                return $ctxError;
            }
            if (!empty($accountsToCheck) && !$businessId && !$user->isAdmin()) {
                $denied = app(\App\Services\AccountAccessService::class)
                    ->deniedOperateAccountIds($user, $accountsToCheck);
                if (!empty($denied)) {
                    return response()->json([
                        'status' => 'FAILED','code' => 403,
                        'message' => __('You do not have permission to operate on one or more accounts'),
                        'data' => ['denied_account_ids' => $denied]
                    ], 403);
                }
            }

            // Derive transaction amount from items if provided.
            // items[].amount is the LINE TOTAL (qty × unit_price already resolved by the client).
            // We do NOT multiply by quantity here — that would double-count.
            $derivedAmount = null;
            if (!empty($items)) {
                $sum = 0.0;
                foreach ($items as $it) {
                    $amt = isset($it['amount']) ? (float) $it['amount'] : 0.0;
                    $sum += $amt;
                }
                $derivedAmount = round($sum, 2);
            }

            // If no items provided, amount is required (transfer suele venir sin items)
            $providedAmount = $request->input('amount');
            if (empty($items) && $providedAmount === null) {
                return response()->json([
                    'status' => 'FAILED',
                    'code' => 422,
                    'message' => __('Amount is required when items are not provided'),
                ], 422);
            }
            // If both provided amount and derived amount exist, they must match (compare absolute to support negative expenses)
            if (!empty($items) && $providedAmount !== null && $derivedAmount !== null) {
                $prov = (float) $providedAmount;
                $absDiff = abs(abs($prov) - $derivedAmount);
                // Allow: absolute equality within tolerance. Additionally, permit items entered with same sign as provided amount.
                // If all item amounts are negative for an expense, derivedAmount came from summing negatives; normalize that scenario.
                $allItemsNegative = collect($items)->every(function($it){ return ((float)($it['amount'] ?? 0)) < 0; });
                if ($allItemsNegative) {
                    // Recompute derived as absolute for comparison
                    $negSum = 0.0; foreach ($items as $it) { $negSum += abs((float)($it['amount'] ?? 0)); }
                    $derivedNormalized = round($negSum, 2);
                    if (abs(abs($prov) - $derivedNormalized) > 0.01) {
                        return response()->json([
                            'status' => 'FAILED', 'code' => 422,
                            'message' => __('Provided amount must equal items total'),
                            'data' => [
                                'provided_amount' => round(abs($prov),2),
                                'items_total' => $derivedNormalized,
                            ],
                        ], 422);
                    }
                } else {
                    if ($absDiff > 0.01) {
                        return response()->json([
                            'status' => 'FAILED',
                            'code' => 422,
                            'message' => __('Provided amount must equal items total'),
                            'data' => [
                                'provided_amount' => round(abs($prov), 2),
                                'items_total' => $derivedAmount,
                            ],
                        ], 422);
                    }
                }
            }

            // OWF-326: "Gasto compartido" — a diferencia de items[] (donde el monto se
            // DERIVA de la suma de líneas), acá el monto de la transacción ya viene fijo
            // (el usuario lo llenó en el campo Monto) y las categorías deben sumar EXACTO
            // ese valor — mismo modelo que la UI ya valida visualmente ("Suma: X / Y").
            $sharedCategories = $request->input('shared_categories', []);
            if (!empty($sharedCategories)) {
                $sharedSum = round(array_sum(array_column($sharedCategories, 'amount')), 2);
                $targetAmount = round(abs((float) ($derivedAmount ?? $providedAmount)), 2);
                if (abs($sharedSum - $targetAmount) > 0.01) {
                    return response()->json([
                        'status'  => 'FAILED', 'code' => 422,
                        'message' => __('La suma de las categorías no coincide con el monto total'),
                        'data'    => ['shared_sum' => $sharedSum, 'target_amount' => $targetAmount],
                    ], 422);
                }
            }

            $data = [
                'name'=> $request->input('name'),
                // Final amount: prefer derived if present, otherwise provided
                'amount'=> $derivedAmount ?? $providedAmount,
                'description'=> $request->input('description'),
                'date'=> $request->input('date'),
                'provider_id'=> $request->input('provider_id'),
                'url_file'=> $request->input('url_file'),
                'rate_id'=> $request->input('rate_id'),
                'transaction_type_id'=> $request->input('transaction_type_id'),
                'amount_tax'=> $request->input('amount_tax'),
                'commission_type'=> $request->input('commission_type'),
                'commission_value'=> $request->input('commission_value'),
                'commission_amount'=> $request->input('commission_amount'),
                'account_id'=> $request->input('account_id'),
                'category_id'=> $request->input('category_id'),
                'user_id'=> $user->id,
                'business_id' => $businessId,
            ];
            if ($request->exists('active')) {
                $data['active'] = $request->boolean('active');
            }

            // If payments are provided, validate that their sum equals the transaction amount using currency conversion
            if (!empty($payments)) {
                $sumUser = 0.0;
                $sumPosUser = 0.0; // sum of positive legs (user currency)
                $sumNegAbsUser = 0.0; // sum of |negative legs| (user currency)
                $hasPos = false; $hasNeg = false;
                $userCurrencyIdsByIdx = [];
                foreach ($payments as $idx => $pm) {
                    $accAmt = isset($pm['amount']) ? (float) $pm['amount'] : 0.0;
                    $accId = isset($pm['account_id']) ? (int)$pm['account_id'] : null;
                    $providedRate = isset($pm['rate']) && $pm['rate'] !== null ? (float)$pm['rate'] : null;
                    // Normalize boolean-ish flags coming as strings or numbers
                    $markCurrent = array_key_exists('is_current', $pm)
                        ? $this->toBoolOrNull($pm['is_current'])
                        : (array_key_exists('current_rate', $pm) ? $this->toBoolOrNull($pm['current_rate']) : null);
                    $markOfficial = array_key_exists('is_official', $pm) ? $this->toBoolOrNull($pm['is_official']) : null;
                    $tmpUserCurrencyId = null;
                    $rate = $this->resolveUserCurrencyRate((int)$user->id, (int)$accId, $providedRate, $markCurrent, $markOfficial, $tmpUserCurrencyId);
                    if ($tmpUserCurrencyId) { $userCurrencyIdsByIdx[$idx] = (int)$tmpUserCurrencyId; }
                    if ($rate === 0.0) {
                        return response()->json([
                            'status' => 'FAILED','code' => 422,
                            'message' => __('Rate cannot be zero in payments')
                        ], 422);
                    }
                    $userAmt = $accAmt / $rate; // convert to user currency
                    $sumUser += $userAmt;
                    if ($accAmt > 0) { $hasPos = true; $sumPosUser += $userAmt; }
                    if ($accAmt < 0) { $hasNeg = true; $sumNegAbsUser += abs($userAmt); }
                }
                $sumUser = round($sumUser, 2);
                $sumPosUser = round($sumPosUser, 2);
                $sumNegAbsUser = round($sumNegAbsUser, 2);
                $finalAmount = isset($data['amount']) ? round((float) $data['amount'], 2) : 0.0;

                if ($hasPos && $hasNeg) {
                    // Transfer-like: no strict validation on leg equality/opposition or matching amount.
                } else {
                    // Non-transfer validation:
                    // 1. Check for a direct match first. This is the most common case for a simple expense
                    //    where the payment amount is identical to the transaction amount. If they match,
                    //    we can bypass the currency conversion check.
                    $directMatch = false;
                    if (count($payments) === 1) {
                        $paymentAmount = round((float)($payments[0]['amount'] ?? 0.0), 2);
                        if (abs(abs($paymentAmount) - abs($finalAmount)) <= 0.01) {
                            $directMatch = true;
                        }
                    }

                    // 2. If it's not a direct match, it implies a currency conversion is intended or
                    //    there are multiple payments. In this case, the converted sum must match.
                    if (!$directMatch) {
                        $absMatches = abs(abs($sumUser) - abs($finalAmount)) <= 0.01;
                        if (!$absMatches) {
                            return response()->json([
                                'status' => 'FAILED', 'code' => 422,
                                'message' => __('Payments total (after conversion) must equal transaction amount'),
                                'data' => [
                                    'amount' => $finalAmount,
                                    'payments_sum_user' => $sumUser,
                                ],
                            ], 422);
                        }
                    }
                }
            }

            DB::beginTransaction();
            if ($request->has('include_in_balance')) {
                $data['include_in_balance'] = $request->boolean('include_in_balance');
            } else {
                // Por defecto incluir en balance si no se especifica
                $data['include_in_balance'] = true;
            }
            $transaction= $this->transactionRepo->store($data);

            // Sync transaction-level tags
            $transaction->tags()->sync($request->input('tags', []));

                $transaction->load(['provider','rate','user','account','transactionType','category','itemTransactions','paymentTransactions.account','paymentTransactions.userCurrency','paymentTransactions.rate','tags']);
            foreach ($items as $it) {
                // applies_to validation for item taxes
                if (!empty($it['tax_id'])) {
                    $tax = Tax::find($it['tax_id']);
                    if (!$tax || !in_array($tax->applies_to ?? 'item', ['item','both'], true)) {
                        DB::rollBack();
                        return response()->json([
                            'status' => 'FAILED','code' => 422,
                            'message' => __('Selected tax does not apply to items')
                        ], 422);
                    }
                }
                $payload = [
                    'transaction_id' => $transaction->id,
                    'item_id' => $it['item_id'] ?? null,
                    'quantity' => $it['quantity'] ?? 1,
                    'name' => $it['name'] ?? null,
                    'amount' => $it['amount'] ?? 0,
                    'tax_id' => $it['tax_id'] ?? null,
                    'rate_id' => $it['rate_id'] ?? null,
                    'description' => $it['description'] ?? null,
                    'jar_id' => $it['jar_id'] ?? null,
                    'date' => $it['date'] ?? $transaction->date,
                    // Backward-compat: keep legacy category_id, but prefer new item_category_id for ItemCategory linkage
                    'category_id' => $it['category_id'] ?? $request->input('category_id') ?? null,
                    'item_category_id' => $it['item_category_id'] ?? null,
                    'user_id' => $it['user_id'] ?? $transaction->user_id,
                    'custom_name' => $it['custom_name'] ?? null,
                    'is_fee' => $it['is_fee'] ?? false,
                    'fee_type' => $it['fee_type'] ?? null,
                    'active' => 1,
                ];
                $itemTransaction = ItemTransaction::create($payload);
                // Sync item-level tags
                if (!empty($it['tags'])) {
                    $itemTransaction->tags()->sync($it['tags']);
                }
            }

            // OWF-326: crear las filas del split por categoría de "Gasto compartido" —
            // jar_id ya viene resuelto desde el frontend (jarForCategory()), igual que Items.
            foreach ($sharedCategories as $sc) {
                SharedTransactionCategory::create([
                    'transaction_id' => $transaction->id,
                    'category_id'    => $sc['category_id'],
                    'amount'         => $sc['amount'],
                    'jar_id'         => $sc['jar_id'] ?? null,
                ]);
            }

            // Create Payment Transactions
            foreach ($payments as $idx => $pm) {
                // OWF-353: impuesto por fila en "Pago múltiple" (p.ej. IGTF) — validado
                // antes de crear nada, mismo criterio applies_to que items.
                $paymentTax = null;
                if (!empty($pm['tax_id'])) {
                    $paymentTax = Tax::find($pm['tax_id']);
                    if (!$paymentTax || !in_array($paymentTax->applies_to ?? 'payment', ['payment', 'both'], true)) {
                        DB::rollBack();
                        return response()->json([
                            'status' => 'FAILED', 'code' => 422,
                            'message' => __('Selected tax does not apply to payments'),
                        ], 422);
                    }
                }
                $payload = [
                    'transaction_id' => $transaction->id,
                    'account_id' => $pm['account_id'],
                    'user_currency_id' => $userCurrencyIdsByIdx[$idx] ?? null,
                    'amount' => $pm['amount'],
                    'active' => 1,
                ];
                $paymentTransaction = PaymentTransaction::create($payload);
                // amount ya viene con el impuesto horneado (mismo criterio que items) —
                // se reconstruye el desglose reversando la fórmula base×(1+percent/100).
                if ($paymentTax) {
                    $finalAmount = (float) $pm['amount'];
                    $percent = (float) $paymentTax->percent;
                    $base = $percent > 0 ? $finalAmount / (1 + $percent / 100) : $finalAmount;
                    PaymentTransactionTax::create([
                        'payment_transaction_id' => $paymentTransaction->id,
                        'tax_id' => $paymentTax->id,
                        'amount' => round(abs($finalAmount) - abs($base), 2),
                        'percent' => $percent,
                        'active' => 1,
                    ]);
                }
            }

            // Reload with relations (including account inside payment transactions)
            $transaction->load(['provider','rate','user','account','transactionType','category','itemTransactions','paymentTransactions.account','paymentTransactions.userCurrency','paymentTransactions.rate','tags']);
            DB::commit();

            try {
                app(\App\Services\AI\AiUserContextService::class)->forgetForTransaction($transaction);
            } catch (\Throwable $e) { Log::error($e); }

            // Recalcular y persistir balances de todas las cuentas afectadas por los payments
            $balancesAfter = [];
            try {
                $repo = app(\App\Models\Repositories\AccountRepo::class);
                $accountIds = collect($transaction->paymentTransactions)->pluck('account_id')->filter()->unique()->values()->all();
                foreach ($accountIds as $accId) {
                    $balancesAfter[$accId] = $repo->recalcAndStoreFromInitialByType((int)$accId);
                }
                // Compat: si existe account_id principal, calcular también (aunque no se use para balance si viene null)
                if ($transaction->account_id) {
                    $balancesAfter[$transaction->account_id] = $repo->recalcAndStoreFromInitialByType((int)$transaction->account_id);
                }
            } catch (\Throwable $e) {
                Log::error($e);
            }

            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Transaction saved correctly'),
                'data'    => $transaction,
                'meta'    => [
                    // Mantener compat si el cliente esperaba un único balance de cuenta principal
                    'account_balance_after' => isset($balancesAfter[$transaction->account_id ?? 0]) ? $balancesAfter[$transaction->account_id] : null,
                    // Nuevo: balances calculados para todas las cuentas afectadas por los pagos
                    'account_balances_after' => $balancesAfter,
                    // Simplified flow: omit detailed rates_used meta
                ],
            ];
            return response()->json($response, 200);
        } catch (\Exception $ex) {
            DB::rollBack();
            Log::error($ex);
            $response = [
                'status'  => 'FAILED',
                'code'    => 500,
                'message' => __('An error has occurred') . '.',
            ];
            return response()->json($response, 500);
        }
    }
    /**
     * @group Transaction
     * Put
     *
     * update
     * @urlParam id integer required The ID of the transaction. Example: 1
     */
    public function update(Request $request, $id) {
        $transaction = $this->transactionRepo->find($id);
        if (isset($transaction->id)) {
            // Empresa: owner/accountant. Personal: creador, admin o is_owner/manage de la cuenta.
            if ($request->user()->cannot('update', $transaction)) {
                return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
            }
            // OWF-370: no se puede mover un movimiento a cuentas de otro contexto contable
            $updAccountIds = array_values(array_unique(array_filter(array_map(
                fn($pm) => (int) ($pm['account_id'] ?? 0), (array) $request->input('payments', [])
            ))));
            if (!empty($updAccountIds)) {
                [$ctxBusinessId, $ctxError] = $this->resolveBusinessContext($request, $updAccountIds);
                if ($ctxError) {
                    return $ctxError;
                }
                if ((int) $ctxBusinessId !== (int) $transaction->business_id) {
                    return response()->json([
                        'status' => 'FAILED', 'code' => 422,
                        'message' => __('No se puede mover un movimiento entre contabilidades distintas'),
                    ], 422);
                }
                if (!$transaction->business_id && !$request->user()->isAdmin()) {
                    $denied = app(\App\Services\AccountAccessService::class)
                        ->deniedOperateAccountIds($request->user(), $updAccountIds);
                    if (!empty($denied)) {
                        return response()->json([
                            'status' => 'FAILED','code' => 403,
                            'message' => __('You do not have permission to operate on one or more accounts'),
                            'data' => ['denied_account_ids' => $denied]
                        ], 403);
                    }
                }
            }
            // Validación condicional en update: sólo valida lo que venga en el payload
            $validator = Validator::make($request->all(), [
                'name' => 'sometimes|string|max:100',
                'amount' => 'sometimes|numeric',
                'description' => 'sometimes|string|max:255',
                'date' => 'sometimes|date',
                'provider_id' => 'sometimes|present|nullable|exists:providers,id',
                'url_file' => 'sometimes|nullable|string',
                'rate_id' => 'sometimes|nullable|integer',
                'transaction_type_id' => 'sometimes|nullable|exists:transaction_types,id',
                'amount_tax' => 'sometimes|nullable|numeric',
                'commission_type' => 'sometimes|nullable|string|max:50',
                'commission_value' => 'sometimes|nullable|numeric',
                'commission_amount' => 'sometimes|nullable|numeric',
                'category_id' => 'sometimes|nullable|exists:categories,id',
                'active' => 'sometimes|boolean',
                'include_in_balance' => 'sometimes|boolean',
                // tags
                'tags' => 'nullable|array',
                'tags.*' => 'integer|exists:tags,id',
                // items
                'items' => 'sometimes|array',
                'items.*.item_id' => 'nullable|exists:items,id',
                'items.*.name' => 'nullable|string|max:150',
                'items.*.quantity' => 'nullable|numeric',
                'items.*.amount' => 'required_with:items|numeric',
                'items.*.tax_id' => 'nullable|exists:taxes,id',
                'items.*.rate_id' => 'nullable|exists:rates,id',
                'items.*.description' => 'nullable|string|max:255',
                'items.*.jar_id' => 'nullable|exists:jars,id',
                'items.*.date' => 'nullable|date',
                'items.*.category_id' => 'nullable|exists:categories,id',
                'items.*.item_category_id' => 'nullable|exists:item_categories,id',
                'items.*.user_id' => 'nullable|exists:users,id',
                'items.*.custom_name' => 'nullable|string|max:150',
                'items.*.tags' => 'nullable|array',
                'items.*.tags.*' => 'integer|exists:tags,id',
                'items.*.is_fee' => 'nullable|boolean',
                'items.*.fee_type' => 'nullable|string|max:50',
                // OWF-342: shared_categories nunca se validaba/procesaba en update() — solo
                // en store(). Editar una transacción de "Gasto compartido" no sincronizaba
                // los cambios del split, aunque el frontend ya hidratara el panel (OWF-342).
                'shared_categories' => 'nullable|array',
                'shared_categories.*.category_id' => 'required_with:shared_categories|exists:categories,id',
                'shared_categories.*.amount' => 'required_with:shared_categories|numeric|min:0.01',
                'shared_categories.*.jar_id' => 'nullable|exists:jars,id',
                // payments
                'payments' => 'sometimes|array|min:1',
                'payments.*.account_id' => 'required_with:payments|exists:accounts,id',
                'payments.*.amount' => 'required_with:payments|numeric',
                'payments.*.rate' => 'nullable|numeric',
                'payments.*.is_current' => 'nullable|boolean',
                'payments.*.is_official' => 'nullable|boolean',
                // deprecated: rate_is_official removed in favor of is_official
                'payments.*.current_rate' => 'nullable|boolean',
                'payments.*.tax_id' => 'nullable|exists:taxes,id',
            ], $this->custom_message());
            if ($validator->fails()) {
                return response()->json([
                    'status' => 'FAILED', 'code' => 400,
                    'message' => __('Incorrect Params'),
                    'data' => $validator->errors()->getMessages(),
                ], 400);
            }

            // Reglas cardinalidad en update si vienen pagos
            $itemsUpd = $request->input('items', null);
            $paymentsUpd = $request->input('payments', null);
            if (is_array($paymentsUpd)) {
                $paymentsCount = count($paymentsUpd);
                $hasPos = false; $hasNeg = false;
                foreach ($paymentsUpd as $pm) {
                    $amt = (float)($pm['amount'] ?? 0);
                    if ($amt > 0) $hasPos = true;
                    if ($amt < 0) $hasNeg = true;
                }
                $isTransferLike = $hasPos && $hasNeg;
                if ($isTransferLike && $paymentsCount !== 2) {
                    return response()->json([
                        'status' => 'FAILED','code' => 422,
                        'message' => __('Transfers must have exactly 2 payments with opposite signs')
                    ], 422);
                }
                // if (!$isTransferLike && $paymentsCount === 1 && is_array($itemsUpd)) {
                //     if (count($itemsUpd) !== 1) {
                //         return response()->json([
                //             'status' => 'FAILED','code' => 422,
                //             'message' => __('Simple transactions must contain exactly one item')
                //         ], 422);
                //     }
                // }
            }

            // Consistencia de montos en update sólo si vienen ambos en el payload
            $providedAmount = $request->has('amount') ? (float)$request->input('amount') : null;
            if (is_array($itemsUpd) && $providedAmount !== null) {
                $sum = 0.0; $allNeg = true; $anyNeg = false;
                foreach ($itemsUpd as $it) {
                    $q = isset($it['quantity']) ? (float)$it['quantity'] : 1.0;
                    $a = isset($it['amount']) ? (float)$it['amount'] : 0.0;
                    $sum += ($a * $q);
                    if ($a >= 0) $allNeg = false; if ($a < 0) $anyNeg = true;
                }
                $itemsTotal = round($sum,2);
                $diff = abs(abs($providedAmount) - ($allNeg? abs($itemsTotal): $itemsTotal));
                if ($diff > 0.01) {
                    return response()->json([
                        'status' => 'FAILED','code' => 422,
                        'message' => __('Provided amount must equal items total'),
                        'data' => [
                            'provided_amount' => round(abs($providedAmount),2),
                            'items_total' => $allNeg? abs($itemsTotal): $itemsTotal,
                        ],
                    ], 422);
                }
            }

            $sharedCategoriesUpd = $request->input('shared_categories', null);
            if (is_array($sharedCategoriesUpd) && !empty($sharedCategoriesUpd) && $providedAmount !== null) {
                $sharedSum = round(array_sum(array_column($sharedCategoriesUpd, 'amount')), 2);
                $targetAmount = round(abs($providedAmount), 2);
                if (abs($sharedSum - $targetAmount) > 0.01) {
                    return response()->json([
                        'status'  => 'FAILED', 'code' => 422,
                        'message' => __('La suma de las categorías no coincide con el monto total'),
                        'data'    => ['shared_sum' => $sharedSum, 'target_amount' => $targetAmount],
                    ], 422);
                }
            }

            if (is_array($paymentsUpd) && $providedAmount !== null) {
                $sumUser = 0.0; $sumPosUser = 0.0; $sumNegAbsUser = 0.0; $hasPos=false; $hasNeg=false;
                $userCurrencyIdsByIdx = [];
                foreach ($paymentsUpd as $idx => $pm) {
                    $accAmt = (float)($pm['amount'] ?? 0.0);
                    $accId = isset($pm['account_id']) ? (int)$pm['account_id'] : null;
                    $providedRate = isset($pm['rate']) && $pm['rate'] !== null ? (float)$pm['rate'] : null;
                    $markCurrent = array_key_exists('is_current', $pm)
                        ? $this->toBoolOrNull($pm['is_current'])
                        : (array_key_exists('current_rate', $pm) ? $this->toBoolOrNull($pm['current_rate']) : null);
                    $markOfficial = array_key_exists('is_official', $pm) ? $this->toBoolOrNull($pm['is_official']) : null;
                    $tmpUserCurrencyId = null;
                    $rate = $this->resolveUserCurrencyRate((int)($request->user()->id ?? $transaction->user_id), (int)$accId, $providedRate, $markCurrent, $markOfficial, $tmpUserCurrencyId);
                    if ($tmpUserCurrencyId) { $userCurrencyIdsByIdx[$idx] = (int)$tmpUserCurrencyId; }
                    if ($rate === 0.0) {
                        return response()->json([
                            'status' => 'FAILED','code' => 422,
                            'message' => __('Rate cannot be zero in payments')
                        ], 422);
                    }
                    $userAmt = ($accAmt / $rate);
                    $sumUser += $userAmt;
                    if ($accAmt > 0) { $hasPos = true; $sumPosUser += $userAmt; }
                    if ($accAmt < 0) { $hasNeg = true; $sumNegAbsUser += abs($userAmt); }
                }
                $sumUser = round($sumUser,2);
                $sumPosUser = round($sumPosUser,2);
                $sumNegAbsUser = round($sumNegAbsUser,2);
                $providedAmount = round($providedAmount,2);
                if ($hasPos && $hasNeg) {
                    // Transfer-like: no strict validation on leg equality/opposition or matching amount.
                } else {
                    // Non-transfer validation:
                    // 1. Check for a direct match first.
                    $directMatch = false;
                    if (count($paymentsUpd) === 1) {
                        $paymentAmount = round((float)($paymentsUpd[0]['amount'] ?? 0.0), 2);
                        if (abs(abs($paymentAmount) - abs($providedAmount)) <= 0.01) {
                            $directMatch = true;
                        }
                    }

                    // 2. If not a direct match, validate with currency conversion.
                    if (!$directMatch) {
                        $absMatches = abs(abs($sumUser) - abs($providedAmount)) <= 0.01;
                        if (!$absMatches) {
                            return response()->json([
                                'status' => 'FAILED','code' => 422,
                                'message' => __('Payments total (after conversion) must equal transaction amount'),
                                'data' => [
                                    'amount' => $providedAmount,
                                    'payments_sum_user' => $sumUser,
                                ],
                            ], 422);
                        }
                    }
                }
            }
            $data= array();
            // Capturar el estado original y pagos originales para afectaciones
            $original = $transaction->replicate();
            $originalPaymentAccountIds = $transaction->paymentTransactions()->pluck('account_id')->map(fn($v) => (int)$v)->all();
            if ($request->has('name')) { $data['name'] = $request->input('name'); }
            if ($request->has('amount')) { $data['amount'] = $request->input('amount'); }
            if ($request->has('description')) { $data['description'] = $request->input('description'); }
            if ($request->has('date')) { $data['date'] = $request->input('date'); }
            if ($request->has('provider_id')) { $data['provider_id'] = $request->input('provider_id'); }
            if ($request->has('url_file')) { $data['url_file'] = $request->input('url_file'); }
            if ($request->has('rate_id')) { $data['rate_id'] = $request->input('rate_id'); }
            if ($request->has('transaction_type_id')) { $data['transaction_type_id'] = $request->input('transaction_type_id'); }
            if ($request->has('amount_tax')) { $data['amount_tax'] = $request->input('amount_tax'); }
            if ($request->has('commission_type')) { $data['commission_type'] = $request->input('commission_type'); }
            if ($request->has('commission_value')) { $data['commission_value'] = $request->input('commission_value'); }
            if ($request->has('commission_amount')) { $data['commission_amount'] = $request->input('commission_amount'); }
            if ($request->has('account_id')) { $data['account_id'] = $request->input('account_id'); }
            if ($request->has('category_id')) { $data['category_id'] = $request->input('category_id'); }
            if ($request->exists('active')) { $data['active'] = $request->boolean('active'); }
            if ($request->exists('include_in_balance')) { $data['include_in_balance'] = $request->boolean('include_in_balance'); }
            DB::beginTransaction();
            $transaction = $this->transactionRepo->update($transaction, $data);

            // Sync transaction-level tags if provided
            if ($request->has('tags')) {
                $transaction->tags()->sync($request->input('tags', []));
            }

            // Si vienen items en el payload, reescribir el conjunto de itemTransactions (estrategia replace)
            if (is_array($itemsUpd)) {
                // Soft delete existentes y recrear
                ItemTransaction::where('transaction_id', $transaction->id)->delete();
                foreach ($itemsUpd as $it) {
                    // applies_to validation for item taxes
                    if (!empty($it['tax_id'])) {
                        $tax = Tax::find($it['tax_id']);
                        if (!$tax || !in_array($tax->applies_to ?? 'item', ['item','both'], true)) {
                            DB::rollBack();
                            return response()->json([
                                'status' => 'FAILED','code' => 422,
                                'message' => __('Selected tax does not apply to items')
                            ], 422);
                        }
                    }
                    $itemTransaction = ItemTransaction::create([
                        'transaction_id' => $transaction->id,
                        'item_id' => $it['item_id'] ?? null,
                        'quantity' => $it['quantity'] ?? 1,
                        'name' => $it['name'] ?? null,
                        'amount' => $it['amount'] ?? 0,
                        'tax_id' => $it['tax_id'] ?? null,
                        'rate_id' => $it['rate_id'] ?? null,
                        'description' => $it['description'] ?? null,
                        'jar_id' => $it['jar_id'] ?? null,
                        'date' => $it['date'] ?? $transaction->date,
                        'category_id' => $it['category_id'] ?? $request->input('category_id') ?? null,
                        'item_category_id' => $it['item_category_id'] ?? null,
                        'user_id' => $it['user_id'] ?? $transaction->user_id,
                        'custom_name' => $it['custom_name'] ?? null,
                        'is_fee' => $it['is_fee'] ?? false,
                        'fee_type' => $it['fee_type'] ?? null,
                        'active' => 1,
                    ]);
                    // Sync item-level tags
                    if (!empty($it['tags'])) {
                        $itemTransaction->tags()->sync($it['tags']);
                    }
                }
            }

            // Si vienen shared_categories en el payload, reescribir el split (estrategia
            // replace, mismo patrón que items arriba).
            if (is_array($sharedCategoriesUpd)) {
                SharedTransactionCategory::where('transaction_id', $transaction->id)->delete();
                foreach ($sharedCategoriesUpd as $sc) {
                    SharedTransactionCategory::create([
                        'transaction_id' => $transaction->id,
                        'category_id'    => $sc['category_id'],
                        'amount'         => $sc['amount'],
                        'jar_id'         => $sc['jar_id'] ?? null,
                    ]);
                }
            }

            // Si vienen payments en el payload, reemplazar el conjunto de PaymentTransactions
            $newPaymentAccountIds = [];
            if (is_array($paymentsUpd)) {
                // OWF-353: limpiar el desglose de impuestos de los payments viejos antes de
                // borrarlos (payment_transaction_taxes no cascadea solo con soft-deletes).
                $oldPaymentIds = PaymentTransaction::where('transaction_id', $transaction->id)->pluck('id');
                if ($oldPaymentIds->isNotEmpty()) {
                    PaymentTransactionTax::whereIn('payment_transaction_id', $oldPaymentIds)->delete();
                }
                PaymentTransaction::where('transaction_id', $transaction->id)->delete();
                foreach ($paymentsUpd as $idx => $pm) {
                    $accId = isset($pm['account_id']) ? (int)$pm['account_id'] : null;
                    $amt = isset($pm['amount']) ? (float)$pm['amount'] : 0.0;
                    if ($accId) { $newPaymentAccountIds[] = $accId; }
                    $paymentTax = null;
                    if (!empty($pm['tax_id'])) {
                        $paymentTax = Tax::find($pm['tax_id']);
                        if (!$paymentTax || !in_array($paymentTax->applies_to ?? 'payment', ['payment', 'both'], true)) {
                            DB::rollBack();
                            return response()->json([
                                'status' => 'FAILED', 'code' => 422,
                                'message' => __('Selected tax does not apply to payments'),
                            ], 422);
                        }
                    }
                    $newPayment = PaymentTransaction::create([
                        'transaction_id' => $transaction->id,
                        'account_id' => $accId,
                        'user_currency_id' => $userCurrencyIdsByIdx[$idx] ?? null,
                        'amount' => $amt,
                        'active' => 1,
                    ]);
                    if ($paymentTax) {
                        $percent = (float) $paymentTax->percent;
                        $base = $percent > 0 ? $amt / (1 + $percent / 100) : $amt;
                        PaymentTransactionTax::create([
                            'payment_transaction_id' => $newPayment->id,
                            'tax_id' => $paymentTax->id,
                            'amount' => round(abs($amt) - abs($base), 2),
                            'percent' => $percent,
                            'active' => 1,
                        ]);
                    }
                }
            }

            // Auto-sync: if amount changed and no explicit payments provided, and this is a simple transaction
            // with exactly one payment, update that payment amount to match the transaction amount.
            if ($request->has('amount') && !$request->has('payments')) {
                try {
                    $paymentsCount = PaymentTransaction::where('transaction_id', $transaction->id)->count();
                    if ($paymentsCount === 1) {
                        $pt = PaymentTransaction::where('transaction_id', $transaction->id)->first();
                        if ($pt) {
                            $pt->amount = (float) $transaction->amount;
                            $pt->save();
                        }
                    }
                } catch (\Throwable $e) {
                    Log::error($e);
                }
            }

            // Recargar relaciones y confirmar cambios
            $transaction->load(['provider','rate','user','account','transactionType','category','itemTransactions','paymentTransactions.account','paymentTransactions.userCurrency','paymentTransactions.rate','tags']);
            DB::commit();

            // Recalcular balances afectados y retornarlos
            $balancesAfter = [];
            try {
                $repo = app(\App\Models\Repositories\AccountRepo::class);
                // Afectadas: cuentas de pagos originales y nuevas (si se enviaron payments)
                $impacted = array_unique(array_map('intval', array_merge($originalPaymentAccountIds, $newPaymentAccountIds)));
                foreach ($impacted as $accId) {
                    if ($accId) {
                        $balancesAfter[$accId] = $repo->recalcAndStoreFromInitialByType($accId);
                    }
                }
                // Compat: incluir cuenta principal si existe
                if ($transaction->account_id) {
                    $balancesAfter[$transaction->account_id] = $repo->recalcAndStoreFromInitialByType((int)$transaction->account_id);
                }
            } catch (\Throwable $e) {
                Log::error($e);
            }
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Transaction updated'),
                'data'    => $transaction,
                'meta'    => [
                    'account_balances_after' => $balancesAfter,
                ],
            ];
            return response()->json($response, 200);
        }
        $response = [
            'status'  => 'FAILED',
            'code'    => 500,
            'message' => __('Transaction dont exists') . '.',
        ];
        return response()->json($response, 500);
    }
    /**
     * @group Transaction
     * Delete
     * @urlParam id integer required The ID of the transaction. Example: 1
     *
     * delete
     */
    public function delete(Request $request, $id) {
        try {
            if ($this->transactionRepo->find($id)) {
                $transaction = $this->transactionRepo->find($id);
                if ($request->user()->cannot('delete', $transaction)) {
                    return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
                }
                $accountId = $transaction->account_id;
                $this->transactionRepo->delete($transaction, ['active' => 0]);
                $transaction->delete();

                // Recalcular balance de la cuenta afectada tras eliminar
                $balanceAfter = null;
                if ($accountId) {
                    try { $balanceAfter = app(\App\Models\Repositories\AccountRepo::class)->recalcAndStoreFromInitialByType($accountId); } catch (\Throwable $e) { Log::error($e); }
                }
                $response = [
                    'status'  => 'OK',
                    'code'    => 200,
                    'message' => __('Transaction Deleted Successfully'),
                    'data'    => true,
                    'meta'    => [
                        'account_balance_after' => $balanceAfter,
                    ],
                ];
                return response()->json($response, 200);
            }
            else {
                $response = [
                    'status'  => 'OK',
                    'code'    => 404,
                    'message' => __('Transaction not Found'),
                ];
                return response()->json($response, 200);
            }

        } catch (\Exception $ex) {
            Log::error($ex);
            $response = [
                'status'  => 'FAILED',
                'code'    => 500,
                'message' => __('An error has occurred') . '.',
            ];
            return response()->json($response, 500);
        }
    }
/**
     * @group Transaction
     * Patch
     * @urlParam id integer required The ID of the transaction. Example: 1
     *
     * change_status
     */
    public function change_status(Request $request, $id) {

        $transaction = $this->transactionRepo->find($id);
        if (isset($transaction->active)) {
            if ($request->user()->cannot('update', $transaction)) {
                return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
            }
            if($transaction->active == 0){
                $data = ['active' => 1];
            }else{
                $data = ['active' => 0];
            }
            $transaction = $this->transactionRepo->update($transaction, $data);

            // Recalcular balance de la cuenta impactada
            $balanceAfter = null;
            if ($transaction->account_id) {
                try { $balanceAfter = app(\App\Models\Repositories\AccountRepo::class)->recalcAndStoreFromInitialByType($transaction->account_id); } catch (\Throwable $e) { Log::error($e); }
            }
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Status Transaction updated'),
                'data'    => $transaction,
                'meta'    => [
                    'account_balance_after' => $balanceAfter,
                ],
            ];
            return response()->json($response, 200);
        }
        $response = [
            'status'  => 'FAILED',
            'code'    => 500,
            'message' => __('Transaction does not exist') . '.',
        ];
        return response()->json($response, 500);
    }
    /**
     * @group Transaction
     * Get
     *
     * withTrashed
     */
    public function withTrashed(Request $request) {
        try {
            // Determine sorting parameters
            $sortBy = $request->query('sort_by', 'date');
            $descending = filter_var($request->query('descending', 'false'), FILTER_VALIDATE_BOOLEAN);
            $transaction = $this->transactionRepo->withTrashed($sortBy, $descending, $request->user());
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Data Obtained Correctly'),
                'data'    => $transaction,
            ];
            return response()->json($response, 200);
        } catch (\Exception $ex) {
            Log::error($ex);
            $response = [
                'status'  => 'FAILED',
                'code'    => 500,
                'message' => __('An error has occurred') . '.',
            ];
            return response()->json($response, 500);
        }
    }
    public function custom_message() {

        return [
            'name.required'=> __('The name is required'),
            'amount.required'=> __('The amount is required'),
            'date.required'=> __('The date is required'),
        ];
    }

    /**
     * Normalize mixed input into boolean or null.
     * Accepts true/false, 1/0, "1"/"0", "true"/"false", "yes"/"no", "on"/"off".
     */
    private function toBoolOrNull($val): ?bool
    {
        if ($val === null) return null;
        if (is_bool($val)) return $val;
        if (is_int($val)) return $val === 1;
        if (is_float($val)) return ((int)$val) === 1;
        if (is_string($val)) {
            $v = strtolower(trim($val));
            if (in_array($v, ['1','true','yes','on'], true)) return true;
            if (in_array($v, ['0','false','no','off',''], true)) return false;
        }
        return null;
    }

    /**
     * Resolve effective rate for a payment from provided value or user's current rate for the account's currency.
     * Also persists/associates the provided rate with the user/currency and optionally marks it as current.
     */
    private function resolveUserCurrencyRate(int $userId, int $accountId, ?float $providedRate, ?bool $markCurrent, ?bool $markOfficial = null, ?int &$outUserCurrencyId = null): float
    {
        $account = $accountId ? Account::find($accountId) : null;
        if (!$account || !$account->currency_id) {
            return (float) ($providedRate ?? 1.0);
        }
        $currencyId = (int) $account->currency_id;

        if ($providedRate !== null) {
            // Ensure association exists for this exact rate
            $record = UserCurrency::firstOrCreate(
                [
                    'user_id' => $userId,
                    'currency_id' => $currencyId,
                    'current_rate' => $providedRate,
                ],
                [
                    'is_current' => false,
                    'is_official' => false,
                ]
            );
            // Current policy: keep a single current per (user,currency) if explicitly requested
            if ($markCurrent === true) {
                UserCurrency::where('user_id', $userId)
                    ->where('currency_id', $currencyId)
                    ->update(['is_current' => false]);
                $record->is_current = true;
            } elseif ($markCurrent === false) {
                $record->is_current = false;
            }
            // Official policy: historical marker; do not demote previous
            if ($markOfficial === true) {
                $record->is_official = true;
                if (empty($record->official_at)) { $record->official_at = now(); }
            } elseif ($markOfficial === false) {
                $record->is_official = false;
            }
            $record->save();
            if ($outUserCurrencyId !== null || $outUserCurrencyId === null) { $outUserCurrencyId = (int)$record->id; }
            return (float) $providedRate;
        }

        // No provided rate: try user's current (prefer official)
        $current = UserCurrency::where('user_id', $userId)
            ->where('currency_id', $currencyId)
            ->where('is_current', true)
            ->where('is_official', true)
            ->orderByDesc('updated_at')
            ->first();
        if (!$current) {
            $current = UserCurrency::where('user_id', $userId)
                ->where('currency_id', $currencyId)
                ->where('is_current', true)
                ->orderByDesc('updated_at')
                ->first();
        }
        if ($current && $current->current_rate && (float)$current->current_rate > 0) {
            return (float) $current->current_rate;
        }

        // No explicit rate and no user current rate: fall back to the most recent
        // scheduled official rate for this currency (see BcvRateFetcher/bcv:fetch-rate).
        $official = OfficialRate::where('currency_id', $currencyId)
            ->orderByDesc('fetched_at')
            ->first();
        if ($official && (float) $official->rate > 0) {
            return (float) $official->rate;
        }

        return 1.0; // fallback
    }

    /**
     * @group Transaction
     * Post
     *
     * Bulk save transactions
     * @bodyParam mode string optional The mode of input: table|excel|text. Example: table
     * @bodyParam dry_run boolean optional If true, validate only without persisting. Example: false
     * @bodyParam rows array required Array of transaction objects to create
     */
    public function bulkSave(Request $request)
    {
        try {
            // Basic validation
            $validator = Validator::make($request->all(), [
                'mode' => 'nullable|in:table,excel,text',
                'dry_run' => 'nullable|boolean',
                'rows' => 'required|array|min:1',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => 'FAILED',
                    'code' => 400,
                    'message' => __('Incorrect Params'),
                    'data' => $validator->errors()->getMessages(),
                ], 400);
            }

            $user = $request->user();
            if (!$user) {
                return response()->json([
                    'status' => 'FAILED',
                    'code' => 401,
                    'message' => __('Unauthenticated'),
                ], 401);
            }

            $rows = $request->input('rows', []);
            $dryRun = $request->boolean('dry_run', false);

            // Process bulk via service
            $bulkService = app(TransactionBulkService::class);
            $result = $bulkService->processBulk($rows, $user, $dryRun);

            $statusCode = $result['failed'] > 0 && $result['created'] === 0 ? 422 : 200;
            $status = $result['failed'] > 0 && $result['created'] === 0 ? 'FAILED' : 'OK';
            $message = $dryRun
                ? __('Bulk validation completed')
                : __('Bulk processed');

            return response()->json([
                'status' => $status,
                'code' => $statusCode,
                'message' => $message,
                'data' => $result,
            ], $statusCode);

        } catch (\Exception $ex) {
            Log::error('Bulk transaction error', ['error' => $ex->getMessage()]);
            return response()->json([
                'status' => 'FAILED',
                'code' => 500,
                'message' => __('An error has occurred'),
            ], 500);
        }
    }
}
