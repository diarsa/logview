<?php

declare(strict_types=1);

namespace Diarsa\Logview\Services;

use Diarsa\Logview\Support\LogFile;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;
use UnexpectedValueException;

/**
 * Lists log files and resolves client supplied ids to absolute paths.
 *
 * Security model: a file id is only a *relative* path. It is resolved with
 * realpath() (which collapses "..", "." and symlinks) and must then start
 * with "<root>/". Anything else -> 404. Include/exclude rules are re-checked
 * on resolve so hidden files cannot be opened by guessing their name.
 */
final class LogFileRepository
{
    private readonly string $root;

    /**
     * @param list<string> $include
     * @param list<string> $exclude
     */
    public function __construct(
        string $path,
        private readonly array $include,
        private readonly array $exclude,
    ) {
        $real = realpath($path);
        $this->root = ($real !== false && is_dir($real)) ? rtrim($real, DIRECTORY_SEPARATOR) : '';
    }

    public function root(): string
    {
        return $this->root;
    }

    /**
     * @return list<LogFile> newest first
     */
    public function all(): array
    {
        if ($this->root === '') {
            return [];
        }

        $files = [];

        try {
            $iterator = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($this->root, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::LEAVES_ONLY,
            );

            /** @var \SplFileInfo $info */
            foreach ($iterator as $info) {
                if (! $info->isFile()) {
                    continue;
                }

                $real = $info->getRealPath();
                if ($real === false || ! $this->isInsideRoot($real)) {
                    continue; // symlink escaping the root
                }

                $relative = $this->relative($real);
                if (! $this->isAllowed($relative)) {
                    continue;
                }

                $files[] = new LogFile($relative, $real, (int) $info->getSize(), (int) $info->getMTime());
            }
        } catch (UnexpectedValueException) {
            return [];
        }

        usort($files, static fn (LogFile $a, LogFile $b): int => $b->modifiedAt <=> $a->modifiedAt);

        return $files;
    }

    /**
     * Resolve a client supplied id to a LogFile. Throws 404 on anything fishy.
     */
    public function find(string $id): LogFile
    {
        $id = str_replace('\\', '/', trim($id));

        if ($this->root === '' || $id === '' || str_contains($id, "\0") || str_starts_with($id, '/') || preg_match('#^[a-zA-Z]:#', $id) === 1) {
            throw new NotFoundHttpException('Log file not found.');
        }

        $real = realpath($this->root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $id));

        if ($real === false || ! is_file($real) || ! $this->isInsideRoot($real)) {
            throw new NotFoundHttpException('Log file not found.');
        }

        $relative = $this->relative($real);
        if (! $this->isAllowed($relative)) {
            throw new NotFoundHttpException('Log file not found.');
        }

        clearstatcache(true, $real);

        return new LogFile($relative, $real, (int) filesize($real), (int) filemtime($real));
    }

    private function isInsideRoot(string $real): bool
    {
        return str_starts_with($real, $this->root . DIRECTORY_SEPARATOR);
    }

    private function relative(string $real): string
    {
        return str_replace(DIRECTORY_SEPARATOR, '/', substr($real, strlen($this->root) + 1));
    }

    private function isAllowed(string $relative): bool
    {
        $name = basename($relative);

        // Never expose dotfiles such as .gitignore
        if (str_starts_with($name, '.')) {
            return false;
        }

        foreach ($this->exclude as $pattern) {
            if (fnmatch($pattern, $relative) || fnmatch($pattern, $name)) {
                return false;
            }
        }

        foreach ($this->include as $pattern) {
            if (fnmatch($pattern, $name)) {
                return true;
            }
        }

        return false;
    }
}
