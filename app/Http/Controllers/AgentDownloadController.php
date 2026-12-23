<?php

namespace App\Http\Controllers;

use App\Models\SystemSetting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpKernel\Exception\HttpException;

/**
 * Hands the installer the right agent build for the machine it is running on.
 *
 * The repository is private, so its release assets cannot be fetched with an
 * anonymous curl. Rather than put a GitHub credential on every device, the
 * control plane holds one and resolves the asset on the device's behalf.
 *
 * Deliberately unauthenticated. Gating this on an enrollment token was the
 * first design, and it is incompatible with joining by device code: a machine
 * downloads the agent before it has anything at all. The binary is a client
 * program containing no credentials — the private repository protects the
 * source, not this artefact — so requiring a token bought nothing and cost the
 * token-free join. The route stays rate limited.
 *
 * Upstream failures are reported as 424 rather than 502. Laravel Cloud sits
 * behind an edge proxy that replaces the body of a 5xx from the origin with its
 * own "error code: 502" page, so a message explaining what to fix never reached
 * the operator — the whole point of writing one. A 4xx passes through intact.
 *
 * It redirects rather than proxies. GitHub answers an asset request with a
 * short-lived signed URL, and handing that straight to the caller keeps a
 * 6 MB download out of PHP entirely — which matters on a platform billing for
 * request time and offering no persistent disk to cache into.
 */
class AgentDownloadController extends Controller
{
    /**
     * Builds the release workflow publishes, per component. Also an allow-list:
     * both values reach an asset name, so neither may be free text.
     *
     * The relay is Linux-only. It wants a public address and a stable host,
     * which is not a description of a laptop.
     */
    private const PLATFORMS = [
        'agent' => [
            'linux-amd64', 'linux-arm64',
            'darwin-amd64', 'darwin-arm64',
            'windows-amd64', 'windows-arm64',
        ],
        'relay' => [
            'linux-amd64', 'linux-arm64',
        ],
    ];

    public function __invoke(Request $request, string $platform, string $component = 'agent'): RedirectResponse
    {
        if (! in_array($platform, self::PLATFORMS[$component] ?? [], true)) {
            abort(404);
        }

        $repository = SystemSetting::read('agent.github_repo');
        $token = SystemSetting::read('agent.github_token');

        if (blank($repository) || blank($token)) {
            throw new HttpException(424, 'Downloads are not configured. Set the release repository and access token under System settings, Agents.');
        }

        $tag = SystemSetting::read('agent.release_tag') ?: 'latest';
        $name = "hyperlocal-{$component}-{$platform}".(str_starts_with($platform, 'windows-') ? '.exe' : '');

        return redirect()->away($this->assetUrl($repository, $token, $tag, $name));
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
            // Every one of these arrived as the same opaque 502 at first, which
            // left an operator with a broken install and nothing to act on. The
            // cause is knowable, so it is reported. The token is never echoed.
            $reason = match ($release->status()) {
                401 => 'the release access token was rejected — it may be wrong or expired',
                403 => 'the release access token lacks permission, or the API rate limit was hit',
                404 => "no repository '{$repository}'".($tag === 'latest' ? '' : " or tag '{$tag}'").' was visible to that token — check the name, and that the token grants Contents: Read-only on it',
                default => 'the release could not be read (HTTP '.$release->status().')',
            };

            Log::warning('Agent download failed to resolve a release', [
                'repository' => $repository,
                'tag' => $tag,
                'github_status' => $release->status(),
            ]);

            throw new HttpException(424, 'Could not read the agent release: '.$reason.'.');
        }

        $asset = collect($release->json('assets') ?? [])->firstWhere('name', $name);

        if ($asset === null) {
            $published = collect($release->json('assets') ?? [])->pluck('name')->implode(', ');

            throw new HttpException(404, "That release publishes no build named {$name}. It has: ".($published ?: 'no assets at all').'.');
        }

        // The asset's own API address, as the release reports it, rather than
        // one built from the configured name: after a repository is renamed,
        // the old name still finds the release, but only through a redirect.
        $url = $asset['url'] ?? "https://api.github.com/repos/{$repository}/releases/assets/{$asset['id']}";

        // Redirects are not followed automatically. GitHub answers with a 302
        // to a signed storage URL, and following it would forward the
        // Authorization header to storage, which rejects the request.
        //
        // A redirect back to api.github.com is a different thing: a renamed or
        // moved repository answers 301 or 307 with another API address. That
        // address returns JSON describing the file, not the file, so handing it
        // to the installer installed JSON as the agent. Those hops are followed
        // here, with the token, until GitHub points somewhere that serves bytes.
        for ($hop = 0; $hop < 5; $hop++) {
            $response = Http::withToken($token)
                ->withHeaders(['Accept' => 'application/octet-stream'])
                ->withoutRedirecting()
                ->timeout(10)
                ->get($url);

            $location = $response->header('Location');

            if (blank($location)) {
                throw new HttpException(424, 'The release did not return a download location (HTTP '.$response->status().').');
            }

            if (parse_url($location, PHP_URL_HOST) !== 'api.github.com') {
                return $location;
            }

            $url = $location;
        }

        throw new HttpException(424, 'The release download redirected too many times. Check the repository name under System settings, Agents.');
    }
}
