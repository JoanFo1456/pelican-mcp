<?php

namespace JoanFo\Mcp\Handlers;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Models\Schedule;
use App\Models\Task;
use App\Services\Schedules\ProcessScheduleService;
use Exception;
use Illuminate\Database\Eloquent\Collection;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

class ScheduleHandler extends Handler
{
    public function __construct(private readonly ProcessScheduleService $processScheduleService) {}

    /** @return McpTool[] */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'schedules_list',
                title: 'List schedules',
                description: 'Lists the schedules of this server with their cron expression, status and tasks.',
                inputSchema: $this->schema(),
                permission: SubuserPermission::ScheduleRead,
                handler: fn (array $arguments, McpContext $context) => $this->list($context),
                readOnly: true,
            ),

            new McpTool(
                name: 'schedules_create',
                title: 'Create schedule',
                description: 'Creates a schedule. Cron fields accept normal crontab syntax such as "*", "0" or "*/15".',
                inputSchema: $this->schema([
                    'name' => $this->string('Name of the schedule.'),
                    'minute' => $this->string('Cron minute field. Defaults to "0".'),
                    'hour' => $this->string('Cron hour field. Defaults to "*".'),
                    'day_of_month' => $this->string('Cron day of month field. Defaults to "*".'),
                    'month' => $this->string('Cron month field. Defaults to "*".'),
                    'day_of_week' => $this->string('Cron day of week field. Defaults to "*".'),
                    'is_active' => $this->boolean('Whether the schedule runs. Defaults to true.'),
                    'only_when_online' => $this->boolean('Skip the run when the server is offline. Defaults to false.'),
                ], ['name']),
                permission: SubuserPermission::ScheduleCreate,
                handler: fn (array $arguments, McpContext $context) => $this->create($arguments, $context),
            ),

            new McpTool(
                name: 'schedules_set_active',
                title: 'Enable or disable a schedule',
                description: 'Turns a schedule on or off without deleting it.',
                inputSchema: $this->schema([
                    'name' => $this->string('Name of the schedule, from schedules_list.'),
                    'is_active' => $this->boolean('True to enable, false to disable.'),
                ], ['name', 'is_active']),
                permission: SubuserPermission::ScheduleUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->setActive($arguments, $context),
            ),

            new McpTool(
                name: 'schedules_run_now',
                title: 'Run schedule now',
                description: 'Runs a schedule immediately, regardless of its cron expression.',
                inputSchema: $this->schema([
                    'name' => $this->string('Name of the schedule, from schedules_list.'),
                ], ['name']),
                permission: SubuserPermission::ScheduleUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->runNow($arguments, $context),
            ),

            new McpTool(
                name: 'schedules_delete',
                title: 'Delete schedule',
                description: 'Deletes a schedule and all of its tasks.',
                inputSchema: $this->schema([
                    'name' => $this->string('Name of the schedule, from schedules_list.'),
                ], ['name']),
                permission: SubuserPermission::ScheduleDelete,
                handler: fn (array $arguments, McpContext $context) => $this->delete($arguments, $context),
                destructive: true,
            ),
        ];
    }

    /** @return array<string, mixed> */
    private function list(McpContext $context): array
    {
        /** @var Collection<int, Schedule> $schedules */
        $schedules = $context->server->schedules()->get();
        $schedules = $schedules->map(fn (Schedule $schedule) => $this->present($schedule))->all();

        return ['schedules' => $schedules];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function create(array $arguments, McpContext $context): array
    {
        $schedule = Schedule::query()->create([
            'server_id' => $context->server->id,
            'name' => $this->requiredString($arguments, 'name'),
            'cron_minute' => $this->optionalString($arguments, 'minute', '0') ?: '0',
            'cron_hour' => $this->optionalString($arguments, 'hour', '*') ?: '*',
            'cron_day_of_month' => $this->optionalString($arguments, 'day_of_month', '*') ?: '*',
            'cron_month' => $this->optionalString($arguments, 'month', '*') ?: '*',
            'cron_day_of_week' => $this->optionalString($arguments, 'day_of_week', '*') ?: '*',
            'is_active' => $this->boolArgument($arguments, 'is_active', true),
            'only_when_online' => $this->boolArgument($arguments, 'only_when_online'),
        ]);

        try {
            $schedule->update(['next_run_at' => $schedule->getNextRunDate()]);
        } catch (Exception $exception) {
            $schedule->delete();

            throw new McpToolException('That cron expression is not valid: ' . $exception->getMessage());
        }

        Activity::event('server:schedule.create')
            ->subject($schedule)
            ->property('name', $schedule->name)
            ->log();

        return $this->present($schedule->refresh());
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function setActive(array $arguments, McpContext $context): array
    {
        $schedule = $this->findSchedule($arguments, $context);
        $active = $this->boolArgument($arguments, 'is_active', true);

        $schedule->update(['is_active' => $active]);

        Activity::event('server:schedule.update')
            ->subject($schedule)
            ->property(['name' => $schedule->name, 'is_active' => $active])
            ->log();

        return $this->present($schedule->refresh());
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function runNow(array $arguments, McpContext $context): array
    {
        $schedule = $this->findSchedule($arguments, $context);

        if ($schedule->tasks->isEmpty()) {
            throw new McpToolException('That schedule has no tasks, so there is nothing to run.');
        }

        try {
            $this->processScheduleService->handle($schedule, true);
        } catch (Exception $exception) {
            throw new McpToolException('The schedule could not be started: ' . $exception->getMessage());
        }

        Activity::event('server:schedule.execute')
            ->subject($schedule)
            ->property('name', $schedule->name)
            ->log();

        return ['name' => $schedule->name, 'triggered' => true];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function delete(array $arguments, McpContext $context): array
    {
        $schedule = $this->findSchedule($arguments, $context);
        $name = $schedule->name;

        $schedule->delete();

        Activity::event('server:schedule.delete')
            ->property('name', $name)
            ->log();

        return ['name' => $name, 'deleted' => true];
    }

    /** @param  array<string, mixed>  $arguments */
    private function findSchedule(array $arguments, McpContext $context): Schedule
    {
        $name = $this->requiredString($arguments, 'name');

        /** @var Schedule|null $schedule */
        $schedule = $context->server->schedules()->where('name', $name)->first();

        if (!$schedule) {
            throw new McpToolException("No schedule called \"$name\" exists on this server.");
        }

        return $schedule;
    }

    /** @return array<string, mixed> */
    private function present(Schedule $schedule): array
    {
        return [
            'name' => $schedule->name,
            'status' => $schedule->status->value,
            'is_active' => $schedule->is_active,
            'is_processing' => $schedule->is_processing,
            'only_when_online' => $schedule->only_when_online,
            'cron' => [
                'minute' => $schedule->cron_minute,
                'hour' => $schedule->cron_hour,
                'day_of_month' => $schedule->cron_day_of_month,
                'month' => $schedule->cron_month,
                'day_of_week' => $schedule->cron_day_of_week,
            ],
            'last_run_at' => $schedule->last_run_at?->toIso8601String(),
            'next_run_at' => $schedule->next_run_at?->toIso8601String(),
            'tasks' => $schedule->tasks->map(fn (Task $task) => [
                'action' => $task->action,
                'payload' => $task->payload,
                'time_offset' => $task->time_offset,
                'continue_on_failure' => $task->continue_on_failure,
            ])->all(),
        ];
    }
}
