<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosDevice;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

// CL-126 (Hernando, Nov 16): a Cashier, Front Desk or Supervisor account (roles with single_login) may be logged in on
// one machine at a time. The machine asks at login (start), reports every minute while logged in (ping) and says when
// it logs out (end). A machine silent for ACTIVE_MINUTES no longer holds the account (crash, power cut). A supervisor
// may free the account at once (override). If the machine cannot reach the server it lets the login through.
class MachineSessionController extends Controller
{
    const ACTIVE_MINUTES = 3;

    private function machine(Request $request)
    {
        $device = PosDevice::with('machine')->find($request->input('device_id'));
        return $device?->machine;
    }

    private function singleLogin(int $userId): bool
    {
        return DB::table('model_has_roles as m')->join('roles as r', 'r.id', '=', 'm.role_id')
            ->where('m.model_id', $userId)->where('r.single_login', true)->exists();
    }

    private function activeElsewhere(int $userId, int $machineId)
    {
        return DB::table('machine_sessions as s')->leftJoin('pos_machines as p', 'p.id', '=', 's.pos_machine_id')
            ->where('s.user_id', $userId)->where('s.pos_machine_id', '<>', $machineId)->whereNull('s.logged_out_at')
            ->where('s.last_seen_at', '>=', now()->subMinutes(self::ACTIVE_MINUTES))
            ->orderByDesc('s.last_seen_at')->first(['s.id', 's.pos_machine_id', 's.logged_in_at', 'p.name as machine_name']);
    }

    private function open(int $userId, $machine, ?string $overrideBy): void
    {
        // the machine has one user at a time: anything still open on it ends now
        DB::table('machine_sessions')->where('pos_machine_id', $machine->id)->whereNull('logged_out_at')
            ->update(['logged_out_at' => now(), 'ended_by' => 'replaced', 'updated_at' => now()]);
        DB::table('machine_sessions')->insert([
            'user_id' => $userId, 'pos_machine_id' => $machine->id, 'branch_id' => $machine->branch_id,
            'logged_in_at' => now(), 'last_seen_at' => now(), 'override_by' => $overrideBy, 'created_at' => now(), 'updated_at' => now(),
        ]);
    }

    public function start(Request $request)
    {
        $request->validate(['device_id' => 'required|integer', 'user_id' => 'required|integer', 'override_by' => 'nullable|string|max:191']);
        $machine = $this->machine($request);
        if (!$machine) return response()->json(['success' => true, 'data' => ['allowed' => true, 'checked' => false]]);
        $userId = (int) $request->user_id;
        if ($this->singleLogin($userId)) {
            $other = $this->activeElsewhere($userId, $machine->id);
            if ($other && !$request->filled('override_by')) {
                $since = \Carbon\Carbon::parse($other->logged_in_at)->format('g:i A');
                return response()->json(['success' => true, 'data' => ['allowed' => false,
                    'message' => 'This account is logged in on ' . ($other->machine_name ?: 'another machine') . ' since ' . $since . '. Log out there first, or ask a supervisor to free it.']]);
            }
            if ($other) {
                DB::table('machine_sessions')->where('user_id', $userId)->where('pos_machine_id', '<>', $machine->id)->whereNull('logged_out_at')
                    ->update(['logged_out_at' => now(), 'ended_by' => 'override', 'override_by' => $request->override_by, 'updated_at' => now()]);
                Log::info('Login freed by supervisor', ['user_id' => $userId, 'pos_machine_id' => $machine->id, 'from_machine' => $other->pos_machine_id, 'override_by' => $request->override_by]);
            }
        }
        $this->open($userId, $machine, $request->override_by);
        return response()->json(['success' => true, 'data' => ['allowed' => true, 'checked' => true]]);
    }

    public function ping(Request $request)
    {
        $request->validate(['device_id' => 'required|integer', 'user_id' => 'required|integer']);
        $machine = $this->machine($request);
        if (!$machine) return response()->json(['success' => true]);
        $n = DB::table('machine_sessions')->where('user_id', (int) $request->user_id)->where('pos_machine_id', $machine->id)
            ->whereNull('logged_out_at')->update(['last_seen_at' => now(), 'updated_at' => now()]);
        if (!$n) $this->open((int) $request->user_id, $machine, null); // logged in while offline, or after a restart
        return response()->json(['success' => true]);
    }

    public function end(Request $request)
    {
        $request->validate(['device_id' => 'required|integer', 'user_id' => 'required|integer']);
        $machine = $this->machine($request);
        if ($machine) {
            DB::table('machine_sessions')->where('user_id', (int) $request->user_id)->where('pos_machine_id', $machine->id)
                ->whereNull('logged_out_at')->update(['logged_out_at' => now(), 'ended_by' => 'logout', 'updated_at' => now()]);
        }
        return response()->json(['success' => true]);
    }
}
