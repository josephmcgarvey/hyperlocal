<?php

namespace App\Http\Controllers;

use App\Models\EnrollmentToken;
use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Hands the installer the right agent build for the machine it is running on.
 *
 * The repository is private, so its release assets cannot be fetched with an
 * anonymous curl. Rather than put a GitHub credential on every device, the
 * control plane holds one and resolves the asset on the device's behalf.
 *
 * It redirects rather than proxies. GitHub answers an asset request with a
 * short-lived signed URL, and handing that straight to the caller keeps a
 * 6 MB download out of PHP entirely — which matters on a platform billing for
 * request time and offering no persistent disk to cache into.
 */
class AgentDownloadController extends Controller
{
    /**
     * Builds the release workflow publishes. Also an allow-list: the value
     * reaches an asset name, so it must never be free text.
     */
    private const PLATFORMS = [
        'linux-amd64', 'linux-arm64',
        'darwin-amd64', 'darwin-arm64',
        'windows-amd64', 'windows-arm64',
    ];

    public function __invoke(Request $request, string $platform): RedirectResponse
    {
        if (! in_array($platform, self::PLATFORMS, true)) {
            abort(404);
        }

        $this->authorizeDownload($request);

        $repository = SystemSetting::read('agent.github_repo');
        $token = SystemSetting::read('agent.github_token');

        if (blank($repository) || blank($token)) {
            throw new HttpException(503, 'Agent downloads are not configured. Set the agent repository and token in system settings.');
        }

        $tag = SystemSetting::read('agent.release_tag') ?: 'latest';
        $name = 'hyperlocal-agent-'.$platform.(str_starts_with($platform, 'windows-') ? '.exe' : '');

        return redirect()->away($this->assetUrl($repository, $token, $tag, $name));
    }

    /**
     * A device downloading for the first time has only its enrollment token, so
     * that is what is accepted here. The token is checked, never consumed —
     * downloading a binary is not enrolling, and a failed install must not burn
     * a use.
     *
     * Every rejection is reported identically, so this endpoint cannot be used
     * to discover which tokens exist.
     */
    private function authorizeDownload(Request $request): void
    {
        $plaintext = (string) ($request->query('token') ?? $request->bearerToken());

        if ($plaintext === '') {
            abort(401, 'An enrollment token is required.');
        }

        $token = EnrollmentToken::query()
            ->where('token_hash', EnrollmentToken::hashPlaintext($plaintext))
            ->first();

        if ($token === null || ! $token->isUsable()) {
            abort(401, 'An enrollment token is required.');
        }
    }

    /**
     * Resolve a release asset to the signed URL GitHub redirects to.
     */
    private function assetUrl(string $repository, string $token, string $tag, string $name): string
    {
        $path = $tag === 'latest' ? 'releases/latest' : 'releases/tags/'.rawurlencode($tag);

        $release = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/vnd.github+json'])
            ->timeout(10)
            ->get("https://api.github.com/repos/{$repository}/{$path}");

        if (! $release->successful()) {
            throw new HttpException(502, 'Could not reach the release for this agent.');
        }

        $assetId = collect($release->json('assets') ?? [])
            ->firstWhere('name', $name)['id'] ?? null;

        if ($assetId === null) {
            throw new HttpException(404, "No published build named {$name}.");
        }

        // Redirects are not followed on purpose. GitHub answers with a 302 to
        // a signed URL, and following it would forward the Authorization header
        // to storage, which rejects the request.
        $asset = Http::withToken($token)
            ->withHeaders(['Accept' => 'application/octet-stream'])
            ->withoutRedirecting()
            ->timeout(10)
            ->get("https://api.github.com/repos/{$repository}/releases/assets/{$assetId}");

        $location = $asset->header('Location');

        if (blank($location)) {
            throw new HttpException(502, 'The release did not return a download location.');
        }

        return $location;
    }
}
