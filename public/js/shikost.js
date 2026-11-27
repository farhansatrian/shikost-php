/**
 * SHIKOST (雫) v2 — Unified SHIKAS-Parity Frontend Controller
 * 3-Tab Calm Architecture: HOME · CASHFLOW · ANALYTICS + AccountPanel + AuthModal
 * Zero external dependencies · Strict XSS escaping · Full Live DB & Local Sandbox parity
 */
(() => {
  const BOOT = window.__SHIKOST_BOOT__ || {};
  const I18N = window.SHIKOST_I18N || {};
  const SANDBOX = window.ShikostSandbox;

  const LOCALE_KEY = "shikost_locale_v2";
  const PREFS_KEY = "shikost_prefs_v2";
  const COLOR_SWATCHES = ["#2276a8", "#745bc7", "#d749d5", "#1f8f6b", "#d97706", "#c837a5", "#5d5370", "#0ea5e9"];

  function loadPrefs() {
    try {
      const p = JSON.parse(localStorage.getItem(PREFS_KEY) || "{}");
      return { privacyMode: Boolean(p.privacyMode), rainEnabled: p.rainEnabled !== false };
    } catch (_) {
      return { privacyMode: false, rainEnabled: true };
    }
  }

  function savePrefs(prefs) {
    try { localStorage.setItem(PREFS_KEY, JSON.stringify(prefs)); } catch (_) {}
  }

  function loadLocale() {
    try {
      const saved = localStorage.getItem(LOCALE_KEY);
      if (saved === "en" || saved === "id") return saved;
    } catch (_) {}
    return "en"; // Default EN per user specification
  }

  const state = {
    locale: loadLocale(),
    prefs: loadPrefs(),
    user: BOOT.user || null,
    kosts: Array.isArray(BOOT.kosts) ? BOOT.kosts : [],
    pendingRequests: Array.isArray(BOOT.pendingRequests) ? BOOT.pendingRequests : [],
    snapshot: BOOT.snapshot || null,
    activeTab: BOOT.initialTab || "home",
    period: BOOT.snapshot?.period || currentCycleKey(1),
    // Ledger filters
    typeFilter: "all",
    categoryFilter: "all",
    pocketFilter: "all",
    searchQuery: "",
    // Analytics
    analyticsRange: 6,
    reconcileResult: null,
    // VN Dialogue
    vnIndex: 0,
    vnTimer: null,
    lastEventText: "",
    // Vessel instance
    vessel: null,
    // Auth modal
    authMode: "signin",
    showPassword: false,
    // Pending invite code from /join/CODE
    pendingJoinCode: BOOT.joinCode || "",
    // Active app modal state
    activeModal: null,
  };

  // If guest (not logged in), initialize snapshot from Local Sandbox immediately
  if (!state.user) {
    state.snapshot = SANDBOX.getSnapshot();
    state.period = state.snapshot.period;
  }

  // ==========================================================================
  // Utilities (Formatting, Escaping, Dates, API)
  // ==========================================================================
  function t() {
    return I18N[state.locale] || I18N.en;
  }

  function esc(val) {
    return String(val ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function pad2(n) {
    return String(n).padStart(2, "0");
  }

  function todayIso() {
    const d = new Date();
    return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
  }

  function shiftPeriod(period, delta) {
    const [y, m] = period.split("-").map(Number);
    const total = y * 12 + (m - 1) + delta;
    const ny = Math.floor(total / 12);
    const nm = ((total % 12) + 12) % 12 + 1;
    return `${ny}-${pad2(nm)}`;
  }

  function currentCycleKey(cycleDay = 1) {
    const d = new Date();
    const ym = `${d.getFullYear()}-${pad2(d.getMonth() + 1)}`;
    if (cycleDay <= 1) return ym;
    return d.getDate() >= cycleDay ? ym : shiftPeriod(ym, -1);
  }

  function formatCycleLabel(period, cycleDay = 1, short = false) {
    const day = Math.max(1, Math.min(28, Number(cycleDay) || 1));
    const [y, m] = period.split("-").map(Number);
    const intl = state.locale === "id" ? "id-ID" : "en-US";
    if (day === 1) {
      return new Intl.DateTimeFormat(intl, { month: short ? "short" : "long", year: short ? "2-digit" : "numeric" }).format(new Date(y, m - 1, 1));
    }
    const next = shiftPeriod(period, 1);
    const [ny, nm] = next.split("-").map(Number);
    const fmtM = new Intl.DateTimeFormat(intl, { month: "short" });
    const sMon = fmtM.format(new Date(y, m - 1, 1));
    if (short) return `${day} ${sMon}`;
    const eMon = fmtM.format(new Date(ny, nm - 1, 1));
    const endD = day - 1;
    return y === ny
      ? `${day} ${sMon} – ${endD} ${eMon} ${ny}`
      : `${day} ${sMon} ${String(y).slice(-2)} – ${endD} ${eMon} ${String(ny).slice(-2)}`;
  }

  function formatIdr(amount, showSign = false) {
    const num = Number(amount) || 0;
    const abs = Math.round(Math.abs(num));
    const formatted = new Intl.NumberFormat("id-ID", { maximumFractionDigits: 0 }).format(abs);
    const sign = num < 0 ? "-" : showSign && num > 0 ? "+" : "";
    return `${sign}Rp ${formatted}`;
  }

  function money(amount, showSign = false) {
    if (state.prefs.privacyMode) return "Rp •••••••";
    return formatIdr(amount, showSign);
  }

  function formatCompact(amount) {
    const abs = Math.abs(Number(amount) || 0);
    const sign = amount < 0 ? "-" : "";
    if (abs >= 1_000_000) return `${sign}${(abs / 1_000_000).toFixed(1).replace(/\.0$/, "")}${state.locale === "id" ? "jt" : "M"}`;
    if (abs >= 1_000) return `${sign}${Math.round(abs / 1_000)}${state.locale === "id" ? "rb" : "k"}`;
    return `${sign}${Math.round(abs)}`;
  }

  function formatShortDate(dateIso) {
    if (!dateIso || dateIso.length < 10) return dateIso || "";
    const [y, m, d] = dateIso.slice(0, 10).split("-").map(Number);
    return new Intl.DateTimeFormat(state.locale === "id" ? "id-ID" : "en-US", { day: "numeric", month: "short" }).format(new Date(y, m - 1, d));
  }

  function isSandbox() {
    return !state.user;
  }

  function activeKost() {
    return state.snapshot?.kost || null;
  }

  function canManageKost() {
    if (isSandbox()) return true;
    const role = state.snapshot?.actor?.role;
    return role === "HOST" || role === "CO_HOST";
  }

  function isHost() {
    if (isSandbox()) return true;
    return state.snapshot?.actor?.role === "HOST";
  }

  async function api(url, opts = {}) {
    const init = {
      method: opts.method || "GET",
      credentials: "same-origin",
      headers: { Accept: "application/json", ...(opts.headers || {}) },
    };
    if (opts.body !== undefined) {
      init.headers["Content-Type"] = "application/json";
      init.body = JSON.stringify(opts.body);
    }
    const res = await fetch(url, init);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      const err = new Error(data.message || data.error || `Request failed (${res.status})`);
      err.code = data.error || "API_ERROR";
      err.status = res.status;
      throw err;
    }
    return data;
  }

  function toast(message, tone = "iris") {
    const stack = document.getElementById("toast-stack");
    if (!stack) return;
    const item = document.createElement("div");
    item.className = `toast-item ${tone === "success" ? "is-success" : tone === "danger" ? "is-danger" : ""}`;
    const arrowColor = tone === "success" ? "#2276a8" : tone === "danger" ? "#c837a5" : "#745bc7";
    item.innerHTML = `<span style="color:${arrowColor}">▶</span><span>${esc(message)}</span>`;
    stack.appendChild(item);
    setTimeout(() => { item.remove(); }, 3400);
  }

  async function copyText(text, successMsg) {
    try {
      await navigator.clipboard.writeText(text);
      toast(successMsg, "success");
    } catch (_) {
      const ta = document.createElement("textarea");
      ta.value = text;
      ta.style.position = "fixed";
      ta.style.opacity = "0";
      document.body.appendChild(ta);
      ta.select();
      document.execCommand("copy");
      ta.remove();
      toast(successMsg, "success");
    }
  }

  // ==========================================================================
  // Data Refresh & Sync (Live API vs Sandbox seamless bridge)
  // ==========================================================================
  async function refreshWorkspace(targetPeriod = state.period, targetKostId = null, burstKind = null) {
    if (isSandbox()) {
      state.period = targetPeriod || state.period;
      state.snapshot = SANDBOX.getSnapshot(state.period);
      state.reconcileResult = null;
      renderAll();
      if (burstKind && state.vessel) state.vessel.burst(burstKind);
      return;
    }

    const kostId = targetKostId || activeKost()?.id || state.kosts[0]?.id;
    if (!kostId) {
      state.snapshot = null;
      renderAll();
      return;
    }

    const [kostsRes, snap] = await Promise.all([
      api("/api/kosts"),
      api(`/api/kosts/${encodeURIComponent(kostId)}/workspace?period=${encodeURIComponent(targetPeriod || state.period)}`),
    ]);
    state.kosts = kostsRes.kosts || [];
    state.pendingRequests = kostsRes.pendingRequests || [];
    state.snapshot = snap;
    state.period = snap.period;
    state.reconcileResult = null;
    renderAll();
    if (burstKind && state.vessel) state.vessel.burst(burstKind);
  }

  async function switchKost(kostId) {
    if (isSandbox()) return;
    await api("/api/kosts/select", { method: "POST", body: { kostId } });
    const k = state.kosts.find((x) => x.id === kostId);
    const nextPeriod = currentCycleKey(k?.cycleStartDay || 1);
    state.typeFilter = "all";
    state.categoryFilter = "all";
    state.pocketFilter = "all";
    state.lastEventText = "";
    state.vnIndex = 0;
    await refreshWorkspace(nextPeriod, kostId);
    closeAccountDrawer();
    toast(`${k?.name || "Kost"}`, "success");
  }

  // ==========================================================================
  // 1-Click WhatsApp Recap Generator (Killer Kost Feature!)
  // ==========================================================================
  function copyWhatsAppRecap() {
    const snap = state.snapshot;
    if (!snap) return;
    const k = snap.kost;
    const s = snap.summary;
    const label = formatCycleLabel(snap.period, k.cycleStartDay || 1);
    const isId = state.locale === "id";

    const lines = [];
    lines.push(`*${k.name} — ${isId ? "Rekap Kas" : "Cash Recap"} (${label})*`);
    lines.push("");
    lines.push(`${isId ? "Saldo Kas Aktual" : "Actual Cash"}: *${formatIdr(s.actualBalance)}*`);
    lines.push(`${isId ? "Iuran Terkumpul" : "Dues Collected"}: ${formatIdr(s.duesCollected)} / ${formatIdr(s.duesTarget)} (${s.duesRatio}%)`);
    lines.push(`${isId ? "Biaya Operasional" : "Operating Expense"}: ${formatIdr(s.periodOperatingExpense)}`);
    if (s.outstandingReimbursement > 0) {
      lines.push(`${isId ? "Reimburse Menunggu" : "Pending Reimburse"}: ${formatIdr(s.outstandingReimbursement)} (${s.outstandingReimbursementCount})`);
    }
    lines.push("");
    lines.push(`*${isId ? "Status Iuran Penghuni" : "Resident Dues Status"}:*`);
    snap.activeMembers.forEach((m) => {
      const tier = m.duesTierLabel ? ` (${m.duesTierLabel})` : "";
      if (m.periodStatus === "LUNAS") {
        lines.push(`✅ ${m.displayName}${tier} — ${isId ? "Lunas" : "Paid"}${m.streak >= 2 ? ` (✦${m.streak})` : ""}`);
      } else if (m.periodStatus === "CICILAN") {
        lines.push(`⏳ ${m.displayName}${tier} — ${isId ? "Kurang" : "Left"} ${formatIdr(m.periodRemaining)}`);
      } else if (m.periodStatus === "BELUM_BAYAR") {
        lines.push(`▫️ ${m.displayName}${tier} — ${isId ? "Belum bayar" : "Unpaid"} (${formatIdr(m.periodRemaining)})`);
      }
    });

    if (k.paymentInfo) {
      lines.push("");
      lines.push(`${isId ? "Rekening Kas" : "Payment Account"}: ${k.paymentInfo}`);
    } else if (k.cashAccountName) {
      lines.push("");
      lines.push(`${isId ? "Rekening Kas" : "Cash Account"}: ${k.cashAccountName}`);
    }
    lines.push("");
    lines.push(`_SHIKOST (雫) · ${BOOT.urls?.publicBase || location.origin}_`);

    copyText(lines.join("\n"), t().toasts.waCopied);
  }

  function exportSandboxCsv(type) {
    const snap = state.snapshot;
    if (!snap) return;
    if (!isSandbox()) {
      window.location.assign(`/api/kosts/${encodeURIComponent(snap.kost.id)}/reports/export.csv?period=${encodeURIComponent(snap.period)}&type=${encodeURIComponent(type)}`);
      return;
    }
    let headers = [], rows = [], name = `shikost-sandbox-${type}-${snap.period}.csv`;
    if (type === "expenses") {
      headers = ["Date", "Title", "Category", "Funding", "Status", "Amount (IDR)", "Note"];
      rows = snap.expenses.map((e) => [e.expenseDate, e.title, e.categoryName, e.fundingSource, e.status, e.amount, e.note || ""]);
    } else if (type === "contributions") {
      headers = ["Period", "Resident", "Billed (IDR)", "Paid (IDR)", "Remaining (IDR)", "Status"];
      rows = snap.activeMembers.map((m) => [snap.period, m.displayName, m.periodBilled, m.periodPaid, m.periodRemaining, m.periodStatus]);
    } else {
      headers = ["Date", "Direction", "Category", "Description", "Actor", "Amount (IDR)", "Running Balance (IDR)"];
      rows = snap.report.movements.map((mv) => [mv.date, mv.direction, mv.category, mv.description, mv.actorName, mv.direction === "IN" ? mv.amount : -mv.amount, mv.runningBalance]);
    }
    const cell = (v) => {
      if (typeof v === "number") return String(v);
      let s = String(v ?? "");
      if (/^[=+\-@\t\r]/.test(s)) s = "'" + s;
      return `"${s.replace(/"/g, '""')}"`;
    };
    const csv = "\uFEFF" + [headers.map(cell).join(","), ...rows.map((r) => r.map(cell).join(","))].join("\r\n");
    const blob = new Blob([csv], { type: "text/csv;charset=utf-8;" });
    const a = document.createElement("a");
    a.href = URL.createObjectURL(blob);
    a.download = name;
    a.click();
    URL.revokeObjectURL(a.href);
  }

  // ==========================================================================
  // MinimalNav, Rain Layer & Quiet Footer Rendering (1:1 SHIKAS)
  // ==========================================================================
  function renderChrome() {
    const tr = t();
    document.documentElement.lang = state.locale;

    // Rain layer
    const rainEl = document.getElementById("shizuku-rain-layer");
    if (rainEl) rainEl.classList.toggle("is-off", !state.prefs.rainEnabled);

    // Center 3 nav tabs
    document.querySelectorAll(".nav-tab-btn").forEach((btn) => {
      const tab = btn.getAttribute("data-tab");
      btn.textContent = tr.nav[tab] || tab.toUpperCase();
      btn.classList.toggle("is-active", state.activeTab === tab);
    });

    // EN | ID buttons
    document.querySelectorAll(".lang-btn").forEach((btn) => {
      btn.classList.toggle("is-active", btn.getAttribute("data-locale") === state.locale);
    });

    // Right account trigger (desktop & mobile) — exact SHIKAS MinimalNav parity
    const renderTrigger = (compact) => {
      if (state.user) {
        const shortName = (state.user.displayName || "").trim().split(/\s+/)[0] || (state.user.email || "").split("@")[0] || "ID";
        return `
          <button type="button" class="shizuku-id-btn is-signed-in ${compact ? "is-compact" : ""}" data-open-account="1" aria-label="${esc(tr.nav.account)}: ${esc(state.user.displayName)}">
            <span class="user-status-dot" aria-hidden="true"></span>
            <span class="user-short-name">${esc(shortName)}</span>
            <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2" style="opacity:.85;flex-shrink:0;" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
          </button>`;
      }
      return `
        <button type="button" class="shizuku-id-btn ${compact ? "is-compact" : ""}" data-open-auth="signin" aria-label="SHIZUKU ID">
          <svg viewBox="0 0 24 24" width="${compact ? 12 : 14}" height="${compact ? 12 : 14}" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" style="flex-shrink:0;" aria-hidden="true"><path d="M19 21v-2a4 4 0 0 0-4-4H9a4 4 0 0 0-4 4v2"/><circle cx="12" cy="7" r="4"/></svg>
          <span>${esc(tr.nav.signIn)}</span>
        </button>`;
    };

    const mobSlot = document.getElementById("nav-account-mobile");
    const deskSlot = document.getElementById("nav-account-desktop");
    if (mobSlot) mobSlot.innerHTML = renderTrigger(true);
    if (deskSlot) deskSlot.innerHTML = renderTrigger(false);

    // Main canvas home vs app padding & Quiet Footer (visible on HOME only, exact SHIKAS!)
    const main = document.getElementById("main-canvas");
    const footer = document.getElementById("quiet-footer");
    if (main) main.classList.toggle("is-home", state.activeTab === "home");
    if (footer) footer.classList.toggle("hidden", state.activeTab !== "home");
    const footerGuide = document.getElementById("footer-guide-label");
    if (footerGuide) footerGuide.textContent = tr.home.guidePdf;
  }

  // ==========================================================================
  // Tab 1: HOME (1:1 SHIKAS Editorial Calm Gallery + Subtle Context Action)
  // ==========================================================================
  function renderHomeView() {
    const tr = t();
    let contextHtml = "";

    if (isSandbox()) {
      contextHtml = `
        <div class="home-cta-area">
          <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:10px;">
            <button type="button" class="vn-btn-band" data-goto-tab="cashflow">
              <span>▶</span><span>${esc(tr.home.openSandbox)}</span>
            </button>
            <button type="button" class="vn-btn-action" data-open-auth="signin">
              <span>${esc(tr.nav.signIn)}</span>
            </button>
            <a href="/assets/SHIKOST-Guide.pdf" download="SHIKOST-Panduan-Visual.pdf" class="vn-btn-action is-rain">
              <span>↓</span><span>${esc(tr.home.guidePdf)}</span>
            </a>
          </div>
        </div>`;
    } else if (!state.snapshot) {
      // Signed in, 0 kost rooms yet -> calm SHIKAS-styled onboarding card right on HOME
      const pendingHtml = state.pendingRequests.length > 0
        ? `<div style="margin-top:12px;border-top:1px solid rgba(116,91,199,.18);padding-top:10px;text-align:left;">
            ${state.pendingRequests.map((r) => `
              <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;padding:4px 0;font-family:var(--font-mono);font-size:11px;">
                <span><strong>${esc(r.kostName)}</strong></span>
                <span class="mini-badge is-amber">${esc(tr.home.pendingReqBadge)}</span>
              </div>`).join("")}
          </div>`
        : "";
      contextHtml = `
        <div class="home-cta-area">
          <div class="vn-frame">
            <div class="shikas-band-strip">
              <span class="shikas-band-title">${esc(tr.home.noKostTitle)}</span>
              <a href="/assets/SHIKOST-Guide.pdf" download="SHIKOST-Panduan-Visual.pdf" class="band-chip-btn">↓ ${esc(tr.home.guidePdf)}</a>
            </div>
            <div style="background:rgba(255,255,255,.95);padding:18px 20px;">
              <p style="margin:0 0 14px;font-size:12.5px;color:var(--shikas-muted);line-height:1.55;">${esc(tr.home.noKostDesc)}</p>
              <div style="display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:10px;">
                <button type="button" class="vn-btn-band" data-open-modal="create-kost"><span>+</span><span>${esc(tr.home.createKost)}</span></button>
                <button type="button" class="vn-btn-action" data-open-modal="join-kost"><span>▶</span><span>${esc(tr.home.joinKost)}</span></button>
              </div>
              ${pendingHtml}
            </div>
          </div>
        </div>`;
    } else {
      const k = state.snapshot.kost;
      const s = state.snapshot.summary;
      contextHtml = `
        <div class="home-cta-area">
          <div class="vn-frame-subtle home-kost-card">
            <div style="min-width:0;">
              <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                <span class="mini-badge">${esc(tr.home.activeKostTag)}</span>
                <span class="mini-badge is-muted">${esc(state.snapshot.actor?.role || "MEMBER")}</span>
              </div>
              <div class="kost-context-name" style="margin-top:4px;">${esc(k.name)}</div>
              <div class="kost-context-meta">${esc(money(s.actualBalance))} · ${s.paidMembersCount}/${s.activeMembersCount} ${esc(tr.cashflow.paid)}</div>
            </div>
            <div style="display:flex;flex-wrap:wrap;gap:8px;">
              <button type="button" class="vn-btn-band" data-goto-tab="cashflow"><span>▶</span><span>${esc(tr.home.openCashflow)}</span></button>
              <button type="button" class="vn-btn-action" data-open-modal="kost-manager">${esc(tr.home.manageKost)}</button>
              <a href="/assets/SHIKOST-Guide.pdf" download="SHIKOST-Panduan-Visual.pdf" class="vn-btn-action is-rain">↓ ${esc(tr.home.guidePdf)}</a>
            </div>
          </div>
        </div>`;
    }

    return `
      <section class="home-section">
        <div class="home-art-frame">
          <img src="/assets/hero-main.gif" alt="SHIKOST (雫) — Shared Kost Cashflow" class="home-art-img">
        </div>
        <div class="home-copy">
          <p style="font-weight:500;">${esc(tr.home.lead)}</p>
          <p>${esc(tr.home.body)}</p>
        </div>
        ${contextHtml}
      </section>`;
  }

  // ==========================================================================
  // Helper: SandboxBanner, RPG Segmented Bar, Unified Ledger Items
  // ==========================================================================
  function renderSandboxBanner() {
    if (!isSandbox()) return "";
    const tr = t();
    return `
      <div class="vn-frame-subtle sandbox-banner">
        <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;min-width:0;">
          <span class="sandbox-tag">▶ ${esc(tr.sandbox.tag)}</span>
          <p class="sandbox-msg">${esc(tr.sandbox.message)}</p>
        </div>
        <div style="display:flex;align-items:center;gap:8px;flex-shrink:0;">
          <button type="button" class="vn-btn-action" style="padding:6px 10px;font-size:10px;" data-open-account="1">${esc(tr.sandbox.prefs)}</button>
          <button type="button" class="vn-btn-band" style="padding:6px 12px;font-size:10px;" data-open-auth="signin">▶ ${esc(tr.sandbox.cta)}</button>
        </div>
      </div>`;
  }

  function renderSegmentedBar(percent, variant) {
    const clamped = Math.max(0, Math.min(100, Number(percent) || 0));
    const filled = Math.round((clamped / 100) * 20);
    let html = '<div class="rpg-segments" aria-hidden="true">';
    for (let i = 0; i < 20; i++) {
      let bg = "rgba(116, 91, 199, 0.13)";
      if (i < filled) {
        bg = variant === "reserve" ? (i < 10 ? "#2276a8" : "#745bc7") : (i < 10 ? "#d749d5" : "#b8339f");
      }
      html += `<span class="rpg-seg" style="background:${bg};"></span>`;
    }
    html += "</div>";
    return html;
  }

  function buildDialogueLines(snap) {
    const isId = state.locale === "id";
    const s = snap.summary;
    const label = formatCycleLabel(snap.period, snap.kost.cycleStartDay || 1);
    const lines = [];

    if (state.lastEventText) lines.push(state.lastEventText);

    if (s.isAllClear) {
      lines.push(
        isId
          ? `100% Lunas di ${label}! Semua ${s.activeMembersCount} penghuni sudah melunasi iuran. Saldo kas aktual ${money(s.actualBalance)}.`
          : `100% Clear in ${label}! All ${s.activeMembersCount} residents have settled their dues. Actual kost cash stands at ${money(s.actualBalance)}.`
      );
    } else if (s.duesTarget > 0) {
      lines.push(
        isId
          ? `${label}: ${s.duesRatio}% iuran terkumpul (${money(s.duesCollected)} / ${money(s.duesTarget)}) · ${s.paidMembersCount}/${s.activeMembersCount} penghuni lunas.`
          : `${label}: ${s.duesRatio}% of dues collected (${money(s.duesCollected)} / ${money(s.duesTarget)}) · ${s.paidMembersCount}/${s.activeMembersCount} residents paid.`
      );
    } else {
      lines.push(
        isId
          ? `Belum ada tagihan iuran di ${label}. Klik "Terbitkan Iuran" atau "+ Catat Iuran" untuk memulai.`
          : `No dues issued for ${label} yet. Click "Issue Dues" or "+ Record Dues" to begin.`
      );
    }

    if (s.outstandingReimbursementCount > 0) {
      lines.push(
        isId
          ? `Pengingat: masih ada ${s.outstandingReimbursementCount} klaim reimburse belum cair (${money(s.outstandingReimbursement)}). Saldo bersih setelah reimburse: ${money(s.netCashAvailableAfterReimb)}.`
          : `Reminder: ${s.outstandingReimbursementCount} reimbursement claim${s.outstandingReimbursementCount > 1 ? "s" : ""} pending (${money(s.outstandingReimbursement)}). Net cash after settlement: ${money(s.netCashAvailableAfterReimb)}.`
      );
    }

    const topCat = snap.report?.operatingExpenses?.categoryBreakdown?.[0];
    if (topCat) {
      lines.push(
        isId
          ? `Pengeluaran terbesar periode ini: ${topCat.categoryName} (${topCat.percentage}% · ${money(topCat.amount)}).`
          : `Top spending category this cycle: ${topCat.categoryName} (${topCat.percentage}% · ${money(topCat.amount)}).`
      );
    }

    return lines;
  }

  function buildUnifiedLedger(snap) {
    const items = [];
    const expMap = Object.fromEntries((snap.expenses || []).map((e) => [e.id, e]));

    // 1. Confirmed cash movements
    (snap.report?.movements || []).forEach((mv) => {
      const linkedExp = mv.expenseId ? expMap[mv.expenseId] : null;
      let kind = "other";
      let dot = "#745bc7";
      if (mv.category === "CONTRIBUTION_PAYMENT") { kind = "dues"; dot = "#2276a8"; }
      else if (mv.category === "DIRECT_EXPENSE") { kind = "expense"; dot = linkedExp?.categoryColor || "#d749d5"; }
      else if (mv.category === "REIMBURSEMENT_PAYOUT") { kind = "reimburse"; dot = "#1f8f6b"; }

      items.push({
        id: mv.id,
        date: mv.date,
        kind,
        dot,
        title: mv.description,
        categoryId: linkedExp?.categoryId || "",
        categoryName: linkedExp?.categoryName || mv.category.replace(/_/g, " "),
        pocketId: mv.pocketId || "",
        pocketName: mv.pocketName || snap.kost.cashAccountName,
        actorName: mv.actorName,
        direction: mv.direction,
        amount: mv.amount,
        status: linkedExp?.status || "CONFIRMED",
        expenseId: linkedExp?.id || null,
        canVoid: Boolean(linkedExp && linkedExp.status !== "REJECTED"),
      });
    });

    // 2. Member advances & Pending expenses (so advances appear in Expense/Reimburse view even before cash payout!)
    (snap.expenses || []).forEach((e) => {
      if (e.fundingSource === "MEMBER_ADVANCE" || e.status === "PENDING") {
        items.push({
          id: `exp_${e.id}`,
          date: e.expenseDate,
          kind: e.fundingSource === "MEMBER_ADVANCE" ? "reimburse" : "expense",
          dot: e.categoryColor || "#d97706",
          title: e.title,
          categoryId: e.categoryId,
          categoryName: e.categoryName,
          pocketId: "",
          pocketName: e.fundingSource === "MEMBER_ADVANCE" ? `Advance · ${e.advancerName}` : "Pending Cash",
          actorName: e.recorderName,
          direction: "ADV",
          amount: e.amount,
          status: e.status,
          expenseId: e.id,
          reimbursementId: e.reimbursementId,
          reimbursementStatus: e.reimbursementStatus,
          canVoid: e.status !== "REJECTED" && (e.reimbursementSettled || 0) === 0,
          canConfirmExpense: e.status === "PENDING",
        });
      }
    });

    // 3. Pending payments (in Treasurer-Managed mode)
    (snap.payments || []).forEach((p) => {
      if (p.status === "PENDING") {
        items.push({
          id: `pay_${p.id}`,
          date: p.paidDate,
          kind: "dues",
          dot: "#d97706",
          title: `Dues — ${p.memberName}${p.note ? ` (${p.note})` : ""}`,
          categoryId: "",
          categoryName: "PENDING DUES",
          pocketId: "",
          pocketName: snap.kost.cashAccountName,
          actorName: p.recorderName,
          direction: "IN",
          amount: p.amount,
          status: "PENDING",
          paymentId: p.id,
          canConfirmPayment: true,
        });
      }
    });

    // 4. Internal pocket transfers
    (snap.transfers || []).forEach((tr) => {
      items.push({
        id: `trf_${tr.id}`,
        date: tr.date,
        kind: "transfer",
        dot: "#745bc7",
        title: `${tr.fromPocketName} → ${tr.toPocketName}${tr.note ? ` · ${tr.note}` : ""}`,
        categoryId: "",
        categoryName: "TRANSFER",
        pocketId: tr.fromPocketId,
        pocketName: tr.fromPocketName,
        actorName: tr.actorName,
        direction: "TRF",
        amount: tr.amount,
        status: "CONFIRMED",
      });
    });

    items.sort((a, b) => (b.date || "").localeCompare(a.date || ""));

    return items.filter((item) => {
      if (state.typeFilter !== "all" && item.kind !== state.typeFilter) return false;
      if (state.categoryFilter !== "all" && item.categoryId !== state.categoryFilter) return false;
      if (state.pocketFilter !== "all" && item.pocketId && item.pocketId !== state.pocketFilter) return false;
      if (state.searchQuery.trim() !== "") {
        const q = state.searchQuery.trim().toLowerCase();
        const hay = `${item.title} ${item.categoryName} ${item.actorName} ${item.pocketName}`.toLowerCase();
        if (!hay.includes(q)) return false;
      }
      return true;
    });
  }

  // ==========================================================================
  // Tab 2: CASHFLOW (1:1 SHIKAS Rhythm Adapted for Shared Kost Treasury)
  // ==========================================================================
  function renderCashflowView() {
    const tr = t();
    if (!state.snapshot) {
      return `
        <div class="view-stack">
          <div class="vn-frame">
            <div class="shikas-band-strip"><span class="shikas-band-title">${esc(tr.home.noKostTitle)}</span></div>
            <div style="background:#fff;padding:28px 20px;text-align:center;">
              <p style="margin:0 0 16px;font-size:13px;color:var(--shikas-muted);">${esc(tr.home.noKostDesc)}</p>
              <div style="display:flex;flex-wrap:wrap;justify-content:center;gap:10px;">
                <button type="button" class="vn-btn-band" data-open-modal="create-kost">+ ${esc(tr.home.createKost)}</button>
                <button type="button" class="vn-btn-action" data-open-modal="join-kost">▶ ${esc(tr.home.joinKost)}</button>
              </div>
            </div>
          </div>
        </div>`;
    }

    const snap = state.snapshot;
    const k = snap.kost;
    const s = snap.summary;
    const cycleDay = k.cycleStartDay || 1;
    const periodLabel = formatCycleLabel(snap.period, cycleDay);
    const outflowRatio = s.periodCashInflow > 0
      ? Math.min(100, Math.round((s.periodOperatingExpense / s.periodCashInflow) * 100))
      : (s.periodOperatingExpense > 0 ? 100 : 0);

    // Pending reimbursements
    const pendingReimbs = (snap.reimbursements || []).filter((r) => r.status === "OUTSTANDING" || r.status === "PARTIALLY_SETTLED");

    // Pockets strip
    const pockets = snap.pockets || [];

    // Filtered unified ledger
    const ledgerItems = buildUnifiedLedger(snap);

    // Dialogue
    const dialogueLines = buildDialogueLines(snap);
    const safeVnIdx = dialogueLines.length > 0 ? state.vnIndex % dialogueLines.length : 0;
    const moodColor = s.vesselMood === "calm" ? "#2276a8" : s.vesselMood === "drained" ? "#c837a5" : s.vesselMood === "balanced" ? "#745bc7" : "#5d5370";

    const hasActiveFilter = state.typeFilter !== "all" || state.categoryFilter !== "all" || state.pocketFilter !== "all" || state.searchQuery.trim() !== "";

    return `
      <div class="view-stack">
        ${renderSandboxBanner()}

        <!-- Compact Kost Context Bar -->
        <div class="vn-frame-subtle kost-context-bar">
          <div class="kost-context-left">
            <span class="kost-context-name">${esc(k.name)}</span>
            <span class="mini-badge">${esc(snap.actor?.role || "MEMBER")}</span>
            ${s.isAllClear ? `<span class="mini-badge is-emerald">★ ${esc(tr.cashflow.allClear)}</span>` : ""}
            <span class="kost-context-meta">${s.activeMembersCount} ${state.locale === "id" ? "penghuni" : "residents"} · ${s.hasCustomMemberDues ? `${esc(formatIdr(s.configuredMonthlyTarget || s.duesTarget))}/mo (Tiered)` : `${esc(formatIdr(k.monthlyDuesDefault))}/mo`}</span>
          </div>
          <div class="kost-context-actions">
            <a href="/assets/SHIKOST-Guide.pdf" download="SHIKOST-Panduan-Visual.pdf" class="tiny-action-btn" title="Download Visual User Guide (PDF)">↓ ${esc(tr.cashflow.guidePdf)}</a>
            <button type="button" class="tiny-action-btn is-emerald" data-copy-wa="1">${esc(tr.cashflow.waRecap)}</button>
            <button type="button" class="tiny-action-btn" data-open-modal="kost-manager">${esc(tr.cashflow.manageKost)}${s.pendingJoinRequestsCount > 0 ? ` (${s.pendingJoinRequestsCount})` : ""}</button>
          </div>
        </div>

        <!-- 1. INTERACTIVE STAGE: Kost Liquid Vessel (5) + RPG Status & Command Panel (7) -->
        <section class="hero-stage">
          <!-- Left: Live Liquid Vessel -->
          <div class="vn-frame vessel-frame">
            <div class="shikas-band-strip">
              <span class="shikas-band-title">KOST VESSEL // 雫</span>
              <span class="shikas-band-title" style="font-size:9.5px;">${esc(tr.mood[s.vesselMood] || "QUIET")}</span>
            </div>
            <div id="kost-vessel-container" class="vessel-canvas-wrap">
              <canvas id="kost-vessel-canvas"></canvas>
              <div class="vessel-overlay-top">
                <img src="/assets/shizuku-umbrella.png" alt="SHIZUKU" class="vessel-umbrella-float">
                <div class="vessel-readout">
                  <div class="vessel-pct">${s.duesRatio}%</div>
                  <div class="vessel-sub">${s.paidMembersCount}/${s.activeMembersCount} ${esc(tr.cashflow.paid)}</div>
                </div>
              </div>
            </div>
            <div class="vessel-footer">
              <span>${esc(tr.cashflow.vesselHint)}</span>
              <span>${esc(k.cashProvider || "CASH")}</span>
            </div>
          </div>

          <!-- Right: RPG Status & Command Panel -->
          <div class="vn-frame status-panel">
            <div class="shikas-band-strip">
              <span class="shikas-band-title">${esc(tr.cashflow.stageTitle)}</span>
              <div style="display:inline-flex;align-items:center;gap:6px;">
                <button type="button" class="band-icon-btn" data-shift-period="-1" aria-label="Previous cycle">
                  <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m15 18-6-6 6-6"/></svg>
                </button>
                <span class="font-mono" style="min-width:118px;text-align:center;font-size:10.5px;font-weight:600;letter-spacing:.1em;text-transform:uppercase;">${esc(periodLabel)}</span>
                <button type="button" class="band-icon-btn" data-shift-period="1" aria-label="Next cycle">
                  <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m9 18 6-6-6-6"/></svg>
                </button>
              </div>
            </div>

            <div class="status-body">
              <!-- Actual Cash Balance + Net After Reimburse -->
              <div class="balance-row">
                <div>
                  <p class="kpi-micro-label">${esc(tr.cashflow.actualBalance)}</p>
                  <div class="balance-hero ${s.actualBalance < 0 ? "is-negative" : ""}">${esc(money(s.actualBalance))}</div>
                </div>
                <div style="text-align:right;">
                  <p class="kpi-micro-label">${esc(tr.cashflow.netAvailable)}</p>
                  <div class="net-avail-val">${esc(money(s.netCashAvailableAfterReimb))}</div>
                </div>
              </div>

              <!-- 2 Notched 20-Segment Gauges -->
              <div class="rpg-gauges">
                <div>
                  <div class="rpg-gauge-head">
                    <span style="color:var(--shikas-rain);">${esc(tr.cashflow.duesCollected)}</span>
                    <span>${s.duesRatio}% · ${esc(money(s.duesCollected))}</span>
                  </div>
                  ${renderSegmentedBar(s.duesRatio, "reserve")}
                </div>
                <div>
                  <div class="rpg-gauge-head">
                    <span style="color:var(--shikas-magenta-text);">${esc(tr.cashflow.budgetOutflow)}</span>
                    <span>${outflowRatio}% · ${esc(money(s.periodOperatingExpense))}</span>
                  </div>
                  ${renderSegmentedBar(outflowRatio, "spent")}
                </div>
              </div>

              <!-- 3-Tile Interactive Filter Strip -->
              <div class="stat-strip-grid">
                <button type="button" class="stat-tile ${state.typeFilter === "dues" ? "is-active-rain" : ""}" data-filter-type="${state.typeFilter === "dues" ? "all" : "dues"}">
                  <span class="stat-tile-lbl"><span>${esc(tr.cashflow.duesIn)}</span>${state.typeFilter === "dues" ? '<span style="color:var(--shikas-rain);">▶</span>' : ""}</span>
                  <div class="stat-tile-val" style="color:var(--shikas-rain);">${esc(money(snap.report?.cashFlow?.contributionInflow || 0))}</div>
                </button>
                <button type="button" class="stat-tile ${state.typeFilter === "expense" ? "is-active-mag" : ""}" data-filter-type="${state.typeFilter === "expense" ? "all" : "expense"}">
                  <span class="stat-tile-lbl"><span>${esc(tr.cashflow.operatingExp)}</span>${state.typeFilter === "expense" ? '<span style="color:var(--shikas-magenta-text);">▶</span>' : ""}</span>
                  <div class="stat-tile-val" style="color:var(--shikas-magenta-text);">${esc(money(s.periodOperatingExpense))}</div>
                </button>
                <button type="button" class="stat-tile ${state.typeFilter === "reimburse" ? "is-active-amb" : ""}" data-filter-type="${state.typeFilter === "reimburse" ? "all" : "reimburse"}">
                  <span class="stat-tile-lbl">
                    <span>${esc(tr.cashflow.owedReimburse)}${s.outstandingReimbursementCount > 0 ? ` (${s.outstandingReimbursementCount})` : ""}</span>
                    ${state.typeFilter === "reimburse" ? '<span style="color:var(--shikas-amber);">▶</span>' : ""}
                  </span>
                  <div class="stat-tile-val" style="color:${s.outstandingReimbursement > 0 ? "var(--shikas-amber)" : "var(--shikas-muted)"};">${esc(money(s.outstandingReimbursement))}</div>
                </button>
              </div>

              <!-- 3 Clear Primary Command Buttons -->
              <div class="cmd-btn-grid">
                <button type="button" class="vn-btn-action is-rain" data-open-record="dues"><span>+</span><span>${esc(tr.cashflow.btnDues)}</span></button>
                <button type="button" class="vn-btn-band" data-open-record="expense"><span>-</span><span>${esc(tr.cashflow.btnExpense)}</span></button>
                <button type="button" class="vn-btn-action" data-open-record="split"><span>⇄</span><span>${esc(tr.cashflow.btnSplit)}</span></button>
              </div>
            </div>
          </div>
        </section>

        <!-- 2. RESIDENTS & DUES STRIP (1:1 SHIKAS PocketsStrip card grammar) -->
        <section class="vn-frame">
          <div class="shikas-band-strip">
            <span class="shikas-band-title">${esc(tr.cashflow.residentsTitle)}</span>
            <div style="display:flex;align-items:center;gap:8px;">
              <span class="font-mono" style="font-size:10px;font-weight:600;letter-spacing:.08em;">${s.paidMembersCount}/${s.activeMembersCount} ${esc(tr.cashflow.paid)}</span>
              ${canManageKost() ? `<button type="button" class="band-chip-btn" data-generate-dues="1">+ ${esc(tr.cashflow.generateDues)}</button>` : ""}
            </div>
          </div>
          <div class="strip-body">
            <div class="cards-grid-3 ${snap.activeMembers.length >= 3 ? "cols-3" : ""}">
              ${snap.activeMembers.map((m) => {
                const isPaid = m.periodStatus === "LUNAS";
                const isPart = m.periodStatus === "CICILAN";
                const accent = isPaid ? "#1f8f6b" : isPart ? "#2276a8" : "#d97706";
                const badgeCls = isPaid ? "is-emerald" : isPart ? "is-rain" : (m.periodStatus === "BELUM_BAYAR" ? "is-amber" : "is-muted");
                const badgeTxt = isPaid ? tr.cashflow.paid : isPart ? tr.cashflow.partial : (m.periodStatus === "BELUM_BAYAR" ? tr.cashflow.unpaid : tr.cashflow.noCharge);
                const pct = m.periodBilled > 0 ? Math.min(100, Math.round((m.periodPaid / m.periodBilled) * 100)) : 0;
                return `
                  <div class="strip-card">
                    <span class="strip-accent" style="background:${accent};"></span>
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;">
                      <div style="min-width:0;display:flex;align-items:center;gap:5px;flex-wrap:wrap;">
                        <span class="font-mono" style="font-size:12px;font-weight:700;text-transform:uppercase;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(m.displayName)}</span>
                        ${m.duesTierLabel ? `<span class="mini-badge is-muted">${esc(m.duesTierLabel)}</span>` : ""}
                        ${m.streak > 0 ? `<span class="mini-badge" title="Streak">✦${m.streak}</span>` : ""}
                      </div>
                      <span class="mini-badge ${badgeCls}">${esc(badgeTxt)}</span>
                    </div>
                    <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
                      <span class="font-mono" style="font-size:11.5px;color:var(--shikas-muted);">
                        <strong style="color:var(--shikas-ink);">${esc(money(m.periodPaid))}</strong> / ${esc(money(m.periodBilled))}
                      </span>
                      ${m.periodRemaining > 0 ? `<button type="button" class="tiny-action-btn is-emerald" data-quick-pay="${esc(m.id)}" data-quick-amt="${m.periodRemaining}">${esc(tr.cashflow.payNow)}</button>` : ""}
                    </div>
                    <div class="mini-progress-track">
                      <div class="mini-progress-fill" style="width:${pct}%;background:${accent};"></div>
                    </div>
                  </div>`;
              }).join("")}
            </div>
          </div>
        </section>

        <!-- 2B. POCKETS STRIP (Clean Multi-Pocket Balances, exact SHIKAS PocketsStrip) -->
        ${pockets.length > 0 ? `
          <section class="vn-frame">
            <div class="shikas-band-strip">
              <span class="shikas-band-title">${esc(tr.cashflow.pocketsTitle)}</span>
              ${canManageKost() ? `<button type="button" class="band-chip-btn" data-open-modal="manage-pockets">${esc(tr.cashflow.manage)}</button>` : ""}
            </div>
            <div class="strip-body">
              <div class="cards-grid-3 ${pockets.length >= 3 ? "cols-3" : ""}">
                ${pockets.map((pk) => {
                  const sel = state.pocketFilter === pk.id;
                  const isRes = pk.role === "RESERVE";
                  return `
                    <button type="button" class="strip-card ${sel ? "is-selected" : ""}" data-filter-pocket="${sel ? "all" : esc(pk.id)}">
                      <span class="strip-accent" style="background:${isRes ? "#745bc7" : "#2276a8"};"></span>
                      <div style="display:flex;align-items:center;justify-content:space-between;gap:6px;width:100%;">
                        <span class="font-mono" style="font-size:11px;font-weight:700;letter-spacing:.08em;text-transform:uppercase;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">
                          ${sel ? "▶ " : ""}${esc(pk.name)}${pk.isDefault ? " ★" : ""}
                        </span>
                        <span class="mini-badge ${isRes ? "" : "is-rain"}">${esc(pk.role)}</span>
                      </div>
                      <div class="font-mono" style="font-size:14.5px;font-weight:700;color:${pk.balance < 0 ? "var(--shikas-magenta-text)" : "var(--shikas-ink)"};">${esc(money(pk.balance))}</div>
                    </button>`;
                }).join("")}
              </div>
            </div>
          </section>` : ""}

        <!-- 2C. AUTO-HIDING PENDING REIMBURSE STRIP (1:1 SHIKAS ReimburseStrip) -->
        ${pendingReimbs.length > 0 ? `
          <section class="vn-frame">
            <div class="shikas-band-strip">
              <span class="shikas-band-title">${esc(tr.cashflow.reimburseTitle)}</span>
              <span class="font-mono" style="font-size:10px;font-weight:600;">${pendingReimbs.length} · ${esc(money(s.outstandingReimbursement))}</span>
            </div>
            <div class="strip-body">
              <div class="${pendingReimbs.length === 1 ? "" : "cards-grid-2"}">
                ${pendingReimbs.map((r) => {
                  const pct = r.totalAmount > 0 ? Math.round((r.settledAmount / r.totalAmount) * 100) : 0;
                  const isPart = r.status === "PARTIALLY_SETTLED";
                  return `
                    <div class="strip-card" style="background:#fdfbff;">
                      <span class="strip-accent" style="background:${isPart ? "#2276a8" : "#d97706"};"></span>
                      <div style="display:flex;align-items:flex-start;justify-content:space-between;gap:10px;">
                        <div style="min-width:0;">
                          <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">
                            <span class="mini-badge ${isPart ? "is-rain" : "is-amber"}">${esc(isPart ? tr.cashflow.partial : tr.cashflow.pendingTag)}</span>
                            <span class="mini-badge">${esc(r.beneficiaryName)}</span>
                            <span class="font-mono" style="font-size:10px;color:var(--shikas-muted);">${esc(formatShortDate(r.expenseDate))}</span>
                          </div>
                          <div style="margin-top:6px;font-size:13px;font-weight:600;">${esc(r.expenseTitle)}</div>
                          <div class="font-mono" style="margin-top:2px;font-size:10.5px;color:var(--shikas-muted);">
                            ${esc(r.categoryName)} · ${esc(money(r.settledAmount))} / ${esc(money(r.totalAmount))} · <strong style="color:var(--shikas-amber);">${esc(money(r.remainingAmount))}</strong>
                          </div>
                        </div>
                        <button type="button" class="vn-btn-band" style="padding:6px 12px;font-size:10px;flex-shrink:0;" data-open-settle="${esc(r.id)}">▶ ${esc(tr.cashflow.settleBtn)}</button>
                      </div>
                      <div class="mini-progress-track">
                        <div class="mini-progress-fill" style="width:${Math.max(pct, r.settledAmount > 0 ? 5 : 0)}%;background:${isPart ? "#2276a8" : "#745bc7"};"></div>
                      </div>
                    </div>`;
                }).join("")}
              </div>
            </div>
          </section>` : ""}

        <!-- 3. VISUAL NOVEL DIALOGUE BOX (1:1 SHIKAS VnDialogueBox) -->
        <div id="vn-dialogue-box" class="vn-dialogue" role="button" tabindex="0">
          <div class="vn-dialogue-inner">
            <div class="vn-portrait-col">
              <div class="vn-portrait-box">
                <img src="/assets/shizuku-umbrella.png" alt="SHIZUKU">
              </div>
              <span class="vn-mood-tag" style="color:${moodColor};">${esc(tr.mood[s.vesselMood] || "QUIET")}</span>
            </div>
            <div class="vn-text-col">
              <div class="vn-text-head">
                <div style="display:flex;align-items:center;gap:8px;">
                  <span class="vn-speaker">SHIZUKU</span>
                  <span class="font-mono" style="font-size:10px;color:var(--shikas-muted);">(雫)</span>
                </div>
                <span class="font-mono" style="font-size:10px;letter-spacing:.14em;color:var(--shikas-muted);">${pad2(safeVnIdx + 1)} / ${pad2(Math.max(1, dialogueLines.length))}</span>
              </div>
              <p id="vn-dialogue-text" class="vn-text-body" data-full-text="${esc(dialogueLines[safeVnIdx] || "")}">${esc(dialogueLines[safeVnIdx] || "")}</p>
              <div class="vn-text-foot">
                <span class="font-mono" style="font-size:9px;letter-spacing:.16em;color:rgba(93,83,112,.8);text-transform:uppercase;">${esc(tr.cashflow.vnHint)}</span>
                <span class="animate-vn-next font-mono" style="font-size:11px;font-weight:700;color:var(--shikas-magenta);">▼</span>
              </div>
            </div>
          </div>
        </div>

        <!-- 4. CLEAN COMPACT KOST LEDGER -->
        <section class="vn-frame">
          <div class="shikas-band-strip">
            <span class="shikas-band-title">${esc(tr.cashflow.ledgerTitle)}</span>
            <span class="font-mono" style="font-size:10px;letter-spacing:.14em;text-transform:uppercase;">${ledgerItems.length} ${esc(tr.cashflow.entries)}</span>
          </div>
          <div class="ledger-toolbar">
            <div class="filter-tab-group">
              ${[
                ["all", tr.cashflow.filterAll],
                ["dues", tr.cashflow.filterDues],
                ["expense", tr.cashflow.filterExpense],
                ["reimburse", tr.cashflow.filterReimburse],
                ["transfer", tr.cashflow.filterTransfer],
              ].map(([id, lbl]) => `
                <button type="button" class="filter-tab-btn ${state.typeFilter === id ? "is-active" : ""}" data-filter-type="${id}">${esc(lbl)}</button>
              `).join("")}
            </div>

            <div class="ledger-search-wrap">
              <select id="ledger-cat-filter" class="sharp-select sharp-input-sm" style="width:auto;min-width:130px;">
                <option value="all">${esc(tr.cashflow.allCategories)}</option>
                ${(snap.categories || []).map((c) => `<option value="${esc(c.id)}" ${state.categoryFilter === c.id ? "selected" : ""}>${esc(c.name)}</option>`).join("")}
              </select>
              <input type="search" id="ledger-search-input" class="sharp-input sharp-input-sm" style="width:160px;" placeholder="${esc(tr.cashflow.searchPlaceholder)}" value="${esc(state.searchQuery)}">
              ${hasActiveFilter ? `<button type="button" class="tiny-action-btn" data-reset-filters="1">${esc(tr.cashflow.resetFilters)}</button>` : ""}
            </div>
          </div>

          <div class="ledger-list">
            ${ledgerItems.length === 0 ? `
              <div class="empty-state">
                <div class="empty-state-title">${esc(tr.cashflow.emptyTitle)}</div>
                <div class="empty-state-desc">${esc(tr.cashflow.emptyDesc)}</div>
              </div>` : ledgerItems.map((it) => {
                const isVoided = it.status === "REJECTED";
                const amtColor = it.direction === "IN" ? "var(--shikas-rain)" : it.direction === "OUT" ? "var(--shikas-magenta-text)" : it.direction === "ADV" ? "var(--shikas-amber)" : "var(--shikas-iris)";
                const amtPrefix = it.direction === "IN" ? "+" : it.direction === "OUT" ? "-" : "";
                return `
                  <div class="ledger-row ${isVoided ? "is-voided" : ""}">
                    <div class="ledger-row-left">
                      <span class="ledger-dot" style="background:${esc(it.dot)};"></span>
                      <div style="min-width:0;">
                        <div class="ledger-title" style="${isVoided ? "text-decoration:line-through;" : ""}">${esc(it.title)}</div>
                        <div class="ledger-meta">
                          <span>${esc(formatShortDate(it.date))}</span>
                          <span>·</span>
                          <span>${esc(it.categoryName)}</span>
                          <span>·</span>
                          <span>${esc(it.pocketName)}</span>
                          <span>·</span>
                          <span>${esc(it.actorName)}</span>
                          ${it.status === "PENDING" ? `<span class="mini-badge is-amber">${esc(tr.cashflow.pendingTag)}</span>` : ""}
                          ${isVoided ? `<span class="mini-badge is-magenta">${esc(tr.cashflow.voidedTag)}</span>` : ""}
                        </div>
                      </div>
                    </div>
                    <div class="ledger-row-right">
                      <div class="ledger-amount" style="color:${amtColor};">${amtPrefix}${esc(money(it.amount))}</div>
                      <div class="ledger-inline-actions">
                        ${it.canConfirmPayment && canManageKost() ? `<button type="button" class="tiny-action-btn is-emerald" data-confirm-payment="${esc(it.paymentId)}">${esc(tr.cashflow.confirmBtn)}</button>` : ""}
                        ${it.canConfirmExpense && canManageKost() ? `<button type="button" class="tiny-action-btn is-emerald" data-confirm-expense="${esc(it.expenseId)}">${esc(tr.cashflow.confirmBtn)}</button>` : ""}
                        ${it.reimbursementId && (it.reimbursementStatus === "OUTSTANDING" || it.reimbursementStatus === "PARTIALLY_SETTLED") ? `<button type="button" class="tiny-action-btn" data-open-settle="${esc(it.reimbursementId)}">${esc(tr.cashflow.settleBtn)}</button>` : ""}
                        ${it.canVoid ? `<button type="button" class="tiny-action-btn is-danger" data-open-void="${esc(it.expenseId)}" data-void-title="${esc(it.title)}">${esc(tr.cashflow.voidBtn)}</button>` : ""}
                      </div>
                    </div>
                  </div>`;
              }).join("")}
          </div>
        </section>
      </div>`;
  }

  // ==========================================================================
  // Pure-SVG Multi-Month Cashflow Trend Chart (Zero external charting libs)
  // ==========================================================================
  function renderTrendSvg(series, cycleDay) {
    const pts = (series || []).slice(-state.analyticsRange);
    if (pts.length === 0) {
      return `<div class="empty-state"><div class="empty-state-desc">No trend data yet.</div></div>`;
    }
    const W = 500, H = 200, padL = 44, padR = 16, padT = 18, padB = 34;
    const plotW = W - padL - padR;
    const plotH = H - padT - padB;
    const maxVal = Math.max(100000, ...pts.map((p) => Math.max(p.duesInflow || 0, p.operatingExpense || 0, Math.abs(p.closingBalance || 0))));
    const stepX = plotW / pts.length;
    const barW = Math.min(22, Math.max(8, stepX * 0.24));

    const yOf = (v) => padT + plotH - (Math.max(0, v) / maxVal) * plotH;

    let gridSvg = "";
    [0, 0.5, 1].forEach((frac) => {
      const y = padT + plotH - frac * plotH;
      gridSvg += `<line x1="${padL}" y1="${y}" x2="${W - padR}" y2="${y}" stroke="rgba(116,91,199,0.16)" stroke-dasharray="3 3"/>`;
      gridSvg += `<text x="${padL - 6}" y="${y + 3}" text-anchor="end" font-family="JetBrains Mono,monospace" font-size="9" fill="#5d5370">${esc(formatCompact(maxVal * frac))}</text>`;
    });

    let barsSvg = "";
    const lineCoords = [];
    pts.forEach((p, idx) => {
      const cx = padL + stepX * idx + stepX / 2;
      const inH = ((p.duesInflow || 0) / maxVal) * plotH;
      const expH = ((p.operatingExpense || 0) / maxVal) * plotH;
      barsSvg += `<rect x="${cx - barW - 2}" y="${padT + plotH - inH}" width="${barW}" height="${Math.max(1, inH)}" fill="#2276a8" fill-opacity="0.82"/>`;
      barsSvg += `<rect x="${cx + 2}" y="${padT + plotH - expH}" width="${barW}" height="${Math.max(1, expH)}" fill="#d749d5" fill-opacity="0.8"/>`;
      const ly = yOf(Math.max(0, p.closingBalance || 0));
      lineCoords.push(`${cx},${ly}`);
      barsSvg += `<text x="${cx}" y="${H - 12}" text-anchor="middle" font-family="JetBrains Mono,monospace" font-size="9" fill="#5d5370">${esc(formatCycleLabel(p.period, cycleDay, true))}</text>`;
    });

    const poly = lineCoords.length > 1
      ? `<polyline fill="none" stroke="#745bc7" stroke-width="2" points="${lineCoords.join(" ")}"/>`
      : "";
    const dots = lineCoords.map((pt) => {
      const [x, y] = pt.split(",");
      return `<rect x="${Number(x) - 3}" y="${Number(y) - 3}" width="6" height="6" fill="#ffffff" stroke="#745bc7" stroke-width="2"/>`;
    }).join("");

    return `
      <div class="svg-chart-wrap">
        <svg viewBox="0 0 ${W} ${H}" style="width:100%;height:auto;display:block;" role="img" aria-label="Cashflow trend chart">
          ${gridSvg}
          ${barsSvg}
          ${poly}
          ${dots}
        </svg>
      </div>
      <div class="font-mono" style="margin-top:8px;display:flex;flex-wrap:wrap;gap:14px;font-size:10px;color:var(--shikas-muted);">
        <span style="display:inline-flex;align-items:center;gap:5px;"><span style="width:10px;height:10px;background:#2276a8;display:inline-block;"></span>${esc(t().cashflow.duesIn)}</span>
        <span style="display:inline-flex;align-items:center;gap:5px;"><span style="width:10px;height:10px;background:#d749d5;display:inline-block;"></span>${esc(t().cashflow.operatingExp)}</span>
        <span style="display:inline-flex;align-items:center;gap:5px;"><span style="width:10px;height:3px;background:#745bc7;display:inline-block;"></span>${esc(t().analytics.closing)}</span>
      </div>`;
  }

  // ==========================================================================
  // Tab 3: ANALYTICS (Statement Equation · Trend · Breakdown · Budgets · Reconcile)
  // ==========================================================================
  function renderAnalyticsView() {
    const tr = t();
    if (!state.snapshot) return renderCashflowView();

    const snap = state.snapshot;
    const k = snap.kost;
    const cf = snap.report?.cashFlow || {};
    const op = snap.report?.operatingExpenses || {};
    const bdg = snap.budget || { categories: [] };
    const cycleDay = k.cycleStartDay || 1;
    const periodLabel = formatCycleLabel(snap.period, cycleDay);
    const breakdown = op.categoryBreakdown || [];

    return `
      <div class="view-stack">
        ${renderSandboxBanner()}

        <!-- Period & Export Control Frame -->
        <section class="vn-frame">
          <div class="shikas-band-strip">
            <span class="shikas-band-title">${esc(tr.analytics.title)}</span>
            <div style="display:flex;flex-wrap:wrap;align-items:center;gap:8px;">
              <div style="display:inline-flex;align-items:center;gap:5px;">
                <button type="button" class="band-icon-btn" data-shift-period="-1" aria-label="Previous cycle">
                  <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m15 18-6-6 6-6"/></svg>
                </button>
                <span class="font-mono" style="min-width:112px;text-align:center;font-size:10.5px;font-weight:600;">${esc(periodLabel)}</span>
                <button type="button" class="band-icon-btn" data-shift-period="1" aria-label="Next cycle">
                  <svg viewBox="0 0 24 24" width="14" height="14" fill="none" stroke="currentColor" stroke-width="2.2"><path d="m9 18 6-6-6-6"/></svg>
                </button>
              </div>
              <button type="button" class="band-chip-btn" data-copy-wa="1">${esc(tr.cashflow.waRecap)}</button>
              <button type="button" class="band-chip-btn" data-export-csv="cash-ledger">CSV</button>
            </div>
          </div>

          <div class="strip-body">
            <div class="equation-grid">
              <div class="eq-card">
                <p class="kpi-micro-label">${esc(tr.analytics.opening)}</p>
                <div class="eq-val">${esc(money(cf.openingBalance || 0))}</div>
              </div>
              <div class="eq-card">
                <p class="kpi-micro-label">${esc(tr.analytics.cashIn)}</p>
                <div class="eq-val" style="color:var(--shikas-rain);">+${esc(money(cf.totalCashInflow || 0))}</div>
              </div>
              <div class="eq-card">
                <p class="kpi-micro-label">${esc(tr.analytics.cashOut)}</p>
                <div class="eq-val" style="color:var(--shikas-magenta-text);">-${esc(money(cf.totalCashOutflow || 0))}</div>
              </div>
              <div class="eq-card" style="border-color:var(--shikas-iris);background:#f7f2ff;">
                <p class="kpi-micro-label">${esc(tr.analytics.closing)}</p>
                <div class="eq-val" style="color:var(--shikas-iris);">${esc(money(cf.closingBalance || 0))}</div>
              </div>
            </div>

            <div style="margin-top:12px;display:flex;flex-wrap:wrap;justify-content:space-between;gap:8px;border-top:1px solid rgba(116,91,199,.16);padding-top:10px;font-family:var(--font-mono);font-size:11px;color:var(--shikas-muted);">
              <span>${esc(tr.analytics.operatingNote)}: <strong style="color:var(--shikas-ink);">${esc(money(op.total || 0))}</strong></span>
              <span>${esc(tr.analytics.outstandingNote)}: <strong style="color:var(--shikas-amber);">${esc(money(snap.summary.outstandingReimbursement))}</strong></span>
            </div>
          </div>
        </section>

        <!-- Trend Chart + Category Breakdown -->
        <section class="analytics-split">
          <div class="vn-frame">
            <div class="shikas-band-strip">
              <span class="shikas-band-title">${esc(tr.analytics.trendTitle)}</span>
              <div style="display:inline-flex;gap:4px;">
                ${[1, 3, 6].map((n) => `
                  <button type="button" class="band-chip-btn" style="${state.analyticsRange === n ? "background:#fff;color:#745bc7;" : ""}" data-range="${n}">${n}M</button>
                `).join("")}
              </div>
            </div>
            <div class="strip-body">
              ${renderTrendSvg(snap.series || [], cycleDay)}
            </div>
          </div>

          <div class="vn-frame">
            <div class="shikas-band-strip">
              <span class="shikas-band-title">${esc(tr.analytics.breakdownTitle)}</span>
              ${canManageKost() ? `<button type="button" class="band-chip-btn" data-open-modal="manage-categories">${esc(tr.cashflow.manage)}</button>` : ""}
            </div>
            <div class="strip-body">
              ${breakdown.length === 0 ? `<div class="empty-state" style="padding:24px 10px;"><div class="empty-state-desc">No expenses in this cycle yet.</div></div>` : breakdown.map((b) => `
                <div style="margin-bottom:12px;">
                  <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;font-size:12.5px;">
                    <span style="display:inline-flex;align-items:center;gap:7px;font-weight:600;">
                      <span style="width:9px;height:9px;background:${esc(b.color || "#745bc7")};display:inline-block;"></span>
                      ${esc(b.categoryName)}
                    </span>
                    <span class="font-mono" style="font-size:11.5px;font-weight:700;">${esc(money(b.amount))} <span style="color:var(--shikas-muted);font-weight:400;">(${b.percentage}%)</span></span>
                  </div>
                  <div class="mini-progress-track" style="margin-top:5px;">
                    <div class="mini-progress-fill" style="width:${Math.min(100, b.percentage)}%;background:${esc(b.color || "#745bc7")};"></div>
                  </div>
                </div>`).join("")}
            </div>
          </div>
        </section>

        <!-- Monthly Budget Liquid Bars -->
        <section class="vn-frame">
          <div class="shikas-band-strip">
            <span class="shikas-band-title">${esc(tr.analytics.budgetsTitle)}</span>
            <div style="display:flex;align-items:center;gap:8px;">
              <span class="font-mono" style="font-size:10px;">${esc(money(bdg.totalRealized || 0))} / ${esc(money(bdg.totalBudget || 0))}</span>
              ${canManageKost() ? `<button type="button" class="band-chip-btn" data-open-modal="edit-budgets">${esc(tr.analytics.editBudgets)}</button>` : ""}
            </div>
          </div>
          <div class="strip-body">
            ${(bdg.categories || []).length === 0 ? `<div class="empty-state" style="padding:20px;"><div class="empty-state-desc">${esc(tr.analytics.noBudgets)}</div></div>` : bdg.categories.map((c) => {
              const barColor = c.isOverBudget ? "#c837a5" : c.percentUsed >= 80 ? "#d97706" : (c.color || "#2276a8");
              return `
                <div class="budget-row">
                  <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;">
                    <span style="display:inline-flex;align-items:center;gap:7px;font-size:13px;font-weight:600;">
                      <span style="width:9px;height:9px;background:${esc(c.color || "#745bc7")};display:inline-block;"></span>
                      ${esc(c.name)}
                      ${c.isOverBudget ? `<span class="mini-badge is-magenta">OVER</span>` : ""}
                    </span>
                    <span class="font-mono" style="font-size:11.5px;">
                      <strong>${esc(money(c.realizedAmount))}</strong> / ${c.budgetAmount > 0 ? esc(money(c.budgetAmount)) : "—"}
                    </span>
                  </div>
                  <div class="mini-progress-track" style="margin-top:6px;">
                    <div class="mini-progress-fill" style="width:${Math.min(100, c.percentUsed || 0)}%;background:${barColor};"></div>
                  </div>
                </div>`;
            }).join("")}
          </div>
        </section>

        <!-- Balance Reconciliation -->
        <section class="vn-frame">
          <div class="shikas-band-strip">
            <span class="shikas-band-title">${esc(tr.analytics.reconcileTitle)}</span>
            <span class="font-mono" style="font-size:10px;">LEDGER: ${esc(money(snap.summary.actualBalance))}</span>
          </div>
          <div class="strip-body">
            <p style="margin:0 0 12px;font-size:12px;color:var(--shikas-muted);">${esc(tr.analytics.reconcileDesc)}</p>
            <form id="reconcile-form" style="display:flex;flex-wrap:wrap;gap:10px;align-items:flex-end;">
              <div style="flex:1 1 220px;">
                <label class="field-label" for="reconcile-input">${esc(tr.analytics.reportedLabel)}</label>
                <input type="number" step="1" min="0" id="reconcile-input" class="sharp-input" placeholder="${snap.summary.actualBalance}" required>
              </div>
              <button type="submit" class="vn-btn-action">${esc(tr.analytics.checkBtn)}</button>
              ${canManageKost() ? `<button type="button" class="vn-btn-action" data-open-modal="adjustment">${esc(tr.analytics.adjustBtn)}</button>` : ""}
            </form>
            ${state.reconcileResult ? `
              <div style="margin-top:12px;border:1px solid ${state.reconcileResult.discrepancy === 0 ? "#1f8f6b" : "#d97706"};background:${state.reconcileResult.discrepancy === 0 ? "rgba(31,143,107,.08)" : "rgba(217,119,6,.08)"};padding:10px 12px;font-family:var(--font-mono);font-size:11.5px;">
                <strong>${state.reconcileResult.discrepancy === 0 ? esc(tr.analytics.matched) : state.reconcileResult.discrepancy > 0 ? esc(tr.analytics.surplus) : esc(tr.analytics.deficit)}</strong>
                (${esc(formatIdr(state.reconcileResult.discrepancy, true))}) — ${esc(state.reconcileResult.summary)}
              </div>` : ""}
          </div>
        </section>
      </div>`;
  }

  // ==========================================================================
  // Main View Renderer + Vessel Mount + Typewriter
  // ==========================================================================
  function startTypewriter() {
    if (state.vnTimer) { clearInterval(state.vnTimer); state.vnTimer = null; }
    const el = document.getElementById("vn-dialogue-text");
    if (!el) return;
    const full = el.getAttribute("data-full-text") || "";
    const reduced = window.matchMedia && window.matchMedia("(prefers-reduced-motion: reduce)").matches;
    if (reduced || full.length === 0) { el.textContent = full; return; }
    let idx = 0;
    el.textContent = "";
    state.vnTimer = setInterval(() => {
      idx += 3;
      if (idx >= full.length) {
        el.textContent = full;
        clearInterval(state.vnTimer);
        state.vnTimer = null;
      } else {
        el.textContent = full.slice(0, idx);
      }
    }, 18);
  }

  function mountVessel() {
    if (state.vessel && typeof state.vessel.destroy === "function") {
      state.vessel.destroy();
    }
    const VesselCtor = window.KostLiquidVessel || window.ShikostLiquidVesselClass;
    const wrap = document.getElementById("kost-vessel-container");
    const canvas = document.getElementById("kost-vessel-canvas");
    if (!wrap || !canvas || !VesselCtor || !state.snapshot) {
      state.vessel = null;
      return;
    }
    state.vessel = new VesselCtor(wrap, canvas);
    const s = state.snapshot.summary;
    state.vessel.setState({
      ratio: s.duesRatio,
      mood: s.vesselMood,
      isDeficit: s.actualBalance < 0 || s.actualBalance < s.outstandingReimbursement,
    });
  }

  function renderMain() {
    const main = document.getElementById("main-canvas");
    if (!main) return;
    if (state.activeTab === "home") {
      main.innerHTML = renderHomeView();
    } else if (state.activeTab === "cashflow") {
      main.innerHTML = renderCashflowView();
      mountVessel();
      startTypewriter();
    } else {
      main.innerHTML = renderAnalyticsView();
    }
  }

  function renderAll() {
    renderChrome();
    renderMain();
    syncAuthModalLabels();
    if (!document.getElementById("account-drawer-backdrop").classList.contains("hidden")) {
      renderAccountDrawer();
    }
  }

  // ==========================================================================
  // 1:1 SHIKAS AuthModal Controller
  // ==========================================================================
  function syncAuthModalLabels() {
    const tr = t().auth;
    const isReg = state.authMode === "register";
    const setTxt = (id, v) => { const e = document.getElementById(id); if (e) e.textContent = v; };
    setTxt("auth-band-title", tr.title);
    setTxt("auth-band-mode", isReg ? tr.registerTab : tr.signInTab);
    setTxt("auth-heading", isReg ? tr.registerHeading : tr.signInHeading);
    setTxt("auth-subtitle", tr.subtitle);
    setTxt("auth-tab-signin", tr.signInTab);
    setTxt("auth-tab-register", tr.registerTab);
    setTxt("auth-google-label", tr.continueWithGoogle);
    setTxt("auth-or-email", tr.orWithEmail);
    setTxt("auth-name-label", tr.nameLabel);
    setTxt("auth-email-label", tr.emailLabel);
    setTxt("auth-password-label", tr.passwordLabel);
    setTxt("auth-submit-label", isReg ? tr.submitRegister : tr.submitSignIn);
    setTxt("auth-switch-text", isReg ? tr.switchToSignIn : tr.switchToRegister);
    setTxt("auth-switch-btn", isReg ? tr.signInTab : tr.registerTab);

    document.getElementById("auth-name-group")?.classList.toggle("hidden", !isReg);
    document.getElementById("auth-tab-signin")?.classList.toggle("is-active", !isReg);
    document.getElementById("auth-tab-register")?.classList.toggle("is-active", isReg);
    document.getElementById("auth-tab-signin")?.setAttribute("aria-selected", String(!isReg));
    document.getElementById("auth-tab-register")?.setAttribute("aria-selected", String(isReg));

    const pwInput = document.getElementById("auth-password-input");
    if (pwInput) {
      pwInput.type = state.showPassword ? "text" : "password";
      pwInput.autocomplete = isReg ? "new-password" : "current-password";
      pwInput.placeholder = tr.passwordPlaceholder;
    }
    const emailInput = document.getElementById("auth-email-input");
    if (emailInput) emailInput.placeholder = tr.emailPlaceholder;
    const nameInput = document.getElementById("auth-name-input");
    if (nameInput) nameInput.placeholder = tr.namePlaceholder;

    document.getElementById("auth-eye-open")?.classList.toggle("hidden", state.showPassword);
    document.getElementById("auth-eye-off")?.classList.toggle("hidden", !state.showPassword);
  }

  function openAuthModal(mode = "signin", errMsg = "") {
    state.authMode = mode === "register" ? "register" : "signin";
    state.showPassword = false;
    closeAccountDrawer();
    syncAuthModalLabels();
    const errBox = document.getElementById("auth-error-box");
    if (errBox) {
      if (errMsg) { errBox.textContent = `! ${errMsg}`; errBox.classList.remove("hidden"); }
      else { errBox.textContent = ""; errBox.classList.add("hidden"); }
    }
    const pw = document.getElementById("auth-password-input");
    if (pw) pw.value = "";
    const bd = document.getElementById("auth-modal-backdrop");
    bd.classList.remove("hidden");
    bd.setAttribute("aria-hidden", "false");
    setTimeout(() => document.getElementById("auth-email-input")?.focus(), 40);
  }

  function closeAuthModal() {
    const bd = document.getElementById("auth-modal-backdrop");
    bd.classList.add("hidden");
    bd.setAttribute("aria-hidden", "true");
  }

  // ==========================================================================
  // 1:1 SHIKAS Right Slide-Over AccountPanel
  // ==========================================================================
  function renderAccountDrawer() {
    const tr = t().account;
    const drawer = document.getElementById("account-drawer");
    if (!drawer) return;
    const cycleDay = activeKost()?.cycleStartDay || 1;

    drawer.innerHTML = `
      <div class="shikas-band-strip" style="flex-shrink:0;padding:12px 16px;">
        <span class="shikas-band-title">${esc(tr.title)}</span>
        <button type="button" class="band-chip-btn" data-close-account="1">
          <span>ESC</span>
          <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M18 6L6 18"/><path d="M6 6l12 12"/></svg>
        </button>
      </div>
      <div class="account-drawer-body">
        <!-- 1. SHIZUKU ID Identity -->
        <section class="drawer-card">
          <div class="drawer-identity-top">
            <div class="drawer-avatar-box">
              <img src="/assets/shizuku-umbrella.png" alt="SHIZUKU">
            </div>
            <div style="min-width:0;flex:1;">
              <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">
                <strong style="font-size:14px;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${esc(state.user ? state.user.displayName : tr.guestName)}</strong>
                <span class="mini-badge ${state.user ? "is-emerald" : "is-muted"}">${esc(state.user ? tr.cloudBadge : tr.sandboxBadge)}</span>
              </div>
              <p class="font-mono" style="margin:3px 0 0;font-size:11px;color:var(--shikas-muted);overflow:hidden;text-overflow:ellipsis;">${esc(state.user ? state.user.email : tr.guestDesc)}</p>
            </div>
          </div>
          <div style="padding:12px 16px;border-top:1px solid rgba(116,91,199,.15);">
            ${state.user ? `
              <button type="button" class="vn-btn-action" style="width:100%;" data-sign-out="1">${esc(tr.signOut)}</button>
            ` : `
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;">
                <button type="button" class="vn-btn-band" data-open-auth="signin">▶ ${esc(t().auth.signInTab)}</button>
                <button type="button" class="vn-btn-action" data-open-auth="register">${esc(t().auth.registerTab)}</button>
              </div>`}
          </div>
        </section>

        <!-- 2. Kost Rooms Switcher -->
        <section>
          <h3 class="drawer-section-title">${esc(tr.kostsTitle)}</h3>
          <div class="drawer-card">
            ${isSandbox() ? `
              <div class="drawer-row" style="background:rgba(245,239,254,.7);">
                <div style="min-width:0;">
                  <div class="font-mono" style="font-size:12px;font-weight:700;">▶ ${esc(activeKost()?.name || "Sandbox Kost")}</div>
                  <div class="font-mono" style="font-size:10.5px;color:var(--shikas-muted);">${esc(money(state.snapshot?.summary?.actualBalance || 0))}</div>
                </div>
                <button type="button" class="tiny-action-btn" data-open-modal="kost-manager">${esc(t().cashflow.manage)}</button>
              </div>
            ` : `
              ${state.kosts.map((k) => {
                const isAct = activeKost()?.id === k.id;
                return `
                  <button type="button" class="drawer-row-btn ${isAct ? "is-active" : ""}" data-switch-kost="${esc(k.id)}">
                    <div style="min-width:0;">
                      <div class="font-mono" style="font-size:12px;font-weight:700;overflow:hidden;text-overflow:ellipsis;white-space:nowrap;">${isAct ? "▶ " : ""}${esc(k.name)}</div>
                      <div class="font-mono" style="font-size:10px;color:var(--shikas-muted);">${esc(k.myRole)} · ${k.activeMemberCount} · ${esc(money(k.actualBalance))}</div>
                    </div>
                    ${isAct ? `<span class="mini-badge">ACTIVE</span>` : ""}
                  </button>`;
              }).join("")}
              <div style="display:grid;grid-template-columns:1fr 1fr;gap:8px;padding:10px 14px;border-top:1px solid rgba(116,91,199,.14);">
                <button type="button" class="tiny-action-btn" style="padding:6px;" data-open-modal="create-kost">+ ${esc(t().home.createKost)}</button>
                <button type="button" class="tiny-action-btn" style="padding:6px;" data-open-modal="join-kost">▶ ${esc(t().home.joinKost)}</button>
              </div>`}
          </div>
        </section>

        <!-- 3. SHIZUKU Ecosystem -->
        <section>
          <h3 class="drawer-section-title">${esc(tr.ecosystemTitle)}</h3>
          <div class="drawer-card">
            <div class="drawer-row" style="background:rgba(245,239,254,.7);">
              <div>
                <div class="font-mono" style="font-size:12px;font-weight:700;">▶ SHIKOST (雫)</div>
                <div style="font-size:11px;color:var(--shikas-muted);">${esc(tr.shikostDesc)}</div>
              </div>
              <span class="mini-badge" style="background:var(--shikas-iris);color:#fff;">ACTIVE</span>
            </div>
            <a href="${esc(BOOT.urls?.shikas || "https://shikas.sitezet.com")}" target="_blank" rel="noreferrer" class="drawer-row-btn">
              <div>
                <div class="font-mono" style="font-size:12px;font-weight:600;">SHIKAS (雫)</div>
                <div style="font-size:11px;color:var(--shikas-muted);">${esc(tr.shikasDesc)}</div>
              </div>
              <span style="color:var(--shikas-iris);">↗</span>
            </a>
            <a href="${esc(BOOT.urls?.shizukuAccount || BOOT.urls?.shizukuHub || "#")}" target="_blank" rel="noreferrer" class="drawer-row-btn">
              <div>
                <div class="font-mono" style="font-size:12px;font-weight:600;">SHIZUKU (雫) HUB</div>
                <div style="font-size:11px;color:var(--shikas-muted);">${esc(tr.shizukuHubDesc)}</div>
              </div>
              <span style="color:var(--shikas-iris);">↗</span>
            </a>
          </div>
          <p class="font-mono" style="margin:6px 0 0;font-size:10px;color:var(--shikas-muted);">${esc(tr.upcomingApp)}</p>
        </section>

        <!-- 4. Preferences (Exact SHIKAS RpgToggle controls) -->
        <section>
          <h3 class="drawer-section-title">${esc(tr.preferencesTitle)}</h3>
          <div class="drawer-card">
            <div class="drawer-row">
              <div>
                <div style="font-size:12px;font-weight:600;">${esc(tr.privacyLabel)}</div>
                <div style="font-size:11px;color:var(--shikas-muted);">${esc(tr.privacyDesc)}</div>
              </div>
              <button type="button" role="switch" aria-checked="${state.prefs.privacyMode}" class="rpg-toggle" data-toggle-pref="privacyMode">
                <span class="tog-on">ON</span><span class="tog-off">OFF</span>
              </button>
            </div>
            <div class="drawer-row">
              <div>
                <div style="font-size:12px;font-weight:600;">${esc(tr.rainLabel)}</div>
                <div style="font-size:11px;color:var(--shikas-muted);">${esc(tr.rainDesc)}</div>
              </div>
              <button type="button" role="switch" aria-checked="${state.prefs.rainEnabled}" class="rpg-toggle" data-toggle-pref="rainEnabled">
                <span class="tog-on">ON</span><span class="tog-off">OFF</span>
              </button>
            </div>
            ${activeKost() && canManageKost() ? `
              <div class="drawer-row" style="flex-direction:column;align-items:stretch;gap:8px;">
                <div>
                  <div style="font-size:12px;font-weight:600;">${esc(tr.cycleLabel)}</div>
                  <div style="font-size:11px;color:var(--shikas-muted);">${esc(tr.cycleDesc)}</div>
                </div>
                <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
                  <div style="display:inline-flex;border:1px solid var(--shikas-iris);">
                    <button type="button" class="tiny-action-btn" style="border:none;${cycleDay === 1 ? "background:var(--shikas-iris);color:#fff;" : ""}" data-set-cycle="1">DAY 1</button>
                    <button type="button" class="tiny-action-btn" style="border:none;border-left:1px solid var(--shikas-iris);${cycleDay === 25 ? "background:var(--shikas-iris);color:#fff;" : ""}" data-set-cycle="25">DAY 25</button>
                  </div>
                  <div style="display:inline-flex;align-items:center;border:1px solid var(--shikas-iris);">
                    <button type="button" class="tiny-action-btn" style="border:none;" data-set-cycle="${Math.max(1, cycleDay - 1)}">-</button>
                    <span class="font-mono" style="padding:0 10px;font-size:11px;font-weight:700;">${cycleDay}</span>
                    <button type="button" class="tiny-action-btn" style="border:none;" data-set-cycle="${Math.min(28, cycleDay + 1)}">+</button>
                  </div>
                </div>
              </div>
              <button type="button" class="drawer-row-btn" data-open-modal="manage-categories">
                <span style="font-size:12px;font-weight:600;">${esc(tr.categoriesBtn)}</span>
                <span class="font-mono" style="font-size:10px;color:var(--shikas-iris);">▶</span>
              </button>
              <button type="button" class="drawer-row-btn" data-open-modal="manage-pockets">
                <span style="font-size:12px;font-weight:600;">${esc(tr.pocketsBtn)}</span>
                <span class="font-mono" style="font-size:10px;color:var(--shikas-iris);">▶</span>
              </button>` : ""}
          </div>
        </section>

        <!-- 5. Export, Recap & Visual Guide -->
        <section>
          <h3 class="drawer-section-title">${esc(tr.exportTitle)}</h3>
          <div class="drawer-card">
            <a href="/assets/SHIKOST-Guide.pdf" download="SHIKOST-Panduan-Visual.pdf" class="drawer-row-btn">
              <span style="font-size:12px;font-weight:600;">${esc(tr.guidePdfBtn)}</span>
              <span class="mini-badge is-rain">PDF ↓</span>
            </a>
            ${state.snapshot ? `
              <button type="button" class="drawer-row-btn" data-copy-wa="1">
                <span style="font-size:12px;font-weight:600;">${esc(tr.copyWaBtn)}</span>
                <span class="mini-badge is-emerald">WA</span>
              </button>
              <button type="button" class="drawer-row-btn" data-export-csv="cash-ledger">
                <span style="font-size:12px;">${esc(tr.exportCashCsv)}</span>
                <span class="font-mono" style="font-size:10px;color:var(--shikas-iris);">CSV</span>
              </button>
              <button type="button" class="drawer-row-btn" data-export-csv="expenses">
                <span style="font-size:12px;">${esc(tr.exportExpCsv)}</span>
                <span class="font-mono" style="font-size:10px;color:var(--shikas-iris);">CSV</span>
              </button>
              <button type="button" class="drawer-row-btn" data-export-csv="contributions">
                <span style="font-size:12px;">${esc(tr.exportDuesCsv)}</span>
                <span class="font-mono" style="font-size:10px;color:var(--shikas-iris);">CSV</span>
              </button>
              ${isSandbox() ? `
                <button type="button" class="drawer-row-btn" data-reset-sandbox="1">
                  <span style="font-size:12px;color:var(--shikas-magenta-text);font-weight:600;">${esc(tr.resetSandbox)}</span>
                  <span style="color:var(--shikas-magenta-text);">↺</span>
                </button>` : ""}` : ""}
          </div>
        </section>
      </div>`;
  }

  function openAccountDrawer() {
    renderAccountDrawer();
    const bd = document.getElementById("account-drawer-backdrop");
    bd.classList.remove("hidden");
    bd.setAttribute("aria-hidden", "false");
  }

  function closeAccountDrawer() {
    const bd = document.getElementById("account-drawer-backdrop");
    bd.classList.add("hidden");
    bd.setAttribute("aria-hidden", "true");
  }

  // ==========================================================================
  // Dynamic App Modals (Record · Settle · Void · Categories · Pockets · Budgets · Kost Manager · Create/Join · Adjustment)
  // ==========================================================================
  function openAppModal(type, opts = {}) {
    closeAccountDrawer();
    state.activeModal = { type, ...opts };
    renderAppModal();
    const bd = document.getElementById("app-modal-backdrop");
    bd.classList.remove("hidden");
    bd.setAttribute("aria-hidden", "false");
  }

  function closeAppModal() {
    state.activeModal = null;
    const bd = document.getElementById("app-modal-backdrop");
    bd.classList.add("hidden");
    bd.setAttribute("aria-hidden", "true");
  }

  function modalHeader(title) {
    return `
      <div class="shikas-band-strip">
        <span class="shikas-band-title">${esc(title)}</span>
        <button type="button" class="band-chip-btn" data-close-modal="1">
          <span>ESC</span>
          <svg viewBox="0 0 24 24" width="12" height="12" fill="none" stroke="currentColor" stroke-width="2.2"><path d="M18 6L6 18"/><path d="M6 6l12 12"/></svg>
        </button>
      </div>`;
  }

  function renderAppModal() {
    const dlg = document.getElementById("app-modal-dialog");
    const m = state.activeModal;
    if (!dlg || !m) return;
    const tr = t().modals;
    const snap = state.snapshot;
    dlg.className = `vn-frame modal-dialog animate-modal-in ${m.type === "kost-manager" ? "is-wide" : ""}`;

    // 1. UNIFIED RECORD MODAL (Dues · Expense · Split Bill · Transfer)
    if (m.type === "record") {
      const tab = m.subTab || "dues";
      const members = snap.activeMembers || [];
      const pockets = snap.pockets || [];
      const cats = (snap.categories || []).filter((c) => c.isActive);
      const defPocket = (pockets.find((p) => p.isDefault) || pockets[0])?.id || "";

      let bodyHtml = "";
      if (tab === "dues") {
        const chosenMid = m.memberId || members.find((x) => x.periodRemaining > 0)?.id || members[0]?.id || "";
        const chosenM = members.find((x) => x.id === chosenMid);
        const defAmt = m.amount || chosenM?.periodRemaining || snap.kost.monthlyDuesDefault;
        bodyHtml = `
          <form id="form-record-dues" class="form-stack">
            <div>
              <label class="field-label">${esc(tr.resident)}</label>
              <select name="memberId" class="sharp-select">
                ${members.map((mb) => `<option value="${esc(mb.id)}" ${mb.id === chosenMid ? "selected" : ""}>${esc(mb.displayName)} (${esc(formatIdr(mb.periodRemaining))} left)</option>`).join("")}
              </select>
            </div>
            <div class="form-grid-2">
              <div>
                <label class="field-label">${esc(tr.amount)}</label>
                <input type="number" name="amount" step="1" min="1" class="sharp-input" value="${defAmt}" required>
              </div>
              <div>
                <label class="field-label">${esc(tr.date)}</label>
                <input type="date" name="paidDate" class="sharp-input" value="${todayIso()}" required>
              </div>
            </div>
            ${pockets.length > 1 ? `
              <div>
                <label class="field-label">${esc(tr.pocket)}</label>
                <select name="pocketId" class="sharp-select">
                  ${pockets.map((pk) => `<option value="${esc(pk.id)}" ${pk.id === defPocket ? "selected" : ""}>${esc(pk.name)} (${esc(formatIdr(pk.balance))})</option>`).join("")}
                </select>
              </div>` : `<input type="hidden" name="pocketId" value="${esc(defPocket)}">`}
            <div>
              <label class="field-label">${esc(tr.noteOptional)}</label>
              <input type="text" name="note" class="sharp-input" maxlength="200" placeholder="e.g. DANA transfer">
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(tr.save)}</button>
          </form>`;
      } else if (tab === "expense") {
        const src = m.fundingSource || "DIRECT_CASH";
        bodyHtml = `
          <form id="form-record-expense" class="form-stack">
            <div class="form-grid-2">
              <div>
                <label class="field-label">${esc(tr.titleLabel)}</label>
                <input type="text" name="title" class="sharp-input" required minlength="2" maxlength="120" placeholder="e.g. 2x Aqua Gallon">
              </div>
              <div>
                <label class="field-label">${esc(tr.category)}</label>
                <select name="categoryId" class="sharp-select" required>
                  ${cats.map((c) => `<option value="${esc(c.id)}">${esc(c.name)}</option>`).join("")}
                </select>
              </div>
            </div>
            <div class="form-grid-2">
              <div>
                <label class="field-label">${esc(tr.amount)}</label>
                <input type="number" name="amount" step="1" min="1" class="sharp-input" required placeholder="44000">
              </div>
              <div>
                <label class="field-label">${esc(tr.date)}</label>
                <input type="date" name="expenseDate" class="sharp-input" value="${todayIso()}" required>
              </div>
            </div>
            <div>
              <label class="field-label">${esc(tr.fundingSource)}</label>
              <select name="fundingSource" id="exp-funding-select" class="sharp-select">
                <option value="DIRECT_CASH" ${src === "DIRECT_CASH" ? "selected" : ""}>${esc(tr.directCash)}</option>
                <option value="MEMBER_ADVANCE" ${src === "MEMBER_ADVANCE" ? "selected" : ""}>${esc(tr.memberAdvance)}</option>
              </select>
            </div>
            <div id="exp-advancer-wrap" class="${src === "MEMBER_ADVANCE" ? "" : "hidden"}">
              <label class="field-label">${esc(tr.paidByMember)}</label>
              <select name="advancedByMemberId" class="sharp-select">
                ${members.map((mb) => `<option value="${esc(mb.id)}" ${mb.id === snap.actor?.id ? "selected" : ""}>${esc(mb.displayName)}</option>`).join("")}
              </select>
            </div>
            <div id="exp-pocket-wrap" class="${src === "DIRECT_CASH" && pockets.length > 1 ? "" : "hidden"}">
              <label class="field-label">${esc(tr.pocket)}</label>
              <select name="pocketId" class="sharp-select">
                ${pockets.map((pk) => `<option value="${esc(pk.id)}" ${pk.id === defPocket ? "selected" : ""}>${esc(pk.name)} (${esc(formatIdr(pk.balance))})</option>`).join("")}
              </select>
            </div>
            <div>
              <label class="field-label">${esc(tr.noteOptional)}</label>
              <input type="text" name="note" class="sharp-input" maxlength="200" placeholder="Optional details">
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(tr.save)}</button>
          </form>`;
      } else if (tab === "split") {
        bodyHtml = `
          <form id="form-record-split" class="form-stack">
            <div>
              <label class="field-label">${esc(tr.titleLabel)}</label>
              <input type="text" name="title" class="sharp-input" required minlength="2" maxlength="100" placeholder="e.g. AC Service / Extra Gallon">
            </div>
            <div class="form-grid-2">
              <div>
                <label class="field-label">${esc(tr.splitMode)}</label>
                <select name="splitMode" class="sharp-select">
                  <option value="SPLIT_TOTAL">${esc(tr.splitTotal)}</option>
                  <option value="PER_MEMBER">${esc(tr.perResident)}</option>
                </select>
              </div>
              <div>
                <label class="field-label">${esc(tr.amount)}</label>
                <input type="number" name="amount" step="1" min="1000" class="sharp-input" required placeholder="90000">
              </div>
            </div>
            <div>
              <label class="field-label">${esc(tr.participants)}</label>
              <div style="display:flex;flex-wrap:wrap;gap:8px;border:1px solid rgba(116,91,199,.3);padding:10px;background:#fdfbff;">
                ${members.map((mb) => `
                  <label style="display:inline-flex;align-items:center;gap:6px;font-family:var(--font-mono);font-size:11.5px;cursor:pointer;">
                    <input type="checkbox" name="memberIds" value="${esc(mb.id)}" checked style="accent-color:#745bc7;">
                    <span>${esc(mb.displayName)}</span>
                  </label>`).join("")}
              </div>
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(tr.save)}</button>
          </form>`;
      } else {
        // Internal Pocket Transfer
        bodyHtml = pockets.length < 2
          ? `<div class="empty-state" style="padding:20px;">
               <div class="empty-state-desc">Add at least 2 pockets to transfer balances between pockets.</div>
               <button type="button" class="vn-btn-action" style="margin-top:12px;" data-open-modal="manage-pockets">+ ${esc(t().account.pocketsBtn)}</button>
             </div>`
          : `<form id="form-record-transfer" class="form-stack">
               <div class="form-grid-2">
                 <div>
                   <label class="field-label">${esc(tr.fromPocket)}</label>
                   <select name="fromPocketId" class="sharp-select">
                     ${pockets.map((pk, idx) => `<option value="${esc(pk.id)}" ${idx === 0 ? "selected" : ""}>${esc(pk.name)} (${esc(formatIdr(pk.balance))})</option>`).join("")}
                   </select>
                 </div>
                 <div>
                   <label class="field-label">${esc(tr.toPocket)}</label>
                   <select name="toPocketId" class="sharp-select">
                     ${pockets.map((pk, idx) => `<option value="${esc(pk.id)}" ${idx === 1 ? "selected" : ""}>${esc(pk.name)} (${esc(formatIdr(pk.balance))})</option>`).join("")}
                   </select>
                 </div>
               </div>
               <div class="form-grid-2">
                 <div>
                   <label class="field-label">${esc(tr.amount)}</label>
                   <input type="number" name="amount" step="1" min="1" class="sharp-input" required placeholder="50000">
                 </div>
                 <div>
                   <label class="field-label">${esc(tr.date)}</label>
                   <input type="date" name="occurredDate" class="sharp-input" value="${todayIso()}" required>
                 </div>
               </div>
               <div>
                 <label class="field-label">${esc(tr.noteOptional)}</label>
                 <input type="text" name="note" class="sharp-input" maxlength="200" placeholder="e.g. Move to emergency reserve">
               </div>
               <div id="modal-err" class="form-error-box hidden"></div>
               <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(tr.save)}</button>
             </form>`;
      }

      dlg.innerHTML = `
        ${modalHeader(tr.recordTitle)}
        <div class="modal-body">
          <div class="modal-tabs">
            ${[
              ["dues", tr.tabDues],
              ["expense", tr.tabExpense],
              ["split", tr.tabSplit],
              ["transfer", tr.tabTransfer],
            ].map(([id, lbl]) => `<button type="button" class="modal-tab-btn ${tab === id ? "is-active" : ""}" data-switch-modal-tab="${id}">${esc(lbl)}</button>`).join("")}
          </div>
          ${bodyHtml}
        </div>`;
      return;
    }

    // 2. SETTLE REIMBURSEMENT MODAL
    if (m.type === "settle") {
      const rmb = (snap.reimbursements || []).find((r) => r.id === m.reimbId);
      if (!rmb) { closeAppModal(); return; }
      const pockets = snap.pockets || [];
      const defPocket = (pockets.find((p) => p.isDefault) || pockets[0])?.id || "";
      dlg.innerHTML = `
        ${modalHeader(tr.settleTitle)}
        <div class="modal-body">
          <div style="border:1px solid rgba(116,91,199,.25);background:#fdfbff;padding:10px 12px;margin-bottom:14px;font-family:var(--font-mono);font-size:11.5px;">
            <div><strong>${esc(rmb.expenseTitle)}</strong> · ${esc(rmb.beneficiaryName)}</div>
            <div style="margin-top:4px;color:var(--shikas-muted);">Remaining: <strong style="color:var(--shikas-amber);">${esc(formatIdr(rmb.remainingAmount))}</strong></div>
          </div>
          <form id="form-settle-reimb" class="form-stack" data-reimb-id="${esc(rmb.id)}">
            <div class="form-grid-2">
              <div>
                <label class="field-label">${esc(tr.amount)}</label>
                <input type="number" name="amount" step="1" min="1" max="${rmb.remainingAmount}" class="sharp-input" value="${rmb.remainingAmount}" required>
              </div>
              <div>
                <label class="field-label">${esc(tr.date)}</label>
                <input type="date" name="paidDate" class="sharp-input" value="${todayIso()}" required>
              </div>
            </div>
            ${pockets.length > 1 ? `
              <div>
                <label class="field-label">${esc(tr.pocket)}</label>
                <select name="pocketId" class="sharp-select">
                  ${pockets.map((pk) => `<option value="${esc(pk.id)}" ${pk.id === defPocket ? "selected" : ""}>${esc(pk.name)} (${esc(formatIdr(pk.balance))})</option>`).join("")}
                </select>
              </div>` : `<input type="hidden" name="pocketId" value="${esc(defPocket)}">`}
            <div>
              <label class="field-label">${esc(tr.noteOptional)}</label>
              <input type="text" name="note" class="sharp-input" maxlength="200" placeholder="e.g. Transferred via DANA">
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(t().cashflow.settleBtn)}</button>
          </form>
        </div>`;
      return;
    }

    // 3. VOID EXPENSE MODAL
    if (m.type === "void") {
      dlg.innerHTML = `
        ${modalHeader(tr.voidTitle)}
        <div class="modal-body">
          <p style="margin:0 0 12px;font-size:12.5px;color:var(--shikas-muted);">Voiding <strong>${esc(m.title || "")}</strong> records a full audit entry and reverses direct cash automatically.</p>
          <form id="form-void-expense" class="form-stack" data-exp-id="${esc(m.expenseId)}">
            <div>
              <label class="field-label">${esc(tr.voidReason)}</label>
              <input type="text" name="reason" class="sharp-input" required minlength="3" maxlength="160" placeholder="e.g. Duplicate entry">
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-action is-danger" style="width:100%;">▶ ${esc(t().cashflow.voidBtn)}</button>
          </form>
        </div>`;
      return;
    }

    // 4. MANAGE CATEGORIES MODAL (Dynamic English Editable/Deletable!)
    if (m.type === "manage-categories") {
      const cats = snap.categories || [];
      const pickedColor = m.pickedColor || "#745bc7";
      dlg.innerHTML = `
        ${modalHeader(tr.categoriesTitle)}
        <div class="modal-body">
          <div style="margin-bottom:16px;border:1px solid rgba(116,91,199,.3);background:#fff;">
            ${cats.map((c) => `
              <div class="drawer-row" style="${c.isActive ? "" : "opacity:.55;"}">
                <div style="display:flex;align-items:center;gap:8px;min-width:0;">
                  <span style="width:12px;height:12px;background:${esc(c.color || "#745bc7")};flex-shrink:0;"></span>
                  <span style="font-size:13px;font-weight:600;overflow:hidden;text-overflow:ellipsis;">${esc(c.name)}</span>
                  ${!c.isActive ? `<span class="mini-badge is-muted">OFF</span>` : ""}
                </div>
                <div style="display:flex;gap:5px;flex-shrink:0;">
                  <button type="button" class="tiny-action-btn" data-rename-cat="${esc(c.id)}" data-cat-name="${esc(c.name)}">Rename</button>
                  ${!c.isActive ? `<button type="button" class="tiny-action-btn is-emerald" data-toggle-cat="${esc(c.id)}" data-cat-active="1">Enable</button>` : ""}
                  <button type="button" class="tiny-action-btn is-danger" data-delete-cat="${esc(c.id)}">Del</button>
                </div>
              </div>`).join("")}
          </div>
          <form id="form-add-category" class="form-stack">
            <div>
              <label class="field-label">New Category Name</label>
              <input type="text" name="name" class="sharp-input" required minlength="2" maxlength="40" placeholder="e.g. Gas LPG, Cleaning">
            </div>
            <div>
              <label class="field-label">Color</label>
              <div class="color-swatches">
                ${COLOR_SWATCHES.map((hex) => `<button type="button" class="color-swatch ${hex === pickedColor ? "is-selected" : ""}" style="background:${hex};" data-pick-color="${hex}" aria-label="${hex}"></button>`).join("")}
              </div>
              <input type="hidden" name="color" id="cat-color-input" value="${esc(pickedColor)}">
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">+ Add Category</button>
          </form>
        </div>`;
      return;
    }

    // 5. MANAGE POCKETS MODAL
    if (m.type === "manage-pockets") {
      const pockets = snap.pockets || [];
      dlg.innerHTML = `
        ${modalHeader(tr.pocketsTitle)}
        <div class="modal-body">
          <div style="margin-bottom:16px;border:1px solid rgba(116,91,199,.3);background:#fff;">
            ${pockets.map((pk) => `
              <div class="drawer-row">
                <div style="min-width:0;">
                  <div style="font-size:13px;font-weight:600;">${esc(pk.name)} ${pk.isDefault ? `<span class="mini-badge">DEFAULT</span>` : ""} <span class="mini-badge is-muted">${esc(pk.role)}</span></div>
                  <div class="font-mono" style="font-size:11px;color:var(--shikas-muted);">${esc(formatIdr(pk.balance))}</div>
                </div>
                <div style="display:flex;gap:5px;flex-shrink:0;">
                  ${!pk.isDefault ? `<button type="button" class="tiny-action-btn" data-default-pocket="${esc(pk.id)}">Default</button>` : ""}
                  ${pockets.length > 1 ? `<button type="button" class="tiny-action-btn is-danger" data-delete-pocket="${esc(pk.id)}">Del</button>` : ""}
                </div>
              </div>`).join("")}
          </div>
          <form id="form-add-pocket" class="form-stack">
            <div class="form-grid-2">
              <div>
                <label class="field-label">Pocket Name</label>
                <input type="text" name="name" class="sharp-input" required minlength="2" maxlength="50" placeholder="e.g. Cash Box / Reserve">
              </div>
              <div>
                <label class="field-label">Role</label>
                <select name="role" class="sharp-select">
                  <option value="DAILY">DAILY</option>
                  <option value="RESERVE">RESERVE</option>
                </select>
              </div>
            </div>
            <div>
              <label class="field-label">Opening Balance (IDR)</label>
              <input type="number" name="openingBalance" step="1" min="0" class="sharp-input" value="0">
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">+ Add Pocket</button>
          </form>
        </div>`;
      return;
    }

    // 6. EDIT BUDGETS MODAL
    if (m.type === "edit-budgets") {
      const bdgCats = snap.budget?.categories || [];
      dlg.innerHTML = `
        ${modalHeader(tr.budgetsTitle)}
        <div class="modal-body">
          <form id="form-edit-budgets" class="form-stack">
            ${bdgCats.map((c) => `
              <div style="display:grid;grid-template-columns:1fr 150px;gap:10px;align-items:center;">
                <span style="display:inline-flex;align-items:center;gap:7px;font-size:13px;font-weight:600;">
                  <span style="width:9px;height:9px;background:${esc(c.color || "#745bc7")};display:inline-block;"></span>
                  ${esc(c.name)}
                </span>
                <input type="number" step="1" min="0" class="sharp-input sharp-input-sm" data-budget-cat="${esc(c.categoryId)}" value="${c.budgetAmount || 0}">
              </div>`).join("")}
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(tr.save)}</button>
          </form>
        </div>`;
      return;
    }

    // 7. ADJUSTMENT MODAL
    if (m.type === "adjustment") {
      dlg.innerHTML = `
        ${modalHeader("CASH ADJUSTMENT // 雫")}
        <div class="modal-body">
          <form id="form-adjustment" class="form-stack">
            <div class="form-grid-2">
              <div>
                <label class="field-label">Direction</label>
                <select name="direction" class="sharp-select">
                  <option value="IN">IN (+ Add Cash)</option>
                  <option value="OUT">OUT (- Deduct Cash)</option>
                </select>
              </div>
              <div>
                <label class="field-label">${esc(tr.amount)}</label>
                <input type="number" name="amount" step="1" min="1" class="sharp-input" required>
              </div>
            </div>
            <div>
              <label class="field-label">Reason (min 3 chars)</label>
              <input type="text" name="description" class="sharp-input" required minlength="3" maxlength="160" placeholder="e.g. Reconcile DANA admin fee">
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(tr.save)}</button>
          </form>
        </div>`;
      return;
    }

    // 8. CREATE / JOIN KOST MODAL
    if (m.type === "create-kost" || m.type === "join-kost") {
      const sub = m.type === "join-kost" ? "join" : "create";
      const codeVal = m.code || state.pendingJoinCode || "";
      dlg.innerHTML = `
        ${modalHeader(tr.createJoinTitle)}
        <div class="modal-body">
          <div class="modal-tabs">
            <button type="button" class="modal-tab-btn ${sub === "create" ? "is-active" : ""}" data-open-modal="create-kost">${esc(t().home.createKost)}</button>
            <button type="button" class="modal-tab-btn ${sub === "join" ? "is-active" : ""}" data-open-modal="join-kost">${esc(t().home.joinKost)}</button>
          </div>
          ${sub === "create" ? `
            <form id="form-create-kost" class="form-stack">
              <div>
                <label class="field-label">Kost Name</label>
                <input type="text" name="name" class="sharp-input" required minlength="2" maxlength="80" placeholder="e.g. Kebon Kacang House">
              </div>
              <div class="form-grid-2">
                <div>
                  <label class="field-label">Monthly Dues (IDR)</label>
                  <input type="number" name="monthlyDuesDefault" step="1" min="1000" class="sharp-input" value="150000" required>
                </div>
                <div>
                  <label class="field-label">Opening Cash (IDR)</label>
                  <input type="number" name="openingBalance" step="1" min="0" class="sharp-input" value="0" required>
                </div>
              </div>
              <div class="form-grid-2">
                <div>
                  <label class="field-label">Primary Cash Account</label>
                  <input type="text" name="cashAccountName" class="sharp-input" value="Main Cash (DANA)" required>
                </div>
                <div>
                  <label class="field-label">Cycle Start Day (1–28)</label>
                  <input type="number" name="cycleStartDay" min="1" max="28" class="sharp-input" value="1">
                </div>
              </div>
              <div class="form-grid-2">
                <div>
                  <label class="field-label">Join Policy</label>
                  <select name="joinPolicy" class="sharp-select">
                    <option value="AUTO_JOIN">Instant Join with Code</option>
                    <option value="APPROVAL_REQUIRED">Host Approval Required</option>
                  </select>
                </div>
                <div>
                  <label class="field-label">Recording Policy</label>
                  <select name="accessMode" class="sharp-select">
                    <option value="EQUAL_ACCESS">Equal Access (All Residents)</option>
                    <option value="TREASURER_MANAGED">Treasurer Managed (Approval)</option>
                  </select>
                </div>
              </div>
              <div>
                <label class="field-label">Transfer Info for WA Recap (Optional)</label>
                <input type="text" name="paymentInfo" class="sharp-input" maxlength="200" placeholder="e.g. DANA 08xx — a.n. Farhan">
              </div>
              <div id="modal-err" class="form-error-box hidden"></div>
              <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(t().home.createKost)}</button>
            </form>
          ` : `
            <form id="form-join-kost" class="form-stack">
              <div>
                <label class="field-label">Invite Code</label>
                <input type="text" name="inviteCode" id="join-code-input" class="sharp-input font-mono" required value="${esc(codeVal)}" placeholder="SHK-XXXXXX" style="text-transform:uppercase;letter-spacing:.14em;">
              </div>
              <div id="join-preview-box" class="hidden" style="border:1px solid rgba(116,91,199,.35);background:#f7f3fe;padding:10px 12px;font-family:var(--font-mono);font-size:11.5px;"></div>
              <div id="modal-err" class="form-error-box hidden"></div>
              <button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(t().home.joinKost)}</button>
            </form>`}
        </div>`;

      if (sub === "join" && codeVal) {
        previewInviteCode(codeVal);
      }
      return;
    }

    // 9. KOST MANAGER MODAL (Members · Invite & Requests · Settings · Audit Log)
    if (m.type === "kost-manager") {
      const tab = m.subTab || "members";
      const k = snap.kost;
      const inviteLink = `${BOOT.urls?.publicBase || location.origin}/join/${k.inviteCode}`;
      let bodyHtml = "";

      if (tab === "members") {
        const editingMember = m.editDuesMemberId
          ? (snap.activeMembers || []).find((x) => x.id === m.editDuesMemberId)
          : null;
        const totalMonthly = (snap.activeMembers || []).reduce((acc, mb) => acc + (mb.effectiveMonthlyDues || k.monthlyDuesDefault), 0);

        bodyHtml = `
          <div style="margin-bottom:12px;display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:8px;border:1px solid rgba(116,91,199,.32);background:#f7f3fe;padding:10px 14px;font-family:var(--font-mono);font-size:11px;">
            <span>Default Rate: <strong>${esc(formatIdr(k.monthlyDuesDefault))}</strong>/mo</span>
            <span>Monthly Total Target: <strong style="color:var(--shikas-iris);">${esc(formatIdr(totalMonthly))}</strong>/mo</span>
          </div>
          ${editingMember ? `
            <form id="form-member-dues" data-member-id="${esc(editingMember.id)}" class="form-stack" style="margin-bottom:14px;border:1.5px solid var(--shikas-iris);background:#fdfbff;padding:14px;">
              <div style="display:flex;align-items:center;justify-content:space-between;gap:8px;">
                <span class="font-mono" style="font-size:11px;font-weight:700;color:var(--shikas-iris);text-transform:uppercase;">▶ Custom Dues — ${esc(editingMember.displayName)}</span>
                <button type="button" class="tiny-action-btn" data-cancel-member-dues="1">Cancel</button>
              </div>
              <div class="form-grid-2">
                <div>
                  <label class="field-label">Monthly Dues (IDR, blank = Default)</label>
                  <input type="number" name="customDuesAmount" id="member-dues-amt-input" step="1" min="1000" class="sharp-input" value="${editingMember.customDuesAmount || ""}" placeholder="${k.monthlyDuesDefault}">
                </div>
                <div>
                  <label class="field-label">Tier Label (Optional)</label>
                  <input type="text" name="duesTierLabel" id="member-dues-tier-input" maxlength="40" class="sharp-input" value="${esc(editingMember.duesTierLabel || "")}" placeholder="e.g. No PC / Light PC / Frequent PC">
                </div>
              </div>
              <div style="display:flex;flex-wrap:wrap;align-items:center;gap:6px;">
                <span class="font-mono" style="font-size:9.5px;color:var(--shikas-muted);text-transform:uppercase;">Quick Tier:</span>
                ${["No PC", "Light PC", "Frequent PC"].map((preset) => `<button type="button" class="tiny-action-btn" data-tier-preset="${esc(preset)}">${esc(preset)}</button>`).join("")}
              </div>
              <label style="display:flex;align-items:center;gap:8px;font-family:var(--font-mono);font-size:11px;color:var(--shikas-muted);cursor:pointer;">
                <input type="checkbox" name="updateCurrentPeriodUnpaid" checked style="accent-color:#745bc7;">
                <span>Apply to ${esc(snap.period)} bill if still unpaid (never mutates paid history)</span>
              </label>
              <div id="modal-err" class="form-error-box hidden"></div>
              <div style="display:flex;gap:8px;flex-wrap:wrap;">
                <button type="submit" class="vn-btn-band" style="flex:1;">▶ Save Dues</button>
                ${editingMember.isCustomDues ? `<button type="button" class="vn-btn-action" data-reset-member-dues="${esc(editingMember.id)}">Use Default</button>` : ""}
              </div>
            </form>` : ""}
          <div style="border:1px solid rgba(116,91,199,.3);background:#fff;">
            ${(snap.activeMembers || []).map((mb) => `
              <div class="drawer-row">
                <div style="min-width:0;">
                  <div style="display:flex;align-items:center;gap:6px;flex-wrap:wrap;">
                    <strong style="font-size:13px;">${esc(mb.displayName)}</strong>
                    <span class="mini-badge ${mb.role === "HOST" ? "" : "is-muted"}">${esc(mb.role)}</span>
                    ${mb.duesTierLabel ? `<span class="mini-badge is-rain">${esc(mb.duesTierLabel)}</span>` : ""}
                    ${mb.streak > 0 ? `<span class="mini-badge is-emerald">✦${mb.streak}</span>` : ""}
                  </div>
                  <div class="font-mono" style="margin-top:3px;font-size:11px;color:var(--shikas-ink);">
                    <strong>${esc(formatIdr(mb.effectiveMonthlyDues || k.monthlyDuesDefault))}</strong>/mo
                    <span style="color:var(--shikas-muted);font-size:10px;"> · ${mb.isCustomDues ? "Custom rate" : "Kost default"}${mb.email ? ` · ${esc(mb.email)}` : ""}</span>
                  </div>
                </div>
                <div style="display:flex;flex-wrap:wrap;gap:5px;flex-shrink:0;">
                  ${canManageKost() ? `<button type="button" class="tiny-action-btn is-emerald" data-edit-member-dues="${esc(mb.id)}">Edit Dues</button>` : ""}
                  ${isHost() && !isSandbox() && mb.role !== "HOST" ? `
                    <button type="button" class="tiny-action-btn" data-set-role="${esc(mb.id)}" data-new-role="${mb.role === "CO_HOST" ? "MEMBER" : "CO_HOST"}">${mb.role === "CO_HOST" ? "Set Member" : "Make Co-Host"}</button>
                    <button type="button" class="tiny-action-btn is-danger" data-remove-member="${esc(mb.id)}">Remove</button>` : ""}
                </div>
              </div>`).join("")}
          </div>`;
      } else if (tab === "invite") {
        bodyHtml = `
          <div class="form-stack">
            <div style="border:1px solid var(--shikas-iris);background:#f7f3fe;padding:14px;">
              <div class="field-label">Direct Invite Code & Link</div>
              <div style="display:flex;flex-wrap:wrap;align-items:center;justify-content:space-between;gap:10px;">
                <span class="font-mono" style="font-size:20px;font-weight:700;letter-spacing:.14em;color:var(--shikas-iris);">${esc(k.inviteCode)}</span>
                <div style="display:flex;gap:6px;flex-wrap:wrap;">
                  <button type="button" class="tiny-action-btn" data-copy-text="${esc(k.inviteCode)}" data-copy-msg="${esc(t().toasts.codeCopied)}">Copy Code</button>
                  <button type="button" class="tiny-action-btn is-emerald" data-copy-text="${esc(inviteLink)}" data-copy-msg="${esc(t().toasts.inviteCopied)}">Copy Join Link</button>
                  ${isHost() && !isSandbox() ? `<button type="button" class="tiny-action-btn" data-regen-invite="1">Regenerate</button>` : ""}
                </div>
              </div>
              <div class="font-mono" style="margin-top:8px;font-size:10.5px;color:var(--shikas-muted);word-break:break-all;">${esc(inviteLink)}</div>
            </div>
            <div>
              <div class="field-label">Pending Join Requests (${(snap.pendingRequests || []).length})</div>
              ${(snap.pendingRequests || []).length === 0 ? `<div class="font-mono" style="font-size:11px;color:var(--shikas-muted);padding:10px 0;">No pending requests.</div>` : `
                <div style="border:1px solid rgba(116,91,199,.3);background:#fff;">
                  ${snap.pendingRequests.map((req) => `
                    <div class="drawer-row">
                      <div>
                        <strong style="font-size:13px;">${esc(req.displayName)}</strong>
                        <div class="font-mono" style="font-size:10.5px;color:var(--shikas-muted);">${esc(req.email)}</div>
                      </div>
                      <div style="display:flex;gap:6px;">
                        <button type="button" class="tiny-action-btn is-emerald" data-decide-req="${esc(req.id)}" data-decision="APPROVE">Approve</button>
                        <button type="button" class="tiny-action-btn is-danger" data-decide-req="${esc(req.id)}" data-decision="REJECT">Reject</button>
                      </div>
                    </div>`).join("")}
                </div>`}
            </div>
          </div>`;
      } else if (tab === "settings") {
        bodyHtml = `
          <form id="form-kost-settings" class="form-stack">
            <div class="form-grid-2">
              <div>
                <label class="field-label">Kost Name</label>
                <input type="text" name="name" class="sharp-input" value="${esc(k.name)}" ${canManageKost() ? "" : "disabled"} required>
              </div>
              <div>
                <label class="field-label">Monthly Dues (IDR)</label>
                <input type="number" name="monthlyDuesDefault" step="1" min="1000" class="sharp-input" value="${k.monthlyDuesDefault}" ${canManageKost() ? "" : "disabled"} required>
              </div>
            </div>
            <div class="form-grid-2">
              <div>
                <label class="field-label">Cycle Start Day (1–28)</label>
                <input type="number" name="cycleStartDay" min="1" max="28" class="sharp-input" value="${k.cycleStartDay || 1}" ${canManageKost() ? "" : "disabled"}>
              </div>
              <div>
                <label class="field-label">Cash Account Name</label>
                <input type="text" name="cashAccountName" class="sharp-input" value="${esc(k.cashAccountName)}" ${canManageKost() ? "" : "disabled"}>
              </div>
            </div>
            <div class="form-grid-2">
              <div>
                <label class="field-label">Join Policy (Host)</label>
                <select name="joinPolicy" class="sharp-select" ${isHost() ? "" : "disabled"}>
                  <option value="AUTO_JOIN" ${k.joinPolicy === "AUTO_JOIN" ? "selected" : ""}>Instant Join with Code</option>
                  <option value="APPROVAL_REQUIRED" ${k.joinPolicy === "APPROVAL_REQUIRED" ? "selected" : ""}>Host Approval Required</option>
                </select>
              </div>
              <div>
                <label class="field-label">Recording Policy (Host)</label>
                <select name="accessMode" class="sharp-select" ${isHost() ? "" : "disabled"}>
                  <option value="EQUAL_ACCESS" ${k.accessMode === "EQUAL_ACCESS" ? "selected" : ""}>Equal Access</option>
                  <option value="TREASURER_MANAGED" ${k.accessMode === "TREASURER_MANAGED" ? "selected" : ""}>Treasurer Managed</option>
                </select>
              </div>
            </div>
            <div>
              <label class="field-label">Payment Account Info (Included in WA Recap)</label>
              <input type="text" name="paymentInfo" class="sharp-input" maxlength="200" value="${esc(k.paymentInfo || "")}" placeholder="e.g. DANA 08xx / BCA 1234 — a.n. Farhan" ${canManageKost() ? "" : "disabled"}>
            </div>
            <div id="modal-err" class="form-error-box hidden"></div>
            ${canManageKost() ? `<button type="submit" class="vn-btn-band" style="width:100%;">▶ ${esc(tr.save)}</button>` : ""}
          </form>`;
      } else {
        const logs = snap.audit?.items || [];
        bodyHtml = `
          <div style="border:1px solid rgba(116,91,199,.3);background:#fff;max-height:380px;overflow-y:auto;">
            ${logs.length === 0 ? `<div class="empty-state"><div class="empty-state-desc">No audit entries yet.</div></div>` : logs.map((lg) => `
              <div class="drawer-row" style="align-items:flex-start;">
                <div style="min-width:0;">
                  <div style="font-size:12.5px;">${esc(lg.summary)}</div>
                  <div class="font-mono" style="margin-top:3px;font-size:10px;color:var(--shikas-muted);">${esc(lg.actorName)} · ${esc(lg.action)} · ${esc(formatShortDate(lg.createdAt))}</div>
                </div>
              </div>`).join("")}
          </div>`;
      }

      dlg.innerHTML = `
        ${modalHeader(tr.kostManagerTitle)}
        <div class="modal-body">
          <div class="modal-tabs">
            ${[
              ["members", tr.kmMembers],
              ["invite", tr.kmInvite],
              ["settings", tr.kmSettings],
              ["audit", tr.kmAudit],
            ].map(([id, lbl]) => `<button type="button" class="modal-tab-btn ${tab === id ? "is-active" : ""}" data-switch-modal-tab="${id}">${esc(lbl)}</button>`).join("")}
          </div>
          ${bodyHtml}
        </div>`;
    }
  }

  async function previewInviteCode(code) {
    const box = document.getElementById("join-preview-box");
    if (!box) return;
    const clean = (code || "").trim().toUpperCase();
    if (clean.length < 4) { box.classList.add("hidden"); return; }
    try {
      const res = await api(`/api/kosts/preview?code=${encodeURIComponent(clean)}`);
      const k = res.kost;
      box.innerHTML = `<strong>${esc(k.name)}</strong> · ${k.memberCount} residents · ${esc(formatIdr(k.monthlyDuesDefault))}/mo · ${esc(k.joinPolicy === "AUTO_JOIN" ? "Instant Join" : "Host Approval")}`;
      box.classList.remove("hidden");
    } catch (_) {
      box.classList.add("hidden");
    }
  }

  function showModalError(msg) {
    const el = document.getElementById("modal-err");
    if (!el) { toast(msg, "danger"); return; }
    el.textContent = `! ${msg}`;
    el.classList.remove("hidden");
  }

  // ==========================================================================
  // Event Delegation & Handlers
  // ==========================================================================
  document.addEventListener("click", async (e) => {
    const target = e.target;

    // Close modals/drawers on backdrop click
    if (target.id === "auth-modal-backdrop") { closeAuthModal(); return; }
    if (target.id === "account-drawer-backdrop") { closeAccountDrawer(); return; }
    if (target.id === "app-modal-backdrop") { closeAppModal(); return; }

    // Brand Home
    if (target.closest("#brand-home-btn")) { state.activeTab = "home"; renderAll(); return; }

    // Nav tabs
    const navTabBtn = target.closest("[data-tab]");
    if (navTabBtn) {
      state.activeTab = navTabBtn.getAttribute("data-tab");
      renderAll();
      return;
    }

    const gotoTab = target.closest("[data-goto-tab]");
    if (gotoTab) {
      state.activeTab = gotoTab.getAttribute("data-goto-tab");
      renderAll();
      return;
    }

    // Locale switcher (EN | ID)
    const langBtn = target.closest("[data-locale]");
    if (langBtn) {
      state.locale = langBtn.getAttribute("data-locale");
      try { localStorage.setItem(LOCALE_KEY, state.locale); } catch (_) {}
      renderAll();
      return;
    }

    // Open AuthModal
    const authBtn = target.closest("[data-open-auth]");
    if (authBtn) { openAuthModal(authBtn.getAttribute("data-open-auth")); return; }

    // Auth modal internal controls
    if (target.closest("#auth-close-btn")) { closeAuthModal(); return; }
    if (target.closest("#auth-tab-signin")) { state.authMode = "signin"; syncAuthModalLabels(); return; }
    if (target.closest("#auth-tab-register")) { state.authMode = "register"; syncAuthModalLabels(); return; }
    if (target.closest("#auth-switch-btn")) { state.authMode = state.authMode === "signin" ? "register" : "signin"; syncAuthModalLabels(); return; }
    if (target.closest("#auth-password-toggle")) { state.showPassword = !state.showPassword; syncAuthModalLabels(); return; }
    if (target.closest("#auth-google-btn")) {
      const href = BOOT.urls?.googleOAuth;
      if (!href) return;
      window.location.assign(href);
      return;
    }

    // Account drawer open/close
    if (target.closest("[data-open-account]")) { openAccountDrawer(); return; }
    if (target.closest("[data-close-account]")) { closeAccountDrawer(); return; }

    // Close App Modal
    if (target.closest("[data-close-modal]")) { closeAppModal(); return; }

    // Toggle prefs (Privacy Mode / Rain FX)
    const prefBtn = target.closest("[data-toggle-pref]");
    if (prefBtn) {
      const key = prefBtn.getAttribute("data-toggle-pref");
      state.prefs[key] = !state.prefs[key];
      savePrefs(state.prefs);
      renderAll();
      return;
    }

    // Cycle start day quick setter
    const cycleBtn = target.closest("[data-set-cycle]");
    if (cycleBtn && activeKost()) {
      const day = Math.max(1, Math.min(28, Number(cycleBtn.getAttribute("data-set-cycle")) || 1));
      try {
        if (isSandbox()) {
          SANDBOX.updateSettings({ cycleStartDay: day });
        } else {
          await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/settings`, { method: "PATCH", body: { cycleStartDay: day } });
        }
        state.period = currentCycleKey(day);
        await refreshWorkspace(state.period);
        toast(`Cycle starts day ${day}`, "success");
      } catch (err) {
        toast(err.message, "danger");
      }
      return;
    }

    // Sign out
    if (target.closest("[data-sign-out]")) {
      try {
        await api("/api/auth/logout", { method: "POST" });
        state.user = null;
        state.kosts = [];
        state.pendingRequests = [];
        state.lastEventText = "";
        state.vnIndex = 0;
        state.snapshot = SANDBOX.getSnapshot();
        state.period = state.snapshot.period;
        closeAccountDrawer();
        renderAll();
        toast(t().toasts.signedOut, "iris");
      } catch (err) {
        toast(err.message, "danger");
      }
      return;
    }

    // Switch kost
    const swKost = target.closest("[data-switch-kost]");
    if (swKost) {
      try { await switchKost(swKost.getAttribute("data-switch-kost")); } catch (err) { toast(err.message, "danger"); }
      return;
    }

    // Reset sandbox
    if (target.closest("[data-reset-sandbox]")) {
      state.lastEventText = "";
      state.vnIndex = 0;
      state.snapshot = SANDBOX.reset();
      state.period = state.snapshot.period;
      closeAccountDrawer();
      renderAll();
      toast(t().toasts.sandboxReset, "success");
      return;
    }

    // Period shift
    const shiftBtn = target.closest("[data-shift-period]");
    if (shiftBtn) {
      const delta = Number(shiftBtn.getAttribute("data-shift-period")) || 0;
      const next = shiftPeriod(state.period, delta);
      try { await refreshWorkspace(next); } catch (err) { toast(err.message, "danger"); }
      return;
    }

    // Copy WA Recap / Copy arbitrary text / Export CSV
    if (target.closest("[data-copy-wa]")) { copyWhatsAppRecap(); return; }
    const copyBtn = target.closest("[data-copy-text]");
    if (copyBtn) { copyText(copyBtn.getAttribute("data-copy-text"), copyBtn.getAttribute("data-copy-msg") || "Copied"); return; }
    const csvBtn = target.closest("[data-export-csv]");
    if (csvBtn) { exportSandboxCsv(csvBtn.getAttribute("data-export-csv")); return; }

    // Filters
    const ftBtn = target.closest("[data-filter-type]");
    if (ftBtn) { state.typeFilter = ftBtn.getAttribute("data-filter-type"); renderMain(); return; }
    const fpBtn = target.closest("[data-filter-pocket]");
    if (fpBtn) { state.pocketFilter = fpBtn.getAttribute("data-filter-pocket"); renderMain(); return; }
    if (target.closest("[data-reset-filters]")) {
      state.typeFilter = "all"; state.categoryFilter = "all"; state.pocketFilter = "all"; state.searchQuery = "";
      renderMain(); return;
    }

    // Analytics range
    const rangeBtn = target.closest("[data-range]");
    if (rangeBtn) { state.analyticsRange = Number(rangeBtn.getAttribute("data-range")) || 6; renderMain(); return; }

    // VN Dialogue click advance
    if (target.closest("#vn-dialogue-box")) {
      const el = document.getElementById("vn-dialogue-text");
      const full = el?.getAttribute("data-full-text") || "";
      if (state.vnTimer) {
        clearInterval(state.vnTimer); state.vnTimer = null;
        if (el) el.textContent = full;
      } else {
        state.vnIndex += 1;
        renderMain();
      }
      return;
    }

    // Issue Monthly Dues
    if (target.closest("[data-generate-dues]")) {
      try {
        if (isSandbox()) {
          const r = SANDBOX.generateCharges(state.period);
          toast(`Issued ${r.createdCount} dues charges`, "success");
        } else {
          const r = await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/charges/generate`, { method: "POST", body: { period: state.period } });
          toast(`Issued ${r.createdCount} dues charges`, "success");
        }
        await refreshWorkspace(state.period);
      } catch (err) { toast(err.message, "danger"); }
      return;
    }

    // Open Record modal / quick pay
    const recBtn = target.closest("[data-open-record]");
    if (recBtn) { openAppModal("record", { subTab: recBtn.getAttribute("data-open-record") }); return; }

    const qpBtn = target.closest("[data-quick-pay]");
    if (qpBtn) {
      openAppModal("record", {
        subTab: "dues",
        memberId: qpBtn.getAttribute("data-quick-pay"),
        amount: Number(qpBtn.getAttribute("data-quick-amt")) || undefined,
      });
      return;
    }

    // Open generic modals
    const omBtn = target.closest("[data-open-modal]");
    if (omBtn) {
      const mType = omBtn.getAttribute("data-open-modal");
      if ((mType === "create-kost" || mType === "join-kost") && isSandbox()) {
        openAuthModal("signin");
        return;
      }
      openAppModal(mType);
      return;
    }

    // Switch sub-tab inside current modal
    const smtBtn = target.closest("[data-switch-modal-tab]");
    if (smtBtn && state.activeModal) {
      state.activeModal.subTab = smtBtn.getAttribute("data-switch-modal-tab");
      renderAppModal();
      return;
    }

    // Open Settle Reimburse / Void modal
    const settleBtn = target.closest("[data-open-settle]");
    if (settleBtn) { openAppModal("settle", { reimbId: settleBtn.getAttribute("data-open-settle") }); return; }
    const voidBtn = target.closest("[data-open-void]");
    if (voidBtn) { openAppModal("void", { expenseId: voidBtn.getAttribute("data-open-void"), title: voidBtn.getAttribute("data-void-title") }); return; }

    // Confirm pending payment/expense
    const cpBtn = target.closest("[data-confirm-payment]");
    if (cpBtn) {
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/payments/${encodeURIComponent(cpBtn.getAttribute("data-confirm-payment"))}/confirm`, { method: "POST" });
        await refreshWorkspace(state.period, null, "income");
        toast("Payment confirmed.", "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
    const ceBtn = target.closest("[data-confirm-expense]");
    if (ceBtn) {
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/expenses/${encodeURIComponent(ceBtn.getAttribute("data-confirm-expense"))}/confirm`, { method: "POST" });
        await refreshWorkspace(state.period, null, "expense");
        toast("Expense confirmed.", "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }

    // Color swatch picker
    const swBtn = target.closest("[data-pick-color]");
    if (swBtn && state.activeModal) {
      const hex = swBtn.getAttribute("data-pick-color");
      state.activeModal.pickedColor = hex;
      const inp = document.getElementById("cat-color-input");
      if (inp) inp.value = hex;
      document.querySelectorAll(".color-swatch").forEach((b) => b.classList.toggle("is-selected", b === swBtn));
      return;
    }

    // Category rename / toggle / delete
    const renCat = target.closest("[data-rename-cat]");
    if (renCat) {
      const cid = renCat.getAttribute("data-rename-cat");
      const nextName = window.prompt("New category name:", renCat.getAttribute("data-cat-name") || "");
      if (!nextName || nextName.trim().length < 2) return;
      try {
        if (isSandbox()) SANDBOX.updateCategory(cid, { name: nextName.trim() });
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/categories/${encodeURIComponent(cid)}`, { method: "PATCH", body: { name: nextName.trim() } });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
    const togCat = target.closest("[data-toggle-cat]");
    if (togCat) {
      const cid = togCat.getAttribute("data-toggle-cat");
      try {
        if (isSandbox()) SANDBOX.updateCategory(cid, { isActive: true });
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/categories/${encodeURIComponent(cid)}`, { method: "PATCH", body: { isActive: true } });
        await refreshWorkspace(state.period);
        renderAppModal();
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
    const delCat = target.closest("[data-delete-cat]");
    if (delCat) {
      const cid = delCat.getAttribute("data-delete-cat");
      try {
        if (isSandbox()) SANDBOX.deleteCategory(cid);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/categories/${encodeURIComponent(cid)}`, { method: "DELETE" });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }

    // Pocket set default / delete
    const defPk = target.closest("[data-default-pocket]");
    if (defPk) {
      const pid = defPk.getAttribute("data-default-pocket");
      try {
        if (isSandbox()) SANDBOX.updatePocket(pid, { isDefault: true });
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/pockets/${encodeURIComponent(pid)}`, { method: "PATCH", body: { isDefault: true } });
        await refreshWorkspace(state.period);
        renderAppModal();
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
    const delPk = target.closest("[data-delete-pocket]");
    if (delPk) {
      const pid = delPk.getAttribute("data-delete-pocket");
      try {
        if (isSandbox()) SANDBOX.deletePocket(pid);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/pockets/${encodeURIComponent(pid)}`, { method: "DELETE" });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // Kost manager actions (custom dues, role, remove, regenerate invite, decide join request)
    const editDuesBtn = target.closest("[data-edit-member-dues]");
    if (editDuesBtn && state.activeModal) {
      state.activeModal.editDuesMemberId = editDuesBtn.getAttribute("data-edit-member-dues");
      renderAppModal();
      return;
    }
    if (target.closest("[data-cancel-member-dues]") && state.activeModal) {
      state.activeModal.editDuesMemberId = null;
      renderAppModal();
      return;
    }
    const tierPreset = target.closest("[data-tier-preset]");
    if (tierPreset) {
      const inp = document.getElementById("member-dues-tier-input");
      if (inp) inp.value = tierPreset.getAttribute("data-tier-preset") || "";
      return;
    }
    const resetDuesBtn = target.closest("[data-reset-member-dues]");
    if (resetDuesBtn) {
      const mid = resetDuesBtn.getAttribute("data-reset-member-dues");
      const payload = { customDuesAmount: null, duesTierLabel: "", updateCurrentPeriodUnpaid: true, period: state.period };
      try {
        if (isSandbox()) SANDBOX.updateMemberDues(mid, payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/members/${encodeURIComponent(mid)}/dues`, { method: "PATCH", body: payload });
        if (state.activeModal) state.activeModal.editDuesMemberId = null;
        await refreshWorkspace(state.period);
        renderAppModal();
        toast("Reset resident to Kost default dues.", "success");
      } catch (err) { showModalError(err.message); }
      return;
    }
    const roleBtn = target.closest("[data-set-role]");
    if (roleBtn) {
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/members/${encodeURIComponent(roleBtn.getAttribute("data-set-role"))}/role`, {
          method: "PATCH", body: { role: roleBtn.getAttribute("data-new-role") },
        });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
    const remBtn = target.closest("[data-remove-member]");
    if (remBtn) {
      if (!window.confirm("Deactivate this member? Transaction history stays intact.")) return;
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/members/${encodeURIComponent(remBtn.getAttribute("data-remove-member"))}/deactivate`, { method: "POST" });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
    if (target.closest("[data-regen-invite]")) {
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/invite`, { method: "POST", body: { regenerate: true } });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast("Invite code regenerated.", "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
    const decBtn = target.closest("[data-decide-req]");
    if (decBtn) {
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/requests/${encodeURIComponent(decBtn.getAttribute("data-decide-req"))}/decide`, {
          method: "POST", body: { decision: decBtn.getAttribute("data-decision") },
        });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { toast(err.message, "danger"); }
      return;
    }
  });

  // Input / Select change listeners
  document.addEventListener("change", (e) => {
    const el = e.target;
    if (el.id === "ledger-cat-filter") { state.categoryFilter = el.value; renderMain(); }
    if (el.id === "exp-funding-select") {
      const isAdv = el.value === "MEMBER_ADVANCE";
      document.getElementById("exp-advancer-wrap")?.classList.toggle("hidden", !isAdv);
      const multiPocket = (state.snapshot?.pockets || []).length > 1;
      document.getElementById("exp-pocket-wrap")?.classList.toggle("hidden", isAdv || !multiPocket);
    }
  });

  document.addEventListener("input", (e) => {
    const el = e.target;
    if (el.id === "ledger-search-input") {
      state.searchQuery = el.value;
      const pos = el.selectionStart;
      renderMain();
      const again = document.getElementById("ledger-search-input");
      if (again) { again.focus(); again.setSelectionRange(pos, pos); }
    }
    if (el.id === "join-code-input") {
      previewInviteCode(el.value);
    }
  });

  // Form submissions
  document.addEventListener("submit", async (e) => {
    const form = e.target;
    e.preventDefault();

    // 1. Auth Form (1:1 SHIKAS)
    if (form.id === "auth-form") {
      const email = document.getElementById("auth-email-input").value.trim();
      const password = document.getElementById("auth-password-input").value;
      const displayName = document.getElementById("auth-name-input").value.trim();
      const btn = document.getElementById("auth-submit-btn");
      const errBox = document.getElementById("auth-error-box");
      errBox.classList.add("hidden");
      btn.disabled = true;
      try {
        const endpoint = state.authMode === "register" ? "/api/auth/shizuku/register" : "/api/auth/shizuku/login";
        const body = state.authMode === "register" ? { email, displayName, password } : { email, password };
        const res = await api(endpoint, { method: "POST", body });
        state.user = res.user;
        state.kosts = res.kosts || [];
        state.pendingRequests = res.pendingRequests || [];
        state.lastEventText = "";
        state.vnIndex = 0;
        closeAuthModal();
        if (state.pendingJoinCode) {
          openAppModal("join-kost", { code: state.pendingJoinCode });
          renderChrome();
        } else if (state.kosts.length > 0) {
          await refreshWorkspace(currentCycleKey(state.kosts[0].cycleStartDay || 1), state.kosts[0].id);
        } else {
          state.snapshot = null;
          state.activeTab = "home";
          renderAll();
        }
        toast(`Welcome, ${state.user.displayName}!`, "success");
      } catch (err) {
        const mapped = t().auth.errors[err.code] || err.message || t().auth.errors.INVALID_CREDENTIALS;
        errBox.textContent = `! ${mapped}`;
        errBox.classList.remove("hidden");
      } finally {
        btn.disabled = false;
      }
      return;
    }

    // 2. Record Dues
    if (form.id === "form-record-dues") {
      const fd = new FormData(form);
      const payload = {
        memberId: String(fd.get("memberId")),
        amount: Number(fd.get("amount")),
        period: state.period,
        pocketId: String(fd.get("pocketId") || ""),
        paidDate: String(fd.get("paidDate") || todayIso()),
        note: String(fd.get("note") || ""),
      };
      try {
        if (isSandbox()) SANDBOX.recordPayment(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/payments`, { method: "POST", body: payload });
        state.lastEventText = `Dues recorded: +${money(payload.amount)}.`;
        state.vnIndex = 0;
        closeAppModal();
        await refreshWorkspace(state.period, null, "income");
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 3. Record Expense / Member Advance
    if (form.id === "form-record-expense") {
      const fd = new FormData(form);
      const payload = {
        title: String(fd.get("title") || ""),
        categoryId: String(fd.get("categoryId") || ""),
        amount: Number(fd.get("amount")),
        expenseDate: String(fd.get("expenseDate") || todayIso()),
        fundingSource: String(fd.get("fundingSource") || "DIRECT_CASH"),
        advancedByMemberId: String(fd.get("advancedByMemberId") || ""),
        pocketId: String(fd.get("pocketId") || ""),
        note: String(fd.get("note") || ""),
      };
      try {
        if (isSandbox()) SANDBOX.recordExpense(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/expenses`, { method: "POST", body: payload });
        state.lastEventText = payload.fundingSource === "MEMBER_ADVANCE"
          ? `Member advance recorded: "${payload.title}" (${money(payload.amount)}) — queued in Reimburse.`
          : `Expense recorded: -${money(payload.amount)} for "${payload.title}".`;
        state.vnIndex = 0;
        closeAppModal();
        await refreshWorkspace(state.period, null, "expense");
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 4. Record Split Bill
    if (form.id === "form-record-split") {
      const fd = new FormData(form);
      const splitMode = String(fd.get("splitMode") || "SPLIT_TOTAL");
      const rawAmt = Number(fd.get("amount"));
      const memberIds = fd.getAll("memberIds").map(String);
      const payload = {
        title: String(fd.get("title") || ""),
        period: state.period,
        splitMode,
        totalAmount: splitMode === "SPLIT_TOTAL" ? rawAmt : 0,
        amountPerMember: splitMode === "PER_MEMBER" ? rawAmt : 0,
        memberIds,
      };
      try {
        if (isSandbox()) SANDBOX.createSplitBill(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/charges/additional`, { method: "POST", body: payload });
        state.lastEventText = `Split bill "${payload.title}" added across ${memberIds.length} resident(s).`;
        state.vnIndex = 0;
        closeAppModal();
        await refreshWorkspace(state.period);
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 5. Internal Pocket Transfer
    if (form.id === "form-record-transfer") {
      const fd = new FormData(form);
      const payload = {
        fromPocketId: String(fd.get("fromPocketId")),
        toPocketId: String(fd.get("toPocketId")),
        amount: Number(fd.get("amount")),
        occurredDate: String(fd.get("occurredDate") || todayIso()),
        note: String(fd.get("note") || ""),
      };
      try {
        if (isSandbox()) SANDBOX.recordTransfer(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/transfers`, { method: "POST", body: payload });
        state.lastEventText = `Moved ${money(payload.amount)} between pockets — total kost balance unchanged.`;
        state.vnIndex = 0;
        closeAppModal();
        await refreshWorkspace(state.period);
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 6. Settle Reimbursement
    if (form.id === "form-settle-reimb") {
      const fd = new FormData(form);
      const reimbId = form.getAttribute("data-reimb-id");
      const payload = {
        amount: Number(fd.get("amount")),
        pocketId: String(fd.get("pocketId") || ""),
        paidDate: String(fd.get("paidDate") || todayIso()),
        note: String(fd.get("note") || ""),
      };
      try {
        if (isSandbox()) SANDBOX.settleReimbursement(reimbId, payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/reimbursements/${encodeURIComponent(reimbId)}/settle`, { method: "POST", body: payload });
        state.lastEventText = `Reimbursement disbursed: ${money(payload.amount)}. Operating expense stays free of double-counting.`;
        state.vnIndex = 0;
        closeAppModal();
        await refreshWorkspace(state.period, null, "reimbursed");
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 7. Void Expense
    if (form.id === "form-void-expense") {
      const expId = form.getAttribute("data-exp-id");
      const reason = String(new FormData(form).get("reason") || "");
      try {
        if (isSandbox()) SANDBOX.voidExpense(expId, reason);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/expenses/${encodeURIComponent(expId)}/void`, { method: "POST", body: { reason } });
        closeAppModal();
        await refreshWorkspace(state.period);
        toast("Expense voided & audited.", "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 8. Add Category
    if (form.id === "form-add-category") {
      const fd = new FormData(form);
      const payload = { name: String(fd.get("name") || ""), color: String(fd.get("color") || "#745bc7") };
      try {
        if (isSandbox()) SANDBOX.createCategory(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/categories`, { method: "POST", body: payload });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 9. Add Pocket
    if (form.id === "form-add-pocket") {
      const fd = new FormData(form);
      const payload = { name: String(fd.get("name") || ""), role: String(fd.get("role") || "DAILY"), openingBalance: Number(fd.get("openingBalance") || 0) };
      try {
        if (isSandbox()) SANDBOX.createPocket(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/pockets`, { method: "POST", body: payload });
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 10. Edit Budgets
    if (form.id === "form-edit-budgets") {
      const allocations = [];
      form.querySelectorAll("[data-budget-cat]").forEach((inp) => {
        allocations.push({ categoryId: inp.getAttribute("data-budget-cat"), amount: Number(inp.value) || 0 });
      });
      try {
        if (isSandbox()) SANDBOX.upsertBudgets({ period: state.period, allocations });
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/budgets`, { method: "PUT", body: { period: state.period, allocations } });
        closeAppModal();
        await refreshWorkspace(state.period);
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 11. Reconcile Form
    if (form.id === "reconcile-form") {
      const reported = Number(document.getElementById("reconcile-input").value);
      try {
        if (isSandbox()) {
          const led = state.snapshot.summary.actualBalance;
          const diff = reported - led;
          state.reconcileResult = {
            discrepancy: diff,
            summary: diff === 0 ? "Ledger matches your real account 100%." : diff > 0 ? "Real account is higher than ledger." : "Real account is lower than ledger.",
          };
        } else {
          state.reconcileResult = await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/reconcile`, { method: "POST", body: { reportedBalance: reported } });
        }
        renderMain();
      } catch (err) { toast(err.message, "danger"); }
      return;
    }

    // 12. Cash Adjustment
    if (form.id === "form-adjustment") {
      const fd = new FormData(form);
      const payload = { direction: String(fd.get("direction")), amount: Number(fd.get("amount")), description: String(fd.get("description") || "") };
      try {
        if (isSandbox()) SANDBOX.recordAdjustment(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/adjustments`, { method: "POST", body: payload });
        closeAppModal();
        await refreshWorkspace(state.period);
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 13. Kost Settings
    if (form.id === "form-kost-settings") {
      const fd = new FormData(form);
      const payload = {
        name: String(fd.get("name") || ""),
        monthlyDuesDefault: Number(fd.get("monthlyDuesDefault")),
        cycleStartDay: Number(fd.get("cycleStartDay") || 1),
        cashAccountName: String(fd.get("cashAccountName") || ""),
        paymentInfo: String(fd.get("paymentInfo") || ""),
      };
      if (isHost()) {
        payload.joinPolicy = String(fd.get("joinPolicy") || "AUTO_JOIN");
        payload.accessMode = String(fd.get("accessMode") || "EQUAL_ACCESS");
      }
      try {
        if (isSandbox()) SANDBOX.updateSettings(payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/settings`, { method: "PATCH", body: payload });
        closeAppModal();
        await refreshWorkspace(currentCycleKey(payload.cycleStartDay));
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 13B. Per-Resident Custom Monthly Dues
    if (form.id === "form-member-dues") {
      const mid = form.getAttribute("data-member-id");
      const fd = new FormData(form);
      const rawAmt = String(fd.get("customDuesAmount") || "").trim();
      const payload = {
        customDuesAmount: rawAmt === "" ? null : Number(rawAmt),
        duesTierLabel: String(fd.get("duesTierLabel") || "").trim(),
        updateCurrentPeriodUnpaid: fd.get("updateCurrentPeriodUnpaid") !== null,
        period: state.period,
      };
      try {
        if (isSandbox()) SANDBOX.updateMemberDues(mid, payload);
        else await api(`/api/kosts/${encodeURIComponent(activeKost().id)}/members/${encodeURIComponent(mid)}/dues`, { method: "PATCH", body: payload });
        if (state.activeModal) state.activeModal.editDuesMemberId = null;
        await refreshWorkspace(state.period);
        renderAppModal();
        toast(t().toasts.saved, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 14. Create Kost
    if (form.id === "form-create-kost") {
      const fd = new FormData(form);
      const payload = {
        name: String(fd.get("name") || ""),
        monthlyDuesDefault: Number(fd.get("monthlyDuesDefault")),
        openingBalance: Number(fd.get("openingBalance") || 0),
        cashAccountName: String(fd.get("cashAccountName") || "Main Cash (DANA)"),
        cycleStartDay: Number(fd.get("cycleStartDay") || 1),
        joinPolicy: String(fd.get("joinPolicy") || "AUTO_JOIN"),
        accessMode: String(fd.get("accessMode") || "EQUAL_ACCESS"),
        paymentInfo: String(fd.get("paymentInfo") || ""),
      };
      try {
        const res = await api("/api/kosts", { method: "POST", body: payload });
        state.lastEventText = "";
        state.vnIndex = 0;
        closeAppModal();
        state.activeTab = "cashflow";
        await refreshWorkspace(currentCycleKey(payload.cycleStartDay), res.kost.id);
        toast(`Kost "${res.kost.name}" created!`, "success");
      } catch (err) { showModalError(err.message); }
      return;
    }

    // 15. Join Kost
    if (form.id === "form-join-kost") {
      const code = String(new FormData(form).get("inviteCode") || "").trim().toUpperCase();
      try {
        const res = await api("/api/kosts/join", { method: "POST", body: { inviteCode: code } });
        state.pendingJoinCode = "";
        state.lastEventText = "";
        state.vnIndex = 0;
        closeAppModal();
        if (res.status === "JOINED" || res.status === "ALREADY_MEMBER") {
          state.activeTab = "cashflow";
          await refreshWorkspace(currentCycleKey(res.kost?.cycleStartDay || 1), res.kost.id);
        } else {
          const listRes = await api("/api/kosts");
          state.pendingRequests = listRes.pendingRequests || [];
          renderAll();
        }
        toast(res.message || "Request submitted.", "success");
      } catch (err) { showModalError(err.message); }
    }
  });

  // ESC closes active overlays
  window.addEventListener("keydown", (e) => {
    if (e.key !== "Escape") return;
    if (!document.getElementById("auth-modal-backdrop").classList.contains("hidden")) { closeAuthModal(); return; }
    if (!document.getElementById("app-modal-backdrop").classList.contains("hidden")) { closeAppModal(); return; }
    if (!document.getElementById("account-drawer-backdrop").classList.contains("hidden")) { closeAccountDrawer(); }
  });

  // ==========================================================================
  // Handle Google OAuth #shizuku_token=... Callback & Initial Boot
  // ==========================================================================
  async function handleOAuthHash() {
    if (!window.location.hash || !window.location.hash.includes("shizuku_token=")) return;
    const params = new URLSearchParams(window.location.hash.slice(1));
    const token = params.get("shizuku_token");
    if (!token) return;
    history.replaceState(null, "", window.location.pathname + window.location.search);
    try {
      const res = await api("/api/auth/shizuku/exchange", { method: "POST", body: { token } });
      state.user = res.user;
      state.kosts = res.kosts || [];
      state.pendingRequests = res.pendingRequests || [];
      if (state.pendingJoinCode) {
        renderAll();
        openAppModal("join-kost", { code: state.pendingJoinCode });
      } else if (state.kosts.length > 0) {
        await refreshWorkspace(currentCycleKey(state.kosts[0].cycleStartDay || 1), state.kosts[0].id);
      } else {
        state.snapshot = null;
        renderAll();
      }
      toast(`Signed in as ${state.user.displayName}`, "success");
    } catch (err) {
      openAuthModal("signin", err.message);
    }
  }

  // Initial render
  renderAll();
  handleOAuthHash();

  if (BOOT.oauthError) {
    const mapped = t().auth.errors[BOOT.oauthError] || BOOT.oauthError;
    openAuthModal("signin", mapped);
  } else if (BOOT.initialAuthModal && !state.user) {
    openAuthModal(BOOT.initialAuthModal);
  } else if (state.pendingJoinCode) {
    if (!state.user) {
      openAuthModal("signin");
    } else {
      openAppModal("join-kost", { code: state.pendingJoinCode });
    }
  }
})();
