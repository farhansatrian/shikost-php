/**
 * SHIKOST (雫) — Interactive Local Sandbox Engine (SHIKAS Local Mode Parity)
 * Allows guests to explore & test the full Kost cashflow system locally in localStorage
 * before signing in with SHIZUKU ID. Dynamic seed items are plain editable English strings.
 */
(() => {
  const STORAGE_KEY = "shikost_sandbox_v2";

  function pad2(n) {
    return String(n).padStart(2, "0");
  }

  function todayStr() {
    const d = new Date();
    return `${d.getFullYear()}-${pad2(d.getMonth() + 1)}-${pad2(d.getDate())}`;
  }

  function currentPeriodStr(cycleStartDay = 1) {
    const d = new Date();
    const ym = `${d.getFullYear()}-${pad2(d.getMonth() + 1)}`;
    if (cycleStartDay <= 1) return ym;
    return d.getDate() >= cycleStartDay ? ym : shiftPeriod(ym, -1);
  }

  function shiftPeriod(period, delta) {
    const [y, m] = period.split("-").map(Number);
    const total = y * 12 + (m - 1) + delta;
    const ny = Math.floor(total / 12);
    const nm = ((total % 12) + 12) % 12 + 1;
    return `${ny}-${pad2(nm)}`;
  }

  function dateInPeriod(period, dayNum) {
    const [y, m] = period.split("-").map(Number);
    const maxDay = new Date(y, m, 0).getDate();
    const today = todayStr();
    const candidate = `${period}-${pad2(Math.min(dayNum, maxDay))}`;
    return candidate > today ? today : candidate;
  }

  function cycleBounds(period, cycleStartDay = 1) {
    const day = Math.max(1, Math.min(28, Number(cycleStartDay) || 1));
    const dd = pad2(day);
    return {
      start: `${period}-${dd}`,
      end: `${shiftPeriod(period, 1)}-${dd}`,
    };
  }

  function makeId(prefix) {
    return `${prefix}_${Date.now().toString(36)}_${Math.random().toString(36).slice(2, 7)}`;
  }

  function createSeedState() {
    const nowP = currentPeriodStr(1);
    const prevP = shiftPeriod(nowP, -1);
    const prev2P = shiftPeriod(nowP, -2);

    const kost = {
      id: "sbx_kost_1",
      name: "Kebon Kacang House",
      cashAccountName: "Main Cash (DANA)",
      cashProvider: "DANA",
      monthlyDuesDefault: 185000,
      joinPolicy: "AUTO_JOIN",
      cycleStartDay: 1,
      accessMode: "EQUAL_ACCESS",
      paymentInfo: "DANA 08xx-xxxx-1234 — a.n. Farhan",
      inviteCode: "SHK-DEMO26",
      inviteEnabled: true,
      currencyCode: "IDR",
    };

    const members = [
      { id: "sbx_m1", displayName: "Farhan", email: "farhan@sandbox.local", role: "HOST", customDuesAmount: 200000, duesTierLabel: "Frequent PC", isActive: true, joinedAt: `${prev2P}-01T00:00:00Z` },
      { id: "sbx_m2", displayName: "Nabeel", email: "nabeel@sandbox.local", role: "CO_HOST", customDuesAmount: 190000, duesTierLabel: "Light PC", isActive: true, joinedAt: `${prev2P}-01T00:00:00Z` },
      { id: "sbx_m3", displayName: "Alzha", email: "alzha@sandbox.local", role: "MEMBER", customDuesAmount: 170000, duesTierLabel: "No PC", isActive: true, joinedAt: `${prev2P}-01T00:00:00Z` },
    ];

    const pockets = [
      { id: "sbx_p1", name: "Main Cash (DANA)", role: "DAILY", isDefault: true },
      { id: "sbx_p2", name: "Cash Box (Gallon)", role: "DAILY", isDefault: false },
    ];

    const categories = [
      { id: "sbx_c1", slug: "gallon", name: "Gallon", color: "#2276a8", isActive: true },
      { id: "sbx_c2", slug: "electricity", name: "Electricity", color: "#d97706", isActive: true },
      { id: "sbx_c3", slug: "wifi", name: "Wi-Fi", color: "#745bc7", isActive: true },
      { id: "sbx_c4", slug: "toiletries", name: "Toiletries", color: "#1f8f6b", isActive: true },
      { id: "sbx_c5", slug: "supplies", name: "Supplies", color: "#d749d5", isActive: true },
      { id: "sbx_c6", slug: "other", name: "Other", color: "#5d5370", isActive: true },
    ];

    const charges = [
      // Previous 2 months paid (for realistic streaks & analytics trend)
      { id: "sbx_ch_p2_1", memberId: "sbx_m1", period: prev2P, kind: "REGULAR", title: `Monthly Dues ${prev2P}`, amount: 150000, allocatedAmount: 150000, status: "PAID" },
      { id: "sbx_ch_p2_2", memberId: "sbx_m2", period: prev2P, kind: "REGULAR", title: `Monthly Dues ${prev2P}`, amount: 150000, allocatedAmount: 150000, status: "PAID" },
      { id: "sbx_ch_p2_3", memberId: "sbx_m3", period: prev2P, kind: "REGULAR", title: `Monthly Dues ${prev2P}`, amount: 150000, allocatedAmount: 150000, status: "PAID" },
      { id: "sbx_ch_p1_1", memberId: "sbx_m1", period: prevP, kind: "REGULAR", title: `Monthly Dues ${prevP}`, amount: 150000, allocatedAmount: 150000, status: "PAID" },
      { id: "sbx_ch_p1_2", memberId: "sbx_m2", period: prevP, kind: "REGULAR", title: `Monthly Dues ${prevP}`, amount: 150000, allocatedAmount: 150000, status: "PAID" },
      { id: "sbx_ch_p1_3", memberId: "sbx_m3", period: prevP, kind: "REGULAR", title: `Monthly Dues ${prevP}`, amount: 150000, allocatedAmount: 150000, status: "PAID" },
      // Current period: Farhan paid 200k, Nabeel paid 190k, Alzha partial 100k of 170k
      { id: "sbx_ch_now_1", memberId: "sbx_m1", period: nowP, kind: "REGULAR", title: `Monthly Dues ${nowP} (Frequent PC)`, amount: 200000, allocatedAmount: 200000, status: "PAID" },
      { id: "sbx_ch_now_2", memberId: "sbx_m2", period: nowP, kind: "REGULAR", title: `Monthly Dues ${nowP} (Light PC)`, amount: 190000, allocatedAmount: 190000, status: "PAID" },
      { id: "sbx_ch_now_3", memberId: "sbx_m3", period: nowP, kind: "REGULAR", title: `Monthly Dues ${nowP} (No PC)`, amount: 170000, allocatedAmount: 100000, status: "PARTIALLY_PAID" },
    ];

    const expenses = [
      { id: "sbx_e_p2_1", categoryId: "sbx_c3", title: "Biznet Wi-Fi Monthly", amount: 185000, fundingSource: "DIRECT_CASH", status: "CONFIRMED", expenseDate: dateInPeriod(prev2P, 5), recorderName: "Farhan", advancerName: "", note: "" },
      { id: "sbx_e_p2_2", categoryId: "sbx_c1", title: "4x Aqua Gallon Refill", amount: 88000, fundingSource: "DIRECT_CASH", status: "CONFIRMED", expenseDate: dateInPeriod(prev2P, 12), recorderName: "Nabeel", advancerName: "", note: "" },
      { id: "sbx_e_p1_1", categoryId: "sbx_c3", title: "Biznet Wi-Fi Monthly", amount: 185000, fundingSource: "DIRECT_CASH", status: "CONFIRMED", expenseDate: dateInPeriod(prevP, 5), recorderName: "Farhan", advancerName: "", note: "" },
      { id: "sbx_e_p1_2", categoryId: "sbx_c2", title: "Common Hall Electricity Token", amount: 102500, fundingSource: "DIRECT_CASH", status: "CONFIRMED", expenseDate: dateInPeriod(prevP, 14), recorderName: "Alzha", advancerName: "", note: "" },
      { id: "sbx_e_p1_3", categoryId: "sbx_c4", title: "Bath Soap & Dish Liquid", amount: 64000, fundingSource: "DIRECT_CASH", status: "CONFIRMED", expenseDate: dateInPeriod(prevP, 19), recorderName: "Nabeel", advancerName: "", note: "" },
      // Current period
      { id: "sbx_e_now_1", categoryId: "sbx_c3", title: "Biznet Wi-Fi Monthly", amount: 185000, fundingSource: "DIRECT_CASH", status: "CONFIRMED", expenseDate: dateInPeriod(nowP, 3), recorderName: "Farhan", advancerName: "", note: "Auto-paid from DANA" },
      { id: "sbx_e_now_2", categoryId: "sbx_c1", title: "2x Aqua Gallon Refill", amount: 44000, fundingSource: "DIRECT_CASH", status: "CONFIRMED", expenseDate: dateInPeriod(nowP, 6), recorderName: "Nabeel", advancerName: "", note: "" },
      { id: "sbx_e_now_3", categoryId: "sbx_c4", title: "Toiletries & Trash Bags", amount: 58000, fundingSource: "MEMBER_ADVANCE", status: "CONFIRMED", expenseDate: dateInPeriod(nowP, 9), recorderName: "Nabeel", advancerName: "Nabeel", advancedByMemberId: "sbx_m2", note: "Indomaret receipt kept" },
    ];

    const reimbursements = [
      {
        id: "sbx_rmb_1",
        expenseId: "sbx_e_now_3",
        expenseTitle: "Toiletries & Trash Bags",
        expenseDate: dateInPeriod(nowP, 9),
        categoryName: "Toiletries",
        beneficiaryMemberId: "sbx_m2",
        beneficiaryName: "Nabeel",
        totalAmount: 58000,
        settledAmount: 0,
        status: "OUTSTANDING",
      },
    ];

    const movements = [
      { id: "sbx_mv_0", pocketId: "sbx_p1", direction: "IN", category: "OPENING_BALANCE", amount: 250000, date: dateInPeriod(prev2P, 1), description: "Opening cash balance", actorName: "Farhan" },
      { id: "sbx_mv_1", pocketId: "sbx_p2", direction: "IN", category: "OPENING_BALANCE", amount: 150000, date: dateInPeriod(prev2P, 1), description: "Opening balance (Emergency Reserve)", actorName: "Farhan" },
      { id: "sbx_mv_2", pocketId: "sbx_p1", direction: "IN", category: "CONTRIBUTION_PAYMENT", amount: 450000, date: dateInPeriod(prev2P, 3), description: `Dues collected (${prev2P})`, actorName: "Farhan" },
      { id: "sbx_mv_3", pocketId: "sbx_p1", direction: "OUT", category: "DIRECT_EXPENSE", amount: 185000, date: dateInPeriod(prev2P, 5), description: "Biznet Wi-Fi Monthly [Wi-Fi]", actorName: "Farhan", expenseId: "sbx_e_p2_1" },
      { id: "sbx_mv_4", pocketId: "sbx_p1", direction: "OUT", category: "DIRECT_EXPENSE", amount: 88000, date: dateInPeriod(prev2P, 12), description: "4x Aqua Gallon Refill [Gallon]", actorName: "Nabeel", expenseId: "sbx_e_p2_2" },
      { id: "sbx_mv_5", pocketId: "sbx_p1", direction: "IN", category: "CONTRIBUTION_PAYMENT", amount: 450000, date: dateInPeriod(prevP, 4), description: `Dues collected (${prevP})`, actorName: "Farhan" },
      { id: "sbx_mv_6", pocketId: "sbx_p1", direction: "OUT", category: "DIRECT_EXPENSE", amount: 185000, date: dateInPeriod(prevP, 5), description: "Biznet Wi-Fi Monthly [Wi-Fi]", actorName: "Farhan", expenseId: "sbx_e_p1_1" },
      { id: "sbx_mv_7", pocketId: "sbx_p1", direction: "OUT", category: "DIRECT_EXPENSE", amount: 102500, date: dateInPeriod(prevP, 14), description: "Common Hall Electricity Token [Electricity]", actorName: "Alzha", expenseId: "sbx_e_p1_2" },
      { id: "sbx_mv_8", pocketId: "sbx_p1", direction: "OUT", category: "DIRECT_EXPENSE", amount: 64000, date: dateInPeriod(prevP, 19), description: "Bath Soap & Dish Liquid [Toiletries]", actorName: "Nabeel", expenseId: "sbx_e_p1_3" },
      // Current period movements
      { id: "sbx_mv_9", pocketId: "sbx_p1", direction: "IN", category: "CONTRIBUTION_PAYMENT", amount: 200000, date: dateInPeriod(nowP, 2), description: "Dues payment — Farhan", actorName: "Farhan" },
      { id: "sbx_mv_10", pocketId: "sbx_p1", direction: "IN", category: "CONTRIBUTION_PAYMENT", amount: 190000, date: dateInPeriod(nowP, 3), description: "Dues payment — Nabeel", actorName: "Nabeel" },
      { id: "sbx_mv_11", pocketId: "sbx_p1", direction: "OUT", category: "DIRECT_EXPENSE", amount: 185000, date: dateInPeriod(nowP, 3), description: "Biznet Wi-Fi Monthly [Wi-Fi]", actorName: "Farhan", expenseId: "sbx_e_now_1" },
      { id: "sbx_mv_12", pocketId: "sbx_p1", direction: "IN", category: "CONTRIBUTION_PAYMENT", amount: 100000, date: dateInPeriod(nowP, 5), description: "Partial dues — Alzha", actorName: "Alzha" },
      { id: "sbx_mv_13", pocketId: "sbx_p2", direction: "OUT", category: "DIRECT_EXPENSE", amount: 44000, date: dateInPeriod(nowP, 6), description: "2x Aqua Gallon Refill [Gallon]", actorName: "Nabeel", expenseId: "sbx_e_now_2" },
    ];

    const budgets = {
      [nowP]: {
        sbx_c1: 100000,
        sbx_c2: 120000,
        sbx_c3: 200000,
        sbx_c4: 80000,
        sbx_c5: 50000,
      },
    };

    const transfers = [];
    const auditLogs = [
      { id: "sbx_a1", actorName: "Farhan", action: "CREATE_KOST", summary: "Sandbox kost \"Kebon Kacang House\" initialized for local preview.", createdAt: new Date().toISOString() },
    ];

    return { kost, members, pockets, categories, charges, expenses, reimbursements, movements, budgets, transfers, auditLogs };
  }

  function load() {
    try {
      const raw = localStorage.getItem(STORAGE_KEY);
      if (raw) {
        const parsed = JSON.parse(raw);
        if (parsed && parsed.kost && Array.isArray(parsed.members)) return parsed;
      }
    } catch (_) {}
    const fresh = createSeedState();
    save(fresh);
    return fresh;
  }

  function save(state) {
    try {
      localStorage.setItem(STORAGE_KEY, JSON.stringify(state));
    } catch (_) {}
  }

  function computePocketBalances(state) {
    const defaultId = (state.pockets.find((p) => p.isDefault) || state.pockets[0])?.id;
    const bal = {};
    state.pockets.forEach((p) => { bal[p.id] = 0; });
    state.movements.forEach((mv) => {
      const pid = mv.pocketId && bal[mv.pocketId] !== undefined ? mv.pocketId : defaultId;
      if (pid) bal[pid] += mv.direction === "IN" ? mv.amount : -mv.amount;
    });
    state.transfers.forEach((tr) => {
      if (bal[tr.fromPocketId] !== undefined) bal[tr.fromPocketId] -= tr.amount;
      if (bal[tr.toPocketId] !== undefined) bal[tr.toPocketId] += tr.amount;
    });
    return state.pockets.map((p) => ({ ...p, balance: bal[p.id] || 0 }));
  }

  function computeActualBalance(state) {
    return state.movements.reduce((acc, mv) => acc + (mv.direction === "IN" ? mv.amount : -mv.amount), 0);
  }

  function computeReportForPeriod(state, period) {
    const bounds = cycleBounds(period, state.kost.cycleStartDay || 1);
    let opening = 0;
    const pMoves = [];
    state.movements.forEach((mv) => {
      if (mv.date < bounds.start) {
        opening += mv.direction === "IN" ? mv.amount : -mv.amount;
      } else if (mv.date >= bounds.start && mv.date < bounds.end) {
        pMoves.push(mv);
      }
    });
    pMoves.sort((a, b) => a.date.localeCompare(b.date));

    let contributionInflow = 0, periodOpeningEntry = 0, adjustmentInflow = 0;
    let directExpenseOutflow = 0, reimbPayoutOutflow = 0, adjustmentOutflow = 0;
    let running = opening;
    const pocketMap = Object.fromEntries(state.pockets.map((p) => [p.id, p.name]));

    const movements = pMoves.map((mv) => {
      if (mv.direction === "IN") {
        running += mv.amount;
        if (mv.category === "CONTRIBUTION_PAYMENT") contributionInflow += mv.amount;
        else if (mv.category === "OPENING_BALANCE") periodOpeningEntry += mv.amount;
        else adjustmentInflow += mv.amount;
      } else {
        running -= mv.amount;
        if (mv.category === "DIRECT_EXPENSE") directExpenseOutflow += mv.amount;
        else if (mv.category === "REIMBURSEMENT_PAYOUT") reimbPayoutOutflow += mv.amount;
        else adjustmentOutflow += mv.amount;
      }
      return {
        ...mv,
        pocketName: pocketMap[mv.pocketId] || state.kost.cashAccountName,
        runningBalance: running,
      };
    });

    const totalCashInflow = periodOpeningEntry + contributionInflow + adjustmentInflow;
    const totalCashOutflow = directExpenseOutflow + reimbPayoutOutflow + adjustmentOutflow;
    const closingBalance = opening + totalCashInflow - totalCashOutflow;

    const catMap = Object.fromEntries(state.categories.map((c) => [c.id, c]));
    let directOp = 0, advanceOp = 0;
    const catTotals = {};
    state.expenses.forEach((e) => {
      if (e.status !== "CONFIRMED") return;
      if (e.expenseDate < bounds.start || e.expenseDate >= bounds.end) return;
      if (e.fundingSource === "DIRECT_CASH") directOp += e.amount;
      else advanceOp += e.amount;
      if (!catTotals[e.categoryId]) {
        const cat = catMap[e.categoryId] || { name: "Other", color: "#5d5370" };
        catTotals[e.categoryId] = { categoryId: e.categoryId, categoryName: cat.name, color: cat.color, amount: 0, txCount: 0 };
      }
      catTotals[e.categoryId].amount += e.amount;
      catTotals[e.categoryId].txCount += 1;
    });
    const totalOp = directOp + advanceOp;
    const categoryBreakdown = Object.values(catTotals)
      .sort((a, b) => b.amount - a.amount)
      .map((item) => ({ ...item, percentage: totalOp > 0 ? Math.round((item.amount / totalOp) * 1000) / 10 : 0 }));

    let totalBilled = 0, totalAllocated = 0;
    state.charges.forEach((ch) => {
      if (ch.period === period && ch.status !== "CANCELLED") {
        totalBilled += ch.amount;
        totalAllocated += ch.allocatedAmount;
      }
    });

    const openReimbs = state.reimbursements.filter((r) => r.status === "OUTSTANDING" || r.status === "PARTIALLY_SETTLED");
    const outstandingAmount = openReimbs.reduce((s, r) => s + Math.max(0, r.totalAmount - r.settledAmount), 0);

    return {
      period,
      prevPeriod: shiftPeriod(period, -1),
      nextPeriod: shiftPeriod(period, 1),
      kost: state.kost,
      currentTotalActualBalance: computeActualBalance(state),
      cashFlow: {
        openingBalance: opening,
        periodOpeningEntry,
        contributionInflow,
        adjustmentInflow,
        totalCashInflow,
        directExpenseOutflow,
        reimbursementPayoutOutflow: reimbPayoutOutflow,
        adjustmentOutflow,
        totalCashOutflow,
        closingBalance,
      },
      operatingExpenses: {
        direct: directOp,
        memberAdvance: advanceOp,
        total: totalOp,
        pending: 0,
        categoryBreakdown,
      },
      dues: {
        totalBilled,
        totalAllocated,
        totalUnpaid: Math.max(0, totalBilled - totalAllocated),
      },
      reimbursements: {
        outstandingAmount,
        outstandingCount: openReimbs.length,
      },
      movements,
    };
  }

  function buildSnapshot(period) {
    const state = load();
    const cycleDay = state.kost.cycleStartDay || 1;
    const p = period || currentPeriodStr(cycleDay);
    const bounds = cycleBounds(p, cycleDay);
    const report = computeReportForPeriod(state, p);
    const pockets = computePocketBalances(state);
    const catMap = Object.fromEntries(state.categories.map((c) => [c.id, c]));

    // Streaks
    const streaks = {};
    state.members.forEach((m) => {
      let s = 0;
      let cur = p;
      const curCh = state.charges.find((c) => c.memberId === m.id && c.period === cur && c.kind === "REGULAR");
      if (!curCh || curCh.status !== "PAID") cur = shiftPeriod(cur, -1);
      for (let i = 0; i < 12; i++) {
        const ch = state.charges.find((c) => c.memberId === m.id && c.period === cur && c.kind === "REGULAR");
        if (ch && ch.status === "PAID") { s++; cur = shiftPeriod(cur, -1); } else break;
      }
      streaks[m.id] = s;
    });

    const memberMap = Object.fromEntries(state.members.map((m) => [m.id, m]));
    const periodCharges = state.charges
      .filter((c) => c.period === p && c.status !== "CANCELLED")
      .map((c) => ({
        ...c,
        memberName: memberMap[c.memberId]?.displayName || "Resident",
        remainingAmount: Math.max(0, c.amount - c.allocatedAmount),
        streak: streaks[c.memberId] || 0,
      }));

    let paidMembersCount = 0;
    let configuredMonthlyTarget = 0;
    let hasCustomMemberDues = false;
    const activeMembers = state.members.filter((m) => m.isActive).map((m) => {
      const customAmt = m.customDuesAmount && Number(m.customDuesAmount) > 0 ? Number(m.customDuesAmount) : null;
      const effectiveMonthlyDues = customAmt || state.kost.monthlyDuesDefault;
      if (customAmt) hasCustomMemberDues = true;
      configuredMonthlyTarget += effectiveMonthlyDues;
      const mCh = periodCharges.filter((c) => c.memberId === m.id);
      const billed = mCh.reduce((s, c) => s + c.amount, 0);
      const paid = mCh.reduce((s, c) => s + c.allocatedAmount, 0);
      const rem = Math.max(0, billed - paid);
      const periodStatus = billed > 0 && rem === 0 ? "LUNAS" : paid > 0 ? "CICILAN" : billed > 0 ? "BELUM_BAYAR" : "TANPA_TAGIHAN";
      if (periodStatus === "LUNAS") paidMembersCount++;
      return {
        ...m,
        customDuesAmount: customAmt,
        duesTierLabel: m.duesTierLabel || "",
        effectiveMonthlyDues,
        isCustomDues: Boolean(customAmt),
        streak: streaks[m.id] || 0,
        periodBilled: billed,
        periodPaid: paid,
        periodRemaining: rem,
        periodStatus,
      };
    });

    const periodExpenses = state.expenses
      .filter((e) => e.expenseDate >= bounds.start && e.expenseDate < bounds.end)
      .sort((a, b) => b.expenseDate.localeCompare(a.expenseDate))
      .map((e) => {
        const cat = catMap[e.categoryId] || { name: "Other", color: "#5d5370" };
        const rmb = state.reimbursements.find((r) => r.expenseId === e.id);
        return {
          ...e,
          categoryName: cat.name,
          categoryColor: cat.color,
          reimbursementId: rmb ? rmb.id : null,
          reimbursementStatus: rmb ? rmb.status : null,
          reimbursementSettled: rmb ? rmb.settledAmount : 0,
        };
      });

    // Budget overview
    const bMap = state.budgets[p] || {};
    const realizedByCat = {};
    report.operatingExpenses.categoryBreakdown.forEach((b) => { realizedByCat[b.categoryId] = b; });
    let totalBudget = 0, totalRealized = 0;
    const budgetCats = state.categories
      .filter((c) => c.isActive || bMap[c.id] > 0 || realizedByCat[c.id])
      .map((c) => {
        const budgetAmount = Number(bMap[c.id] || 0);
        const realizedAmount = realizedByCat[c.id]?.amount || 0;
        totalBudget += budgetAmount;
        totalRealized += realizedAmount;
        const pct = budgetAmount > 0 ? Math.round((realizedAmount / budgetAmount) * 1000) / 10 : realizedAmount > 0 ? 100 : 0;
        const isOver = budgetAmount > 0 && realizedAmount > budgetAmount;
        return {
          categoryId: c.id,
          slug: c.slug,
          name: c.name,
          color: c.color,
          isActive: c.isActive,
          budgetAmount,
          realizedAmount,
          remainingAmount: budgetAmount - realizedAmount,
          percentUsed: pct,
          isOverBudget: isOver,
          status: budgetAmount > 0 ? (isOver ? "OVER_BUDGET" : pct >= 80 ? "NEAR_LIMIT" : "SAFE") : "UNSET",
        };
      });

    // 6-month series
    const series = [];
    for (let i = 5; i >= 0; i--) {
      const sp = shiftPeriod(p, -i);
      const srep = computeReportForPeriod(state, sp);
      series.push({
        period: sp,
        duesInflow: srep.cashFlow.contributionInflow,
        totalInflow: srep.cashFlow.totalCashInflow,
        operatingExpense: srep.operatingExpenses.total,
        cashOutflow: srep.cashFlow.totalCashOutflow,
        closingBalance: srep.cashFlow.closingBalance,
      });
    }

    const pocketMap = Object.fromEntries(state.pockets.map((pk) => [pk.id, pk.name]));
    const periodTransfers = state.transfers
      .filter((tr) => tr.date >= bounds.start && tr.date < bounds.end)
      .map((tr) => ({
        ...tr,
        fromPocketName: pocketMap[tr.fromPocketId] || "Pocket",
        toPocketName: pocketMap[tr.toPocketId] || "Pocket",
      }));

    const duesTarget = report.dues.totalBilled;
    const duesCollected = report.dues.totalAllocated;
    const duesRatio = duesTarget > 0 ? Math.round((duesCollected / duesTarget) * 1000) / 10 : 0;
    const actualBalance = report.currentTotalActualBalance;
    const outstandingReimb = report.reimbursements.outstandingAmount;
    const isAllClear = activeMembers.length > 0 && duesTarget > 0 && duesCollected >= duesTarget;
    let vesselMood = "quiet";
    if (duesTarget > 0 || actualBalance > 0) {
      if (actualBalance < outstandingReimb || (duesTarget > 0 && duesRatio < 35)) vesselMood = "drained";
      else if (duesRatio >= 75 || (duesTarget === 0 && actualBalance > 0)) vesselMood = "calm";
      else vesselMood = "balanced";
    }

    return {
      isSandbox: true,
      period: p,
      kost: state.kost,
      actor: activeMembers[0],
      pockets,
      transfers: periodTransfers,
      series,
      summary: {
        actualBalance,
        configuredMonthlyTarget,
        hasCustomMemberDues,
        duesTarget,
        duesCollected,
        duesRemaining: Math.max(0, duesTarget - duesCollected),
        duesRatio,
        paidMembersCount,
        activeMembersCount: activeMembers.length,
        isAllClear,
        periodCashInflow: report.cashFlow.totalCashInflow,
        periodCashOutflow: report.cashFlow.totalCashOutflow,
        periodOperatingExpense: report.operatingExpenses.total,
        outstandingReimbursement: outstandingReimb,
        outstandingReimbursementCount: report.reimbursements.outstandingCount,
        netCashAvailableAfterReimb: actualBalance - outstandingReimb,
        vesselMood,
        pendingJoinRequestsCount: 0,
      },
      activeMembers,
      allMembers: activeMembers,
      charges: periodCharges,
      payments: [],
      categories: state.categories,
      expenses: periodExpenses,
      reimbursements: state.reimbursements.map((r) => ({
        ...r,
        remainingAmount: Math.max(0, r.totalAmount - r.settledAmount),
      })),
      budget: {
        period: p,
        totalBudget,
        totalRealized,
        totalRemaining: totalBudget - totalRealized,
        overallPercent: totalBudget > 0 ? Math.round((totalRealized / totalBudget) * 1000) / 10 : 0,
        isOverBudget: totalBudget > 0 && totalRealized > totalBudget,
        categories: budgetCats,
      },
      report,
      pendingRequests: [],
      audit: { items: state.auditLogs, page: 1, perPage: 25, total: state.auditLogs.length, totalPages: 1 },
    };
  }

  function addAudit(state, action, summary) {
    state.auditLogs.unshift({ id: makeId("aud"), actorName: "Farhan", action, summary, createdAt: new Date().toISOString() });
    state.auditLogs = state.auditLogs.slice(0, 40);
  }

  window.ShikostSandbox = {
    getSnapshot: buildSnapshot,
    reset() {
      const fresh = createSeedState();
      save(fresh);
      return buildSnapshot();
    },
    generateCharges(period) {
      const state = load();
      let created = 0;
      state.members.filter((m) => m.isActive).forEach((m) => {
        const exists = state.charges.some((c) => c.memberId === m.id && c.period === period && c.kind === "REGULAR");
        if (!exists) {
          const amt = m.customDuesAmount && Number(m.customDuesAmount) > 0 ? Number(m.customDuesAmount) : state.kost.monthlyDuesDefault;
          const lbl = m.duesTierLabel ? ` (${m.duesTierLabel})` : "";
          state.charges.push({
            id: makeId("chg"),
            memberId: m.id,
            period,
            kind: "REGULAR",
            title: `Monthly Dues ${period}${lbl}`,
            amount: amt,
            allocatedAmount: 0,
            status: "UNPAID",
          });
          created++;
        }
      });
      if (created > 0) addAudit(state, "GENERATE_DUES", `Issued ${created} monthly dues charges for ${period}.`);
      save(state);
      return { createdCount: created };
    },
    updateMemberDues(memberId, { customDuesAmount, duesTierLabel, updateCurrentPeriodUnpaid, period }) {
      const state = load();
      const member = state.members.find((m) => m.id === memberId && m.isActive);
      if (!member) throw new Error("Resident not found.");
      const amt = customDuesAmount === null || customDuesAmount === "" ? null : Math.round(Number(customDuesAmount));
      if (amt !== null && (amt < 1000 || amt > 100000000)) throw new Error("Custom dues must be at least Rp1.000.");
      member.customDuesAmount = amt;
      member.duesTierLabel = (duesTierLabel || "").trim().slice(0, 40);
      if (updateCurrentPeriodUnpaid !== false && period) {
        const ch = state.charges.find((c) => c.memberId === memberId && c.period === period && c.kind === "REGULAR");
        if (ch && ch.status === "UNPAID" && ch.allocatedAmount === 0) {
          ch.amount = amt || state.kost.monthlyDuesDefault;
          ch.title = `Monthly Dues ${period}${member.duesTierLabel ? ` (${member.duesTierLabel})` : ""}`;
        }
      }
      addAudit(state, "UPDATE_MEMBER_DUES", `Set monthly dues for ${member.displayName} to ${amt ? `Rp${amt.toLocaleString("id-ID")}` : "Kost default"}.`);
      save(state);
    },
    recordPayment({ memberId, amount, period, pocketId, paidDate, note }) {
      const state = load();
      const amt = Math.round(Number(amount) || 0);
      if (amt <= 0) throw new Error("Amount must be positive.");
      const member = state.members.find((m) => m.id === memberId);
      if (!member) throw new Error("Resident not found.");
      const openCharges = state.charges.filter((c) => c.memberId === memberId && c.period === period && c.status !== "PAID" && c.status !== "CANCELLED");
      const totalRem = openCharges.reduce((s, c) => s + (c.amount - c.allocatedAmount), 0);
      if (openCharges.length === 0) throw new Error("No unpaid charges for this resident in this cycle.");
      if (amt > totalRem) throw new Error(`Amount exceeds remaining dues (${totalRem}).`);
      let rem = amt;
      openCharges.forEach((c) => {
        if (rem <= 0) return;
        const take = Math.min(rem, c.amount - c.allocatedAmount);
        c.allocatedAmount += take;
        c.status = c.allocatedAmount >= c.amount ? "PAID" : "PARTIALLY_PAID";
        rem -= take;
      });
      const defPocket = (state.pockets.find((p) => p.isDefault) || state.pockets[0])?.id;
      state.movements.push({
        id: makeId("mv"),
        pocketId: pocketId || defPocket,
        direction: "IN",
        category: "CONTRIBUTION_PAYMENT",
        amount: amt,
        date: paidDate || todayStr(),
        description: note ? `Dues ${member.displayName}: ${note}` : `Dues payment — ${member.displayName}`,
        actorName: "Farhan",
      });
      addAudit(state, "RECORD_DUES", `Recorded dues Rp${amt.toLocaleString("id-ID")} for ${member.displayName}.`);
      save(state);
    },
    recordExpense({ categoryId, title, amount, fundingSource, advancedByMemberId, pocketId, expenseDate, note }) {
      const state = load();
      const amt = Math.round(Number(amount) || 0);
      if (!title || title.trim().length < 2) throw new Error("Enter an expense title.");
      if (amt <= 0) throw new Error("Amount must be positive.");
      const cat = state.categories.find((c) => c.id === categoryId && c.isActive);
      if (!cat) throw new Error("Select an active category.");
      const date = expenseDate || todayStr();
      const expId = makeId("exp");
      const defPocket = (state.pockets.find((p) => p.isDefault) || state.pockets[0])?.id;

      if (fundingSource === "DIRECT_CASH") {
        if (computeActualBalance(state) < amt) throw new Error("Insufficient kost cash balance. Use Member Advance instead.");
        state.expenses.push({
          id: expId,
          categoryId,
          title: title.trim(),
          amount: amt,
          fundingSource: "DIRECT_CASH",
          status: "CONFIRMED",
          expenseDate: date,
          recorderName: "Farhan",
          advancerName: "",
          note: note || "",
        });
        state.movements.push({
          id: makeId("mv"),
          pocketId: pocketId || defPocket,
          direction: "OUT",
          category: "DIRECT_EXPENSE",
          amount: amt,
          date,
          description: `${title.trim()} [${cat.name}]`,
          actorName: "Farhan",
          expenseId: expId,
        });
        addAudit(state, "DIRECT_EXPENSE", `Recorded direct expense "${title.trim()}" (Rp${amt.toLocaleString("id-ID")}).`);
      } else {
        const adv = state.members.find((m) => m.id === advancedByMemberId) || state.members[0];
        state.expenses.push({
          id: expId,
          categoryId,
          title: title.trim(),
          amount: amt,
          fundingSource: "MEMBER_ADVANCE",
          status: "CONFIRMED",
          expenseDate: date,
          recorderName: "Farhan",
          advancerName: adv.displayName,
          advancedByMemberId: adv.id,
          note: note || "",
        });
        state.reimbursements.unshift({
          id: makeId("rmb"),
          expenseId: expId,
          expenseTitle: title.trim(),
          expenseDate: date,
          categoryName: cat.name,
          beneficiaryMemberId: adv.id,
          beneficiaryName: adv.displayName,
          totalAmount: amt,
          settledAmount: 0,
          status: "OUTSTANDING",
        });
        addAudit(state, "MEMBER_ADVANCE", `Recorded advance by ${adv.displayName}: "${title.trim()}" (Rp${amt.toLocaleString("id-ID")}).`);
      }
      save(state);
    },
    createSplitBill({ title, period, splitMode, amountPerMember, totalAmount, memberIds }) {
      const state = load();
      if (!title || title.trim().length < 2) throw new Error("Enter a split bill title.");
      const active = state.members.filter((m) => m.isActive);
      const chosen = Array.isArray(memberIds) && memberIds.length > 0 ? active.filter((m) => memberIds.includes(m.id)) : active;
      if (chosen.length === 0) throw new Error("Select at least one resident.");
      const base = splitMode === "SPLIT_TOTAL" ? Math.floor(Number(totalAmount) / chosen.length) : Math.round(Number(amountPerMember));
      const rem = splitMode === "SPLIT_TOTAL" ? Math.round(Number(totalAmount)) - base * chosen.length : 0;
      if (base < 1000) throw new Error("Split share must be at least Rp1.000.");
      chosen.forEach((m, idx) => {
        state.charges.push({
          id: makeId("chg"),
          memberId: m.id,
          period,
          kind: "ADDITIONAL",
          title: title.trim(),
          amount: base + (idx === 0 ? rem : 0),
          allocatedAmount: 0,
          status: "UNPAID",
        });
      });
      addAudit(state, "SPLIT_BILL", `Created split bill "${title.trim()}" across ${chosen.length} residents.`);
      save(state);
    },
    settleReimbursement(reimbId, { amount, pocketId, paidDate, note }) {
      const state = load();
      const amt = Math.round(Number(amount) || 0);
      const rmb = state.reimbursements.find((r) => r.id === reimbId);
      if (!rmb) throw new Error("Reimbursement not found.");
      const rem = rmb.totalAmount - rmb.settledAmount;
      if (amt <= 0 || amt > rem) throw new Error(`Enter an amount up to Rp${rem.toLocaleString("id-ID")}.`);
      if (computeActualBalance(state) < amt) throw new Error("Insufficient kost cash balance.");
      rmb.settledAmount += amt;
      rmb.status = rmb.settledAmount >= rmb.totalAmount ? "SETTLED" : "PARTIALLY_SETTLED";
      const defPocket = (state.pockets.find((p) => p.isDefault) || state.pockets[0])?.id;
      state.movements.push({
        id: makeId("mv"),
        pocketId: pocketId || defPocket,
        direction: "OUT",
        category: "REIMBURSEMENT_PAYOUT",
        amount: amt,
        date: paidDate || todayStr(),
        description: `Reimburse ${rmb.beneficiaryName}: ${rmb.expenseTitle}${note ? ` (${note})` : ""}`,
        actorName: "Farhan",
      });
      addAudit(state, "SETTLE_REIMBURSE", `Disbursed Rp${amt.toLocaleString("id-ID")} to ${rmb.beneficiaryName}.`);
      save(state);
    },
    voidExpense(expenseId, reason) {
      const state = load();
      if (!reason || reason.trim().length < 3) throw new Error("Provide a reason (min 3 characters).");
      const exp = state.expenses.find((e) => e.id === expenseId);
      if (!exp || exp.status === "REJECTED") throw new Error("Expense not found or already voided.");
      const rmb = state.reimbursements.find((r) => r.expenseId === expenseId);
      if (rmb && rmb.settledAmount > 0) throw new Error("Cannot void a reimbursement that already has payouts.");
      exp.status = "REJECTED";
      exp.note = exp.note ? `${exp.note} | [VOID: ${reason.trim()}]` : `[VOID: ${reason.trim()}]`;
      if (exp.fundingSource === "DIRECT_CASH") {
        const defPocket = (state.pockets.find((p) => p.isDefault) || state.pockets[0])?.id;
        state.movements.push({
          id: makeId("mv"),
          pocketId: defPocket,
          direction: "IN",
          category: "ADJUSTMENT",
          amount: exp.amount,
          date: todayStr(),
          description: `Reversal void expense: ${exp.title} (${reason.trim()})`,
          actorName: "Farhan",
        });
      }
      if (rmb) rmb.status = "CANCELLED";
      addAudit(state, "VOID_EXPENSE", `Voided "${exp.title}" — ${reason.trim()}.`);
      save(state);
    },
    createCategory({ name, color }) {
      const state = load();
      const clean = (name || "").trim();
      if (clean.length < 2) throw new Error("Category name must be at least 2 characters.");
      state.categories.push({ id: makeId("cat"), slug: clean.toLowerCase().replace(/[^a-z0-9]+/g, "-"), name: clean, color: color || "#745bc7", isActive: true });
      save(state);
    },
    updateCategory(catId, { name, color, isActive }) {
      const state = load();
      const cat = state.categories.find((c) => c.id === catId);
      if (!cat) throw new Error("Category not found.");
      if (name !== undefined && name.trim().length >= 2) cat.name = name.trim();
      if (color) cat.color = color;
      if (typeof isActive === "boolean") cat.isActive = isActive;
      save(state);
    },
    deleteCategory(catId) {
      const state = load();
      const used = state.expenses.some((e) => e.categoryId === catId);
      if (used) {
        const cat = state.categories.find((c) => c.id === catId);
        if (cat) cat.isActive = false;
      } else {
        state.categories = state.categories.filter((c) => c.id !== catId);
      }
      save(state);
    },
    createPocket({ name, role, openingBalance, isDefault }) {
      const state = load();
      const clean = (name || "").trim();
      if (clean.length < 2) throw new Error("Pocket name must be at least 2 characters.");
      if (isDefault) state.pockets.forEach((p) => { p.isDefault = false; });
      const id = makeId("pkt");
      state.pockets.push({ id, name: clean, role: role === "RESERVE" ? "RESERVE" : "DAILY", isDefault: Boolean(isDefault) });
      const open = Math.max(0, Math.round(Number(openingBalance) || 0));
      if (open > 0) {
        state.movements.push({ id: makeId("mv"), pocketId: id, direction: "IN", category: "OPENING_BALANCE", amount: open, date: todayStr(), description: `Opening balance (${clean})`, actorName: "Farhan" });
      }
      save(state);
    },
    updatePocket(pocketId, { name, role, isDefault }) {
      const state = load();
      const pk = state.pockets.find((p) => p.id === pocketId);
      if (!pk) throw new Error("Pocket not found.");
      if (name && name.trim().length >= 2) pk.name = name.trim();
      if (role === "DAILY" || role === "RESERVE") pk.role = role;
      if (isDefault) {
        state.pockets.forEach((p) => { p.isDefault = p.id === pocketId; });
      }
      save(state);
    },
    deletePocket(pocketId) {
      const state = load();
      if (state.pockets.length <= 1) throw new Error("Cannot delete the last pocket.");
      const withBal = computePocketBalances(state).find((p) => p.id === pocketId);
      if (!withBal) throw new Error("Pocket not found.");
      if (withBal.balance !== 0) throw new Error("Transfer remaining balance out before deleting.");
      state.pockets = state.pockets.filter((p) => p.id !== pocketId);
      if (!state.pockets.some((p) => p.isDefault)) state.pockets[0].isDefault = true;
      save(state);
    },
    recordTransfer({ fromPocketId, toPocketId, amount, occurredDate, note }) {
      const state = load();
      const amt = Math.round(Number(amount) || 0);
      if (!fromPocketId || !toPocketId || fromPocketId === toPocketId) throw new Error("Choose two different pockets.");
      if (amt <= 0) throw new Error("Amount must be positive.");
      const bals = Object.fromEntries(computePocketBalances(state).map((p) => [p.id, p.balance]));
      if ((bals[fromPocketId] || 0) < amt) throw new Error("Insufficient balance in source pocket.");
      state.transfers.unshift({ id: makeId("trf"), fromPocketId, toPocketId, amount: amt, date: occurredDate || todayStr(), note: note || "", actorName: "Farhan" });
      save(state);
    },
    upsertBudgets({ period, allocations }) {
      const state = load();
      const next = {};
      (allocations || []).forEach((a) => {
        if (a.categoryId) next[a.categoryId] = Math.max(0, Math.round(Number(a.amount) || 0));
      });
      state.budgets[period] = next;
      save(state);
    },
    updateSettings(patch) {
      const state = load();
      if (patch.name && patch.name.trim().length >= 2) state.kost.name = patch.name.trim();
      if (patch.monthlyDuesDefault >= 1000) state.kost.monthlyDuesDefault = Math.round(Number(patch.monthlyDuesDefault));
      if (patch.cycleStartDay >= 1 && patch.cycleStartDay <= 28) state.kost.cycleStartDay = Math.round(Number(patch.cycleStartDay));
      if (patch.accessMode) state.kost.accessMode = patch.accessMode;
      if (patch.joinPolicy) state.kost.joinPolicy = patch.joinPolicy;
      if (typeof patch.paymentInfo === "string") state.kost.paymentInfo = patch.paymentInfo.trim();
      save(state);
    },
    recordAdjustment({ direction, amount, description, occurredDate }) {
      const state = load();
      const amt = Math.round(Number(amount) || 0);
      if (amt <= 0 || !description || description.trim().length < 3) throw new Error("Enter positive amount and reason (min 3 chars).");
      if (direction === "OUT" && computeActualBalance(state) < amt) throw new Error("Insufficient cash balance.");
      const defPocket = (state.pockets.find((p) => p.isDefault) || state.pockets[0])?.id;
      state.movements.push({ id: makeId("mv"), pocketId: defPocket, direction, category: "ADJUSTMENT", amount: amt, date: occurredDate || todayStr(), description: `Adjustment: ${description.trim()}`, actorName: "Farhan" });
      save(state);
    },
  };
})();
