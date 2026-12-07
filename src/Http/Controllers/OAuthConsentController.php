<?php

namespace JoanFo\Mcp\Http\Controllers;

use App\Http\Middleware\RequireTwoFactorAuthentication;
use App\Models\Server;
use App\Models\User;
use Filament\Auth\MultiFactor\MultiFactorChallenge;
use Filament\Facades\Filament;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use JoanFo\Mcp\Filament\Server\Resources\McpKeys\McpKeyResource;
use JoanFo\Mcp\Mcp\ToolRegistry;
use JoanFo\Mcp\Models\McpOAuthClient;
use JoanFo\Mcp\Services\OAuthException;
use JoanFo\Mcp\Services\OAuthService;

/**
 * The browser side of the flow: sign in with the normal panel login, pick one
 * server and the permissions, then allow or deny.
 */
class OAuthConsentController
{
    private const SessionKey = 'mcp_oauth_requests';

    private const MaxPending = 5;

    public function __construct(
        private readonly OAuthService $oauth,
        private readonly ToolRegistry $registry,
    ) {}

    public function authorize(Request $request): Response|RedirectResponse
    {
        try {
            $pending = $this->oauth->validateAuthorizationRequest($request->query());
        } catch (OAuthException $exception) {
            return $this->errorPage($exception->description);
        }

        // Anyone can register a redirect URI, so never bounce a visitor there
        // before they have seen the consent page (RFC 9700 section 4.11.2).
        if ($pending['error'] !== null) {
            return $this->errorPage((string) $pending['error_description']);
        }

        /** @var User|null $user */
        $user = $request->user();

        if (!$user) {
            return redirect()->guest(route('filament.app.auth.login'));
        }

        Filament::setCurrentPanel(Filament::getPanel('app'));

        if (RequireTwoFactorAuthentication::isRequiredFor($user) && !MultiFactorChallenge::make()->hasEnabledProviders($user)) {
            return redirect()->guest(Filament::getSetUpRequiredMultiFactorAuthenticationUrl());
        }

        $id = Str::random(32);
        $requests = array_slice((array) $request->session()->get(self::SessionKey, []), -(self::MaxPending - 1), null, true);
        $requests[$id] = [...$pending, 'user_id' => $user->id, 'expires_at' => now()->addMinutes(10)->getTimestamp()];
        $request->session()->put(self::SessionKey, $requests);

        return redirect()->route('mcp.oauth.consent', ['request' => $id]);
    }

    public function show(Request $request): Response
    {
        [$id, $pending, $user] = $this->pending($request);

        if ($pending === null || $user === null) {
            return $this->errorPage(trans('mcp::strings.oauth.expired'));
        }

        /** @var McpOAuthClient|null $client */
        $client = McpOAuthClient::query()->find($pending['client_id']);
        if (!$client) {
            return $this->errorPage(trans('mcp::strings.oauth.expired'));
        }

        $servers = $this->oauth->eligibleServers($user);
        $server = $servers->count() === 1
            ? $servers->first()
            : $servers->first(fn (Server $server) => $server->uuid === $request->query('server'));

        return $this->page('mcp::oauth.consent', [
            'requestId' => $id,
            'client' => $client,
            'user' => $user,
            'redirectHost' => $this->redirectLabel($pending['redirect_uri']),
            'loopback' => $this->oauth->isLoopback($pending['redirect_uri']),
            'servers' => $servers,
            'server' => $server,
            'scopes' => $server ? McpKeyResource::scopeOptions($server) : [],
            'descriptions' => $server ? McpKeyResource::scopeDescriptions($server) : [],
            'selected' => $pending['scopes'],
            'destructive' => $this->registry->destructiveScopes(),
        ]);
    }

    public function decide(Request $request): Response|RedirectResponse
    {
        [$id, $pending, $user] = $this->pending($request);

        if ($pending === null || $user === null) {
            return $this->errorPage(trans('mcp::strings.oauth.expired'));
        }

        // Single use: a pending request is gone once decided either way.
        $requests = (array) $request->session()->get(self::SessionKey, []);
        unset($requests[$id]);
        $request->session()->put(self::SessionKey, $requests);

        $deny = fn (string $error, string $description) => redirect()->away($this->oauth->redirectUrl($pending['redirect_uri'], [
            'error' => $error,
            'error_description' => $description,
            'state' => $pending['state'],
        ]));

        if ($request->input('decision') !== 'allow') {
            return $deny('access_denied', 'The user denied access.');
        }

        $server = $this->oauth->eligibleServers($user)->first(fn (Server $server) => $server->uuid === $request->input('server'));

        if (!$server) {
            return $deny('access_denied', 'No server was selected.');
        }

        $requested = array_filter((array) $request->input('scopes', []), 'is_string');
        $scopes = array_values(array_intersect($this->oauth->grantableScopes($user, $server), $requested));

        if ($scopes === []) {
            return $deny('access_denied', 'No permissions were granted.');
        }

        $code = $this->oauth->issueCode($pending, $user, $server, $scopes);

        return redirect()->away($this->oauth->redirectUrl($pending['redirect_uri'], [
            'code' => $code,
            'state' => $pending['state'],
        ]));
    }

    /**
     * @return array{0: string, 1: array{client_id: int, redirect_uri: string, state: ?string, code_challenge: string, resource: ?string, scopes: string[]}|null, 2: User|null}
     */
    private function pending(Request $request): array
    {
        $id = (string) $request->input('request', '');
        $pending = ((array) $request->session()->get(self::SessionKey, []))[$id] ?? null;

        /** @var User|null $user */
        $user = $request->user();

        if (!is_array($pending) || !$user || $pending['user_id'] !== $user->id || $pending['expires_at'] < now()->getTimestamp()) {
            return [$id, null, null];
        }

        return [$id, $pending, $user];
    }

    private function redirectLabel(string $uri): string
    {
        $parts = parse_url($uri);

        return is_array($parts) && isset($parts['host'])
            ? $parts['host'] . (isset($parts['port']) ? ':' . $parts['port'] : '')
            : ($parts['scheme'] ?? $uri) . ':';
    }

    private function errorPage(string $message): Response
    {
        return $this->page('mcp::oauth.error', ['message' => $message], Response::HTTP_BAD_REQUEST);
    }

    /** @param  array<string, mixed>  $data */
    private function page(string $view, array $data, int $status = Response::HTTP_OK): Response
    {
        return new Response(view($view, $data)->render(), $status, [
            'Content-Security-Policy' => "frame-ancestors 'none'",
            'X-Frame-Options' => 'DENY',
            'Cache-Control' => 'no-store',
            'Referrer-Policy' => 'no-referrer',
        ]);
    }
}
