<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width,initial-scale=1">
  <title>ClipForge Studio — AI Video Clipping</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=JetBrains+Mono:wght@500;700&family=Plus+Jakarta+Sans:wght@400;500;600;700;800&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="assets/styles.css">
</head>
<body>
  <div class="ambient-glow" aria-hidden="true"></div>

  <header class="topbar">
    <div class="brand-wrap">
      <div class="logo-mark">
        <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><polygon points="5 3 19 12 5 21 5 3"></polygon></svg>
      </div>
      <span class="brand-name">ClipForge</span>
      <span class="badge-pro">Laragon Studio</span>
    </div>

    <div class="topbar-right">
      <span class="pill" id="pill-ffmpeg"><span class="dot"></span><span class="label">Memeriksa FFmpeg...</span></span>
      <button class="pill btn-pill" id="btn-api-modal" type="button" title="Atur OpenAI / Claude API Key">
        <span class="dot"></span><span class="label">Pengaturan AI</span>
      </button>
      <button class="btn-storage" id="btn-storage" type="button">
        <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="17" cy="12" r="1.5"/></svg>
        <span id="storage-label">Memuat penyimpanan...</span>
      </button>
    </div>
  </header>

  <div class="layout">
    <aside class="sidebar">
      <button class="btn-new" id="btn-new" type="button">
        <span>+</span> Buat Proyek Baru
      </button>

      <div class="sidebar-head">
        <span class="sidebar-title">Riwayat Proyek</span>
        <span class="count-chip" id="project-count">0</span>
      </div>
      <div class="project-list" id="project-list"></div>

      <div class="sidebar-foot">
        <button class="foot-link" id="btn-side-storage" type="button">Hubungkan Flashdisk</button>
        <button class="foot-link" id="btn-side-api" type="button">Kelola API Key</button>
      </div>
    </aside>

    <main class="main">
      <!-- Create View -->
      <section id="view-create">
        <div class="hero">
          <div class="hero-kicker">1 Video Panjang → Klip Viral Siap Upload</div>
          <h1>Potong video otomatis seprofesional Opus Clip.</h1>
          <p>Unggah podcast, webinar, atau video dari flashdisk. AI memilih momen terbaik dengan skor viralitas, membuat subtitle animasi kata-per-kata, dan mengekspor format 9:16.</p>
        </div>

        <div class="studio-card">
          <div class="step-label"><span>1</span> Sumber Video</div>

          <div class="tabs">
            <button class="tab active" id="tab-upload" type="button">Upload File</button>
            <button class="tab" id="tab-url" type="button">Paste Link / YouTube</button>
            <button class="tab" id="tab-local" type="button">Path Lokal / Flashdisk</button>
          </div>

          <div id="panel-upload">
            <label class="dropzone" id="dropzone" for="file-input">
              <input type="file" id="file-input" accept="video/*">
              <div class="drop-icon">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="17 8 12 3 7 8"/><line x1="12" y1="3" x2="12" y2="15"/></svg>
              </div>
              <div class="drop-title" id="drop-title">Tarik &amp; lepas video di sini, atau klik untuk memilih</div>
              <div class="drop-sub" id="drop-sub">Mendukung MP4, MOV, MKV, WebM • Upload bertahap otomatis (stabil hingga beberapa GB)</div>
            </label>
          </div>

          <div id="panel-url" hidden>
            <div class="local-box">
              <label for="video-url">Tempel link YouTube, TikTok, Instagram, atau URL video langsung</label>
              <input class="input mono" id="video-url" type="url" placeholder="https://www.youtube.com/watch?v=... atau https://youtu.be/...">
              <div class="hint-text" id="url-engine-hint">Memeriksa dukungan pengunduh link...</div>
            </div>
          </div>

          <div id="panel-local" hidden>
            <div class="local-box">
              <label for="local-path">Masukkan path lengkap file video di PC atau Flashdisk (tanpa proses upload)</label>
              <input class="input mono" id="local-path" type="text" placeholder="Contoh: H:\VideoMentah\podcast-ep12.mp4">
              <div class="hint-text">Cocok untuk file besar (&gt; 1 GB) agar langsung disalin &amp; diproses tanpa menunggu upload browser.</div>
            </div>
          </div>

          <div class="divider"></div>
          <div class="step-label"><span>2</span> Pengaturan Klip &amp; AI</div>

          <div class="opts-grid">
            <div class="field">
              <label for="opt-count">Jumlah Klip</label>
              <input class="input" type="number" id="opt-count" min="1" max="10" value="5">
            </div>
            <div class="field">
              <label for="opt-dur">Target Durasi</label>
              <select id="opt-dur">
                <option value="25">Cepat (~25 detik)</option>
                <option value="45" selected>Standar (~45 detik)</option>
                <option value="60">Mendalam (~60 detik)</option>
                <option value="90">Panjang (~90 detik)</option>
              </select>
            </div>
            <div class="field">
              <label for="opt-lang">Bahasa Video</label>
              <select id="opt-lang">
                <option value="id">Bahasa Indonesia</option>
                <option value="en">Bahasa Inggris</option>
                <option value="auto">Deteksi Otomatis</option>
              </select>
            </div>
            <div class="field">
              <label for="opt-focus">Fokus Topik AI (Opsional)</label>
              <input class="input" id="opt-focus" type="text" placeholder="Misal: tips bisnis, momen lucu, quotes">
            </div>
          </div>

          <div class="divider"></div>
          <div class="step-label"><span>3</span> Format Layar &amp; Gaya Subtitle</div>

          <div class="field">
            <label>Rasio &amp; Reframe Video</label>
            <div class="preset-grid aspect-grid" id="aspect-cards">
              <button type="button" class="preset-card active" data-aspect="9:16-blur">
                <div class="ratio-icon r916-blur"><span></span></div>
                <strong>9:16 Blur Fit</strong>
                <small>Anti-potong (Podcast/Slide)</small>
              </button>
              <button type="button" class="preset-card" data-aspect="9:16-crop">
                <div class="ratio-icon r916"></div>
                <strong>9:16 Crop Tengah</strong>
                <small>Layar penuh pembicara</small>
              </button>
              <button type="button" class="preset-card" data-aspect="1:1">
                <div class="ratio-icon r11"></div>
                <strong>1:1 Persegi</strong>
                <small>Feed Instagram / LinkedIn</small>
              </button>
              <button type="button" class="preset-card" data-aspect="16:9">
                <div class="ratio-icon r169"></div>
                <strong>16:9 Asli</strong>
                <small>YouTube Highlights</small>
              </button>
            </div>
          </div>

          <div class="field" style="margin-top:16px">
            <label>Gaya Subtitle Animasi</label>
            <div class="preset-grid sub-grid" id="sub-cards">
              <button type="button" class="preset-card active" data-sub="opus">
                <div class="mini-sub opus">KONTEN <span>VIRAL</span></div>
                <strong>Opus Pop</strong>
                <small>Kuning aktif + zoom</small>
              </button>
              <button type="button" class="preset-card" data-sub="hormozi">
                <div class="mini-sub hormozi">GAS <span>SEKARANG</span></div>
                <strong>Hormozi Bold</strong>
                <small>Hijau &amp; kuning tebal</small>
              </button>
              <button type="button" class="preset-card" data-sub="boxed">
                <div class="mini-sub boxed">Konten <span>menarik</span></div>
                <strong>Box Modern</strong>
                <small>Latar kotak gelap rapi</small>
              </button>
              <button type="button" class="preset-card" data-sub="minimal">
                <div class="mini-sub minimal">Kalimat <span>bersih</span></div>
                <strong>Minimalis</strong>
                <small>Halus di bagian bawah</small>
              </button>
              <button type="button" class="preset-card" data-sub="none">
                <div class="mini-sub none">Tanpa Teks</div>
                <strong>Tanpa Subtitle</strong>
                <small>Video bersih saja</small>
              </button>
            </div>
          </div>

          <label class="toggle-row">
            <input type="checkbox" id="opt-hook-overlay">
            <span>Tampilkan <strong>Judul Hook</strong> otomatis di bagian atas video (4 detik pertama)</span>
          </label>

          <div class="error-banner" id="create-error" hidden></div>

          <div class="cta-row">
            <span class="hint-text" id="create-storage-hint">Proyek otomatis tersimpan di penyimpanan aktif.</span>
            <button class="btn-primary" id="go-btn" type="button" disabled>Generate Klip Viral</button>
          </div>
        </div>
      </section>

      <!-- Progress View -->
      <section id="view-progress" hidden>
        <div class="studio-card progress-card">
          <div class="progress-badge">Sedang Diproses</div>
          <h2 id="prog-title">Memproses Video...</h2>

          <div class="stepper" id="prog-stepper">
            <div class="step-node" data-min="0">1. Sumber Video</div>
            <div class="step-node" data-min="14">2. Ekstrak Audio</div>
            <div class="step-node" data-min="24">3. Transkrip AI</div>
            <div class="step-node" data-min="48">4. Skor Viralitas</div>
            <div class="step-node" data-min="56">5. Render Klip</div>
          </div>

          <div class="progress-head">
            <span class="progress-step" id="prog-step">Menyiapkan...</span>
            <span class="progress-pct mono" id="prog-pct">0%</span>
          </div>
          <div class="bar-bg"><div class="bar-fill" id="prog-fill"></div></div>
          <p class="notes-list" id="prog-notes"></p>
          <div class="error-banner" id="prog-error" hidden></div>
        </div>
      </section>

      <!-- Results View -->
      <section id="view-results" hidden>
        <div class="results-header">
          <div>
            <h2 id="res-title">Hasil Klip</h2>
            <div class="results-meta" id="res-meta"></div>
          </div>
          <div class="results-controls">
            <select id="sort-clips" class="sort-select">
              <option value="score">Urutkan: Skor Viral Tertinggi</option>
              <option value="time">Urutkan: Urutan Waktu</option>
            </select>
            <button class="btn-secondary" id="toggle-safezone" type="button">Overlay Safe-Zone TikTok/Reels</button>
          </div>
        </div>

        <div class="warn-box" id="res-notes" hidden></div>

        <div class="timeline-card">
          <div class="timeline-track" id="timeline-track"></div>
          <div class="timeline-legend">
            <span>00:00</span>
            <span>Klik segmen pada timeline untuk melompat ke klip</span>
            <span id="tl-end">00:00</span>
          </div>
        </div>

        <div class="clips-list" id="clips-list"></div>
      </section>
    </main>
  </div>

  <!-- Modal Pengaturan Penyimpanan / Flashdisk -->
  <div class="modal-backdrop" id="storage-modal" hidden>
    <div class="modal">
      <div class="modal-head">
        <h3>Penyimpanan &amp; Koneksi Flashdisk</h3>
        <button class="btn-secondary" id="close-storage" type="button">Tutup</button>
      </div>
      <p class="modal-desc">
        Arahkan penyimpanan ke Flashdisk USB agar seluruh proyek, transkrip, dan hasil klip bersifat portabel dan bisa dibuka di komputer lain.
      </p>

      <div class="warn-box" id="storage-warnings" hidden></div>

      <div class="sidebar-title" style="margin-bottom:8px">Drive Terdeteksi di Windows</div>
      <div class="drive-list" id="drive-list"></div>

      <div class="field" style="margin-bottom:12px">
        <label for="storage-path">Folder Penyimpanan Utama (DATA_DIR)</label>
        <input class="input mono" id="storage-path" type="text" placeholder="Contoh: H:\ClipForgeData">
      </div>

      <div class="field" style="margin-bottom:12px">
        <label for="storage-temp">Folder Upload Sementara (Opsional — disarankan di SSD lokal agar flashdisk awet)</label>
        <input class="input mono" id="storage-temp" type="text" placeholder="Kosongkan untuk ikut DATA_DIR, atau isi misal: F:\laragon\tmp\clipforge">
      </div>

      <div class="error-banner" id="storage-err" hidden></div>

      <div class="cta-row">
        <span class="hint-text">Gunakan format <strong>exFAT</strong> atau <strong>NTFS</strong> pada flashdisk (hindari FAT32).</span>
        <button class="btn-primary" id="save-storage" type="button">Hubungkan &amp; Simpan</button>
      </div>
    </div>
  </div>

  <!-- Modal Pengaturan API Key -->
  <div class="modal-backdrop" id="api-modal" hidden>
    <div class="modal">
      <div class="modal-head">
        <h3>Pengaturan Mesin AI (API Key)</h3>
        <button class="btn-secondary" id="close-api" type="button">Tutup</button>
      </div>
      <p class="modal-desc">
        Isi API key langsung dari sini (tersimpan lokal di file <code>.env</code>). Tanpa API key, ClipForge tetap berjalan memakai deteksi audio &amp; mode heuristik.
      </p>

      <div class="field" style="margin-bottom:14px">
        <label for="api-openai">OpenAI API Key (Untuk Transkrip Whisper + Subtitle Animasi + Skor GPT)</label>
        <input class="input mono" id="api-openai" type="password" placeholder="sk-..." autocomplete="off">
        <div class="hint-text" id="api-openai-status"></div>
      </div>

      <div class="field" style="margin-bottom:14px">
        <label for="api-claude">Anthropic Claude API Key (Opsional — Penilaian Momen Viral Terbaik)</label>
        <input class="input mono" id="api-claude" type="password" placeholder="sk-ant-..." autocomplete="off">
        <div class="hint-text" id="api-claude-status"></div>
      </div>

      <div class="opts-grid" style="margin-top:8px">
        <div class="field">
          <label for="api-openai-model">Model OpenAI Chat</label>
          <input class="input mono" id="api-openai-model" type="text" value="gpt-4o-mini">
        </div>
        <div class="field">
          <label for="api-claude-model">Model Claude</label>
          <input class="input mono" id="api-claude-model" type="text" value="claude-sonnet-4-20250514">
        </div>
      </div>

      <div class="error-banner" id="api-err" hidden></div>

      <div class="cta-row">
        <span class="hint-text">Biarkan kotak key kosong jika tidak ingin mengubah key yang sudah tersimpan.</span>
        <button class="btn-primary" id="save-api" type="button">Simpan Konfigurasi AI</button>
      </div>
    </div>
  </div>

  <!-- Modal Konfirmasi Hapus -->
  <div class="modal-backdrop" id="confirm-modal" hidden>
    <div class="modal" style="max-width:420px">
      <div class="modal-head">
        <h3 id="confirm-title">Konfirmasi</h3>
      </div>
      <p class="modal-desc" id="confirm-desc"></p>
      <div class="cta-row" style="justify-content:flex-end">
        <button class="btn-secondary" id="confirm-cancel" type="button">Batal</button>
        <button class="btn-danger" id="confirm-ok" type="button">Hapus</button>
      </div>
    </div>
  </div>

  <div class="toast-stack" id="toast-stack"></div>

  <script type="module" src="assets/app.js"></script>
</body>
</html>
