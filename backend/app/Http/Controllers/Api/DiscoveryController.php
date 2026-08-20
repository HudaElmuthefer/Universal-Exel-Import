<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\Discovery\FilesystemBrowserService;
use App\Services\Discovery\LocalTargetDiscoveryService;
use App\Services\Discovery\RemoteTargetDiscoveryService;
use Illuminate\Http\Request;

class DiscoveryController extends Controller
{
    public function browse(Request $request, FilesystemBrowserService $service)
    {
        $path = $request->query('path');
        return response()->json($service->list($path));
    }

    public function local(Request $request, LocalTargetDiscoveryService $service)
    {
        $validated = $request->validate(['path' => ['required', 'string']]);
        return response()->json($service->analyze($validated['path']));
    }

    public function remote(Request $request, RemoteTargetDiscoveryService $service)
    {
        $validated = $request->validate(['url' => ['required', 'string']]);
        return response()->json($service->analyze($validated['url']));
    }
}
