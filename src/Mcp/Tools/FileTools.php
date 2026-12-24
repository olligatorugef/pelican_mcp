<?php

namespace Xolli\PelicanMcp\Mcp\Tools;

use App\Enums\NodeJwtScope;
use App\Enums\SubuserPermission;
use App\Models\Server;
use App\Repositories\Daemon\DaemonFileRepository;
use App\Services\Nodes\NodeJWTService;
use Carbon\CarbonImmutable;
use Xolli\PelicanMcp\Mcp\ToolContext;
use Xolli\PelicanMcp\Mcp\ToolException;
use Xolli\PelicanMcp\Support\Scopes;

class FileTools extends ToolGroup
{
    public function tools(): array
    {
        $root = ['root' => self::str('Directory the files are in. Default "/".')];

        return [
            $this->tool('list_files', 'List files', 'List files and folders in a server directory.',
                Scopes::FILES_READ, self::serverProp() + ['directory' => self::str('Directory path, default "/".')], ['server'],
                fn (array $a, ToolContext $ctx) => $this->listFiles($a, $ctx), ['readOnly' => true]),

            $this->tool('read_file', 'Read file', 'Read the content of a text file (configs, logs, scripts...). Large files are truncated. To save tokens on big logs, use "tail" (last lines), "start_line" + "max_lines" (a range) or "grep" (only matching lines, with their numbers).',
                Scopes::FILES_READ, self::serverProp() + [
                    'path' => self::str('File path, e.g. "/server.properties".'),
                    'tail' => self::int('Only return the last N lines (1-5000).'),
                    'start_line' => self::int('First line to return, counted from 1.'),
                    'max_lines' => self::int('Number of lines to return from start_line (1-5000).'),
                    'grep' => self::str('Only return the lines containing this text (case insensitive), with their line numbers. Max 500 matches.'),
                ], ['server', 'path'],
                fn (array $a, ToolContext $ctx) => $this->readFile($a, $ctx), ['readOnly' => true]),

            $this->tool('search_files', 'Search files', 'Search file names (and paths) matching a term inside a directory.',
                Scopes::FILES_READ, self::serverProp() + ['query' => self::str('Search term (min 3 characters).'), 'directory' => self::str('Directory to search, default "/".')], ['server', 'query'],
                fn (array $a, ToolContext $ctx) => $this->search($a, $ctx), ['readOnly' => true]),

            $this->tool('get_file_download_url', 'Get file download link', 'Create a 15 minute download link for a file, to give to the user.',
                Scopes::FILES_READ, self::serverProp() + ['path' => self::str('File path.')], ['server', 'path'],
                fn (array $a, ToolContext $ctx) => $this->downloadUrl($a, $ctx), ['readOnly' => true]),

            $this->tool('write_file', 'Write file', 'Create or overwrite a text file with the given content. Overwriting replaces the whole file: read it first to keep what must stay.',
                Scopes::FILES_WRITE, self::serverProp() + ['path' => self::str('File path.'), 'content' => self::str('Full new content of the file.')], ['server', 'path', 'content'],
                fn (array $a, ToolContext $ctx) => $this->writeFile($a, $ctx), ['destructive' => true, 'idempotent' => true]),

            $this->tool('create_folder', 'Create folder', 'Create a directory.',
                Scopes::FILES_WRITE, self::serverProp() + ['name' => self::str('Folder name (may contain sub paths).')] + $root, ['server', 'name'],
                fn (array $a, ToolContext $ctx) => $this->createFolder($a, $ctx), ['idempotent' => true]),

            $this->tool('rename_files', 'Rename / move files', 'Rename or move files. Each entry gives "from" and "to", relative to root.',
                Scopes::FILES_WRITE, self::serverProp() + $root + ['files' => ['type' => 'array', 'description' => 'List of {from, to}.', 'items' => ['type' => 'object', 'properties' => ['from' => ['type' => 'string'], 'to' => ['type' => 'string']], 'required' => ['from', 'to']]]], ['server', 'files'],
                fn (array $a, ToolContext $ctx) => $this->renameEntries($a, $ctx), ['destructive' => true]),

            $this->tool('copy_file', 'Copy file', 'Duplicate a file next to itself (a " copy" suffix is added).',
                Scopes::FILES_WRITE, self::serverProp() + ['path' => self::str('File path.')], ['server', 'path'],
                fn (array $a, ToolContext $ctx) => $this->duplicateEntry($a, $ctx)),

            $this->tool('delete_files', 'Delete files', 'Permanently delete files or folders. This cannot be undone: confirm with the user first.',
                Scopes::FILES_WRITE, self::serverProp() + $root + ['files' => self::strings('Names relative to root.')], ['server', 'files'],
                fn (array $a, ToolContext $ctx) => $this->delete($a, $ctx), ['destructive' => true]),

            $this->tool('compress_files', 'Compress files', 'Create an archive from files or folders.',
                Scopes::FILES_WRITE, self::serverProp() + $root + ['files' => self::strings('Names relative to root.'), 'name' => self::str('Optional archive name.'), 'extension' => self::str('Archive type.', ['enum' => ['tar.gz', 'zip', 'tar.bz2', 'tar.xz', 'tar']])], ['server', 'files'],
                fn (array $a, ToolContext $ctx) => $this->compress($a, $ctx)),

            $this->tool('decompress_file', 'Decompress archive', 'Extract an archive into the folder it is in.',
                Scopes::FILES_WRITE, self::serverProp() + $root + ['file' => self::str('Archive name relative to root.')], ['server', 'file'],
                fn (array $a, ToolContext $ctx) => $this->decompress($a, $ctx), ['destructive' => true]),

            $this->tool('chmod_files', 'Change permissions', 'Change unix permissions, e.g. mode "755".',
                Scopes::FILES_WRITE, self::serverProp() + $root + ['files' => ['type' => 'array', 'description' => 'List of {file, mode}.', 'items' => ['type' => 'object', 'properties' => ['file' => ['type' => 'string'], 'mode' => ['type' => 'string']], 'required' => ['file', 'mode']]]], ['server', 'files'],
                fn (array $a, ToolContext $ctx) => $this->setEntryModes($a, $ctx), ['idempotent' => true]),

            $this->tool('get_file_upload_url', 'Get file upload link', 'Create a 15 minute link to send files from the user\'s computer straight into the server (binary files too: .jar, .zip, maps...). The file does not go through the conversation: with a shell on the user\'s computer, run the returned curl command (one -F "files=@path" per file). Without a shell, give the link to the user or use write_file for text.',
                Scopes::FILES_WRITE, self::serverProp() + ['directory' => self::str('Target directory, default "/".')], ['server'],
                fn (array $a, ToolContext $ctx) => $this->uploadUrl($a, $ctx)),

            $this->tool('pull_file', 'Download file from URL', 'Make the node download a file from a public URL into the server (plugins, mods, maps...).',
                Scopes::FILES_WRITE, self::serverProp() + ['url' => self::str('Public http(s) URL.'), 'directory' => self::str('Target directory, default "/".'), 'filename' => self::str('Optional file name.')], ['server', 'url'],
                fn (array $a, ToolContext $ctx) => $this->pull($a, $ctx)),
        ];
    }

    private function server(ToolContext $ctx, mixed $id, SubuserPermission $permission): Server
    {
        // Like the client API, admins may still manage files of a server in a conflict state.
        $server = $ctx->server($id, $permission, false);
        if (!$ctx->user->can('update', $server)) {
            $ctx->server($id, $permission, true);
        }

        return $server;
    }

    private function repo(Server $server): DaemonFileRepository
    {
        return app(DaemonFileRepository::class)->setServer($server);
    }

    private function listFiles(array $a, ToolContext $ctx): array
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileRead);
        $dir = self::path($a['directory'] ?? '/');

        $entries = collect($this->repo($server)->getDirectory($dir))->map(fn ($f) => [
            'name' => $f['name'] ?? null,
            'type' => ($f['file'] ?? !($f['directory'] ?? false)) ? 'file' : 'directory',
            'size' => $f['size'] ?? null,
            'mode' => $f['mode'] ?? null,
            'modified' => $f['modified'] ?? null,
            'mime' => $f['mime'] ?? null,
        ])->sortBy([['type', 'asc'], ['name', 'asc']])->values()->all();

        return ['directory' => $dir, 'count' => count($entries), 'entries' => $entries];
    }

    private function readFile(array $a, ToolContext $ctx): array
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileReadContent);
        $path = self::path($a['path']);
        $max = (int) config('pelican-mcp.max_file_read', config('panel.files.max_edit_size', 4 * 1024 * 1024));

        $content = $this->repo($server)->getContent($path, max($max, (int) config('panel.files.max_edit_size', 0)));
        $content = convert_to_utf8($content);
        $truncated = strlen($content) > $max;

        $this->log($ctx, 'server:file.read', ['file' => $path]);

        if (isset($a['tail']) || isset($a['start_line']) || isset($a['max_lines']) || (isset($a['grep']) && $a['grep'] !== '')) {
            return self::sliceLines($path, $content, $a);
        }

        return [
            'path' => $path,
            'size_bytes' => strlen($content),
            'truncated' => $truncated,
            'content' => $truncated ? mb_strcut($content, 0, $max) : $content,
        ];
    }

    private static function sliceLines(string $path, string $content, array $a): array
    {
        $all = preg_split('/\r\n|\n|\r/', $content) ?: [];
        if ($all !== [] && end($all) === '') {
            array_pop($all);
        }
        $total = count($all);

        if (isset($a['grep']) && $a['grep'] !== '') {
            $needle = mb_strtolower((string) $a['grep']);
            $matches = [];
            foreach ($all as $i => $line) {
                if (str_contains(mb_strtolower($line), $needle)) {
                    $matches[] = ['line' => $i + 1, 'text' => mb_substr($line, 0, 1000)];
                    if (count($matches) >= 500) {
                        break;
                    }
                }
            }

            return ['path' => $path, 'total_lines' => $total, 'grep' => (string) $a['grep'], 'match_count' => count($matches), 'matches' => $matches];
        }

        if (isset($a['tail'])) {
            $count = max(1, min(5000, (int) $a['tail']));
            $start = max(0, $total - $count);
        } else {
            $start = max(0, (int) ($a['start_line'] ?? 1) - 1);
            $count = max(1, min(5000, (int) ($a['max_lines'] ?? 200)));
        }
        $lines = array_slice($all, $start, $count);

        return [
            'path' => $path,
            'total_lines' => $total,
            'from_line' => $lines === [] ? null : $start + 1,
            'to_line' => $lines === [] ? null : $start + count($lines),
            'content' => implode("\n", $lines),
        ];
    }

    private function search(array $a, ToolContext $ctx): array
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileRead);
        $query = (string) $a['query'];
        if (mb_strlen($query) < 3) {
            throw new ToolException('The search term must be at least 3 characters.');
        }

        $results = $this->repo($server)->search($query, self::path($a['directory'] ?? '/'));

        return ['results' => array_slice(array_map(fn ($f) => ['name' => $f['name'] ?? null, 'size' => $f['size'] ?? null, 'type' => ($f['file'] ?? true) ? 'file' : 'directory'], $results), 0, 200)];
    }

    private function downloadUrl(array $a, ToolContext $ctx): array
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileReadContent);
        $path = self::path($a['path']);

        $token = app(NodeJWTService::class)
            ->setExpiresAt(CarbonImmutable::now()->addMinutes(15))
            ->setScopes(NodeJwtScope::FileDownload)
            ->setUser($ctx->user)
            ->setClaims(['file_path' => rawurldecode($path), 'server_uuid' => $server->uuid])
            ->handle($server->node, $ctx->user->id . $server->uuid);

        $this->log($ctx, 'server:file.download', ['file' => $path]);

        return ['url' => sprintf('%s/download/file?token=%s', $server->node->getConnectionAddress(), $token->toString()), 'expires_in_minutes' => 15];
    }

    private function writeFile(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileCreate);
        $path = self::path($a['path']);
        $content = (string) $a['content'];

        $this->repo($server)->putContent($path, $content);
        $this->log($ctx, 'server:file.write', ['file' => $path]);

        return "Wrote " . strlen($content) . " bytes to $path on {$server->name}.";
    }

    private function createFolder(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileCreate);
        $root = self::path($a['root'] ?? '/');
        $this->repo($server)->createDirectory((string) $a['name'], $root);
        $this->log($ctx, 'server:file.create-directory', ['name' => $a['name'], 'directory' => $root]);

        return "Folder \"{$a['name']}\" created in $root.";
    }

    private function renameEntries(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileUpdate);
        $root = self::path($a['root'] ?? '/');
        $files = collect(is_array($a['files']) ? $a['files'] : [])
            ->filter(fn ($f) => is_array($f) && isset($f['from'], $f['to']))
            ->map(fn ($f) => ['from' => (string) $f['from'], 'to' => (string) $f['to']])->values()->all();

        if ($files === []) {
            throw new ToolException('"files" must contain at least one {from, to} entry.');
        }

        $this->repo($server)->renameFiles($root, $files);
        $this->log($ctx, 'server:file.rename', ['directory' => $root, 'files' => $files, 'from' => $files[0]['from'], 'to' => $files[0]['to']]);

        return count($files) . ' file(s) renamed/moved.';
    }

    private function duplicateEntry(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileCreate);
        $path = self::path($a['path']);
        $this->repo($server)->copyFile($path);
        $this->log($ctx, 'server:file.copy', ['file' => $path]);

        return "Copied $path.";
    }

    private function delete(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileDelete);
        $root = self::path($a['root'] ?? '/');
        $files = self::stringList($a['files'], 'files');

        $this->repo($server)->deleteFiles($root, $files);
        $this->log($ctx, 'server:file.delete', ['directory' => $root, 'files' => $files]);

        return 'Deleted: ' . implode(', ', $files) . " (in $root).";
    }

    private function compress(array $a, ToolContext $ctx): array
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileArchive);
        $root = self::path($a['root'] ?? '/');
        $files = self::stringList($a['files'], 'files');

        $file = $this->repo($server)->compressFiles($root, $files, $a['name'] ?? null, $a['extension'] ?? null);
        $this->log($ctx, 'server:file.compress', ['name' => $file['name'] ?? null, 'directory' => $root, 'files' => $files]);

        return ['archive' => $file['name'] ?? null, 'size' => $file['size'] ?? null, 'directory' => $root];
    }

    private function decompress(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileCreate);
        $root = self::path($a['root'] ?? '/');
        set_time_limit(300);

        $this->repo($server)->decompressFile($root, (string) $a['file']);
        $this->log($ctx, 'server:file.decompress', ['directory' => $root, 'file' => $a['file']]);

        return "Extracted {$a['file']} in $root.";
    }

    private function setEntryModes(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileUpdate);
        $root = self::path($a['root'] ?? '/');
        $files = collect(is_array($a['files']) ? $a['files'] : [])
            ->filter(fn ($f) => is_array($f) && isset($f['file'], $f['mode']) && preg_match('/^[0-7]{3,4}$/', (string) $f['mode']))
            ->map(fn ($f) => ['file' => (string) $f['file'], 'mode' => (string) $f['mode']])->values()->all();

        if ($files === []) {
            throw new ToolException('"files" must contain {file, mode} entries with an octal mode like "755".');
        }

        $this->repo($server)->chmodFiles($root, $files);

        return count($files) . ' permission change(s) applied.';
    }

    private function uploadUrl(array $a, ToolContext $ctx): array
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileCreate);
        $dir = self::path($a['directory'] ?? '/');

        $token = app(NodeJWTService::class)
            ->setExpiresAt(CarbonImmutable::now()->addMinutes(15))
            ->setScopes(NodeJwtScope::FileUpload)
            ->setUser($ctx->user)
            ->setClaims(['server_uuid' => $server->uuid])
            ->handle($server->node, $ctx->user->id . $server->uuid);

        $url = sprintf('%s/upload/file?token=%s&directory=%s', $server->node->getConnectionAddress(), $token->toString(), rawurlencode($dir));
        $this->log($ctx, 'server:file.upload', ['directory' => $dir]);

        return [
            'url' => $url,
            'directory' => $dir,
            'method' => 'POST multipart/form-data, field "files" (repeat it for several files)',
            'curl' => 'curl -sS -F "files=@/path/to/file" "' . $url . '"',
            'max_size_mb' => (int) $server->node->upload_size ?: null,
            'expires_in_minutes' => 15,
        ];
    }

    private function pull(array $a, ToolContext $ctx): string
    {
        $server = $this->server($ctx, $a['server'], SubuserPermission::FileCreate);
        $url = (string) $a['url'];

        if (!filter_var($url, FILTER_VALIDATE_URL) || !in_array(parse_url($url, PHP_URL_SCHEME), ['http', 'https'], true)) {
            throw new ToolException('A valid http(s) URL is required.');
        }

        $dir = self::path($a['directory'] ?? '/');
        $params = array_filter(['filename' => $a['filename'] ?? null, 'foreground' => true], fn ($v) => $v !== null);

        $this->repo($server)->pull($url, $dir, $params);
        $this->log($ctx, 'server:file.pull', ['directory' => $dir, 'url' => $url]);

        return "Downloaded $url into $dir.";
    }
}
