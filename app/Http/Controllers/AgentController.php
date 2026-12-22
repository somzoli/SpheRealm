<?php

namespace App\Http\Controllers;

use App\Models\Agent;
use App\Services\AgentPackages;
use App\Services\Agents;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\Rule;
use RuntimeException;

/** What the agents of the computers ask from the panel. */
class AgentController extends Controller
{
    public function __construct(private Agents $agents, private AgentPackages $packages) {}

    public function enroll(Request $request): JsonResponse
    {
        $computer = $request->validate([
            'token' => ['required', 'string', 'max:255'],
            'hostname' => ['required', 'string', 'max:255', 'regex:/^[A-Za-z0-9._-]+$/'],
            'os' => ['required', 'string', 'max:255'],
            'target' => ['required', Rule::in([...array_keys(AgentPackages::TARGETS), AgentPackages::ANDROID])],
        ]);
        try {
            $agent = $this->agents->enroll($computer, $request->ip());
        } catch (RuntimeException $e) {
            abort(403, $e->getMessage());
        }
        Log::info('Agent enrolled', ['computer' => $agent->client->name, 'hostname' => $agent->hostname, 'ip' => $request->ip()]);

        return response()->json(['agent' => $agent->id, 'secret' => $agent->secret, 'name' => $agent->client->name]);
    }

    public function checkIn(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        $state = $request->validate([
            'hostname' => ['required', 'string', 'max:255'],
            'os' => ['required', 'string', 'max:255'],
            'agent' => ['required', 'string', 'max:100'],
            'python' => [$agent->isMobile() ? 'nullable' : 'required', 'string', 'max:100'],
            'problem' => ['nullable', 'string'],
        ]);
        $agent->update([
            'hostname' => $state['hostname'],
            'os' => $state['os'],
            'version' => $state['agent'],
            'python' => $state['python'] ?? null,
            'problem' => mb_substr($state['problem'] ?? '', 0, 1000) ?: null,
            'seen_at' => now(),
        ]);
        $offer = $this->agents->offer($agent);
        if ($agent->update_requested) {
            $agent->update(['update_requested' => false]); // asked for once
        }

        return response()->json([
            'gateway' => $this->agents->gatewayUrl($agent),
            'notice' => config('agent.notice'),
            'ca' => config('agent.ca'),
            'update' => $offer,
        ]);
    }

    /** The agent tells about its device from time to time, so the panel knows it while it is turned off. */
    public function data(Request $request): JsonResponse
    {
        $agent = $this->agent($request);
        $known = $request->validate([
            'name' => ['required', Rule::in(Agents::KEPT)],
            'data' => ['present', 'array'],
        ]);
        $this->agents->keep($agent, $known['name'], $known['data']);

        return response()->json(['kept' => true]);
    }

    public function file(Request $request, string $kind)
    {
        $agent = $this->agent($request);
        $package = $kind === 'agent' ? $this->packages->agent() : $this->packages->python($agent->target);

        return response()->file($package['file'] ?? abort(404), ['Content-Type' => 'application/gzip']);
    }

    private function agent(Request $request): Agent
    {
        return $this->agents->authenticate($request->bearerToken()) ?? abort(401, 'The panel does not know this agent.');
    }
}
