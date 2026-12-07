<?php

namespace JoanFo\Mcp\Handlers;

use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Validator;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

abstract class Handler
{
    /** @return McpTool[] */
    abstract public function tools(): array;

    /**
     * @param  array<string, mixed>  $properties
     * @param  string[]  $required
     * @return array<string, mixed>
     */
    protected function schema(array $properties = [], array $required = []): array
    {
        return [
            'type' => 'object',
            'properties' => $properties ?: (object) [],
            'required' => $required,
            'additionalProperties' => false,
        ];
    }

    /**
     * @param  string[]|null  $enum
     * @return array<string, mixed>
     */
    protected function string(string $description, ?array $enum = null): array
    {
        $property = ['type' => 'string', 'description' => $description];

        if ($enum !== null) {
            $property['enum'] = $enum;
        }

        return $property;
    }

    /** @return array<string, mixed> */
    protected function integer(string $description): array
    {
        return ['type' => 'integer', 'description' => $description];
    }

    /** @return array<string, mixed> */
    protected function boolean(string $description): array
    {
        return ['type' => 'boolean', 'description' => $description];
    }

    /** @return array<string, mixed> */
    protected function stringArray(string $description): array
    {
        return ['type' => 'array', 'description' => $description, 'items' => ['type' => 'string']];
    }

    /**
     * Applies the panel's own validation rules, reporting the first failure.
     *
     * @param  array<string, mixed>  $data
     * @param  array<string, mixed>  $rules
     */
    protected function validate(array $data, array $rules): void
    {
        $validator = Validator::make($data, $rules);

        if ($validator->fails()) {
            throw new McpToolException((string) $validator->errors()->first());
        }
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function requiredString(array $arguments, string $key): string
    {
        $value = Arr::get($arguments, $key);

        if (!is_string($value) || $value === '') {
            throw new McpToolException("The \"$key\" argument is required and must be a non-empty string.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function optionalString(array $arguments, string $key, ?string $default = null): ?string
    {
        $value = Arr::get($arguments, $key, $default);

        if ($value === null) {
            return $default;
        }

        if (!is_string($value)) {
            throw new McpToolException("The \"$key\" argument must be a string.");
        }

        return $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return string[]
     */
    protected function requiredStringArray(array $arguments, string $key): array
    {
        $value = Arr::get($arguments, $key);

        if (is_string($value)) {
            $value = [$value];
        }

        if (!is_array($value) || $value === []) {
            throw new McpToolException("The \"$key\" argument is required and must be a non-empty array of strings.");
        }

        foreach ($value as $item) {
            if (!is_string($item)) {
                throw new McpToolException("Every entry of \"$key\" must be a string.");
            }
        }

        return array_values($value);
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function boolArgument(array $arguments, string $key, bool $default = false): bool
    {
        $value = Arr::get($arguments, $key, $default);

        if (is_bool($value)) {
            return $value;
        }

        if (is_string($value)) {
            return in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true);
        }

        return (bool) $value;
    }

    /**
     * @param  array<string, mixed>  $arguments
     */
    protected function intArgument(array $arguments, string $key, ?int $default = null): ?int
    {
        $value = Arr::get($arguments, $key, $default);

        if ($value === null) {
            return $default;
        }

        if (!is_numeric($value)) {
            throw new McpToolException("The \"$key\" argument must be a number.");
        }

        return (int) $value;
    }
}
