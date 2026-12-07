<?php

require_once __DIR__ . '/bootstrap.php';

header('Content-Type: application/json; charset=utf-8');

function jsonOut(mixed $data, int $status = 200): never
{
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}

function readJsonBody(): array
{
    $raw = file_get_contents('php://input');
    if ($raw === false || trim($raw) === '') {
        return $_POST;
    }
    $decoded = json_decode($raw, true);
    return is_array($decoded) ? $decoded : $_POST;
}

$action = (string) ($_GET['action'] ?? '');

try {
    switch ($action) {
        case 'system':
            $engine = Utils::getEngineCapabilities();
            $stInfo = $storage->getInfo();
            $openai = trim(Env::get('OPENAI_API_KEY'));
            $claude = trim(Env::get('ANTHROPIC_API_KEY'));
            jsonOut([
                'engine' => $engine,
                'ai' => [
                    'whisper' => $openai !== '',
                    'claude' => $claude !== '',
                    'openaiChat' => $openai !== '',
                    'openaiMasked' => Env::mask($openai),
                    'claudeMasked' => Env::mask($claude),
                    'claudeModel' => Env::get('CLAUDE_MODEL', 'claude-sonnet-4-20250514'),
                    'openaiChatModel' => Env::get('OPENAI_CHAT_MODEL', 'gpt-4o-mini'),
                ],
                'storage' => $stInfo,
            ]);

        case 'save_settings':
            $b = readJsonBody();
            $updates = [];
            if (array_key_exists('openaiKey', $b) && $b['openaiKey'] !== '__KEEP__') {
                $updates['OPENAI_API_KEY'] = trim((string) $b['openaiKey']);
            }
            if (array_key_exists('claudeKey', $b) && $b['claudeKey'] !== '__KEEP__') {
                $updates['ANTHROPIC_API_KEY'] = trim((string) $b['claudeKey']);
            }
            if (!empty($b['claudeModel'])) {
                $updates['CLAUDE_MODEL'] = trim((string) $b['claudeModel']);
            }
            if (!empty($b['openaiChatModel'])) {
                $updates['OPENAI_CHAT_MODEL'] = trim((string) $b['openaiChatModel']);
            }
            if (!empty($updates)) {
                Env::setMany($updates);
            }
            jsonOut(['ok' => true]);

        case 'storage':
            $b = readJsonBody();
            $dataDir = trim((string) ($b['dataDir'] ?? ''));
            if ($dataDir === '') {
                jsonOut(['error' => 'Path folder penyimpanan tidak boleh kosong.'], 400);
            }
            $info = $storage->setDataDir($dataDir, (string) ($b['tempDir'] ?? ''), true);
            $jobs = $storage->loadAllJobs();
            jsonOut(['storage' => $info, 'jobs' => $jobs]);

        case 'jobs':
            $jobs = $storage->loadAllJobs();
            $list = array_map(fn($j) => [
                'id' => $j['id'],
                'name' => $j['name'] ?? 'Tanpa Nama',
                'createdAt' => $j['createdAt'] ?? 0,
                'status' => $j['status'] ?? 'error',
                'step' => $j['step'] ?? '',
                'progress' => $j['progress'] ?? 0,
                'duration' => $j['duration'] ?? 0,
                'clipCount' => count($j['clips'] ?? []),
                'aiEngine' => $j['aiEngine'] ?? null,
                'topScore' => !empty($j['clips']) ? max(array_column($j['clips'], 'score')) : null,
                'error' => $j['error'] ?? null,
            ], $jobs);
            jsonOut($list);

        case 'job':
            $id = (string) ($_GET['id'] ?? '');
            $job = $storage->loadJob($id);
            if ($job === null) {
                jsonOut(['error' => 'Proyek tidak ditemukan.'], 404);
            }
            jsonOut($job);

        case 'delete_job':
            $id = (string) ($_GET['id'] ?? '');
            if ($id === '') {
                jsonOut(['error' => 'ID proyek diperlukan.'], 400);
            }
            $storage->deleteJob($id);
            jsonOut(['ok' => true]);

        case 'upload_chunk':
            $storage->ensureDirs();
            $uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($_POST['uploadId'] ?? ''));
            $chunkIndex = (int) ($_POST['chunkIndex'] ?? 0);
            $totalChunks = max(1, (int) ($_POST['totalChunks'] ?? 1));
            $fileName = basename((string) ($_POST['fileName'] ?? 'video.mp4'));

            if ($uploadId === '' || empty($_FILES['chunk']['tmp_name'])) {
                jsonOut(['error' => 'Potongan file tidak valid.'], 400);
            }

            $partPath = $storage->tempDir . DIRECTORY_SEPARATOR . "upload_{$uploadId}.part";
            $in = fopen($_FILES['chunk']['tmp_name'], 'rb');
            $out = fopen($partPath, $chunkIndex === 0 ? 'wb' : 'ab');
            if (!$in || !$out) {
                jsonOut(['error' => 'Gagal menulis file sementara di server.'], 500);
            }
            stream_copy_to_stream($in, $out);
            fclose($in);
            fclose($out);

            $done = ($chunkIndex + 1) >= $totalChunks;
            jsonOut([
                'ok' => true,
                'done' => $done,
                'uploadId' => $uploadId,
                'fileName' => $fileName,
                'size' => $done ? (@filesize($partPath) ?: 0) : null,
            ]);

        case 'create_job':
            $stInfo = $storage->getInfo();
            if (!$stInfo['writable']) {
                jsonOut(['error' => "Penyimpanan ({$stInfo['dataDir']}) tidak bisa ditulis. Periksa sambungan flashdisk."], 400);
            }
            $caps = Utils::getEngineCapabilities();
            if (!$caps['ffmpeg'] || !$caps['ffprobe']) {
                jsonOut(['error' => 'FFmpeg / FFprobe tidak ditemukan di server.'], 500);
            }

            $b = readJsonBody();
            $uploadId = preg_replace('/[^a-zA-Z0-9_-]/', '', (string) ($b['uploadId'] ?? ''));
            $localPath = trim((string) ($b['localPath'] ?? ''), " \t\n\r\0\x0B\"'");
            $videoUrl = trim((string) ($b['videoUrl'] ?? ''));

            $sourceMeta = null;
            if ($uploadId !== '') {
                $partPath = $storage->tempDir . DIRECTORY_SEPARATOR . "upload_{$uploadId}.part";
                if (!is_file($partPath)) {
                    jsonOut(['error' => 'File upload tidak ditemukan di folder sementara.'], 400);
                }
                $origName = basename((string) ($b['fileName'] ?? 'video.mp4'));
                $sourceMeta = [
                    'type' => 'upload',
                    'path' => $partPath,
                    'originalName' => $origName,
                ];
            } elseif ($localPath !== '') {
                if (!is_file($localPath)) {
                    jsonOut(['error' => 'File lokal tidak ditemukan di path tersebut: ' . $localPath], 400);
                }
                $sourceMeta = [
                    'type' => 'local',
                    'path' => $localPath,
                    'originalName' => basename($localPath),
                ];
            } elseif ($videoUrl !== '') {
                try {
                    $validUrl = Utils::validateVideoUrl($videoUrl);
                } catch (InvalidArgumentException $e) {
                    jsonOut(['error' => $e->getMessage()], 400);
                }
                $sourceMeta = [
                    'type' => 'url',
                    'url' => $validUrl,
                    'originalName' => Utils::guessUrlLabel($validUrl),
                ];
            } else {
                jsonOut(['error' => 'Pilih file video, masukkan link URL, atau isi path file lokal.'], 400);
            }

            $clamp = fn($v, int $a, int $bMax, int $d) => min($bMax, max($a, (int) ($v ?: $d)));
            $target = $clamp($b['duration'] ?? 45, 15, 120, 45);
            $allowedAspects = ['9:16-blur', '9:16-crop', '1:1', '16:9'];
            $allowedSubs = ['opus', 'hormozi', 'boxed', 'minimal', 'none'];
            $aspect = in_array($b['aspect'] ?? '', $allowedAspects, true) ? $b['aspect'] : '9:16-blur';
            $subStyle = in_array($b['subStyle'] ?? '', $allowedSubs, true) ? $b['subStyle'] : 'opus';

            $jobId = bin2hex(random_bytes(8));
            $options = [
                'count' => $clamp($b['count'] ?? 5, 1, 10, 5),
                'target' => $target,
                'min' => max(10, $target - 15),
                'max' => $target + 15,
                'lang' => (string) ($b['lang'] ?? 'id'),
                'aspect' => $aspect,
                'subStyle' => $subStyle,
                'hookOverlay' => !empty($b['hookOverlay']),
                'focusPrompt' => mb_substr(trim((string) ($b['focusPrompt'] ?? '')), 0, 160),
            ];

            $job = [
                'id' => $jobId,
                'name' => $sourceMeta['originalName'],
                'createdAt' => time(),
                'status' => 'processing',
                'step' => 'Menyiapkan antrean proses',
                'progress' => 2,
                'duration' => 0,
                'resolution' => null,
                'hasTranscript' => false,
                'aiEngine' => null,
                'options' => $options,
                'sourceMeta' => $sourceMeta,
                'clips' => [],
                'notes' => [],
            ];

            $storage->saveJob($job);
            Utils::spawnBackgroundWorker(Utils::findPhpCli(), __DIR__ . DIRECTORY_SEPARATOR . 'worker.php', $jobId);
            jsonOut(['id' => $jobId]);

        case 'rerender_clip':
            @set_time_limit(0);
            $b = readJsonBody();
            $jobId = (string) ($b['jobId'] ?? '');
            $index = (int) ($b['index'] ?? 0);
            $job = $storage->loadJob($jobId);
            if ($job === null || ($job['status'] ?? '') !== 'done') {
                jsonOut(['error' => 'Proyek belum selesai atau tidak ditemukan.'], 404);
            }
            $pos = $index - 1;
            if (!isset($job['clips'][$pos])) {
                jsonOut(['error' => 'Klip tidak ditemukan.'], 404);
            }

            $clip = $job['clips'][$pos];
            $dur = (float) ($job['duration'] ?? 0);
            $start = max(0.0, min($dur - 5.0, (float) ($b['start'] ?? $clip['start'])));
            $end = max($start + 5.0, min($dur, (float) ($b['end'] ?? $clip['end'])));
            $aspect = (string) ($b['aspect'] ?? $clip['aspect'] ?? '9:16-blur');
            $subStyle = (string) ($b['subStyle'] ?? $clip['subStyle'] ?? 'opus');
            $hookOverlay = array_key_exists('hookOverlay', $b) ? (bool) $b['hookOverlay'] : !empty($clip['hookOverlay']);
            $version = ((int) ($clip['version'] ?? 1)) + 1;

            $ffmpeg = Utils::findBinary('ffmpeg');
            if ($ffmpeg === null) {
                jsonOut(['error' => 'FFmpeg tidak ditemukan.'], 500);
            }

            $dir = $storage->jobDir($jobId);
            $srcName = $job['srcName'] ?? 'source.mp4';
            $segs = $storage->loadSegments($jobId);

            $pick = array_merge($clip, ['start' => $start, 'end' => $end]);
            $rendered = Render::renderClip($ffmpeg, $dir, $srcName, $pick, $clip['index'], $segs, [
                'aspect' => $aspect,
                'subStyle' => $subStyle,
                'hookOverlay' => $hookOverlay,
                'versionTag' => $version,
            ]);

            $job['clips'][$pos] = array_merge($clip, [
                'start' => $start,
                'end' => $end,
                'aspect' => $aspect,
                'subStyle' => $subStyle,
                'hookOverlay' => $hookOverlay,
                'version' => $version,
                'transcript' => Render::extractClipTranscript($segs, $start, $end),
                'url' => 'media.php?job=' . rawurlencode($jobId) . '&file=' . rawurlencode($rendered['mp4']) . '&v=' . $version,
                'srtUrl' => $rendered['srt'] ? ('media.php?job=' . rawurlencode($jobId) . '&file=' . rawurlencode($rendered['srt']) . '&v=' . $version) : null,
                'subtitleBurned' => $rendered['subtitleBurned'],
            ]);
            $storage->saveJob($job);
            jsonOut($job['clips'][$pos]);

        case 'update_clip_meta':
            $b = readJsonBody();
            $jobId = (string) ($b['jobId'] ?? '');
            $index = (int) ($b['index'] ?? 0);
            $job = $storage->loadJob($jobId);
            if ($job === null || !isset($job['clips'][$index - 1])) {
                jsonOut(['error' => 'Klip tidak ditemukan.'], 404);
            }
            if (isset($b['title'])) {
                $job['clips'][$index - 1]['title'] = mb_substr(trim((string) $b['title']), 0, 100);
            }
            if (isset($b['caption'])) {
                $job['clips'][$index - 1]['caption'] = mb_substr(trim((string) $b['caption']), 0, 500);
            }
            $storage->saveJob($job);
            jsonOut($job['clips'][$index - 1]);

        default:
            jsonOut(['error' => 'Action API tidak dikenal.'], 404);
    }
} catch (Throwable $e) {
    jsonOut(['error' => $e->getMessage()], 500);
}
