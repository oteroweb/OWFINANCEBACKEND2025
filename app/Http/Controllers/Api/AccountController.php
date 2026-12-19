<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Repositories\AccountRepo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Log;
use App\Models\Entities\AccountFolder;
use App\Models\Entities\Business;
use Illuminate\Support\Facades\DB;

class AccountController extends Controller
{
    private $accountRepo;

    public function __construct(AccountRepo $accountRepo)
    {
        $this->accountRepo = $accountRepo;
    }

    /**
     * OWF-370: si viene business_id, el usuario debe ser miembro activo de esa empresa.
     * Devuelve la respuesta 403 a retornar, o null si el contexto es personal / válido.
     */
    private function denyUnlessBusinessMember(Request $request, $businessId)
    {
        if ($businessId === null || $businessId === '') {
            return null;
        }
        $business = Business::find((int) $businessId);
        if (!$business || !$request->user() || $request->user()->cannot('view', $business)) {
            return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
        }
        return null;
    }

    /**
     * @group Account
     * Get all accounts
     */
    public function all(Request $request)
    {
        try {
            $params = $request->only(['page','per_page','sort_by','descending','search','active','currency_id','currency','account_type_id','account_type','user_id','user','is_owner','business_id']);
            if ($denied = $this->denyUnlessBusinessMember($request, $params['business_id'] ?? null)) {
                return $denied;
            }
            $accounts = $this->accountRepo->all($params);
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Accounts Obtained Correctly'),
                'data'    => $accounts,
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
     * @group Account
     * Get all active accounts
     */
    public function allActive(Request $request)
    {
        try {
            $params = $request->only(['page','per_page','sort_by','descending','search','active','currency_id','currency','account_type_id','account_type','user_id','user','is_owner','business_id']);
            if ($denied = $this->denyUnlessBusinessMember($request, $params['business_id'] ?? null)) {
                return $denied;
            }
            $accounts = $this->accountRepo->allActive($params);
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Data Obtained Correctly'),
                'data'    => $accounts,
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
     * @group Account
     * Find an account by ID
     * @urlParam id integer required The ID of the account. Example: 1
     */
    public function find(Request $request, $id)
    {
        try {
            $account = $this->accountRepo->find($id);
            if (isset($account->id) && $request->user()->cannot('view', $account)) {
                return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
            }
            if (isset($account->id)) {
                $response = [
                    'status'  => 'OK',
                    'code'    => 200,
                    'message' => __('Account Obtained Correctly'),
                    'data'    => $account,
                ];
                return response()->json($response, 200);
            }
            $response = [
                'status'  => 'FAILED',
                'code'    => 404,
                'message' => __('Not Data with this Account') . '.',
            ];
            return response()->json($response, 404);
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
     * @group Account
     * Save a new account
     * @bodyParam name string required The name of the account. Example: Account 1
     * @bodyParam currency_id integer required The ID of the currency. Example: 1
     * @bodyParam initial number required The initial amount. Example: 1000.00
     * @bodyParam account_type_id integer required The ID of the account type. Example: 1
     */
    public function save(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'name' => 'required|max:35',
            'currency_id' => 'required|exists:currencies,id',
            'initial' => 'required|numeric',
            'account_type_id' => 'required|exists:account_types,id',
            'active' => 'sometimes|boolean',
            'include_in_global_balance' => 'sometimes|boolean',
            'business_id' => 'sometimes|nullable|integer|exists:businesses,id',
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
            $data = $request->only(['name', 'currency_id', 'initial', 'account_type_id']);
            if ($request->exists('active')) {
                $data['active'] = $request->boolean('active');
            }
            if ($request->exists('include_in_global_balance')) {
                $data['include_in_global_balance'] = $request->boolean('include_in_global_balance');
            }
            // OWF-370: cuenta de empresa — solo el owner de la empresa puede crear cuentas en ella
            $businessId = $request->input('business_id');
            if ($businessId !== null && $businessId !== '') {
                $business = Business::find((int) $businessId);
                if (!$business || $request->user()->cannot('manage', $business)) {
                    return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
                }
                $data['business_id'] = $business->id;
            }
            $account = $this->accountRepo->store($data);

            // Attach to user pivot only when authenticated (tests may run unauthenticated).
            // Las cuentas de empresa NO usan el pivot: el acceso lo da el rol en la empresa.
            if ($request->user() && empty($data['business_id'])) {
                $userId = $request->user()->id;
                $folderId = $request->input('folder_id');
                $sortOrder = $request->input('sort_order', 0);
                $account->users()->attach($userId, [
                    'is_owner' => 1,
                    'folder_id' => $folderId,
                    'sort_order' => $sortOrder,
                ]);
                $account->load(['users']);
            }

            try {
                app(\App\Services\AI\AiUserContextService::class)->forgetForAccount($account);
            } catch (\Throwable $e) { Log::error($e); }

            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Account saved correctly'),
                'data'    => $account,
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
     * @group Account
     * Update an existing account
     * @urlParam id integer required The ID of the account. Example: 1
     * @bodyParam name string optional The name of the account. Example: Account 1x
     * @bodyParam currency_id integer optional The ID of the currency. Example: 1
     * @bodyParam initial number optional The initial amount. Example: 1200.50
     * @bodyParam account_type_id integer optional The ID of the account type. Example: 1
     */
    public function update(Request $request, $id)
    {
        $account = $this->accountRepo->find($id);
        if (isset($account->id) && $request->user()->cannot('update', $account)) {
            return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
        }
        if (isset($account->id)) {
            $data = $request->only(['name', 'currency_id', 'initial', 'account_type_id']);
            if ($request->exists('active')) {
                $data['active'] = $request->boolean('active');
            }
            if ($request->exists('include_in_global_balance')) {
                $data['include_in_global_balance'] = $request->boolean('include_in_global_balance');
            }
            $account = $this->accountRepo->update($account, $data);
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Account updated'),
                'data'    => $account,
            ];
            return response()->json($response, 200);
        }
        $response = [
            'status'  => 'FAILED',
            'code'    => 404,
            'message' => __('Account does not exist') . '.',
        ];
        return response()->json($response, 404);
    }

    /**
     * @group Account
     * Adjust account balance by creating an adjustment transaction.
     * @urlParam id integer required The ID of the account. Example: 1
     * @bodyParam target_balance number The desired balance. Example: 1000.00
     * @bodyParam amount number An explicit adjustment amount (signed). Example: -50.00
     * @bodyParam include_in_balance boolean Whether to include the adjustment in balance. Default: true
     * @bodyParam description string optional Description for the adjustment. Example: "Ajuste manual"
     * Notes: Provide either target_balance or amount. If both are provided, amount takes precedence.
     */
    public function adjustBalance(Request $request, $id)
    {
        // Support both target_balance and balance (alias). Require one of them.
        $validator = Validator::make($request->all(), [
            'target_balance' => 'required_without:balance|numeric',
            'balance' => 'required_without:target_balance|numeric',
            'amount' => 'nullable|numeric',
            'include_in_balance' => 'nullable|boolean',
            'description' => 'nullable|string|max:255',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'FAILED',
                'code' => 400,
                'message' => __('Incorrect Params'),
                'data' => $validator->errors()->getMessages(),
            ], 400);
        }

        $account = $this->accountRepo->find($id);
        if (!$account) {
            return response()->json([
                'status' => 'FAILED',
                'code' => 404,
                'message' => __('Account not found'),
            ], 404);
        }
        if ($request->user()->cannot('update', $account)) {
            return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
        }

        // Base de cálculo: saldo inicial + suma firmada de transacciones
        $currentBalance = $this->accountRepo->calculateBalanceFromInitialByType($account->id);
        // Precedence: amount (explicit) > target_balance > balance (alias)
        $targetBalance = $request->has('target_balance')
            ? (float) $request->input('target_balance')
            : (float) $request->input('balance');
        $amount = $request->filled('amount') ? (float) $request->input('amount') : null; // opcional
        // Si amount viene, representa el ajuste deseado explícito; si no, se calcula por diferencia
        $diff = $amount !== null ? round($amount, 2) : round($targetBalance - $currentBalance, 2);
        if (abs($diff) < 0.01) {
            return response()->json([
                'status' => 'OK',
                'code' => 200,
                'message' => __('No adjustment needed'),
                'data' => [
                    'account' => $account,
                    'current_balance' => $currentBalance,
                    'target_balance' => $targetBalance,
                    'adjustment' => 0,
                ],
            ], 200);
        }

        $include = $request->has('include_in_balance') ? $request->boolean('include_in_balance') : true;
        $txn = null;
        $newBalance = $currentBalance;
        if ($include === false) {
            // Ajustar el initial para alcanzar el saldo objetivo: new_initial = target - sum(transacciones)
            // Usamos calculateBalance() igual que recalcAndStoreFromInitialByType para que sean consistentes
            $sumTx = $this->accountRepo->calculateBalance($account->id);
            $newInitial = round($targetBalance - $sumTx, 2);
            $this->accountRepo->update($account, ['initial' => $newInitial]);
            $newBalance = $this->accountRepo->recalcAndStoreFromInitialByType($account->id);
        } else {
            // Generar una transacción para llevar al saldo objetivo
            $txn = new \App\Models\Entities\Transaction();
            $txn->name = 'Ajuste de saldo';
            $txn->amount = $diff; // positivo aumenta balance, negativo disminuye
            $txn->description = $request->input('description') ?? 'Ajuste manual de saldo';
            $txn->date = now();
            $txn->active = 1;
            $txn->account_id = $account->id;
            $txn->user_id = $request->user() ? $request->user()->id : null;
            $txn->transaction_type_id = null; // eliminamos dependencia de tipo
            $txn->amount_tax = 0;
            $txn->include_in_balance = true;
            $txn->save();

            $newBalance = $this->accountRepo->recalcAndStoreFromInitialByType($account->id);
        }

        $account->balance_calculado = $newBalance;

        return response()->json([
            'status' => 'OK',
            'code' => 200,
            'message' => __('Balance adjusted'),
            'data' => [
                'account' => $account,
                'adjustment_transaction' => $txn,
                'previous_balance' => $currentBalance,
                'new_balance' => $newBalance,
                'applied_adjustment' => $diff,
            ],
        ], 200);
    }

    /**
     * @group Account
     * Post
     * @urlParam id integer required The ID of the account. Example: 1
     * Force recalculation of cached balance from all active + include_in_balance transactions.
     */
    public function recalcBalance(Request $request, $id)
    {
        $account = $this->accountRepo->find($id);
        if (!$account) {
            return response()->json([
                'status' => 'FAILED','code'=>404,'message'=>__('Account not found')
            ],404);
        }
        if ($request->user()->cannot('update', $account)) {
            return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
        }
        $value = $this->accountRepo->recalcAndStore($account->id);
        $account->balance_calculado = $value;
        return response()->json([
            'status'=>'OK','code'=>200,'message'=>__('Balance recalculated'),'data'=>$account
        ],200);
    }

    /**
     * @group Account
     * Post
     * @urlParam id integer required The ID of the account. Example: 1
     * Force recalculation of balance from initial plus signed transaction sums by type.
     */
    public function recalcBalanceFromInitialByType(Request $request, $id)
    {
        $account = $this->accountRepo->find($id);
        if (!$account) {
            return response()->json([
                'status' => 'FAILED','code'=>404,'message'=>__('Account not found')
            ],404);
        }
        if ($request->user()->cannot('update', $account)) {
            return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
        }
        $value = $this->accountRepo->recalcAndStoreFromInitialByType($account->id);
        $account->balance_calculado = $value;
        return response()->json([
            'status'=>'OK','code'=>200,'message'=>__('Balance recalculated from initial by type'),'data'=>$account
        ],200);
    }

    /**
     * @group Account
     * Delete an account
     * @urlParam id integer required The ID of the account. Example: 1
     */
    public function delete(Request $request, $id)
    {
        try {
            $account = $this->accountRepo->find($id);
            if ($account && $request->user()->cannot('delete', $account)) {
                return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
            }
            if ($account) {
                $account = $this->accountRepo->delete($account);
                $response = [
                    'status'  => 'OK',
                    'code'    => 200,
                    'message' => __('Account Deleted Successfully'),
                    'data'    => $account,
                ];
                return response()->json($response, 200);
            } else {
                $response = [
                    'status'  => 'FAILED',
                    'code'    => 404,
                    'message' => __('Account not Found'),
                ];
                return response()->json($response, 404);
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
     * @group Account
     * Change account status
     * @urlParam id integer required The ID of the account. Example: 1
     */
    public function change_status(Request $request, $id)
    {
        $account = $this->accountRepo->find($id);
        if (isset($account->active) && $request->user()->cannot('update', $account)) {
            return response()->json(['status'=>'FAILED','code'=>403,'message'=>__('Forbidden').'.'], 403);
        }
        if (isset($account->active)) {
            $data = ['active' => !$account->active];
            $this->accountRepo->update($account, $data);
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Status Account updated'),
                'data'    => $account,
            ];
            return response()->json($response, 200);
        }
        $response = [
            'status'  => 'FAILED',
            'code'    => 404,
            'message' => __('Account does not exist') . '.',
        ];
        return response()->json($response, 404);
    }

    /**
     * @group Account
     * Move an account to a folder
     * @urlParam id integer required The ID of the account. Example: 1
     * @bodyParam folder_id integer|null Folder ID to move to. Example: 2
     * @bodyParam sort_order integer optional Sort order within folder. Example: 10
     */
    public function move(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'folder_id' => 'nullable|exists:account_folders,id',
            'sort_order' => 'nullable|integer',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'status' => 'FAILED',
                'code' => 400,
                'message' => __('Incorrect Params'),
                'errors' => $validator->errors(),
            ], 400);
        }
        try {
            $userId = $request->user()->id ?? null;
            if (!$userId) {
                // In unauthenticated contexts, just return OK without changing pivot
                return response()->json([
                    'status' => 'OK',
                    'code' => 200,
                    'data' => ['id' => (int)$id, 'folder_id' => $request->input('folder_id')],
                ], 200);
            }
            $folderId = $request->input('folder_id');
            $sortOrder = $request->input('sort_order', 0);
            // Update pivot table
            DB::table('account_user')
                ->where('user_id', $userId)
                ->where('account_id', $id)
                ->update(['folder_id' => $folderId, 'sort_order' => $sortOrder]);
            return response()->json([
                'status' => 'OK',
                'code' => 200,
                'data' => ['id' => (int)$id, 'folder_id' => $folderId],
            ], 200);
        } catch (\Exception $ex) {
            Log::error($ex);
            return response()->json([
                'status' => 'FAILED',
                'code' => 500,
                'message' => __('An error has occurred'),
            ], 500);
        }
    }

    /**
     * @group Account
     * Get account tree for current user
     */
    public function tree(Request $request)
    {
        // Ensure user is authenticated
        $user = $request->user();
        if (!$user) {
            return response()->json([
                'status' => 'FAILED',
                'code' => 401,
                'message' => __('Unauthenticated'),
            ], 401);
        }
        $userId = $user->id;
        // Load folders and accounts
        $folders = AccountFolder::where('user_id', $userId)
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
        $businessId = $request->input('business_id');
        if ($denied = $this->denyUnlessBusinessMember($request, $businessId)) {
            return $denied;
        }
        if ($businessId !== null && $businessId !== '') {
            // OWF-370: contexto empresa — sin carpetas personales ni pivot
            $folders = collect();
            $accounts = DB::table('accounts')
                ->where('accounts.business_id', (int) $businessId)
                ->whereNull('accounts.deleted_at')
                ->select(
                    'accounts.id',
                    'accounts.name as label',
                    'accounts.include_in_global_balance',
                    DB::raw('NULL as folder_id'),
                    DB::raw('0 as sort_order')
                )
                ->orderBy('accounts.name')
                ->get();
        } else {
            $accounts = DB::table('account_user')
                ->where('user_id', $userId)
                ->join('accounts', 'account_user.account_id', '=', 'accounts.id')
                ->select(
                    'accounts.id',
                    'accounts.name as label',
                    'accounts.include_in_global_balance',
                    'account_user.folder_id',
                    'account_user.sort_order'
                )
                ->whereNull('accounts.deleted_at')
                ->whereNull('accounts.business_id')
                ->orderBy('account_user.sort_order')
                ->get();
        }
        // Build folder map
        $folderMap = [];
        foreach ($folders as $f) {
            $folderMap[$f->id] = ['id' => $f->id, 'label' => $f->name, 'type' => 'folder', 'children' => []];
        }
        // Assign folder children
        $tree = [];
        foreach ($folders as $f) {
            if ($f->parent_id && isset($folderMap[$f->parent_id])) {
                $folderMap[$f->parent_id]['children'][] =& $folderMap[$f->id];
            } else {
                $tree[] =& $folderMap[$f->id];
            }
        }
        // Attach accounts
        foreach ($accounts as $acct) {
            $node = [
                'id'                       => $acct->id,
                'label'                    => $acct->label,
                'type'                     => 'account',
                'include_in_global_balance' => (bool) $acct->include_in_global_balance,
            ];
            if ($acct->folder_id && isset($folderMap[$acct->folder_id])) {
                $folderMap[$acct->folder_id]['children'][] = $node;
            } else {
                $tree[] = $node;
            }
        }
        return response()->json([
            'status' => 'OK',
            'code' => 200,
            'data' => ['nodes' => $tree],
        ], 200);
    }

    /**
     * @group Account
     * Get accounts with trashed
     */
    public function withTrashed()
    {
        try {
            $accounts = $this->accountRepo->withTrashed();
            $response = [
                'status'  => 'OK',
                'code'    => 200,
                'message' => __('Data Obtained Correctly'),
                'data'    => $accounts,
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
     * Batch-update sort_order for an ordered list of account IDs (pivot account_user).
     * Body: { items: [ { id, sort_order } ] }
     */
    public function batchSort(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => 'FAILED', 'code' => 401, 'message' => __('Unauthenticated')], 401);
        }
        $items = $request->input('items', []);
        if (!is_array($items) || empty($items)) {
            return response()->json(['status' => 'FAILED', 'code' => 400, 'message' => 'items required'], 400);
        }
        foreach ($items as $item) {
            $accountId = $item['id'] ?? null;
            $order     = $item['sort_order'] ?? 0;
            if (!$accountId) continue;
            DB::table('account_user')
                ->where('user_id', $user->id)
                ->where('account_id', $accountId)
                ->update(['sort_order' => (int) $order]);
        }
        return response()->json(['status' => 'OK', 'code' => 200], 200);
    }

    /**
     * @group Account
     * Global balance summary: total de todas las cuentas y total del balance configurado.
     * Returns two totals in the default user currency:
     *   - total_all: sum of balance_cached for ALL active accounts of the user.
     *   - total_global_balance: sum of balance_cached only for accounts with include_in_global_balance = true.
     * Both values are in each account's own currency; for multi-currency setups convert on the frontend.
     */
    public function globalBalanceSummary(Request $request)
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['status' => 'FAILED', 'code' => 401, 'message' => __('Unauthenticated')], 401);
        }
        $userId = $user->id;

        // Cuentas activas del usuario con su moneda
        $businessId = $request->input('business_id');
        if ($denied = $this->denyUnlessBusinessMember($request, $businessId)) {
            return $denied;
        }
        $rowsQuery = ($businessId !== null && $businessId !== '')
            // OWF-370: contexto empresa — todas las cuentas de la empresa, sin pivot
            ? DB::table('accounts')->where('accounts.business_id', (int) $businessId)
            // Contexto personal: las cuentas de empresa NUNCA suman al balance personal
            : DB::table('account_user')
                ->where('account_user.user_id', $userId)
                ->join('accounts', 'account_user.account_id', '=', 'accounts.id')
                ->whereNull('accounts.business_id');
        $rows = $rowsQuery
            ->where('accounts.active', 1)
            ->whereNull('accounts.deleted_at')
            ->leftJoin('currencies', 'accounts.currency_id', '=', 'currencies.id')
            ->select(
                'accounts.id',
                'accounts.name',
                'accounts.balance_cached',
                'accounts.include_in_global_balance',
                'accounts.currency_id',
                'currencies.code as currency_code',
                'currencies.symbol as currency_symbol'
            )
            ->get();

        // Tasas actuales del usuario (is_current = true) indexadas por currency_id
        $userRates = DB::table('user_currencies')
            ->where('user_id', $userId)
            ->where('is_current', true)
            ->select('currency_id', 'current_rate')
            ->get()
            ->keyBy('currency_id');

        // Moneda base del usuario (id)
        $baseCurrencyId = $user->currency_id;

        $totalAll = 0.0;
        $totalGlobalBalance = 0.0;
        $accountsSummary = [];

        foreach ($rows as $row) {
            $balance = (float) ($row->balance_cached ?? 0);
            $currId  = $row->currency_id;
            $code    = $row->currency_code ?? 'USD';

            // Convertir a moneda base (USD) usando tasa del usuario
            // Tasa = unidades de la moneda por 1 USD → converted = balance / rate
            if ($currId === $baseCurrencyId || strtoupper($code) === 'USD') {
                $converted = $balance;
            } elseif (isset($userRates[$currId])) {
                $rate = (float) $userRates[$currId]->current_rate;
                $converted = $rate > 0 ? $balance / $rate : $balance;
            } else {
                // Sin tasa: incluir sin convertir (el frontend lo mostrará como aviso)
                $converted = $balance;
            }

            $totalAll += $converted;
            if ($row->include_in_global_balance) {
                $totalGlobalBalance += $converted;
            }

            $accountsSummary[] = [
                'id'                        => $row->id,
                'name'                      => $row->name,
                'balance'                   => $balance,
                'balance_usd'               => round($converted, 2),
                'include_in_global_balance' => (bool) $row->include_in_global_balance,
                'currency_id'               => $currId,
                'currency_code'             => $code,
                'currency_symbol'           => $row->currency_symbol ?? '',
                'has_rate'                  => $currId === $baseCurrencyId || strtoupper($code) === 'USD' || isset($userRates[$currId]),
            ];
        }

        return response()->json([
            'status' => 'OK',
            'code'   => 200,
            'data'   => [
                'total_all'            => round($totalAll, 2),
                'total_global_balance' => round($totalGlobalBalance, 2),
                'accounts'             => $accountsSummary,
            ],
        ], 200);
    }

    /**
     * @group Account
     * OWF-369: comparte una cuenta con un miembro del grupo familiar, con un nivel de
     * permiso (manage|view_full|view_balance). Solo el dueño real puede compartir, y
     * solo se puede compartir con alguien que ya sea miembro activo de un grupo
     * familiar en común (candado de negocio, no solo de UI).
     * @bodyParam user_id integer required
     * @bodyParam permission string required manage|view_full|view_balance
     */
    public function share(Request $request, $id)
    {
        $validator = Validator::make($request->all(), [
            'user_id'    => 'required|integer|exists:users,id',
            'permission' => 'required|string|in:manage,view_full,view_balance',
        ], $this->custom_message());
        if ($validator->fails()) {
            return response()->json([
                'status'  => 'FAILED',
                'code'    => 400,
                'message' => __('Incorrect Params'),
                'data'    => $validator->errors()->getMessages(),
            ], 400);
        }

        $account = $this->accountRepo->find($id);
        if (!isset($account->id)) {
            return response()->json(['status' => 'FAILED', 'code' => 404, 'message' => __('Not Data with this Account') . '.'], 404);
        }
        if ($request->user()->cannot('share', $account)) {
            return response()->json(['status' => 'FAILED', 'code' => 403, 'message' => __('Forbidden') . '.'], 403);
        }

        $authUserId = $request->user()->id;
        $targetUserId = (int) $request->input('user_id');

        if ($targetUserId === $authUserId) {
            return response()->json(['status' => 'FAILED', 'code' => 422, 'message' => 'No podés compartir una cuenta con vos mismo.'], 422);
        }

        $existing = $account->users()->where('users.id', $targetUserId)->first();
        if ($existing && $existing->is_owner) {
            return response()->json(['status' => 'FAILED', 'code' => 422, 'message' => 'Ese usuario ya es dueño de la cuenta.'], 422);
        }

        // OWF: no basta con que la UI lo pida "solo si están en el grupo familiar" —
        // se valida acá también, porque el endpoint es la superficie real de seguridad.
        $sharesFamilyGroup = \App\Models\Entities\FamilyGroupMember::where('user_id', $authUserId)
            ->where('status', 'active')
            ->whereIn('family_group_id', function ($q) use ($targetUserId) {
                $q->select('family_group_id')
                  ->from('family_group_members')
                  ->where('user_id', $targetUserId)
                  ->where('status', 'active');
            })
            ->exists();

        if (!$sharesFamilyGroup) {
            return response()->json([
                'status'  => 'FAILED',
                'code'    => 422,
                'message' => 'Solo podés compartir cuentas con miembros activos de tu grupo familiar.',
            ], 422);
        }

        $account->users()->syncWithoutDetaching([
            $targetUserId => [
                'is_owner'           => 0,
                'permission'         => $request->input('permission'),
                'shared_by_user_id'  => $authUserId,
            ],
        ]);

        app(\App\Services\AI\AiUserContextService::class)->forgetForUser($authUserId);
        app(\App\Services\AI\AiUserContextService::class)->forgetForUser($targetUserId);

        return response()->json([
            'status'  => 'OK',
            'code'    => 200,
            'message' => 'Cuenta compartida correctamente.',
            'data'    => $this->accountRepo->find($id),
        ], 200);
    }

    /**
     * @group Account
     * OWF-369: revoca el acceso de un usuario compartido (no afecta al dueño real).
     * @urlParam id integer required ID de la cuenta.
     * @urlParam userId integer required ID del usuario a quitar.
     */
    public function unshare(Request $request, $id, $userId)
    {
        $account = $this->accountRepo->find($id);
        if (!isset($account->id)) {
            return response()->json(['status' => 'FAILED', 'code' => 404, 'message' => __('Not Data with this Account') . '.'], 404);
        }
        if ($request->user()->cannot('share', $account)) {
            return response()->json(['status' => 'FAILED', 'code' => 403, 'message' => __('Forbidden') . '.'], 403);
        }

        $target = $account->users()->where('users.id', (int) $userId)->first();
        if (!$target || $target->is_owner) {
            return response()->json(['status' => 'FAILED', 'code' => 422, 'message' => 'No se puede revocar ese acceso.'], 422);
        }

        $account->users()->detach((int) $userId);

        app(\App\Services\AI\AiUserContextService::class)->forgetForUser((int) $request->user()->id);
        app(\App\Services\AI\AiUserContextService::class)->forgetForUser((int) $userId);

        return response()->json(['status' => 'OK', 'code' => 200, 'message' => 'Acceso revocado correctamente.'], 200);
    }

    /**
     * @group Account
     * OWF-369: cuentas que otros miembros del grupo familiar compartieron conmigo
     * (no incluye cuentas propias ni co-titularidad clásica is_owner=1).
     */
    public function sharedWithMe(Request $request)
    {
        $userId = $request->user()->id;

        $accounts = \App\Models\Entities\Account::with(['currency'])
            ->whereHas('users', function ($q) use ($userId) {
                $q->where('users.id', $userId)->where('account_user.is_owner', 0);
            })
            ->get();

        $data = $accounts->map(function ($account) use ($userId) {
            $myPivot = $account->users()->where('users.id', $userId)->first();
            $owner = $account->users()->where('account_user.is_owner', 1)->first();
            return [
                'id'         => $account->id,
                'name'       => $account->name,
                'balance'    => $account->balance,
                'currency'   => $account->currency,
                'permission' => $myPivot->permission ?? null,
                'owner'      => $owner ? ['id' => $owner->id, 'name' => $owner->name] : null,
            ];
        })->values();

        return response()->json(['status' => 'OK', 'code' => 200, 'data' => $data], 200);
    }

    public function custom_message()
    {
        return [
            'name.required' => __('The name is required'),
            'currency_id.required' => __('The currency is required'),
            'initial.required' => __('The initial amount is required'),
            'account_type_id.required' => __('The account type is required'),
        ];
    }
}
