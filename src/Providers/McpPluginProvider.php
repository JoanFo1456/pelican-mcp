<?php

namespace JoanFo\Mcp\Providers;

use App\Enums\TabPosition;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Http\Middleware\TrackUserSession;
use App\Models\Server;
use App\Models\Subuser;
use App\Models\User;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Session\Middleware\AuthenticateSession;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use JoanFo\Mcp\Filament\Server\Resources\McpKeys\McpKeyResource;
use JoanFo\Mcp\Http\Controllers\McpController;
use JoanFo\Mcp\Http\Controllers\OAuthConsentController;
use JoanFo\Mcp\Http\Controllers\OAuthController;
use JoanFo\Mcp\Http\Middleware\AllowCors;
use JoanFo\Mcp\Http\Middleware\AuthenticateMcpKey;
use JoanFo\Mcp\Mcp\ToolRegistry;
use JoanFo\Mcp\Models\McpKey;
use JoanFo\Mcp\Models\McpServerSetting;
use JoanFo\Mcp\Services\McpKeyService;

class McpPluginProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton(ToolRegistry::class);

        Subuser::registerCustomPermissions(
            name: 'mcp',
            permissions: ['read', 'create', 'delete'],
            translationPrefix: 'mcp::permissions',
            icon: 'tabler-plug-connected',
            hidden: false,
        );
    }

    public function boot(): void
    {
        $this->registerRoutes();
        $this->registerAdminTab();
        $this->registerGrantRevocation();
    }

    /**
     * Ends OAuth grants as soon as the access they were based on changes, rather
     * than at the next refresh.
     */
    private function registerGrantRevocation(): void
    {
        Subuser::deleted(fn (Subuser $subuser) => McpKeyService::revokeGrants($subuser->user_id, $subuser->server_id));

        Subuser::updated(function (Subuser $subuser) {
            if ($subuser->wasChanged('permissions') && !in_array('mcp.create', (array) $subuser->permissions, true)) {
                McpKeyService::revokeGrants($subuser->user_id, $subuser->server_id);
            }
        });

        User::updated(function (User $user) {
            if ($user->wasChanged('password')) {
                McpKeyService::revokeGrants($user->id);
            }
        });

        Server::updated(function (Server $server) {
            if ($server->wasChanged('owner_id')) {
                McpKeyService::revokeGrants((int) $server->getOriginal('owner_id'), $server->id);
            }
        });
    }

    private function registerRoutes(): void
    {
        $path = trim((string) config('mcp.path', 'api/mcp'), '/');

        Route::prefix($path)
            ->middleware([AllowCors::class, AuthenticateMcpKey::class])
            ->group(function () {
                Route::post('/', [McpController::class, 'handle'])->name('mcp.rpc');
                Route::get('/', [McpController::class, 'stream'])->name('mcp.stream');
                Route::delete('/', [McpController::class, 'end'])->name('mcp.end');
            });

        if (config('mcp.oauth.enabled')) {
            $this->registerOAuthRoutes($path, trim((string) config('mcp.oauth.path', 'mcp/oauth'), '/'));
        }
    }

    private function registerOAuthRoutes(string $path, string $oauth): void
    {
        foreach (['register', 'token', 'authorize'] as $name) {
            RateLimiter::for("mcp-oauth-$name", fn (Request $request) => Limit::perMinute((int) config("mcp.oauth.{$name}_rate", 60))->by($request->ip()));
        }

        Route::middleware(AllowCors::class)->group(function () use ($path, $oauth) {
            // Preflight requests for every route a browser based client may call.
            foreach ([$path, "$oauth/register", "$oauth/token", "$oauth/revoke"] as $uri) {
                Route::options($uri, fn () => new Response('', Response::HTTP_NO_CONTENT));
            }

            Route::get('.well-known/oauth-protected-resource/' . $path, [OAuthController::class, 'resourceMetadata'])->name('mcp.oauth.resource');
            Route::get('.well-known/oauth-protected-resource', [OAuthController::class, 'resourceMetadata']);
            Route::get('.well-known/oauth-authorization-server', [OAuthController::class, 'serverMetadata'])->name('mcp.oauth.metadata');
            // Clients fall back to OpenID discovery, the only form reachable when APP_URL has a path.
            Route::get('.well-known/openid-configuration', [OAuthController::class, 'serverMetadata']);

            Route::post("$oauth/register", [OAuthController::class, 'register'])->middleware('throttle:mcp-oauth-register')->name('mcp.oauth.register');
            Route::post("$oauth/token", [OAuthController::class, 'token'])->middleware('throttle:mcp-oauth-token')->name('mcp.oauth.token');
            Route::post("$oauth/revoke", [OAuthController::class, 'revoke'])->middleware('throttle:mcp-oauth-token')->name('mcp.oauth.revoke');
        });

        Route::middleware(['web', AuthenticateSession::class, TrackUserSession::class . ':web', 'throttle:mcp-oauth-authorize'])
            ->group(function () use ($oauth) {
                Route::get("$oauth/authorize", [OAuthConsentController::class, 'authorize'])->name('mcp.oauth.authorize');
                Route::get("$oauth/consent", [OAuthConsentController::class, 'show'])->name('mcp.oauth.consent');
                Route::post("$oauth/consent", [OAuthConsentController::class, 'decide']);
            });
    }

    /**
     * Adds an "MCP" tab to the admin server edit page through the panel's own
     * tab hook, so no core file is touched.
     */
    private function registerAdminTab(): void
    {
        EditServer::registerCustomTabs(
            TabPosition::After,
            Tab::make('mcp')
                ->label(trans('mcp::strings.admin.tab'))
                ->icon('tabler-plug-connected')
                ->schema([
                    Text::make(trans('mcp::strings.admin.description'))
                        ->columnSpanFull(),

                    Toggle::make('mcp_enabled')
                        ->label(trans('mcp::strings.admin.enabled'))
                        ->helperText(trans('mcp::strings.admin.enabled_hint'))
                        ->inline(false)
                        ->columnSpanFull()
                        // Not a column on servers, so keep it out of the save payload
                        // and read/write the plugin's own table instead.
                        ->dehydrated(false)
                        ->live()
                        ->afterStateHydrated(function (Toggle $component, ?Server $record) {
                            $component->state(McpServerSetting::isEnabled($record));
                        })
                        ->afterStateUpdated(function ($state, ?Server $record) {
                            if (!$record) {
                                return;
                            }

                            $state = (bool) $state;

                            McpServerSetting::setEnabled($record, $state);

                            Notification::make()
                                ->title($state
                                    ? trans('mcp::strings.admin.enabled_notification')
                                    : trans('mcp::strings.admin.disabled_notification'))
                                ->success()
                                ->send();
                        }),

                    Text::make(fn (?Server $record) => new HtmlString($this->summary($record)))
                        ->columnSpanFull()
                        ->visible(fn (?Server $record) => McpServerSetting::isEnabled($record)),
                ]),
        );
    }

    private function summary(?Server $server): string
    {
        if (!$server) {
            return '';
        }

        $count = McpKey::query()->where('server_id', $server->id)->count();
        $label = e(trans('mcp::strings.admin.active_keys'));
        $link = e(McpKeyResource::getUrl(panel: 'server', tenant: $server));
        $open = e(trans('mcp::strings.admin.open_page'));

        return "$label: <strong>$count</strong> &mdash; <a class=\"underline\" href=\"$link\">$open</a>";
    }
}
