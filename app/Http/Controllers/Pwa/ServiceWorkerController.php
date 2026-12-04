<?php

namespace App\Http\Controllers\Pwa;

use App\Http\Controllers\Controller;
use Illuminate\Http\Response;

/**
 * Serves the built service worker from the site root so its scope covers the whole app.
 */
class ServiceWorkerController extends Controller
{
    /**
     * Return the compiled worker prefixed with an id derived from the Vite manifest.
     *
     * The id changes with every frontend build, which changes the worker bytes and
     * makes browsers install the new worker and refresh the precached shell.
     */
    public function show(): Response
    {
        $worker = public_path('build/sw.js');
        $manifest = public_path('build/manifest.json');

        abort_unless(is_file($worker) && is_file($manifest), 404);

        $buildId = md5((string) file_get_contents($manifest));

        return response('self.BUILD_ID = '.json_encode($buildId).";\n".file_get_contents($worker), 200, [
            'Content-Type' => 'text/javascript; charset=UTF-8',
            'Service-Worker-Allowed' => '/',
            'Cache-Control' => 'no-cache, max-age=0',
        ]);
    }
}
