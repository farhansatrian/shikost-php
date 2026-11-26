/**
 * SHIKOST (雫) — Client Controller
 * Handles SHIZUKU ID OAuth hash exchange, multi-kost onboarding, reactive tabs,
 * Kost Liquid Vessel synchronization, 1-tap ergonomic actions, privacy mask, & VN toasts.
 */
(() => {
  const BOOT = window.SHIKOST_BOOT || {};
  const PRIVACY_KEY = "shikost_privacy_v1";
  const RAIN_KEY = "shikost_rain_v1";

  let privacyOn = localStorage.getItem(PRIVACY_KEY) === "1";
  let rainOn = localStorage.getItem(RAIN_KEY) !== "0";
  let currentTab = "overview";
  let vesselMode = "dues"; // "dues" | "health"
  let vesselInstance = null;
  let state = BOOT.snapshot || null;
  let activeKostId = BOOT.kostId || "";
  let activePeriod = BOOT.period || "";
  let auditPage = 1;

  // ---------------------------------------------------------------------------
  // Formatting & Visual Helpers
  // ---------------------------------------------------------------------------
  function escHtml(str) {
    return String(str ?? "")
      .replace(/&/g, "&amp;")
      .replace(/</g, "&lt;")
      .replace(/>/g, "&gt;")
      .replace(/"/g, "&quot;")
      .replace(/'/g, "&#39;");
  }

  function formatRp(num) {
    const n = Math.round(Number(num) || 0);
    const neg = n < 0;
    const abs = Math.abs(n).toLocaleString("id-ID");
    return `${neg ? "-Rp" : "Rp"}${abs}`;
  }

  function moneyText(num) {
    return privacyOn ? "Rp ••••••" : formatRp(num);
  }

  function moneySpan(num, extraClass = "") {
    return `<span class="font-mono-num money-val ${extraClass}" data-money="${Math.round(Number(num) || 0)}">${escHtml(moneyText(num))}</span>`;
  }

  function applyPrivacyToDom() {
    document.body.classList.toggle("privacy-on", privacyOn);
    const btn = document.getElementById("privacy-toggle-btn");
    if (btn) btn.classList.toggle("active", privacyOn);
    document.querySelectorAll(".money-val[data-money]").forEach((el) => {
      el.textContent = moneyText(el.dataset.money);
    });
  }

  function applyRainToDom() {
    document.body.classList.toggle("rain-off", !rainOn);
    const btn = document.getElementById("rain-toggle-btn");
    if (btn) btn.classList.toggle("active", rainOn);
  }

  function toast(message, tone = "iris") {
    const wrap = document.getElementById("shikost-toast-wrap");
    if (!wrap) return;
    const el = document.createElement("div");
    el.className = "vn-dialogue shk-toast";
    const arrowColor =
      tone === "emerald" ? "var(--shk-emerald)" : tone === "rose" ? "var(--shk-rose)" : "var(--shk-iris)";
    el.innerHTML = `<span class="animate-vn-cursor font-mono font-bold" style="color:${arrowColor};">▶</span><span>${escHtml(message)}</span>`;
    wrap.appendChild(el);
    window.setTimeout(() => {
      el.style.opacity = "0";
      el.style.transition = "opacity 0.2s ease";
      window.setTimeout(() => el.remove(), 220);
    }, 3400);
  }

  async function api(url, method = "GET", body = null) {
    const opts = {
      method,
      credentials: "same-origin",
      headers: { Accept: "application/json" },
    };
    if (body !== null) {
      opts.headers["Content-Type"] = "application/json";
      opts.body = JSON.stringify(body);
    }
    const res = await fetch(url, opts);
    const data = await res.json().catch(() => ({}));
    if (!res.ok) {
      const err = new Error(data.message || data.error || "Permintaan gagal.");
      err.code = data.error || "REQUEST_FAILED";
      err.status = res.status;
      throw err;
    }
    return data;
  }

  function shiftPeriodStr(period, delta) {
    const [y, m] = period.split("-").map(Number);
    let total = y * 12 + (m - 1) + delta;
    const ny = Math.floor(total / 12);
    const nm = (total % 12) + 1;
    return `${String(ny).padStart(4, "0")}-${String(nm).padStart(2, "0")}`;
  }

  function makeIdemKey(prefix) {
    return `${prefix}_${Date.now()}_${Math.random().toString(36).slice(2, 8)}`;
  }

  // ---------------------------------------------------------------------------
  // 0. SHIZUKU Google OAuth Hash Token Exchange (#shizuku_token=<jwt>)
  // ---------------------------------------------------------------------------
  async function consumeShizukuHashToken() {
    const rawHash = window.location.hash || "";
    if (!rawHash || rawHash.length < 2) return false;
    const params = new URLSearchParams(rawHash.slice(1));
    const token = (params.get("shizuku_token") || "").trim();
    if (!token) return false;

    // Immediately scrub token from browser URL bar
    const cleanUrl = window.location.pathname + window.location.search;
    window.history.replaceState(null, "", cleanUrl);

    try {
      toast("Memverifikasi sesi SHIZUKU ID...", "iris");
      await api("/api/auth/shizuku/exchange", "POST", { token });
      window.location.href = cleanUrl || "/";
      return true;
    } catch (err) {
      const errBox = document.getElementById("auth-error-box");
      if (errBox) {
        errBox.textContent = err.message || "Gagal memverifikasi token SHIZUKU ID.";
        errBox.classList.remove("hidden");
      }
      toast("Gagal verifikasi SHIZUKU ID.", "rose");
      return false;
    }
  }

  // ---------------------------------------------------------------------------
  // 1. Global Header Controls (Drawer, Privacy, Rain, Kost Switcher, Logout)
  // ---------------------------------------------------------------------------
  applyPrivacyToDom();
  applyRainToDom();

  document.getElementById("privacy-toggle-btn")?.addEventListener("click", () => {
    privacyOn = !privacyOn;
    localStorage.setItem(PRIVACY_KEY, privacyOn ? "1" : "0");
    applyPrivacyToDom();
    toast(privacyOn ? "Mode privasi aktif: nominal disamarkan." : "Nominal kas ditampilkan kembali.");
  });

  document.getElementById("rain-toggle-btn")?.addEventListener("click", () => {
    rainOn = !rainOn;
    localStorage.setItem(RAIN_KEY, rainOn ? "1" : "0");
    applyRainToDom();
  });

  const drawer = document.getElementById("shikost-drawer");
  const openDrawer = () => {
    if (!drawer) return;
    drawer.classList.remove("hidden");
    drawer.setAttribute("aria-hidden", "false");
    document.getElementById("drawer-open-btn")?.setAttribute("aria-expanded", "true");
    document.body.style.overflow = "hidden";
  };
  const closeDrawer = () => {
    if (!drawer) return;
    drawer.classList.add("hidden");
    drawer.setAttribute("aria-hidden", "true");
    document.getElementById("drawer-open-btn")?.setAttribute("aria-expanded", "false");
    document.body.style.overflow = "";
  };
  document.getElementById("drawer-open-btn")?.addEventListener("click", openDrawer);
  document.getElementById("header-user-pill")?.addEventListener("click", openDrawer);
  document.getElementById("drawer-close-btn")?.addEventListener("click", closeDrawer);

  document.getElementById("kost-switcher")?.addEventListener("change", async (e) => {
    const val = e.target.value;
    if (val === "__manage__") {
      window.location.href = "/kosts";
      return;
    }
    try {
      await api("/api/kosts/select", "POST", { kostId: val });
      window.location.href = `/?kost=${encodeURIComponent(val)}`;
    } catch (err) {
      toast(err.message, "rose");
    }
  });

  document.querySelectorAll("[data-logout-btn]").forEach((btn) => {
    btn.addEventListener("click", async () => {
      btn.disabled = true;
      await api("/api/auth/logout", "POST").catch(() => {});
      window.location.href = "/login";
    });
  });

  // ---------------------------------------------------------------------------
  // 2. Auth Page Controller
  // ---------------------------------------------------------------------------
  function initAuthPage() {
    const form = document.getElementById("shikost-auth-form");
    if (!form) return;

    const errBox = document.getElementById("auth-error-box");
    const nameWrap = document.getElementById("auth-name-wrap");
    const titleEl = document.getElementById("auth-title");
    const bandEl = document.getElementById("auth-band-label");
    const submitBtn = document.getElementById("auth-submit-btn");
    const tabBtns = document.querySelectorAll("[data-auth-tab]");

    const errorCopy = (code) => {
      switch (code) {
        case "INVALID_EMAIL":
          return "Masukkan alamat email SHIZUKU ID yang valid.";
        case "SHORT_PASSWORD":
          return "Kata sandi minimal 6 karakter.";
        case "ACCOUNT_NOT_FOUND":
          return "Akun SHIZUKU ID belum terdaftar. Silakan klik tab Daftar Baru.";
        case "EMAIL_EXISTS":
          return "Email ini sudah terdaftar di SHIZUKU ID. Silakan masuk.";
        case "INVALID_CREDENTIALS":
          return "Email atau kata sandi salah. Jika dulu daftar via Google, gunakan tombol Lanjutkan dengan Google.";
        case "SHIZUKU_UNREACHABLE":
          return "Server SHIZUKU ID tidak terjangkau saat ini. Pastikan layanan SHIZUKU aktif.";
        case "GOOGLE_CANCELLED":
          return "Login dengan Google dibatalkan.";
        case "GOOGLE_EMAIL_UNVERIFIED":
          return "Email akun Google wajib sudah terverifikasi.";
        case "GOOGLE_AUTH_FAILED":
          return "Gagal menyelesaikan login Google. Silakan coba lagi.";
        default:
          return "Autentikasi gagal. Periksa kembali email & kata sandi.";
      }
    };

    const showErr = (codeOrMsg) => {
      if (!codeOrMsg) {
        errBox.classList.add("hidden");
        errBox.textContent = "";
      } else {
        errBox.textContent = errorCopy(codeOrMsg);
        errBox.classList.remove("hidden");
      }
    };

    const setMode = (nextMode) => {
      form.dataset.mode = nextMode;
      const isReg = nextMode === "register";
      nameWrap.classList.toggle("hidden", !isReg);
      titleEl.textContent = isReg ? "BUAT SHIZUKU ID" : "MASUK KE SHIKOST";
      bandEl.textContent = isReg ? "DAFTAR AKUN" : "MASUK";
      submitBtn.textContent = isReg ? "DAFTAR & MASUK SHIKOST" : "MASUK DENGAN SHIZUKU ID";
      tabBtns.forEach((b) => {
        const active = b.dataset.authTab === nextMode;
        b.style.background = active ? "var(--shk-iris)" : "#fff";
        b.style.color = active ? "#fff" : "var(--shk-muted)";
      });
      showErr("");
    };

    tabBtns.forEach((b) => b.addEventListener("click", () => setMode(b.dataset.authTab)));
    if (form.dataset.oauthError) showErr(form.dataset.oauthError);

    form.addEventListener("submit", async (e) => {
      e.preventDefault();
      showErr("");
      const mode = form.dataset.mode || "login";
      const email = (document.getElementById("auth-email")?.value || "").trim();
      const password = document.getElementById("auth-password")?.value || "";
      const displayName = (document.getElementById("auth-display-name")?.value || "").trim();

      if (!email || !email.includes("@")) return showErr("INVALID_EMAIL");
      if (password.length < 6) return showErr("SHORT_PASSWORD");

      submitBtn.disabled = true;
      try {
        const endpoint = mode === "register" ? "/api/auth/shizuku/register" : "/api/auth/shizuku/login";
        await api(endpoint, "POST", { email, password, displayName });
        const joinCode = form.dataset.joinCode || "";
        window.location.href = joinCode ? `/?join=${encodeURIComponent(joinCode)}` : "/";
      } catch (err) {
        showErr(err.code || err.message);
      } finally {
        submitBtn.disabled = false;
      }
    });

    // Optional dev-only quick login buttons (only rendered when APP_ENV=development & DEV_LOCAL_AUTH=true)
    document.querySelectorAll("[data-dev-login]").forEach((btn) => {
      btn.addEventListener("click", async () => {
        btn.disabled = true;
        try {
          await api("/api/auth/dev-login", "POST", {
            email: btn.dataset.devLogin,
            displayName: btn.dataset.devName,
          });
          const joinCode = form.dataset.joinCode || "";
          window.location.href = joinCode ? `/?join=${encodeURIComponent(joinCode)}` : "/";
        } catch (err) {
          showErr(err.code || err.message);
          btn.disabled = false;
        }
      });
    });
  }

  // ---------------------------------------------------------------------------
  // 3. Onboarding Page Controller (Create Kost & Join Kost)
  // ---------------------------------------------------------------------------
  function initOnboardingPage() {
    const createForm = document.getElementById("create-kost-form");
    if (createForm) {
      createForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        const errBox = document.getElementById("create-kost-err");
        const btn = document.getElementById("create-kost-btn");
        errBox.classList.add("hidden");
        btn.disabled = true;
        try {
          const res = await api("/api/kosts", "POST", {
            name: document.getElementById("create-kost-name").value.trim(),
            cashAccountName: document.getElementById("create-cash-name").value.trim(),
            cashProvider: document.getElementById("create-cash-provider").value.trim(),
            openingBalance: Number(document.getElementById("create-opening-balance").value || 0),
            monthlyDuesDefault: Number(document.getElementById("create-dues-default").value || 150000),
            joinPolicy: document.getElementById("create-join-policy").value,
          });
          toast("Ruang kost berhasil dibuat!", "emerald");
          window.location.href = `/?kost=${encodeURIComponent(res.kost.id)}`;
        } catch (err) {
          errBox.textContent = err.message;
          errBox.classList.remove("hidden");
          btn.disabled = false;
        }
      });
    }

    const joinForm = document.getElementById("join-kost-form");
    if (joinForm) {
      joinForm.addEventListener("submit", async (e) => {
        e.preventDefault();
        const msgBox = document.getElementById("join-kost-msg");
        const btn = document.getElementById("join-kost-btn");
        msgBox.classList.add("hidden");
        btn.disabled = true;
        try {
          const res = await api("/api/kosts/join", "POST", {
            inviteCode: document.getElementById("join-code-input").value.trim(),
          });
          if (res.status === "JOINED" || res.status === "ALREADY_MEMBER") {
            toast(res.message || "Berhasil bergabung ke kost!", "emerald");
            window.location.href = `/?kost=${encodeURIComponent(res.kost.id)}`;
          } else {
            msgBox.className = "info-box mb-3";
            msgBox.textContent = res.message;
            msgBox.classList.remove("hidden");
            toast("Permintaan gabung dikirim ke Host!", "iris");
            btn.disabled = false;
          }
        } catch (err) {
          msgBox.className = "alert-box mb-3";
          msgBox.textContent = err.message;
          msgBox.classList.remove("hidden");
          btn.disabled = false;
        }
      });
    }
  }

  // ---------------------------------------------------------------------------
  // 4. Main Workspace Controller
  // ---------------------------------------------------------------------------
  function roleBadgeHtml(role) {
    const cls = role === "HOST" ? "badge-magenta" : role === "CO_HOST" ? "badge-iris" : "badge-rain";
    return `<span class="shk-badge ${cls}">${escHtml(role)}</span>`;
  }

  function statusBadgeHtml(status) {
    switch (status) {
      case "PAID":
      case "LUNAS":
      case "SETTLED":
      case "CONFIRMED":
        return `<span class="shk-badge badge-emerald">${escHtml(status === "PAID" ? "LUNAS" : status === "SETTLED" ? "LUNAS" : status)}</span>`;
      case "PARTIALLY_PAID":
      case "CICILAN":
      case "PARTIALLY_SETTLED":
        return `<span class="shk-badge badge-amber">CICILAN</span>`;
      case "OUTSTANDING":
        return `<span class="shk-badge badge-magenta">BELUM CAIR</span>`;
      case "REJECTED":
      case "CANCELLED":
        return `<span class="shk-badge badge-rose">DIBATALKAN</span>`;
      case "PENDING":
        return `<span class="shk-badge badge-amber">PENDING</span>`;
      default:
        return `<span class="shk-badge badge-muted">BELUM BAYAR</span>`;
    }
  }

  function updateVesselDisplay() {
    if (!state) return;
    const s = state.summary;
    const modeBtn = document.getElementById("vessel-mode-btn");
    const moodLbl = document.getElementById("vessel-mood-label");
    const pctEl = document.getElementById("vessel-pct-text");
    const detEl = document.getElementById("vessel-detail-text");

    let ratio = s.duesRatio;
    let mood = s.vesselMood;
    let isDeficit = false;

    if (vesselMode === "health") {
      const denom = Math.max(s.duesTarget, s.actualBalance + s.outstandingReimbursement, 1);
      ratio = Math.max(0, Math.min(100, Math.round((s.netCashAvailableAfterReimb / denom) * 100)));
      isDeficit = s.netCashAvailableAfterReimb < 0;
      mood = isDeficit ? "drained" : ratio >= 65 ? "calm" : ratio >= 30 ? "balanced" : "drained";
      if (modeBtn) modeBtn.textContent = "MODE: KAS";
      if (pctEl) pctEl.textContent = isDeficit ? "DEFISIT KAS" : `${ratio}% SEHAT`;
      if (detEl) {
        detEl.textContent = privacyOn
          ? "Nominal disembunyikan"
          : `Saldo bersih ${formatRp(s.netCashAvailableAfterReimb)} (utang ${formatRp(s.outstandingReimbursement)})`;
      }
    } else {
      if (modeBtn) modeBtn.textContent = "MODE: IURAN";
      if (pctEl) pctEl.textContent = s.isAllClear ? "100% CLEAR ✦" : `${Math.round(s.duesRatio)}% TERKUMPUL`;
      if (detEl) detEl.textContent = `${s.paidMembersCount}/${s.activeMembersCount} penghuni lunas bulan ini`;
    }

    if (moodLbl) {
      moodLbl.textContent = mood === "calm" ? "AMAN" : mood === "drained" ? "MENIPIS" : mood === "balanced" ? "CUKUP" : "KOSONG";
    }
    if (vesselInstance) {
      vesselInstance.setState({ ratio, mood, isDeficit });
    }
  }

  function renderAllPanels() {
    if (!state) return;
    const s = state.summary;
    const actorRole = state.actor.role;
    const isHost = actorRole === "HOST";
    const isManager = isHost || actorRole === "CO_HOST";

    // Role visibility toggles
    document.querySelectorAll(".host-only").forEach((el) => el.classList.toggle("hidden", !isHost));
    document.querySelectorAll(".manager-only").forEach((el) => el.classList.toggle("hidden", !isManager));
    document.querySelectorAll(".member-only-note").forEach((el) => el.classList.toggle("hidden", isManager));

    // Period & Badges
    const periodLbl = document.getElementById("period-current-label");
    if (periodLbl) periodLbl.textContent = state.periodLabel;

    const reimbBadge = document.getElementById("tab-reimb-badge");
    if (reimbBadge) {
      reimbBadge.textContent = String(s.outstandingReimbursementCount);
      reimbBadge.classList.toggle("hidden", s.outstandingReimbursementCount === 0);
    }

    const reqBadge = document.getElementById("tab-req-badge");
    if (reqBadge) {
      reqBadge.textContent = String(s.pendingJoinRequestsCount);
      reqBadge.classList.toggle("hidden", s.pendingJoinRequestsCount === 0);
    }

    // Overview KPIs
    const setMoney = (id, val) => {
      const el = document.getElementById(id);
      if (el) {
        el.dataset.money = String(val);
        el.textContent = moneyText(val);
      }
    };
    setMoney("kpi-actual-balance", s.actualBalance);
    setMoney("kpi-dues-collected", s.duesCollected);
    setMoney("kpi-dues-target", s.duesTarget);
    setMoney("kpi-period-in", s.periodCashInflow);
    setMoney("kpi-period-out", s.periodCashOutflow);
    setMoney("kpi-period-opex", s.periodOperatingExpense);
    setMoney("kpi-reimb-debt", s.outstandingReimbursement);

    const netWrap = document.getElementById("kpi-net-after-reimb");
    if (netWrap) {
      netWrap.innerHTML = `Saldo bersih setelah kewajiban reimburse: <strong>${moneySpan(s.netCashAvailableAfterReimb)}</strong>`;
    }
    const debtEl = document.getElementById("kpi-reimb-debt");
    if (debtEl) {
      debtEl.classList.toggle("text-rose", s.outstandingReimbursement > 0);
      debtEl.classList.toggle("text-emerald", s.outstandingReimbursement === 0);
    }
    const rcEl = document.getElementById("kpi-reimb-count");
    if (rcEl) rcEl.textContent = `${s.outstandingReimbursementCount} klaim menunggu cair`;

    // Gamification bar
    document.getElementById("gamification-clear-badge")?.classList.toggle("hidden", !s.isAllClear);
    const ratioEl = document.getElementById("gamification-member-ratio");
    if (ratioEl) ratioEl.textContent = `${s.paidMembersCount}/${s.activeMembersCount} Penghuni Lunas — ${s.duesRatio}%`;
    const fillEl = document.getElementById("gamification-liquid-fill");
    if (fillEl) {
      fillEl.style.width = `${Math.min(100, Math.max(0, s.duesRatio))}%`;
      fillEl.classList.toggle("fill-safe", s.duesRatio >= 75);
    }

    updateVesselDisplay();

    // Overview Members & Streaks
    const ovMembers = document.getElementById("overview-members-list");
    if (ovMembers) {
      ovMembers.innerHTML = state.activeMembers.length
        ? state.activeMembers
            .map((m) => {
              const streakTag = m.streak > 0 ? `<span class="shk-badge badge-rain">✦ ${m.streak} bln streak</span>` : "";
              const payBtn =
                m.periodRemaining > 0
                  ? `<button type="button" class="vn-btn-action btn-sm" data-quick-pay-member="${escHtml(m.id)}" data-quick-pay-amount="${m.periodRemaining}">Bayar ${moneyText(m.periodRemaining)}</button>`
                  : "";
              return `
                <div class="vn-cmd item-card row-sm">
                  <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-15">
                      <span class="font-semibold text-sm">${escHtml(m.displayName)}</span>
                      ${roleBadgeHtml(m.role)}
                      ${streakTag}
                    </div>
                    <p class="text-xs text-muted mt-1">
                      Terbayar ${moneySpan(m.periodPaid)} / ${moneySpan(m.periodBilled)}
                    </p>
                  </div>
                  <div class="flex items-center gap-2 shrink-0">
                    ${statusBadgeHtml(m.periodStatus)}
                    ${payBtn}
                  </div>
                </div>`;
            })
            .join("")
        : `<p class="text-xs text-muted">Belum ada anggota aktif.</p>`;
    }

    // Overview Recent Movements
    const ovMov = document.getElementById("overview-movements-list");
    if (ovMov) {
      const recent = [...state.report.movements].reverse().slice(0, 6);
      ovMov.innerHTML = recent.length
        ? recent
            .map(
              (mv) => `
              <div class="vn-cmd item-card row-sm">
                <div class="min-w-0">
                  <p class="text-sm font-semibold truncate">${escHtml(mv.description)}</p>
                  <p class="font-mono text-xs text-muted mt-1">${escHtml(mv.date)} · ${escHtml(mv.actorName)}</p>
                </div>
                <span class="font-mono-num text-sm font-bold shrink-0 ${mv.direction === "IN" ? "text-emerald" : "text-magenta"}">
                  ${mv.direction === "IN" ? "+" : "-"}${moneySpan(mv.amount)}
                </span>
              </div>`
            )
            .join("")
        : `<p class="text-xs text-muted">Belum ada mutasi kas di periode ${escHtml(state.periodLabel)}.</p>`;
    }

    // TAB 2: Iuran Charges & Payments
    const chgList = document.getElementById("iuran-charges-list");
    if (chgList) {
      chgList.innerHTML = state.charges.length
        ? state.charges
            .map((c) => {
              const streak = c.streak > 0 ? `<span class="shk-badge badge-rain">✦ ${c.streak} bln</span>` : "";
              const kindBadge = c.kind === "ADDITIONAL" ? `<span class="shk-badge badge-magenta">TAMBAHAN</span>` : "";
              const payAction =
                c.remainingAmount > 0
                  ? `<button type="button" class="vn-btn-band btn-sm" data-quick-pay-member="${escHtml(c.memberId)}" data-quick-pay-charge="${escHtml(c.id)}" data-quick-pay-amount="${c.remainingAmount}">Bayar Sisa (${moneyText(c.remainingAmount)})</button>`
                  : "";
              return `
                <div class="vn-cmd item-card row-sm">
                  <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-15">
                      <span class="font-semibold text-sm">${escHtml(c.memberName)}</span>
                      ${kindBadge}
                      ${streak}
                      ${statusBadgeHtml(c.status)}
                    </div>
                    <p class="text-xs text-muted mt-1">${escHtml(c.title)} · Terbayar ${moneySpan(c.allocatedAmount)} dari ${moneySpan(c.amount)}</p>
                  </div>
                  <div class="flex items-center gap-2 shrink-0">${payAction}</div>
                </div>`;
            })
            .join("")
        : `<p class="text-xs text-muted">Belum ada tagihan pada periode ${escHtml(state.periodLabel)}. ${isManager ? 'Klik "Terbitkan Tagihan Bulan Ini" di atas.' : ""}</p>`;
    }

    const payList = document.getElementById("iuran-payments-list");
    if (payList) {
      payList.innerHTML = state.payments.length
        ? state.payments
            .map(
              (p) => `
              <div class="vn-cmd item-card row-sm">
                <div class="min-w-0">
                  <div class="flex flex-wrap items-center gap-15">
                    <span class="font-semibold text-sm">${escHtml(p.memberName)}</span>
                    ${statusBadgeHtml(p.status)}
                  </div>
                  <p class="font-mono text-xs text-muted mt-1">${escHtml(p.paidDate)}${p.note ? " · " + escHtml(p.note) : ""}</p>
                </div>
                <div class="flex items-center gap-2 shrink-0">
                  <span class="font-mono-num text-sm font-bold text-emerald">+${moneySpan(p.amount)}</span>
                  ${p.status === "PENDING" ? `<button type="button" class="vn-btn-action btn-emerald btn-sm" data-confirm-payment="${escHtml(p.id)}">Konfirmasi</button>` : ""}
                </div>
              </div>`
            )
            .join("")
        : `<p class="text-xs text-muted">Belum ada pembayaran iuran tercatat di periode ini.</p>`;
    }

    // TAB 3: Belanja / Expenses & Categories
    const expList = document.getElementById("expenses-list");
    if (expList) {
      expList.innerHTML = state.expenses.length
        ? state.expenses
            .map((e) => {
              const srcBadge =
                e.fundingSource === "MEMBER_ADVANCE"
                  ? `<span class="shk-badge badge-magenta">TALANGAN: ${escHtml(e.advancerName)}</span>`
                  : `<span class="shk-badge badge-rain">KAS LANGSUNG</span>`;
              const canVoid = e.status !== "REJECTED" && e.reimbursementSettled === 0;
              return `
                <div class="vn-cmd item-card row-sm">
                  <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-15">
                      <span class="font-semibold text-sm">${escHtml(e.title)}</span>
                      <span class="shk-badge badge-iris">${escHtml(e.categoryName)}</span>
                      ${srcBadge}
                      ${e.status !== "CONFIRMED" ? statusBadgeHtml(e.status) : ""}
                    </div>
                    <p class="font-mono text-xs text-muted mt-1">
                      ${escHtml(e.expenseDate)} · dicatat ${escHtml(e.recorderName || "-")}${e.note ? " · " + escHtml(e.note) : ""}
                    </p>
                  </div>
                  <div class="flex items-center gap-2 shrink-0">
                    <span class="font-mono-num text-sm font-bold ${e.status === "REJECTED" ? "text-muted" : "text-magenta"}" style="${e.status === "REJECTED" ? "text-decoration:line-through;" : ""}">
                      ${moneySpan(e.amount)}
                    </span>
                    ${canVoid ? `<button type="button" class="vn-btn-action btn-danger btn-sm" data-open-void="${escHtml(e.id)}" data-void-title="${escHtml(e.title)}" data-void-amount="${e.amount}">Batal</button>` : ""}
                  </div>
                </div>`;
            })
            .join("")
        : `<p class="text-xs text-muted">Belum ada transaksi belanja pada periode ${escHtml(state.periodLabel)}.</p>`;
    }

    const catList = document.getElementById("categories-list");
    if (catList) {
      catList.innerHTML = state.categories
        .map(
          (c) => `
          <button type="button" class="shk-chip ${c.isActive ? "active" : ""}" data-toggle-cat="${escHtml(c.id)}" data-cat-active="${c.isActive ? "1" : "0"}" title="Klik untuk aktif/nonaktifkan kategori">
            ${escHtml(c.name)} ${c.isActive ? "✓" : "(nonaktif)"}
          </button>`
        )
        .join("");
    }

    // TAB 4: Reimbursements
    const remList = document.getElementById("reimbursements-list");
    if (remList) {
      remList.innerHTML = state.reimbursements.length
        ? state.reimbursements
            .map((r) => {
              const settleBtn =
                r.remainingAmount > 0 && r.status !== "CANCELLED"
                  ? `<button type="button" class="vn-btn-band btn-sm" data-open-settle="${escHtml(r.id)}" data-settle-title="${escHtml(r.expenseTitle)}" data-settle-beneficiary="${escHtml(r.beneficiaryName)}" data-settle-remaining="${r.remainingAmount}">Cairkan (${moneyText(r.remainingAmount)})</button>`
                  : "";
              return `
                <div class="vn-cmd item-card row-sm">
                  <div class="min-w-0">
                    <div class="flex flex-wrap items-center gap-15">
                      <span class="font-semibold text-sm">${escHtml(r.expenseTitle)}</span>
                      <span class="shk-badge badge-iris">${escHtml(r.categoryName)}</span>
                      ${statusBadgeHtml(r.status)}
                    </div>
                    <p class="text-xs text-muted mt-1">
                      Penalang: <strong>${escHtml(r.beneficiaryName)}</strong> · ${escHtml(r.expenseDate)} · Dicairkan ${moneySpan(r.settledAmount)} / ${moneySpan(r.totalAmount)}
                    </p>
                  </div>
                  <div class="flex items-center gap-2 shrink-0">
                    ${r.remainingAmount > 0 && r.status !== "CANCELLED" ? `<span class="font-mono-num text-sm font-bold text-rose">Sisa ${moneySpan(r.remainingAmount)}</span>` : ""}
                    ${settleBtn}
                  </div>
                </div>`;
            })
            .join("")
        : `<p class="text-xs text-muted">Tidak ada klaim reimbursement. Semua dana talangan bersih!</p>`;
    }

    // TAB 5: Budgets
    const b = state.budget;
    const bBadge = document.getElementById("budget-overall-badge");
    if (bBadge) bBadge.textContent = `${b.overallPercent}% TERPAKAI`;

    const bSummary = document.getElementById("budget-summary-box");
    if (bSummary) {
      const fillCls = b.isOverBudget ? "fill-over" : b.overallPercent >= 80 ? "fill-warn" : "fill-safe";
      bSummary.innerHTML = `
        <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
          <span class="font-mono text-xs font-bold uppercase text-iris">TOTAL PAGU ${escHtml(b.periodLabel)}</span>
          <span class="font-mono text-xs font-bold ${b.isOverBudget ? "text-rose" : "text-ink"}">
            Terpakai ${moneySpan(b.totalRealized)} / ${moneySpan(b.totalBudget)}
          </span>
        </div>
        <div class="liquid-track"><div class="liquid-fill ${fillCls}" style="width:${Math.min(100, b.overallPercent)}%;"></div></div>
        <p class="text-xs text-muted mt-2">
          ${b.totalBudget === 0 ? "Pagu anggaran bulan ini belum ditetapkan." : b.isOverBudget ? `Melebihi pagu sebesar ${moneySpan(Math.abs(b.totalRemaining))}` : `Sisa pagu aman sebesar ${moneySpan(b.totalRemaining)}`}
        </p>`;
    }

    const bList = document.getElementById("budget-categories-list");
    if (bList) {
      bList.innerHTML = b.categories
        .map((c) => {
          const fillCls = c.status === "OVER_BUDGET" ? "fill-over" : c.status === "NEAR_LIMIT" ? "fill-warn" : "fill-safe";
          const stBadge =
            c.status === "OVER_BUDGET"
              ? `<span class="shk-badge badge-rose">OVER +${moneyText(c.overBudgetAmount)}</span>`
              : c.status === "NEAR_LIMIT"
                ? `<span class="shk-badge badge-amber">HAMPIR BATAS</span>`
                : c.status === "SAFE"
                  ? `<span class="shk-badge badge-emerald">AMAN</span>`
                  : `<span class="shk-badge badge-muted">BELUM DISET</span>`;
          return `
            <div class="vn-cmd p-4">
              <div class="flex flex-wrap items-center justify-between gap-2 mb-2">
                <div class="flex items-center gap-2">
                  <span class="font-semibold text-sm">${escHtml(c.name)}</span>
                  ${stBadge}
                </div>
                <span class="font-mono text-xs">
                  ${moneySpan(c.realizedAmount)} / ${c.budgetAmount > 0 ? moneySpan(c.budgetAmount) : "—"} (${c.percentUsed}%)
                </span>
              </div>
              <div class="liquid-track"><div class="liquid-fill ${fillCls}" style="width:${Math.min(100, c.percentUsed)}%;"></div></div>
            </div>`;
        })
        .join("");
    }

    const bInputs = document.getElementById("budget-inputs-grid");
    if (bInputs) {
      bInputs.innerHTML = state.categories
        .filter((c) => c.isActive)
        .map((c) => {
          const match = b.categories.find((bc) => bc.categoryId === c.id);
          const val = match ? match.budgetAmount : 0;
          return `
            <div>
              <label class="shk-label">${escHtml(c.name)} (Rp)</label>
              <input type="number" min="0" step="1" data-budget-cat="${escHtml(c.id)}" value="${val}" class="shk-input font-mono-num" />
            </div>`;
        })
        .join("");
    }

    // TAB 6: Reports & CSV links
    const r = state.report;
    const baseCsv = `/api/kosts/${encodeURIComponent(activeKostId)}/reports/export.csv?period=${encodeURIComponent(activePeriod)}`;
    const setHref = (id, type) => {
      const a = document.getElementById(id);
      if (a) a.href = `${baseCsv}&type=${type}`;
    };
    setHref("csv-export-ledger", "cash-ledger");
    setHref("csv-export-expenses", "expenses");
    setHref("csv-export-dues", "contributions");

    const eqBox = document.getElementById("report-equation-box");
    if (eqBox) {
      const cf = r.cashFlow;
      eqBox.innerHTML = `
        <div class="vn-frame-subtle p-4">
          <p class="font-mono text-xs font-bold uppercase text-iris mb-2">NERACA ARUS KAS PERIODE ${escHtml(r.periodLabel)}</p>
          <div class="flex justify-between text-xs mt-1"><span>Saldo Awal Periode</span><strong>${moneySpan(cf.openingBalance)}</strong></div>
          <div class="flex justify-between text-xs mt-1"><span>+ Total Kas Masuk (Iuran/Saldo Awal/Adj)</span><strong class="text-emerald">+${moneySpan(cf.totalCashInflow)}</strong></div>
          <div class="flex justify-between text-xs mt-1"><span>- Total Kas Keluar (Belanja + Cair Reimburse)</span><strong class="text-magenta">-${moneySpan(cf.totalCashOutflow)}</strong></div>
          <div class="flex justify-between text-sm font-bold mt-2" style="border-top:1px solid var(--shk-line);padding-top:0.5rem;">
            <span>Saldo Akhir Periode</span><span class="text-iris">${moneySpan(cf.closingBalance)}</span>
          </div>
        </div>
        <div class="vn-frame-subtle p-4">
          <p class="font-mono text-xs font-bold uppercase text-iris mb-2">BEBAN OPERASIONAL &amp; REIMBURSEMENT</p>
          <div class="flex justify-between text-xs mt-1"><span>Belanja Kas Langsung</span><strong>${moneySpan(r.operatingExpenses.direct)}</strong></div>
          <div class="flex justify-between text-xs mt-1"><span>Belanja Talangan Anggota</span><strong>${moneySpan(r.operatingExpenses.memberAdvance)}</strong></div>
          <div class="flex justify-between text-xs mt-1 font-bold"><span>Total Beban Operasional (Anti Double-Count)</span><span class="text-iris">${moneySpan(r.operatingExpenses.total)}</span></div>
          <div class="flex justify-between text-xs mt-2" style="border-top:1px dashed var(--shk-line);padding-top:0.45rem;">
            <span>Pencairan Reimburse Bulan Ini</span><span class="text-muted">${moneySpan(cf.reimbursementPayoutOutflow)}</span>
          </div>
          <div class="flex justify-between text-xs mt-1">
            <span>Sisa Kewajiban Reimburse Saat Ini</span><strong class="text-rose">${moneySpan(r.reimbursements.outstandingAmount)}</strong>
          </div>
        </div>`;
    }

    const brkBox = document.getElementById("report-breakdown-box");
    if (brkBox) {
      brkBox.innerHTML = r.operatingExpenses.categoryBreakdown.length
        ? `<p class="font-mono text-xs font-bold uppercase text-iris mb-2">KOMPOSISI BELANJA PER KATEGORI</p>
           <div class="item-list">
             ${r.operatingExpenses.categoryBreakdown
               .map(
                 (item) => `
               <div class="vn-cmd p-4">
                 <div class="flex justify-between text-xs mb-1">
                   <span class="font-semibold">${escHtml(item.categoryName)} (${item.txCount}x)</span>
                   <span>${moneySpan(item.amount)} (${item.percentage}%)</span>
                 </div>
                 <div class="liquid-track"><div class="liquid-fill" style="width:${Math.min(100, item.percentage)}%;"></div></div>
               </div>`
               )
               .join("")}
           </div>`
        : "";
    }

    const repMov = document.getElementById("report-movements-list");
    if (repMov) {
      repMov.innerHTML = r.movements.length
        ? r.movements
            .map(
              (mv) => `
              <div class="vn-cmd item-card row-sm">
                <div class="min-w-0">
                  <div class="flex flex-wrap items-center gap-15">
                    <span class="shk-badge ${mv.direction === "IN" ? "badge-emerald" : "badge-magenta"}">${escHtml(mv.direction)}</span>
                    <span class="text-sm font-semibold">${escHtml(mv.description)}</span>
                  </div>
                  <p class="font-mono text-xs text-muted mt-1">${escHtml(mv.date)} · ${escHtml(mv.category)} · ${escHtml(mv.actorName)}</p>
                </div>
                <div class="text-right shrink-0">
                  <p class="font-mono-num text-sm font-bold ${mv.direction === "IN" ? "text-emerald" : "text-magenta"}">
                    ${mv.direction === "IN" ? "+" : "-"}${moneySpan(mv.amount)}
                  </p>
                  <p class="font-mono text-xs text-muted">Saldo: ${moneySpan(mv.runningBalance)}</p>
                </div>
              </div>`
            )
            .join("")
        : `<p class="text-xs text-muted">Tidak ada pergerakan kas pada periode ini.</p>`;
    }

    // TAB 7: Kost Invite, Settings, Pending Requests, Members, Audit
    const k = state.kost;
    const codeText = document.getElementById("kost-invite-code-text");
    if (codeText) codeText.textContent = k.inviteCode;
    const polBadge = document.getElementById("invite-policy-badge");
    if (polBadge) polBadge.textContent = k.joinPolicy;
    const stText = document.getElementById("kost-invite-status-text");
    if (stText) {
      stText.textContent = k.inviteEnabled ? "● Undangan Aktif" : "● Undangan Dinonaktifkan";
      stText.className = `font-mono text-xs mt-1 ${k.inviteEnabled ? "text-emerald" : "text-rose"}`;
    }
    const togInvBtn = document.getElementById("btn-toggle-invite");
    if (togInvBtn) togInvBtn.textContent = k.inviteEnabled ? "Nonaktifkan Kode" : "Aktifkan Kode";

    const pendCard = document.getElementById("pending-requests-card");
    const pendList = document.getElementById("pending-requests-list");
    if (pendCard && pendList) {
      const showPend = isManager && state.pendingRequests.length > 0;
      pendCard.classList.toggle("hidden", !showPend);
      pendList.innerHTML = state.pendingRequests
        .map(
          (req) => `
          <div class="vn-cmd item-card row-sm">
            <div class="min-w-0">
              <p class="font-semibold text-sm">${escHtml(req.displayName)}</p>
              <p class="font-mono text-xs text-muted">${escHtml(req.email)}</p>
            </div>
            <div class="flex gap-2 shrink-0">
              <button type="button" class="vn-btn-action btn-emerald btn-sm" data-decide-req="${escHtml(req.id)}" data-decision="APPROVE">Approve</button>
              <button type="button" class="vn-btn-action btn-danger btn-sm" data-decide-req="${escHtml(req.id)}" data-decision="REJECT">Reject</button>
            </div>
          </div>`
        )
        .join("");
    }

    const memList = document.getElementById("kost-members-list");
    if (memList) {
      memList.innerHTML = state.allMembers
        .map((m) => {
          const isMe = m.id === state.actor.id;
          let hostControls = "";
          if (isHost && m.isActive && m.role !== "HOST") {
            const nextRole = m.role === "CO_HOST" ? "MEMBER" : "CO_HOST";
            hostControls = `
              <button type="button" class="vn-btn-action btn-sm" data-switch-role="${escHtml(m.id)}" data-next-role="${nextRole}">
                Jadikan ${nextRole}
              </button>
              <button type="button" class="vn-btn-action btn-rain btn-sm" data-transfer-host="${escHtml(m.id)}" data-member-name="${escHtml(m.displayName)}">
                Transfer HOST
              </button>
              <button type="button" class="vn-btn-action btn-danger btn-sm" data-deactivate-member="${escHtml(m.id)}" data-member-name="${escHtml(m.displayName)}">
                Keluar
              </button>`;
          }
          return `
            <div class="vn-cmd item-card row-sm" style="${m.isActive ? "" : "opacity:0.6;"}">
              <div class="min-w-0">
                <div class="flex flex-wrap items-center gap-15">
                  <span class="font-semibold text-sm">${escHtml(m.displayName)}${isMe ? " (Kamu)" : ""}</span>
                  ${roleBadgeHtml(m.role)}
                  ${!m.isActive ? `<span class="shk-badge badge-muted">NONAKTIF</span>` : ""}
                </div>
                <p class="font-mono text-xs text-muted mt-1 truncate">${escHtml(m.email)}</p>
              </div>
              <div class="flex flex-wrap gap-15 shrink-0">${hostControls}</div>
            </div>`;
        })
        .join("");
    }

    renderAuditList(state.audit);
    applyPrivacyToDom();
  }

  function renderAuditList(audit) {
    if (!audit) return;
    auditPage = audit.page;
    const lbl = document.getElementById("audit-page-label");
    if (lbl) lbl.textContent = `${audit.page} / ${audit.totalPages}`;
    const prevBtn = document.getElementById("audit-prev-btn");
    const nextBtn = document.getElementById("audit-next-btn");
    if (prevBtn) prevBtn.disabled = audit.page <= 1;
    if (nextBtn) nextBtn.disabled = audit.page >= audit.totalPages;

    const list = document.getElementById("audit-logs-list");
    if (list) {
      list.innerHTML = audit.items.length
        ? audit.items
            .map(
              (a) => `
              <div class="vn-cmd p-4">
                <div class="flex flex-wrap items-center justify-between gap-2">
                  <span class="shk-badge badge-iris">${escHtml(a.action)}</span>
                  <span class="font-mono text-xs text-muted">${escHtml(a.createdAt.slice(0, 16).replace("T", " "))} UTC</span>
                </div>
                <p class="text-xs mt-1">${escHtml(a.summary)}</p>
              </div>`
            )
            .join("")
        : `<p class="text-xs text-muted">Belum ada catatan audit.</p>`;
    }
  }

  async function refreshWorkspace(burstKind = null) {
    const data = await api(
      `/api/kosts/${encodeURIComponent(activeKostId)}/workspace?period=${encodeURIComponent(activePeriod)}`
    );
    state = data;
    renderAllPanels();
    if (burstKind && vesselInstance) {
      vesselInstance.burst(burstKind);
    }
  }

  function switchTab(tab) {
    currentTab = tab;
    document.querySelectorAll("[data-tab]").forEach((btn) => {
      btn.classList.toggle("active", btn.dataset.tab === tab);
    });
    document.querySelectorAll("[data-panel]").forEach((sec) => {
      sec.classList.toggle("hidden", sec.dataset.panel !== tab);
    });
    if (tab === "overview" && vesselInstance) {
      vesselInstance.resize();
    }
  }

  // Modal helpers
  function closeAllModals() {
    document.querySelectorAll(".shk-modal-backdrop").forEach((m) => m.classList.add("hidden"));
  }

  function openPaymentModal(preselectMemberId = "", preselectChargeId = "", preselectAmount = 0) {
    if (!state) return;
    const sel = document.getElementById("pay-member-id");
    sel.innerHTML = state.activeMembers
      .map(
        (m) =>
          `<option value="${escHtml(m.id)}" ${m.id === (preselectMemberId || state.actor.id) ? "selected" : ""}>${escHtml(m.displayName)} (Sisa: ${formatRp(m.periodRemaining)})</option>`
      )
      .join("");

    document.getElementById("pay-charge-id").value = preselectChargeId || "";
    const amtInput = document.getElementById("pay-amount");
    const syncMemberPresets = () => {
      const m = state.activeMembers.find((x) => x.id === sel.value);
      const rem = m ? m.periodRemaining : 0;
      const presetsWrap = document.getElementById("pay-preset-chips");
      const chips = [];
      if (rem > 0) {
        chips.push({ label: `Lunas Sisa (${formatRp(rem)})`, val: rem });
        if (rem >= 20000) chips.push({ label: `50% (${formatRp(Math.round(rem / 2))})`, val: Math.round(rem / 2) });
      }
      chips.push({ label: "Rp50rb", val: 50000 }, { label: "Rp100rb", val: 100000 }, { label: "Rp150rb", val: 150000 });
      presetsWrap.innerHTML = chips
        .map((c) => `<button type="button" class="shk-chip" data-pay-preset="${c.val}">${escHtml(c.label)}</button>`)
        .join("");
      if (!preselectAmount && rem > 0) amtInput.value = String(rem);
    };

    sel.onchange = () => {
      document.getElementById("pay-charge-id").value = "";
      preselectAmount = 0;
      syncMemberPresets();
    };
    syncMemberPresets();
    if (preselectAmount > 0) amtInput.value = String(preselectAmount);

    document.getElementById("pay-note").value = "";
    document.getElementById("pay-error").classList.add("hidden");
    document.getElementById("modal-payment").classList.remove("hidden");
  }

  function openExpenseModal(defaultFunding = "DIRECT_CASH") {
    if (!state) return;
    const advSel = document.getElementById("exp-advancer-id");
    advSel.innerHTML = state.activeMembers
      .map(
        (m) =>
          `<option value="${escHtml(m.id)}" ${m.id === state.actor.id ? "selected" : ""}>${escHtml(m.displayName)}</option>`
      )
      .join("");

    const activeCats = state.categories.filter((c) => c.isActive);
    const chipWrap = document.getElementById("exp-category-chips");
    const catInput = document.getElementById("exp-category-id");
    chipWrap.innerHTML = activeCats
      .map(
        (c, idx) =>
          `<button type="button" class="shk-chip ${idx === 0 ? "active" : ""}" data-exp-cat="${escHtml(c.id)}">${escHtml(c.name)}</button>`
      )
      .join("");
    catInput.value = activeCats[0]?.id || "";

    setExpenseFunding(defaultFunding);
    document.getElementById("exp-title").value = "";
    document.getElementById("exp-amount").value = "";
    document.getElementById("exp-note").value = "";
    document.getElementById("exp-error").classList.add("hidden");
    document.getElementById("modal-expense").classList.remove("hidden");
  }

  function setExpenseFunding(source) {
    document.getElementById("exp-funding-source").value = source;
    document.getElementById("exp-advancer-wrap").classList.toggle("hidden", source !== "MEMBER_ADVANCE");
    document.querySelectorAll("[data-funding-choice]").forEach((btn) => {
      const active = btn.dataset.fundingChoice === source;
      btn.style.background = active ? (source === "MEMBER_ADVANCE" ? "var(--shk-magenta)" : "var(--shk-iris)") : "#fff";
      btn.style.color = active ? "#fff" : "var(--shk-muted)";
    });
  }

  function openSettleModal(reimbId, title, beneficiary, remaining) {
    document.getElementById("settle-reimb-id").value = reimbId;
    document.getElementById("settle-summary-info").innerHTML =
      `Mencairkan talangan <strong>${escHtml(title)}</strong> untuk <strong>${escHtml(beneficiary)}</strong>.<br/>Sisa kewajiban: <strong class="font-mono-num">${formatRp(remaining)}</strong>`;
    document.getElementById("settle-amount").value = String(remaining);
    const half = Math.max(1000, Math.round(remaining / 2));
    document.getElementById("settle-presets").innerHTML = `
      <button type="button" class="shk-chip" data-settle-preset="${remaining}">Lunasi Semua (${formatRp(remaining)})</button>
      ${remaining >= 10000 ? `<button type="button" class="shk-chip" data-settle-preset="${half}">50% (${formatRp(half)})</button>` : ""}`;
    document.getElementById("settle-note").value = "";
    document.getElementById("settle-error").classList.add("hidden");
    document.getElementById("modal-settle").classList.remove("hidden");
  }

  function openVoidModal(expenseId, title, amount) {
    document.getElementById("void-expense-id").value = expenseId;
    document.getElementById("void-expense-summary").textContent = `Batalkan "${title}" (${formatRp(amount)})?`;
    document.getElementById("void-reason").value = "";
    document.getElementById("void-error").classList.add("hidden");
    document.getElementById("modal-void").classList.remove("hidden");
  }

  function initAppPage() {
    if (!state) return;

    // Initialize Kost Liquid Vessel Canvas
    const chamber = document.getElementById("kost-vessel-chamber");
    const canvas = document.getElementById("kost-vessel-canvas");
    if (chamber && canvas && window.ShikostLiquidVesselClass) {
      vesselInstance = new window.ShikostLiquidVesselClass(chamber, canvas);
    }

    renderAllPanels();

    // Tab switching
    document.querySelectorAll("[data-tab]").forEach((btn) => {
      btn.addEventListener("click", () => switchTab(btn.dataset.tab));
    });
    document.querySelectorAll("[data-tab-jump]").forEach((btn) => {
      btn.addEventListener("click", () => switchTab(btn.dataset.tabJump));
    });

    // Period shifting
    document.getElementById("period-prev-btn")?.addEventListener("click", async () => {
      activePeriod = shiftPeriodStr(activePeriod, -1);
      await refreshWorkspace();
    });
    document.getElementById("period-next-btn")?.addEventListener("click", async () => {
      activePeriod = shiftPeriodStr(activePeriod, 1);
      await refreshWorkspace();
    });

    // Vessel mode toggle
    document.getElementById("vessel-mode-btn")?.addEventListener("click", () => {
      vesselMode = vesselMode === "dues" ? "health" : "dues";
      updateVesselDisplay();
    });

    // Modal triggers & close
    document.querySelectorAll("[data-close-modal]").forEach((b) => b.addEventListener("click", closeAllModals));
    document.querySelectorAll(".shk-modal-backdrop").forEach((m) => {
      m.addEventListener("click", (e) => {
        if (e.target === m) closeAllModals();
      });
    });
    window.addEventListener("keydown", (e) => {
      if (e.key === "Escape") {
        closeAllModals();
        closeDrawer();
      }
    });

    document.querySelectorAll("[data-open-modal]").forEach((btn) => {
      btn.addEventListener("click", () => {
        const m = btn.dataset.openModal;
        if (m === "payment") openPaymentModal();
        else if (m === "expense") openExpenseModal("DIRECT_CASH");
        else if (m === "expense-advance") openExpenseModal("MEMBER_ADVANCE");
        else if (m === "additional-charge") {
          document.getElementById("add-error").classList.add("hidden");
          document.getElementById("modal-additional").classList.remove("hidden");
        }
      });
    });

    document.querySelectorAll("[data-funding-choice]").forEach((btn) => {
      btn.addEventListener("click", () => setExpenseFunding(btn.dataset.fundingChoice));
    });

    // Delegated clicks inside workspace & modals
    document.addEventListener("click", async (e) => {
      const target = e.target.closest("button");
      if (!target) return;

      if (target.dataset.payPreset) {
        document.getElementById("pay-amount").value = target.dataset.payPreset;
        return;
      }
      if (target.dataset.expPreset) {
        document.getElementById("exp-amount").value = target.dataset.expPreset;
        return;
      }
      if (target.dataset.expCat) {
        document.getElementById("exp-category-id").value = target.dataset.expCat;
        document.querySelectorAll("[data-exp-cat]").forEach((c) => c.classList.toggle("active", c === target));
        return;
      }
      if (target.dataset.settlePreset) {
        document.getElementById("settle-amount").value = target.dataset.settlePreset;
        return;
      }
      if (target.dataset.quickPayMember) {
        openPaymentModal(
          target.dataset.quickPayMember,
          target.dataset.quickPayCharge || "",
          Number(target.dataset.quickPayAmount || 0)
        );
        return;
      }
      if (target.dataset.openSettle) {
        openSettleModal(
          target.dataset.openSettle,
          target.dataset.settleTitle,
          target.dataset.settleBeneficiary,
          Number(target.dataset.settleRemaining || 0)
        );
        return;
      }
      if (target.dataset.openVoid) {
        openVoidModal(target.dataset.openVoid, target.dataset.voidTitle, Number(target.dataset.voidAmount || 0));
        return;
      }
      if (target.dataset.confirmPayment) {
        target.disabled = true;
        try {
          await api(`/api/kosts/${encodeURIComponent(activeKostId)}/payments/${encodeURIComponent(target.dataset.confirmPayment)}/confirm`, "POST");
          toast("Pembayaran iuran dikonfirmasi masuk ke kas!", "emerald");
          await refreshWorkspace("income");
        } catch (err) {
          toast(err.message, "rose");
          target.disabled = false;
        }
        return;
      }
      if (target.dataset.toggleCat) {
        const nextActive = target.dataset.catActive !== "1";
        try {
          await api(`/api/kosts/${encodeURIComponent(activeKostId)}/categories/${encodeURIComponent(target.dataset.toggleCat)}`, "PATCH", { isActive: nextActive });
          toast(nextActive ? "Kategori diaktifkan." : "Kategori dinonaktifkan (histori tetap utuh).");
          await refreshWorkspace();
        } catch (err) {
          toast(err.message, "rose");
        }
        return;
      }
      if (target.dataset.decideReq) {
        target.disabled = true;
        try {
          await api(
            `/api/kosts/${encodeURIComponent(activeKostId)}/requests/${encodeURIComponent(target.dataset.decideReq)}/decide`,
            "POST",
            { decision: target.dataset.decision }
          );
          toast(target.dataset.decision === "APPROVE" ? "Penghuni baru disetujui bergabung!" : "Permintaan gabung ditolak.", "emerald");
          await refreshWorkspace();
        } catch (err) {
          toast(err.message, "rose");
          target.disabled = false;
        }
        return;
      }
      if (target.dataset.switchRole) {
        target.disabled = true;
        try {
          await api(
            `/api/kosts/${encodeURIComponent(activeKostId)}/members/${encodeURIComponent(target.dataset.switchRole)}/role`,
            "PATCH",
            { role: target.dataset.nextRole }
          );
          toast(`Role anggota diperbarui menjadi ${target.dataset.nextRole}!`, "emerald");
          await refreshWorkspace();
        } catch (err) {
          toast(err.message, "rose");
          target.disabled = false;
        }
        return;
      }
      if (target.dataset.transferHost) {
        if (!window.confirm(`Pindahkan kepemilikan HOST kost ke ${target.dataset.memberName}? Kamu akan menjadi CO_HOST.`)) return;
        target.disabled = true;
        try {
          await api(`/api/kosts/${encodeURIComponent(activeKostId)}/transfer-host`, "POST", { targetMemberId: target.dataset.transferHost });
          toast(`Kepemilikan HOST dipindahkan ke ${target.dataset.memberName}.`, "iris");
          await refreshWorkspace();
        } catch (err) {
          toast(err.message, "rose");
          target.disabled = false;
        }
        return;
      }
      if (target.dataset.deactivateMember) {
        if (!window.confirm(`Nonaktifkan anggota ${target.dataset.memberName}? Seluruh histori transaksi tetap tersimpan.`)) return;
        target.disabled = true;
        try {
          await api(`/api/kosts/${encodeURIComponent(activeKostId)}/members/${encodeURIComponent(target.dataset.deactivateMember)}/deactivate`, "POST");
          toast(`Anggota ${target.dataset.memberName} dinonaktifkan.`, "iris");
          await refreshWorkspace();
        } catch (err) {
          toast(err.message, "rose");
          target.disabled = false;
        }
      }
    });

    // Forms submission
    document.getElementById("btn-generate-charges")?.addEventListener("click", async () => {
      try {
        const res = await api(`/api/kosts/${encodeURIComponent(activeKostId)}/charges/generate`, "POST", { period: activePeriod });
        toast(res.createdCount > 0 ? `${res.createdCount} tagihan rutin diterbitkan!` : "Semua anggota sudah memiliki tagihan rutin bulan ini.", "emerald");
        await refreshWorkspace();
      } catch (err) {
        toast(err.message, "rose");
      }
    });

    document.getElementById("form-payment")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errBox = document.getElementById("pay-error");
      const btn = document.getElementById("pay-submit-btn");
      errBox.classList.add("hidden");
      btn.disabled = true;
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/payments`, "POST", {
          memberId: document.getElementById("pay-member-id").value,
          chargeId: document.getElementById("pay-charge-id").value,
          amount: Number(document.getElementById("pay-amount").value || 0),
          period: activePeriod,
          paidDate: document.getElementById("pay-date").value,
          note: document.getElementById("pay-note").value.trim(),
          idempotencyKey: makeIdemKey("pay"),
        });
        closeAllModals();
        toast("Iuran tercatat & masuk saldo kas!", "emerald");
        await refreshWorkspace("income");
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove("hidden");
      } finally {
        btn.disabled = false;
      }
    });

    document.getElementById("form-expense")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errBox = document.getElementById("exp-error");
      const btn = document.getElementById("exp-submit-btn");
      errBox.classList.add("hidden");
      btn.disabled = true;
      const fundingSource = document.getElementById("exp-funding-source").value;
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/expenses`, "POST", {
          fundingSource,
          categoryId: document.getElementById("exp-category-id").value,
          advancedByMemberId: document.getElementById("exp-advancer-id").value,
          title: document.getElementById("exp-title").value.trim(),
          amount: Number(document.getElementById("exp-amount").value || 0),
          expenseDate: document.getElementById("exp-date").value,
          note: document.getElementById("exp-note").value.trim(),
          idempotencyKey: makeIdemKey("exp"),
        });
        closeAllModals();
        toast(
          fundingSource === "MEMBER_ADVANCE"
            ? "Talangan tercatat & klaim reimbursement diterbitkan!"
            : "Pengeluaran kas tercatat!",
          "iris"
        );
        await refreshWorkspace("expense");
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove("hidden");
      } finally {
        btn.disabled = false;
      }
    });

    document.getElementById("form-settle")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errBox = document.getElementById("settle-error");
      const btn = document.getElementById("settle-submit-btn");
      errBox.classList.add("hidden");
      btn.disabled = true;
      try {
        const rid = document.getElementById("settle-reimb-id").value;
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/reimbursements/${encodeURIComponent(rid)}/settle`, "POST", {
          amount: Number(document.getElementById("settle-amount").value || 0),
          note: document.getElementById("settle-note").value.trim(),
          idempotencyKey: makeIdemKey("rpy"),
        });
        closeAllModals();
        toast("Pencairan reimbursement berhasil!", "emerald");
        await refreshWorkspace("reimbursed");
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove("hidden");
      } finally {
        btn.disabled = false;
      }
    });

    document.getElementById("form-void")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errBox = document.getElementById("void-error");
      errBox.classList.add("hidden");
      try {
        const eid = document.getElementById("void-expense-id").value;
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/expenses/${encodeURIComponent(eid)}/void`, "POST", {
          reason: document.getElementById("void-reason").value.trim(),
        });
        closeAllModals();
        toast("Pengeluaran dibatalkan & jurnal pembalik tercatat.", "iris");
        await refreshWorkspace("income");
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove("hidden");
      }
    });

    document.getElementById("form-additional")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const errBox = document.getElementById("add-error");
      errBox.classList.add("hidden");
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/charges/additional`, "POST", {
          period: activePeriod,
          title: document.getElementById("add-title").value.trim(),
          amountPerMember: Number(document.getElementById("add-amount").value || 0),
          idempotencyKey: makeIdemKey("add"),
        });
        closeAllModals();
        toast("Tagihan tambahan berhasil diterbitkan!", "emerald");
        await refreshWorkspace();
      } catch (err) {
        errBox.textContent = err.message;
        errBox.classList.remove("hidden");
      }
    });

    document.getElementById("create-category-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const inp = document.getElementById("new-category-name");
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/categories`, "POST", { name: inp.value.trim() });
        inp.value = "";
        toast("Kategori baru ditambahkan!", "emerald");
        await refreshWorkspace();
      } catch (err) {
        toast(err.message, "rose");
      }
    });

    document.getElementById("budget-save-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const allocations = [];
      document.querySelectorAll("[data-budget-cat]").forEach((inp) => {
        allocations.push({ categoryId: inp.dataset.budgetCat, amount: Number(inp.value || 0) });
      });
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/budgets`, "PUT", { period: activePeriod, allocations });
        toast("Pagu anggaran bulan ini tersimpan!", "emerald");
        await refreshWorkspace();
      } catch (err) {
        toast(err.message, "rose");
      }
    });

    document.getElementById("reconcile-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      const box = document.getElementById("reconcile-result-box");
      try {
        const res = await api(`/api/kosts/${encodeURIComponent(activeKostId)}/reconcile`, "POST", {
          reportedBalance: Number(document.getElementById("reconcile-reported-input").value || 0),
        });
        box.className = res.status === "MATCHED" ? "info-box mb-4" : "alert-box mb-4";
        box.innerHTML = `<strong>${escHtml(res.status)}</strong> — ${escHtml(res.summary)}`;
        box.classList.remove("hidden");
      } catch (err) {
        toast(err.message, "rose");
      }
    });

    document.getElementById("adjustment-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/adjustments`, "POST", {
          direction: document.getElementById("adj-direction").value,
          amount: Number(document.getElementById("adj-amount").value || 0),
          description: document.getElementById("adj-desc").value.trim(),
          idempotencyKey: makeIdemKey("adj"),
        });
        document.getElementById("adj-amount").value = "";
        document.getElementById("adj-desc").value = "";
        toast("Jurnal penyesuaian kas tercatat!", "emerald");
        await refreshWorkspace();
      } catch (err) {
        toast(err.message, "rose");
      }
    });

    // Invite copy & manage
    const copyText = async (txt, msg) => {
      try {
        await navigator.clipboard.writeText(txt);
        toast(msg, "emerald");
      } catch {
        window.prompt("Salin teks berikut:", txt);
      }
    };

    document.getElementById("btn-copy-invite-code")?.addEventListener("click", () => {
      copyText(state.kost.inviteCode, `Kode ${state.kost.inviteCode} disalin!`);
    });
    document.getElementById("btn-copy-invite-link")?.addEventListener("click", () => {
      const link = `${window.location.origin}/?join=${encodeURIComponent(state.kost.inviteCode)}`;
      copyText(link, "Link undangan kost disalin!");
    });
    document.getElementById("btn-regen-invite")?.addEventListener("click", async () => {
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/invite`, "POST", { regenerate: true });
        toast("Kode undangan baru diterbitkan!", "emerald");
        await refreshWorkspace();
      } catch (err) {
        toast(err.message, "rose");
      }
    });
    document.getElementById("btn-toggle-invite")?.addEventListener("click", async () => {
      try {
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/invite`, "POST", { inviteEnabled: !state.kost.inviteEnabled });
        toast(state.kost.inviteEnabled ? "Kode undangan dinonaktifkan." : "Kode undangan diaktifkan kembali.");
        await refreshWorkspace();
      } catch (err) {
        toast(err.message, "rose");
      }
    });

    document.getElementById("kost-settings-form")?.addEventListener("submit", async (e) => {
      e.preventDefault();
      try {
        const payload = {
          name: document.getElementById("set-kost-name").value.trim(),
          cashAccountName: document.getElementById("set-cash-name").value.trim(),
          cashProvider: document.getElementById("set-cash-provider").value.trim(),
          monthlyDuesDefault: Number(document.getElementById("set-dues-default").value || 150000),
          effectiveFromPeriod: document.getElementById("set-effective-period").value,
        };
        if (state.actor.role === "HOST") {
          payload.joinPolicy = document.getElementById("set-join-policy").value;
        }
        await api(`/api/kosts/${encodeURIComponent(activeKostId)}/settings`, "PATCH", payload);
        toast("Pengaturan kost disimpan!", "emerald");
        await refreshWorkspace();
      } catch (err) {
        toast(err.message, "rose");
      }
    });

    // Audit pagination
    document.getElementById("audit-prev-btn")?.addEventListener("click", async () => {
      if (auditPage <= 1) return;
      const data = await api(`/api/kosts/${encodeURIComponent(activeKostId)}/audit?page=${auditPage - 1}`);
      renderAuditList(data);
    });
    document.getElementById("audit-next-btn")?.addEventListener("click", async () => {
      const data = await api(`/api/kosts/${encodeURIComponent(activeKostId)}/audit?page=${auditPage + 1}`);
      renderAuditList(data);
    });
  }

  // Bootstrap
  consumeShizukuHashToken().then((redirecting) => {
    if (redirecting) return;
    if (BOOT.page === "auth") initAuthPage();
    else if (BOOT.page === "onboarding") initOnboardingPage();
    else if (BOOT.page === "app") initAppPage();
  });
})();
