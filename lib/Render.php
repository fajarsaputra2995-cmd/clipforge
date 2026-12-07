<?php

class Render
{
    private const RESOLUTIONS = [
        '9:16-crop' => ['w' => 1080, 'h' => 1920],
        '9:16-blur' => ['w' => 1080, 'h' => 1920],
        '1:1' => ['w' => 1080, 'h' => 1080],
        '16:9' => ['w' => 1920, 'h' => 1080],
    ];

    private const SUBTITLE_PRESETS = [
        'opus' => [
            'font' => 'Arial',
            'sizeRatio' => 0.042,
            'marginVRatio' => 0.19,
            'uppercase' => true,
            'wordsPerLine' => 3,
            'baseColor' => '&H00FFFFFF',
            'accentColors' => ['&H0000EAFF'],
            'borderStyle' => 1,
            'outline' => 6,
            'shadow' => 3,
            'backColor' => '&H96000000',
            'popScale' => 112,
        ],
        'hormozi' => [
            'font' => 'Arial',
            'sizeRatio' => 0.046,
            'marginVRatio' => 0.22,
            'uppercase' => true,
            'wordsPerLine' => 2,
            'baseColor' => '&H00FFFFFF',
            'accentColors' => ['&H0055FF6B', '&H0000E5FF'],
            'borderStyle' => 1,
            'outline' => 7,
            'shadow' => 4,
            'backColor' => '&H96000000',
            'popScale' => 116,
        ],
        'boxed' => [
            'font' => 'Arial',
            'sizeRatio' => 0.037,
            'marginVRatio' => 0.18,
            'uppercase' => false,
            'wordsPerLine' => 3,
            'baseColor' => '&H00FFFFFF',
            'accentColors' => ['&H00FFD454'],
            'borderStyle' => 3,
            'outline' => 12,
            'shadow' => 0,
            'backColor' => '&HC8101218',
            'popScale' => 106,
        ],
        'minimal' => [
            'font' => 'Arial',
            'sizeRatio' => 0.032,
            'marginVRatio' => 0.13,
            'uppercase' => false,
            'wordsPerLine' => 5,
            'baseColor' => '&H00F3F4F6',
            'accentColors' => ['&H00FFD699'],
            'borderStyle' => 1,
            'outline' => 4,
            'shadow' => 2,
            'backColor' => '&H80000000',
            'popScale' => 104,
        ],
    ];

    private static function escapeAss(string $text): string
    {
        return trim(str_replace(['\\', '{', '}'], ['', '(', ')'], $text));
    }

    public static function extractClipTranscript(array $segs, float $start, float $end): array
    {
        $lines = [];
        foreach ($segs as $s) {
            if ($s['end'] <= $start || $s['start'] >= $end || trim((string) ($s['text'] ?? '')) === '') {
                continue;
            }
            $lines[] = [
                'start' => max(0.0, $s['start'] - $start),
                'end' => max(0.0, min($s['end'], $end) - $start),
                'text' => trim((string) $s['text']),
            ];
        }
        return $lines;
    }

    public static function buildSrt(array $segs, float $start, float $end): string
    {
        $items = [];
        foreach ($segs as $s) {
            if ($s['end'] <= $start || $s['start'] >= $end || trim((string) ($s['text'] ?? '')) === '') {
                continue;
            }
            $words = $s['words'] ?? [];
            if (!empty($words)) {
                for ($i = 0; $i < count($words); $i += 4) {
                    $g = array_slice($words, $i, 4);
                    $txt = implode(' ', array_map(fn($w) => trim((string) $w['word']), $g));
                    $items[] = [$g[0]['start'], $g[count($g) - 1]['end'], $txt];
                }
            } else {
                $items[] = [$s['start'], $s['end'], $s['text']];
            }
        }

        $out = [];
        $idx = 1;
        foreach ($items as [$a, $b, $t]) {
            if ($b <= $start || $a >= $end) {
                continue;
            }
            $sTime = Utils::tsSrt(max($a, $start) - $start);
            $eTime = Utils::tsSrt(min($b, $end) - $start);
            $out[] = "{$idx}\n{$sTime} --> {$eTime}\n{$t}\n";
            $idx++;
        }
        return implode("\n", $out);
    }

    public static function buildAss(
        array $segs,
        float $start,
        float $end,
        string $styleKey = 'opus',
        string $aspect = '9:16-blur',
        string $hookTitle = ''
    ): string {
        $preset = self::SUBTITLE_PRESETS[$styleKey] ?? null;
        $hasHook = trim($hookTitle) !== '';
        if ($preset === null && !$hasHook) {
            return '';
        }

        $res = self::RESOLUTIONS[$aspect] ?? self::RESOLUTIONS['9:16-blur'];
        $p = $preset ?? self::SUBTITLE_PRESETS['opus'];
        $fontSize = (int) round($res['h'] * $p['sizeRatio']);
        $marginV = (int) round($res['h'] * $p['marginVRatio']);
        $hookSize = (int) round($res['h'] * 0.027);
        $hookMarginV = (int) round($res['h'] * 0.075);

        $header = [
            '[Script Info]',
            'ScriptType: v4.00+',
            "PlayResX: {$res['w']}",
            "PlayResY: {$res['h']}",
            'WrapStyle: 0',
            'ScaledBorderAndShadow: yes',
            '',
            '[V4+ Styles]',
            'Format: Name, Fontname, Fontsize, PrimaryColour, SecondaryColour, OutlineColour, BackColour, Bold, Italic, Underline, StrikeOut, ScaleX, ScaleY, Spacing, Angle, BorderStyle, Outline, Shadow, Alignment, MarginL, MarginR, MarginV, Encoding',
            "Style: Default,{$p['font']},{$fontSize},{$p['baseColor']},&H000000FF,&H000A0A0E,{$p['backColor']},-1,0,0,0,100,100,0,0,{$p['borderStyle']},{$p['outline']},{$p['shadow']},2,52,52,{$marginV},1",
            "Style: HookBanner,Arial,{$hookSize},&H00FFFFFF,&H000000FF,&H0012121A,&HD85C3BFF,-1,0,0,0,100,100,0,0,3,14,0,8,64,64,{$hookMarginV},1",
            '',
            '[Events]',
            'Format: Layer, Start, End, Style, Name, MarginL, MarginR, MarginV, Effect, Text',
        ];

        $events = [];
        if ($hasHook) {
            $safeTitle = self::escapeAss($hookTitle);
            $hookEnd = min(4.0, max(1.5, $end - $start));
            $events[] = 'Dialogue: 1,0:00:00.00,' . Utils::tsAss($hookEnd) . ",HookBanner,,0,0,0,,{$safeTitle}";
        }

        if ($preset !== null) {
            $words = [];
            foreach ($segs as $s) {
                if ($s['end'] <= $start || $s['start'] >= $end || trim((string) ($s['text'] ?? '')) === '') {
                    continue;
                }
                if (!empty($s['words'])) {
                    foreach ($s['words'] as $w) {
                        if ($w['end'] > $start && $w['start'] < $end && trim((string) ($w['word'] ?? '')) !== '') {
                            $words[] = [
                                'start' => max(0.0, $w['start'] - $start),
                                'end' => max(0.05, min($w['end'], $end) - $start),
                                'word' => self::escapeAss((string) $w['word']),
                            ];
                        }
                    }
                } else {
                    $parts = array_values(array_filter(preg_split('/\s+/', self::escapeAss((string) $s['text'])) ?: []));
                    $segStart = max(0.0, $s['start'] - $start);
                    $segEnd = max($segStart + 0.2, min($s['end'], $end) - $start);
                    $step = ($segEnd - $segStart) / max(1, count($parts));
                    foreach ($parts as $idx => $part) {
                        $words[] = [
                            'start' => $segStart + $idx * $step,
                            'end' => $segStart + ($idx + 1) * $step,
                            'word' => $part,
                        ];
                    }
                }
            }

            $accentIdx = 0;
            $accentCount = count($preset['accentColors']);
            for ($i = 0; $i < count($words); $i += $preset['wordsPerLine']) {
                $chunk = array_slice($words, $i, $preset['wordsPerLine']);
                $chunkLen = count($chunk);
                for ($k = 0; $k < $chunkLen; $k++) {
                    $cur = $chunk[$k];
                    $lineStart = $cur['start'];
                    $nextStart = ($k + 1 < $chunkLen) ? $chunk[$k + 1]['start'] : $cur['end'];
                    $lineEnd = max($lineStart + 0.06, $nextStart);
                    $accent = $preset['accentColors'][$accentIdx % $accentCount];
                    $accentIdx++;

                    $parts = [];
                    foreach ($chunk as $idx => $w) {
                        $label = $preset['uppercase'] ? mb_strtoupper($w['word']) : $w['word'];
                        if ($idx === $k) {
                            $parts[] = "{\\c{$accent}\\fscx{$preset['popScale']}\\fscy{$preset['popScale']}}{$label}{\\c{$preset['baseColor']}\\fscx100\\fscy100}";
                        } else {
                            $parts[] = $label;
                        }
                    }
                    $events[] = 'Dialogue: 0,' . Utils::tsAss($lineStart) . ',' . Utils::tsAss($lineEnd) . ',Default,,0,0,0,,' . implode(' ', $parts);
                }
            }
        }

        if (empty($events)) {
            return '';
        }

        return implode("\n", array_merge($header, $events)) . "\n";
    }

    private static function buildVideoFilter(string $aspect, ?string $subFile): array
    {
        switch ($aspect) {
            case '9:16-blur':
                $base = 'split=2[bg][fg];'
                    . '[bg]scale=270:480:force_original_aspect_ratio=increase,crop=270:480,boxblur=8:2,eq=brightness=-0.10,scale=1080:1920:flags=bilinear[bgb];'
                    . '[fg]scale=1080:1920:force_original_aspect_ratio=decrease,scale=trunc(iw/2)*2:trunc(ih/2)*2[fgb];'
                    . '[bgb][fgb]overlay=(W-w)/2:(H-h)/2,setsar=1';
                $complex = true;
                break;
            case '1:1':
                $base = 'crop=min(iw\\,ih):min(iw\\,ih),scale=1080:1080:flags=lanczos,setsar=1';
                $complex = false;
                break;
            case '16:9':
                $base = 'scale=1920:1080:force_original_aspect_ratio=decrease,pad=1920:1080:(ow-iw)/2:(oh-ih)/2,setsar=1';
                $complex = false;
                break;
            case '9:16-crop':
            default:
                $base = 'crop=min(iw\\,ih*9/16):min(ih\\,iw*16/9),scale=1080:1920:flags=lanczos,setsar=1';
                $complex = false;
                break;
        }

        if ($subFile === null) {
            return ['filter' => $base, 'complex' => $complex];
        }

        if ($complex) {
            return ['filter' => "{$base}[vout];[vout]ass={$subFile}", 'complex' => true];
        }

        return ['filter' => "{$base},ass={$subFile}", 'complex' => false];
    }

    public static function renderClip(
        string $ffmpeg,
        string $dir,
        string $srcName,
        array $pick,
        int $clipIndex,
        array $segs,
        array $options = []
    ): array {
        $aspect = (string) ($options['aspect'] ?? '9:16-blur');
        $subStyle = (string) ($options['subStyle'] ?? 'opus');
        $hookOverlay = !empty($options['hookOverlay']);
        $versionTag = !empty($options['versionTag']) ? ('_v' . $options['versionTag']) : '';

        $outMp4 = "clip{$clipIndex}{$versionTag}.mp4";
        $outSrt = "clip{$clipIndex}.srt";
        $outAss = "clip{$clipIndex}.ass";

        $srtContent = self::buildSrt($segs, (float) $pick['start'], (float) $pick['end']);
        if ($srtContent !== '') {
            file_put_contents($dir . DIRECTORY_SEPARATOR . $outSrt, $srtContent);
        }

        $hookText = $hookOverlay ? (string) ($pick['title'] ?? '') : '';
        $assContent = ($subStyle !== 'none' || $hookText !== '')
            ? self::buildAss($segs, (float) $pick['start'], (float) $pick['end'], $subStyle, $aspect, $hookText)
            : '';

        $subUsed = null;
        if ($assContent !== '') {
            file_put_contents($dir . DIRECTORY_SEPARATOR . $outAss, $assContent);
            $subUsed = $outAss;
        }

        $duration = max(1.0, (float) $pick['end'] - (float) $pick['start']);
        $runEncode = function (?string $subFile) use ($ffmpeg, $dir, $srcName, $pick, $duration, $aspect, $outMp4) {
            $vf = self::buildVideoFilter($aspect, $subFile);
            $args = [
                '-y',
                '-ss', sprintf('%.3f', $pick['start']),
                '-i', $srcName,
                '-t', sprintf('%.3f', $duration),
                $vf['complex'] ? '-filter_complex' : '-vf', $vf['filter'],
                '-c:v', 'libx264',
                '-preset', 'veryfast',
                '-crf', '22',
                '-pix_fmt', 'yuv420p',
                '-c:a', 'aac',
                '-b:a', '128k',
                '-movflags', '+faststart',
                $outMp4,
            ];
            Utils::run($ffmpeg, $args, $dir);
        };

        try {
            $runEncode($subUsed);
        } catch (Throwable $e) {
            if ($subUsed !== null) {
                $runEncode(null);
                return [
                    'mp4' => $outMp4,
                    'srt' => $srtContent !== '' ? $outSrt : null,
                    'subtitleBurned' => false,
                    'note' => $e->getMessage(),
                ];
            }
            throw $e;
        }

        return [
            'mp4' => $outMp4,
            'srt' => $srtContent !== '' ? $outSrt : null,
            'subtitleBurned' => $subUsed !== null,
        ];
    }
}
