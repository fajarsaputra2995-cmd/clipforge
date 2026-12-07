<?php

class Storage
{
    private string $rootDir;
    public string $dataDir;
    public string $tempDir;

    public function __construct(string $rootDir)
    {
        $this->rootDir = rtrim($rootDir, "\\/");
        $this->dataDir = $this->resolvePath(Env::get('DATA_DIR', './data'));
        $rawTemp = trim(Env::get('TEMP_DIR'));
        $this->tempDir = $rawTemp !== ''
            ? $this->resolvePath($rawTemp)
            : $this->dataDir . DIRECTORY_SEPARATOR . 'tmp';
    }

    public function resolvePath(string $target): string
    {
        $t = trim($target);
        if ($t === '') {
            $t = './data';
        }
        if (preg_match('/^[A-Za-z]:[\\\\\\/]/', $t) || str_starts_with($t, '/') || str_starts_with($t, '\\\\')) {
            return rtrim(str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $t), DIRECTORY_SEPARATOR);
        }
        $clean = ltrim(str_replace(['./', '.\\'], '', $t), '\\/');
        return $this->rootDir . DIRECTORY_SEPARATOR . str_replace(['/', '\\'], DIRECTORY_SEPARATOR, $clean);
    }

    public function ensureDirs(): void
    {
        if (!is_dir($this->dataDir)) {
            @mkdir($this->dataDir, 0777, true);
        }
        if (!is_dir($this->tempDir)) {
            @mkdir($this->tempDir, 0777, true);
        }
    }

    public function testWritable(string $dirPath): string
    {
        $resolved = $this->resolvePath($dirPath);
        if (!is_dir($resolved) && !@mkdir($resolved, 0777, true)) {
            throw new RuntimeException("Tidak dapat membuat folder: {$resolved}");
        }
        $probe = $resolved . DIRECTORY_SEPARATOR . '.clipforge-write-' . uniqid('', true);
        if (@file_put_contents($probe, 'ok') === false) {
            throw new RuntimeException("Folder tidak bisa ditulis: {$resolved}");
        }
        @unlink($probe);
        return $resolved;
    }

    public function setDataDir(string $newDir, ?string $tempDir = null, bool $persist = true): array
    {
        $resolved = $this->testWritable($newDir);
        $this->dataDir = $resolved;

        $cleanTemp = trim((string) $tempDir);
        if ($cleanTemp !== '') {
            $this->tempDir = $this->testWritable($cleanTemp);
        } else {
            $this->tempDir = $this->dataDir . DIRECTORY_SEPARATOR . 'tmp';
        }
        $this->ensureDirs();

        if ($persist) {
            Env::setMany([
                'DATA_DIR' => trim($newDir),
                'TEMP_DIR' => $cleanTemp,
            ]);
        }

        return $this->getInfo();
    }

    public function listDrives(): array
    {
        if (DIRECTORY_SEPARATOR !== '\\') {
            return [];
        }
        try {
            $ps = '[System.IO.DriveInfo]::GetDrives() | Where-Object { $_.IsReady } | Select-Object @{n="DriveLetter";e={$_.Name.Substring(0,1)}}, @{n="FileSystemLabel";e={$_.VolumeLabel}}, @{n="DriveType";e={$_.DriveType.ToString()}}, @{n="FileSystem";e={$_.DriveFormat}}, @{n="Size";e={$_.TotalSize}}, @{n="SizeRemaining";e={$_.AvailableFreeSpace}} | ConvertTo-Json -Compress';
            $utf16 = mb_convert_encoding($ps, 'UTF-16LE', 'UTF-8');
            $enc = base64_encode($utf16);
            $out = [];
            @exec('powershell.exe -NoProfile -NonInteractive -EncodedCommand ' . $enc, $out, $code);
            $jsonStr = trim(implode('', $out));
            if ($code === 0 && $jsonStr !== '') {
                $decoded = json_decode($jsonStr, true);
                if (is_array($decoded)) {
                    if (isset($decoded['DriveLetter'])) {
                        $decoded = [$decoded];
                    }
                    $drives = [];
                    foreach ($decoded as $d) {
                        if (empty($d['DriveLetter'])) {
                            continue;
                        }
                        $isRemovable = strtolower((string) ($d['DriveType'] ?? '')) === 'removable';
                        $drives[] = [
                            'letter' => $d['DriveLetter'] . ':',
                            'path' => $d['DriveLetter'] . ':\\ClipForgeData',
                            'label' => ($d['FileSystemLabel'] ?? '') !== ''
                                ? $d['FileSystemLabel']
                                : ($isRemovable ? 'Flashdisk USB' : 'Drive Lokal'),
                            'driveType' => $d['DriveType'] ?? 'Unknown',
                            'isRemovable' => $isRemovable,
                            'fileSystem' => $d['FileSystem'] ?? 'Unknown',
                            'sizeBytes' => (float) ($d['Size'] ?? 0),
                            'freeBytes' => (float) ($d['SizeRemaining'] ?? 0),
                        ];
                    }
                    usort($drives, fn($a, $b) => (int) $b['isRemovable'] <=> (int) $a['isRemovable']);
                    if (!empty($drives)) {
                        return $drives;
                    }
                }
            }
        } catch (Throwable) {
        }

        // Pure PHP fallback if PowerShell is restricted
        $drives = [];
        foreach (range('C', 'Z') as $letter) {
            $root = "{$letter}:\\";
            if (@is_dir($root)) {
                $drives[] = [
                    'letter' => "{$letter}:",
                    'path' => "{$letter}:\\ClipForgeData",
                    'label' => "Drive {$letter}",
                    'driveType' => 'Drive',
                    'isRemovable' => false,
                    'fileSystem' => 'NTFS/exFAT',
                    'sizeBytes' => (float) (@disk_total_space($root) ?: 0),
                    'freeBytes' => (float) (@disk_free_space($root) ?: 0),
                ];
            }
        }
        return $drives;
    }

    public function getInfo(): array
    {
        $writable = false;
        $error = null;
        $freeBytes = 0;
        $totalBytes = 0;

        try {
            $this->testWritable($this->dataDir);
            $writable = true;
            $freeBytes = @disk_free_space($this->dataDir) ?: 0;
            $totalBytes = @disk_total_space($this->dataDir) ?: 0;
        } catch (Throwable $e) {
            $error = $e->getMessage();
        }

        $drives = $this->listDrives();
        $rootLetter = strtoupper(substr($this->dataDir, 0, 2));
        $matched = null;
        foreach ($drives as $d) {
            if (strtoupper($d['letter']) === $rootLetter) {
                $matched = $d;
                break;
            }
        }

        $warnings = [];
        if ($matched && strtoupper((string) $matched['fileSystem']) === 'FAT32') {
            $warnings[] = 'Flashdisk berformat FAT32 (batas maks 1 file 4 GB). Disarankan format ke exFAT atau NTFS untuk video besar.';
        }
        if (!$writable) {
            $warnings[] = 'Folder penyimpanan tidak dapat diakses: ' . ($error ?: 'drive tidak terpasang');
        }

        return [
            'dataDir' => $this->dataDir,
            'tempDir' => $this->tempDir,
            'writable' => $writable,
            'error' => $error,
            'freeBytes' => $freeBytes ?: ($matched['freeBytes'] ?? 0),
            'totalBytes' => $totalBytes ?: ($matched['sizeBytes'] ?? 0),
            'drive' => $matched,
            'isRemovable' => (bool) ($matched['isRemovable'] ?? false),
            'warnings' => $warnings,
            'drives' => $drives,
        ];
    }

    public function jobDir(string $jobId): string
    {
        return $this->dataDir . DIRECTORY_SEPARATOR . preg_replace('/[^a-zA-Z0-9_-]/', '', $jobId);
    }

    public function saveJob(array $job): void
    {
        $dir = $this->jobDir($job['id']);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        @file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'job.json',
            json_encode($job, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );
    }

    public function loadJob(string $jobId): ?array
    {
        $file = $this->jobDir($jobId) . DIRECTORY_SEPARATOR . 'job.json';
        if (!is_file($file)) {
            return null;
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : null;
    }

    public function saveSegments(string $jobId, array $segs): void
    {
        $dir = $this->jobDir($jobId);
        if (!is_dir($dir)) {
            @mkdir($dir, 0777, true);
        }
        file_put_contents(
            $dir . DIRECTORY_SEPARATOR . 'segments.json',
            json_encode($segs, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            LOCK_EX
        );
    }

    public function loadSegments(string $jobId): array
    {
        $file = $this->jobDir($jobId) . DIRECTORY_SEPARATOR . 'segments.json';
        if (!is_file($file)) {
            return [];
        }
        $data = json_decode((string) file_get_contents($file), true);
        return is_array($data) ? $data : [];
    }

    public function loadAllJobs(): array
    {
        if (!is_dir($this->dataDir)) {
            return [];
        }
        $items = scandir($this->dataDir) ?: [];
        $jobs = [];
        foreach ($items as $name) {
            if ($name === '.' || $name === '..' || $name === 'tmp') {
                continue;
            }
            $full = $this->dataDir . DIRECTORY_SEPARATOR . $name;
            if (!is_dir($full)) {
                continue;
            }
            $job = $this->loadJob($name);
            if ($job !== null) {
                $jobs[] = $job;
            }
        }
        usort($jobs, fn($a, $b) => ($b['createdAt'] ?? 0) <=> ($a['createdAt'] ?? 0));
        return $jobs;
    }

    public function deleteJob(string $jobId): void
    {
        $dir = $this->jobDir($jobId);
        $this->removeDir($dir);
    }

    public function removeDir(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        $items = scandir($dir) ?: [];
        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            if (is_dir($path)) {
                $this->removeDir($path);
            } else {
                @unlink($path);
            }
        }
        @rmdir($dir);
    }
}
