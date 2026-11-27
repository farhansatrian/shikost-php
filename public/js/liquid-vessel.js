/**
 * SHIKOST (雫) — Kost Liquid Vessel (Vanilla JS Canvas)
 * Faithful port of SHIKAS RaindropVessel.tsx adapted for shared kost dues & cash health.
 * Zero dependencies, DPR-aware, prefers-reduced-motion compliant, live splash bursts.
 */
(() => {
  const SKY_TOP_PAD = 82;
  const FLOOR_BOTTOM_PAD = 12;

  function pctToCanvasY(pct, height) {
    const usable = Math.max(80, height - SKY_TOP_PAD - FLOOR_BOTTOM_PAD);
    const clamped = Math.max(0, Math.min(100, pct));
    return height - FLOOR_BOTTOM_PAD - (clamped / 100) * usable;
  }

  class KostLiquidVessel {
    constructor(containerEl, canvasEl) {
      this.container = containerEl;
      this.canvas = canvasEl;
      this.ctx = canvasEl.getContext("2d");
      this.reducedMotion =
        typeof window !== "undefined" &&
        window.matchMedia &&
        window.matchMedia("(prefers-reduced-motion: reduce)").matches;

      this.targetPct = 0;
      this.currentPct = 0;
      this.waveEnergy = 0.4;
      this.mood = "quiet";
      this.isDeficit = false;

      this.drops = [];
      this.splashes = [];
      this.ripples = [];
      this.bubbles = [];

      this.width = 300;
      this.height = 260;
      this.t = 0;
      this.spawnAcc = 0;
      this.rafId = 0;

      this.resize();
      this.initBubbles();

      if (typeof ResizeObserver !== "undefined") {
        this.ro = new ResizeObserver(() => this.resize());
        this.ro.observe(this.container);
      } else {
        window.addEventListener("resize", () => this.resize());
      }

      this.container.addEventListener("click", (e) => this.handleClick(e));
      this.loop();
    }

    resize() {
      const rect = this.container.getBoundingClientRect();
      this.width = Math.max(180, Math.floor(rect.width || 300));
      this.height = Math.max(220, Math.floor(rect.height || 260));
      const dpr = Math.min(window.devicePixelRatio || 1, 2);
      this.canvas.width = Math.floor(this.width * dpr);
      this.canvas.height = Math.floor(this.height * dpr);
      this.canvas.style.width = `${this.width}px`;
      this.canvas.style.height = `${this.height}px`;
      if (this.ctx) {
        this.ctx.setTransform(dpr, 0, 0, dpr, 0, 0);
      }
    }

    initBubbles() {
      this.bubbles = [];
      for (let i = 0; i < 9; i++) {
        this.bubbles.push({
          x: Math.random() * this.width,
          y: this.height * (0.6 + Math.random() * 0.36),
          r: 1.2 + Math.random() * 2,
          vy: 0.22 + Math.random() * 0.34,
          alpha: 0.22 + Math.random() * 0.28,
        });
      }
    }

    setState({ ratio = 0, mood = "quiet", isDeficit = false }) {
      this.mood = mood;
      this.isDeficit = Boolean(isDeficit);
      this.targetPct = this.isDeficit ? 6 : Math.max(0, Math.min(100, Number(ratio) || 0));
      if (this.reducedMotion) {
        this.currentPct = this.targetPct;
        this.drawFrame();
      }
    }

    burst(kind = "income") {
      const w = this.width;
      const waterY = pctToCanvasY(this.currentPct, this.height);

      if (kind === "reimbursed") {
        for (let i = 0; i < 11; i++) {
          this.drops.push({
            x: w * (0.16 + Math.random() * 0.68),
            y: -10 - Math.random() * 65,
            vy: 3.9 + Math.random() * 2.2,
            vx: 0,
            len: 12 + Math.random() * 8,
            color: i % 2 === 0 ? "#1f8f6b" : "#2276a8",
            alpha: 0.88,
            isBurst: true,
          });
        }
        for (let i = 0; i < 3; i++) {
          this.ripples.push({
            x: w * (0.24 + i * 0.26),
            rx: 5,
            maxRx: 48 + Math.random() * 18,
            color: "#1f8f6b",
            alpha: 0.82,
          });
        }
        this.waveEnergy = Math.min(2.3, this.waveEnergy + 1.0);
      } else if (kind === "income") {
        for (let i = 0; i < 15; i++) {
          this.drops.push({
            x: w * (0.14 + Math.random() * 0.72),
            y: -10 - Math.random() * 80,
            vy: 4.3 + Math.random() * 2.5,
            vx: 0,
            len: 14 + Math.random() * 10,
            color: i % 2 === 0 ? "#2276a8" : "#569fd4",
            alpha: 0.92,
            isBurst: true,
          });
        }
        this.waveEnergy = Math.min(2.6, this.waveEnergy + 1.3);
      } else {
        for (let i = 0; i < 14; i++) {
          this.splashes.push({
            x: w * (0.18 + Math.random() * 0.64),
            y: waterY,
            vx: (Math.random() - 0.5) * 2.8,
            vy: -(1.8 + Math.random() * 2.4),
            r: 2 + Math.random() * 2,
            color: i % 2 === 0 ? "#d749d5" : "#ef85e8",
            alpha: 0.9,
          });
        }
        for (let i = 0; i < 3; i++) {
          this.ripples.push({
            x: w * (0.25 + i * 0.25),
            rx: 6,
            maxRx: 50 + Math.random() * 20,
            color: "#d749d5",
            alpha: 0.84,
          });
        }
        this.waveEnergy = Math.min(2.6, this.waveEnergy + 1.4);
      }
    }

    handleClick(e) {
      const rect = this.container.getBoundingClientRect();
      const clickX = Math.max(14, Math.min(rect.width - 14, e.clientX - rect.left));
      const clickY = Math.max(8, e.clientY - rect.top);
      const waterY = pctToCanvasY(this.currentPct, rect.height);

      if (clickY < waterY) {
        this.drops.push({
          x: clickX,
          y: clickY,
          vy: 5.2,
          vx: 0,
          len: 16,
          color: this.isDeficit ? "#d749d5" : "#2276a8",
          alpha: 0.95,
          isBurst: true,
        });
      } else {
        this.ripples.push({
          x: clickX,
          rx: 4,
          maxRx: 48,
          color: this.isDeficit ? "#d749d5" : "#2276a8",
          alpha: 0.9,
        });
        for (let i = 0; i < 4; i++) {
          this.splashes.push({
            x: clickX,
            y: waterY,
            vx: (Math.random() - 0.5) * 2.4,
            vy: -(1.3 + Math.random() * 2),
            r: 1.7,
            color: i % 2 === 0 ? "#745bc7" : "#ef85e8",
            alpha: 0.88,
          });
        }
      }
      this.waveEnergy = Math.min(2.4, this.waveEnergy + 0.9);
    }

    drawFrame() {
      const ctx = this.ctx;
      if (!ctx) return;
      const w = this.width;
      const h = this.height;
      ctx.clearRect(0, 0, w, h);

      this.currentPct += (this.targetPct - this.currentPct) * (this.reducedMotion ? 0.35 : 0.055);
      this.waveEnergy += (0.4 - this.waveEnergy) * 0.025;

      const waterY = pctToCanvasY(this.currentPct, h);

      // Lavender atmospheric sky
      const skyGrad = ctx.createLinearGradient(0, 0, 0, h);
      skyGrad.addColorStop(0, "rgba(239, 233, 253, 0.54)");
      skyGrad.addColorStop(0.65, "rgba(253, 244, 252, 0.24)");
      skyGrad.addColorStop(1, "rgba(229, 220, 251, 0.38)");
      ctx.fillStyle = skyGrad;
      ctx.fillRect(0, 0, w, h);

      // Ambient rain streaks
      if (!this.reducedMotion) {
        const rate =
          this.mood === "drained" ? 0.2 : this.mood === "balanced" ? 0.1 : this.mood === "calm" ? 0.065 : 0.035;
        this.spawnAcc += rate;
        while (this.spawnAcc >= 1) {
          this.spawnAcc -= 1;
          this.drops.push({
            x: 10 + Math.random() * (w - 20),
            y: -16,
            vy: this.mood === "drained" ? 4.6 + Math.random() * 2 : 2.8 + Math.random() * 1.6,
            vx: this.mood === "drained" ? -0.5 : 0,
            len: this.mood === "drained" ? 15 + Math.random() * 8 : 11 + Math.random() * 7,
            color:
              this.mood === "drained"
                ? Math.random() > 0.35 ? "#d749d5" : "#745bc7"
                : Math.random() > 0.3 ? "#2276a8" : "#745bc7",
            alpha: this.mood === "drained" ? 0.58 : 0.45,
          });
        }
      }

      // Update & draw drops
      const nextDrops = [];
      for (const d of this.drops) {
        if (!this.reducedMotion) {
          d.x += d.vx;
          d.y += d.vy;
        }
        if (d.y >= waterY) {
          this.ripples.push({
            x: d.x,
            rx: 2,
            maxRx: d.isBurst ? 34 : 18,
            color: d.color,
            alpha: d.isBurst ? 0.78 : 0.48,
          });
          this.waveEnergy = Math.min(2.3, this.waveEnergy + (d.isBurst ? 0.08 : 0.018));
          continue;
        }
        ctx.save();
        ctx.strokeStyle = d.color;
        ctx.globalAlpha = d.alpha;
        ctx.lineWidth = d.isBurst ? 1.5 : 1.05;
        ctx.beginPath();
        ctx.moveTo(d.x, d.y - d.len);
        ctx.lineTo(d.x + d.vx * 2, d.y);
        ctx.stroke();
        ctx.restore();
        if (d.x > -20 && d.x < w + 20) nextDrops.push(d);
      }
      this.drops = nextDrops.slice(-65);

      const ampBase =
        this.currentPct <= 0.5 ? 0.8 : this.reducedMotion ? 2.0 : 2.5 + this.waveEnergy * 2.3;
      const getWaveY = (x, phase, freq, scale) =>
        waterY +
        Math.sin(x * freq + this.t * 0.03 + phase) * (ampBase * scale) +
        Math.cos(x * freq * 1.65 - this.t * 0.02 + phase) * (ampBase * 0.4 * scale);

      // Back translucent wave
      ctx.beginPath();
      ctx.moveTo(0, h);
      for (let x = 0; x <= w; x += 6) {
        ctx.lineTo(x, getWaveY(x, 2.0, 0.022, 0.85));
      }
      ctx.lineTo(w, h);
      ctx.closePath();
      ctx.fillStyle = this.isDeficit ? "rgba(215, 73, 213, 0.25)" : "rgba(116, 91, 199, 0.24)";
      ctx.fill();

      // Primary gradient water body
      ctx.beginPath();
      ctx.moveTo(0, h);
      for (let x = 0; x <= w; x += 5) {
        ctx.lineTo(x, getWaveY(x, 0, 0.026, 1));
      }
      ctx.lineTo(w, h);
      ctx.closePath();

      const waterGrad = ctx.createLinearGradient(0, waterY - 6, 0, h);
      if (this.isDeficit || this.mood === "drained") {
        waterGrad.addColorStop(0, "rgba(239, 133, 232, 0.66)");
        waterGrad.addColorStop(0.55, "rgba(215, 73, 213, 0.6)");
        waterGrad.addColorStop(1, "rgba(116, 91, 199, 0.72)");
      } else if (this.mood === "calm") {
        waterGrad.addColorStop(0, "rgba(56, 152, 204, 0.56)");
        waterGrad.addColorStop(0.5, "rgba(116, 91, 199, 0.58)");
        waterGrad.addColorStop(1, "rgba(192, 92, 230, 0.52)");
      } else {
        waterGrad.addColorStop(0, "rgba(116, 91, 199, 0.52)");
        waterGrad.addColorStop(0.55, "rgba(192, 92, 230, 0.56)");
        waterGrad.addColorStop(1, "rgba(215, 73, 213, 0.54)");
      }
      ctx.fillStyle = waterGrad;
      ctx.fill();

      // Shimmering surface crest line
      ctx.beginPath();
      for (let x = 0; x <= w; x += 5) {
        const y = getWaveY(x, 0, 0.026, 1);
        if (x === 0) ctx.moveTo(x, y);
        else ctx.lineTo(x, y);
      }
      ctx.strokeStyle = "rgba(255, 255, 255, 0.86)";
      ctx.lineWidth = 1.6;
      ctx.stroke();

      // Rising bubbles
      for (const b of this.bubbles) {
        if (!this.reducedMotion) {
          b.y -= b.vy;
          b.x += Math.sin(this.t * 0.02 + b.y * 0.05) * 0.16;
        }
        if (b.y < waterY + 8) {
          b.y = h - 4;
          b.x = 12 + Math.random() * (w - 24);
        }
        if (b.y > waterY + 6 && b.y < h) {
          ctx.save();
          ctx.strokeStyle = "rgba(255, 255, 255, 0.72)";
          ctx.globalAlpha = b.alpha;
          ctx.lineWidth = 1;
          ctx.beginPath();
          ctx.arc(b.x, b.y, b.r, 0, Math.PI * 2);
          ctx.stroke();
          ctx.restore();
        }
      }

      // Surface ripples
      const nextRipples = [];
      for (const rip of this.ripples) {
        if (!this.reducedMotion) {
          rip.rx += 1.05;
          rip.alpha *= 0.945;
        }
        if (rip.rx < rip.maxRx && rip.alpha > 0.04) {
          const ry = getWaveY(rip.x, 0, 0.026, 1);
          ctx.save();
          ctx.strokeStyle = rip.color;
          ctx.globalAlpha = rip.alpha;
          ctx.lineWidth = 1.25;
          ctx.beginPath();
          ctx.ellipse(rip.x, ry + 1.5, rip.rx, Math.max(2, rip.rx * 0.24), 0, 0, Math.PI * 2);
          ctx.stroke();
          ctx.restore();
          nextRipples.push(rip);
        }
      }
      this.ripples = nextRipples.slice(-28);

      // Splash beads
      const nextSplashes = [];
      for (const sp of this.splashes) {
        if (!this.reducedMotion) {
          sp.x += sp.vx;
          sp.y += sp.vy;
          sp.vy += 0.14;
          sp.alpha *= 0.955;
        }
        if (sp.alpha > 0.05 && sp.y < h) {
          ctx.save();
          ctx.fillStyle = sp.color;
          ctx.globalAlpha = sp.alpha;
          ctx.beginPath();
          ctx.arc(sp.x, sp.y, sp.r, 0, Math.PI * 2);
          ctx.fill();
          ctx.restore();
          nextSplashes.push(sp);
        }
      }
      this.splashes = nextSplashes.slice(-36);

      // Percentage wall ticks (100% / 75% / 50% / 25%)
      ctx.save();
      ctx.strokeStyle = "rgba(116, 91, 199, 0.36)";
      ctx.fillStyle = "rgba(74, 62, 99, 0.78)";
      ctx.font = '500 9px "JetBrains Mono", monospace';
      ctx.textAlign = "right";
      for (const pct of [100, 75, 50, 25]) {
        const ty = Math.round(pctToCanvasY(pct, h));
        ctx.beginPath();
        ctx.moveTo(w - 9, ty);
        ctx.lineTo(w, ty);
        ctx.stroke();
        ctx.fillText(`${pct}%`, w - 12, ty + 3);
      }
      ctx.restore();

      this.t += 1;
    }

    loop() {
      this.drawFrame();
      if (!this.reducedMotion) {
        this.rafId = window.requestAnimationFrame(() => this.loop());
      }
    }

    destroy() {
      if (this.rafId) {
        window.cancelAnimationFrame(this.rafId);
        this.rafId = 0;
      }
      if (this.ro) {
        this.ro.disconnect();
        this.ro = null;
      }
    }
  }

  window.ShikostLiquidVesselClass = KostLiquidVessel;
  window.KostLiquidVessel = KostLiquidVessel;
})();
