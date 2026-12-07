const $ = (s) => document.querySelector(s);

const state = {
  system: null,
  jobs: [],
  activeJobId: null,
  activeJob: null,
  inputMode: 'upload',
  chosenFile: null,
  aspect: '9:16-blur',
  subStyle: 'opus',
  sortBy: 'score',
  showSafeZone: false,
  pollTimer: null,
};

function fmtTime(sec) {
  const s = Math.max(0, Math.floor(Number(sec) || 0));
  const h = Math.floor(s / 3600);
  const m = Math.floor((s % 3600) / 60);
  const r = s % 60;
  return h > 0
    ? `${h}:${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`
    : `${String(m).padStart(2, '0')}:${String(r).padStart(2, '0')}`;
}

function fmtBytes(bytes) {
  if (!bytes) return '0 B';
  const units = ['B', 'KB', 'MB', 'GB', 'TB'];
  let v = bytes;
  let i = 0;
  while (v >= 1024 && i < units.length - 1) {
    v /= 1024;
    i++;
  }
  return `${v.toFixed(v >= 10 ? 0 : 1)} ${units[i]}`;
}

function scoreGrade(score) {
  if (score >= 88) return 'Potensi Viral';
  if (score >= 75) return 'Sangat Kuat';
  if (score >= 60) return 'Bagus';
  return 'Standar';
}

function toast(msg, type = 'ok') {
  const el = document.createElement('div');
  el.className = `toast ${type}`;
  el.textContent = msg;
  $('#toast-stack').append(el);
  setTimeout(() => el.remove(), 3200);
}

function confirmDialog(title, desc) {
  return new Promise((resolve) => {
    $('#confirm-title').textContent = title;
    $('#confirm-desc').textContent = desc;
    $('#confirm-modal').hidden = false;
    const close = (val) => {
      $('#confirm-modal').hidden = true;
      $('#confirm-ok').onclick = null;
      $('#confirm-cancel').onclick = null;
      resolve(val);
    };
    $('#confirm-ok').onclick = () => close(true);
    $('#confirm-cancel').onclick = () => close(false);
  });
}

async function apiGet(action, params = {}) {
  const qs = new URLSearchParams({ action, ...params });
  const res = await fetch(`api.php?${qs.toString()}`);
  const data = await res.json();
  if (!res.ok) throw new Error(data.error || 'Permintaan gagal');
  return data;
}

async function apiPost(action, body = {}) {
  const res = await fetch(`api.php?action=${encodeURIComponent(action)}`, {
    method: 'POST',
    headers: { 'content-type': 'application/json' },
    body: JSON.stringify(body),
  });
  const data = await res.json();
  if (!res.ok) throw new Error(data.error || 'Permintaan gagal');
  return data;
}

async function fetchSystem() {
  state.system = await apiGet('system');
  renderSystemBar();
}

async function fetchJobs() {
  state.jobs = await apiGet('jobs');
  renderSidebar();
}

function renderSystemBar() {
  const sys = state.system;
  if (!sys) return;

  const ff = $('#pill-ffmpeg');
  ff.className = `pill ${sys.engine.ffmpeg ? 'ok' : 'err'}`;
  ff.querySelector('.label').textContent = sys.engine.ffmpeg ? 'FFmpeg Siap' : 'FFmpeg Hilang';

  const urlHint = $('#url-engine-hint');
  if (urlHint) {
    urlHint.textContent = sys.engine.ytdlp
      ? 'yt-dlp siap — mendukung link YouTube, TikTok, Instagram, Facebook, dan URL MP4 langsung.'
      : 'yt-dlp belum terpasang — saat ini hanya mendukung URL file video langsung (.mp4/.mov/.webm).';
  }

  const aiBtn = $('#btn-api-modal');
  const hasW = sys.ai.whisper;
  const hasLlm = sys.ai.claude || sys.ai.openaiChat;
  if (hasW && hasLlm) {
    aiBtn.className = 'pill btn-pill ok';
    aiBtn.querySelector('.label').textContent = sys.ai.claude ? 'Whisper + Claude AI' : 'Whisper + GPT AI';
  } else if (hasW) {
    aiBtn.className = 'pill btn-pill ok';
    aiBtn.querySelector('.label').textContent = 'Whisper AI Aktif';
  } else {
    aiBtn.className = 'pill btn-pill warn';
    aiBtn.querySelector('.label').textContent = 'Atur API Key (Heuristik)';
  }

  const st = sys.storage;
  const tag = st.isRemovable ? 'Flashdisk' : 'Lokal';
  const space = st.freeBytes ? ` • ${fmtBytes(st.freeBytes)} kosong` : '';
  const text = st.writable
    ? `${tag}: ${st.dataDir}${space}`
    : `Penyimpanan Bermasalah (${st.dataDir})`;
  $('#storage-label').textContent = text;
  $('#btn-storage').style.borderColor = st.writable ? '' : 'var(--danger)';
  $('#create-storage-hint').textContent = `Proyek & klip disimpan ke: ${st.dataDir}`;
}

function renderSidebar() {
  $('#project-count').textContent = String(state.jobs.length);
  const list = $('#project-list');
  list.replaceChildren();

  if (!state.jobs.length) {
    const empty = document.createElement('p');
    empty.className = 'hint-text';
    empty.textContent = 'Belum ada proyek tersimpan di lokasi penyimpanan ini.';
    list.append(empty);
    return;
  }

  for (const job of state.jobs) {
    const item = document.createElement('div');
    item.className = `project-item${state.activeJobId === job.id ? ' active' : ''}`;
    item.onclick = () => openJob(job.id);

    const name = document.createElement('div');
    name.className = 'pname';
    name.textContent = job.name || 'Proyek Video';

    const meta = document.createElement('div');
    meta.className = 'pmeta';
    if (job.status === 'done') {
      if (job.topScore) {
        const ms = document.createElement('span');
        ms.className = 'mini-score';
        ms.textContent = `${job.topScore}`;
        meta.append(ms);
      }
      meta.append(`${job.clipCount} klip • ${fmtTime(job.duration)}`);
    } else if (job.status === 'error') {
      meta.textContent = 'Gagal memproses';
    } else {
      meta.textContent = `${job.step} (${job.progress}%)`;
    }

    const del = document.createElement('button');
    del.className = 'project-del';
    del.type = 'button';
    del.title = 'Hapus proyek';
    del.textContent = '×';
    del.onclick = async (e) => {
      e.stopPropagation();
      const ok = await confirmDialog('Hapus Proyek?', `Video dan semua klip hasil dari "${job.name}" akan dihapus permanen.`);
      if (!ok) return;
      await apiGet('delete_job', { id: job.id });
      if (state.activeJobId === job.id) showCreateView();
      await Promise.all([fetchJobs(), fetchSystem()]);
      toast('Proyek berhasil dihapus.');
    };

    item.append(name, meta, del);
    list.append(item);
  }
}

function showCreateView() {
  clearTimeout(state.pollTimer);
  state.activeJobId = null;
  state.activeJob = null;
  $('#view-create').hidden = false;
  $('#view-progress').hidden = true;
  $('#view-results').hidden = true;
  renderSidebar();
}

function setInputMode(mode) {
  state.inputMode = mode;
  $('#tab-upload').classList.toggle('active', mode === 'upload');
  $('#tab-url').classList.toggle('active', mode === 'url');
  $('#tab-local').classList.toggle('active', mode === 'local');
  $('#panel-upload').hidden = mode !== 'upload';
  $('#panel-url').hidden = mode !== 'url';
  $('#panel-local').hidden = mode !== 'local';
  updateGoButton();
}

function updateGoButton() {
  let ready = false;
  if (state.inputMode === 'upload') {
    ready = Boolean(state.chosenFile);
  } else if (state.inputMode === 'url') {
    ready = /^https?:\/\/.+/i.test($('#video-url').value.trim());
  } else {
    ready = Boolean($('#local-path').value.trim());
  }
  $('#go-btn').disabled = !ready;
}

async function openJob(id) {
  clearTimeout(state.pollTimer);
  state.activeJobId = id;
  renderSidebar();

  try {
    const job = await apiGet('job', { id });
    state.activeJob = job;
    if (job.status === 'done') {
      renderResults(job);
      await fetchJobs();
    } else {
      renderProgress(job);
      if (job.status === 'processing') {
        state.pollTimer = setTimeout(() => openJob(id), 1400);
      } else {
        await fetchJobs();
      }
    }
  } catch {
    showCreateView();
  }
}

function renderProgress(job) {
  $('#view-create').hidden = true;
  $('#view-results').hidden = true;
  $('#view-progress').hidden = false;

  const pct = Number(job.progress || 0);
  $('#prog-title').textContent = job.name || 'Memproses Video';
  $('#prog-step').textContent = job.status === 'error' ? 'Proses Terhenti' : job.step;
  $('#prog-pct').textContent = `${pct}%`;
  $('#prog-fill').style.width = `${pct}%`;
  $('#prog-notes').textContent = (job.notes || []).join(' • ');

  document.querySelectorAll('#prog-stepper .step-node').forEach((node) => {
    const min = Number(node.dataset.min || 0);
    node.classList.toggle('done', pct > min + 14);
    node.classList.toggle('active', pct >= min && pct <= min + 14);
  });

  const errBox = $('#prog-error');
  if (job.status === 'error') {
    errBox.hidden = false;
    errBox.textContent = job.error || 'Terjadi kesalahan saat memproses video.';
  } else {
    errBox.hidden = true;
  }
}

function renderResults(job) {
  $('#view-create').hidden = true;
  $('#view-progress').hidden = true;
  $('#view-results').hidden = false;

  $('#res-title').textContent = job.name;
  const engineLabel =
    job.aiEngine === 'claude' ? 'Claude AI' : job.aiEngine === 'openai-gpt' ? 'OpenAI GPT' : 'Heuristik';
  $('#res-meta').textContent = [
    `Durasi asli ${fmtTime(job.duration)}`,
    job.resolution ? `Resolusi ${job.resolution}` : null,
    `AI: ${engineLabel}`,
    `${(job.clips || []).length} klip siap posting`,
  ].filter(Boolean).join(' • ');

  const notesEl = $('#res-notes');
  notesEl.textContent = (job.notes || []).join(' • ');
  notesEl.hidden = !(job.notes && job.notes.length);

  // Timeline
  const track = $('#timeline-track');
  track.replaceChildren();
  (job.clips || []).forEach((c) => {
    const cut = document.createElement('button');
    cut.type = 'button';
    cut.className = 'timeline-cut';
    cut.title = `#${c.index} ${c.title} (Skor ${c.score})`;
    cut.style.left = `${(c.start / Math.max(1, job.duration)) * 100}%`;
    cut.style.width = `${Math.max(2.2, ((c.end - c.start) / Math.max(1, job.duration)) * 100)}%`;
    cut.textContent = `#${c.index}`;
    cut.onclick = () => {
      document.getElementById(`clip-card-${c.index}`)?.scrollIntoView({ behavior: 'smooth', block: 'center' });
    };
    track.append(cut);
  });
  $('#tl-end').textContent = fmtTime(job.duration);

  const sorted = [...(job.clips || [])].sort((a, b) =>
    state.sortBy === 'score' ? b.score - a.score : a.start - b.start
  );
  const list = $('#clips-list');
  list.replaceChildren();
  sorted.forEach((clip) => list.append(buildClipCard(job, clip)));
}

function buildScoreGauge(score) {
  const r = 18;
  const circ = 2 * Math.PI * r;
  const offset = circ - (Math.max(0, Math.min(100, score)) / 100) * circ;
  const color = score >= 85 ? '#10b981' : score >= 70 ? '#fbbf24' : '#7c5cff';

  const wrap = document.createElement('div');
  wrap.className = 'score-gauge';
  wrap.innerHTML = `
    <div class="ring-wrap">
      <svg width="46" height="46" viewBox="0 0 46 46">
        <circle cx="23" cy="23" r="${r}" fill="none" stroke="rgba(255,255,255,0.1)" stroke-width="4.5"></circle>
        <circle cx="23" cy="23" r="${r}" fill="none" stroke="${color}" stroke-width="4.5" stroke-linecap="round"
          stroke-dasharray="${circ}" stroke-dashoffset="${offset}"></circle>
      </svg>
      <div class="ring-val" style="color:${color}">${score}</div>
    </div>
    <div>
      <div class="score-grade">${scoreGrade(score)}</div>
      <div class="score-sub">Skor Viralitas</div>
    </div>
  `;
  return wrap;
}

function buildClipCard(job, clip) {
  const card = document.createElement('article');
  card.className = 'clip-card';
  card.id = `clip-card-${clip.index}`;

  // Phone preview
  const phone = document.createElement('div');
  phone.className = 'phone-frame';

  const video = document.createElement('video');
  video.className = 'clip-video';
  if (clip.aspect === '1:1') video.classList.add('ratio-1-1');
  if (clip.aspect === '16:9') video.classList.add('ratio-16-9');
  video.src = clip.url;
  video.controls = true;
  video.preload = 'metadata';

  const sz = document.createElement('div');
  sz.className = 'safezone-overlay';
  sz.hidden = !state.showSafeZone;
  sz.innerHTML = `
    <div class="sz-right">
      <div class="sz-dot"></div><div class="sz-dot"></div><div class="sz-dot"></div>
    </div>
    <div class="sz-bottom">Area UI Caption &amp; Tombol</div>
  `;
  phone.append(video, sz);

  // Right info column
  const info = document.createElement('div');

  const head = document.createElement('div');
  head.className = 'clip-head';

  const titleBox = document.createElement('div');
  titleBox.style.flex = '1';
  const titleInput = document.createElement('input');
  titleInput.className = 'clip-title-input';
  titleInput.value = clip.title || `Klip #${clip.index}`;
  titleInput.title = 'Klik untuk mengedit judul klip';
  titleInput.onchange = async () => {
    try {
      await apiPost('update_clip_meta', { jobId: job.id, index: clip.index, title: titleInput.value });
      toast('Judul klip disimpan.');
    } catch (e) {
      toast(e.message, 'err');
    }
  };

  const timeMeta = document.createElement('div');
  timeMeta.className = 'clip-time mono';
  timeMeta.textContent = `#${clip.index} • ${fmtTime(clip.start)} → ${fmtTime(clip.end)} (${Math.round(clip.end - clip.start)}d) • ${clip.aspect} • Sub: ${clip.subStyle}`;
  titleBox.append(titleInput, timeMeta);

  head.append(titleBox, buildScoreGauge(clip.score));

  // 4-pillar scores
  const sc = clip.scores || { hook: clip.score, flow: clip.score, value: clip.score, trend: clip.score };
  const subscores = document.createElement('div');
  subscores.className = 'subscores';
  [
    ['Hook 3d', sc.hook],
    ['Alur Cerita', sc.flow],
    ['Nilai Isi', sc.value],
    ['Potensi Tren', sc.trend],
  ].forEach(([lbl, val]) => {
    const item = document.createElement('div');
    item.className = 'subscore-item';
    item.innerHTML = `<div class="slabel"><span>${lbl}</span><span>${val}</span></div><div class="sbar"><div style="width:${val}%"></div></div>`;
    subscores.append(item);
  });

  // Inspector Tabs
  const itabs = document.createElement('div');
  itabs.className = 'inspector-tabs';
  const tInsight = document.createElement('button');
  tInsight.type = 'button';
  tInsight.className = 'itab active';
  tInsight.textContent = 'Insight & Caption';
  const tTrans = document.createElement('button');
  tTrans.type = 'button';
  tTrans.className = 'itab';
  tTrans.textContent = 'Transkrip Klip';
  const tEdit = document.createElement('button');
  tEdit.type = 'button';
  tEdit.className = 'itab';
  tEdit.textContent = 'Potong & Ubah Gaya';
  itabs.append(tInsight, tTrans, tEdit);

  // Panel 1: Insight & Caption
  const pInsight = document.createElement('div');
  pInsight.className = 'inspector-panel';
  const reasonP = document.createElement('p');
  reasonP.className = 'reason-box';
  reasonP.textContent = clip.reason || '';

  const capRow = document.createElement('div');
  capRow.className = 'caption-row';
  const capText = document.createElement('div');
  capText.className = 'caption-text';
  capText.textContent = clip.caption || '';
  const copyBtn = document.createElement('button');
  copyBtn.type = 'button';
  copyBtn.className = 'btn-secondary';
  copyBtn.textContent = 'Salin Caption';
  copyBtn.onclick = async () => {
    await navigator.clipboard.writeText(clip.caption || clip.title);
    toast('Caption & hashtag disalin ke clipboard!');
  };
  capRow.append(capText, copyBtn);
  pInsight.append(reasonP, capRow);

  // Panel 2: Transcript
  const pTrans = document.createElement('div');
  pTrans.className = 'inspector-panel';
  pTrans.hidden = true;
  if (clip.transcript?.length) {
    const tl = document.createElement('div');
    tl.className = 'transcript-lines';
    clip.transcript.forEach((line) => {
      const row = document.createElement('div');
      row.className = 'tline';
      row.title = 'Klik untuk melompat ke detik ini';
      row.onclick = () => {
        video.currentTime = line.start;
        video.play();
      };
      const ts = document.createElement('span');
      ts.className = 'ts mono';
      ts.textContent = fmtTime(line.start);
      const txt = document.createElement('span');
      txt.textContent = line.text;
      row.append(ts, txt);
      tl.append(row);
    });
    pTrans.append(tl);
  } else {
    pTrans.innerHTML = '<span class="hint-text">Transkrip tidak tersedia. Isi OpenAI API Key di menu Pengaturan AI untuk mengaktifkan transkrip &amp; subtitle otomatis.</span>';
  }

  // Panel 3: Trim & Style Edit
  const pEdit = document.createElement('div');
  pEdit.className = 'inspector-panel';
  pEdit.hidden = true;
  pEdit.innerHTML = `
    <div class="edit-grid">
      <div class="field"><label>Mulai (detik)</label><input class="input e-start" type="number" step="0.5" min="0" value="${Number(clip.start).toFixed(1)}"></div>
      <div class="field"><label>Selesai (detik)</label><input class="input e-end" type="number" step="0.5" min="1" value="${Number(clip.end).toFixed(1)}"></div>
      <div class="field"><label>Format Rasio</label>
        <select class="e-aspect">
          <option value="9:16-blur">9:16 Blur Fit</option>
          <option value="9:16-crop">9:16 Crop Tengah</option>
          <option value="1:1">1:1 Persegi</option>
          <option value="16:9">16:9 Asli</option>
        </select>
      </div>
      <div class="field"><label>Gaya Subtitle</label>
        <select class="e-sub">
          <option value="opus">Opus Pop</option>
          <option value="hormozi">Hormozi Bold</option>
          <option value="boxed">Box Modern</option>
          <option value="minimal">Minimalis</option>
          <option value="none">Tanpa Subtitle</option>
        </select>
      </div>
      <button type="button" class="btn-primary e-go" style="padding:10px 14px">Render Ulang</button>
    </div>
  `;
  pEdit.querySelector('.e-aspect').value = clip.aspect || '9:16-blur';
  pEdit.querySelector('.e-sub').value = clip.subStyle || 'opus';
  const rerenderBtn = pEdit.querySelector('.e-go');
  rerenderBtn.onclick = async () => {
    rerenderBtn.disabled = true;
    rerenderBtn.textContent = 'Merender...';
    try {
      await apiPost('rerender_clip', {
        jobId: job.id,
        index: clip.index,
        start: Number(pEdit.querySelector('.e-start').value),
        end: Number(pEdit.querySelector('.e-end').value),
        aspect: pEdit.querySelector('.e-aspect').value,
        subStyle: pEdit.querySelector('.e-sub').value,
      });
      toast(`Klip #${clip.index} selesai dirender ulang!`);
      await openJob(job.id);
    } catch (e) {
      toast(e.message, 'err');
      rerenderBtn.disabled = false;
      rerenderBtn.textContent = 'Render Ulang';
    }
  };

  const switchTab = (btn, panel) => {
    [tInsight, tTrans, tEdit].forEach((b) => b.classList.remove('active'));
    [pInsight, pTrans, pEdit].forEach((p) => (p.hidden = true));
    btn.classList.add('active');
    panel.hidden = false;
  };
  tInsight.onclick = () => switchTab(tInsight, pInsight);
  tTrans.onclick = () => switchTab(tTrans, pTrans);
  tEdit.onclick = () => switchTab(tEdit, pEdit);

  // Actions
  const actions = document.createElement('div');
  actions.className = 'clip-actions';

  const dlMp4 = document.createElement('a');
  dlMp4.className = 'btn-primary';
  dlMp4.style.padding = '9px 16px';
  dlMp4.style.fontSize = '12px';
  dlMp4.style.textDecoration = 'none';
  dlMp4.href = clip.url;
  dlMp4.download = `clipforge-${clip.index}.mp4`;
  dlMp4.textContent = 'Unduh Video MP4';
  actions.append(dlMp4);

  if (clip.srtUrl) {
    const dlSrt = document.createElement('a');
    dlSrt.className = 'btn-secondary';
    dlSrt.href = clip.srtUrl;
    dlSrt.download = `clipforge-${clip.index}.srt`;
    dlSrt.textContent = 'Unduh Subtitle (.SRT)';
    actions.append(dlSrt);
  }

  info.append(head, subscores, itabs, pInsight, pTrans, pEdit, actions);
  card.append(phone, info);
  return card;
}

// Chunked Upload + Job Start
async function uploadInChunks(file) {
  const chunkSize = 8 * 1024 * 1024; // 8 MB per chunk
  const totalChunks = Math.max(1, Math.ceil(file.size / chunkSize));
  const uploadId = `${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;

  for (let idx = 0; idx < totalChunks; idx++) {
    const start = idx * chunkSize;
    const end = Math.min(file.size, start + chunkSize);
    const blob = file.slice(start, end);

    const fd = new FormData();
    fd.append('uploadId', uploadId);
    fd.append('chunkIndex', String(idx));
    fd.append('totalChunks', String(totalChunks));
    fd.append('fileName', file.name);
    fd.append('chunk', blob, file.name);

    const res = await fetch('api.php?action=upload_chunk', { method: 'POST', body: fd });
    const data = await res.json();
    if (!res.ok) throw new Error(data.error || 'Upload potongan file gagal');

    const pct = Math.round(((idx + 1) / totalChunks) * 100);
    $('#prog-step').textContent = `Mengunggah video (${pct}%)`;
    $('#prog-pct').textContent = `${pct}%`;
    $('#prog-fill').style.width = `${pct}%`;
  }

  return { uploadId, fileName: file.name };
}

async function startJob() {
  $('#go-btn').disabled = true;
  $('#create-error').hidden = true;

  const payload = {
    count: $('#opt-count').value,
    duration: $('#opt-dur').value,
    lang: $('#opt-lang').value,
    aspect: state.aspect,
    subStyle: state.subStyle,
    hookOverlay: $('#opt-hook-overlay').checked,
    focusPrompt: $('#opt-focus').value.trim(),
  };

  try {
    if (state.inputMode === 'local') {
      payload.localPath = $('#local-path').value.trim();
    } else if (state.inputMode === 'url') {
      payload.videoUrl = $('#video-url').value.trim();
    } else {
      $('#view-create').hidden = true;
      $('#view-progress').hidden = false;
      $('#prog-title').textContent = state.chosenFile.name;
      $('#prog-error').hidden = true;
      $('#prog-notes').textContent = '';

      const uploaded = await uploadInChunks(state.chosenFile);
      payload.uploadId = uploaded.uploadId;
      payload.fileName = uploaded.fileName;
    }

    const res = await apiPost('create_job', payload);
    await fetchJobs();
    openJob(res.id);
  } catch (e) {
    $('#view-progress').hidden = true;
    $('#view-create').hidden = false;
    $('#create-error').hidden = false;
    $('#create-error').textContent = e.message;
    updateGoButton();
  }
}

// Modals
async function openStorageModal() {
  await fetchSystem();
  const st = state.system.storage;
  $('#storage-path').value = st.dataDir || '';
  $('#storage-temp').value = st.tempDir && !st.tempDir.startsWith(st.dataDir) ? st.tempDir : '';
  $('#storage-err').hidden = true;

  const warnBox = $('#storage-warnings');
  if (st.warnings?.length) {
    warnBox.hidden = false;
    warnBox.textContent = st.warnings.join(' ');
  } else {
    warnBox.hidden = true;
  }

  const driveList = $('#drive-list');
  driveList.replaceChildren();
  (st.drives || []).forEach((d) => {
    const row = document.createElement('div');
    row.className = `drive-row${d.isRemovable ? ' usb' : ''}`;

    const left = document.createElement('div');
    const title = document.createElement('div');
    title.innerHTML = `<strong>${d.letter} ${d.label}</strong> <span class="pill ${d.isRemovable ? 'ok' : ''}" style="padding:2px 8px;margin-left:6px">${d.isRemovable ? 'Flashdisk USB' : d.driveType} • ${d.fileSystem}</span>`;
    const sub = document.createElement('div');
    sub.className = 'hint-text';
    sub.textContent = `Tersisa ${fmtBytes(d.freeBytes)} dari ${fmtBytes(d.sizeBytes)}`;
    left.append(title, sub);

    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn-secondary';
    btn.textContent = 'Pakai Drive Ini';
    btn.onclick = () => {
      $('#storage-path').value = d.path;
    };

    row.append(left, btn);
    driveList.append(row);
  });

  $('#storage-modal').hidden = false;
}

async function saveStorageSettings() {
  const btn = $('#save-storage');
  btn.disabled = true;
  btn.textContent = 'Menghubungkan...';
  $('#storage-err').hidden = true;
  try {
    const data = await apiPost('storage', {
      dataDir: $('#storage-path').value.trim(),
      tempDir: $('#storage-temp').value.trim(),
    });
    state.system.storage = data.storage;
    state.jobs = data.jobs;
    renderSystemBar();
    renderSidebar();
    showCreateView();
    $('#storage-modal').hidden = true;
    toast(`Penyimpanan aktif diubah ke ${data.storage.dataDir}`);
  } catch (e) {
    $('#storage-err').hidden = false;
    $('#storage-err').textContent = e.message;
  } finally {
    btn.disabled = false;
    btn.textContent = 'Hubungkan & Simpan';
  }
}

async function openApiModal() {
  await fetchSystem();
  const ai = state.system.ai;
  $('#api-openai').value = '';
  $('#api-claude').value = '';
  $('#api-openai-model').value = ai.openaiChatModel || 'gpt-4o-mini';
  $('#api-claude-model').value = ai.claudeModel || 'claude-sonnet-4-20250514';
  $('#api-openai-status').textContent = ai.openaiMasked
    ? `Key saat ini tersimpan: ${ai.openaiMasked}`
    : 'Belum ada OpenAI API Key.';
  $('#api-claude-status').textContent = ai.claudeMasked
    ? `Key saat ini tersimpan: ${ai.claudeMasked}`
    : 'Belum ada Claude API Key.';
  $('#api-err').hidden = true;
  $('#api-modal').hidden = false;
}

async function saveApiSettings() {
  const btn = $('#save-api');
  btn.disabled = true;
  btn.textContent = 'Menyimpan...';
  $('#api-err').hidden = true;
  try {
    const openaiVal = $('#api-openai').value.trim();
    const claudeVal = $('#api-claude').value.trim();
    await apiPost('save_settings', {
      openaiKey: openaiVal === '' ? '__KEEP__' : openaiVal,
      claudeKey: claudeVal === '' ? '__KEEP__' : claudeVal,
      openaiChatModel: $('#api-openai-model').value.trim(),
      claudeModel: $('#api-claude-model').value.trim(),
    });
    await fetchSystem();
    $('#api-modal').hidden = true;
    toast('Pengaturan API Key berhasil disimpan ke .env!');
  } catch (e) {
    $('#api-err').hidden = false;
    $('#api-err').textContent = e.message;
  } finally {
    btn.disabled = false;
    btn.textContent = 'Simpan Konfigurasi AI';
  }
}

// Event Bindings
$('#btn-new').onclick = showCreateView;
$('#tab-upload').onclick = () => setInputMode('upload');
$('#tab-url').onclick = () => setInputMode('url');
$('#tab-local').onclick = () => setInputMode('local');
$('#video-url').oninput = updateGoButton;
$('#local-path').oninput = updateGoButton;
$('#go-btn').onclick = startJob;

$('#btn-storage').onclick = openStorageModal;
$('#btn-side-storage').onclick = openStorageModal;
$('#close-storage').onclick = () => ($('#storage-modal').hidden = true);
$('#save-storage').onclick = saveStorageSettings;

$('#btn-api-modal').onclick = openApiModal;
$('#btn-side-api').onclick = openApiModal;
$('#close-api').onclick = () => ($('#api-modal').hidden = true);
$('#save-api').onclick = saveApiSettings;

$('#sort-clips').onchange = (e) => {
  state.sortBy = e.target.value;
  if (state.activeJob) renderResults(state.activeJob);
};
$('#toggle-safezone').onclick = () => {
  state.showSafeZone = !state.showSafeZone;
  $('#toggle-safezone').style.borderColor = state.showSafeZone ? 'var(--accent)' : '';
  document.querySelectorAll('.safezone-overlay').forEach((el) => {
    el.hidden = !state.showSafeZone;
  });
};

document.querySelectorAll('#aspect-cards .preset-card').forEach((card) => {
  card.onclick = () => {
    document.querySelectorAll('#aspect-cards .preset-card').forEach((c) => c.classList.remove('active'));
    card.classList.add('active');
    state.aspect = card.dataset.aspect;
  };
});

document.querySelectorAll('#sub-cards .preset-card').forEach((card) => {
  card.onclick = () => {
    document.querySelectorAll('#sub-cards .preset-card').forEach((c) => c.classList.remove('active'));
    card.classList.add('active');
    state.subStyle = card.dataset.sub;
  };
});

function selectVideoFile(f) {
  state.chosenFile = f || null;
  if (f) {
    $('#drop-title').textContent = `${f.name} (${fmtBytes(f.size)})`;
    $('#drop-sub').textContent = 'Siap diproses. Klik "Generate Klip Viral" di bawah.';
  } else {
    $('#drop-title').textContent = 'Tarik & lepas video di sini, atau klik untuk memilih';
    $('#drop-sub').textContent = 'Mendukung MP4, MOV, MKV, WebM • Upload bertahap otomatis';
  }
  updateGoButton();
}

const drop = $('#dropzone');
$('#file-input').onchange = (e) => selectVideoFile(e.target.files[0]);
['dragenter', 'dragover'].forEach((ev) =>
  drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.add('over'); })
);
['dragleave', 'drop'].forEach((ev) =>
  drop.addEventListener(ev, (e) => { e.preventDefault(); drop.classList.remove('over'); })
);
drop.addEventListener('drop', (e) => {
  if (e.dataTransfer.files[0]) selectVideoFile(e.dataTransfer.files[0]);
});

// Init
await Promise.all([fetchSystem(), fetchJobs()]);
