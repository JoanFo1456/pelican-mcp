<?php

namespace JoanFo\Mcp\Handlers;

use App\Enums\SubuserPermission;
use App\Facades\Activity;
use App\Repositories\Daemon\DaemonFileRepository;
use Exception;
use JoanFo\Mcp\Mcp\McpContext;
use JoanFo\Mcp\Mcp\McpTool;
use JoanFo\Mcp\Mcp\McpToolException;

class FileHandler extends Handler
{
    public function __construct(private readonly DaemonFileRepository $repository) {}

    /** @return McpTool[] */
    public function tools(): array
    {
        return [
            new McpTool(
                name: 'files_list',
                title: 'List files',
                description: 'Lists the contents of a directory on the server. Paths are absolute inside the server root, e.g. "/" or "/plugins".',
                inputSchema: $this->schema([
                    'path' => $this->string('Directory to list. Defaults to "/".'),
                ]),
                permission: SubuserPermission::FileRead,
                handler: fn (array $arguments, McpContext $context) => $this->list($arguments, $context),
                readOnly: true,
            ),

            new McpTool(
                name: 'files_search',
                title: 'Search files',
                description: 'Searches file names and contents below a directory and returns matching files.',
                inputSchema: $this->schema([
                    'query' => $this->string('The text to search for. Must be at least 3 characters.'),
                    'path' => $this->string('Directory to search in. Defaults to "/".'),
                ], ['query']),
                permission: SubuserPermission::FileRead,
                handler: fn (array $arguments, McpContext $context) => $this->search($arguments, $context),
                readOnly: true,
            ),

            new McpTool(
                name: 'files_read',
                title: 'Read file',
                description: 'Returns the contents of a text file on the server. Binary files and very large files are rejected.',
                inputSchema: $this->schema([
                    'path' => $this->string('Absolute path of the file, e.g. "/server.properties".'),
                ], ['path']),
                permission: SubuserPermission::FileReadContent,
                handler: fn (array $arguments, McpContext $context) => $this->read($arguments, $context),
                readOnly: true,
            ),

            new McpTool(
                name: 'files_write',
                title: 'Write file',
                description: 'Writes content to a file, creating it when missing and replacing it entirely when it exists. Read the file first if you only mean to change part of it.',
                inputSchema: $this->schema([
                    'path' => $this->string('Absolute path of the file to write.'),
                    'content' => $this->string('The full new content of the file.'),
                ], ['path', 'content']),
                permission: SubuserPermission::FileCreate,
                handler: fn (array $arguments, McpContext $context) => $this->write($arguments, $context),
            ),

            new McpTool(
                name: 'files_create_directory',
                title: 'Create directory',
                description: 'Creates a new directory.',
                inputSchema: $this->schema([
                    'path' => $this->string('Directory the new folder is created in, e.g. "/plugins".'),
                    'name' => $this->string('Name of the new folder.'),
                ], ['path', 'name']),
                permission: SubuserPermission::FileCreate,
                handler: fn (array $arguments, McpContext $context) => $this->createDirectory($arguments, $context),
            ),

            new McpTool(
                name: 'files_copy',
                title: 'Copy file',
                description: 'Copies a file or directory next to itself, with a generated name such as "file copy.txt".',
                inputSchema: $this->schema([
                    'path' => $this->string('Absolute path of the file or directory to copy.'),
                ], ['path']),
                permission: SubuserPermission::FileCreate,
                handler: fn (array $arguments, McpContext $context) => $this->copyEntry($arguments, $context),
            ),

            new McpTool(
                name: 'files_rename',
                title: 'Rename or move files',
                description: 'Renames or moves one or more files. Use it to move a file by giving a different directory in "to".',
                inputSchema: $this->schema([
                    'root' => $this->string('Directory the paths below are relative to. Defaults to "/".'),
                    'files' => [
                        'type' => 'array',
                        'description' => 'The renames to perform.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'from' => ['type' => 'string', 'description' => 'Current path, relative to root.'],
                                'to' => ['type' => 'string', 'description' => 'New path, relative to root.'],
                            ],
                            'required' => ['from', 'to'],
                            'additionalProperties' => false,
                        ],
                    ],
                ], ['files']),
                permission: SubuserPermission::FileUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->renameEntries($arguments, $context),
            ),

            new McpTool(
                name: 'files_chmod',
                title: 'Change file permissions',
                description: 'Changes the unix mode of one or more files.',
                inputSchema: $this->schema([
                    'root' => $this->string('Directory the file names are relative to. Defaults to "/".'),
                    'files' => [
                        'type' => 'array',
                        'description' => 'Files and the mode to apply.',
                        'items' => [
                            'type' => 'object',
                            'properties' => [
                                'file' => ['type' => 'string', 'description' => 'File name relative to root.'],
                                'mode' => ['type' => 'string', 'description' => 'Octal mode, e.g. "644" or "755".'],
                            ],
                            'required' => ['file', 'mode'],
                            'additionalProperties' => false,
                        ],
                    ],
                ], ['files']),
                permission: SubuserPermission::FileUpdate,
                handler: fn (array $arguments, McpContext $context) => $this->changeMode($arguments, $context),
            ),

            new McpTool(
                name: 'files_delete',
                title: 'Delete files',
                description: 'Permanently deletes files or directories. There is no undo, so confirm with the user before deleting anything they did not name.',
                inputSchema: $this->schema([
                    'root' => $this->string('Directory the file names are relative to. Defaults to "/".'),
                    'files' => $this->stringArray('File or directory names relative to root.'),
                ], ['files']),
                permission: SubuserPermission::FileDelete,
                handler: fn (array $arguments, McpContext $context) => $this->delete($arguments, $context),
                destructive: true,
            ),

            new McpTool(
                name: 'files_compress',
                title: 'Compress files',
                description: 'Creates an archive from the given files or directories.',
                inputSchema: $this->schema([
                    'root' => $this->string('Directory the file names are relative to. Defaults to "/".'),
                    'files' => $this->stringArray('File or directory names relative to root.'),
                    'name' => $this->string('Optional archive name. One is generated when omitted.'),
                    'extension' => $this->string('Archive format.', ['zip', 'tar.gz', 'tar.xz', 'tar.bz2']),
                ], ['files']),
                permission: SubuserPermission::FileArchive,
                handler: fn (array $arguments, McpContext $context) => $this->compress($arguments, $context),
            ),

            new McpTool(
                name: 'files_decompress',
                title: 'Decompress archive',
                description: 'Extracts an archive into its directory.',
                inputSchema: $this->schema([
                    'root' => $this->string('Directory the archive lives in. Defaults to "/".'),
                    'file' => $this->string('Archive file name relative to root.'),
                ], ['file']),
                permission: SubuserPermission::FileCreate,
                handler: fn (array $arguments, McpContext $context) => $this->decompress($arguments, $context),
            ),

            new McpTool(
                name: 'files_download_from_url',
                title: 'Download a file onto the server',
                description: 'Tells the node to download a remote URL directly into a directory of the server. Use it for plugins, mods or world downloads.',
                inputSchema: $this->schema([
                    'url' => $this->string('The URL to download.'),
                    'directory' => $this->string('Target directory. Defaults to "/".'),
                    'filename' => $this->string('Optional file name to save as.'),
                ], ['url']),
                permission: SubuserPermission::FileCreate,
                handler: fn (array $arguments, McpContext $context) => $this->pull($arguments, $context),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function list(array $arguments, McpContext $context): array
    {
        $path = $this->optionalString($arguments, 'path', '/') ?: '/';

        $contents = $this->guard(fn () => $this->repository->setServer($context->server)->getDirectory($path));

        return ['path' => $path, 'entries' => $contents];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function search(array $arguments, McpContext $context): array
    {
        $query = $this->requiredString($arguments, 'query');

        if (mb_strlen($query) < 3) {
            throw new McpToolException('The search query must be at least 3 characters long.');
        }

        $path = $this->optionalString($arguments, 'path', '/') ?: '/';

        $results = $this->guard(fn () => $this->repository->setServer($context->server)->search($query, $path));

        return ['query' => $query, 'path' => $path, 'results' => $results];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function read(array $arguments, McpContext $context): array
    {
        $path = $this->requiredString($arguments, 'path');
        $limit = (int) config('mcp.max_file_read_bytes', 512 * 1024);

        $content = $this->guard(fn () => $this->repository->setServer($context->server)->getContent($path, $limit));

        if (!mb_check_encoding($content, 'UTF-8')) {
            throw new McpToolException('That file is not valid UTF-8 text and cannot be returned.');
        }

        Activity::event('server:file.read')->property('file', $path)->log();

        return ['path' => $path, 'content' => $content, 'bytes' => strlen($content)];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function write(array $arguments, McpContext $context): array
    {
        $path = $this->requiredString($arguments, 'path');
        $content = $this->optionalString($arguments, 'content', '') ?? '';

        $this->guard(fn () => $this->repository->setServer($context->server)->putContent($path, $content));

        Activity::event('server:file.write')->property('file', $path)->log();

        return ['path' => $path, 'bytes' => strlen($content)];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function createDirectory(array $arguments, McpContext $context): array
    {
        $path = $this->optionalString($arguments, 'path', '/') ?: '/';
        $name = $this->requiredString($arguments, 'name');

        $this->guard(fn () => $this->repository->setServer($context->server)->createDirectory($name, $path));

        Activity::event('server:file.create-directory')
            ->property(['directory' => $path, 'name' => $name])
            ->log();

        return ['path' => rtrim($path, '/') . '/' . $name];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function copyEntry(array $arguments, McpContext $context): array
    {
        $path = $this->requiredString($arguments, 'path');

        $this->guard(fn () => $this->repository->setServer($context->server)->copyFile($path));

        Activity::event('server:file.copy')->property('file', $path)->log();

        return ['copied' => $path];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function renameEntries(array $arguments, McpContext $context): array
    {
        $root = $this->optionalString($arguments, 'root', '/') ?: '/';
        $files = $this->pairs($arguments, 'files', ['from', 'to']);

        $this->guard(fn () => $this->repository->setServer($context->server)->renameFiles($root, $files));

        Activity::event('server:file.rename')
            ->property(['directory' => $root, 'files' => $files])
            ->log();

        return ['root' => $root, 'renamed' => count($files)];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function changeMode(array $arguments, McpContext $context): array
    {
        $root = $this->optionalString($arguments, 'root', '/') ?: '/';
        $files = $this->pairs($arguments, 'files', ['file', 'mode']);

        $this->guard(fn () => $this->repository->setServer($context->server)->chmodFiles($root, $files));

        Activity::event('server:file.chmod')
            ->property(['directory' => $root, 'files' => $files])
            ->log();

        return ['root' => $root, 'changed' => count($files)];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function delete(array $arguments, McpContext $context): array
    {
        $root = $this->optionalString($arguments, 'root', '/') ?: '/';
        $files = $this->requiredStringArray($arguments, 'files');

        $this->guard(fn () => $this->repository->setServer($context->server)->deleteFiles($root, $files));

        Activity::event('server:file.delete')
            ->property(['directory' => $root, 'files' => $files])
            ->log();

        return ['root' => $root, 'deleted' => $files];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function compress(array $arguments, McpContext $context): array
    {
        $root = $this->optionalString($arguments, 'root', '/') ?: '/';
        $files = $this->requiredStringArray($arguments, 'files');
        $name = $this->optionalString($arguments, 'name');
        $extension = $this->optionalString($arguments, 'extension', 'zip');

        $file = $this->guard(fn () => $this->repository->setServer($context->server)->compressFiles($root, $files, $name, $extension));

        Activity::event('server:file.compress')
            ->property(['directory' => $root, 'files' => $files])
            ->log();

        return ['root' => $root, 'archive' => $file];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function decompress(array $arguments, McpContext $context): array
    {
        $root = $this->optionalString($arguments, 'root', '/') ?: '/';
        $file = $this->requiredString($arguments, 'file');

        $this->guard(fn () => $this->repository->setServer($context->server)->decompressFile($root, $file));

        Activity::event('server:file.decompress')
            ->property(['directory' => $root, 'file' => $file])
            ->log();

        return ['root' => $root, 'file' => $file];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function pull(array $arguments, McpContext $context): array
    {
        $url = $this->requiredString($arguments, 'url');
        $directory = $this->optionalString($arguments, 'directory', '/') ?: '/';
        $filename = $this->optionalString($arguments, 'filename');

        if (!filter_var($url, FILTER_VALIDATE_URL)) {
            throw new McpToolException('The url argument must be a valid URL.');
        }

        $params = ['foreground' => true];
        if ($filename) {
            $params['filename'] = $filename;
        }

        $this->guard(fn () => $this->repository->setServer($context->server)->pull($url, $directory, $params));

        Activity::event('server:file.pull')
            ->property(['directory' => $directory, 'url' => $url])
            ->log();

        return ['directory' => $directory, 'url' => $url];
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @param  string[]  $keys
     * @return array<int, array<string, string>>
     */
    private function pairs(array $arguments, string $argument, array $keys): array
    {
        $value = $arguments[$argument] ?? null;

        if (!is_array($value) || $value === []) {
            throw new McpToolException("The \"$argument\" argument is required and must be a non-empty array.");
        }

        $pairs = [];
        foreach ($value as $entry) {
            if (!is_array($entry)) {
                throw new McpToolException("Every entry of \"$argument\" must be an object with " . implode(' and ', $keys) . '.');
            }

            $pair = [];
            foreach ($keys as $key) {
                if (!isset($entry[$key]) || !is_scalar($entry[$key])) {
                    throw new McpToolException("Every entry of \"$argument\" needs a \"$key\" value.");
                }

                $pair[$key] = (string) $entry[$key];
            }

            $pairs[] = $pair;
        }

        return $pairs;
    }

    /**
     * Daemon calls throw on transport and permission errors. Turn those into a
     * message the model can reason about instead of a 500.
     */
    private function guard(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (McpToolException $exception) {
            throw $exception;
        } catch (Exception $exception) {
            throw new McpToolException('The file operation failed: ' . $exception->getMessage());
        }
    }
}
