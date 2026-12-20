<?php

namespace App\Http\Controllers;

use App\Filament\Resources\ClientResource;
use App\Services\RemoteAccess;
use Illuminate\Http\Request;

class ConsoleController extends Controller
{
    public function __invoke(Request $request, string $ticket, RemoteAccess $remote)
    {
        $session = $remote->redeemTicket($request->user(), $ticket);
        if (! $session) {
            // Reloaded or expired: credentials are not kept, so the login has to be given again.
            return redirect(ClientResource::getUrl());
        }

        $default = ($request->isSecure() ? 'wss' : 'ws').'://'.$request->getHttpHost().'/remote-gateway';

        return response()->view('console', [
            'name' => $session['name'],
            'client' => $session['client'],
            'protocol' => $session['connection']['type'],
            'url' => config('remote.url') ?: $default,
            'query' => $remote->gatewayQuery($session['connection'], $session['agent']),
            'back' => ClientResource::getUrl(),
        ])->header('Cache-Control', 'no-store');
    }
}
