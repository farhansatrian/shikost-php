<?php
declare(strict_types=1);

function render_auth_page(string $mode = 'login', string $joinCode = '', string $oauthError = ''): void
{
    $googleHref = build_google_oauth_start_url($joinCode !== '' ? $joinCode : null);
    $invitePreview = $joinCode !== '' ? preview_kost_by_invite_code($joinCode) : null;
    $devLocalEnabled = is_dev_local_auth_enabled();

    render_shikost_shell(
        'Masuk dengan SHIZUKU ID — SHIKOST (雫)',
        function () use ($mode, $joinCode, $oauthError, $googleHref, $invitePreview, $devLocalEnabled): void {
            render_shikost_header(null);
            ?>
            <main class="shk-main">
              <div class="auth-shell">
                <?php if ($invitePreview): ?>
                  <div class="vn-dialogue p-4 mb-4">
                    <div class="flex items-center justify-between gap-2">
                      <span class="shk-badge badge-magenta">UNDANGAN KOST</span>
                      <span class="font-mono text-xs text-iris font-bold"><?= h($joinCode) ?></span>
                    </div>
                    <p class="font-editorial text-xl font-bold mt-2"><?= h($invitePreview['name']) ?></p>
                    <p class="text-xs text-muted mt-1">
                      <?= h((string) $invitePreview['memberCount']) ?> penghuni · Tarif <?= h(format_rupiah($invitePreview['monthlyDuesDefault'])) ?>/bln ·
                      <?= $invitePreview['joinPolicy'] === 'AUTO_JOIN' ? 'Langsung bergabung' : 'Perlu persetujuan Host' ?>
                    </p>
                    <p class="text-xs text-iris mt-2 font-semibold">▶ Masuk atau daftar SHIZUKU ID dulu untuk bergabung ke kost ini.</p>
                  </div>
                <?php endif; ?>

                <section class="vn-frame" style="overflow:hidden;">
                  <div class="shikas-band-strip panel-band">
                    <span class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.18em;">SHIZUKU ID // 雫</span>
                    <span id="auth-band-label" class="font-mono text-xs font-bold uppercase" style="letter-spacing:0.14em;">
                      <?= $mode === 'register' ? 'DAFTAR AKUN' : 'MASUK' ?>
                    </span>
                  </div>

                  <div class="panel-body">
                    <div class="text-center">
                      <div style="display:inline-flex;align-items:center;justify-content:center;padding:0.5rem;">
                        <img src="/assets/shizuku-umbrella.png" alt="SHIKOST Umbrella" class="animate-umbrella-float" style="height:56px;width:auto;" />
                      </div>
                      <h1 id="auth-title" class="font-editorial text-2xl font-bold uppercase mt-2" style="letter-spacing:0.14em;">
                        <?= $mode === 'register' ? 'BUAT SHIZUKU ID' : 'MASUK KE SHIKOST' ?>
                      </h1>
                      <p class="text-xs text-muted mt-1">
                        Kas bersama kost yang transparan, anti double-counting, dan terhubung satu akun ekosistem SHIZUKU.
                      </p>
                    </div>

                    <div class="tuyu-raindrop-divider mt-4 mb-4"></div>

                    <!-- Mode Switcher Tabs -->
                    <div role="tablist" style="display:grid;grid-template-columns:1fr 1fr;border:1.5px solid var(--shk-iris);margin-bottom:1rem;">
                      <button
                        type="button"
                        data-auth-tab="login"
                        class="font-mono text-xs font-bold uppercase"
                        style="padding:0.62rem;<?= $mode === 'login' ? 'background:var(--shk-iris);color:#fff;' : 'background:#fff;color:var(--shk-muted);' ?>"
                      >MASUK</button>
                      <button
                        type="button"
                        data-auth-tab="register"
                        class="font-mono text-xs font-bold uppercase"
                        style="padding:0.62rem;border-left:1.5px solid var(--shk-iris);<?= $mode === 'register' ? 'background:var(--shk-iris);color:#fff;' : 'background:#fff;color:var(--shk-muted);' ?>"
                      >DAFTAR BARU</button>
                    </div>

                    <!-- Continue with Google via SHIZUKU ID -->
                    <a
                      href="<?= h($googleHref) ?>"
                      class="vn-cmd w-full flex items-center justify-center gap-2"
                      style="padding:0.68rem 1rem;border-width:1.5px;border-color:rgba(116,91,199,0.55);font-weight:600;font-size:13.5px;box-shadow:2px 2px 0 0 rgba(116,91,199,0.16);"
                    >
                      <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">
                        <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.2-2.27H12v4.51h6.47a5.54 5.54 0 0 1-2.4 3.63v3h3.88c2.27-2.09 3.54-5.17 3.54-8.87Z"/>
                        <path fill="#34A853" d="M12 24c3.24 0 5.95-1.07 7.94-2.86l-3.88-3c-1.08.72-2.45 1.15-4.06 1.15-3.12 0-5.77-2.11-6.72-4.95H1.28v3.1A12 12 0 0 0 12 24Z"/>
                        <path fill="#FBBC05" d="M5.28 14.34a7.2 7.2 0 0 1 0-4.68v-3.1H1.28a12 12 0 0 0 0 10.88l4-3.1Z"/>
                        <path fill="#EA4335" d="M12 4.71c1.76 0 3.34.61 4.59 1.8l3.44-3.44C17.95 1.18 15.24 0 12 0A12 12 0 0 0 1.28 6.56l4 3.1C6.23 6.82 8.88 4.71 12 4.71Z"/>
                      </svg>
                      <span>Lanjutkan dengan Google (SHIZUKU ID)</span>
                    </a>

                    <div class="flex items-center gap-3 mt-4 mb-4">
                      <div style="height:1px;flex:1;background:var(--shk-line);"></div>
                      <span class="font-mono text-xs text-muted uppercase">atau email SHIZUKU ID</span>
                      <div style="height:1px;flex:1;background:var(--shk-line);"></div>
                    </div>

                    <form id="shikost-auth-form" data-mode="<?= h($mode) ?>" data-join-code="<?= h($joinCode) ?>" data-oauth-error="<?= h($oauthError) ?>" novalidate>
                      <div id="auth-name-wrap" class="mb-3 <?= $mode === 'register' ? '' : 'hidden' ?>">
                        <label for="auth-display-name" class="shk-label">Nama Tampilan</label>
                        <input id="auth-display-name" type="text" maxlength="60" placeholder="mis. Farhan / Nabeel / Alzha" class="shk-input" />
                      </div>

                      <div class="mb-3">
                        <label for="auth-email" class="shk-label">Email SHIZUKU ID</label>
                        <input id="auth-email" type="email" required autocomplete="email" placeholder="nama@email.com" class="shk-input" />
                      </div>

                      <div class="mb-3">
                        <label for="auth-password" class="shk-label">Kata Sandi</label>
                        <input id="auth-password" type="password" required minlength="6" autocomplete="current-password" placeholder="Minimal 6 karakter" class="shk-input" />
                      </div>

                      <div id="auth-error-box" role="alert" class="alert-box mb-3 hidden"></div>

                      <button id="auth-submit-btn" type="submit" class="vn-btn-band btn-block" style="padding:0.78rem;">
                        <?= $mode === 'register' ? 'DAFTAR & MASUK SHIKOST' : 'MASUK DENGAN SHIZUKU ID' ?>
                      </button>
                    </form>

                    <?php if ($devLocalEnabled): ?>
                      <div class="info-box mt-4">
                        <p class="font-mono text-xs font-bold uppercase mb-2">Mode Dev Lokal (Offline SHIZUKU Simulator)</p>
                        <p class="text-xs mb-2">Hanya aktif karena <code>APP_ENV=development</code> dan <code>DEV_LOCAL_AUTH=true</code>.</p>
                        <div class="flex flex-wrap gap-2">
                          <button type="button" data-dev-login="farhan@kost.local" data-dev-name="Farhan" class="vn-btn-action btn-sm">Masuk Dev: Farhan</button>
                          <button type="button" data-dev-login="nabeel@kost.local" data-dev-name="Nabeel" class="vn-btn-action btn-sm">Masuk Dev: Nabeel</button>
                          <button type="button" data-dev-login="alzha@kost.local" data-dev-name="Alzha" class="vn-btn-action btn-sm">Masuk Dev: Alzha</button>
                        </div>
                      </div>
                    <?php endif; ?>

                    <p class="text-center font-mono text-xs text-muted mt-4" style="font-size:10.5px;">
                      Terverifikasi server-side via <strong><?= h(shizuku_public_url()) ?></strong>
                    </p>
                  </div>
                </section>
              </div>
            </main>
            <?php
            render_shikost_footer();
        },
        [],
        [
            'page' => 'auth',
            'joinCode' => $joinCode,
            'oauthError' => $oauthError,
        ]
    );
}
