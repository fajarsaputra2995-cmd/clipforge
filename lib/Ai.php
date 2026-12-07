<?php

class Ai
{
    private const MAX_WHISPER_BYTES = 24 * 1024 * 1024;

    private static function callWhisperSingle(string $filePath, string $lang, string $apiKey): array
    {
        $ch = curl_init('https://api.openai.com/v1/audio/transcriptions');
        $postFields = [
            'file' => new CURLFile($filePath, 'audio/mpeg', basename($filePath)),
            'model' => 'whisper-1',
            'response_format' => 'verbose_json',
            'timestamp_granularities[0]' => 'word',
            'timestamp_granularities[1]' => 'segment',
        ];
        if ($lang !== '' && $lang !== 'auto') {
            $postFields['language'] = $lang;
        }

        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 300,
            CURLOPT_HTTPHEADER => ["Authorization: Bearer {$apiKey}"],
            CURLOPT_POSTFIELDS => $postFields,
        ]);

        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            throw new RuntimeException('Transkripsi Whisper gagal: ' . ($err !== '' ? $err : substr((string) $body, 0, 220)));
        }

        $json = json_decode((string) $body, true);
        if (!is_array($json)) {
            throw new RuntimeException('Respons Whisper tidak valid.');
        }

        $words = $json['words'] ?? [];
        $out = [];
        foreach (($json['segments'] ?? []) as $s) {
            $sStart = (float) ($s['start'] ?? 0);
            $sEnd = (float) ($s['end'] ?? 0);
            $segWords = [];
            foreach ($words as $w) {
                $wStart = (float) ($w['start'] ?? 0);
                $wEnd = (float) ($w['end'] ?? 0);
                if ($wStart >= $sStart - 0.02 && $wEnd <= $sEnd + 0.08) {
                    $segWords[] = [
                        'word' => trim((string) ($w['word'] ?? '')),
                        'start' => $wStart,
                        'end' => $wEnd,
                    ];
                }
            }
            $out[] = [
                'start' => $sStart,
                'end' => $sEnd,
                'text' => trim((string) ($s['text'] ?? '')),
                'words' => $segWords,
            ];
        }
        return $out;
    }

    private static function probeDuration(string $ffprobe, string $filePath): float
    {
        $res = Utils::run($ffprobe, [
            '-v', 'error',
            '-show_entries', 'format=duration',
            '-of', 'csv=p=0',
            $filePath,
        ]);
        return (float) trim($res['out']);
    }

    public static function transcribeAudio(
        string $ffmpeg,
        string $ffprobe,
        string $audioPath,
        string $lang,
        string $workDir,
        ?callable $onProgress = null
    ): ?array {
        $key = trim(Env::get('OPENAI_API_KEY'));
        if ($key === '') {
            return null;
        }

        $size = @filesize($audioPath) ?: 0;
        if ($size <= self::MAX_WHISPER_BYTES) {
            return self::callWhisperSingle($audioPath, $lang, $key);
        }

        $chunkDir = $workDir . DIRECTORY_SEPARATOR . 'whisper-chunks';
        @mkdir($chunkDir, 0777, true);
        $pattern = $chunkDir . DIRECTORY_SEPARATOR . 'chunk-%03d.mp3';

        Utils::run($ffmpeg, [
            '-y', '-i', $audioPath,
            '-f', 'segment', '-segment_time', '2700',
            '-c', 'copy', $pattern,
        ]);

        $files = glob($chunkDir . DIRECTORY_SEPARATOR . '*.mp3') ?: [];
        sort($files);
        $merged = [];
        $offset = 0.0;

        try {
            $total = count($files);
            foreach ($files as $idx => $chunkPath) {
                if ($onProgress !== null) {
                    $onProgress($idx + 1, $total);
                }
                $dur = self::probeDuration($ffprobe, $chunkPath);
                $segs = self::callWhisperSingle($chunkPath, $lang, $key);
                foreach ($segs as $s) {
                    $wList = [];
                    foreach (($s['words'] ?? []) as $w) {
                        $wList[] = [
                            'word' => $w['word'],
                            'start' => $w['start'] + $offset,
                            'end' => $w['end'] + $offset,
                        ];
                    }
                    $merged[] = [
                        'start' => $s['start'] + $offset,
                        'end' => $s['end'] + $offset,
                        'text' => $s['text'],
                        'words' => $wList,
                    ];
                }
                $offset += $dur;
            }
        } finally {
            foreach ($files as $f) {
                @unlink($f);
            }
            @rmdir($chunkDir);
        }

        return $merged;
    }

    public static function detectSpeechSegments(string $ffmpeg, string $src, float $duration): array
    {
        $res = Utils::run($ffmpeg, [
            '-i', $src,
            '-af', 'silencedetect=noise=-32dB:d=0.55',
            '-vn', '-f', 'null', '-',
        ]);
        $segs = [];
        $cursor = 0.0;
        if (preg_match_all('/silence_start:\s*([\d.]+)[\s\S]*?silence_end:\s*([\d.]+)/', $res['err'], $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $a = (float) $m[1];
                $b = (float) $m[2];
                if ($a - $cursor > 1.0) {
                    $segs[] = ['start' => $cursor, 'end' => $a, 'text' => '', 'words' => []];
                }
                $cursor = $b;
            }
        }
        if ($duration - $cursor > 1.0) {
            $segs[] = ['start' => $cursor, 'end' => $duration, 'text' => '', 'words' => []];
        }
        return !empty($segs) ? $segs : [['start' => 0.0, 'end' => $duration, 'text' => '', 'words' => []]];
    }

    private static function buildPrompt(array $o): string
    {
        $focus = trim((string) ($o['focusPrompt'] ?? ''));
        $focusLine = $focus !== ''
            ? "- Prioritaskan momen yang berkaitan dengan topik/kata kunci berikut: \"{$focus}\".\n"
            : '';

        return "Kamu adalah AI Video Director profesional (seperti Opus Clip) khusus video short-form viral untuk TikTok, Instagram Reels, dan YouTube Shorts.\n"
            . "Dari transkrip berstempel waktu (detik), pilih tepat {$o['count']} momen terbaik yang paling berpotensi viral.\n"
            . "Aturan:\n"
            . "- Durasi tiap klip harus antara {$o['min']} sampai {$o['max']} detik (target sekitar {$o['target']} detik).\n"
            . $focusLine
            . "- Dimulai dari kalimat pembuka yang kuat (hook 3 detik pertama) dan berakhir pada penutup ide yang tuntas.\n"
            . "- Tidak boleh saling tumpang tindih.\n"
            . "- Tulis title, reason, dan caption dalam bahasa yang sama dengan transkrip.\n"
            . "Balas HANYA dengan JSON array valid tanpa teks tambahan, format tiap item:\n"
            . '[{"start":12.3,"end":56.8,"title":"Judul hook singkat (maks 65 karakter)","score":92,"scores":{"hook":94,"flow":90,"value":91,"trend":88},"reason":"Alasan 1-2 kalimat kenapa klip ini kuat dan memicu retensi.","caption":"Caption sosmed menarik + 3-4 hashtag relevan","keywords":["kata1","kata2"]}]';
    }

    private static function formatTranscript(array $segs): string
    {
        $lines = [];
        foreach ($segs as $s) {
            $lines[] = sprintf('[%.1f-%.1f] %s', $s['start'], $s['end'], $s['text']);
        }
        return implode("\n", $lines);
    }

    private static function nearestBoundary(array $segs, float $x, string $key): float
    {
        $best = $segs[0][$key];
        $bestDist = abs($best - $x);
        foreach ($segs as $s) {
            $d = abs($s[$key] - $x);
            if ($d < $bestDist) {
                $bestDist = $d;
                $best = $s[$key];
            }
        }
        return (float) $best;
    }

    private static function normalizePicks(array $arr, array $segs, array $o): array
    {
        $clampScore = fn($v, int $fb) => max(0, min(100, (int) round((float) ($v ?: $fb))));
        $out = [];
        foreach ($arr as $c) {
            if (!is_array($c)) {
                continue;
            }
            $start = self::nearestBoundary($segs, (float) ($c['start'] ?? 0), 'start');
            $end = self::nearestBoundary($segs, (float) ($c['end'] ?? 0), 'end');
            if ($end - $start < 8) {
                continue;
            }
            $overlap = false;
            foreach ($out as $x) {
                if ($start < $x['end'] && $end > $x['start']) {
                    $overlap = true;
                    break;
                }
            }
            if ($overlap) {
                continue;
            }
            $score = $clampScore($c['score'] ?? null, 76);
            $sc = is_array($c['scores'] ?? null) ? $c['scores'] : [];
            $title = mb_substr((string) ($c['title'] ?? ('Klip ' . Utils::fmtTime($start))), 0, 80);
            $out[] = [
                'start' => $start,
                'end' => $end,
                'title' => $title,
                'score' => $score,
                'scores' => [
                    'hook' => $clampScore($sc['hook'] ?? null, $score),
                    'flow' => $clampScore($sc['flow'] ?? null, max(60, $score - 3)),
                    'value' => $clampScore($sc['value'] ?? null, max(60, $score - 2)),
                    'trend' => $clampScore($sc['trend'] ?? null, max(58, $score - 4)),
                ],
                'reason' => mb_substr((string) ($c['reason'] ?? 'Momen dengan hook kuat dan retensi tinggi.'), 0, 320),
                'caption' => mb_substr((string) ($c['caption'] ?? "{$title} #shorts #reels #clips"), 0, 350),
                'keywords' => is_array($c['keywords'] ?? null) ? array_slice(array_map('strval', $c['keywords']), 0, 6) : [],
            ];
        }
        if (empty($out)) {
            throw new RuntimeException('Tidak ada momen valid dari AI.');
        }
        $out = array_slice($out, 0, $o['count']);
        usort($out, fn($a, $b) => $b['score'] <=> $a['score']);
        return $out;
    }

    private static function postJson(string $url, array $headers, array $payload): array
    {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => 120,
            CURLOPT_HTTPHEADER => array_merge(['Content-Type: application/json'], $headers),
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
        ]);
        $body = curl_exec($ch);
        $err = curl_error($ch);
        $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);

        if ($body === false || $code < 200 || $code >= 300) {
            throw new RuntimeException($err !== '' ? $err : substr((string) $body, 0, 220));
        }
        return json_decode((string) $body, true) ?: [];
    }

    private static function askClaude(array $segs, array $o): array
    {
        $model = trim(Env::get('CLAUDE_MODEL', 'claude-sonnet-4-20250514'));
        $json = self::postJson(
            'https://api.anthropic.com/v1/messages',
            [
                'x-api-key: ' . trim(Env::get('ANTHROPIC_API_KEY')),
                'anthropic-version: 2023-06-01',
            ],
            [
                'model' => $model,
                'max_tokens' => 3500,
                'system' => self::buildPrompt($o),
                'messages' => [['role' => 'user', 'content' => self::formatTranscript($segs)]],
            ]
        );
        $text = '';
        foreach (($json['content'] ?? []) as $block) {
            if (($block['type'] ?? '') === 'text') {
                $text .= (string) ($block['text'] ?? '');
            }
        }
        if (!preg_match('/\[[\s\S]*\]/', $text, $m)) {
            throw new RuntimeException('Format JSON Claude tidak valid.');
        }
        $arr = json_decode($m[0], true);
        if (!is_array($arr)) {
            throw new RuntimeException('JSON Claude gagal diurai.');
        }
        return self::normalizePicks($arr, $segs, $o);
    }

    private static function askOpenAi(array $segs, array $o): array
    {
        $model = trim(Env::get('OPENAI_CHAT_MODEL', 'gpt-4o-mini'));
        $json = self::postJson(
            'https://api.openai.com/v1/chat/completions',
            ['Authorization: Bearer ' . trim(Env::get('OPENAI_API_KEY'))],
            [
                'model' => $model,
                'temperature' => 0.4,
                'messages' => [
                    ['role' => 'system', 'content' => self::buildPrompt($o)],
                    ['role' => 'user', 'content' => self::formatTranscript($segs)],
                ],
            ]
        );
        $text = (string) ($json['choices'][0]['message']['content'] ?? '');
        if (!preg_match('/\[[\s\S]*\]/', $text, $m)) {
            throw new RuntimeException('Format JSON OpenAI tidak valid.');
        }
        $arr = json_decode($m[0], true);
        if (!is_array($arr)) {
            throw new RuntimeException('JSON OpenAI gagal diurai.');
        }
        return self::normalizePicks($arr, $segs, $o);
    }

    private static function heuristic(array $segs, float $duration, array $o): array
    {
        $hasText = false;
        foreach ($segs as $s) {
            if (($s['text'] ?? '') !== '') {
                $hasText = true;
                break;
            }
        }

        $focusWords = array_filter(
            preg_split('/[\s,]+/', strtolower(trim((string) ($o['focusPrompt'] ?? '')))) ?: [],
            fn($w) => strlen($w) >= 3
        );

        $cands = [];
        $n = count($segs);
        for ($i = 0; $i < $n; $i++) {
            $j = $i;
            while ($j < $n - 1 && ($segs[$j]['end'] - $segs[$i]['start']) < $o['target']) {
                $j++;
            }
            $start = (float) $segs[$i]['start'];
            $end = (float) $segs[$j]['end'];
            $len = $end - $start;
            if ($len < $o['min'] || $len > $o['max'] + 15) {
                continue;
            }

            $speechDur = 0.0;
            $texts = [];
            for ($k = $i; $k <= $j; $k++) {
                $speechDur += ($segs[$k]['end'] - $segs[$k]['start']);
                if (($segs[$k]['text'] ?? '') !== '') {
                    $texts[] = $segs[$k]['text'];
                }
            }
            $speechRatio = $speechDur / max(1.0, $len);
            $txt = trim(implode(' ', $texts));
            $low = strtolower($txt);

            $qCount = substr_count($txt, '?');
            $exCount = substr_count($txt, '!');
            preg_match_all('/\d+/', $txt, $numMatches);
            $numCount = count($numMatches[0] ?? []);

            $focusBonus = 0;
            foreach ($focusWords as $fw) {
                if (str_contains($low, $fw)) {
                    $focusBonus += 10;
                }
            }

            $hookScore = min(96, (int) round($speechRatio * 65 + ($qCount + $exCount) * 8 + 16));
            $flowScore = min(95, (int) round($speechRatio * 88 + 8));
            $valueScore = min(94, (int) round($speechRatio * 60 + $numCount * 7 + min(20, $focusBonus) + 20));
            $trendScore = min(92, (int) round(($hookScore + $valueScore) / 2));
            $score = min(98, (int) round($speechRatio * 58 + min(30, $qCount * 7 + $exCount * 6 + $numCount * 4) + min(15, $focusBonus) + 14));

            $cands[] = [
                'start' => $start,
                'end' => $end,
                'score' => $score,
                'scores' => ['hook' => $hookScore, 'flow' => $flowScore, 'value' => $valueScore, 'trend' => $trendScore],
                'title' => $hasText ? (mb_substr($txt, 0, 62) . (mb_strlen($txt) > 62 ? '...' : '')) : ('Sorotan ' . Utils::fmtTime($start)),
                'reason' => $hasText
                    ? 'Dipilih dari kepadatan bicara, penekanan tanya/seru, dan angka penting (mode heuristik).'
                    : 'Dipilih dari segmen audio paling aktif & padat suara (mode tanpa transkrip).',
                'caption' => $hasText
                    ? (mb_substr($txt, 0, 110) . '... #shorts #reels #fyp')
                    : ('Cuplikan di menit ' . Utils::fmtTime($start) . ' #shorts #reels #clips'),
                'keywords' => [],
            ];
        }

        usort($cands, fn($a, $b) => $b['score'] <=> $a['score']);
        $chosen = [];
        foreach ($cands as $c) {
            if (count($chosen) >= $o['count']) {
                break;
            }
            $overlap = false;
            foreach ($chosen as $x) {
                if ($c['end'] <= $x['start'] || $c['start'] >= $x['end']) {
                    continue;
                }
                $overlap = true;
                break;
            }
            if (!$overlap) {
                $chosen[] = $c;
            }
        }

        if (empty($chosen)) {
            $chosen[] = [
                'start' => 0.0,
                'end' => min($duration, (float) $o['max']),
                'score' => 70,
                'scores' => ['hook' => 72, 'flow' => 70, 'value' => 68, 'trend' => 69],
                'title' => 'Klip Pembuka',
                'reason' => 'Video berdurasi singkat, diambil dari segmen pembuka terbaik.',
                'caption' => 'Cuplikan pilihan terbaik #shorts #reels #fyp',
                'keywords' => [],
            ];
        }
        return $chosen;
    }

    public static function pickBestMoments(array $segs, float $duration, array $o, array &$notes): array
    {
        $hasText = false;
        foreach ($segs as $s) {
            if (($s['text'] ?? '') !== '') {
                $hasText = true;
                break;
            }
        }

        if (trim(Env::get('ANTHROPIC_API_KEY')) !== '' && $hasText) {
            try {
                return ['picks' => self::askClaude($segs, $o), 'engine' => 'claude'];
            } catch (Throwable $e) {
                $notes[] = 'Claude AI gagal (' . $e->getMessage() . '), mencoba cadangan...';
            }
        }

        if (trim(Env::get('OPENAI_API_KEY')) !== '' && $hasText) {
            try {
                return ['picks' => self::askOpenAi($segs, $o), 'engine' => 'openai-gpt'];
            } catch (Throwable $e) {
                $notes[] = 'OpenAI GPT gagal (' . $e->getMessage() . '), memakai mode heuristik.';
            }
        }

        return ['picks' => self::heuristic($segs, $duration, $o), 'engine' => 'heuristic'];
    }
}
