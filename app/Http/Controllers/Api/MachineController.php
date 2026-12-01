<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AppDetail;
use App\Models\PosDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;

use App\Repositories\Interfaces\PosMachineRepositoryInterface;

class MachineController extends BaseController
{
    protected $posMachineRepository;

    public function __construct(PosMachineRepositoryInterface $posMachineRepository)
    {
        $this->posMachineRepository = $posMachineRepository;
    }

    /**
     * Display a listing of the resource.
     */
    public function index()
    {
        //
    }

    /**
     * Show the form for creating a new resource.
     */
    public function create()
    {
        //
    }

    /**
     * Store a newly created resource in storage.
     */
    public function store(Request $request)
    {
        //
    }

    /**
     * Display the specified resource.
     */
    public function show(string $id)
    {
        $machine = $this->posMachineRepository->find($id);

        if (!$machine) {
            return $this->sendError('Machine not found', [], 404, Config::get('app.status_codes')['machine_not_found']);
        }

        return $this->sendResponse($machine, 'Machine retrieved successfully');
    }

    /**
     * Show the form for editing the specified resource.
     */
    public function edit(string $id)
    {
        //
    }

    /**
     * Update the specified resource in storage.
     */
    public function update(Request $request, string $id)
    {
        $machine = $this->posMachineRepository->find($id);

        if (!$machine) {
            return $this->sendError('Machine not found', [], 404, Config::get('app.status_codes')['machine_not_found']);
        }

        $validator = validator($request->all(), [
            'or_counter' => 'required',
            'x_reading_counter' => 'required',
            'z_reading_counter' => 'required',
            'void_counter' => 'required',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Validation Error', $validator->errors(), 422);
        }

        // [CL-057] counters never go backwards on the server: an older machine state (offline, restored, re-set
        // machine) must not lower them, or a later activation would hand out receipt numbers already used.
        $inOr = [(int) ($request->or_reset_counter ?? $machine->or_reset_counter ?? 0), (int) $request->or_counter];
        $curOr = [(int) ($machine->or_reset_counter ?? 0), (int) ($machine->or_counter ?? 0)];
        $orForward = $inOr[0] > $curOr[0] || ($inOr[0] == $curOr[0] && $inOr[1] >= $curOr[1]);
        if (!$orForward) {
            \Illuminate\Support\Facades\Log::warning('Machine sent an OLDER receipt counter - kept the higher one', [
                'pos_machine_id' => $machine->id, 'sent' => implode('-', $inOr), 'kept' => implode('-', $curOr)]);
        }
        $up = fn ($field) => max((int) ($machine->$field ?? 0), (int) ($request->$field ?? 0));
        $machine->update([
            'or_counter' => $orForward ? $inOr[1] : $curOr[1],
            'or_reset_counter' => $orForward ? $inOr[0] : $curOr[0],
            'x_reading_counter' => $up('x_reading_counter'),
            'z_reading_counter' => $up('z_reading_counter'),
            'void_counter' => $up('void_counter'),
            'gt_counter' => $up('gt_counter'),
            'payout_counter' => $up('payout_counter'),
            'shift_counter' => $request->shift_counter, // shift number may legitimately start again
        ]);

        return $this->sendResponse($machine, 'Machine updated successfully');
    }

    /**
     * Remove the specified resource from storage.
     */
    public function destroy(string $id)
    {
        //
    }

    public function activate(Request $request)
    {
        $validatedData = $request->validate([
            'product_key' => 'required|exists:pos_machines,product_key',
            'serial' => 'required',
            'model' => 'required',
            'android_id' => 'required',
            'manufacturer' => 'required',
            'board' => 'required',
        ]);

        $postData = $request->all();

        $machine = $this->posMachineRepository->get([
            'product_key' => $validatedData['product_key'],
            'status' => 'active'
        ])->first();


        if (!$machine) {
            return $this->sendError('Invalid product key', [], 404, Config::get('app.status_codes')['invalid_product_key']);
        }

        if ($machine->branch->status != "active") {
            return $this->sendError('Inactive Branch', [], 404, Config::get('app.status_codes')['branch_not_active']);
        }

        if ($machine->branch->company->status != "active") {
            return $this->sendError('Inactive Company', [], 404, Config::get('app.status_codes')['company_not_active']);
        }

        $devices = PosDevice::where('pos_machine_id', $machine->id)
            ->where('status', 'active');

        if ($request->has('device_id')) {
            $device = PosDevice::with('machine.branch')->where('id', $request->device_id)->first();

            if (!$device) {
                return $this->sendError('Invalid device', [], 404, Config::get('app.status_codes')['invalid_device']);
            }

            $devices->where('id', '!=', $request->input('device_id'));
        }

        if ($devices->count() > 0) {
            return $this->sendError('Product key already in use', [], 404, Config::get('app.status_codes')['device_already_in_use']);
        }

        if (!$request->has('device_id')) {
            unset($postData['product_key']);
            unset($postData['device_id']);
            $new = $machine->device()->create($postData);
            // CL-134: a fresh activation replaces any earlier registration of this machine (all were inactive, or the
            // check above refused): retire them, so the reply below hands the machine its NEW device record.
            PosDevice::where('pos_machine_id', $machine->id)->where('id', '!=', $new->id)->where('status', '!=', 'inactive')
                ->update(['status' => 'inactive', 'updated_at' => now()]);
        }

        // [CL-057] before a (re)activated machine takes its counters from the server, raise them to at least the
        // highest receipt / X / Z number the server already holds for this machine, so numbers are never reused.
        $this->raiseCountersToUsed($machine);

        $machine = $this->posMachineRepository->getWithActivationData(['product_key' => $validatedData['product_key']])->first();

        return $this->sendResponse($machine, 'Device activated successfully');
    }

    // [CL-057] receipt numbers are "RRR-NNNNNNNNN" (reset counter - counter)
    private function raiseCountersToUsed($machine): void
    {
        $db = \Illuminate\Support\Facades\DB::connection('transactional_db');
        $top = $db->table('transactions')->where('pos_machine_id', $machine->id)->where('receipt_number', 'like', '%-%')
            ->selectRaw("MAX(CAST(SUBSTRING_INDEX(receipt_number, '-', 1) AS UNSIGNED) * 1000000000000 + CAST(SUBSTRING_INDEX(receipt_number, '-', -1) AS UNSIGNED)) AS m")
            ->value('m');
        $changes = [];
        if ($top) {
            $usedReset = intdiv((int) $top, 1000000000000);
            $usedOr = (int) $top % 1000000000000;
            $curReset = (int) ($machine->or_reset_counter ?? 0);
            $curOr = (int) ($machine->or_counter ?? 0);
            if ($usedReset > $curReset || ($usedReset == $curReset && $usedOr > $curOr)) {
                $changes['or_reset_counter'] = $usedReset;
                $changes['or_counter'] = $usedOr;
            }
        }
        $x = (int) $db->table('cut_offs')->where('pos_machine_id', $machine->id)->max('reading_number');
        if ($x > (int) $machine->x_reading_counter) $changes['x_reading_counter'] = $x;
        $z = (int) $db->table('end_of_days')->where('pos_machine_id', $machine->id)->max('reading_number');
        if ($z > (int) $machine->z_reading_counter) $changes['z_reading_counter'] = $z;
        if ($changes) {
            \Illuminate\Support\Facades\Log::warning('Activation: machine counters raised to numbers already used', ['pos_machine_id' => $machine->id] + $changes);
            \Illuminate\Support\Facades\DB::table('pos_machines')->where('id', $machine->id)->update($changes);
        }
    }

    public function posAppVersion(Request $request)
    {
        $appDetail = AppDetail::where('app', 'pos')->first();

        if (!$appDetail) {
            return response()->json([
                'success' => false,
                'message' => 'App details not found',
                'code' => '404',
            ], 404);
        }

        return response()->json([
            'success' => true,
            'message' => 'ok',
            'code' => '200',
            'data' => [
                'version_code' => $appDetail->version_code,
                'version_name' => $appDetail->version_name,
                'apk_url' => $appDetail->apk_url,
                'sha256' => $appDetail->sha256,
                'mandatory' => $appDetail->mandatory,
            ],
        ]);
    }

    // CL-022: machine reports its last successful product/price download.
    // [CL-063] the machine asks for the server's time (Manila) to check its own clock; it sends its own time,
    // so the difference is kept on the machine record and a wrong clock is logged
    public function serverTime(Request $request)
    {
        $now = now();
        $device = \App\Models\PosDevice::with('machine')->find($request->input('device_id'));
        $deviceTime = $request->input('device_time');
        if ($device && $device->machine && $deviceTime && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $deviceTime)) {
            $offset = $now->getTimestamp() - \Carbon\Carbon::parse($deviceTime, $now->timezone)->getTimestamp(); // + = machine behind
            $m = $device->machine;
            $wasOff = $m->clock_offset_seconds !== null && abs($m->clock_offset_seconds) > 300;
            if (abs($offset) > 300 && !$wasOff) {
                \Log::warning('Machine clock is wrong', ['pos_machine_id' => $m->id, 'machine_time' => $deviceTime, 'server_time' => $now->format('Y-m-d H:i:s'), 'off_by_seconds' => $offset]);
            } elseif (abs($offset) <= 300 && $wasOff) {
                \Log::info('Machine clock corrected', ['pos_machine_id' => $m->id, 'off_by_seconds' => $offset]);
            }
            $m->forceFill(['clock_offset_seconds' => $offset, 'clock_checked_at' => $now])->saveQuietly();
        }
        $data = ['server_time' => $now->format('Y-m-d H:i:s')];
        if ($device && $device->machine) {
            $data['limit_amount'] = (string) $device->machine->limit_amount; // CL-140 (F-26): the till keeps its cash limit in step with the back office
            // CL-146: the till also keeps its receipt header and footer in step with the back office (before: only at activation)
            $data['receipt_header'] = (string) ($device->machine->receipt_header ?? '');
            $data['receipt_bottom_text'] = (string) ($device->machine->receipt_bottom_text ?? '');
        }
        return $this->sendResponse($data, 'Server time');
    }

    public function productSyncStatus(Request $request)
    {
        $device = \App\Models\PosDevice::with('machine')->find($request->input('device_id'));
        if (!$device || !$device->machine) {
            return $this->sendError('Machine not found', [], 404);
        }
        $validator = validator($request->all(), [
            'downloaded_at' => 'nullable|string|max:30',
            'items' => 'nullable|integer|min:0',
            'type' => 'nullable|string|max:20',
            'app_version' => 'nullable|string|max:40',
        ]);
        if ($validator->fails()) {
            return $this->sendError('Validation Error', $validator->errors(), 422);
        }
        $device->machine->forceFill([
            'last_product_sync_at' => now(),
            'last_product_sync_device_at' => $request->input('downloaded_at'),
            'last_product_sync_items' => $request->input('items'),
            'last_product_sync_type' => $request->input('type'),
            'app_version' => $request->input('app_version'),
        ])->saveQuietly();
        return $this->sendResponse(['last_product_sync_at' => (string) $device->machine->last_product_sync_at], 'Product sync status saved.');
    }
}
