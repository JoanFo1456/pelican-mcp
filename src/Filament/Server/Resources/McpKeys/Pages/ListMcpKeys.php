<?php

namespace JoanFo\Mcp\Filament\Server\Resources\McpKeys\Pages;

use App\Models\Server;
use App\Traits\Filament\CanCustomizeHeaderActions;
use App\Traits\Filament\CanCustomizeHeaderWidgets;
use Filament\Facades\Filament;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\HtmlString;
use JoanFo\Mcp\Filament\Server\Resources\McpKeys\McpKeyResource;

class ListMcpKeys extends ListRecords
{
    use CanCustomizeHeaderActions;
    use CanCustomizeHeaderWidgets;

    protected static string $resource = McpKeyResource::class;

    public function getBreadcrumbs(): array
    {
        return [];
    }

    public function getTitle(): string|Htmlable
    {
        return trans('mcp::strings.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return new HtmlString(sprintf(
            '<p class="mb-3">%s</p>'
            . (config('mcp.oauth.enabled') ? '<p class="mb-3">' . e(trans('mcp::strings.oauth.connection_help')) . '</p>' : '')
            . '<dl class="grid gap-1 text-sm sm:grid-cols-[10rem_1fr]">'
            . '<dt class="opacity-70">%s</dt><dd><code class="select-all break-all">%s</code></dd>'
            . '<dt class="opacity-70">%s</dt><dd>%s</dd>'
            . '<dt class="opacity-70">%s</dt><dd><code class="select-all">%s</code></dd>'
            . '<dt class="opacity-70">%s</dt><dd>%s</dd>'
            . '</dl>',
            e(trans('mcp::strings.connection.help')),
            e(trans('mcp::strings.connection.endpoint')),
            e(McpKeyResource::endpoint()),
            e(trans('mcp::strings.connection.transport')),
            e(trans('mcp::strings.connection.transport_value')),
            e(trans('mcp::strings.connection.auth')),
            e(trans('mcp::strings.connection.auth_value')),
            e(trans('mcp::strings.connection.server_name')),
            e($server->name),
        ));
    }

    /** @return array<int, mixed> */
    protected function getDefaultHeaderActions(): array
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return [
            McpKeyResource::createAction($server),
        ];
    }
}
