<?php
declare(strict_types=1);

function shikost_umbrella_svg(string $class = ''): string
{
    return '<svg viewBox="0 0 32 32" fill="none" class="' . h($class) . '" width="22" height="22" aria-hidden="true">'
        . '<path d="M16 4V6.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>'
        . '<path d="M5 17.5C5 11.425 9.925 6.5 16 6.5C22.075 6.5 27 11.425 27 17.5C24.8 16.2 22.8 16.2 21 17.5C19.2 16.2 17.4 16.2 16 17.5C14.6 16.2 12.8 16.2 11 17.5C9.2 16.2 7.2 16.2 5 17.5Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" fill="currentColor" fill-opacity="0.14"/>'
        . '<path d="M16 17.5V24.5C16 26.2 14.7 27.5 13 27.5C11.7 27.5 10.6 26.6 10.3 25.4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>'
        . '<circle cx="8" cy="8.5" r="1.1" fill="currentColor" fill-opacity="0.7"/>'
        . '<circle cx="25.5" cy="9.5" r="1.3" fill="currentColor" fill-opacity="0.55"/>'
        . '</svg>';
}

function render_rain_layer(): void
{
    $drops = [
        ['6%', '0s', '4.8s'], ['14%', '1.3s', '5.4s'], ['23%', '2.1s', '4.6s'],
        ['34%', '0.7s', '5.9s'], ['47%', '2.8s', '5.1s'], ['58%', '1.6s', '4.7s'],
        ['69%', '0.4s', '5.6s'], ['78%', '2.4s', '4.9s'], ['88%', '1.1s', '5.3s'],
        ['95%', '3.1s', '4.5s'],
    ];
    echo '<div class="shizuku-rain-layer" aria-hidden="true">';
    foreach ($drops as [$left, $delay, $dur]) {
        echo '<span class="shizuku-rain-drop" style="left:' . $left . ';animation-delay:' . $delay . ';animation-duration:' . $dur . '"></span>';
    }
    echo '</div>';
}

function render_shikost_header(?array $user, array $userKosts = [], ?array $activeKost = null): void
{
    $shortName = '';
    if ($user) {
        $parts = preg_split('/\s+/', trim((string) $user['displayName']));
        $shortName = ($parts && $parts[0] !== '') ? $parts[0] : (explode('@', (string) $user['email'])[0] ?: 'ID');
    }
    $shizukuUrl = shizuku_public_url();
    $shikasUrl = shikas_public_url();
    ?>
    <header class="shk-header">
      <div class="shk-header-inner">
        <div class="shk-header-top">
          <a href="/" class="shk-brand" aria-label="SHIKOST Beranda">
            <span class="shk-brand-title">SHIKOST</span>
            <?= shikost_umbrella_svg() ?>
          </a>

          <div class="shk-header-controls">
            <?php if ($user): ?>
              <button
                type="button"
                id="privacy-toggle-btn"
                class="shk-icon-btn"
                title="Sembunyikan/Tampilkan Nominal (Privacy Mask)"
                aria-label="Toggle privacy mode"
              >
                <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                  <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z"/>
                  <circle cx="12" cy="12" r="3"/>
                </svg>
              </button>
            <?php endif; ?>

            <button
              type="button"
              id="rain-toggle-btn"
              class="shk-icon-btn active"
              title="Efek Hujan SHIZUKU (ON/OFF)"
              aria-label="Toggle efek hujan"
            >
              <svg viewBox="0 0 24 24" width="15" height="15" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                <path d="M12 2.69l5.66 5.66a8 8 0 1 1-11.31 0z"/>
              </svg>
            </button>

            <?php if ($user): ?>
              <button
                type="button"
                id="header-user-pill"
                class="shk-user-pill"
                title="Masuk sebagai <?= h($user['displayName']) ?> (<?= h($user['email']) ?>)"
              >
                <span class="shk-user-dot" aria-hidden="true"></span>
                <span class="shk-user-name"><?= h($shortName) ?></span>
              </button>
            <?php endif; ?>

            <button
              type="button"
              id="drawer-open-btn"
              class="shk-drawer-btn"
              aria-label="Buka menu ekosistem"
              aria-expanded="false"
            >
              <img src="/assets/tuyu-menu-open.png" alt="Menu" style="height:18px;width:auto;" />
            </button>
          </div>
        </div>

        <?php if ($user && !empty($userKosts) && $activeKost): ?>
          <div class="shk-header-kost-wrap">
            <select
              id="kost-switcher"
              aria-label="Pilih ruang kost"
              class="shk-kost-select"
              title="Pindah ruang kost"
            >
              <?php foreach ($userKosts as $k): ?>
                <option value="<?= h($k['id']) ?>" <?= $k['id'] === $activeKost['id'] ? 'selected' : '' ?>>
                  <?= h($k['name']) ?> (<?= h($k['myRole']) ?>)
                </option>
              <?php endforeach; ?>
              <option value="__manage__">+ Buat / Gabung Kost...</option>
            </select>
          </div>
        <?php endif; ?>
      </div>
    </header>

    <!-- Full-screen SHIZUKU Watercolor Drawer -->
    <div id="shikost-drawer" class="shk-drawer hidden" aria-hidden="true">
      <div class="shk-drawer-watermark" aria-hidden="true">SHIKOST</div>

      <div class="flex items-center justify-between" style="position:relative;z-index:2;max-width:1200px;width:100%;margin:0 auto;">
        <span class="font-editorial text-xl font-bold uppercase text-iris" style="letter-spacing:0.24em;">SHIKOST (雫)</span>
        <button type="button" id="drawer-close-btn" class="shk-drawer-btn" aria-label="Tutup menu">
          <img src="/assets/tuyu-menu-close.png" alt="Tutup" style="height:26px;width:26px;" />
        </button>
      </div>

      <div style="position:relative;z-index:2;max-width:520px;width:100%;margin:1.5rem auto;display:flex;flex-direction:column;gap:1rem;">
        <?php if ($user): ?>
          <div class="vn-frame p-4">
            <div class="flex items-center justify-between gap-2">
              <div class="min-w-0">
                <p class="font-mono text-xs uppercase text-iris font-bold">SHIZUKU ID AKTIF</p>
                <p class="font-editorial text-xl font-bold truncate mt-1"><?= h($user['displayName']) ?></p>
                <p class="font-mono text-xs text-muted truncate"><?= h($user['email']) ?></p>
              </div>
              <button type="button" data-logout-btn class="vn-btn-action btn-danger btn-sm">KELUAR</button>
            </div>
          </div>

          <div class="vn-frame p-4">
            <div class="flex items-center justify-between mb-3">
              <span class="font-mono text-xs font-bold uppercase text-iris">RUANG KOST KAMU (<?= count($userKosts) ?>)</span>
              <a href="/kosts" class="vn-btn-action btn-sm">+ Buat / Gabung</a>
            </div>
            <?php if (empty($userKosts)): ?>
              <p class="text-xs text-muted">Belum tergabung di ruang kost mana pun.</p>
            <?php else: ?>
              <div class="item-list">
                <?php foreach ($userKosts as $k): ?>
                  <a href="/?kost=<?= h(rawurlencode($k['id'])) ?>" class="vn-cmd p-4 flex items-center justify-between gap-2">
                    <div class="min-w-0">
                      <p class="font-semibold text-sm truncate"><?= h($k['name']) ?></p>
                      <p class="font-mono text-xs text-muted"><?= h($k['activeMemberCount']) ?> penghuni · <?= h($k['cashAccountName']) ?></p>
                    </div>
                    <span class="shk-badge <?= $k['myRole'] === 'HOST' ? 'badge-magenta' : ($k['myRole'] === 'CO_HOST' ? 'badge-iris' : 'badge-rain') ?>">
                      <?= h($k['myRole']) ?>
                    </span>
                  </a>
                <?php endforeach; ?>
              </div>
            <?php endif; ?>
          </div>
        <?php endif; ?>

        <div class="vn-frame p-4">
          <p class="font-mono text-xs font-bold uppercase text-iris mb-3">EKOSISTEM SHIZUKU (雫)</p>
          <div class="item-list">
            <a href="<?= h($shizukuUrl) ?>" target="_blank" rel="noreferrer" class="vn-cmd p-4 flex items-center justify-between gap-2">
              <div>
                <p class="font-semibold text-sm">SHIZUKU Hub &amp; ID</p>
                <p class="text-xs text-muted">Pusat akun tunggal &amp; ruang karya · shizuku.sitezet.com</p>
              </div>
              <span class="font-mono text-xs text-iris font-bold">BUKA ↗</span>
            </a>
            <a href="<?= h($shikasUrl) ?>" target="_blank" rel="noreferrer" class="vn-cmd p-4 flex items-center justify-between gap-2">
              <div>
                <p class="font-semibold text-sm">SHIKAS Cashflow</p>
                <p class="text-xs text-muted">Catatan arus kas pribadi · shikas.sitezet.com</p>
              </div>
              <span class="font-mono text-xs text-rain font-bold">BUKA ↗</span>
            </a>
          </div>
        </div>
      </div>

      <p class="text-center font-mono text-xs text-muted" style="position:relative;z-index:2;">
        SHIKOST (雫) · Kas Bersama Kost Multi-Tenant
      </p>
    </div>
    <?php
}

function render_shikost_footer(): void
{
    $year = date('Y');
    $shizukuUrl = shizuku_public_url();
    $shikasUrl = shikas_public_url();
    ?>
    <footer class="shikas-footer-band" style="padding:1.6rem 1rem;text-align:center;">
      <div style="max-width:960px;margin:0 auto;display:flex;flex-direction:column;align-items:center;gap:0.4rem;">
        <p class="font-mono text-xs" style="letter-spacing:0.2em;text-transform:uppercase;">
          © <?= h($year) ?> SHIKOST (雫) — KAS BERSAMA KOST
        </p>
        <p class="font-mono" style="font-size:11px;letter-spacing:0.1em;opacity:0.92;">
          <a href="<?= h($shizukuUrl) ?>" target="_blank" rel="noreferrer" style="text-decoration:underline;text-underline-offset:4px;">SHIZUKU Hub ↗</a>
          &nbsp;·&nbsp;
          <a href="<?= h($shikasUrl) ?>" target="_blank" rel="noreferrer" style="text-decoration:underline;text-underline-offset:4px;">SHIKAS Cashflow ↗</a>
        </p>
      </div>
    </footer>
    <?php
}

function render_shikost_shell(string $title, callable $bodyFn, array $extraScripts = [], array $jsBootConfig = []): void
{
    header('Content-Type: text/html; charset=utf-8');
    $bootJson = json_encode($jsBootConfig, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP);
    ?>
<!doctype html>
<html lang="id">
<head>
  <meta charset="utf-8" />
  <meta name="viewport" content="width=device-width, initial-scale=1" />
  <title><?= h($title) ?></title>
  <meta name="description" content="SHIKOST (雫) — Aplikasi kas bersama kost publik, multi-kost, ringan, dan terintegrasi SHIZUKU ID." />
  <link rel="icon" type="image/svg+xml" href="data:image/svg+xml,%3Csvg xmlns='http://www.w3.org/2000/svg' viewBox='0 0 32 32'%3E%3Crect width='32' height='32' fill='%23745bc7'/%3E%3Ctext x='16' y='22' text-anchor='middle' font-size='18' fill='white' font-family='serif'%3E%E9%9B%AB%3C/text%3E%3C/svg%3E" />
  <link rel="preconnect" href="https://fonts.googleapis.com" />
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin />
  <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;500;600;700&family=Cormorant+Garamond:wght@500;600;700&family=JetBrains+Mono:wght@400;500;600;700&family=Noto+Sans+JP:wght@400;500&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet" />
  <link rel="stylesheet" href="/css/shikost.css?v=1" />
</head>
<body>
  <div class="shikas-watercolor-bg" aria-hidden="true"></div>
  <?php render_rain_layer(); ?>
  <div class="app-shell">
    <?php $bodyFn(); ?>
  </div>
  <div id="shikost-toast-wrap" class="shk-toast-wrap" aria-live="polite"></div>
  <script>window.SHIKOST_BOOT = <?= $bootJson ?: '{}' ?>;</script>
  <?php foreach ($extraScripts as $src): ?>
    <script src="<?= h($src) ?>" defer></script>
  <?php endforeach; ?>
  <script src="/js/shikost.js?v=1" defer></script>
</body>
</html>
    <?php
}
