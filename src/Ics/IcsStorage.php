<?php

declare(strict_types=1);

namespace App\Ics;

use RuntimeException;

/**
 * Atomic filesystem storage for generated ICS feeds outside the web root.
 */
final class IcsStorage
{
    private string $directory;

    public function __construct(string $directory)
    {
        $this->directory = rtrim($directory, '/\\');
    }

    public function pathForConnection(int $connectionId): string
    {
        return $this->directory . '/conn_' . $connectionId . '.ics';
    }

    public function write(int $connectionId, string $icsContent): void
    {
        if (!is_dir($this->directory) && !mkdir($this->directory, 0750, true) && !is_dir($this->directory)) {
            throw new RuntimeException('Impossibile creare la directory di storage ICS.');
        }

        $targetPath = $this->pathForConnection($connectionId);
        $tmpFile = tempnam($this->directory, 'ics_tmp_');
        if ($tmpFile === false) {
            throw new RuntimeException('Impossibile creare file temporaneo ICS.');
        }

        if (file_put_contents($tmpFile, $icsContent, LOCK_EX) === false) {
            @unlink($tmpFile);
            throw new RuntimeException('Impossibile scrivere il contenuto ICS.');
        }

        @chmod($tmpFile, 0640);
        if (!rename($tmpFile, $targetPath)) {
            @unlink($tmpFile);
            throw new RuntimeException('Impossibile spostare il file ICS nella destinazione finale.');
        }
    }

    public function read(int $connectionId): ?string
    {
        $path = $this->pathForConnection($connectionId);
        if (!is_file($path)) {
            return null;
        }
        $content = file_get_contents($path);
        return $content !== false ? $content : null;
    }

    public function lastModified(int $connectionId): ?int
    {
        $path = $this->pathForConnection($connectionId);
        if (!is_file($path)) {
            return null;
        }
        $mtime = filemtime($path);
        return $mtime !== false ? $mtime : null;
    }

    public function delete(int $connectionId): void
    {
        $path = $this->pathForConnection($connectionId);
        if (is_file($path)) {
            @unlink($path);
        }
    }
}
