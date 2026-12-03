<?php

declare(strict_types=1);

namespace Diarsa\Logview\Support;

final readonly class LogFile
{
    public function __construct(
        public string $id,        // relative path, forward slashes
        public string $path,      // absolute, realpath()-ed
        public int $size,
        public int $modifiedAt,
    ) {
    }

    public function name(): string
    {
        return basename($this->id);
    }

    public function folder(): string
    {
        $dir = dirname($this->id);

        return $dir === '.' ? '' : $dir;
    }

    public static function humanSize(int $bytes): string
    {
        $units = ['B', 'KB', 'MB', 'GB', 'TB'];
        $i = 0;
        $size = (float) $bytes;
        while ($size >= 1024 && $i < count($units) - 1) {
            $size /= 1024;
            $i++;
        }

        return ($i === 0 ? (string) $bytes : number_format($size, 2)) . ' ' . $units[$i];
    }
}
