<?php

@set_time_limit(0);
@ini_set('memory_limit', '1024M');

require_once __DIR__ . '/bootstrap.php';

$jobId = $argv[1] ?? '';
if ($jobId === '') {
    exit(1);
}

$job = $storage->loadJob($jobId);
if ($job === null) {
    exit(1);
}

$setProgress = function (string $step, int $pct) use (&$job, $storage): void {
    $job['step'] = $step;
    $job['progress'] = $pct;
    $storage->saveJob($job);
};

try {
    $ffmpeg = Utils::findBinary('ffmpeg');
    $ffprobe = Utils::findBinary('ffprobe');
    if ($ffmpeg === null || $ffprobe === null) {
        throw new RuntimeException('FFmpeg atau FFprobe tidak ditemukan.');
    }

    $dir = $storage->jobDir($jobId);
    if (!is_dir($dir)) {
        @mkdir($dir, 0777, true);
    }

    $sourceMeta = $job['sourceMeta'] ?? [];
    $srcType = (string) ($sourceMeta['type'] ?? '');
    if ($srcType === 'url') {
        $setProgress('Mengunduh video dari link', 4);
        $dl = Utils::downloadVideoFromUrl((string) ($sourceMeta['url'] ?? ''), $dir, $ffmpeg);
        $srcPath = $dl['path'];
        $srcName = basename($srcPath);
        if (!empty($dl['title'])) {
            $job['name'] = $dl['title'];
        }
    } else {
        $ext = pathinfo((string) ($sourceMeta['originalName'] ?? 'video.mp4'), PATHINFO_EXTENSION) ?: 'mp4';
        $srcName = "source.{$ext}";
        $srcPath = $dir . DIRECTORY_SEPARATOR . $srcName;
        $origPath = (string) ($sourceMeta['path'] ?? '');

        if ($srcType === 'upload') {
            $setProgress('Memindahkan video ke penyimpanan', 4);
            if (!@rename($origPath, $srcPath)) {
                if (!@copy($origPath, $srcPath)) {
                    throw new RuntimeException('Gagal memindahkan video upload ke folder proyek.');
                }
                @unlink($origPath);
            }
        } else {
            $setProgress('Menyalin video dari folder lokal/flashdisk', 4);
            if (!@copy($origPath, $srcPath)) {
                throw new RuntimeException("Gagal menyalin file lokal: {$origPath}");
            }
        }
    }
    unset($job['sourceMeta']);
    $job['srcName'] = $srcName;

    $setProgress('Membaca metadata video', 8);
    $probe = Utils::run($ffprobe, [
        '-v', 'error',
        '-show_entries', 'format=duration:stream=width,height',
        '-of', 'json',
        $srcPath,
    ]);
    $meta = json_decode($probe['out'], true) ?: [];
    $job['duration'] = (float) ($meta['format']['duration'] ?? 0);
    foreach (($meta['streams'] ?? []) as $st) {
        if (!empty($st['width']) && !empty($st['height'])) {
            $job['resolution'] = "{$st['width']}x{$st['height']}";
            break;
        }
    }
    if ($job['duration'] <= 0) {
        throw new RuntimeException('File tidak terbaca sebagai video yang valid.');
    }

    $setProgress('Mengekstrak audio untuk AI', 14);
    $audioPath = $dir . DIRECTORY_SEPARATOR . 'audio.mp3';
    Utils::run($ffmpeg, ['-y', '-i', $srcPath, '-vn', '-ac', '1', '-ar', '16000', '-b:a', '32k', $audioPath]);

    $setProgress('Transkripsi suara (Whisper AI)', 24);
    $options = $job['options'] ?? [];
    $segs = null;
    try {
        $segs = Ai::transcribeAudio(
            $ffmpeg,
            $ffprobe,
            $audioPath,
            (string) ($options['lang'] ?? 'id'),
            $dir,
            function (int $idx, int $total) use ($setProgress): void {
                $setProgress("Transkripsi bagian {$idx}/{$total}", 24 + (int) round((16 * $idx) / max(1, $total)));
            }
        );
    } catch (Throwable $e) {
        $job['notes'][] = 'Transkripsi Whisper gagal (' . $e->getMessage() . '), beralih ke deteksi audio FFmpeg.';
    }

    if ($segs === null) {
        if (trim(Env::get('OPENAI_API_KEY')) === '') {
            $job['notes'][] = 'OPENAI_API_KEY belum diisi, jadi transkrip & subtitle animasi otomatis dilewati (isi di menu API Key).';
        }
        $segs = Ai::detectSpeechSegments($ffmpeg, $srcPath, $job['duration']);
    }

    $storage->saveSegments($jobId, $segs);
    $hasTranscript = false;
    foreach ($segs as $s) {
        if (($s['text'] ?? '') !== '') {
            $hasTranscript = true;
            break;
        }
    }
    $job['hasTranscript'] = $hasTranscript;

    $setProgress('Menilai momen viral dengan AI', 48);
    $notes = $job['notes'];
    $picked = Ai::pickBestMoments($segs, $job['duration'], $options, $notes);
    $job['notes'] = $notes;
    $job['aiEngine'] = $picked['engine'];
    $picks = $picked['picks'];
    $storage->saveJob($job);

    $total = count($picks);
    foreach ($picks as $i => $p) {
        $num = $i + 1;
        $setProgress("Merender klip {$num} dari {$total}", 56 + (int) round((40 * $i) / max(1, $total)));
        $rendered = Render::renderClip($ffmpeg, $dir, $srcName, $p, $num, $segs, [
            'aspect' => $options['aspect'] ?? '9:16-blur',
            'subStyle' => $options['subStyle'] ?? 'opus',
            'hookOverlay' => !empty($options['hookOverlay']),
        ]);
        if (!empty($rendered['note']) && $i === 0) {
            $job['notes'][] = 'Subtitle ASS dilewati karena libass tidak didukung pada build FFmpeg ini.';
        }

        $job['clips'][] = array_merge($p, [
            'index' => $num,
            'aspect' => $options['aspect'] ?? '9:16-blur',
            'subStyle' => $options['subStyle'] ?? 'opus',
            'hookOverlay' => !empty($options['hookOverlay']),
            'transcript' => Render::extractClipTranscript($segs, (float) $p['start'], (float) $p['end']),
            'url' => 'media.php?job=' . rawurlencode($jobId) . '&file=' . rawurlencode($rendered['mp4']),
            'srtUrl' => $rendered['srt'] ? ('media.php?job=' . rawurlencode($jobId) . '&file=' . rawurlencode($rendered['srt'])) : null,
            'subtitleBurned' => $rendered['subtitleBurned'],
            'version' => 1,
        ]);
    }

    $job['status'] = 'done';
    $setProgress('Selesai', 100);
} catch (Throwable $e) {
    $job['status'] = 'error';
    $job['error'] = $e->getMessage();
    $storage->saveJob($job);
}
