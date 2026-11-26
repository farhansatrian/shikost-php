<?php
declare(strict_types=1);

function render_onboarding_page(array $user, array $userKosts, array $pendingRequests, string $joinCode = ''): void
{
    $invitePreview = $joinCode !== '' ? preview_kost_by_invite_code($joinCode) : null;

    render_shikost_shell(
        'Ruang Kost — SHIKOST (雫)',
        function () use ($user, $userKosts, $pendingRequests, $joinCode, $invitePreview): void {
            render_shikost_header($user, $userKosts, null);
            ?>
            <main class="shk-main">
              <div class="onboarding-shell">
                <div class="vn-dialogue p-4 mb-4">
                  <div class="flex flex-wrap items-center justify-between gap-2">
                    <div>
                      <p class="font-mono text-xs font-bold uppercase text-iris">SELAMAT DATANG // SHIZUKU ID</p>
                      <h1 class="font-editorial text-2xl font-bold mt-1">Halo, <?= h($user['displayName']) ?>!</h1>
                      <p class="text-xs text-muted mt-1">
                        Pilih ruang kost aktif, buat ruang kost baru sebagai <strong>HOST</strong>, atau gabung memakai <strong>Invite Code</strong>.
                      </p>
                    </div>
                    <?php if (!empty($userKosts)): ?>
                      <a href="/?kost=<?= h(rawurlencode($userKosts[0]['id'])) ?>" class="vn-btn-band">BUKA KOST AKTIF →</a>
                    <?php endif; ?>
                  </div>
                </div>

                <?php if (!empty($userKosts)): ?>
                  <section class="vn-frame mb-4" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.16em;">RUANG KOST KAMU (<?= count($userKosts) ?>)</span>
                      <span class="font-mono text-xs">MULTI-KOST AKTIF</span>
                    </div>
                    <div class="panel-body">
                      <div class="grid-2">
                        <?php foreach ($userKosts as $k): ?>
                          <a href="/?kost=<?= h(rawurlencode($k['id'])) ?>" class="vn-cmd p-4 flex flex-col justify-between gap-2">
                            <div class="flex items-start justify-between gap-2">
                              <div class="min-w-0">
                                <p class="font-editorial text-xl font-bold truncate"><?= h($k['name']) ?></p>
                                <p class="font-mono text-xs text-muted mt-1"><?= h($k['cashAccountName']) ?> · <?= h((string) $k['activeMemberCount']) ?> penghuni</p>
                              </div>
                              <span class="shk-badge <?= $k['myRole'] === 'HOST' ? 'badge-magenta' : ($k['myRole'] === 'CO_HOST' ? 'badge-iris' : 'badge-rain') ?>">
                                <?= h($k['myRole']) ?>
                              </span>
                            </div>
                            <div class="flex items-center justify-between mt-2" style="border-top:1px dashed var(--shk-line);padding-top:0.5rem;">
                              <span class="font-mono-num text-sm font-bold text-iris money-val" data-money="<?= (int) $k['actualBalance'] ?>"><?= h(format_rupiah($k['actualBalance'])) ?></span>
                              <span class="font-mono text-xs text-iris font-bold">MASUK →</span>
                            </div>
                          </a>
                        <?php endforeach; ?>
                      </div>
                    </div>
                  </section>
                <?php endif; ?>

                <?php if (!empty($pendingRequests)): ?>
                  <section class="vn-frame-subtle p-4 mb-4">
                    <p class="font-mono text-xs font-bold uppercase text-amber mb-2">MENUNGGU PERSETUJUAN HOST (<?= count($pendingRequests) ?>)</p>
                    <div class="item-list">
                      <?php foreach ($pendingRequests as $req): ?>
                        <div class="vn-cmd p-4 flex items-center justify-between gap-2">
                          <div>
                            <p class="font-semibold text-sm"><?= h($req['kostName']) ?></p>
                            <p class="font-mono text-xs text-muted">Menunggu persetujuan Host / Co-Host</p>
                          </div>
                          <span class="shk-badge badge-amber">PENDING</span>
                        </div>
                      <?php endforeach; ?>
                    </div>
                  </section>
                <?php endif; ?>

                <div class="grid-2">
                  <!-- Card 1: Gabung Kost dengan Invite Code -->
                  <section class="vn-frame" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.15em;">01 // GABUNG KOST</span>
                      <span class="font-mono text-xs">INVITE CODE</span>
                    </div>
                    <div class="panel-body">
                      <p class="text-xs text-muted mb-3">
                        Punya kode undangan dari teman kost (mis. <code>SHK-7K9P2A</code>)? Masukkan di sini untuk langsung bergabung.
                      </p>

                      <?php if ($invitePreview): ?>
                        <div class="info-box mb-3">
                          <strong><?= h($invitePreview['name']) ?></strong> · <?= h((string) $invitePreview['memberCount']) ?> penghuni ·
                          Iuran <?= h(format_rupiah($invitePreview['monthlyDuesDefault'])) ?>/bln
                          (<?= $invitePreview['joinPolicy'] === 'AUTO_JOIN' ? 'Otomatis masuk' : 'Menunggu approval Host' ?>)
                        </div>
                      <?php endif; ?>

                      <form id="join-kost-form">
                        <div class="mb-3">
                          <label for="join-code-input" class="shk-label">Kode Undangan Kost</label>
                          <input
                            id="join-code-input"
                            type="text"
                            required
                            maxlength="24"
                            value="<?= h($joinCode) ?>"
                            placeholder="SHK-XXXXXX"
                            class="shk-input font-mono uppercase"
                            style="letter-spacing:0.14em;font-weight:700;"
                          />
                        </div>
                        <div id="join-kost-msg" class="mb-3 hidden"></div>
                        <button type="submit" id="join-kost-btn" class="vn-btn-action btn-rain btn-block" style="padding:0.72rem;">
                          GABUNG KE RUANG KOST →
                        </button>
                      </form>
                    </div>
                  </section>

                  <!-- Card 2: Buat Ruang Kost Baru -->
                  <section class="vn-frame" style="overflow:hidden;">
                    <div class="shikas-band-strip panel-band">
                      <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.15em;">02 // BUAT KOST BARU</span>
                      <span class="font-mono text-xs">JADI HOST</span>
                    </div>
                    <div class="panel-body">
                      <p class="text-xs text-muted mb-3">
                        Mulai buku kas baru yang bersih. Cukup masukkan saldo awal kas yang ada sekarang — 5 kategori default otomatis disiapkan.
                      </p>

                      <form id="create-kost-form">
                        <div class="mb-3">
                          <label for="create-kost-name" class="shk-label">Nama Kost</label>
                          <input id="create-kost-name" type="text" required maxlength="80" placeholder="mis. Kost Kebon Kacang" class="shk-input" />
                        </div>

                        <div class="grid-2 mb-3" style="gap:0.65rem;">
                          <div>
                            <label for="create-cash-name" class="shk-label">Rekening Kas</label>
                            <input id="create-cash-name" type="text" maxlength="80" value="DANA Kas Kost" placeholder="DANA Kas / BCA" class="shk-input" />
                          </div>
                          <div>
                            <label for="create-cash-provider" class="shk-label">Platform / Bank</label>
                            <input id="create-cash-provider" type="text" maxlength="40" value="DANA" placeholder="DANA / BCA / Tunai" class="shk-input" />
                          </div>
                        </div>

                        <div class="grid-2 mb-3" style="gap:0.65rem;">
                          <div>
                            <label for="create-opening-balance" class="shk-label">Saldo Awal Kas (Rp)</label>
                            <input id="create-opening-balance" type="number" min="0" step="1" value="0" class="shk-input font-mono-num" />
                          </div>
                          <div>
                            <label for="create-dues-default" class="shk-label">Iuran / Bulan (Rp)</label>
                            <input id="create-dues-default" type="number" min="1000" step="1" value="150000" required class="shk-input font-mono-num" />
                          </div>
                        </div>

                        <div class="mb-3">
                          <label for="create-join-policy" class="shk-label">Kebijakan Gabung Anggota</label>
                          <select id="create-join-policy" class="shk-select">
                            <option value="AUTO_JOIN">AUTO_JOIN — Punya kode langsung masuk</option>
                            <option value="APPROVAL_REQUIRED">APPROVAL_REQUIRED — Perlu persetujuan Host / Co-Host</option>
                          </select>
                        </div>

                        <div id="create-kost-err" class="alert-box mb-3 hidden"></div>
                        <button type="submit" id="create-kost-btn" class="vn-btn-band btn-block" style="padding:0.75rem;">
                          BUAT RUANG KOST &amp; MULAI →
                        </button>
                      </form>
                    </div>
                  </section>
                </div>
              </div>
            </main>
            <?php
            render_shikost_footer();
        },
        [],
        [
            'page' => 'onboarding',
            'joinCode' => $joinCode,
        ]
    );
}
