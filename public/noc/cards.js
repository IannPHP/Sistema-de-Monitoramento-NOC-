/* Painel NOC · CODEXBOX — quadros do topo e editor de layout (JS puro).
 * Cada quadro = título + status + uma lista de "informações" (métricas). Os quadros padrão (um por link, RB,
 * PPPoE, OLT) já vêm com as informações principais; no modo "Editar layout" dá para mover, esconder, trocar as
 * informações de cada quadro e criar quadros novos. O layout fica salvo no servidor (vale para todos). */
(function () {
  "use strict";
  const $ = (id) => document.getElementById(id);
  const nf1 = new Intl.NumberFormat("pt-BR", { maximumFractionDigits: 1, minimumFractionDigits: 1 });
  const nf0 = new Intl.NumberFormat("pt-BR", { maximumFractionDigits: 0 });
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const bps = (v) => {
    if (v == null || isNaN(v)) return "—";
    const u = [["Gbps", 1e9], ["Mbps", 1e6], ["Kbps", 1e3]].find(([, d]) => Math.abs(v) >= d) || ["bps", 1];
    const n = v / u[1];
    return `${n >= 100 ? nf0.format(n) : nf1.format(n)}<small>${u[0]}</small>`;
  };
  const bytes = (v) => {
    if (v == null || isNaN(v)) return "—";
    const u = [["TB", 1e12], ["GB", 1e9], ["MB", 1e6], ["KB", 1e3]].find(([, d]) => v >= d) || ["B", 1];
    const n = v / u[1];
    return `${n >= 100 ? nf0.format(n) : nf1.format(n)}<small>${u[0]}</small>`;
  };
  const ms = (v) => (v == null ? "—" : `${v < 10 ? nf1.format(v) : nf0.format(v)}<small>ms</small>`);
  const pct = (v) => (v == null ? "—" : `${nf0.format(v)}<small>%</small>`);
  const dur = (s) => {
    if (s == null) return "—";
    const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60);
    return d ? `${d}d ${h}h` : h ? `${h}h ${m}min` : `${m}min`;
  };
  const icon = (code) => (code && window.nocIcon ? nocIcon(code) : "");
  const LINKICO = '<svg class="lico" viewBox="0 0 24 24"><path d="M10 13a5 5 0 0 0 7.5.5l3-3a5 5 0 0 0-7-7l-1.7 1.7"/><path d="M14 11a5 5 0 0 0-7.5-.5l-3 3a5 5 0 0 0 7 7l1.7-1.7"/></svg>';
  const RBICO = '<svg class="lico" viewBox="0 0 24 24"><rect x="3" y="4" width="18" height="7" rx="2"/><rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 7.5h.01M7 16.5h.01"/></svg>';

  // ------------------------------------------------------------ catálogo de informações
  // id => { g: grupo (no seletor), l: rótulo, k: val | bar | line, h: html do valor, c: classe }
  function catalog(o) {
    const M = new Map();
    const add = (id, g, l, k, h, c) => M.set(id, { g, l, k, h, c });
    const w = o.wan || {};
    const links = [{ key: "main", label: w.label || "Link principal", interface: w.interface, tag: w.tag, running: w.up, rx_bps: w.rx_bps, tx_bps: w.tx_bps,
      today_rx_bytes: w.today_rx_bytes, today_tx_bytes: w.today_tx_bytes, peak: w.peak_today_bps, ping: w.ping, pppoe: w.pppoe, capacity: w.capacity_bps, rate: w.link_rate, icon: w.icon }]
      .concat((o.links || []).map((l) => ({ ...l })));
    links.forEach((l) => {
      const g = "Link · " + l.label, k = "link." + l.key, off = l.running === false;
      add(k + ".info", g, "Contrato", "line", esc([l.capacity && `${bps(l.capacity).replace(/<\/?small>/g, " ").trim()} contratado`, l.rate && `negociado ${l.rate}`].filter(Boolean).join(" · ")));
      add(k + ".dn", g, "↓ Download", "val", off ? "—" : bps(l.rx_bps), "dn");
      add(k + ".up", g, "↑ Upload", "val", off ? "—" : bps(l.tx_bps), "up");
      add(k + ".today", g, "Consumo hoje", "val", l.today_rx_bytes == null ? "—" : bytes((l.today_rx_bytes || 0) + (l.today_tx_bytes || 0)));
      if (l.key === "main") add(k + ".peak", g, "Pico hoje", "val", bps(l.peak));
      add(k + ".state", g, "Status", "val", off ? "DOWN" : l.running == null ? "Sem dados" : (l.rx_bps || 0) + (l.tx_bps || 0) < 1000 ? "Sem tráfego" : "Com tráfego", off ? "bad" : "");
      add(k + ".ping", g, "Ping pelo link", "val", l.ping ? (l.ping.loss >= 100 ? "Sem resposta" : ms(l.ping.rtt)) : "não configurado", l.ping && l.ping.loss >= 100 ? "bad" : "");
      add(k + ".loss", g, "Perda (ping)", "val", l.ping && l.ping.loss != null ? pct(l.ping.loss) : "—", l.ping && l.ping.loss > 0 ? "bad" : "");
      if (l.pppoe) add(k + ".pppoe", g, "PPPoE", "line", esc(l.pppoe.status === "connected" ? `PPPoE conectado há ${dur(l.pppoe.uptime_s)}${l.pppoe.address ? " · IP " + l.pppoe.address : ""}` : `PPPoE ${l.pppoe.status || "desconectado"}`));
    });
    const rb = o.rb;
    if (rb) {
      const g = "RB · " + (rb.identity || "roteador");
      add("rb.cpu", g, "CPU", "bar", rb.cpu);
      add("rb.cpuval", g, "CPU", "val", pct(rb.cpu));
      add("rb.mem", g, "Memória", "line", `${rb.mem_pct == null ? "—" : nf0.format(rb.mem_pct) + "%"}${rb.mem_free ? ` (${bytes(rb.mem_free).replace(/<\/?small>/g, " ").trim()} livres)` : ""}`);
      add("rb.memval", g, "Memória", "val", pct(rb.mem_pct));
      add("rb.uptime", g, "Uptime", "line", dur(rb.uptime_s));
      add("rb.temp", g, "Temperatura", "val", rb.temp_c == null ? "—" : `${nf0.format(rb.temp_c)}<small>°C</small>`);
      add("rb.volt", g, "Voltagem", "val", rb.voltage == null ? "—" : `${nf1.format(rb.voltage)}<small>V</small>`);
      add("rb.health", g, "Temp. e voltagem", "line", `<span>Temp:</span> ${rb.temp_c == null ? "—" : nf0.format(rb.temp_c) + "°C"} &nbsp;|&nbsp; Voltagem: ${rb.voltage == null ? "—" : nf1.format(rb.voltage) + "V"}`);
      add("rb.model", g, "Modelo e versão", "line", esc([rb.board, rb.version && "RouterOS " + rb.version].filter(Boolean).join(" · ")));
    }
    if (o.pppoe && o.pppoe.count != null) {
      add("pppoe.online", "Clientes PPPoE", "Online", "val", nf0.format(o.pppoe.count));
      add("pppoe.offline", "Clientes PPPoE", "Offline", "val", o.pppoe.offline == null ? "—" : nf0.format(o.pppoe.offline), o.pppoe.offline ? "bad" : "");
      add("pppoe.total", "Clientes PPPoE", "Total", "val", nf0.format((o.pppoe.count || 0) + (o.pppoe.offline || 0)));
    }
    const olt = o.olt, op = o.olt_ping;
    if (olt || op) {
      const up = olt ? olt.up : op.loss == null ? null : op.loss < 100;
      add("olt.status", "OLT", "Status", "val", up == null ? "Sem dados" : up ? "Respondendo" : "Sem resposta", up === false ? "bad" : "");
      add("olt.ping", "OLT", "Latência", "val", ms(olt ? olt.ping_ms : op.rtt));
      if (op) add("olt.loss", "OLT", "Perda", "val", pct(op.loss), op.loss > 0 ? "bad" : "");
      if (olt) add("olt.onus", "OLT", "ONUs online", "val", `${olt.onu_online ?? "—"}<small>/${olt.onu_total ?? "—"}</small>`);
    }
    (o.rbping || []).forEach((p) => {
      const g = "Ping da RB", n = p.label || p.target;
      add(`ping.${p.target}.rtt`, g, n + " · latência", "val", p.error ? "—" : ms(p.rtt));
      add(`ping.${p.target}.loss`, g, n + " · perda", "val", p.error ? "—" : pct(p.loss), p.loss > 0 ? "bad" : "");
    });
    (o.equip || []).forEach((e) => {
      const g = "Equipamentos da rede";
      add(`equip.${e.target}.rtt`, g, e.label + " · ping", "val", e.up === false ? "Sem resposta" : ms(e.rtt), e.up === false ? "bad" : "");
      if (e.down_bps != null) add(`equip.${e.target}.dn`, g, e.label + " · ↓", "val", bps(e.down_bps), "dn");
    });
    (o.ports || []).forEach((p) => {
      const g = "Portas da RB";
      add(`port.${p.key}.status`, g, p.label + " · status", "val", p.running === false ? "DOWN" : p.running == null ? "?" : "UP", p.running === false ? "bad" : "");
      add(`port.${p.key}.dn`, g, p.label + " · ↓", "val", bps(p.tx_bps), "dn");
    });
    (o.others || []).forEach((h) => {
      add(`host.${h.id}.status`, "Hosts", h.name, "val", h.up == null ? "Sem dados" : h.up ? "OK" : "Com problema", h.up === false ? "bad" : "");
    });
    return { M, links };
  }

  // ------------------------------------------------------------ quadros padrão
  function defaults(o, links) {
    const out = links.map((l) => ({ id: "link:" + l.key, title: l.label, tag: l.tag, ico: l.icon ? icon(l.icon) : LINKICO, pill: l.running,
      metrics: l.key === "main" ? ["link.main.info", "link.main.dn", "link.main.up", "link.main.today", "link.main.peak"]
        : [`link.${l.key}.info`, `link.${l.key}.dn`, `link.${l.key}.up`, `link.${l.key}.today`, `link.${l.key}.state`] }));
    const f = o.features || {};
    if (f.pppoe !== false) out.push({ id: "pppoe", title: "Clientes PPPoE", ico: "", metrics: ["pppoe.online", "pppoe.offline", "pppoe.total"] });
    if (f.olt !== false) out.push({ id: "olt", title: o.olt?.name || "OLT", ico: "", pill: o.olt ? o.olt.up : o.olt_ping ? (o.olt_ping.loss == null ? null : o.olt_ping.loss < 100) : null,
      metrics: o.olt ? ["olt.onus", "olt.ping"] : ["olt.status", "olt.ping", "olt.loss"] });
    out.push({ id: "rb", title: "RB · CPU & Sistema", ico: RBICO, pill: o.rb ? (o.age != null && o.age < 120) : null, pillOn: "ONLINE", pillOff: "OFFLINE",
      metrics: ["rb.cpu", "rb.mem", "rb.uptime", "rb.health"] });
    return out;
  }

  // ------------------------------------------------------------ estado
  let last = null;          // último overview
  let layout = null;        // layout salvo { cards: [...], sections: {...} }
  let draft = null;         // cópia em edição
  let editing = false;

  function merged(o) {
    const { M, links } = catalog(o);
    const def = defaults(o, links);
    const L = (editing ? draft : layout) || { cards: [], sections: {} };
    const byId = new Map(def.map((c) => [c.id, c]));
    const cards = [];
    const seen = new Set();
    (L.cards || []).forEach((s) => {
      seen.add(s.id);
      if (s.id.startsWith("host:")) { cards.push({ id: s.id, host: true, hidden: s.hidden }); return; }
      const base = byId.get(s.id) || (s.id.startsWith("custom:") ? { id: s.id, title: "Novo quadro", ico: "", metrics: [] } : null);
      if (!base) return;   // link removido, OLT que não existe mais...
      cards.push({ ...base, title: s.title || base.title, metrics: s.metrics || base.metrics, hidden: !!s.hidden, custom: s.id.startsWith("custom:") });
    });
    def.forEach((c) => { if (!seen.has(c.id)) cards.push(c); });   // quadro novo (link novo...) entra no fim
    return { cards, M };
  }

  // ------------------------------------------------------------ desenho
  function cardHtml(c, M) {
    let html = "", vals = [];
    const flush = () => { if (vals.length) { html += `<div class="nc-vals">${vals.join("")}</div>`; vals = []; } };
    let nvals = 0;
    c.metrics.forEach((id) => {
      const m = M.get(id);
      if (!m) return;
      if (m.k === "val") { nvals++; vals.push(`<div class="nc-v ${m.c || ""}"><span>${esc(m.l)}</span><b class="num${/\d/.test(String(m.h).replace(/<[^>]*>/g, "")) ? "" : " txt"}">${m.h}</b></div>`); return; }
      if (m.k === "line" && !String(m.h).trim()) return;   // linha vazia (ex.: link sem contrato informado) não ocupa espaço
      flush();
      if (m.k === "bar") {
        const v = m.h == null ? null : Math.max(0, Math.min(100, m.h));
        html += `<div class="nc-bar"><b class="num">${v == null ? "—" : nf0.format(v) + "%"}</b><i><em style="width:${v ?? 0}%;background:${v >= 90 ? "var(--crit)" : v >= 75 ? "var(--warn)" : "#22c55e"}"></em></i><small><span>0%</span><span>100%</span></small></div>`;
      } else {
        html += `<div class="nc-line">${m.l === "Contrato" || m.l === "PPPoE" || id === "rb.health" ? "" : `<span>${esc(m.l)}:</span> `}${m.h}</div>`;
      }
    });
    flush();
    const st = c.pill === false ? "down" : c.pill == null ? "unk" : "ok";
    const pillTxt = c.pill === undefined ? "" : c.pill === false ? (c.pillOff || "DOWN") : c.pill == null ? "SEM DADOS" : (c.pillOn || "UP");
    const span = nvals > 8 ? 3 : nvals > 4 ? 2 : 1;
    return { span, html: `${c.tag ? `<div class="nc-tag"><span class="ltag${/princ/i.test(c.tag) ? " main" : ""}">${esc(c.tag)}</span></div>` : ""}<div class="nc-h">${c.ico || ""}<b title="${esc(c.title)}">${esc(c.title)}</b>${pillTxt ? `<span class="xst ${st}">● ${pillTxt}</span>` : ""}</div>${html || '<div class="nc-line muted">Sem informações. Use ✎ para escolher.</div>'}` };
  }

  // ------------------------------------------------------------ sem buraco na tela
  // Cada linha da grade é completada: o último quadro de uma linha que sobraria vazia estica até a borda.
  function fillGaps(grid) {
    if (!grid) return;
    const items = [...grid.children].filter((el) => !el.hidden && el.id !== "nc-add");
    items.forEach((el) => (el.style.gridColumn = ""));
    if (document.body.classList.contains("editing")) return;   // no modo edição fica como está, para arrastar
    const cs = getComputedStyle(grid);
    const cols = cs.gridTemplateColumns.split(" ").filter(Boolean).length;
    if (cols < 2) return;
    const vis = items.map((el, i) => ({ el, i, cs: getComputedStyle(el) })).filter((x) => x.cs.display !== "none")
      .sort((a, b) => (Number(a.cs.order) || 0) - (Number(b.cs.order) || 0) || a.i - b.i);
    const spanOf = (x) => {
      const st = x.cs.gridColumnStart, en = x.cs.gridColumnEnd;
      if (st === "1" && en === "-1") return cols;
      const m = /span (\d+)/.exec(st) || /span (\d+)/.exec(en);
      return Math.min(cols, m ? Number(m[1]) : 1);
    };
    let pos = 0, prev = null;
    const grow = (x, extra) => { if (x && extra > 0) x.el.style.gridColumn = `span ${x.span + extra}`; };
    vis.forEach((x) => {
      x.span = spanOf(x);
      if (pos + x.span > cols) { grow(prev, cols - pos); pos = 0; }
      pos += x.span;
      if (pos === cols) pos = 0;
      prev = x;
    });
    if (pos > 0) grow(prev, cols - pos);
  }
  function fillAll() {
    fillGaps($("tiles"));
    fillGaps(document.querySelector("main > section.grid"));
    fillGaps($("equip"));
  }
  let fillT = 0;
  window.addEventListener("resize", () => { clearTimeout(fillT); fillT = setTimeout(fillAll, 120); });
  window.NocFill = fillAll;

  // ------------------------------------------------------------ tamanho da página (− / +)
  const ZOOMS = [50, 60, 67, 75, 80, 90, 100, 110, 125, 150, 175, 200];
  function setZoom(z) {
    z = Math.max(ZOOMS[0], Math.min(ZOOMS[ZOOMS.length - 1], z));
    document.documentElement.style.zoom = z === 100 ? "" : String(z / 100);
    localStorage.setItem("nocZoom", String(z));
    if ($("zoomval")) $("zoomval").textContent = z + "%";
    window.dispatchEvent(new Event("resize"));
  }
  function initZoom() {
    const box = $("zoomctl");
    if (!box) return;
    let z = Number(localStorage.getItem("nocZoom")) || 100;
    $("zoomval").textContent = z + "%";
    box.addEventListener("click", (e) => {
      const b = e.target.closest("button[data-z]");
      if (!b) return;
      z = Number(localStorage.getItem("nocZoom")) || 100;
      const d = Number(b.dataset.z);
      if (!d) return setZoom(100);
      const i = ZOOMS.findIndex((v) => v >= z);
      setZoom(d > 0 ? ZOOMS[Math.min(ZOOMS.length - 1, ZOOMS[i] > z ? i : i + 1)] : ZOOMS[Math.max(0, i - 1)]);
    });
  }
  if (document.readyState === "loading") document.addEventListener("DOMContentLoaded", initZoom); else initZoom();

  function render() {
    const o = last;
    if (!o) return;
    const box = $("tiles");
    const { cards, M } = merged(o);
    const keep = new Set();
    cards.forEach((c, i) => {
      const order = (i + 1) * 10;
      if (c.host) {
        const el = $("host-" + c.id.slice(5));
        if (el) { el.style.order = order; el.dataset.card = c.id; el.classList.toggle("nc-hidden", !!c.hidden); if (c.hidden && !editing) el.style.display = "none"; else el.style.display = ""; }
        return;
      }
      keep.add(c.id);
      let el = box.querySelector(`.ncard[data-card="${CSS.escape(c.id)}"]`);
      if (!el) { el = document.createElement("div"); el.className = "tile ncard"; el.dataset.card = c.id; box.appendChild(el); }
      const r = cardHtml(c, M);
      el.innerHTML = r.html + (editing ? `<div class="nc-tools"><button type="button" data-a="ed" title="Editar informações">✎</button><button type="button" data-a="hide" title="${c.hidden ? "Mostrar" : "Esconder"}">${c.hidden ? "👁" : "⦸"}</button></div>` : "");
      el.style.order = order;
      el.className = `tile ncard sp-${r.span} ${c.pill === false ? "isdown" : ""} ${c.hidden ? "nc-hidden" : ""}`;
      el.hidden = !!c.hidden && !editing;
      el.draggable = editing;
    });
    box.querySelectorAll(".ncard").forEach((el) => { if (!keep.has(el.dataset.card)) el.remove(); });
    // hosts do topo também se movem no modo edição
    box.querySelectorAll(".htile").forEach((el) => {
      el.dataset.card = el.dataset.card || "host:" + el.id.slice(5);
      el.draggable = editing;
      if (!el.querySelector(".nc-tools") && editing) el.insertAdjacentHTML("beforeend", `<div class="nc-tools"><button type="button" data-a="hide" title="Esconder">⦸</button></div>`);
      if (!editing) el.querySelector(".nc-tools")?.remove();
    });
    let add = $("nc-add");
    if (editing && !add) {
      box.insertAdjacentHTML("beforeend", `<button type="button" class="tile nc-add" id="nc-add">+ Novo quadro</button>`);
    } else if (!editing && add) add.remove();
    if ($("nc-add")) $("nc-add").style.order = 9999;
    sections();
    fillAll();
  }

  // ------------------------------------------------------------ blocos da página (gráficos, quadros...)
  function secId(el) {
    const id = el.id || el.querySelector("[id]")?.id || "";
    return id.replace(/[^a-z0-9-]/gi, "").toLowerCase().slice(0, 40);
  }
  function sections() {
    const grid = document.querySelector("main > section.grid");
    if (!grid) return;
    const L = (editing ? draft : layout) || {};
    const S = L.sections || {};
    [...grid.children].forEach((el, i) => {
      const id = el.dataset.sec || (el.dataset.sec = secId(el) || "b" + i);
      const s = S[id];
      el.style.order = s ? s.order : (i + 1) * 10;
      el.classList.toggle("sec-hidden", !!(s && s.hidden));
      let t = el.querySelector(":scope > .sec-tools");
      if (editing && !t) {
        el.insertAdjacentHTML("afterbegin", `<div class="sec-tools"><button type="button" data-s="up" title="Subir">▲</button><button type="button" data-s="down" title="Descer">▼</button><button type="button" data-s="hide"></button></div>`);
        t = el.querySelector(":scope > .sec-tools");
      }
      if (t) { if (!editing) t.remove(); else t.querySelector('[data-s="hide"]').textContent = s && s.hidden ? "Mostrar" : "Esconder"; }
    });
  }
  function secOrderList() {
    const grid = document.querySelector("main > section.grid");
    return [...grid.children].filter((el) => el.dataset.sec).sort((a, b) => Number(a.style.order) - Number(b.style.order));
  }

  // ------------------------------------------------------------ modo edição
  function snapshotCards() {
    // ordem atual na tela (inclusive hosts), com o que está no rascunho
    const box = $("tiles");
    const els = [...box.querySelectorAll("[data-card]")].sort((a, b) => Number(a.style.order) - Number(b.style.order));
    const prev = new Map((draft.cards || []).map((c) => [c.id, c]));
    draft.cards = els.map((el) => ({ ...(prev.get(el.dataset.card) || {}), id: el.dataset.card }));
  }
  function startEdit() {
    editing = true;
    draft = JSON.parse(JSON.stringify(layout || { cards: [], sections: {} }));
    if (!draft.sections || Array.isArray(draft.sections)) draft.sections = {};   // PHP devolve [] quando vazio
    document.body.classList.add("editing");
    render();
    snapshotCards();
    $("nc-bar").hidden = false;
  }
  function stopEdit() {
    editing = false;
    draft = null;
    document.body.classList.remove("editing");
    $("nc-bar").hidden = true;
    render();
  }
  async function save(reset) {
    const token = document.querySelector('meta[name="csrf-token"]')?.content;
    const body = JSON.stringify({ layout: reset ? null : draft });
    const r = await fetch("api/layout", { method: "POST", credentials: "same-origin", headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-TOKEN": token }, body });
    if (!r.ok) { alert("Não foi possível salvar o layout (HTTP " + r.status + ")."); return; }
    layout = reset ? null : draft;
    stopEdit();
  }
  function cardDraft(id) {
    let c = draft.cards.find((x) => x.id === id);
    if (!c) { c = { id }; draft.cards.push(c); }
    return c;
  }
  function move(id, beforeId) {
    snapshotCards();
    const i = draft.cards.findIndex((c) => c.id === id);
    const [c] = draft.cards.splice(i, 1);
    const j = beforeId ? draft.cards.findIndex((x) => x.id === beforeId) : draft.cards.length;
    draft.cards.splice(j < 0 ? draft.cards.length : j, 0, c);
    render();
  }

  // editor de um quadro: título e informações (adicionar, tirar, mudar a ordem)
  function openEditor(id) {
    const { cards, M } = merged(last);
    const c = cards.find((x) => x.id === id);
    if (!c) return;
    let metrics = [...c.metrics];
    const dlg = $("nc-dlg");
    const groups = {};
    M.forEach((m, k) => { (groups[m.g] ||= []).push([k, m]); });
    const draw = () => {
      dlg.querySelector(".nc-list").innerHTML = metrics.map((k, i) => {
        const m = M.get(k);
        return `<li><span>${m ? `<small>${esc(m.g)}</small> ${esc(m.l)}` : `<s>${esc(k)}</s> <small>(não existe mais)</small>`}</span>
          <button type="button" data-m="up" data-i="${i}" title="Subir">▲</button><button type="button" data-m="down" data-i="${i}" title="Descer">▼</button><button type="button" data-m="del" data-i="${i}" title="Tirar">✕</button></li>`;
      }).join("") || '<li class="muted">Nenhuma informação.</li>';
    };
    dlg.innerHTML = `<form method="dialog" class="nc-form">
      <h3>Editar quadro</h3>
      <label>Título <input name="title" maxlength="60" value="${esc(c.title)}"></label>
      <div class="nc-sub">Informações do quadro <small>(o tamanho do quadro acompanha a quantidade)</small></div>
      <ul class="nc-list"></ul>
      <div class="nc-addrow"><select name="pick">${Object.entries(groups).map(([g, list]) => `<optgroup label="${esc(g)}">${list.map(([k, m]) => `<option value="${esc(k)}">${esc(m.l)}</option>`).join("")}</optgroup>`).join("")}</select>
        <button type="button" data-m="add" class="btn sec">+ Adicionar</button></div>
      <div class="nc-actions">${c.custom ? '<button type="button" data-m="remove" class="btn danger">Excluir quadro</button>' : ""}<span class="grow"></span>
        <button value="cancel" class="btn sec">Cancelar</button><button value="ok" class="btn">Aplicar</button></div></form>`;
    draw();
    dlg.onclick = (e) => {
      const b = e.target.closest("button[data-m]");
      if (!b) return;
      const i = Number(b.dataset.i);
      if (b.dataset.m === "add") { const v = dlg.querySelector('[name="pick"]').value; if (v && !metrics.includes(v)) metrics.push(v); }
      if (b.dataset.m === "del") metrics.splice(i, 1);
      if (b.dataset.m === "up" && i > 0) [metrics[i - 1], metrics[i]] = [metrics[i], metrics[i - 1]];
      if (b.dataset.m === "down" && i < metrics.length - 1) [metrics[i + 1], metrics[i]] = [metrics[i], metrics[i + 1]];
      if (b.dataset.m === "remove") { snapshotCards(); draft.cards = draft.cards.filter((x) => x.id !== id); dlg.close("cancel"); render(); return; }
      draw();
    };
    dlg.onclose = () => {
      if (dlg.returnValue !== "ok") return;
      snapshotCards();
      const d = cardDraft(id);
      d.title = dlg.querySelector('[name="title"]').value.trim() || c.title;
      d.metrics = metrics;
      render();
    };
    dlg.showModal();
  }

  function wire() {
    const box = $("tiles");
    box.addEventListener("click", (e) => {
      if (!editing) return;
      if (e.target.closest("#nc-add")) {
        snapshotCards();
        const n = Math.max(0, ...draft.cards.filter((c) => c.id.startsWith("custom:")).map((c) => Number(c.id.slice(7)) || 0)) + 1;
        draft.cards.push({ id: "custom:" + n, title: "Novo quadro", metrics: [] });
        render();
        openEditor("custom:" + n);
        return;
      }
      const b = e.target.closest(".nc-tools button");
      if (!b) return;
      const id = b.closest("[data-card]").dataset.card;
      if (b.dataset.a === "ed") openEditor(id);
      if (b.dataset.a === "hide") { snapshotCards(); const d = cardDraft(id); d.hidden = !d.hidden; render(); }
    });
    // arrastar e soltar os quadros
    let dragId = null;
    box.addEventListener("dragstart", (e) => { const el = e.target.closest("[data-card]"); if (!editing || !el) return; dragId = el.dataset.card; el.classList.add("dragging"); e.dataTransfer.effectAllowed = "move"; });
    box.addEventListener("dragend", (e) => { e.target.closest("[data-card]")?.classList.remove("dragging"); box.querySelectorAll(".dropbefore").forEach((x) => x.classList.remove("dropbefore")); });
    box.addEventListener("dragover", (e) => {
      if (!editing || !dragId) return;
      e.preventDefault();
      box.querySelectorAll(".dropbefore").forEach((x) => x.classList.remove("dropbefore"));
      e.target.closest("[data-card]")?.classList.add("dropbefore");
    });
    box.addEventListener("drop", (e) => {
      if (!editing || !dragId) return;
      e.preventDefault();
      const t = e.target.closest("[data-card]");
      if (t && t.dataset.card !== dragId) move(dragId, t.dataset.card); else if (!t) move(dragId, null);
      dragId = null;
    });
    // blocos da página: subir, descer, esconder
    document.querySelector("main > section.grid")?.addEventListener("click", (e) => {
      const b = e.target.closest(".sec-tools button");
      if (!b || !editing) return;
      const list = secOrderList();
      draft.sections ||= {};
      list.forEach((el, i) => { draft.sections[el.dataset.sec] = { order: (i + 1) * 10, hidden: !!draft.sections[el.dataset.sec]?.hidden }; });
      const el = b.closest("[data-sec]"), id = el.dataset.sec, i = list.indexOf(el);
      if (b.dataset.s === "hide") draft.sections[id].hidden = !draft.sections[id].hidden;
      const swap = (j) => { if (j < 0 || j >= list.length) return; const o2 = draft.sections[list[j].dataset.sec].order; draft.sections[list[j].dataset.sec].order = draft.sections[id].order; draft.sections[id].order = o2; };
      if (b.dataset.s === "up") swap(i - 1);
      if (b.dataset.s === "down") swap(i + 1);
      sections();
      window.dispatchEvent(new Event("resize"));
    });
    $("nc-edit")?.addEventListener("click", () => (editing ? stopEdit() : startEdit()));
    $("nc-save").addEventListener("click", () => save(false));
    $("nc-cancel").addEventListener("click", stopEdit);
    $("nc-reset").addEventListener("click", () => { if (confirm("Voltar o layout do painel ao padrão?")) save(true); });
  }

  window.NocCards = {
    update(o) {
      last = o;
      if (!editing) layout = o.layout || null;
      $("nc-edit").hidden = !o.can_edit;
      render();
    },
  };
  wire();
})();
