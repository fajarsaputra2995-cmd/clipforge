<?php

class Utils
{
    public static function findBinary(string $name): ?string
    {
        $envKey = strtoupper(str_replace('-', '_', $name)) . '_PATH';
        $custom = trim(Env::get($envKey));
        if ($custom !== '' && is_file($custom)) {
            return $custom;
        }

        $exe = DIRECTORY_SEPARATOR === '\\' ? "{$name}.exe" : $name;

        // Check PATH via where / which
        $cmd = DIRECTORY_SEPARATOR === '\\' ? "where {$name} 2>NUL" : "which {$name} 2>/dev/null";
        $out = [];
        @exec($cmd, $out, $code);
        if ($code === 0 && !empty($out[0]) && is_file(trim($out[0]))) {
            return trim($out[0]);
        }

        // Windows common locations (WinGet, Laragon, Chocolatey, C:\ffmpeg)
        if (DIRECTORY_SEPARATOR === '\\') {
            $userProfile = getenv('USERPROFILE') ?: 'C:\\Users\\HP';
            $candidates = [
                $userProfile . "\\AppData\\Local\\Microsoft\\WinGet\\Links\\{$exe}",
                "C:\\ffmpeg\\bin\\{$exe}",
                "F:\\laragon\\bin\\ffmpeg\\bin\\{$exe}",
                "C:\\laragon\\bin\\ffmpeg\\bin\\{$exe}",
                "F:\\laragon\\bin\\yt-dlp\\{$exe}",
                "C:\\laragon\\bin\\yt-dlp\\{$exe}",
            ];
            $wingetGlobs = array_merge(
                glob($userProfile . "\\AppData\\Local\\Microsoft\\WinGet\\Packages\\Gyan.FFmpeg*\\*\\bin\\{$exe}") ?: [],
                glob($userProfile . "\\AppData\\Local\\Microsoft\\WinGet\\Packages\\yt-dlp*\\{$exe}") ?: [],
                glob($userProfile . "\\AppData\\Local\\Microsoft\\WinGet\\Packages\\yt-dlp*\\*\\{$exe}") ?: []
            );
            $candidates = array_merge($candidates, $wingetGlobs);

            foreach ($candidates as $path) {
                if (is_file($path)) {
                    return $path;
                }
            }
        }

        return null;
    }

    public static function run(string $binPath, array $args, ?string $cwd = null): array
    {
        $cmdParts = [escapeshellarg($binPath)];
        foreach ($args as $arg) {
            $cmdParts[] = escapeshellarg((string) $arg);
        }
        $cmd = implode(' ', $cmdParts);

        $tmpOut = tempnam(sys_get_temp_dir(), 'cf_out_');
        $tmpErr = tempnam(sys_get_temp_dir(), 'cf_err_');
        $nullDev = DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';

        $descriptors = [
            0 => ['file', $nullDev, 'r'],
            1 => ['file', $tmpOut, 'w'],
            2 => ['file', $tmpErr, 'w'],
        ];

        $proc = proc_open($cmd, $descriptors, $pipes, $cwd);
        if (!is_resource($proc)) {
            @unlink($tmpOut);
            @unlink($tmpErr);
            throw new RuntimeException("Gagal menjalankan proses: {$binPath}");
        }
        $code = proc_close($proc);
        $stdout = is_file($tmpOut) ? (file_get_contents($tmpOut) ?: '') : '';
        $stderr = is_file($tmpErr) ? (file_get_contents($tmpErr) ?: '') : '';
        @unlink($tmpOut);
        @unlink($tmpErr);

        if ($code !== 0) {
            $tail = substr(trim($stderr !== '' ? $stderr : $stdout), -600);
            throw new RuntimeException($tail !== '' ? $tail : "Proses gagal (kode {$code})");
        }

        return ['out' => $stdout, 'err' => $stderr];
    }

    public static function getEngineCapabilities(): array
    {
        $ffmpeg = self::findBinary('ffmpeg');
        $ffprobe = self::findBinary('ffprobe');
        $ytdlp = self::findBinary('yt-dlp');
        $caps = [
            'ffmpeg' => $ffmpeg !== null,
            'ffprobe' => $ffprobe !== null,
            'ytdlp' => $ytdlp !== null,
            'libass' => false,
            'version' => null,
            'ffmpegPath' => $ffmpeg,
            'ytdlpPath' => $ytdlp,
        ];

        if ($ffmpeg !== null) {
            try {
                $ver = self::run($ffmpeg, ['-version']);
                if (preg_match('/ffmpeg version ([^\s]+)/', $ver['out'], $m)) {
                    $caps['version'] = $m[1];
                }
                $filters = self::run($ffmpeg, ['-filters']);
                $caps['libass'] = (bool) preg_match('/\b(ass|subtitles)\b/', $filters['out']);
            } catch (Throwable) {
            }
        }
        return $caps;
    }

    public static function validateVideoUrl(string $raw): string
    {
        $url = trim($raw);
        if ($url === '' || !filter_var($url, FILTER_VALIDATE_URL)) {
            throw new InvalidArgumentException('URL video tidak valid. Pastikan diawali https:// atau http://');
        }
        $parts = parse_url($url);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || $host === '') {
            throw new InvalidArgumentException('Hanya URL http:// atau https:// yang didukung.');
        }
        if (in_array($host, ['localhost', '127.0.0.1', '::1', '0.0.0.0'], true)) {
            throw new InvalidArgumentException('URL lokal tidak diizinkan untuk unduhan remote.');
        }
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $isPublic = filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE);
            if ($isPublic === false) {
                throw new InvalidArgumentException('Alamat IP privat/internal tidak diizinkan.');
            }
        }
        return $url;
    }

    public static function guessUrlLabel(string $url): string
    {
        $parts = parse_url($url);
        $host = preg_replace('/^www\./i', '', strtolower((string) ($parts['host'] ?? 'video')));
        $path = trim((string) ($parts['path'] ?? ''), '/');
        $base = $path !== '' ? basename($path) : '';
        if ($base !== '' && preg_match('/\.(mp4|mov|mkv|webm|m4v)$/i', $base)) {
            return $base;
        }
        if (str_contains($host, 'youtube.com') || $host === 'youtu.be') {
            return 'Video YouTube';
        }
        if (str_contains($host, 'tiktok.com')) {
            return 'Video TikTok';
        }
        if (str_contains($host, 'instagram.com')) {
            return 'Video Instagram';
        }
        return "Video dari {$host}";
    }

    public static function downloadVideoFromUrl(string $url, string $jobDir, string $ffmpegPath): array
    {
        $url = self::validateVideoUrl($url);
        $ytdlp = self::findBinary('yt-dlp');

        if ($ytdlp !== null) {
            foreach (glob($jobDir . DIRECTORY_SEPARATOR . 'source.*') ?: [] as $old) {
                @unlink($old);
            }
            $outTpl = $jobDir . DIRECTORY_SEPARATOR . 'source.%(ext)s';
            $args = [
                '--no-playlist',
                '--no-warnings',
                '--no-mtime',
                '--write-info-json',
                '--ffmpeg-location', dirname($ffmpegPath),
                '-f', 'bv*[ext=mp4]+ba[ext=m4a]/b[ext=mp4]/bv*+ba/b',
                '--merge-output-format', 'mp4',
                '-o', $outTpl,
                $url,
            ];

            try {
                self::run($ytdlp, $args, $jobDir);
                $infoPath = $jobDir . DIRECTORY_SEPARATOR . 'source.info.json';
                $title = null;
                if (is_file($infoPath)) {
                    $info = json_decode((string) file_get_contents($infoPath), true);
                    if (is_array($info) && !empty($info['title'])) {
                        $title = mb_substr(trim((string) $info['title']), 0, 120);
                    }
                    @unlink($infoPath);
                }

                $mediaFile = self::findDownloadedSource($jobDir);
                if ($mediaFile !== null) {
                    $ext = strtolower(pathinfo($mediaFile, PATHINFO_EXTENSION) ?: 'mp4');
                    return [
                        'path' => $mediaFile,
                        'ext' => $ext,
                        'title' => $title ?: self::guessUrlLabel($url),
                    ];
                }
            } catch (Throwable $ytErr) {
                $pathOnly = (string) (parse_url($url, PHP_URL_PATH) ?? '');
                $looksDirect = (bool) preg_match('/\.(mp4|mov|mkv|webm|m4v)$/i', $pathOnly);
                if (!$looksDirect) {
                    throw new RuntimeException('Gagal mengunduh link video: ' . $ytErr->getMessage());
                }
            }
        } else {
            $host = strtolower((string) (parse_url($url, PHP_URL_HOST) ?? ''));
            if (preg_match('/(youtube\.com|youtu\.be|tiktok\.com|instagram\.com|facebook\.com|fb\.watch|twitter\.com|x\.com)/i', $host)) {
                throw new RuntimeException('yt-dlp tidak ditemukan di server. Pasang yt-dlp agar bisa mengunduh link YouTube/TikTok/IG.');
            }
        }

        // Direct HTTP/HTTPS video download via cURL
        $ext = strtolower(pathinfo((string) (parse_url($url, PHP_URL_PATH) ?? ''), PATHINFO_EXTENSION));
        if (!in_array($ext, ['mp4', 'mov', 'mkv', 'webm', 'm4v'], true)) {
            $ext = 'mp4';
        }
        $dest = $jobDir . DIRECTORY_SEPARATOR . "source.{$ext}";
        $fp = @fopen($dest, 'wb');
        if (!$fp) {
            throw new RuntimeException('Gagal membuat file tujuan unduhan di folder proyek.');
        }

        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_FILE => $fp,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 6,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => 1800,
            CURLOPT_USERAGENT => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) ClipForge/1.0',
            CURLOPT_FAILONERROR => true,
        ]);
        $ok = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $ctype = strtolower((string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE));
        curl_close($ch);
        fclose($fp);

        if (!$ok || !is_file($dest) || filesize($dest) < 1024) {
            @unlink($dest);
            throw new RuntimeException('Gagal mengunduh URL video: ' . ($err !== '' ? $err : "HTTP {$code}"));
        }
        if (str_contains($ctype, 'text/html')) {
            @unlink($dest);
            throw new RuntimeException('URL mengembalikan halaman web, bukan file video langsung.');
        }

        return [
            'path' => $dest,
            'ext' => $ext,
            'title' => self::guessUrlLabel($url),
        ];
    }

    private static function findDownloadedSource(string $jobDir): ?string
    {
        $files = glob($jobDir . DIRECTORY_SEPARATOR . 'source.*') ?: [];
        foreach ($files as $file) {
            if (!is_file($file)) {
                continue;
            }
            $lower = strtolower($file);
            if (str_ends_with($lower, '.json') || str_ends_with($lower, '.part') || str_ends_with($lower, '.ytdl')) {
                continue;
            }
            return $file;
        }
        return null;
    }

    public static function fmtTime(float $sec): string
    {
        $s = max(0, (int) floor($sec));
        $h = intdiv($s, 3600);
        $m = intdiv($s % 3600, 60);
        $r = $s % 60;
        if ($h > 0) {
            return sprintf('%d:%02d:%02d', $h, $m, $r);
        }
        return sprintf('%02d:%02d', $m, $r);
    }

    public static function tsSrt(float $sec): string
    {
        $ms = max(0, (int) round($sec * 1000));
        $h = intdiv($ms, 3600000);
        $m = intdiv($ms % 3600000, 60000);
        $s = intdiv($ms % 60000, 1000);
        $r = $ms % 1000;
        return sprintf('%02d:%02d:%02d,%03d', $h, $m, $s, $r);
    }

    public static function tsAss(float $sec): string
    {
        $cs = max(0, (int) round($sec * 100));
        $h = intdiv($cs, 360000);
        $m = intdiv($cs % 360000, 6000);
        $s = intdiv($cs % 6000, 100);
        $c = $cs % 100;
        return sprintf('%d:%02d:%02d.%02d', $h, $m, $s, $c);
    }

    public static function spawnBackgroundWorker(string $phpBin, string $workerScript, string $jobId): void
    {
        if (DIRECTORY_SEPARATOR === '\\') {
            $cmd = 'start /B "" ' . escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript) . ' ' . escapeshellarg($jobId) . ' > NUL 2>&1';
            $handle = popen($cmd, 'r');
            if (is_resource($handle)) {
                pclose($handle);
            }
        } else {
            $cmd = escapeshellarg($phpBin) . ' ' . escapeshellarg($workerScript) . ' ' . escapeshellarg($jobId) . ' > /dev/null 2>&1 &';
            exec($cmd);
        }
    }

    public static function findPhpCli(): string
    {
        if (defined('PHP_BINARY') && PHP_BINARY !== '' && stripos(basename(PHP_BINARY), 'php') === 0) {
            return PHP_BINARY;
        }
        $laragonPhp = glob('F:\\laragon\\bin\\php\\php-*\\php.exe') ?: [];
        if (!empty($laragonPhp)) {
            return $laragonPhp[0];
        }
        return 'php';
    }
}
