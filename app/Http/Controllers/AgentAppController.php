<?php

namespace App\Http\Controllers;

use App\Services\AgentPackages;
use App\Services\Agents;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

/**
 * What a phone opens from the QR code of the Settings page: the app, and a link that enrolls it.
 * Nobody is signed in on the phone. Nothing here is secret: the token is in the fragment of the
 * address, which the browser does not send.
 */
class AgentAppController extends Controller
{
    public function __construct(private AgentPackages $packages) {}

    public function show(): Response
    {
        return response()->view('agent-app.show', ['server' => Agents::url(), 'app' => $this->packages->android()])
            ->header('Referrer-Policy', 'no-referrer')->header('Cache-Control', 'no-store');
    }

    public function download(): BinaryFileResponse
    {
        $app = $this->packages->android();

        return response()->download($app['file'] ?? abort(404), "spherealm-agent-{$app['version']}.apk", ['Content-Type' => 'application/vnd.android.package-archive']);
    }
}
