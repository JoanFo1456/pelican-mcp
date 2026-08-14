<?php

namespace Joanfo\Mcp;

use Filament\Contracts\Plugin;
use Filament\Panel;

class McpPlugin implements Plugin
{
    public function getId(): string
    {
        return 'mcp';
    }

    public function register(Panel $panel): void
    {
        if ($panel->getId() !== 'server') {
            return;
        }

        $panel->discoverResources(
            plugin_path($this->getId(), 'src/Filament/Server/Resources'),
            'Joanfo\\Mcp\\Filament\\Server\\Resources',
        );
    }

    public function boot(Panel $panel): void {}
}
