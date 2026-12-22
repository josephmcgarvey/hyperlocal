<?php

namespace App\Http\Controllers;

use Illuminate\Http\Response;

/**
 * Serves the agent installer, with this control plane's own URL baked in.
 *
 * The point is that a machine needs one command and no prior knowledge:
 *
 *     curl -fsSL https://control.example/install | sudo sh -s -- --token hl_…
 *
 * Public and unauthenticated by necessity — it runs before the device has any
 * credential. It discloses only the URL the caller already typed to reach it.
 */
class InstallScriptController extends Controller
{
    public function shell(): Response
    {
        return $this->script('agent.sh', 'text/x-shellscript');
    }

    /**
     * Sets up a Mac from nothing: Homebrew, the PATH, then the agent installer.
     */
    public function mac(): Response
    {
        return $this->script('mac.zsh', 'text/plain');
    }

    public function powershell(): Response
    {
        return $this->script('agent.ps1', 'text/plain');
    }

    private function script(string $name, string $contentType): Response
    {
        $body = str_replace(
            '__SERVER_URL__',
            rtrim(config('app.url'), '/'),
            (string) file_get_contents(resource_path("install/{$name}")),
        );

        return response($body, 200, [
            'Content-Type' => $contentType.'; charset=utf-8',

            // A stale installer would hand out an old download URL long after
            // the control plane moved, so this is deliberately not cached.
            'Cache-Control' => 'no-store',
        ]);
    }
}
