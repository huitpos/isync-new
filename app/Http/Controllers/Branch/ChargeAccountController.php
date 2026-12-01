<?php

namespace App\Http\Controllers\Branch;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;

use App\Repositories\Interfaces\ChargeAccountRepositoryInterface;

use App\DataTables\Branch\ChargeAccountsDataTable;

class ChargeAccountController extends Controller
{
    protected $chargeAccountRepository;

    public function __construct(ChargeAccountRepositoryInterface $chargeAccountRepository)
    {
        $this->chargeAccountRepository = $chargeAccountRepository;
    }

    /**
     * Display a listing of the resource.
     */
    public function index(Request $request, ChargeAccountsDataTable $dataTable)
    {
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return $dataTable->with([
                'branch_id' => $branch->id,
                'company_slug' => $company->slug,
                'branch_slug' => $branch->slug,
            ])
            ->render('branch.chargeAccounts.index', [
                'company' => $company, 'branch' => $branch,
                // CL-090b: the branch's cashier machines and whether each takes charges (Admin can switch)
                'cashiers' => \App\Models\PosMachine::where('branch_id', $branch->id)->where('type', 'cashier')->orderBy('machine_number')->get(['id', 'name', 'machine_number', 'allow_charge']),
            ]);
    }

    // CL-090b: Admin switches "takes charges" for one of this branch's cashier machines (option C: one charge counter per branch)
    public function machineCharge(Request $request, string $companySlug, string $branchSlug, string $machineId)
    {
        $this->adminOnly();
        $branch = $request->attributes->get('branch');
        $machine = \App\Models\PosMachine::where('id', (int) $machineId)->where('branch_id', $branch->id)->where('type', 'cashier')->firstOrFail();
        $on = $request->boolean('allow_charge');
        $machine->update(['allow_charge' => $on]);
        \Illuminate\Support\Facades\Log::info('CL-090 machine ' . $machine->id . ' allow_charge=' . ($on ? 1 : 0) . ' by user ' . auth()->id());
        return back()->with('success', $machine->name . ($on ? ' now takes charges.' : ' no longer takes charges.') . ' It applies at the machine\'s next opening sync, or at once after Sync all on that machine.');
    }

    /**
     * Show the form for creating a new resource.
     */
    // [CL-060] only a company admin may open, create or change a customer account (limit agreed with the owner)
    private function adminOnly(): void
    {
        if (!\App\Support\ChargeBalance::isAdmin(auth()->user())) {
            abort(403, 'Only an Admin can create or change customer accounts and their limits.');
        }
    }

    private function findInBranch(Request $request, string $id)
    {
        $account = \App\Models\ChargeAccount::where('id', $id)->where('branch_id', $request->attributes->get('branch')->id)->first();
        abort_if(!$account, 404);
        return $account;
    }

    public function create(Request $request)
    {
        $this->adminOnly();
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        return view('branch.chargeAccounts.create', [
            'company' => $company,
            'branch' => $branch,
        ]);
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        $this->adminOnly();
        $request->validate([
            'name' => 'required',
            'credit_limit' => 'required|numeric',
            'address' => 'required',
            'contact_number' => 'required',
            'email' => 'required|email',
            'status' => 'required',
        ]);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        $postData = $request->all();
        $postData['company_id'] = $company->id;
        $postData['branch_id'] = $branch->id;

        $postData = array_intersect_key($postData, array_flip(['name', 'credit_limit', 'address', 'contact_number', 'email', 'status', 'company_id', 'branch_id']));
        if ($created = $this->chargeAccountRepository->create($postData)) {
            \DB::table('charge_account_limit_changes')->insert(['charge_account_id' => $created->id, 'old_limit' => null, 'new_limit' => $postData['credit_limit'],
                'old_status' => null, 'new_status' => $postData['status'], 'user_id' => auth()->id(), 'user_name' => auth()->user()?->name, 'created_at' => now(), 'updated_at' => now()]);
            \Log::info('Charge account created', ['charge_account_id' => $created->id, 'credit_limit' => $postData['credit_limit'], 'by' => auth()->id()]);
            return redirect()->route('branch.charge-accounts.index', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug])->with('success', 'Data has been stored successfully!');
        }

        return redirect()->back()->with('error', 'Data failed to store!');
    }

    /**
     * Display the specified resource.
     */
    public function show(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        $company = $request->attributes->get('company');
        $chargeAccount = $this->findInBranch($request, $id);
        $chargeAccount->balance = \App\Support\ChargeBalance::unpaid([$chargeAccount->id])[$chargeAccount->id];
        $chargeAccount->limit_changes = \DB::table('charge_account_limit_changes')->where('charge_account_id', $chargeAccount->id)->orderByDesc('id')->get();
        // [CL-070] unpaid charges, oldest first: date charged (when the items were completed), control number, amount, age
        $tdb = \DB::connection('transactional_db');
        $chargeAccount->unpaid_charges = $tdb->table('transactions as t')
            ->where('t.charge_account_id', $chargeAccount->id)->where('t.is_account_receivable', 1)->where('t.is_account_receivable_redeem', 0)
            ->where('t.is_void', 0)->where('t.is_back_out', 0)->where('t.is_complete', 1)
            ->selectRaw('t.branch_id, t.pos_machine_id, t.transaction_id, MAX(t.control_number) AS control_number, MAX(t.charge_number) AS charge_number, MAX(t.net_sales) AS amount, MAX(t.treg) AS started,
                (SELECT MAX(o.completed_at) FROM orders o WHERE o.branch_id = t.branch_id AND o.pos_machine_id = t.pos_machine_id AND o.transaction_id = t.transaction_id AND o.is_void = 0) AS charged_at')
            ->groupBy('t.branch_id', 't.pos_machine_id', 't.transaction_id')->get()
            ->map(function ($r) {
                $r->charged_at = $r->charged_at ?: $r->started;
                // CL-073: the branch charge number; older charges without one show '-'
                $r->charge_ref = $r->charge_number ? str_pad($r->charge_number, 4, '0', STR_PAD_LEFT) : '-'; $r->age_days = $r->charged_at ? \Carbon\Carbon::parse($r->charged_at)->startOfDay()->diffInDays(now()->startOfDay()) : null; return $r; })
            ->sortBy('charged_at')->values();

        return view('branch.chargeAccounts.show', [
            'company' => $company,
            'chargeAccount' => $chargeAccount,
        ]);
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        $this->adminOnly();
        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');
        $chargeAccount = $this->findInBranch($request, $id);

        return view('branch.chargeAccounts.edit', [
            'company' => $company,
            'branch' => $branch,
            'chargeAccount' => $chargeAccount,
        ]);
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $companySlug, string $branchSlug, string $id)
    {
        $this->adminOnly();
        $before = $this->findInBranch($request, $id);
        $request->validate([
            'name' => 'required',
            'credit_limit' => 'required|numeric',
            'address' => 'required',
            'contact_number' => 'required',
            'email' => 'required|email',
            'status' => 'required',
        ]);

        $company = $request->attributes->get('company');
        $branch = $request->attributes->get('branch');

        $postData = $request->all();
        $postData['company_id'] = $company->id;
        $postData['branch_id'] = $branch->id;

        $postData = array_intersect_key($postData, array_flip(['name', 'credit_limit', 'address', 'contact_number', 'email', 'status', 'company_id', 'branch_id']));
        if ($this->chargeAccountRepository->update($id, $postData)) {
            if ((float) $before->credit_limit != (float) $postData['credit_limit'] || $before->status !== $postData['status']) {
                \DB::table('charge_account_limit_changes')->insert(['charge_account_id' => $before->id, 'old_limit' => $before->credit_limit, 'new_limit' => $postData['credit_limit'],
                    'old_status' => $before->status, 'new_status' => $postData['status'], 'user_id' => auth()->id(), 'user_name' => auth()->user()?->name, 'created_at' => now(), 'updated_at' => now()]);
                \Log::info('Charge account limit/status changed', ['charge_account_id' => $before->id, 'old_limit' => $before->credit_limit, 'new_limit' => $postData['credit_limit'],
                    'old_status' => $before->status, 'new_status' => $postData['status'], 'by' => auth()->id()]);
            }
            return redirect()->route('branch.charge-accounts.index', ['companySlug' => $company->slug, 'branchSlug' => $branch->slug])->with('success', 'Data has been updated successfully!');
        }

        return redirect()->back()->with('error', 'Data failed to update!');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }
}
