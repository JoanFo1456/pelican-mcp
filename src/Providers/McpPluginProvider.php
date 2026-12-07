<?php

namespace JoanFo\Mcp\Providers;

use App\Enums\TabPosition;
use App\Filament\Admin\Resources\Servers\Pages\EditServer;
use App\Models\Server;
use App\Models\Subuser;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Text;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\HtmlString;
use Illuminate\Support\ServiceProvider;
use JoanFo\Mcp\Filament\Server\Resources\McpKeys\McpKeyResource;
use JoanFo\Mcp\Http\Controllers\McpController;
use JoanFo\Mcp\Http\Middleware\AuthenticateMcpKey;
use JoanFo\Mcp\Mcp\ToolRegistry;
use JoanFo\Mcp\Models\McpKey;
use JoanFo\Mcp\Models\McpServerSetting;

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
    }

    private function registerRoutes(): void
    {
        $path = trim((string) config('mcp.path', 'api/mcp'), '/');

        Route::prefix($path)
            ->middleware([AuthenticateMcpKey::class])
            ->group(function () {
                Route::post('/', [McpController::class, 'handle'])->name('mcp.rpc');
                Route::get('/', [McpController::class, 'stream'])->name('mcp.stream');
                Route::delete('/', [McpController::class, 'end'])->name('mcp.end');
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
