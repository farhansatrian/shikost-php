<?php
declare(strict_types=1);

function render_app_page(array $user, array $userKosts, array $snapshot): void
{
    $kost = $snapshot['kost'];
    $actor = $snapshot['actor'];
    $summary = $snapshot['summary'];

    render_shikost_shell(
        $kost['name'] . ' — SHIKOST (雫)',
        function () use ($user, $userKosts, $snapshot, $kost, $actor, $summary): void {
            render_shikost_header($user, $userKosts, $kost);
            ?>
            <main class="shk-main" id="shikost-workspace">
              <!-- Top Section Navigation Tabs + Period Picker -->
              <div class="shk-subbar">
                <nav class="shk-tabs" aria-label="Navigasi modul SHIKOST">
                  <button type="button" class="shk-tab-btn active" data-tab="overview">Ringkasan</button>
                  <button type="button" class="shk-tab-btn" data-tab="iuran">Iuran</button>
                  <button type="button" class="shk-tab-btn" data-tab="belanja">Belanja</button>
                  <button type="button" class="shk-tab-btn" data-tab="reimburse">
                    Reimburse
                    <span id="tab-reimb-badge" class="shk-badge badge-magenta <?= $summary['outstandingReimbursementCount'] > 0 ? '' : 'hidden' ?>" style="font-size:9px;padding:1px 4px;">
                      <?= (int) $summary['outstandingReimbursementCount'] ?>
                    </span>
                  </button>
                  <button type="button" class="shk-tab-btn" data-tab="anggaran">Anggaran</button>
                  <button type="button" class="shk-tab-btn" data-tab="laporan">Laporan</button>
                  <button type="button" class="shk-tab-btn" data-tab="kost">
                    Kost
                    <span id="tab-req-badge" class="shk-badge badge-amber <?= $summary['pendingJoinRequestsCount'] > 0 ? '' : 'hidden' ?>" style="font-size:9px;padding:1px 4px;">
                      <?= (int) $summary['pendingJoinRequestsCount'] ?>
                    </span>
                  </button>
                </nav>

                <div class="shk-period-bar" role="group" aria-label="Pilih periode bulan">
                  <button type="button" id="period-prev-btn" class="vn-btn-action btn-sm" style="padding:0.25rem 0.5rem;" aria-label="Bulan sebelumnya">◀</button>
                  <span id="period-current-label" class="shk-period-label"><?= h($snapshot['periodLabel']) ?></span>
                  <button type="button" id="period-next-btn" class="vn-btn-action btn-sm" style="padding:0.25rem 0.5rem;" aria-label="Bulan berikutnya">▶</button>
                </div>
              </div>

              <!-- TAB 1: RINGKASAN (OVERVIEW + KOST LIQUID VESSEL + GAMIFICATION) -->
              <section id="panel-overview" data-panel="overview">
                <div class="grid-dashboard">
                  <!-- Left column: Executive Ledger Hero + KPIs + Quick Actions -->
                  <div class="flex flex-col gap-3 min-w-0">
                    <div class="vn-frame" style="overflow:hidden;">
                      <div class="shikas-band-strip panel-band">
                        <span class="font-mono text-xs font-bold uppercase truncate" style="letter-spacing:0.14em;">
                          <?= h($kost['name']) ?> // <?= h($kost['cashAccountName']) ?>
                        </span>
                        <span class="shk-badge" style="background:rgba(255,255,255,0.2);color:#fff;border-color:rgba(255,255,255,0.65);">
                          <?= h($actor['role']) ?>
                        </span>
                      </div>

                      <div class="panel-body">
                        <div class="flex flex-wrap items-start justify-between gap-3">
                          <div class="min-w-0">
                            <p class="kpi-label">SALDO KAS AKTUAL (<?= h($kost['cashProvider']) ?>)</p>
                            <p id="kpi-actual-balance" class="font-mono-num font-bold text-ink money-val" style="font-size:clamp(26px, 5vw, 36px);line-height:1.15;margin-top:0.25rem;" data-money="<?= (int) $summary['actualBalance'] ?>">
                              <?= h(format_rupiah($summary['actualBalance'])) ?>
                            </p>
                            <p id="kpi-net-after-reimb" class="text-xs text-muted mt-1">
                              Saldo bersih setelah kewajiban reimburse: <strong class="font-mono-num money-val" data-money="<?= (int) $summary['netCashAvailableAfterReimb'] ?>"><?= h(format_rupiah($summary['netCashAvailableAfterReimb'])) ?></strong>
                            </p>
                          </div>

                          <div class="flex flex-wrap gap-2">
                            <button type="button" data-open-modal="payment" class="vn-btn-band btn-sm">+ Bayar Iuran</button>
                            <button type="button" data-open-modal="expense" class="vn-btn-action btn-sm">+ Belanja</button>
                            <button type="button" data-tab-jump="reimburse" class="vn-btn-action btn-rain btn-sm">Reimburse</button>
                          </div>
                        </div>

                        <div class="tuyu-raindrop-divider mt-4 mb-4"></div>

                        <!-- Collective Gamification Bar -->
                        <div class="vn-frame-subtle p-4">
                          <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                            <div class="flex items-center gap-2 flex-wrap">
                              <span class="font-mono text-xs font-bold uppercase text-iris">PROGRES IURAN BULAN INI</span>
                              <span id="gamification-clear-badge" class="shk-badge badge-clear <?= $summary['isAllClear'] ? '' : 'hidden' ?>">✦ 100% CLEAR</span>
                            </div>
                            <span id="gamification-member-ratio" class="font-mono text-xs font-bold text-ink">
                              <?= (int) $summary['paidMembersCount'] ?>/<?= (int) $summary['activeMembersCount'] ?> Penghuni Lunas — <?= h((string) $summary['duesRatio']) ?>%
                            </span>
                          </div>
                          <div class="liquid-track">
                            <div id="gamification-liquid-fill" class="liquid-fill <?= $summary['duesRatio'] >= 75 ? 'fill-safe' : '' ?>" style="width:<?= min(100, max(0, (float) $summary['duesRatio'])) ?>%;"></div>
                          </div>
                          <div class="flex flex-wrap items-center justify-between gap-2 mt-2 text-xs text-muted">
                            <span>Terkumpul: <strong id="kpi-dues-collected" class="font-mono-num text-rain money-val" data-money="<?= (int) $summary['duesCollected'] ?>"><?= h(format_rupiah($summary['duesCollected'])) ?></strong></span>
                            <span>Target: <strong id="kpi-dues-target" class="font-mono-num money-val" data-money="<?= (int) $summary['duesTarget'] ?>"><?= h(format_rupiah($summary['duesTarget'])) ?></strong></span>
                          </div>
                        </div>
                      </div>
                    </div>

                    <!-- 4 Compact KPI Cards -->
                    <div class="grid-kpis">
                      <div class="vn-frame-subtle kpi-card">
                        <span class="kpi-label">KAS MASUK BULAN INI</span>
                        <span id="kpi-period-in" class="kpi-value text-rain money-val" data-money="<?= (int) $summary['periodCashInflow'] ?>"><?= h(format_rupiah($summary['periodCashInflow'])) ?></span>
                        <span class="kpi-sub">Iuran &amp; penyesuaian masuk</span>
                      </div>
                      <div class="vn-frame-subtle kpi-card">
                        <span class="kpi-label">KAS KELUAR BULAN INI</span>
                        <span id="kpi-period-out" class="kpi-value text-magenta money-val" data-money="<?= (int) $summary['periodCashOutflow'] ?>"><?= h(format_rupiah($summary['periodCashOutflow'])) ?></span>
                        <span class="kpi-sub">Belanja langsung + cair reimburse</span>
                      </div>
                      <div class="vn-frame-subtle kpi-card">
                        <span class="kpi-label">BEBAN OPERASIONAL</span>
                        <span id="kpi-period-opex" class="kpi-value text-iris money-val" data-money="<?= (int) $summary['periodOperatingExpense'] ?>"><?= h(format_rupiah($summary['periodOperatingExpense'])) ?></span>
                        <span class="kpi-sub">Anti double-counting</span>
                      </div>
                      <div class="vn-frame-subtle kpi-card">
                        <span class="kpi-label">REIMBURSE TERUTANG</span>
                        <span id="kpi-reimb-debt" class="kpi-value <?= $summary['outstandingReimbursement'] > 0 ? 'text-rose' : 'text-emerald' ?> money-val" data-money="<?= (int) $summary['outstandingReimbursement'] ?>"><?= h(format_rupiah($summary['outstandingReimbursement'])) ?></span>
                        <span id="kpi-reimb-count" class="kpi-sub"><?= (int) $summary['outstandingReimbursementCount'] ?> klaim menunggu cair</span>
                      </div>
                    </div>
                  </div>

                  <!-- Right column: Living Kost Liquid Vessel Canvas -->
                  <div class="vn-frame flex flex-col" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span id="vessel-header-title" class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.15em;">KOST LIQUID // 雫</span>
                      <div class="flex items-center gap-2">
                        <button type="button" id="vessel-mode-btn" class="shk-badge" style="background:rgba(255,255,255,0.2);color:#fff;border-color:rgba(255,255,255,0.65);font-size:9px;">
                          MODE: IURAN
                        </button>
                        <span id="vessel-mood-label" class="font-mono text-xs font-bold uppercase">
                          <?= $summary['vesselMood'] === 'calm' ? 'AMAN' : ($summary['vesselMood'] === 'drained' ? 'MENIPIS' : ($summary['vesselMood'] === 'balanced' ? 'CUKUP' : 'KOSONG')) ?>
                        </span>
                      </div>
                    </div>

                    <div id="kost-vessel-chamber" class="vessel-chamber" title="Klik tabung untuk memicu riak cairan SHIZUKU">
                      <canvas id="kost-vessel-canvas" style="display:block;width:100%;height:100%;"></canvas>
                      <div class="vessel-sky-umbrella">
                        <img src="/assets/shizuku-umbrella.png" alt="SHIZUKU umbrella" class="animate-umbrella-float" />
                      </div>
                      <div class="vessel-readout">
                        <p id="vessel-pct-text" class="font-mono-num text-sm font-bold text-ink">
                          <?= $summary['isAllClear'] ? '100% CLEAR ✦' : (round((float) $summary['duesRatio']) . '% TERKUMPUL') ?>
                        </p>
                        <p id="vessel-detail-text" class="font-mono text-xs text-muted mt-1" style="font-size:10.5px;">
                          <?= (int) $summary['paidMembersCount'] ?>/<?= (int) $summary['activeMembersCount'] ?> penghuni lunas bulan ini
                        </p>
                      </div>
                    </div>
                  </div>
                </div>

                <!-- Below Hero: Status Penghuni & Streaks + Aktivitas Kas Terakhir -->
                <div class="grid-2 mt-4">
                  <section class="vn-frame" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">STATUS PENGHUNI &amp; STREAK</span>
                      <button type="button" data-tab-jump="iuran" class="font-mono text-xs underline" style="color:#fff;">Lihat Iuran →</button>
                    </div>
                    <div class="panel-body">
                      <div id="overview-members-list" class="item-list"></div>
                    </div>
                  </section>

                  <section class="vn-frame" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">MUTASI KAS TERAKHIR</span>
                      <button type="button" data-tab-jump="laporan" class="font-mono text-xs underline" style="color:#fff;">Laporan →</button>
                    </div>
                    <div class="panel-body">
                      <div id="overview-movements-list" class="item-list"></div>
                    </div>
                  </section>
                </div>
              </section>

              <!-- TAB 2: IURAN BULANAN -->
              <section id="panel-iuran" data-panel="iuran" class="hidden">
                <div class="vn-frame mb-4" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">IURAN BULANAN // TAGIHAN &amp; PEMBAYARAN</span>
                    <div class="flex flex-wrap gap-2">
                      <button type="button" data-open-modal="payment" class="shk-badge" style="background:#fff;color:var(--shk-iris);border-color:#fff;padding:0.3rem 0.6rem;">+ Catat Bayar</button>
                      <button type="button" id="btn-generate-charges" class="shk-badge manager-only" style="background:rgba(255,255,255,0.2);color:#fff;border-color:#fff;padding:0.3rem 0.6rem;">Terbitkan Tagihan Bulan Ini</button>
                      <button type="button" data-open-modal="additional-charge" class="shk-badge manager-only" style="background:rgba(255,255,255,0.2);color:#fff;border-color:#fff;padding:0.3rem 0.6rem;">+ Iuran Tambahan</button>
                    </div>
                  </div>
                  <div class="panel-body">
                    <p class="text-xs text-muted mb-3">
                      Ketuk tombol <strong>Bayar Sisa</strong> pada tagihan anggota untuk mengisi nominal otomatis 1-tap. Mendukung pembayaran penuh maupun cicilan parsial.
                    </p>
                    <div id="iuran-charges-list" class="item-list"></div>
                  </div>
                </div>

                <div class="vn-frame" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">RIWAYAT PEMBAYARAN PERIODE INI</span>
                  </div>
                  <div class="panel-body">
                    <div id="iuran-payments-list" class="item-list"></div>
                  </div>
                </div>
              </section>

              <!-- TAB 3: BELANJA / PENGELUARAN -->
              <section id="panel-belanja" data-panel="belanja" class="hidden">
                <div class="vn-frame mb-4" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">PENGELUARAN KAS &amp; TALANGAN ANGGOTA</span>
                    <button type="button" data-open-modal="expense" class="shk-badge" style="background:#fff;color:var(--shk-iris);border-color:#fff;padding:0.3rem 0.6rem;">+ Catat Belanja</button>
                  </div>
                  <div class="panel-body">
                    <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                      <p class="text-xs text-muted">
                        <strong>Kas Langsung</strong> memotong saldo kas seketika. <strong>Talangan Anggota</strong> mencatat beban operasional + menerbitkan klaim reimbursement tanpa memotong kas dulu.
                      </p>
                    </div>
                    <div id="expenses-list" class="item-list"></div>
                  </div>
                </div>

                <div class="vn-frame-subtle p-4 manager-only" id="categories-manager-box">
                  <div class="flex flex-wrap items-center justify-between gap-2 mb-3">
                    <span class="font-mono text-xs font-bold uppercase text-iris">KELOLA KATEGORI BELANJA (5 DEFAULT + KUSTOM)</span>
                  </div>
                  <form id="create-category-form" class="flex flex-wrap gap-2 mb-3">
                    <input id="new-category-name" type="text" maxlength="40" placeholder="Tambah kategori kustom (mis. Gas LPG)" class="shk-input flex-1" style="min-width:180px;" required />
                    <button type="submit" class="vn-btn-action">+ Tambah Kategori</button>
                  </form>
                  <div id="categories-list" class="shk-chip-row"></div>
                </div>
              </section>

              <!-- TAB 4: REIMBURSEMENT -->
              <section id="panel-reimburse" data-panel="reimburse" class="hidden">
                <div class="vn-frame" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">KLAIM &amp; PENCAIRAN REIMBURSEMENT</span>
                    <button type="button" data-open-modal="expense-advance" class="shk-badge" style="background:#fff;color:var(--shk-magenta);border-color:#fff;padding:0.3rem 0.6rem;">+ Catat Talangan Baru</button>
                  </div>
                  <div class="panel-body">
                    <div class="info-box mb-3">
                      <strong>Anti Double-Counting:</strong> Saat klaim reimbursement dicairkan dari kas kost, saldo kas berkurang secara atomic (<code>BEGIN IMMEDIATE</code>) tanpa mencatat beban belanja kedua di laporan &amp; anggaran.
                    </div>
                    <div id="reimbursements-list" class="item-list"></div>
                  </div>
                </div>
              </section>

              <!-- TAB 5: ANGGARAN BULANAN -->
              <section id="panel-anggaran" data-panel="anggaran" class="hidden">
                <div class="vn-frame" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">ANGGARAN BULANAN // LIQUID PROGRESS</span>
                    <span id="budget-overall-badge" class="shk-badge" style="background:rgba(255,255,255,0.2);color:#fff;border-color:#fff;">0%</span>
                  </div>
                  <div class="panel-body">
                    <div id="budget-summary-box" class="vn-frame-subtle p-4 mb-4"></div>
                    <div id="budget-categories-list" class="item-list"></div>

                    <div id="budget-editor-wrap" class="mt-4 manager-only" style="border-top:1px dashed var(--shk-line);padding-top:1rem;">
                      <p class="font-mono text-xs font-bold uppercase text-iris mb-2">ATUR PAGU ANGGARAN PERIODE INI (HOST / CO_HOST)</p>
                      <form id="budget-save-form">
                        <div id="budget-inputs-grid" class="grid-2 mb-3"></div>
                        <button type="submit" class="vn-btn-band">SIMPAN PAGU ANGGARAN</button>
                      </form>
                    </div>
                  </div>
                </div>
              </section>

              <!-- TAB 6: LAPORAN, REKONSILIASI & CSV EXPORT -->
              <section id="panel-laporan" data-panel="laporan" class="hidden">
                <div class="vn-frame mb-4" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">LAPORAN ARUS KAS &amp; EKSPOR CSV</span>
                    <div class="flex flex-wrap gap-2">
                      <a id="csv-export-ledger" href="#" class="shk-badge" style="background:#fff;color:var(--shk-iris);border-color:#fff;padding:0.28rem 0.55rem;">⬇ CSV Mutasi Kas</a>
                      <a id="csv-export-expenses" href="#" class="shk-badge" style="background:rgba(255,255,255,0.22);color:#fff;border-color:#fff;padding:0.28rem 0.55rem;">⬇ CSV Belanja</a>
                      <a id="csv-export-dues" href="#" class="shk-badge" style="background:rgba(255,255,255,0.22);color:#fff;border-color:#fff;padding:0.28rem 0.55rem;">⬇ CSV Iuran</a>
                    </div>
                  </div>
                  <div class="panel-body">
                    <div id="report-equation-box" class="grid-2 mb-4"></div>
                    <div id="report-breakdown-box" class="mb-4"></div>
                    <p class="font-mono text-xs font-bold uppercase text-iris mb-2">BUKU BESAR MUTASI KAS PERIODE INI</p>
                    <div id="report-movements-list" class="item-list"></div>
                  </div>
                </div>

                <!-- Rekonsiliasi Saldo Riil -->
                <div class="vn-frame" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">REKONSILIASI SALDO RIIL REKENING KAS</span>
                  </div>
                  <div class="panel-body">
                    <form id="reconcile-form" class="flex flex-wrap items-end gap-2 mb-3">
                      <div class="flex-1" style="min-width:200px;">
                        <label for="reconcile-reported-input" class="shk-label">Saldo Aktual di Aplikasi DANA / Bank Saat Ini (Rp)</label>
                        <input id="reconcile-reported-input" type="number" min="0" step="1" required placeholder="Masukkan angka persis di dompet kas" class="shk-input font-mono-num" />
                      </div>
                      <button type="submit" class="vn-btn-action btn-rain">Cek Selisih</button>
                    </form>
                    <div id="reconcile-result-box" class="hidden mb-4"></div>

                    <div class="manager-only" style="border-top:1px dashed var(--shk-line);padding-top:1rem;">
                      <p class="font-mono text-xs font-bold uppercase text-iris mb-2">JURNAL PENYESUAIAN KAS MANUAL (HOST / CO_HOST)</p>
                      <form id="adjustment-form" class="grid-3">
                        <div>
                          <label for="adj-direction" class="shk-label">Arah</label>
                          <select id="adj-direction" class="shk-select">
                            <option value="IN">IN (Tambah Saldo)</option>
                            <option value="OUT">OUT (Kurangi Saldo)</option>
                          </select>
                        </div>
                        <div>
                          <label for="adj-amount" class="shk-label">Nominal (Rp)</label>
                          <input id="adj-amount" type="number" min="1" required class="shk-input font-mono-num" />
                        </div>
                        <div>
                          <label for="adj-desc" class="shk-label">Alasan Wajib</label>
                          <input id="adj-desc" type="text" required minlength="3" placeholder="mis. Pembulatan biaya admin" class="shk-input" />
                        </div>
                        <div style="grid-column:1/-1;">
                          <button type="submit" class="vn-btn-action">Catat Jurnal Penyesuaian</button>
                        </div>
                      </form>
                    </div>
                  </div>
                </div>
              </section>

              <!-- TAB 7: ANGGOTA, ROLE, INVITE CODE, PENGATURAN KOST & AUDIT LOG -->
              <section id="panel-kost" data-panel="kost" class="hidden">
                <div class="grid-2 mb-4">
                  <!-- Invite Code & Link Undangan -->
                  <div class="vn-frame" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">KODE UNDANGAN KOST</span>
                      <span id="invite-policy-badge" class="shk-badge" style="background:rgba(255,255,255,0.22);color:#fff;border-color:#fff;"><?= h($kost['joinPolicy']) ?></span>
                    </div>
                    <div class="panel-body">
                      <div class="vn-dialogue p-4 text-center mb-3">
                        <p class="font-mono text-xs text-muted uppercase">INVITE CODE</p>
                        <p id="kost-invite-code-text" class="font-mono text-2xl font-bold text-iris mt-1" style="letter-spacing:0.2em;"><?= h($kost['inviteCode']) ?></p>
                        <p id="kost-invite-status-text" class="font-mono text-xs mt-1 <?= $kost['inviteEnabled'] ? 'text-emerald' : 'text-rose' ?>">
                          <?= $kost['inviteEnabled'] ? '● Undangan Aktif' : '● Undangan Dinonaktifkan' ?>
                        </p>
                      </div>
                      <div class="flex flex-wrap gap-2">
                        <button type="button" id="btn-copy-invite-code" class="vn-btn-action flex-1">Salin Kode</button>
                        <button type="button" id="btn-copy-invite-link" class="vn-btn-band flex-1">Salin Link Undangan</button>
                      </div>
                      <div class="flex flex-wrap gap-2 mt-2 host-only">
                        <button type="button" id="btn-regen-invite" class="vn-btn-action btn-sm flex-1">Regenerasi Kode</button>
                        <button type="button" id="btn-toggle-invite" class="vn-btn-action btn-danger btn-sm flex-1">
                          <?= $kost['inviteEnabled'] ? 'Nonaktifkan Kode' : 'Aktifkan Kode' ?>
                        </button>
                      </div>
                    </div>
                  </div>

                  <!-- Pengaturan Kost & Tarif Iuran -->
                  <div class="vn-frame" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">PENGATURAN KOST &amp; TARIF</span>
                    </div>
                    <div class="panel-body">
                      <form id="kost-settings-form">
                        <div class="mb-2">
                          <label for="set-kost-name" class="shk-label">Nama Kost</label>
                          <input id="set-kost-name" type="text" maxlength="80" value="<?= h($kost['name']) ?>" class="shk-input" />
                        </div>
                        <div class="grid-2 mb-2" style="gap:0.6rem;">
                          <div>
                            <label for="set-cash-name" class="shk-label">Rekening Kas</label>
                            <input id="set-cash-name" type="text" maxlength="80" value="<?= h($kost['cashAccountName']) ?>" class="shk-input" />
                          </div>
                          <div>
                            <label for="set-cash-provider" class="shk-label">Provider</label>
                            <input id="set-cash-provider" type="text" maxlength="40" value="<?= h($kost['cashProvider']) ?>" class="shk-input" />
                          </div>
                        </div>
                        <div class="grid-2 mb-2" style="gap:0.6rem;">
                          <div>
                            <label for="set-dues-default" class="shk-label">Tarif Iuran / Bln (Rp)</label>
                            <input id="set-dues-default" type="number" min="1000" step="1" value="<?= (int) $kost['monthlyDuesDefault'] ?>" class="shk-input font-mono-num" />
                          </div>
                          <div>
                            <label for="set-effective-period" class="shk-label">Berlaku Mulai (YYYY-MM)</label>
                            <input id="set-effective-period" type="month" value="<?= h($snapshot['period']) ?>" class="shk-input font-mono" />
                          </div>
                        </div>
                        <div class="mb-3 host-only">
                          <label for="set-join-policy" class="shk-label">Join Policy (Khusus HOST)</label>
                          <select id="set-join-policy" class="shk-select">
                            <option value="AUTO_JOIN" <?= $kost['joinPolicy'] === 'AUTO_JOIN' ? 'selected' : '' ?>>AUTO_JOIN — Langsung masuk pakai kode</option>
                            <option value="APPROVAL_REQUIRED" <?= $kost['joinPolicy'] === 'APPROVAL_REQUIRED' ? 'selected' : '' ?>>APPROVAL_REQUIRED — Perlu persetujuan Host/Co-Host</option>
                          </select>
                        </div>
                        <button type="submit" class="vn-btn-band btn-block manager-only">SIMPAN PENGATURAN KOST</button>
                        <p class="text-xs text-muted mt-2 member-only-note hidden">Hanya HOST atau CO_HOST yang dapat mengubah pengaturan kost.</p>
                      </form>
                    </div>
                  </div>
                </div>

                <!-- Pending Join Requests Queue -->
                <div id="pending-requests-card" class="vn-frame mb-4 manager-only hidden" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">ANTREAN PERMINTAAN GABUNG</span>
                  </div>
                  <div class="panel-body">
                    <div id="pending-requests-list" class="item-list"></div>
                  </div>
                </div>

                <!-- Members & 1-Click Role Management -->
                <div class="vn-frame mb-4" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">DAFTAR PENGHUNI &amp; HAK AKSES ROLE</span>
                    <a href="/kosts" class="shk-badge" style="background:rgba(255,255,255,0.22);color:#fff;border-color:#fff;">+ Buat / Gabung Kost Lain</a>
                  </div>
                  <div class="panel-body">
                    <p class="text-xs text-muted mb-3">
                      <strong>HOST</strong> dapat mengganti role anggota (<code>CO_HOST</code> ↔ <code>MEMBER</code>) dengan 1 klik, memindahkan kepemilikan Host, atau menonaktifkan anggota tanpa menghapus histori kas.
                    </p>
                    <div id="kost-members-list" class="item-list"></div>
                  </div>
                </div>

                <!-- Paginated Audit Log -->
                <div class="vn-frame" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">AUDIT LOG AKTIVITAS KOST</span>
                    <div class="flex items-center gap-2">
                      <button type="button" id="audit-prev-btn" class="shk-badge" style="background:rgba(255,255,255,0.2);color:#fff;border-color:#fff;">◀</button>
                      <span id="audit-page-label" class="font-mono text-xs">1 / 1</span>
                      <button type="button" id="audit-next-btn" class="shk-badge" style="background:rgba(255,255,255,0.2);color:#fff;border-color:#fff;">▶</button>
                    </div>
                  </div>
                  <div class="panel-body">
                    <div id="audit-logs-list" class="item-list"></div>
                  </div>
                </div>
              </section>
            </main>

            <!-- Mobile Sticky 1-Tap Quick Action Bar -->
            <div class="shk-mobile-quickbar" aria-label="Aksi cepat mobile">
              <button type="button" data-open-modal="payment" class="vn-btn-band">+ Iuran</button>
              <button type="button" data-open-modal="expense" class="vn-btn-action">+ Belanja</button>
              <button type="button" data-tab-jump="reimburse" class="vn-btn-action btn-rain">Reimburse</button>
            </div>

            <!-- MODAL: BAYAR IURAN -->
            <div id="modal-payment" class="shk-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="modal-payment-title">
              <div class="vn-frame shk-modal-box">
                <div class="shikas-band-strip panel-band">
                  <span id="modal-payment-title" class="font-mono text-xs font-bold uppercase">CATAT PEMBAYARAN IURAN</span>
                  <button type="button" data-close-modal class="font-mono text-sm font-bold" style="color:#fff;">✕</button>
                </div>
                <form id="form-payment" class="panel-body">
                  <input type="hidden" id="pay-charge-id" value="" />
                  <div class="mb-3">
                    <label for="pay-member-id" class="shk-label">Anggota yang Membayar</label>
                    <select id="pay-member-id" class="shk-select" required></select>
                  </div>
                  <div class="mb-2">
                    <label for="pay-amount" class="shk-label">Nominal Pembayaran (Rp)</label>
                    <input id="pay-amount" type="number" min="1" step="1" required class="shk-input font-mono-num" />
                  </div>
                  <div id="pay-preset-chips" class="shk-chip-row mb-3"></div>
                  <div class="grid-2 mb-3" style="gap:0.6rem;">
                    <div>
                      <label for="pay-date" class="shk-label">Tanggal Bayar</label>
                      <input id="pay-date" type="date" value="<?= h(jakarta_today()) ?>" class="shk-input font-mono" />
                    </div>
                    <div>
                      <label for="pay-note" class="shk-label">Catatan (Opsional)</label>
                      <input id="pay-note" type="text" maxlength="160" placeholder="mis. Transfer DANA" class="shk-input" />
                    </div>
                  </div>
                  <div id="pay-error" class="alert-box mb-3 hidden"></div>
                  <button type="submit" id="pay-submit-btn" class="vn-btn-band btn-block">SIMPAN PEMBAYARAN IURAN</button>
                </form>
              </div>
            </div>

            <!-- MODAL: CATAT BELANJA / TALANGAN -->
            <div id="modal-expense" class="shk-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="modal-expense-title">
              <div class="vn-frame shk-modal-box">
                <div class="shikas-band-strip panel-band">
                  <span id="modal-expense-title" class="font-mono text-xs font-bold uppercase">CATAT BELANJA / TALANGAN</span>
                  <button type="button" data-close-modal class="font-mono text-sm font-bold" style="color:#fff;">✕</button>
                </div>
                <form id="form-expense" class="panel-body">
                  <div class="mb-3">
                    <label class="shk-label">Sumber Dana</label>
                    <div style="display:grid;grid-template-columns:1fr 1fr;border:1.5px solid var(--shk-iris);">
                      <button type="button" data-funding-choice="DIRECT_CASH" class="font-mono text-xs font-bold uppercase" style="padding:0.55rem;background:var(--shk-iris);color:#fff;">KAS LANGSUNG</button>
                      <button type="button" data-funding-choice="MEMBER_ADVANCE" class="font-mono text-xs font-bold uppercase" style="padding:0.55rem;border-left:1.5px solid var(--shk-iris);background:#fff;color:var(--shk-muted);">TALANGAN ANGGOTA</button>
                    </div>
                    <input type="hidden" id="exp-funding-source" value="DIRECT_CASH" />
                  </div>

                  <div id="exp-advancer-wrap" class="mb-3 hidden">
                    <label for="exp-advancer-id" class="shk-label">Ditalangi Oleh</label>
                    <select id="exp-advancer-id" class="shk-select"></select>
                    <p class="text-xs text-rain mt-1">Saldo kas tidak langsung terpotong; klaim reimbursement otomatis diterbitkan.</p>
                  </div>

                  <div class="mb-3">
                    <label class="shk-label">Kategori Belanja</label>
                    <div id="exp-category-chips" class="shk-chip-row mb-2"></div>
                    <input type="hidden" id="exp-category-id" value="" />
                  </div>

                  <div class="mb-3">
                    <label for="exp-title" class="shk-label">Keperluan / Judul Belanja</label>
                    <input id="exp-title" type="text" required maxlength="120" placeholder="mis. Isi ulang 2 galon Aqua" class="shk-input" />
                  </div>

                  <div class="mb-2">
                    <label for="exp-amount" class="shk-label">Nominal (Rp)</label>
                    <input id="exp-amount" type="number" min="1" step="1" required class="shk-input font-mono-num" />
                  </div>
                  <div class="shk-chip-row mb-3">
                    <button type="button" data-exp-preset="20000" class="shk-chip">Rp20rb</button>
                    <button type="button" data-exp-preset="35000" class="shk-chip">Rp35rb</button>
                    <button type="button" data-exp-preset="50000" class="shk-chip">Rp50rb</button>
                    <button type="button" data-exp-preset="100000" class="shk-chip">Rp100rb</button>
                  </div>

                  <div class="grid-2 mb-3" style="gap:0.6rem;">
                    <div>
                      <label for="exp-date" class="shk-label">Tanggal Belanja</label>
                      <input id="exp-date" type="date" value="<?= h(jakarta_today()) ?>" class="shk-input font-mono" />
                    </div>
                    <div>
                      <label for="exp-note" class="shk-label">Catatan (Opsional)</label>
                      <input id="exp-note" type="text" maxlength="160" placeholder="Keterangan tambahan" class="shk-input" />
                    </div>
                  </div>
                  <div id="exp-error" class="alert-box mb-3 hidden"></div>
                  <button type="submit" id="exp-submit-btn" class="vn-btn-band btn-block">SIMPAN PENGELUARAN</button>
                </form>
              </div>
            </div>

            <!-- MODAL: CAIRKAN REIMBURSEMENT -->
            <div id="modal-settle" class="shk-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="modal-settle-title">
              <div class="vn-frame shk-modal-box">
                <div class="shikas-band-strip panel-band">
                  <span id="modal-settle-title" class="font-mono text-xs font-bold uppercase">CAIRKAN REIMBURSEMENT</span>
                  <button type="button" data-close-modal class="font-mono text-sm font-bold" style="color:#fff;">✕</button>
                </div>
                <form id="form-settle" class="panel-body">
                  <input type="hidden" id="settle-reimb-id" value="" />
                  <div id="settle-summary-info" class="info-box mb-3"></div>
                  <div class="mb-2">
                    <label for="settle-amount" class="shk-label">Nominal Pencairan (Rp)</label>
                    <input id="settle-amount" type="number" min="1" step="1" required class="shk-input font-mono-num" />
                  </div>
                  <div id="settle-presets" class="shk-chip-row mb-3"></div>
                  <div class="mb-3">
                    <label for="settle-note" class="shk-label">Catatan Pencairan (Opsional)</label>
                    <input id="settle-note" type="text" maxlength="160" placeholder="mis. Transfer balik via DANA" class="shk-input" />
                  </div>
                  <div id="settle-error" class="alert-box mb-3 hidden"></div>
                  <button type="submit" id="settle-submit-btn" class="vn-btn-band btn-block">KONFIRMASI PENCAIRAN DARI KAS</button>
                </form>
              </div>
            </div>

            <!-- MODAL: VOID / BATALKAN BELANJA -->
            <div id="modal-void" class="shk-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="modal-void-title">
              <div class="vn-frame shk-modal-box">
                <div class="shikas-band-strip panel-band">
                  <span id="modal-void-title" class="font-mono text-xs font-bold uppercase">BATALKAN PENGELUARAN (AUDITABLE)</span>
                  <button type="button" data-close-modal class="font-mono text-sm font-bold" style="color:#fff;">✕</button>
                </div>
                <form id="form-void" class="panel-body">
                  <input type="hidden" id="void-expense-id" value="" />
                  <p id="void-expense-summary" class="text-sm font-semibold mb-3"></p>
                  <div class="mb-3">
                    <label for="void-reason" class="shk-label">Alasan Pembatalan / Koreksi (Wajib)</label>
                    <input id="void-reason" type="text" required minlength="3" maxlength="200" placeholder="mis. Salah nominal input, seharusnya Rp20.000" class="shk-input" />
                  </div>
                  <div id="void-error" class="alert-box mb-3 hidden"></div>
                  <button type="submit" class="vn-btn-action btn-danger btn-block">BATALKAN &amp; PULIHKAN SALDO</button>
                </form>
              </div>
            </div>

            <!-- MODAL: TAGIHAN TAMBAHAN -->
            <div id="modal-additional" class="shk-modal-backdrop hidden" role="dialog" aria-modal="true" aria-labelledby="modal-add-title">
              <div class="vn-frame shk-modal-box">
                <div class="shikas-band-strip panel-band">
                  <span id="modal-add-title" class="font-mono text-xs font-bold uppercase">BUAT TAGIHAN TAMBAHAN</span>
                  <button type="button" data-close-modal class="font-mono text-sm font-bold" style="color:#fff;">✕</button>
                </div>
                <form id="form-additional" class="panel-body">
                  <p class="text-xs text-muted mb-3">Tagihan tambahan diterbitkan ke semua penghuni aktif pada periode aktif tanpa mengubah tagihan rutin.</p>
                  <div class="mb-3">
                    <label for="add-title" class="shk-label">Nama Tagihan Tambahan</label>
                    <input id="add-title" type="text" required maxlength="100" placeholder="mis. Patungan Beli Dispenser Baru" class="shk-input" />
                  </div>
                  <div class="mb-3">
                    <label for="add-amount" class="shk-label">Nominal per Anggota (Rp)</label>
                    <input id="add-amount" type="number" min="1000" step="1" required value="50000" class="shk-input font-mono-num" />
                  </div>
                  <div id="add-error" class="alert-box mb-3 hidden"></div>
                  <button type="submit" class="vn-btn-band btn-block">TERBITKAN TAGIHAN TAMBAHAN</button>
                </form>
              </div>
            </div>
            <?php
            render_shikost_footer();
        },
        ['/js/liquid-vessel.js?v=1'],
        [
            'page' => 'app',
            'kostId' => $kost['id'],
            'period' => $snapshot['period'],
            'snapshot' => $snapshot,
            'today' => jakarta_today(),
            'baseUrl' => resolve_public_base_url(),
        ]
    );
}
