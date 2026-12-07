<?php

namespace JoanFo\Mcp\Handlers;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\EggVariable;
use App\Models\ServerVariable;
use App\Services\Servers\StartupCommandService;
use Illuminate\Support\Facades\Validator;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

class StartupHandler extends Handler
{
    public function __construct(private readonly StartupCommandService $startupCommandService) {}

    /** @return McpTool[] */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'startup_get',
                title: 'Get startup configuration',
                description: 'Returns the startup command, the selected docker image and every startup variable with its current value and validation rules.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::StartupRead,
                handler: fn (array $arguments, McpContext $context) => $this->get($context),
                readOnly: true,
            ),

            new McpTool(
                name: 'startup_set_variable',
                title: 'Set startup variable',
                description: 'Changes one startup variable. Use startup_get first to see the allowed values and rules. The server must be restarted for the change to take effect.',
                inputSchema: $this->schema([
                    'key' => $this->string('Environment variable name, e.g. "SERVER_JARFILE".'),
                    'value' => $this->string('The new value.'),
                ], ['key', 'value']),
                permission: SubuserPermission::StartupUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->setVariable($arguments, $context),
            ),

            new McpTool(
                name: 'startup_set_docker_image',
                title: 'Set docker image',
                description: 'Selects one of the docker images offered by the egg of this server.',
                inputSchema: $this->schema([
                    'image' => $this->string('The image to use. Must be one of the images returned by startup_get.'),
                ], ['image']),
                permission: SubuserPermission::StartupDockerImage,
                handler: fn (array $arguments, McpContext $context) => $this->setImage($arguments, $context),
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function get(McpContext $context): array
    {
        $server = $context->server;

        $variables = $server->variables()
            ->where('user_viewable', true)
            ->orderBy('sort')
            ->get()
            ->map(fn (EggVariable $variable) => [
                'name' => $variable->name,
                'key' => $variable->env_variable,
                'description' => $variable->description,
                'value' => $variable->server_value,
                'default' => $variable->default_value,
                'editable' => (bool) $variable->user_editable,
                'rules' => $variable->rules,
            ])
            ->all();

        return [
            'startup_command' => $this->startupCommandService->handle($server),
            'raw_startup_command' => $server->startup,
            'docker_image' => $server->image,
            'docker_images' => $server->egg->docker_images,
            'variables' => $variables,
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function setVariable(array $arguments, McpContext $context): array
    {
        $key = $this->requiredString($arguments, 'key');
        $value = $this->optionalString($arguments, 'value', '') ?? '';
        $server = $context->server;

        /** @var EggVariable|null $variable */
        $variable = $server->variables()->where('env_variable', $key)->first();

        if (!$variable || !$variable->user_viewable) {
            throw new McpToolException("This server has no startup variable called \"$key\".");
        }

        if (!$variable->user_editable) {
            throw new McpToolException("The startup variable \"$key\" is read-only.");
        }

        $validator = Validator::make(['value' => $value], ['value' => $variable->rules]);
        if ($validator->fails()) {
            throw new McpToolException('That value is not valid: ' . implode(' ', $validator->errors()->all()));
        }

        $original = $variable->server_value;

        ServerVariable::query()->updateOrCreate([
            'server_id' => $server->id,
            'variable_id' => $variable->id,
        ], [
            'variable_value' => $value,
        ]);

        if ($original !== $value) {
            Activity::event('server:startup.edit')
                ->subject($variable)
                ->property(['variable' => $variable->env_variable, 'old' => $original, 'new' => $value])
                ->log();
        }

        return [
            'key' => $key,
            'value' => $value,
            'startup_command' => $this->startupCommandService->handle($server->refresh()),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function setImage(array $arguments, McpContext $context): array
    {
        $image = $this->requiredString($arguments, 'image');
        $server = $context->server;
        $available = array_values($server->egg->docker_images ?? []);

        // Like the panel's startup page: an image an admin set outside the egg's
        // list is pinned and can only be changed by an admin.
        if (!in_array($server->image, $available, true)) {
            throw new McpToolException('The Docker image of this server was set by an administrator and cannot be changed here.');
        }

        if (!in_array($image, $available, true)) {
            throw new McpToolException('That image is not offered by this egg. Available images: ' . implode(', ', $available));
        }

        $original = $server->image;
        $server->forceFill(['image' => $image])->saveOrFail();

        if ($original !== $image) {
            Activity::event('server:startup.image')
                ->property(['old' => $original, 'new' => $image])
                ->log();
        }

        return ['docker_image' => $image];
    }
}
