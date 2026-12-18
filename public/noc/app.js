/* Painel NOC · CODEXBOX — front-end (JS puro + uPlot) */
(async function () {
  "use strict";

  const css = getComputedStyle(document.documentElement);
  const C = {
    down: css.getPropertyValue("--down").trim(),
    up: css.getPropertyValue("--up").trim(),
    violet: "#9887ef",
    grid: "#1c232e",
    axis: "#8d97a6",
  };

  // ---------------------------------------------------------------- dados
  // window.API pode ser trocado (prévia/demonstração). Padrão: backend Laravel.
  const API = window.API || {
    async get(path) {
      const r = await fetch("api/" + path, { headers: { Accept: "application/json" }, credentials: "same-origin" });
      if (r.status === 401 || r.status === 419) { location.href = "login"; throw new Error("sessão expirada"); }
      if (!r.ok) throw new Error("HTTP " + r.status);
      return r.json();
    },
  };

  // ---------------------------------------------------------------- formatos
  const $ = (id) => document.getElementById(id);
  const nf1 = new Intl.NumberFormat("pt-BR", { maximumFractionDigits: 1, minimumFractionDigits: 1 });
  const nf0 = new Intl.NumberFormat("pt-BR", { maximumFractionDigits: 0 });

  function bps(v, html) {
    if (v == null || isNaN(v)) return "—";
    const u = [["Gbps", 1e9], ["Mbps", 1e6], ["Kbps", 1e3]].find(([, d]) => Math.abs(v) >= d) || ["bps", 1];
    const n = v / u[1];
    const s = n >= 100 ? nf0.format(n) : nf1.format(n);
    return html ? `${s}<small>${u[0]}</small>` : `${s} ${u[0]}`;
  }
  function bytes(v, html) {
    if (v == null || isNaN(v)) return "—";
    const u = [["TB", 1e12], ["GB", 1e9], ["MB", 1e6], ["KB", 1e3]].find(([, d]) => v >= d) || ["B", 1];
    const n = v / u[1];
    const s = n >= 100 ? nf0.format(n) : nf1.format(n);
    return html ? `${s}<small>${u[0]}</small>` : `${s} ${u[0]}`;
  }
  function dur(s) {
    if (s == null) return "—";
    const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60);
    if (d) return `${d}d ${h}h`;
    if (h) return `${h}h ${m}min`;
    return `${m}min`;
  }
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const timeFmt = new Intl.DateTimeFormat("pt-BR", { hour: "2-digit", minute: "2-digit" });
  const dayFmt = new Intl.DateTimeFormat("pt-BR", { day: "2-digit", month: "2-digit" });
  const fullFmt = new Intl.DateTimeFormat("pt-BR", { day: "2-digit", month: "2-digit", hour: "2-digit", minute: "2-digit" });
  function sigClass(dbm, weak) { return dbm == null ? "" : dbm < weak ? "bad" : dbm < weak + 3 ? "mid" : "good"; }

  // ---------------------------------------------------------------- estado
  // sempre abre em 1h (pedido do Jose Ian); a troca vale só enquanto a página estiver aberta
  let range = "1h";
  const sel = { rb: localStorage.getItem("noc.rb") || "", olt: localStorage.getItem("noc.olt") || "" };
  const q = (path) => path + (path.includes("?") ? "&" : "?") + `rb=${encodeURIComponent(sel.rb)}&olt=${encodeURIComponent(sel.olt)}`;
  let weakDbm = -27;
  const charts = {};

  document.querySelectorAll("#ranges button").forEach((b) => {
    b.classList.toggle("on", b.dataset.r === range);
    b.onclick = () => {
      range = b.dataset.r;
      document.querySelectorAll("#ranges button").forEach((x) => x.classList.toggle("on", x === b));
      loadSeries();
    };
  });

  // ---------------------------------------------------------------- gráficos
  function tooltipPlugin(fmt) {
    let tip;
    return {
      hooks: {
        init(u) {
          tip = document.createElement("div");
          tip.className = "tip";
          u.over.appendChild(tip);
          u.over.addEventListener("mouseleave", () => (tip.style.display = "none"));
          u.over.addEventListener("mouseenter", () => (tip.style.display = "block"));
        },
        setCursor(u) {
          const i = u.cursor.idx;
          if (i == null) { tip.style.display = "none"; return; }
          const ts = u.data[0][i];
          let rows = "";
          for (let s = 1; s < u.series.length; s++) {
            const sr = u.series[s];
            if (!sr.show) continue;
            rows += `<div class="r"><span><i style="background:${sr._color}"></i>${esc(sr.label)}</span><b class="num">${fmt((u._raw || u.data)[s][i])}</b></div>`;
          }
          tip.innerHTML = `<div class="t">${range === "30d" && u._daily ? dayFmt.format(ts * 1000) : fullFmt.format(ts * 1000)}</div>${rows}`;
          tip.style.display = "block";
          const left = u.cursor.left, w = tip.offsetWidth;
          tip.style.left = (left + w + 24 > u.over.clientWidth ? left - w - 12 : left + 12) + "px";
          tip.style.top = Math.max(0, u.cursor.top - 20) + "px";
        },
      },
    };
  }

  // altura padrão dos gráficos (compacto, estilo Grafana)
  const CH = window.innerWidth <= 760 ? 190 : 170;
  // cor de cada linha: a escolhida no painel (clicando na cor da legenda) ou a padrão
  const colorOf = (el, i, def) => window.NocColors?.get(`${el}:${i}`) || def;
  // altura: a padrão ou a que o usuário arrastou no Editar layout (--chh no bloco)
  const chartH = (box) => parseFloat(getComputedStyle(box).getPropertyValue("--chh")) || box._baseH || CH;
  const panelRO = new ResizeObserver(() => fitSoon());
  function makeChart(el, series, fmt, opts = {}) {
    const box = $(el);
    box._baseH = opts.height || CH;
    const height = chartH(box);
    const o = {
      width: box.clientWidth,
      height,
      padding: [8, 8, 0, 0],
      // com o − / + da página (zoom no <html>) a posição do mouse chega escalada: corrige para o cursor ficar embaixo do mouse
      cursor: { points: { size: 8, width: 2, stroke: "#0b0f15" }, y: false, drag: { x: false },
        move: (u, left, top) => { const z = Number(document.documentElement.style.zoom) || 1; return z === 1 ? [left, top] : [left / z, top / z]; } },
      legend: { show: false },
      scales: { x: { time: true }, y: opts.log
        // escala log: tráfego baixo (bps/Kbps) e picos (centenas de Mbps) aparecem no mesmo gráfico
        ? { distr: 3, log: 10, range: (u, min, max) => [Math.pow(10, Math.floor(Math.log10(Math.max(1, min)))), Math.pow(10, Math.ceil(Math.log10(Math.max(10, max * 1.05))))] }
        : { range: (u, min, max) => [opts.yMin ?? 0, max ? max * 1.12 : 1] } },
      axes: [
        { stroke: C.axis, grid: { stroke: C.grid, width: 1 }, ticks: { show: false }, font: "11px system-ui", size: opts.thin ? 26 : 50,
          values: opts.xValues || ((u, v) => {
            const span = u.scales.x.max - u.scales.x.min;
            return v.map((t) => (span > 3 * 86400 ? dayFmt : timeFmt).format(t * 1000));
          }) },
        { stroke: C.axis, grid: { stroke: C.grid, width: 1 }, ticks: { show: false }, font: "11px system-ui",
          size: 70, space: opts.thin ? 22 : 30, values: (u, v) => v.map((x) => (x == null ? "" : fmt(x))),
          splits: opts.log ? (u, ai, min, max) => { const out = []; for (let p = Math.round(Math.log10(min)); Math.pow(10, p) <= max * 1.001; p++) out.push(Math.pow(10, p)); return out; } : undefined },
      ],
      series: [{}].concat(series.map((s, i) => ({ ...s, color: colorOf(el, i, s.color) })).map((s) => ({
        label: s.label,
        stroke: s.color,
        _color: s.color,
        width: opts.thin ? 1.5 : 2,
        fill: s.fill === false ? undefined : s.color + (opts.thin ? "18" : "22"),
        points: { show: false },
        spanGaps: false,
        paths: opts.bars ? uPlot.paths.bars({ size: [0.7, 40], gap: 2, align: s.align || 0 }) : undefined,
      }))),
      plugins: [tooltipPlugin(fmt)],
    };
    if (opts.bars) o.series.forEach((s, i) => { if (i) { s.fill = s.stroke; } });
    box.innerHTML = "";
    const u = new uPlot(o, [[]].concat(series.map(() => [])), box);
    u._daily = !!opts.daily;
    charts[el] = u;
    // acompanha a largura do painel (zoom, menu recolhido, painel que aparece depois)
    // o painel muda de altura depois (vizinho da linha carregou dados, bloco redimensionado): o gráfico se reajusta
    const pan = box.closest(".panel");
    if (pan && !pan._fitObs) { pan._fitObs = true; panelRO.observe(pan); }
    if (!box._ro) {
      box._ro = new ResizeObserver(() => {
        const c = charts[el], w = box.clientWidth;
        if (c && w && Math.abs(c.width - w) > 1) { c.setSize({ width: w, height: c.height }); fitSoon(); }
      });
      box._ro.observe(box);
    }
    return u;
  }

  // ---- gráficos de tráfego no estilo Grafana: linha fina, tabela Mín/Máx/Atual embaixo e escala que se adapta
  // Auto: quando um pico é muito maior que o tráfego normal (ex.: speedtest), passa para escala log, para o tráfego
  // de poucos bps/Kbps não virar uma linha reta no zero. Linear e Log ficam fixos (lembra no navegador).
  const traffic = {};
  function trafficChart(el, series, opts) {
    traffic[el] = { series, opts, fmt: (v) => bps(v), scale: true, data: null, log: false, mode: localStorage.getItem("noc.scale." + el) || "auto" };
    makeChart(el, series, traffic[el].fmt, { ...opts, thin: true });
    trafficTable(el);
  }
  // os demais gráficos (PPPoE, ping, CPU, consumo diário...) no mesmo padrão: linha fina, altura baixa e tabela Mín/Máx/Atual
  function gChart(el, series, fmt, opts = {}) {
    traffic[el] = { series, opts, fmt, scale: false, data: null, log: false, mode: "linear" };
    makeChart(el, series, fmt, { ...opts, thin: true });
    trafficTable(el);
    return charts[el];
  }
  function needsLog(data) {
    const v = [];
    for (let s = 1; s < data.length; s++) for (const x of data[s]) if (x != null && x > 0) v.push(x);
    if (v.length < 10) return false;
    v.sort((a, b) => a - b);
    const p90 = Math.max(v[Math.floor(0.9 * (v.length - 1))], 1);
    return v[v.length - 1] > 8 * p90;
  }
  function setTraffic(el, data) {
    const t = traffic[el];
    t.data = data;
    const log = t.scale && (t.mode === "log" || (t.mode === "auto" && needsLog(data)));
    if (t.scale && (log !== t.log || !charts[el])) {
      t.log = log;
      makeChart(el, t.series, t.fmt, { ...t.opts, thin: true, log });
    }
    const u = charts[el];
    u._raw = data;
    u.setData(log ? [data[0]].concat(data.slice(1).map((a) => a.map((x) => (x == null ? null : Math.max(x, 1))))) : data);
    trafficTable(el);
  }
  function trafficTable(el) {
    const t = traffic[el], box = $(el);
    let tb = box.nextElementSibling;
    if (!tb || !tb.classList.contains("lgt")) {
      tb = document.createElement("div");
      tb.className = "lgt";
      box.after(tb);
      tb.addEventListener("click", (e) => {
        const sw = e.target.closest("i[data-ci]");
        if (sw && window.NocColors?.can) { window.NocColors.pick(sw, `${el}:${sw.dataset.ci}`, t.series[Number(sw.dataset.ci)]?.color); return; }
        const b = e.target.closest("button[data-m]");
        if (!b) return;
        t.mode = b.dataset.m;
        localStorage.setItem("noc.scale." + el, t.mode);
        if (t.data) setTraffic(el, t.data); else trafficTable(el);
      });
    }
    const rows = t.series.map((s, i) => {
      const v = (t.data?.[i + 1] || []).filter((x) => x != null);
      const last = v.length ? v[v.length - 1] : null;
      const f = (x) => (x == null ? "—" : t.fmt(x));
      const col = colorOf(el, i, s.color);
      return `<tr><td><i data-ci="${i}" style="background:${col}" ${window.NocColors?.can ? 'class="pick" title="Clique para trocar a cor"' : ""}></i>${esc(s.label)}</td><td>${v.length ? f(Math.min(...v)) : "—"}</td><td>${v.length ? f(Math.max(...v)) : "—"}</td><td><b>${f(last)}</b></td></tr>`;
    }).join("");
    const modes = [["auto", "Auto"], ["linear", "Linear"], ["log", "Log"]];
    const scl = `Escala ${modes.map(([m, n]) => `<button type="button" data-m="${m}" class="${t.mode === m ? "on" : ""}">${n}${m === "auto" && t.mode === "auto" && t.log ? " (log)" : ""}</button>`).join("")}`;
    tb.innerHTML = `<table><thead><tr><th>Nome</th><th>Mín</th><th>Máx</th><th>${t.opts.lastLabel || "Atual"}</th></tr></thead><tbody>${rows}</tbody></table>`;
    if (!t.scale) return;
    // botões de escala no título do painel (economiza altura, como no Grafana)
    const h2 = box.closest(".panel")?.querySelector("h2");
    let sc = h2?.querySelector(".scl");
    if (h2 && !sc) {
      sc = document.createElement("span");
      sc.className = "scl";
      sc.title = "Auto usa escala log quando um pico esconde o tráfego normal";
      sc.addEventListener("click", pick);
      h2.appendChild(sc);
    }
    if (sc) sc.innerHTML = scl; else tb.insertAdjacentHTML("beforeend", `<div class="scl">${scl}</div>`);
    function pick(e) {
      const b = e.target.closest("button[data-m]");
      if (!b) return;
      t.mode = b.dataset.m;
      localStorage.setItem("noc.scale." + el, t.mode);
      if (t.data) setTraffic(el, t.data); else trafficTable(el);
    }
  }

  function initCharts() {
    trafficChart("c-wan", [{ label: "Download (entrada)", color: C.down }, { label: "Upload (saída)", color: C.up }], {});
    gChart("c-pppoe", [{ label: "Clientes online", color: C.down }], (v) => (v == null ? "—" : nf0.format(v)), { yMin: null });
    trafficChart("c-olt", [{ label: "Download", color: C.down }, { label: "Upload", color: C.up }], {});
    gChart("c-onu", [{ label: "ONUs online", color: C.down }], (v) => (v == null ? "—" : nf0.format(v)), { yMin: null });
    gChart("c-ping", [{ label: "Latência até a OLT", color: C.down }], (v) => (v == null ? "—" : nf1.format(v) + " ms"));
    gChart("c-rb", [{ label: "CPU", color: C.down, fill: false }, { label: "Memória", color: C.violet, fill: false }],
      (v) => (v == null ? "—" : nf0.format(v) + "%"));
    gChart("c-usage", [{ label: "Download", color: C.down, align: -1 }, { label: "Upload", color: C.up, align: 1 }],
      (v) => bytes(v), { bars: true, daily: true, lastLabel: "Hoje", height: window.innerWidth <= 760 ? 190 : 240, xValues: (u, v) => v.map((t) => dayFmt.format(t * 1000)) });
    // gráficos de PPPoE e ONUs: eixo y livre (não começa em zero)
    ["c-pppoe", "c-onu"].forEach((id) => {
      charts[id].scales.y.range = (u, min, max) => {
        const pad = Math.max(5, (max - min) * 0.15);
        return [Math.max(0, Math.floor(min - pad)), Math.ceil(max + pad)];
      };
    });
  }

  // ping da RB: uma linha por destino (até 3), cores fixas por posição do destino
  const pingColors = [C.down, C.up, C.violet, "#2bb3a8", "#e05fa8", "#d9b44a", "#7fb8ff", "#b07a4f"];
  let pingTargets = null;
  let pingNames = [];
  function setPingTargets(list, names) {
    list = list || [];
    pingNames = names || list;
    const key = list.join(",") + "|" + pingNames.join(",");
    if (pingTargets === key) return;
    pingTargets = key;
    document.querySelectorAll(".rbping").forEach((el) => (el.hidden = !list.length));
    if (!list.length) return;
    const series = list.map((t, i) => ({ label: pingNames[i] || t, color: pingColors[i], fill: false }));
    document.querySelectorAll(".rbping-legend").forEach((el) => {
      el.innerHTML = list.map((t, i) => `<span title="${esc(t)}"><i style="background:${pingColors[i]}"></i>${esc(pingNames[i] || t)}</span>`).join("");
    });
    gChart("c-rbloss", series, (v) => (v == null ? "—" : nf1.format(v) + "%"));
    charts["c-rbloss"].scales.y.range = (u, min, max) => [0, Math.max(10, Math.ceil((max || 0) * 1.15))];
    gChart("c-rbrtt", series, (v) => (v == null ? "—" : nf1.format(v) + " ms"));
    loadPingSeries();
    loadLinkSeries();
  }

  // link que é PPPoE client: status, tempo conectado e IP recebido
  function pppoeTxt(p) {
    const on = p.status === "connected";
    return on ? `PPPoE conectado há ${dur(p.uptime_s)}${p.address ? " · IP " + p.address : ""}` : `PPPoE ${p.status || "desconectado"}`;
  }
  // ping que sai pela interface do link
  function lpTxt(p) {
    if (p.error || p.loss == null) return `ping ${p.target}: sem leitura`;
    if (p.loss >= 100) return `ping ${p.target}: SEM RESPOSTA`;
    return `ping ${p.target}: ${p.rtt == null ? "—" : nf1.format(p.rtt) + " ms"} · ${nf0.format(p.loss)}% perda`;
  }
  // ---- links extras (backup, LAN, SFP...): mesmo layout do link principal, um por link
  let linkKeys = [];
  // ordem dos blocos na área dos links: principal 10, extras 20, 30...; hosts entram na posição escolhida
  function layoutLinkgrid() {
    const box = $("linkgrid");
    box.querySelector(".wanrow:not(.xl)").style.order = 10;
    box.querySelectorAll(".wanrow.xl").forEach((el, i) => (el.style.order = 20 + i * 10));
    const items = [...box.children].filter((el) => !el.hidden);
    box.classList.toggle("multi", items.length > 1);
    items.forEach((el) => el.classList.remove("wide"));
    if (items.length > 1 && items.length % 2 === 1) {
      // o último na tela (maior ordem; no empate, o último no HTML) ocupa a linha toda
      const last = items.reduce((a, el) => (Number(el.style.order || 0) >= Number(a.style.order || 0) ? el : a));
      last.classList.add("wide");
    }
  }
  // etiqueta do link (PRINCIPAL, BACKUP 1...): azul quando fala em principal, laranja nas outras
  function tagEl(el, t, key) {
    el.textContent = t || "";
    el.hidden = !t;
    el.classList.toggle("main", /princ/i.test(t || ""));
    el.dataset.tagkey = "tag:" + key;
    el.style.background = window.NocColors?.get("tag:" + key) || "";
    el.title = window.NocColors?.can ? "Clique para trocar a cor" : "";
  }
  // cor trocada: refaz só os gráficos cujas linhas mudaram de cor
  window.NocColors?.onChange.push(() => {
    Object.entries(traffic).forEach(([el, t]) => {
      const u = charts[el];
      if (!u || !$(el)) return;
      const changed = t.series.some((s, i) => (u.series[i + 1]?._color || "") !== colorOf(el, i, s.color));
      if (!changed) { trafficTable(el); return; }
      makeChart(el, t.series, t.fmt, { ...t.opts, thin: true, log: t.log });
      if (t.data) setTraffic(el, t.data); else trafficTable(el);
    });
  });
  window.NocCharts = {
    // 1) cada gráfico volta à altura base (padrão ou a arrastada); 2) se o painel ficou mais alto que o conteúdo
    // (a linha da grade tem um vizinho maior, ou o usuário aumentou o bloco), o gráfico estica e ocupa o espaço
    // em branco, dividido entre os gráficos do mesmo painel. Assim as informações acompanham o tamanho do quadro.
    // o uPlot aplica o setSize num microtask: espera ele terminar antes de medir (senão mede o tamanho antigo)
    async resizeAll() {
      const run = ++fitRun;
      const list = Object.entries(charts).map(([id, u]) => ({ box: $(id), u })).filter((x) => x.box && x.u && x.box.offsetParent);
      list.forEach(({ box, u }) => {
        const w = box.clientWidth, h = chartH(box);
        if (w && (Math.abs(u.width - w) > 1 || Math.abs(u.height - h) > 1)) u.setSize({ width: w, height: h });
      });
      if (window.innerWidth <= 760) return;
      await new Promise((r) => setTimeout(r, 0));
      if (run !== fitRun) return;   // outra chamada começou: ela termina o trabalho
      const z = Number(document.documentElement.style.zoom) || 1;
      const byPanel = new Map();
      list.forEach((x) => { const p = x.box.closest(".panel"); if (p) (byPanel.get(p) || byPanel.set(p, []).get(p)).push(x); });
      const grow = [];
      byPanel.forEach((items, p) => {
        const pr = p.getBoundingClientRect();
        let bottom = pr.top;
        [...p.children].forEach((c) => {
          if (c.classList.contains("nc-rs") || c.classList.contains("sec-tools") || c.hidden) return;
          const r = c.getBoundingClientRect();
          if (r.height) bottom = Math.max(bottom, r.bottom);
        });
        const free = (pr.bottom - bottom) / z - (parseFloat(getComputedStyle(p).paddingBottom) || 0);
        if (free > 6) grow.push([items, Math.floor(free / items.length)]);
      });
      grow.forEach(([items, add]) => items.forEach(({ box, u }) => u.setSize({ width: box.clientWidth, height: u.height + add })));
    },
  };
  let fitT = 0, fitRun = 0;
  function fitSoon() { clearTimeout(fitT); fitT = setTimeout(() => window.NocCharts.resizeAll(), 150); }
  function renderLinks(list) {
    // links lado a lado: o principal e os extras dividem a largura e se ajustam (no celular, um embaixo do outro)
    const box = $("linkgrid");
    const sig = list.map((l) => `${l.key}|${l.label}|${l.icon || ""}`).join(",");
    if (sig !== box.dataset.sig) {
      box.dataset.sig = sig;
      linkKeys.forEach((k) => { delete charts["c-xl-" + k]; delete traffic["c-xl-" + k]; });
      linkKeys = list.map((l) => l.key);
      box.querySelectorAll(".wanrow.xl").forEach((e) => e.remove());
      box.insertAdjacentHTML("beforeend", list.map((l) => `<div class="wanrow xl" data-sz="l:${esc(l.key)}">
        <div class="panel lpanel">
          <h2><span class="ltag" id="xl-tag-${l.key}"></span><span class="ltt">Tráfego do link: <b>${l.icon && window.nocIcon ? nocIcon(l.icon) : ""}${esc(l.label)}</b></span><span class="xst" id="xl-st-${l.key}"></span>
            <span class="hint right" id="xl-pp-${l.key}"></span></h2>
          <div class="lnow"><span class="dn">↓ Download: <b id="xl-dn-${l.key}">—</b></span><i>•</i><span class="up">↑ Upload: <b id="xl-up-${l.key}">—</b></span></div>
          <div class="chart tall" id="c-xl-${l.key}"></div>
        </div></div>`).join(""));
      list.forEach((l) => trafficChart("c-xl-" + l.key, [{ label: "Entrada", color: C.down }, { label: "Saída", color: C.up }], {}));
      // o layout mudou: os gráficos que já existiam acompanham a nova largura
      Object.entries(charts).forEach(([id, u]) => $(id) && u.setSize({ width: $(id).clientWidth, height: u.height }));
      loadLinkSeries();
    }
    list.forEach((l) => {
      $("xl-dn-" + l.key).innerHTML = bps(l.rx_bps);
      $("xl-up-" + l.key).innerHTML = bps(l.tx_bps);
      tagEl($("xl-tag-" + l.key), l.tag, l.key);
      const st = $("xl-st-" + l.key);
      st.className = "xst " + (l.running === false ? "down" : l.running == null ? "unk" : "ok");
      st.textContent = l.running === false ? "DOWN" : l.running == null ? "sem leitura" : "UP";
      $("xl-pp-" + l.key).textContent = [l.pppoe && pppoeTxt(l.pppoe), l.ping && lpTxt(l.ping)].filter(Boolean).join(" · ");
    });
    layoutLinkgrid();
  }
  // cartões do topo: com links extras, cada cartão (Link, Download, Upload, Consumo hoje) repete o mesmo
  // conteúdo para cada link, um embaixo do outro, com o nome do link
  function renderLinkTiles(w, list) {
    const multi = list.length > 0;
    const nm = (l) => `${l.icon && window.nocIcon ? nocIcon(l.icon) : ""}${esc(l.label || l.interface || "")}`;
    document.querySelectorAll("#tiles [data-xn]").forEach((el) => { el.hidden = !multi; el.innerHTML = multi ? nm(w) : ""; });
    const st = (r) => (r === false ? "down" : r == null ? "unk" : "ok");
    const blocks = {
      "tile-link": (l) => `<div class="label">${l.label ? "" : "Link "}${nm(l)}</div><div><span class="status ${st(l.running)}">${l.running === false ? "DOWN" : l.running == null ? "Sem dados" : "UP"}</span></div>
        <div class="sub">${esc([l.pppoe && pppoeTxt(l.pppoe), l.ping && lpTxt(l.ping), l.interface].filter(Boolean).join(" · "))}</div>`,
      "tile-dn": (l) => `<div class="xn">${nm(l)}</div><div class="value num">${l.running === false ? "—" : bps(l.rx_bps, true)}</div><div class="sub">${esc(l.interface)}</div>`,
      "tile-up": (l) => `<div class="xn">${nm(l)}</div><div class="value num">${l.running === false ? "—" : bps(l.tx_bps, true)}</div><div class="sub">${esc(l.interface)}</div>`,
      "tile-today": (l) => `<div class="xn">${nm(l)}</div><div class="value num">${l.today_rx_bytes == null ? "—" : bytes((l.today_rx_bytes || 0) + (l.today_tx_bytes || 0), true)}</div>
        <div class="sub">↓ ${bytes(l.today_rx_bytes)} · ↑ ${bytes(l.today_tx_bytes)}</div>`,
    };
    Object.entries(blocks).forEach(([id, f]) => {
      const tile = $(id);
      tile.querySelectorAll(".xb").forEach((el) => el.remove());
      tile.insertAdjacentHTML("beforeend", list.map((l) => `<div class="xb ${st(l.running)}">${f(l)}</div>`).join(""));
    });
  }
  async function loadLinkSeries() {
    await Promise.all(linkKeys.map(async (k) => {
      try {
        const r = await API.get(q(`series?group=xlink&k=${encodeURIComponent(k)}&range=${range}`));
        if (traffic["c-xl-" + k]) setTraffic("c-xl-" + k, [r.ts].concat(r.series));
      } catch (e) { console.warn("série link", k, e); }
    }));
  }
  async function loadPingSeries() {
    if (!pingTargets) return;
    await Promise.all([["rbloss", "c-rbloss"], ["rbrtt", "c-rbrtt"]].map(async ([g, el]) => {
      try {
        const r = await API.get(q(`series?group=${g}&range=${range}`));
        if ((r.labels || []).join(",") + "|" + (r.names || r.labels || []).join(",") === pingTargets && charts[el]) setTraffic(el, [r.ts].concat(r.series));
      } catch (e) { console.warn("série", g, e); }
    }));
  }
  // portas da RB ligadas na OLT: o gráfico mostra a soma, aqui fica cada PON
  function renderOltPorts(list) {
    $("oltports").innerHTML = (list || []).length < 2 && !(list || []).some((p) => p.running === false) ? "" : (list || []).map((p) => {
      const cls = p.running === false ? "down" : "ok";
      const txt = p.running === false ? "sem link" : `↓ ${bps(p.down_bps)} · ↑ ${bps(p.up_bps)}`;
      return `<span class="pn ${cls}" title="${esc(p.interface)}"><b>${esc(p.label)}</b> ${esc(txt)}</span>`;
    }).join("");
  }
  function renderPingNow(list) {
    $("pingnow").innerHTML = (list || []).map((p, i) => {
      const cls = p.error ? "unk" : p.loss >= 100 ? "down" : p.loss > 0 ? "warn" : "ok";
      const txt = p.error ? "sem leitura" : `${nf1.format(p.loss)}% perda · ${p.rtt == null ? "—" : nf1.format(p.rtt) + " ms"}`;
      return `<span class="pn ${cls}" title="${esc(p.target + ": " + (p.error || `${p.received} de ${p.sent} responderam`))}"><i style="background:${pingColors[i] || C.axis}"></i><b>${esc(p.label || p.target)}</b> ${esc(txt)}</span>`;
    }).join("");
  }

  let resizeT;
  window.addEventListener("resize", () => {
    clearTimeout(resizeT);
    resizeT = setTimeout(() => Object.entries(charts).forEach(([id, u]) => u.setSize({ width: $(id).clientWidth, height: u.height })), 150);
  });

  // ---------------------------------------------------------------- cargas
  async function loadSeries() {
    const groups = { wan: "c-wan", pppoe: "c-pppoe", olt: "c-olt", onu: "c-onu", ping: "c-ping", rb: "c-rb" };
    await Promise.all(Object.entries(groups).map(async ([g, el]) => {
      try {
        const r = await API.get(q(`series?group=${g}&range=${range}`));
        if (traffic[el]) setTraffic(el, [r.ts].concat(r.series));
        else charts[el].setData([r.ts].concat(r.series));
      } catch (e) { console.warn("série", g, e); }
    }));
    loadPingSeries();
    loadHostSeries();
  }

  async function loadUsage() {
    try {
      const rows = await API.get(q("usage?days=30"));
      const ts = rows.map((r) => Date.parse(r.day + "T12:00:00") / 1000);
      setTraffic("c-usage", [ts, rows.map((r) => r.rx_bytes), rows.map((r) => r.tx_bytes)]);
      const month = new Date().toISOString().slice(0, 7);
      const tot = rows.filter((r) => r.day.startsWith(month)).reduce((a, r) => a + (r.rx_bytes || 0) + (r.tx_bytes || 0), 0);
      $("monthtotal").textContent = "No mês: " + bytes(tot);
    } catch (e) { console.warn("consumo", e); }
  }

  function setStatus(el, ok, txt) {
    el.className = "status " + (ok == null ? "unk" : ok ? "ok" : "down");
    el.textContent = txt;
  }

  // ---- hosts (Novo host): cada um no lugar, formato e tamanho escolhidos na Administração
  let hostsEquip = [];
  const hostCharts = {};   // id do host => elemento do gráfico
  function hostStatus(h) {
    const bad = h.checks.filter((c) => c.ok === false).length;
    return { cls: h.up == null ? "unk" : h.up ? "ok" : "down", txt: h.up == null ? "Sem dados" : h.up ? "OK" : bad === 1 ? "1 com problema" : `${bad} com problema` };
  }
  function hostName(h) {
    return `<span class="hnm">${h.panel.icon && window.nocIcon ? nocIcon(h.panel.icon) : ""}${esc(h.name)}</span>`;
  }
  function hostBody(h) {
    const s = hostStatus(h);
    const rows = h.checks.map((c) => {
      const dot = c.ok == null ? "unk" : c.ok ? (c.limit ? "warn" : "ok") : "down";
      return `<li class="${dot}" title="${esc(c.limit || "")}"><span class="d"></span><b>${esc(c.name)}</b><span class="v">${esc(c.limit || c.text)}</span></li>`;
    }).join("");
    if (h.panel.format === "quadrado") {
      const c = h.checks.find((x) => x.ok === false) || h.checks[0];
      return `<div class="label">${hostName(h)} <span class="muted hip">${esc(h.host)}</span></div>
        <div><span class="status ${s.cls}">${s.txt}</span></div>
        <div class="sub">${c ? `${esc(c.name)}: ${esc(c.limit || c.text)}` : "sem verificações"}</div>`;
    }
    if (h.panel.format === "grafico") {
      return `<div class="hh"><span class="hn">${hostName(h)} <span class="muted hip">${esc(h.host)}</span></span><span class="xst ${s.cls}">${s.txt}</span></div>`;
    }
    return `<div class="label">${hostName(h)} <span class="muted hip">${esc(h.host)}</span></div>
      <div><span class="status ${s.cls}">${s.txt}</span></div>
      <ul class="checks">${rows || '<li class="unk"><span class="v">sem verificações</span></li>'}</ul>`;
  }
  function renderOthers(list) {
    list = list || [];
    hostsEquip = list.filter((h) => h.panel.place === "equipamentos");
    const boxes = { topo: $("tiles"), blocos: $("others"), links: $("linkgrid"), fim: $("others-end") };
    const seen = new Set();
    list.forEach((h) => {
      const box = boxes[h.panel.place];
      if (!box) return;
      const sig = [h.panel.place, h.panel.format, h.panel.size, h.chart?.kind || ""].join("|");
      let el = document.getElementById("host-" + h.id);
      if (el && el.dataset.sig !== sig) { el.remove(); delete charts["c-h" + h.id]; delete traffic["c-h" + h.id]; delete hostCharts[h.id]; el = null; }
      if (!el) {
        el = document.createElement("div");
        el.id = "host-" + h.id;
        el.dataset.sig = sig;
        el.className = `tile htile sz-${h.panel.size} fmt-${h.panel.format}`;
        el.innerHTML = `<div class="hbody"></div>` + (h.panel.format === "grafico" ? `<div class="chart" id="c-h${h.id}"></div>` : "");
      }
      box.appendChild(el);   // na ordem da lista; a posição entre os blocos fixos vem do "order" do CSS
      el.style.order = h.panel.order;
      seen.add(el.id);
      el.querySelector(".hbody").innerHTML = hostBody(h);
      if (h.panel.format === "grafico" && !hostCharts[h.id]) {
        hostCharts[h.id] = true;
        const id = "c-h" + h.id;
        if (!h.chart) { $(id).innerHTML = '<div class="sub" style="padding:8px 0">Este host não tem verificação com valor para o gráfico (porta SNMP, ping, TCP, HTTP ou valor SNMP).</div>'; }
        else if (h.chart.kind === "bps") trafficChart(id, h.chart.labels.map((l, i) => ({ label: l, color: i ? C.up : C.down })), {});
        else gChart(id, h.chart.labels.map((l) => ({ label: l, color: C.down })), h.chart.kind === "ms" ? (v) => (v == null ? "—" : nf1.format(v) + " ms") : (v) => (v == null ? "—" : nf1.format(v)));
        if (h.chart) loadHostSeries(h.id);
      }
    });
    document.querySelectorAll(".htile").forEach((el) => {
      if (!seen.has(el.id)) { const id = el.id.slice(5); delete charts["c-h" + id]; delete traffic["c-h" + id]; delete hostCharts[id]; el.remove(); }
    });
    // a CPU da RB e os cartões fixos ficam antes dos hosts do topo
    layoutLinkgrid();
    $("others").hidden = !$("others").children.length;
    $("others-end").hidden = !$("others-end").children.length;
  }
  async function loadHostSeries(id) {
    const ids = id ? [id] : Object.keys(hostCharts);
    await Promise.all(ids.map(async (i) => {
      const el = "c-h" + i;
      if (!traffic[el]) return;
      try {
        const r = await API.get(q(`series?group=host&id=${i}&range=${range}`));
        setTraffic(el, [r.ts].concat(r.series));
      } catch (e) { console.warn("série host", i, e); }
    }));
  }

  async function loadOverview() {
    let o;
    try { o = await API.get(q("overview")); } catch (e) {
      $("dot").classList.add("stale");
      $("updated").textContent = "sem conexão com o servidor";
      return;
    }
    document.title = `Painel NOC · ${o.client}`;
    $("client").textContent = o.client;
    $("setup").classList.toggle("show", !o.rb_device && !o.olt_device && !(o.others || []).length);
    renderOthers(o.others);
    renderEquip(o.equip || [], o.ports || [], o.rb);
    renderLinks(o.links || []);
    const f = o.features || {};
    document.body.classList.toggle("no-olt", f.olt === false);
    document.body.classList.toggle("no-pppoe", f.pppoe === false);
    weakDbm = o.olt?.weak_dbm ?? weakDbm;
    $("weaklimit").textContent = weakDbm;

    const w = o.wan || {};
    $("wanpre").hidden = !!w.label;
    $("wanif").innerHTML = `${w.icon && window.nocIcon ? nocIcon(w.icon) : ""}${esc(w.label || w.interface || "")}`;
    // nome da porta (ether1...) não aparece no painel: só o nome do link (o cadastro na Administração)
    $("wanif2").innerHTML = `${w.icon && window.nocIcon ? nocIcon(w.icon) : ""}${esc(w.label || "Link principal")}`;
    tagEl($("wantag"), w.tag, "main");
    $("wanst").className = "xst " + (w.up == null ? "unk" : w.up ? "ok" : "down");
    $("wanst").textContent = w.up == null ? "sem leitura" : w.up ? "UP" : "DOWN";
    setStatus($("wanstatus"), w.up, w.up == null ? "Sem dados" : w.up ? "UP" : "DOWN");
    $("wanlink").textContent = [w.pppoe ? pppoeTxt(w.pppoe) : w.link_rate && `Negociado em ${w.link_rate}`, w.capacity_bps && `Contratado ${bps(w.capacity_bps)}`, w.ping && lpTxt(w.ping)].filter(Boolean).join(" · ") || "—";
    $("rx").innerHTML = bps(w.rx_bps, true);
    $("tx").innerHTML = bps(w.tx_bps, true);
    $("bigdn").innerHTML = bps(w.rx_bps);
    $("bigup").innerHTML = bps(w.tx_bps);
    const pct = w.capacity_bps && w.rx_bps != null ? Math.min(100, (w.rx_bps / w.capacity_bps) * 100) : null;
    $("rxbar").style.width = (pct ?? 0) + "%";
    $("rxbar").style.background = pct >= 90 ? "var(--crit)" : pct >= 75 ? "var(--warn)" : "var(--down)";
    $("rxpct").textContent = pct == null ? "— da capacidade" : `${nf0.format(pct)}% da capacidade`;
    $("peak").textContent = "Pico de download hoje: " + bps(w.peak_today_bps);
    $("today").innerHTML = bytes((w.today_rx_bytes || 0) + (w.today_tx_bytes || 0), true);
    $("todaysub").textContent = `↓ ${bytes(w.today_rx_bytes)} · ↑ ${bytes(w.today_tx_bytes)}`;
    $("wanhint").textContent = [w.pppoe && pppoeTxt(w.pppoe), w.ping && lpTxt(w.ping), w.capacity_bps && `capacidade ${bps(w.capacity_bps)}`].filter(Boolean).join(" · ");

    // quadros do topo (um por link, RB, PPPoE, OLT e os criados no Editar layout)
    window.NocCards?.update(o);
    setPingTargets(o.rbping_targets, o.rbping_labels);
    renderOltPorts(o.olt_traffic?.ports);
    renderPingNow(o.rbping);

    $("pppoe").innerHTML = o.pppoe?.count == null ? "—" : `${nf0.format(o.pppoe.count)}<small>online</small>`;
    $("pppoesub").innerHTML = o.pppoe?.offline == null ? "clientes conectados"
      : `<span class="${o.pppoe.offline ? "offtxt" : ""}">${nf0.format(o.pppoe.offline)} offline</span> · ${nf0.format((o.pppoe.count || 0) + o.pppoe.offline)} no total`;

    const olt = o.olt;
    if (olt) {
      $("oltlabel").textContent = olt.name;
      $("oltname").textContent = olt.name + (olt.model ? ` · ${olt.model}` : "");
      setStatus($("oltstatus"), olt.up, olt.up == null ? "Sem dados" : olt.up ? "Online" : "Sem resposta");
      $("oltsub").textContent = `${olt.onu_online ?? "—"}/${olt.onu_total ?? "—"} ONUs online · ping ${olt.ping_ms == null ? "—" : nf1.format(olt.ping_ms) + " ms"}`;
      const kv = [
        ["Status", olt.up == null ? "Sem dados" : olt.up ? "Online" : "Sem resposta"],
        ["Endereço", olt.host],
        ["ONUs online", `${olt.onu_online ?? "—"} de ${olt.onu_total ?? "—"}`],
        ["ONUs com sinal fraco", olt.onu_weak ?? "—"],
        ["Temperatura", olt.temp_c == null ? "—" : nf1.format(olt.temp_c) + " °C"],
        ["Latência", olt.ping_ms == null ? "—" : nf1.format(olt.ping_ms) + " ms"],
        ["Última leitura via Telnet", olt.telnet_age == null ? "—" : `há ${dur(olt.telnet_age) === "0min" ? "menos de 1 min" : dur(olt.telnet_age)}`],
      ];
      $("oltkv").innerHTML = kv.map(([k, v]) => `<dt>${esc(k)}</dt><dd class="num">${esc(v)}</dd>`).join("");
      $("pons").innerHTML = (olt.pons || []).map((p) => `<tr><td>PON ${esc(p.pon)}</td><td class="r num">${p.online}</td>
        <td class="r num">${p.offline ? `<span class="pill off">${p.offline}</span>` : "0"}</td>
        <td class="r num"><span class="sig ${sigClass(p.avg_rx, weakDbm)}">${p.avg_rx == null ? "—" : nf1.format(p.avg_rx)}</span></td>
        <td class="r num"><span class="sig ${sigClass(p.worst_rx, weakDbm)}">${p.worst_rx == null ? "—" : nf1.format(p.worst_rx)}</span></td></tr>`).join("");
    } else if (o.olt_ping) {
      // sem OLT cadastrada, mas a RB pinga o IP de gerência dela
      const p = o.olt_ping, ok = p.loss == null ? null : p.loss < 100;
      $("oltlabel").textContent = "OLT";
      $("pons").innerHTML = "";
      setStatus($("oltstatus"), ok, ok == null ? "Sem dados" : ok ? "Respondendo" : "Sem resposta");
      $("oltsub").textContent = `ping pela RB ${p.rtt == null ? "—" : nf1.format(p.rtt) + " ms"} · perda ${p.loss == null ? "—" : nf0.format(p.loss) + "%"}`;
      $("oltkv").innerHTML = [["IP de gerência", p.target], ["Latência (ping pela RB)", p.rtt == null ? "—" : nf1.format(p.rtt) + " ms"],
        ["Perda", p.loss == null ? "—" : nf1.format(p.loss) + "%"]].map(([k, v]) => `<dt>${esc(k)}</dt><dd class="num">${esc(v)}</dd>`).join("");
    } else {
      $("oltlabel").textContent = "OLT";
      $("pons").innerHTML = "";
      setStatus($("oltstatus"), null, "Não configurada");
      $("oltsub").textContent = "Cadastre a OLT em Administração";
      $("oltkv").innerHTML = "<dt>Status</dt><dd>Aguardando configuração</dd>";
    }
    $("pinghint").textContent = o.olt_ping ? `ping feito pela RB até ${o.olt_ping.target}` : "ping (ms)";
    const nports = (o.olt_traffic?.ports || []).length;
    $("oltsrc").textContent = o.olt_traffic?.source ? (nports > 1 ? `soma das ${nports} portas da RB ligadas à OLT` : "medido na porta da RB ligada à OLT") : "";

    const rb = o.rb;
    if (rb) {
      $("cpu").innerHTML = rb.cpu == null ? "—" : `${nf0.format(rb.cpu)}<small>%</small>`;
      $("rbsub").textContent = `Mem. ${rb.mem_pct == null ? "—" : nf0.format(rb.mem_pct) + "%"} · ligada há ${dur(rb.uptime_s)}`;
      $("rbname").textContent = [rb.identity, rb.board, rb.version && "RouterOS " + rb.version].filter(Boolean).join(" · ");
    } else {
      $("cpu").textContent = "—"; $("rbsub").textContent = o.rb_device ? "aguardando a primeira leitura" : "nenhuma RB cadastrada"; $("rbname").textContent = "";
    }

    // sino do topo: alarmes ativos sem reconhecimento (detalhes só na tela de Alarmes)
    const bc = $("bellcount"), n = (o.alarms && o.alarms.count) || 0;
    bc.hidden = n === 0;
    bc.textContent = n > 99 ? "99+" : n;
    bc.classList.toggle("crit", !!(o.alarms && o.alarms.crit));
    $("bell").title = n ? `${n} alarme(s) ativo(s) sem reconhecimento` : "Nenhum alarme ativo";

    const stale = o.age != null && o.age > o.poll_seconds * 4;
    $("dot").classList.toggle("stale", stale);
    $("updated").innerHTML = (stale ? "Atrasado" : "Online") + `<span class="hora"> · ${timeFmt.format(new Date())}</span>`;
  }

  // ---- equipamentos da rede: um cartão para as portas da RB e outro para os equipamentos (ping),
  // cada linha com ✓/✕, minigráfico dos últimos 30 min, valor e bolinha de status; o que caiu fica no topo
  function spark(vals) {
    const v = (vals || []).map((x) => (x == null ? null : Number(x)));
    const ok = v.filter((x) => x != null);
    if (ok.length < 2) return `<svg class="spk" viewBox="0 0 64 18"></svg>`;
    const lo = Math.min(...ok), hi = Math.max(...ok), span = hi - lo || 1, n = v.length - 1;
    let d = "", pen = false;
    v.forEach((x, i) => {
      if (x == null) { pen = false; return; }
      const px = (i / n) * 64, py = 16 - ((x - lo) / span) * 14;
      d += `${pen ? "L" : "M"}${px.toFixed(1)} ${py.toFixed(1)}`;
      pen = true;
    });
    return `<svg class="spk" viewBox="0 0 64 18" preserveAspectRatio="none"><path d="${d}"/></svg>`;
  }
  function eqCard(title, count, sub, right, rows, order) {
    const bad = rows.filter((r) => r.st === 0).length, unk = rows.filter((r) => r.st === 1).length;
    const badge = bad ? `<span class="eqb bad">✕ ${bad} com problema</span>` : `<span class="eqb ok">✓ ${rows.length - unk}/${rows.length} OK</span>`;
    // muitas linhas: o quadro ocupa a largura toda e as linhas ficam em 2 colunas (ou mais, em tela grande)
    const wide = rows.length > 8 ? "wide" : "";
    const sz = "e:" + String(title).replace(/<[^>]*>/g, "").normalize("NFD").replace(/[^A-Za-z0-9_-]/g, "").slice(0, 40);
    return `<div class="eqcard ${bad ? "bad" : ""} ${wide}" data-sz="${sz}" style="order:${order ?? 0}"><div class="eqh"><div><b>${title}</b><span class="eqn"> · ${count}</span></div>${badge}
      <div class="eqsub">${sub}</div><div class="eqtot">${right}</div></div>
      <div class="eqrows">${rows.sort((a, b) => a.st - b.st).map((r) => r.html).join("")}</div></div>`;
  }
  function eqRow(st, name, sub, sp, val, ms, title, icon) {
    const cls = st === 0 ? "down" : st === 1 ? "unk" : "ok";
    return { st, html: `<div class="eqr ${cls}" title="${esc(title || "")}"><span class="ic">${st === 0 ? "✕" : st === 1 ? "?" : "✓"}</span>
      <span class="nm"><b>${icon && window.nocIcon ? nocIcon(icon) : ""}${esc(name)}</b><small>${esc(sub)}</small></span>${sp}<span class="val">${val}</span><span class="ms">${ms}</span><i></i></div>` };
  }
  function renderEquip(list, ports, rb) {
    $("equippanel").hidden = list.length + ports.length + hostsEquip.length === 0;
    if (!list.length && !ports.length && !hostsEquip.length) return;
    const cards = [];
    if (ports.length) {
      const rows = ports.map((p) => {
        const st = p.running === false ? 0 : p.running == null ? 1 : 2;
        return eqRow(st, p.label, "", spark(p.spark), st === 2 ? `↓ ${bps(p.tx_bps)}` : "",
          st === 0 ? "DOWN" : st === 1 ? "?" : "UP", st === 1 ? "Interface não encontrada na RB" : `↓ ${bps(p.tx_bps)} ↑ ${bps(p.rx_bps)}`, p.icon);
      });
      const down = ports.reduce((a, p) => a + (p.tx_bps || 0), 0), up = ports.reduce((a, p) => a + (p.rx_bps || 0), 0);
      cards.push(eqCard("Portas da RB", `${ports.length} ${ports.length === 1 ? "porta" : "portas"}`, esc(rb?.identity || "RB"),
        `<span class="dn">↓${bps(down)}</span> <span class="up">↑${bps(up)}</span>`, rows, 10));
    }
    if (list.length) {
      const rows = list.map((e) => {
        // faixa (10.11.12.0/24): sem ping, só consumo; fica "ok" se a fila existe
        const st = e.range ? (e.queue ? 2 : 1) : e.up === false ? 0 : e.up == null ? 1 : 2;
        const ms = e.range ? "faixa" : st === 0 ? "sem resp." : e.rtt == null ? "—" : `${e.rtt < 10 ? nf1.format(e.rtt) : nf0.format(e.rtt)}ms`;
        const today = e.today_down != null ? ` · hoje ${bytes(e.today_down + (e.today_up || 0))}` : "";
        const val = e.down_bps != null ? `↓ ${bps(e.down_bps)}` : e.loss > 0 && st === 2 ? `perda ${nf0.format(e.loss)}%` : "";
        const tip = e.down_bps != null ? `Agora: ↓ ${bps(e.down_bps)} ↑ ${bps(e.up_bps)}${today ? ` · consumo hoje ↓ ${bytes(e.today_down)} ↑ ${bytes(e.today_up)}` : ""}`
          : e.range && !e.queue ? "Crie a fila simples desta faixa na RB para ver o consumo" : e.error || "";
        return eqRow(st, e.label, e.target + today, spark(e.spark), val, ms, tip, e.icon);
      });
      const rtts = list.filter((e) => e.up && e.rtt != null).map((e) => e.rtt);
      const withQ = list.filter((e) => e.down_bps != null && !e.range);
      const tot = withQ.length ? ` · <span class="dn">↓${bps(withQ.reduce((a, e) => a + e.down_bps, 0))}</span>` : "";
      cards.push(eqCard("Equipamentos", `${list.length} ${list.length === 1 ? "equipamento" : "equipamentos"}`, withQ.length ? "ping e consumo pela RB" : "ping feito pela RB",
        (rtts.length ? `média ${nf1.format(rtts.reduce((a, b) => a + b, 0) / rtts.length)} ms` : "") + tot, rows, 20));
    }
    // hosts com lugar "Equipamentos da rede": um cartão "x/y OK" com as verificações
    hostsEquip.forEach((h) => {
      const rows = h.checks.map((c) => eqRow(c.ok === false ? 0 : c.ok == null ? 1 : 2, c.name, c.type, "", "", esc(c.limit || c.text), c.limit || c.text, null));
      cards.push(eqCard(hostName(h), `${h.checks.length} ${h.checks.length === 1 ? "verificação" : "verificações"}`, esc(h.host), "", rows, h.panel.order));
    });
    const off = ports.filter((p) => p.running === false).length + list.filter((e) => e.up === false).length + hostsEquip.filter((h) => h.up === false).length;
    const total = ports.length + list.length + hostsEquip.length;
    $("equipcount").innerHTML = off ? `<span class="offtxt">${off} com problema</span> · ${total - off} ok` : `${total} ok`;
    $("equip").innerHTML = cards.join("");
  }

  // ---- tabela PPPoE (online e offline)
  let sessions = [], offline = [], sortKey = "down_bps", sortDir = -1, showAll = false, pppState = "todos", pppFirst = "online";
  document.querySelectorAll("th[data-k]").forEach((th) => {
    th.onclick = () => {
      const k = th.dataset.k;
      sortDir = sortKey === k ? -sortDir : (["user", "address", "mac"].includes(k) ? 1 : -1);
      sortKey = k;
      document.querySelectorAll("th[data-k]").forEach((x) => x.classList.toggle("sorted", x === th));
      renderSessions();
    };
  });
  document.querySelectorAll("#pppstate button").forEach((b) => {
    b.onclick = () => {
      pppState = b.dataset.s;
      document.querySelectorAll("#pppstate button").forEach((x) => x.classList.toggle("on", x === b));
      // offline: os que caíram há menos tempo primeiro
      if (pppState === "offline" && ["down_bps", "up_bps", "today_down_bytes"].includes(sortKey)) { sortKey = "uptime_s"; sortDir = 1; }
      renderSessions();
    };
  });
  // em "Todos": online primeiro ou offline primeiro (dentro de cada grupo vale a coluna escolhida)
  $("pppfirst").onchange = () => { pppFirst = $("pppfirst").value; renderSessions(); };
  $("q").oninput = renderSessions;
  $("more").onclick = () => { showAll = !showAll; renderSessions(); };

  function renderSessions() {
    const q = $("q").value.trim().toLowerCase();
    const on = sessions.map((s) => ({ ...s, online: 1 }));
    // offline: a coluna "há quanto tempo" usa o tempo desde a queda
    const off = offline.map((s) => ({ ...s, online: 0, uptime_s: s.offline_s }));
    let rows = pppState === "online" ? on : pppState === "offline" ? off : on.concat(off);
    rows = rows.filter((s) => !q || [s.user, s.address, s.mac].some((v) => String(v || "").toLowerCase().includes(q)));
    rows.sort((a, b) => {
      if (a.online !== b.online) return (b.online - a.online) * (pppFirst === "online" ? 1 : -1);
      if (!a.online && ["down_bps", "up_bps", "today_down_bytes"].includes(sortKey)) return a.uptime_s - b.uptime_s;
      const x = a[sortKey], y = b[sortKey];
      if (x == null) return 1; if (y == null) return -1;
      return (typeof x === "string" ? x.localeCompare(y) : x - y) * sortDir;
    });
    const total = rows.length;
    if (!showAll) rows = rows.slice(0, 50);
    const max = Math.max(1, ...sessions.map((s) => s.down_bps || 0));
    $("tbody").innerHTML = rows.map((s) => s.online ? `<tr>
      <td><span class="pill on">Online</span></td>
      <td>${esc(s.user)}</td><td class="num">${esc(s.address)}</td><td class="num">${esc(s.mac)}</td>
      <td class="r num">${dur(s.uptime_s)}</td>
      <td class="r num"><span class="bar" style="width:${Math.round(((s.down_bps || 0) / max) * 60)}px"></span>${bps(s.down_bps)}</td>
      <td class="r num">${bps(s.up_bps)}</td>
      <td class="r num">${bytes((s.today_down_bytes || 0) + (s.today_up_bytes || 0))}</td></tr>`
      : `<tr class="offrow">
      <td><span class="pill off">Offline</span></td>
      <td>${esc(s.user)}</td><td class="num" title="último IP">${esc(s.address)}</td><td class="num">${esc(s.mac)}</td>
      <td class="r num" title="desde ${fullFmt.format(s.last_seen * 1000)}">caiu há ${dur(s.uptime_s)}</td>
      <td class="r muted" colspan="3">última vez ${fullFmt.format(s.last_seen * 1000)}</td></tr>`).join("") ||
      `<tr><td colspan="8" class="empty">${pppState === "offline" && !q ? "Nenhum cliente offline" : "Nenhum cliente encontrado"}</td></tr>`;
    $("pppoecount").textContent = q ? `${total} encontrados` : `${sessions.length} online · ${offline.length} offline`;
    $("pppfirst").hidden = pppState !== "todos";
    $("more").style.display = total > 50 ? "" : "none";
    $("more").textContent = showAll ? "Mostrar só os 50 primeiros" : `Mostrar todos (${total})`;
  }

  async function loadSessions() {
    try {
      const r = await API.get(q("pppoe"));
      sessions = r.sessions || []; offline = r.offline || [];
      renderSessions();
    } catch (e) { console.warn("pppoe", e); }
  }

  // ---- ONUs
  let onus = [];
  $("qonu").oninput = renderOnus;
  function renderOnus() {
    const q = $("qonu").value.trim().toLowerCase();
    const rows = onus.filter((o) => !q || [o.id, o.mac, o.name].some((v) => String(v || "").toLowerCase().includes(q)))
      .sort((a, b) => (a.online === b.online ? (a.rx_dbm ?? 0) - (b.rx_dbm ?? 0) : a.online ? 1 : -1))
      .slice(0, 200);
    $("onus").innerHTML = rows.map((o) => `<tr><td class="num">${esc(o.id)}</td><td>${esc(o.name || "—")}</td><td class="num">${esc(o.mac)}</td>
      <td><span class="pill ${o.online ? "on" : "off"}">${o.online ? "Online" : "Offline"}</span></td>
      <td class="r num"><span class="sig ${sigClass(o.rx_dbm, weakDbm)}">${o.rx_dbm == null ? "—" : nf1.format(o.rx_dbm) + " dBm"}</span></td></tr>`).join("") ||
      `<tr><td colspan="5" class="empty">Sem dados da OLT ainda</td></tr>`;
  }
  async function loadOnus() {
    try { onus = await API.get(q("onus")); renderOnus(); } catch (e) { console.warn("onus", e); }
  }

  // ---- eventos
  async function loadEvents() {
    try {
      const ev = await API.get("events?limit=80");
      const lvName = { desastre: "DESASTRE", critico: "CRÍTICO", atencao: "ATENÇÃO", aviso: "ATENÇÃO", ok: "NORMAL", info: "INFO" };
      $("events").innerHTML = ev.map((e) => `<li><time class="num">${fullFmt.format(e.ts * 1000)}</time>
        <div><span class="lv ${esc(e.level)}">${lvName[e.level] || esc(e.level)}</span><span class="src">${esc(e.source)}</span>${esc(e.message)}</div></li>`).join("") ||
        `<li class="empty">Nenhum evento registrado</li>`;
    } catch (e) { console.warn("eventos", e); }
  }

  // ---- seleção de equipamento (só aparece quando há mais de um do mesmo tipo)
  async function loadDevices() {
    let list = [];
    try { list = await API.get("devices"); } catch (e) { return; }
    for (const [key, type, label] of [["rb", "mikrotik", "RB"], ["olt", "hioso", "OLT"]]) {
      const el = $(key === "rb" ? "selRb" : "selOlt");
      const items = list.filter((d) => d.type === type);
      el.hidden = items.length < 2;
      el.innerHTML = items.map((d) => `<option value="${d.id}">${esc(label + ": " + d.name)}</option>`).join("");
      if (!items.some((d) => String(d.id) === sel[key])) sel[key] = items[0] ? String(items[0].id) : "";
      el.value = sel[key];
      el.onchange = () => { sel[key] = el.value; localStorage.setItem("noc." + key, el.value); refreshAll(); };
    }
  }
  window.NocRefresh = () => loadOverview();
  function refreshAll() { loadOverview(); loadSessions(); loadOnus(); loadUsage(); loadSeries(); }

  // ---------------------------------------------------------------- ciclo
  initCharts();
  const every = (fn, s) => { fn(); return setInterval(fn, s * 1000); };
  await loadDevices();
  setInterval(loadDevices, 120000);
  every(loadOverview, 10);
  every(loadSessions, 15);
  every(loadEvents, 30);
  every(loadOnus, 60);
  every(loadUsage, 300);
  every(loadSeries, 30);
})();
