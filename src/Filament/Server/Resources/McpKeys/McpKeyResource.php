<?php

namespace JoanFo\Mcp\Filament\Server\Resources\McpKeys;

use App\Models\Server;
use App\Traits\Filament\CanCustomizePages;
use App\Traits\Filament\CanModifyTable;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\TagsInput;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\PageRegistration;
use Filament\Resources\Resource;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Support\HtmlString;
use JoanFo\Mcp\Filament\Server\Resources\McpKeys\Pages\ListMcpKeys;
use JoanFo\Mcp\Mcp\ToolRegistry;
use JoanFo\Mcp\Models\McpKey;
use JoanFo\Mcp\Models\McpServerSetting;
use JoanFo\Mcp\Services\McpKeyService;

class McpKeyResource extends Resource
{
    use CanCustomizePages;
    use CanModifyTable;

    protected static ?string $model = McpKey::class;

    protected static ?int $navigationSort = 98;

    protected static string|\BackedEnum|null $navigationIcon = 'tabler-plug-connected';

    public static function getNavigationLabel(): string
    {
        return trans('mcp::strings.title');
    }

    public static function getModelLabel(): string
    {
        return trans('mcp::strings.key');
    }

    public static function getPluralModelLabel(): string
    {
        return trans('mcp::strings.keys');
    }

    public static function canAccess(): bool
    {
        /** @var Server|null $server */
        $server = Filament::getTenant();

        if (!$server || !McpServerSetting::isEnabled($server)) {
            return false;
        }

        return user()?->can('mcp.read', $server) ?? false;
    }

    public static function table(Table $table): Table
    {
        return static::defaultTable($table);
    }

    public static function defaultTable(Table $table): Table
    {
        /** @var Server $server */
        $server = Filament::getTenant();

        return $table
            ->query(McpKey::query()->where('server_id', $server->id))
            ->emptyStateHeading(trans('mcp::strings.table.empty'))
            ->emptyStateDescription(trans('mcp::strings.table.empty_description'))
            ->emptyStateIcon('tabler-plug-connected')
            ->columns([
                TextColumn::make('name')
                    ->label(trans('mcp::strings.table.name'))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('type')
                    ->label(trans('mcp::strings.oauth.type'))
                    ->badge()
                    ->state(fn (McpKey $record) => $record->isOAuth() ? trans('mcp::strings.oauth.type_oauth') : trans('mcp::strings.oauth.type_key'))
                    ->color(fn (McpKey $record) => $record->isOAuth() ? 'info' : 'gray'),
                TextColumn::make('identifier')
                    ->label(trans('mcp::strings.table.identifier'))
                    ->badge()
                    ->copyable(),
                TextColumn::make('scopes')
                    ->label(trans('mcp::strings.table.scopes'))
                    ->badge()
                    ->formatStateUsing(fn (McpKey $record) => trans('mcp::strings.table.scope_count', ['count' => count($record->scopeList())]))
                    ->tooltip(fn (McpKey $record) => implode(', ', $record->scopeList())),
                TextColumn::make('user.username')
                    ->label(trans('mcp::strings.table.created_by'))
                    ->visibleFrom('md'),
                TextColumn::make('last_used_at')
                    ->label(trans('mcp::strings.table.last_used'))
                    ->placeholder(trans('mcp::strings.table.never_used'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('expires_at')
                    ->label(trans('mcp::strings.table.expires'))
                    ->placeholder(trans('mcp::strings.table.no_expiry'))
                    ->dateTime()
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(trans('mcp::strings.table.created'))
                    ->dateTime()
                    ->sortable()
                    ->visibleFrom('lg'),
            ])
            ->recordActions([
                DeleteAction::make()
                    ->label(trans('mcp::strings.actions.delete'))
                    ->modalHeading(trans('mcp::strings.actions.delete_heading'))
                    ->modalDescription(trans('mcp::strings.actions.delete_description'))
                    ->authorize(fn () => user()?->can('mcp.delete', $server))
                    ->successNotificationTitle(trans('mcp::strings.notifications.deleted')),
            ]);
    }

    public static function createAction(Server $server): Action
    {
        return Action::make('create')
            ->label(trans('mcp::strings.actions.create'))
            ->icon('tabler-plus')
            ->modalHeading(trans('mcp::strings.actions.create_heading'))
            ->modalSubmitActionLabel(trans('mcp::strings.actions.create'))
            ->authorize(fn () => user()?->can('mcp.create', $server))
            ->schema(static::getFormSchema($server))
            ->action(function (array $data) use ($server) {
                $scopes = array_values(array_filter($data['scopes'] ?? []));

                if ($scopes === []) {
                    Notification::make()
                        ->title(trans('mcp::strings.notifications.no_scopes'))
                        ->danger()
                        ->send();

                    return;
                }

                // Never let a user hand out more than they hold themselves.
                $scopes = array_values(array_filter($scopes, fn (string $scope) => user()?->can($scope, $server)));

                /** @var McpKeyService $service */
                $service = app(McpKeyService::class); // @phpstan-ignore myCustomRules.forbiddenGlobalFunctions

                $result = $service->create(
                    server: $server,
                    user: user(),
                    name: $data['name'],
                    scopes: $scopes,
                    expiresAt: $data['expires_at'] ?? null,
                    allowedIps: $data['allowed_ips'] ?? null,
                );

                Notification::make()
                    ->title(trans('mcp::strings.notifications.created'))
                    ->body(new HtmlString(sprintf(
                        '<p class="mb-2">%s</p><p class="mb-1 text-xs opacity-70">%s</p><code class="block break-all select-all text-xs">%s</code><p class="mt-2 mb-1 text-xs opacity-70">%s</p><code class="block break-all select-all text-xs">%s</code>',
                        e(trans('mcp::strings.notifications.created_body')),
                        e(trans('mcp::strings.token.token')),
                        e($result['token']),
                        e(trans('mcp::strings.token.endpoint')),
                        e(static::endpoint()),
                    )))
                    ->success()
                    ->persistent()
                    ->send();
            });
    }

    /** @return array<int, mixed> */
    public static function getFormSchema(Server $server): array
    {
        return [
            TextInput::make('name')
                ->label(trans('mcp::strings.form.name'))
                ->helperText(trans('mcp::strings.form.name_hint'))
                ->required()
                ->maxLength(191),

            CheckboxList::make('scopes')
                ->label(trans('mcp::strings.form.scopes'))
                ->helperText(trans('mcp::strings.form.scopes_hint'))
                ->options(static::scopeOptions($server))
                ->descriptions(static::scopeDescriptions($server))
                ->columns(2)
                ->bulkToggleable()
                ->required(),

            DateTimePicker::make('expires_at')
                ->label(trans('mcp::strings.form.expires_at'))
                ->helperText(trans('mcp::strings.form.expires_at_hint'))
                ->native(false)
                ->minDate(now()),

            TagsInput::make('allowed_ips')
                ->label(trans('mcp::strings.form.allowed_ips'))
                ->helperText(trans('mcp::strings.form.allowed_ips_hint'))
                ->placeholder('203.0.113.10'),
        ];
    }

    /**
     * Scopes the current user is able to hand out, labelled with the panel's own
     * permission translations.
     *
     * @return array<string, string>
     */
    public static function scopeOptions(Server $server): array
    {
        $options = [];

        foreach (self::grantableScopes($server) as $scope) {
            [$group, $permission] = explode('.', $scope, 2);

            $options[$scope] = str($group)->headline() . ': ' . str($permission)->replace('-', ' ')->headline();
        }

        return $options;
    }

    /** @return array<string, string> */
    public static function scopeDescriptions(Server $server): array
    {
        $descriptions = [];

        foreach (self::grantableScopes($server) as $scope) {
            [$group, $permission] = explode('.', $scope, 2);

            $key = 'server/user.permissions.' . $group . '_' . str($permission)->replace('-', '_');
            $translated = trans($key);

            if ($translated !== $key) {
                $descriptions[$scope] = $translated;
            }
        }

        return $descriptions;
    }

    /** @return string[] */
    private static function grantableScopes(Server $server): array
    {
        /** @var ToolRegistry $registry */
        $registry = app(ToolRegistry::class); // @phpstan-ignore myCustomRules.forbiddenGlobalFunctions

        return array_values(array_filter(
            $registry->scopes(),
            fn (string $scope) => user()?->can($scope, $server) ?? false,
        ));
    }

    public static function endpoint(): string
    {
        return McpKeyService::endpoint();
    }

    /** @return array<string, PageRegistration> */
    public static function getDefaultPages(): array
    {
        return [
            'index' => ListMcpKeys::route('/'),
        ];
    }
}
