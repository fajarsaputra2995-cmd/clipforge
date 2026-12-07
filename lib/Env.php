<?php

class Env
{
    private static array $cache = [];
    private static string $filePath = '';

    public static function load(string $path): void
    {
        self::$filePath = $path;
        self::$cache = [];
        if (!is_file($path)) {
            return;
        }
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#')) {
                continue;
            }
            $pos = strpos($trimmed, '=');
            if ($pos === false) {
                continue;
            }
            $key = trim(substr($trimmed, 0, $pos));
            $val = trim(substr($trimmed, $pos + 1));
            if (
                (str_starts_with($val, '"') && str_ends_with($val, '"')) ||
                (str_starts_with($val, "'") && str_ends_with($val, "'"))
            ) {
                $val = substr($val, 1, -1);
            }
            self::$cache[$key] = $val;
            $_ENV[$key] = $val;
        }
    }

    public static function get(string $key, string $default = ''): string
    {
        if (array_key_exists($key, self::$cache)) {
            return self::$cache[$key];
        }
        $envVal = getenv($key);
        return $envVal !== false ? (string) $envVal : $default;
    }

    public static function setMany(array $pairs): void
    {
        $path = self::$filePath;
        $raw = is_file($path) ? (string) file_get_contents($path) : '';
        foreach ($pairs as $key => $value) {
            $cleanVal = str_replace(["\r", "\n"], '', (string) $value);
            self::$cache[$key] = $cleanVal;
            $_ENV[$key] = $cleanVal;
            $line = "{$key}={$cleanVal}";
            $pattern = '/^\s*' . preg_quote($key, '/') . '=.*$/m';
            if (preg_match($pattern, $raw)) {
                $raw = preg_replace($pattern, str_replace(['\\', '$'], ['\\\\', '\\$'], $line), $raw, 1);
            } else {
                if ($raw !== '' && !str_ends_with($raw, "\n")) {
                    $raw .= "\n";
                }
                $raw .= $line . "\n";
            }
        }
        file_put_contents($path, $raw, LOCK_EX);
    }

    public static function mask(string $value): string
    {
        if ($value === '') {
            return '';
        }
        $len = strlen($value);
        if ($len <= 8) {
            return str_repeat('*', $len);
        }
        return substr($value, 0, 5) . '...' . substr($value, -4);
    }
}
