<?php

namespace App\Http\Controllers;

use App\Services\OperationalHeartbeat;
use Illuminate\Support\Facades\DB;

class ReadinessController extends Controller
{
    public function __invoke()
    {
        $heartbeat = app(OperationalHeartbeat::class);
        $release = $heartbeat->release();
        try {
            $fresh = ! in_array(config('queue.default'), ['sync', 'null'], true) && DB::table('operational_heartbeats')
                ->whereIn('component', [$heartbeat->component('scheduler', $release), $heartbeat->component('queue', $release)])
                ->where('last_seen_at', '>=', now()->subMinutes(5))->count() === 2;
        } catch (\Throwable) {
            $fresh = false;
        }

        $body = ['status' => $fresh ? 'ok' : 'unavailable'];
        if ($release !== null) {
            $body['release'] = $release;
        }

        return response()->json($body, $fresh ? 200 : 503)
            ->header('Cache-Control', 'no-store');
    }
}
