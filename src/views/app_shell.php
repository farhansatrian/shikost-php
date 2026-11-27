<?php
declare(strict_types=1);

/**
 * Renders the unified SHIKAS-parity HTML shell for SHIKOST (雫).
 * Supports Guest Local Sandbox Preview, 1:1 SHIZUKU ID AuthModal,
 * AccountPanel slide-over drawer, and 3-tab HOME · CASHFLOW · ANALYTICS.
 */
function render_shikost_shell(array $ctx): void
{
    $user = $ctx['user'] ?? null;
    $kosts = $ctx['kosts'] ?? [];
    $pendingRequests = $ctx['pendingRequests'] ?? [];
    $snapshot = $ctx['snapshot'] ?? null;
    $initialTab = (string) ($ctx['initialTab'] ?? 'home');
    $initialAuthModal = $ctx['initialAuthModal'] ?? null;
    $joinCode = (string) ($ctx['joinCode'] ?? '');
    $oauthError = (string) ($ctx['oauthError'] ?? '');

    $boot = [
        'user' => $user,
        'kosts' => $kosts,
        'pendingRequests' => $pendingRequests,
        'snapshot' => $snapshot,
        'initialTab' => $initialTab,
        'initialAuthModal' => $initialAuthModal,
        'joinCode' => $joinCode,
        'oauthError' => $oauthError,
        'urls' => [
            'shizukuHub' => shizuku_public_url(),
            'shizukuAccount' => shizuku_public_url() . '/account',
            'shikas' => shikas_public_url(),
            'googleOAuth' => build_google_oauth_start_url($joinCode !== '' ? $joinCode : null),
            'publicBase' => resolve_public_base_url(),
        ],
        'devLocalAuth' => is_dev_local_auth_enabled(),
    ];

    $bootJson = json_encode($boot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT);

    $rainDrops = [
        ['left' => '6%',  'delay' => '0s',   'duration' => '4.8s'],
        ['left' => '14%', 'delay' => '1.3s', 'duration' => '5.4s'],
        ['left' => '23%', 'delay' => '2.1s', 'duration' => '4.6s'],
        ['left' => '34%', 'delay' => '0.7s', 'duration' => '5.9s'],
        ['left' => '47%', 'delay' => '2.8s', 'duration' => '5.1s'],
        ['left' => '58%', 'delay' => '1.6s', 'duration' => '4.7s'],
        ['left' => '69%', 'delay' => '0.4s', 'duration' => '5.6s'],
        ['left' => '78%', 'delay' => '2.4s', 'duration' => '4.9s'],
        ['left' => '88%', 'delay' => '1.1s', 'duration' => '5.3s'],
        ['left' => '95%', 'delay' => '3.1s', 'duration' => '4.5s'],
    ];

    header('Content-Type: text/html; charset=utf-8');
    header('X-Frame-Options: SAMEORIGIN');
    header('X-Content-Type-Options: nosniff');
    header('Referrer-Policy: strict-origin-when-cross-origin');
    ?>
<!doctype html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>SHIKOST (雫) — Shared Kost Cashflow</title>
  <meta name="description" content="SHIKOST (雫) — Calm, transparent shared kost cashflow ledger in the SHIZUKU ecosystem.">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Barlow+Condensed:wght@400;500;600;700&family=Cormorant+Garamond:wght@500;600;700&family=JetBrains+Mono:wght@400;500;600;700&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">
  <link rel="stylesheet" href="/css/shikost.css?v=2.0.0">
</head>
<body>
  <div class="app-shell">
    <!-- Authentic SHIZUKU Full-Screen Pink Watercolor Backdrop -->
    <div class="shikas-watercolor-bg" aria-hidden="true"></div>

    <!-- Pure-CSS Ambient Raindrop Layer -->
    <div id="shizuku-rain-layer" class="shizuku-rain-layer" aria-hidden="true">
      <?php foreach ($rainDrops as $drop): ?>
        <span class="shizuku-rain-drop" style="left:<?= h($drop['left']) ?>;animation-delay:<?= h($drop['delay']) ?>;animation-duration:<?= h($drop['duration']) ?>;"></span>
      <?php endforeach; ?>
    </div>

    <!-- ======================================================================
         1:1 SHIKAS MinimalNav (Transparent, Airy, Zero Clutter)
         ====================================================================== -->
    <header class="minimal-nav">
      <div class="minimal-nav-inner">
        <div class="minimal-nav-grid">
          <!-- Left: SHIKOST + SHIZUKU Umbrella SVG + Mobile Right Controls -->
          <div class="minimal-nav-left">
            <button type="button" id="brand-home-btn" class="brand-btn" aria-label="SHIKOST Home">
              <span class="brand-wordmark">SHIKOST</span>
              <svg viewBox="0 0 32 32" fill="none" class="brand-umbrella" aria-hidden="true">
                <path d="M16 4V6.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                <path d="M5 17.5C5 11.425 9.925 6.5 16 6.5C22.075 6.5 27 11.425 27 17.5C24.8 16.2 22.8 16.2 21 17.5C19.2 16.2 17.4 16.2 16 17.5C14.6 16.2 12.8 16.2 11 17.5C9.2 16.2 7.2 16.2 5 17.5Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" fill="currentColor" fill-opacity="0.14"/>
                <path d="M16 17.5V24.5C16 26.2 14.7 27.5 13 27.5C11.7 27.5 10.6 26.6 10.3 25.4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
                <circle cx="8" cy="8.5" r="1.1" fill="currentColor" fill-opacity="0.7"/>
                <circle cx="25.5" cy="9.5" r="1.3" fill="currentColor" fill-opacity="0.55"/>
              </svg>
            </button>

            <!-- Mobile Right Controls: SHIZUKU ID / User Pill + EN | ID -->
            <div class="nav-controls-mobile">
              <div id="nav-account-mobile"></div>
              <div role="group" aria-label="Language switcher" class="lang-switcher">
                <button type="button" class="lang-btn" data-locale="en">EN</button>
                <span class="lang-sep">|</span>
                <button type="button" class="lang-btn" data-locale="id">ID</button>
              </div>
            </div>
          </div>

          <!-- Dead-Center 3-Tab Underline Nav (HOME · CASHFLOW · ANALYTICS) -->
          <nav aria-label="Primary navigation" class="minimal-nav-center">
            <ul class="nav-tabs-list">
              <li><button type="button" class="nav-tab-btn" data-tab="home">HOME</button></li>
              <li><button type="button" class="nav-tab-btn" data-tab="cashflow">CASHFLOW</button></li>
              <li><button type="button" class="nav-tab-btn" data-tab="analytics">ANALYTICS</button></li>
            </ul>
          </nav>

          <!-- Desktop Right Controls: SHIZUKU ID / User Pill + EN | ID -->
          <div class="nav-controls-desktop">
            <div id="nav-account-desktop"></div>
            <div role="group" aria-label="Language switcher" class="lang-switcher">
              <button type="button" class="lang-btn" data-locale="en">EN</button>
              <span class="lang-sep">|</span>
              <button type="button" class="lang-btn" data-locale="id">ID</button>
            </div>
          </div>
        </div>
      </div>
    </header>

    <!-- ======================================================================
         Main Content Canvas (max-w-[960px], renders active tab)
         ====================================================================== -->
    <main id="main-canvas" class="main-canvas is-home"></main>

    <!-- Quiet Minimal Footer (SHIKAS parity: visible on HOME tab only) -->
    <footer id="quiet-footer" class="quiet-footer">
      <span>© <?= date('Y') ?> SHIKOST (雫)</span>
      <span style="margin:0 8px;opacity:.35;">·</span>
      <a href="<?= h(shizuku_public_url()) ?>" target="_blank" rel="noreferrer">
        SHIZUKU
        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M7 17L17 7"/><path d="M7 7h10v10"/></svg>
      </a>
      <span style="margin:0 8px;opacity:.35;">·</span>
      <a href="/assets/SHIKOST-Guide.pdf" download="SHIKOST-Panduan-Visual.pdf" id="footer-guide-link">
        <span id="footer-guide-label">Guide (PDF)</span>
        <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"/><polyline points="7 10 12 15 17 10"/><line x1="12" y1="15" x2="12" y2="3"/></svg>
      </a>
    </footer>
  </div>

  <!-- ========================================================================
       1:1 SHIKAS AuthModal (SHIZUKU ID // 雫 — SIGN IN | REGISTER + Google)
       ======================================================================== -->
  <div id="auth-modal-backdrop" class="modal-backdrop hidden" aria-hidden="true">
    <div id="auth-modal-dialog" role="dialog" aria-modal="true" aria-label="SHIZUKU ID" class="vn-frame modal-dialog is-auth animate-modal-in">
      <div class="shikas-band-strip">
        <span class="shikas-band-title" id="auth-band-title">SHIZUKU ID // 雫</span>
        <div style="display:flex;align-items:center;gap:10px;">
          <span class="shikas-band-title" id="auth-band-mode" style="font-size:10px;">SIGN IN</span>
          <button type="button" id="auth-close-btn" class="band-chip-btn" aria-label="Close">
            <span>ESC</span>
            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2" aria-hidden="true"><path d="M18 6L6 18"/><path d="M6 6l12 12"/></svg>
          </button>
        </div>
      </div>

      <div class="modal-body is-auth-body">
        <!-- Exact SHIKAS / SHIZUKU 44px Bordered SVG Umbrella Emblem & Title -->
        <div class="auth-header-block">
          <div class="auth-emblem-box">
            <svg viewBox="0 0 32 32" width="24" height="24" fill="none" aria-hidden="true">
              <path d="M16 4V6.5" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
              <path d="M5 17.5C5 11.425 9.925 6.5 16 6.5C22.075 6.5 27 11.425 27 17.5C24.8 16.2 22.8 16.2 21 17.5C19.2 16.2 17.4 16.2 16 17.5C14.6 16.2 12.8 16.2 11 17.5C9.2 16.2 7.2 16.2 5 17.5Z" stroke="currentColor" stroke-width="1.6" stroke-linejoin="round" fill="currentColor" fill-opacity="0.14"/>
              <path d="M16 17.5V24.5C16 26.2 14.7 27.5 13 27.5C11.7 27.5 10.6 26.6 10.3 25.4" stroke="currentColor" stroke-width="1.6" stroke-linecap="round"/>
              <circle cx="8" cy="8.5" r="1.1" fill="currentColor" fill-opacity="0.7"/>
              <circle cx="25.5" cy="9.5" r="1.3" fill="currentColor" fill-opacity="0.55"/>
            </svg>
          </div>
          <h2 id="auth-heading" class="auth-heading">SIGN IN</h2>
          <p id="auth-subtitle" class="auth-subtitle">One SHIZUKU ID across SHIZUKU, SHIKAS, SHIKOST, and future apps.</p>
        </div>

        <!-- Sharp 2-Tab Mode Switcher -->
        <div role="tablist" aria-label="Authentication mode" class="auth-mode-tabs">
          <button type="button" role="tab" id="auth-tab-signin" class="auth-mode-tab is-active" aria-selected="true">SIGN IN</button>
          <button type="button" role="tab" id="auth-tab-register" class="auth-mode-tab" aria-selected="false">REGISTER</button>
        </div>

        <!-- Continue with Google OAuth via SHIZUKU Hub -->
        <button type="button" id="auth-google-btn" class="google-oauth-btn">
          <svg viewBox="0 0 24 24" width="16" height="16" aria-hidden="true">
            <path fill="#4285F4" d="M23.49 12.27c0-.79-.07-1.54-.2-2.27H12v4.51h6.47a5.54 5.54 0 0 1-2.4 3.63v3h3.88c2.27-2.09 3.54-5.17 3.54-8.87Z"/>
            <path fill="#34A853" d="M12 24c3.24 0 5.95-1.07 7.94-2.86l-3.88-3c-1.08.72-2.45 1.15-4.06 1.15-3.12 0-5.77-2.11-6.72-4.95H1.28v3.1A12 12 0 0 0 12 24Z"/>
            <path fill="#FBBC05" d="M5.28 14.34a7.2 7.2 0 0 1 0-4.68v-3.1H1.28a12 12 0 0 0 0 10.88l4-3.1Z"/>
            <path fill="#EA4335" d="M12 4.71c1.76 0 3.34.61 4.59 1.8l3.44-3.44C17.95 1.18 15.24 0 12 0A12 12 0 0 0 1.28 6.56l4 3.1C6.23 6.82 8.88 4.71 12 4.71Z"/>
          </svg>
          <span id="auth-google-label">Continue with Google</span>
        </button>

        <!-- Hairline Divider -->
        <div class="hairline-divider">
          <span id="auth-or-email">OR WITH EMAIL</span>
        </div>

        <!-- Crisp Bordered Email Form with Eye Show/Hide Toggle -->
        <form id="auth-form" class="form-stack">
          <div id="auth-name-group" class="hidden">
            <label for="auth-name-input" id="auth-name-label" class="field-label">Display Name (optional)</label>
            <input type="text" id="auth-name-input" class="sharp-input" autocomplete="name" maxlength="60" placeholder="e.g. Farhan">
          </div>

          <div>
            <label for="auth-email-input" id="auth-email-label" class="field-label">Email</label>
            <input type="email" id="auth-email-input" class="sharp-input" required autocomplete="email" placeholder="you@example.com">
          </div>

          <div>
            <label for="auth-password-input" id="auth-password-label" class="field-label">Password</label>
            <div class="password-wrap">
              <input type="password" id="auth-password-input" class="sharp-input" required minlength="6" autocomplete="current-password" placeholder="Min. 6 characters">
              <button type="button" id="auth-password-toggle" class="password-eye-btn" aria-label="Show password">
                <svg id="auth-eye-open" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
                <svg id="auth-eye-off" class="hidden" viewBox="0 0 24 24" width="16" height="16" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M9.88 9.88a3 3 0 1 0 4.24 4.24"/><path d="M10.73 5.08A10.43 10.43 0 0 1 12 5c7 0 10 7 10 7a13.16 13.16 0 0 1-1.67 2.68"/><path d="M6.61 6.61A13.526 13.526 0 0 0 2 12s3 7 10 7a9.74 9.74 0 0 0 5.39-1.61"/><line x1="2" x2="22" y1="2" y2="22"/></svg>
              </button>
            </div>
          </div>

          <div id="auth-error-box" class="form-error-box hidden"></div>

          <button type="submit" id="auth-submit-btn" class="vn-btn-band" style="width:100%;padding:10px 14px;">
            <span>▶</span>
            <span id="auth-submit-label">Sign In</span>
          </button>
        </form>

        <div class="auth-switch-footer">
          <span id="auth-switch-text">New to SHIZUKU ecosystem?</span>
          <button type="button" id="auth-switch-btn" class="auth-switch-link">Register</button>
        </div>
      </div>
    </div>
  </div>

  <!-- ========================================================================
       1:1 SHIKAS Right Slide-Over AccountPanel (ACCOUNT & SYSTEM // 雫)
       ======================================================================== -->
  <div id="account-drawer-backdrop" class="drawer-backdrop hidden" aria-hidden="true">
    <aside id="account-drawer" role="dialog" aria-modal="true" aria-label="Account and System" class="account-drawer animate-modal-in"></aside>
  </div>

  <!-- ========================================================================
       Dynamic App Modal Slot (Record · Reimburse · Kost Manager · Pockets · Categories · Budgets · Create/Join)
       ======================================================================== -->
  <div id="app-modal-backdrop" class="modal-backdrop hidden" aria-hidden="true">
    <div id="app-modal-dialog" role="dialog" aria-modal="true" class="vn-frame modal-dialog animate-modal-in"></div>
  </div>

  <!-- Toast Stack -->
  <div id="toast-stack" class="toast-stack" aria-live="polite"></div>

  <script>window.__SHIKOST_BOOT__ = <?= $bootJson ?>;</script>
  <script src="/js/i18n.js?v=2.0.1"></script>
  <script src="/js/sandbox.js?v=2.0.0"></script>
  <script src="/js/liquid-vessel.js?v=2.0.0"></script>
  <script src="/js/shikost.js?v=2.0.1"></script>
</body>
</html>
    <?php
}
