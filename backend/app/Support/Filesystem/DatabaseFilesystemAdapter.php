<?php

namespace App\Support\Filesystem;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use League\Flysystem\Config;
use League\Flysystem\DirectoryAttributes;
use League\Flysystem\FileAttributes;
use League\Flysystem\FilesystemAdapter;
use League\Flysystem\UnableToCopyFile;
use League\Flysystem\UnableToMoveFile;
use League\Flysystem\UnableToReadFile;
use League\Flysystem\UnableToRetrieveMetadata;
use League\Flysystem\UnableToWriteFile;
use League\MimeTypeDetection\FinfoMimeTypeDetector;
use Throwable;

/**
 * A Flysystem adapter that keeps files in the database.
 *
 * Serverless hosts (the live site runs on Vercel) have no lasting disk: anything
 * written outside /tmp is refused and /tmp is wiped between invocations, so an
 * uploaded CNIC scan would vanish minutes later. The database is the one thing
 * that persists, so uploads go there.
 *
 * A file is one `stored_files` row plus its bytes split across
 * `stored_file_chunks`. Chunks are under 64 KB so each fits a plain BLOB column,
 * which keeps the schema portable and every row well inside the per-row limits of
 * MySQL and TiDB. Directories are implicit, as on S3: a directory exists while a
 * file path starts with it.
 *
 * Enable with DOCUMENTS_DISK=database; local development keeps the local disk.
 */
class DatabaseFilesystemAdapter implements FilesystemAdapter
{
    /** Bytes per chunk row: below the 65,535-byte BLOB limit. */
    public const CHUNK_BYTES = 60000;

    /** Chunk rows per INSERT, so one statement stays under a 1 MB packet. */
    private const CHUNKS_PER_INSERT = 8;

    public function __construct(private readonly ?string $connection = null)
    {
    }

    public function fileExists(string $path): bool
    {
        return $this->files()->where('path', $path)->exists();
    }

    public function directoryExists(string $path): bool
    {
        return $this->underDirectory($this->files(), $path)->exists();
    }

    public function write(string $path, string $contents, Config $config): void
    {
        try {
            $this->db()->transaction(function () use ($path, $contents, $config) {
                $now = now();
                $attributes = [
                    'mime_type' => $config->get('mimetype') ?? $this->detectMimeType($path, $contents),
                    'size' => strlen($contents),
                    'visibility' => $config->get(Config::OPTION_VISIBILITY) ?? 'private',
                    'updated_at' => $now,
                ];

                $existing = $this->files()->where('path', $path)->lockForUpdate()->first();
                if ($existing) {
                    $id = $existing->id;
                    $this->files()->where('id', $id)->update($attributes);
                    $this->chunks()->where('stored_file_id', $id)->delete();
                } else {
                    $id = $this->files()->insertGetId($attributes + ['path' => $path, 'created_at' => $now]);
                }

                $rows = [];
                $length = strlen($contents);
                for ($offset = 0, $position = 0; $offset < $length; $offset += self::CHUNK_BYTES, $position++) {
                    $rows[] = [
                        'stored_file_id' => $id,
                        'position' => $position,
                        'data' => substr($contents, $offset, self::CHUNK_BYTES),
                    ];
                    if (count($rows) === self::CHUNKS_PER_INSERT) {
                        $this->chunks()->insert($rows);
                        $rows = [];
                    }
                }
                if ($rows) {
                    $this->chunks()->insert($rows);
                }
            });
        } catch (Throwable $e) {
            throw UnableToWriteFile::atLocation($path, $e->getMessage(), $e);
        }
    }

    public function writeStream(string $path, $contents, Config $config): void
    {
        $data = stream_get_contents($contents);
        if ($data === false) {
            throw UnableToWriteFile::atLocation($path, 'Could not read the input stream.');
        }

        $this->write($path, $data, $config);
    }

    public function read(string $path): string
    {
        $file = $this->files()->where('path', $path)->first();
        if (!$file) {
            throw UnableToReadFile::fromLocation($path, 'File not found.');
        }

        return $this->chunks()
            ->where('stored_file_id', $file->id)
            ->orderBy('position')
            ->pluck('data')
            ->implode('');
    }

    public function readStream(string $path)
    {
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $this->read($path));
        rewind($stream);

        return $stream;
    }

    public function delete(string $path): void
    {
        $ids = $this->files()->where('path', $path)->pluck('id');
        $this->deleteIds($ids->all());
    }

    public function deleteDirectory(string $path): void
    {
        $ids = $this->underDirectory($this->files(), $path)->pluck('id');
        $this->deleteIds($ids->all());
    }

    public function createDirectory(string $path, Config $config): void
    {
        // Directories are implicit: nothing to create.
    }

    public function setVisibility(string $path, string $visibility): void
    {
        $this->files()->where('path', $path)->update(['visibility' => $visibility, 'updated_at' => now()]);
    }

    public function visibility(string $path): FileAttributes
    {
        $file = $this->files()->where('path', $path)->first()
            ?? throw UnableToRetrieveMetadata::visibility($path, 'File not found.');

        return new FileAttributes($path, null, $file->visibility);
    }

    public function mimeType(string $path): FileAttributes
    {
        $file = $this->files()->where('path', $path)->first();
        if (!$file || !$file->mime_type) {
            throw UnableToRetrieveMetadata::mimeType($path, $file ? 'Unknown MIME type.' : 'File not found.');
        }

        return new FileAttributes($path, null, null, null, $file->mime_type);
    }

    public function lastModified(string $path): FileAttributes
    {
        $file = $this->files()->where('path', $path)->first()
            ?? throw UnableToRetrieveMetadata::lastModified($path, 'File not found.');

        return new FileAttributes($path, null, null, strtotime((string) $file->updated_at) ?: null);
    }

    public function fileSize(string $path): FileAttributes
    {
        $file = $this->files()->where('path', $path)->first()
            ?? throw UnableToRetrieveMetadata::fileSize($path, 'File not found.');

        return new FileAttributes($path, (int) $file->size);
    }

    public function listContents(string $path, bool $deep): iterable
    {
        $prefix = $this->directoryPrefix($path);
        $seenDirectories = [];

        $files = $this->underDirectory($this->files(), $path)
            ->orderBy('path')
            ->get(['path', 'size', 'visibility', 'mime_type', 'updated_at']);

        foreach ($files as $file) {
            $relative = substr($file->path, strlen($prefix));
            $segments = explode('/', $relative);
            array_pop($segments);

            // Every directory between the listed one and the file, once each.
            $directory = rtrim($prefix, '/');
            foreach ($segments as $segment) {
                $directory = ltrim($directory.'/'.$segment, '/');
                if (!isset($seenDirectories[$directory])) {
                    $seenDirectories[$directory] = true;
                    yield new DirectoryAttributes($directory);
                }
                if (!$deep) {
                    continue 2;
                }
            }

            yield new FileAttributes(
                $file->path,
                (int) $file->size,
                $file->visibility,
                strtotime((string) $file->updated_at) ?: null,
                $file->mime_type,
            );
        }
    }

    public function move(string $source, string $destination, Config $config): void
    {
        try {
            $this->db()->transaction(function () use ($source, $destination) {
                if (!$this->fileExists($source)) {
                    throw new \RuntimeException('Source file not found.');
                }
                if ($source === $destination) {
                    return;
                }
                $this->delete($destination);
                $this->files()->where('path', $source)->update(['path' => $destination, 'updated_at' => now()]);
            });
        } catch (Throwable $e) {
            throw UnableToMoveFile::fromLocationTo($source, $destination, $e);
        }
    }

    public function copy(string $source, string $destination, Config $config): void
    {
        try {
            $file = $this->files()->where('path', $source)->first()
                ?? throw new \RuntimeException('Source file not found.');

            $this->write($destination, $this->read($source), new Config([
                'mimetype' => $file->mime_type,
                Config::OPTION_VISIBILITY => $config->get(Config::OPTION_VISIBILITY) ?? $file->visibility,
            ]));
        } catch (Throwable $e) {
            throw UnableToCopyFile::fromLocationTo($source, $destination, $e);
        }
    }

    // ------------------------------------------------------------------ helpers

    private function db(): ConnectionInterface
    {
        return DB::connection($this->connection);
    }

    private function files(): Builder
    {
        return $this->db()->table('stored_files');
    }

    private function chunks(): Builder
    {
        return $this->db()->table('stored_file_chunks');
    }

    /** @param array<int, int> $ids */
    private function deleteIds(array $ids): void
    {
        if (!$ids) {
            return;
        }

        $this->db()->transaction(function () use ($ids) {
            $this->chunks()->whereIn('stored_file_id', $ids)->delete();
            $this->files()->whereIn('id', $ids)->delete();
        });
    }

    /** "documents/12" -> "documents/12/"; the root stays "". */
    private function directoryPrefix(string $path): string
    {
        $path = trim($path, '/');

        return $path === '' ? '' : $path.'/';
    }

    private function underDirectory(Builder $query, string $path): Builder
    {
        $prefix = $this->directoryPrefix($path);
        if ($prefix === '') {
            return $query;
        }

        $escaped = str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $prefix);

        return $query->where('path', 'like', $escaped.'%');
    }

    private function detectMimeType(string $path, string $contents): ?string
    {
        return (new FinfoMimeTypeDetector())->detectMimeType($path, $contents);
    }
}
