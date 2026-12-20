<?php

namespace App\Http\Controllers;

use App\Filament\Support\AdActions;
use App\Models\Client;
use App\Services\AgentPackages;
use App\Services\Agents;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/** Makes the installer that was asked for on the Settings page, with a token of its own. */
class AgentInstallerController extends Controller
{
    public function __invoke(Request $request, string $ticket, Agents $agents, AgentPackages $packages)
    {
        abort_unless(AdActions::canManage(), 403);
        $order = Cache::pull("agents.installer.$ticket");
        abort_unless($order && $order['user'] === $request->user()->getKey(), 404);

        $client = $order['client'] ? Client::findOrFail($order['client']) : null;
        [$path, $name] = $packages->installer($order['target'], [
            'server' => $order['url'],
            'token' => $agents->createEnrollment($client, $order['uses'], $order['days']),
            'ca' => config('agent.ca'),
            'notice' => config('agent.notice'),
        ]);
        Log::info('Agent installer downloaded', ['by' => $request->user()->name, 'system' => $order['target'], 'computer' => $client?->name, 'uses' => $order['uses']]);

        return response()->download($path, $name, ['Cache-Control' => 'no-store'])->deleteFileAfterSend();
    }
}
