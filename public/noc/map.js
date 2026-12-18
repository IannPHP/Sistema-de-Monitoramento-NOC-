/* Mapas de topologia: desenha os hosts e as linhas em SVG, pinta pela situação (/api/overview)
   e, para admin e técnico, permite mover, criar, ligar e apagar hosts. */
(function () {
  "use strict";
  const CFG = window.NOC_MAP;
  const NS = "http://www.w3.org/2000/svg";
  const $ = (id) => document.getElementById(id);
  const svg = $("mpSvg");
  const stage = $("mpStage");
  const side = $("mpSide");
  const R = 30; // raio do círculo de cada host
  const esc = (s) => String(s == null ? "" : s).replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const csrf = document.querySelector('meta[name="csrf-token"]')?.content || "";

  let map = null;        // {w, h, nodes, links} como está no servidor
  let draft = null;      // cópia sendo editada
  let ov = null;         // última resposta do /api/overview
  let editing = false;
  let linkMode = false;
  let linkFrom = null;
  let sel = null;        // {kind: "node"|"link", id}
  let dirty = false;
  let vb = null;         // área visível {x, y, w, h}
  let seq = 0;

  const cur = () => (editing ? draft : map);
  const nodeById = (id) => cur().nodes.find((n) => n.id === id);
  const iconSvg = (code, size) => {
    const i = (window.NOC_ICONS || {})[code] || window.NOC_ICONS.roteador;
    return `<svg x="${-size / 2}" y="${-size / 2}" width="${size}" height="${size}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round">${i[1]}</svg>`;
  };

  /* ---------- situação de cada host ---------- */

  // true = no ar, false = caiu, null = sem monitoramento ou sem leitura
  function own(n) {
    const o = ov;
    if (!o) return null;
    const r = n.ref || "";
    const by = (list, key, val) => (list || []).find((x) => String(x[key]) === String(val));
    const pingOk = (p) => (p && p.loss != null ? p.loss < 100 : p && p.error ? false : null);
    if (r === "rb") return o.rb_device ? (o.age == null ? null : o.age <= (o.poll_seconds || 15) * 4) : null;
    if (r === "wan") return o.wan ? o.wan.up : null;
    if (r === "olt") {
      if (o.olt && o.olt.up != null) return !!o.olt.up;
      return pingOk(o.olt_ping);
    }
    const [kind, ...rest] = r.split(":");
    const val = rest.join(":");
    if (kind === "link") { const l = by(o.links, "interface", val); return l ? l.running : null; }
    if (kind === "port") { const p = by(o.ports, "interface", val); return p ? p.running : null; }
    if (kind === "equip") { const e = by(o.equip, "target", val); return e ? e.up : null; }
    if (kind === "host") { const h = by(o.others, "id", val); return h ? h.up : null; }
    if (kind === "ping") return pingOk(by(o.rbping, "target", val));
    // sem ligação escolhida: tenta pelo IP e depois pela porta
    if (n.ip) {
      const e = by(o.equip, "target", n.ip); if (e) return e.up;
      const h = by(o.others, "host", n.ip); if (h) return h.up;
      const p = by(o.rbping, "target", n.ip); if (p) return pingOk(p);
      if (o.olt_ping && o.olt_ping.target === n.ip) return pingOk(o.olt_ping);
    }
    if (n.port) {
      const p = by(o.ports, "interface", n.port); if (p) return p.running;
      const l = by(o.links, "interface", n.port); if (l) return l.running;
      if (o.wan && o.wan.interface === n.port) return o.wan.up;
    }
    return null;
  }

  // POP fica vermelho quando qualquer host de dentro cai
  function popRed(m, st) {
    m.nodes.forEach((n) => { if (st[n.id] !== "cut" && (n.kids || []).some((k) => kidState(k).st === "down")) st[n.id] = "down"; });
  }

  // up | down | cut (sem caminho até a RB por causa de um host que caiu) | unk
  function statuses(m) {
    const st = {};
    m.nodes.forEach((n) => {
      let s = own(n);
      // POP sem monitoramento próprio: no ar se algum host de dentro responde, caiu se todos caíram
      if (s == null && (n.kids || []).length) {
        const ks = n.kids.map((k) => kidState(k).st).filter((x) => x !== "unk");
        if (ks.length) s = ks.includes("up");
      }
      st[n.id] = s === true ? "up" : s === false ? "down" : "unk";
    });
    const root = m.nodes.find((n) => n.ref === "rb");
    if (!root) { popRed(m, st); return st; }
    const adj = {};
    m.links.forEach((l) => { (adj[l.a] = adj[l.a] || []).push(l.b); (adj[l.b] = adj[l.b] || []).push(l.a); });
    const walk = (passDown) => {
      const seen = new Set([root.id]); const q = [root.id];
      while (q.length) {
        const id = q.shift();
        if (!passDown && st[id] === "down") continue;
        (adj[id] || []).forEach((nb) => { if (!seen.has(nb)) { seen.add(nb); q.push(nb); } });
      }
      return seen;
    };
    if (st[root.id] === "down") {
      // a RB caiu: tudo que está ligado a ela fica vermelho
      walk(true).forEach((id) => { if (id !== root.id) st[id] = "cut"; });
      return st;
    }
    const all = walk(true), ok = walk(false);
    all.forEach((id) => { if (!ok.has(id) && st[id] !== "down") st[id] = "cut"; });
    popRed(m, st);
    return st;
  }

  function describe(n, s) {
    const o = ov || {};
    const r = n.ref || "";
    const [kind, ...rest] = r.split(":");
    const val = rest.join(":");
    const by = (list, key) => (list || []).find((x) => String(x[key]) === String(val));
    const kd = (n.kids || []).filter((k) => kidState(k).st === "down");
    if (s === "down" && kd.length) return `Host do POP sem resposta: ${kd.map((k) => k.label).join(", ")}.`;
    if (s === "cut") {
      const root = cur().nodes.find((x) => x.ref === "rb");
      return root && own(root) === false ? "A RB não responde: tudo que depende dela fica vermelho." : "Sem caminho até a RB: um host no caminho caiu.";
    }
    if (r === "rb") return s === "down" ? "A RB não responde. Tudo depende dela." : o.age != null ? `RB respondendo (última coleta há ${o.age}s).` : "Aguardando a coleta da RB.";
    if (r === "wan") return o.wan && o.wan.up === false ? "Link principal DOWN." : o.wan && o.wan.up ? "Link principal UP." : "Sem leitura do link.";
    if (kind === "equip") { const e = by(o.equip, "target"); if (e) return e.up ? `Respondendo${e.rtt != null ? ` · ${Math.round(e.rtt)} ms` : ""}` : "Sem resposta ao ping."; }
    if (kind === "port") { const p = by(o.ports, "interface"); if (p) return p.running === false ? "Porta sem link." : "Porta com link."; }
    if (kind === "link") { const l = by(o.links, "interface"); if (l) return l.running === false ? "Link DOWN." : "Link UP."; }
    if (kind === "host") {
      const h = by(o.others, "id");
      if (h) return (h.checks || []).map((c) => `${c.ok === false ? "✗" : c.ok ? "✓" : "·"} ${c.name}: ${c.text || ""}`).join("\n") || "Sem verificações.";
    }
    return s === "up" ? "No ar." : s === "down" ? "Caiu." : "Sem monitoramento: escolha em \"Monitorado por\" ou informe IP/porta que o painel já acompanha.";
  }

  /* ---------- desenho ---------- */

  function setViewBox() { svg.setAttribute("viewBox", `${vb.x} ${vb.y} ${vb.w} ${vb.h}`); }
  function fit() {
    const m = cur();
    if (!m.nodes.length) { vb = { x: 0, y: 0, w: m.w, h: m.h }; setViewBox(); return; }
    const xs = m.nodes.map((n) => n.x), ys = m.nodes.map((n) => n.y);
    const pad = 90;
    let x0 = Math.min(...xs) - pad, x1 = Math.max(...xs) + pad, y0 = Math.min(...ys) - pad, y1 = Math.max(...ys) + pad + 30;
    // mantém a proporção da área do mapa na tela
    const box = stage.getBoundingClientRect();
    // a legenda aberta fica no canto direito: o mapa se encaixa ao lado dela (no computador)
    const key = $("mpKey");
    const kw = key && key.classList.contains("open") && box.width > 760 ? key.offsetWidth + 16 : 0;
    const ar = (box.width - kw) / Math.max(1, box.height);
    let w = x1 - x0, h = y1 - y0;
    if (w / h < ar) { const nw = h * ar; x0 -= (nw - w) / 2; w = nw; } else { const nh = w / ar; y0 -= (nh - h) / 2; h = nh; }
    if (kw) w *= box.width / (box.width - kw);
    vb = { x: x0, y: y0, w, h };
    setViewBox();
  }

  // pontos da linha: host A, dobras, host B
  const ptsOf = (l) => { const a = nodeById(l.a), b = nodeById(l.b); return [[a.x, a.y], ...(l.pts || []), [b.x, b.y]]; };
  const pathD = (P) => "M" + P.map((p) => p[0] + " " + p[1]).join(" L");
  function midOf(P) {
    let total = 0;
    for (let i = 1; i < P.length; i++) total += Math.hypot(P[i][0] - P[i - 1][0], P[i][1] - P[i - 1][1]);
    let half = total / 2;
    for (let i = 1; i < P.length; i++) {
      const d = Math.hypot(P[i][0] - P[i - 1][0], P[i][1] - P[i - 1][1]);
      if (half <= d && d > 0) { const t = half / d; return [P[i - 1][0] + (P[i][0] - P[i - 1][0]) * t, P[i - 1][1] + (P[i][1] - P[i - 1][1]) * t]; }
      half -= d;
    }
    return P[0];
  }
  const fmtBps = (v) => {
    if (v == null || isNaN(v)) return "—";
    const u = ["bps", "Kbps", "Mbps", "Gbps", "Tbps"]; let i = 0; v = Number(v);
    while (v >= 1000 && i < u.length - 1) { v /= 1000; i++; }
    return (i ? v.toFixed(2) : Math.round(v)) + " " + u[i];
  };
  // tráfego mostrado na linha (igual ao Zabbix): TX/RX da interface que a RB acompanha
  // tráfego mostrado na linha: TX/RX da interface que a RB acompanha e download/upload do lado do cliente
  function traffic(ref) {
    const o = ov || {};
    const [k, ...rest] = String(ref || "").split(":"); const v = rest.join(":");
    const by = (list, key) => (list || []).find((x) => String(x[key]) === v);
    const net = (tx, rx, speed) => ({ tx, rx, down: rx, up: tx, speed });     // link de internet: entra = download
    const lan = (tx, rx) => ({ tx, rx, down: tx, up: rx });                  // porta/IP: sai da RB = download do cliente
    if (ref === "wan") return o.wan ? net(o.wan.tx_bps, o.wan.rx_bps, o.wan.link_rate) : null;
    if (ref === "olt") return o.olt_traffic && o.olt_traffic.source ? lan(o.olt_traffic.down_bps, o.olt_traffic.up_bps) : null;
    if (k === "link") { const l = by(o.links, "interface"); return l ? net(l.tx_bps, l.rx_bps) : null; }
    if (k === "port") { const p = by(o.ports, "interface"); return p ? lan(p.tx_bps, p.rx_bps) : null; }
    if (k === "equip") { const e = by(o.equip, "target"); return e ? lan(e.down_bps, e.up_bps) : null; }
    return null;
  }
  // o que pode aparecer no quadro da linha (o nome sempre aparece)
  const FIELDS = [["speed", "Velocidade (SPEED)"], ["tx", "TX"], ["rx", "RX"], ["down", "Download"], ["up", "Upload"]];
  const DEF_SHOW = ["speed", "tx", "rx"];

  let st = {};
  let depth = {};
  let linkPick = {};  // cor escolhida para cada linha (e o motivo), para o painel lateral
  let nodePick = {};
  const red = (id) => st[id] === "down" || st[id] === "cut";
  const linkCls = (l) => (red(l.a) || red(l.b) ? "down" : st[l.a] === "up" || st[l.b] === "up" ? "up" : "unk");

  /* ---------- hosts dentro de um POP ---------- */
  const POP_ICONS = ["rack", "predio", "torre"];
  const openPops = new Set(); // POPs abertos (hosts de dentro à mostra em volta deles)
  let popAnim = null;         // {id, dir: "in" | "out"}: POP abrindo (hosts saindo dele) ou fechando (voltando)
  const isPop = (n) => POP_ICONS.includes(n.icon) || (n.kids || []).length > 0;
  // situação de um host do POP pelo IP: equipamento que a RB pinga, ping da RB ou host monitorado
  function kidState(k) {
    const o = ov || {};
    const by = (list, key) => (list || []).find((x) => String(x[key]) === String(k.ip));
    const e = k.ip && by(o.equip, "target");
    if (e) return { st: e.up ? "up" : "down", loss: e.loss, rtt: e.rtt };
    const p = k.ip && by(o.rbping, "target");
    if (p) return { st: p.loss != null ? (p.loss < 100 ? "up" : "down") : p.error ? "down" : "unk", loss: p.loss, rtt: p.rtt };
    const h = k.ip && by(o.others, "host");
    if (h) return { st: h.up === true ? "up" : h.up === false ? "down" : "unk" };
    return { st: "unk" };
  }
  const kidText = (k, ks) => ks.st === "unk" ? (k.mon ? "Aguardando a 1ª coleta" : "Sem monitoramento")
    : ks.st === "down" ? "Sem resposta" : `No ar${ks.rtt != null ? ` · ${Math.round(ks.rtt)} ms` : ""}${ks.loss ? ` · perda ${ks.loss}%` : ""}`;

  /* ---------- legenda de cores (estilo Zabbix): cada cor tem nome, significado e a condição que ela marca ---------- */
  // [código, nome no formulário, unidade do valor ("" = sem valor)]
  const CONDS = [["down", "Caiu (DOWN)", ""], ["sat", "Tráfego saturado (% da capacidade)", "%"], ["loss", "Perda de pacotes", "%"],
    ["lat", "Latência alta", "ms"], ["bps", "Tráfego acima de", "Mbps"], ["up", "No ar (UP)", ""], ["unk", "Sem monitoramento", ""],
    ["none", "Só cor (para escolher na linha ou no host)", ""]];
  const ALERT = new Set(["down", "sat", "loss", "lat", "bps"]);
  const DEF_LEGEND = [
    { id: "down", name: "Caiu", color: "#ff4d4f", desc: "Sem resposta ou porta/link DOWN", cond: "down", val: 0, on: "all" },
    { id: "sat", name: "90% da capacidade", color: "#ff8c1a", desc: "Tráfego perto do limite do link", cond: "sat", val: 90, on: "all" },
    { id: "loss", name: "Perda de pacotes", color: "#ffd23f", desc: "Ping com perda", cond: "loss", val: 5, on: "all" },
    { id: "lat", name: "Latência alta", color: "#c77dff", desc: "Ping demorando", cond: "lat", val: 100, on: "all" },
    { id: "up", name: "No ar", color: "#4fb8f5", desc: "Funcionando normal", cond: "up", val: 0, on: "all" },
    { id: "unk", name: "Sem monitoramento", color: "#5b6575", desc: "Sem leitura", cond: "unk", val: 0, on: "all" },
  ];
  const PRESETS = [["#3ddc84", "Verde"], ["#22d3ee", "Ciano"], ["#2f6bff", "Azul"], ["#9aa4b2", "Cinza"], ["#ffffff", "Branco"], ["#ff5fa2", "Rosa"]];
  const FALLBACK = { up: "#4fb8f5", down: "#ff4d4f", unk: "#5b6575" };
  const legend = () => cur().legend || DEF_LEGEND;
  const condOf = (c) => CONDS.find((x) => x[0] === c) || CONDS[CONDS.length - 1];
  const condText = (e) => { const c = condOf(e.cond); return c[2] ? `${c[1].replace(/ \(.*\)$/, "")} ≥ ${e.val} ${c[2]}` : c[1].replace(/ \(.*\)$/, ""); };

  // "10 Gbps", "1G", "100Mbps", "500" (sem unidade = Mbps) → bps
  function parseRate(s) {
    const m = /([\d.,]+)\s*([kmgt])?/i.exec(String(s || ""));
    if (!m) return null;
    const v = parseFloat(m[1].replace(",", "."));
    return v > 0 ? v * { k: 1e3, m: 1e6, g: 1e9, t: 1e12 }[(m[2] || "m").toLowerCase()] : null;
  }

  // perda, latência e tráfego do que monitora o host (mesma ligação do "Monitorado por")
  function refMetrics(ref, ip, port) {
    const o = ov || {};
    const by = (list, key, val) => (list || []).find((x) => String(x[key]) === String(val));
    const pm = (p) => (p ? { loss: p.loss, rtt: p.rtt } : {});
    const mx = (a, b) => (a == null && b == null ? null : Math.max(Number(a) || 0, Number(b) || 0));
    const [k, ...rest] = String(ref || "").split(":"); const v = rest.join(":");
    if (ref === "wan") return o.wan ? { ...pm(o.wan.ping), bps: mx(o.wan.rx_bps, o.wan.tx_bps), cap: o.wan.capacity_bps || parseRate(o.wan.link_rate) } : {};
    if (ref === "olt") return { ...pm(o.olt_ping), bps: o.olt_traffic ? mx(o.olt_traffic.down_bps, o.olt_traffic.up_bps) : null };
    if (k === "link") { const l = by(o.links, "interface", v); return l ? { ...pm(l.ping), bps: mx(l.rx_bps, l.tx_bps), cap: parseRate(l.link_rate) } : {}; }
    if (k === "port") { const p = by(o.ports, "interface", v); return p ? { bps: mx(p.rx_bps, p.tx_bps), cap: parseRate(p.link_rate) } : {}; }
    if (k === "equip") { const e = by(o.equip, "target", v); return e ? { ...pm(e), bps: mx(e.down_bps, e.up_bps) } : {}; }
    if (k === "ping") return pm(by(o.rbping, "target", v));
    if (k === "host") {
      const h = by(o.others, "id", v);
      const c = h && (h.checks || []).find((x) => x.type === "ping" && x.value != null);
      return c ? { rtt: Number(c.value) } : {};
    }
    if (!ref && ip) {
      if (by(o.equip, "target", ip)) return refMetrics("equip:" + ip);
      if (by(o.rbping, "target", ip)) return refMetrics("ping:" + ip);
      if (o.olt_ping && o.olt_ping.target === ip) return pm(o.olt_ping);
    }
    if (!ref && port) {
      if (by(o.ports, "interface", port)) return refMetrics("port:" + port);
      if (by(o.links, "interface", port)) return refMetrics("link:" + port);
      if (o.wan && o.wan.interface === port) return refMetrics("wan");
    }
    return {};
  }

  // a linha mede pelo tráfego escolhido nela e pelo host da ponta (o mais longe da RB)
  function linkMetrics(l) {
    const a = nodeById(l.a), b = nodeById(l.b);
    const far = (depth[l.a] ?? 99) > (depth[l.b] ?? 99) ? a : b;
    const fm = far ? refMetrics(far.ref, far.ip, far.port) : {};
    const tm = l.traffic ? refMetrics(l.traffic) : fm;
    const cap = (l.cap ? l.cap * 1e6 : null) || parseRate(l.speed) || tm.cap || fm.cap || null;
    return { loss: fm.loss ?? tm.loss, rtt: fm.rtt ?? tm.rtt, bps: tm.bps ?? fm.bps, cap };
  }

  // cor da linha ou do host: 1º alerta da legenda que bater (de cima para baixo), depois a cor escolhida à mão, depois No ar / Sem monitoramento
  function pick(kind, status, mt, own) {
    const L = legend().filter((e) => e.on === "all" || e.on === kind);
    const sat = mt.bps != null && mt.cap ? (mt.bps / mt.cap) * 100 : null;
    const alive = status !== "down";
    const hit = (e) => {
      const v = Number(e.val) || 0;
      switch (e.cond) {
        case "down": return status === "down";
        case "sat": return alive && sat != null && sat >= v;
        case "loss": return alive && mt.loss != null && mt.loss >= v && mt.loss > 0;
        case "lat": return alive && mt.rtt != null && mt.rtt >= v;
        case "bps": return alive && mt.bps != null && mt.bps / 1e6 >= v;
        case "up": return status === "up";
        case "unk": return status === "unk";
        default: return false;
      }
    };
    const al = L.find((e) => ALERT.has(e.cond) && hit(e));
    if (al) return { color: al.color, entry: al, sat };
    if (own) return { color: own, entry: legend().find((e) => e.color === own && !ALERT.has(e.cond)) || null, sat };
    const base = L.find((e) => !ALERT.has(e.cond) && hit(e));
    return { color: base ? base.color : FALLBACK[status] || FALLBACK.unk, entry: base || null, sat };
  }

  // distância de cada host até a RB: a animação do tráfego sai dela para as pontas
  function depths(m) {
    const root = m.nodes.find((n) => n.ref === "rb") || m.nodes[0];
    const d = {};
    if (!root) return d;
    const adj = {};
    m.links.forEach((l) => { (adj[l.a] = adj[l.a] || []).push(l.b); (adj[l.b] = adj[l.b] || []).push(l.a); });
    d[root.id] = 0; const q = [root.id];
    while (q.length) { const id = q.shift(); (adj[id] || []).forEach((nb) => { if (d[nb] == null) { d[nb] = d[id] + 1; q.push(nb); } }); }
    return d;
  }

  // caminho da linha: com dobras é reto entre os pontos (estilo Zabbix); sem dobras é uma curva suave
  function geom(l) {
    const a = nodeById(l.a), b = nodeById(l.b);
    if (l.pts && l.pts.length) { const P = ptsOf(l); return { d: pathD(P), mid: midOf(P), P }; }
    const dx = b.x - a.x, dy = b.y - a.y;
    let c1, c2;
    if (Math.abs(dy) >= Math.abs(dx)) { c1 = [a.x, a.y + dy * 0.5]; c2 = [b.x, b.y - dy * 0.5]; }
    else { c1 = [a.x + dx * 0.5, a.y]; c2 = [b.x - dx * 0.5, b.y]; }
    const mid = [(a.x + 3 * c1[0] + 3 * c2[0] + b.x) / 8, (a.y + 3 * c1[1] + 3 * c2[1] + b.y) / 8];
    return { d: `M${a.x} ${a.y} C${c1[0]} ${c1[1]} ${c2[0]} ${c2[1]} ${b.x} ${b.y}`, mid, P: [[a.x, a.y], [b.x, b.y]] };
  }

  function drawLinks() {
    const m = cur();
    let L = "", B = "", H = "";
    m.links.forEach((l) => {
      const a = nodeById(l.a), b = nodeById(l.b);
      if (!a || !b) return;
      const { d, mid, P } = geom(l), cls = linkCls(l);
      const on = sel && sel.kind === "link" && sel.id === l.id;
      const mt = linkMetrics(l), pk = pick("links", cls, mt, l.color);
      linkPick[l.id] = { ...pk, mt };
      // linha UP é uma linha normal (sem animação); a que caiu pisca
      L += `<g class="mp-link ${cls}${on ? " sel" : ""}" data-link="${esc(l.id)}" style="--c:${pk.color}">`
        + `<path class="hit" d="${d}"/><path class="ln" d="${d}"/>`;
      const off = l.bo || [0, 0];
      const mx = mid[0] + off[0], my = mid[1] + off[1];
      if (l.traffic) {
        const t = traffic(l.traffic) || {};
        const far = a.ref === "rb" ? b : b.ref === "rb" ? a : null;
        const rows = [[l.label || (far ? far.label || "?" : `${a.label || "?"} x ${b.label || "?"}`), "bt"]];
        const show = l.show || DEF_SHOW;
        const speed = l.speed || t.speed;
        if (show.includes("speed") && speed) rows.push(["SPEED: " + speed, ""]);
        if (show.includes("tx")) rows.push(["TX: " + fmtBps(t.tx), "tx"]);
        if (show.includes("rx")) rows.push(["RX: " + fmtBps(t.rx), "rx"]);
        if (show.includes("down")) rows.push(["↓ Download: " + fmtBps(t.down), "dn"]);
        if (show.includes("up")) rows.push(["↑ Upload: " + fmtBps(t.up), "up"]);
        const k = (l.bs || 100) / 100, lh = 16 * k;
        const w = l.bw ? l.bw : Math.max(...rows.map((r) => r[0].length)) * 7.4 * k + 18, h = rows.length * lh + 10 * k;
        B += `<g class="mp-box ${cls}${on ? " sel" : ""}${l.bw ? " fixed" : ""}" data-link="${esc(l.id)}" data-box="1" transform="translate(${mx - w / 2} ${my - h / 2})" style="font-size:${12 * k}px;--c:${pk.color}"><rect width="${w}" height="${h}" rx="${4 * k}"/>`
          + rows.map((r, i) => `<text x="${w / 2}" y="${(i + 1) * lh}" text-anchor="middle" class="${r[1]}">${esc(r[0])}</text>`).join("") + "</g>";
      } else if (l.label) {
        L += `<text class="ll" x="${mx}" y="${my - 6}" text-anchor="middle">${esc(l.label)}</text>`;
      }
      L += "</g>";
      if (editing && on) {
        // + no meio de cada trecho cria uma dobra; os pontos já criados arrastam
        for (let i = 1; i < P.length; i++) {
          const x = (P[i - 1][0] + P[i][0]) / 2, y = (P[i - 1][1] + P[i][1]) / 2;
          if (l.traffic && Math.hypot(x - mx, y - my) < 30) continue; // embaixo do quadro não dá para pegar
          H += `<g class="mp-add" data-addpt="${i - 1}" transform="translate(${x} ${y})"><circle r="9"/><path d="M-4 0h8M0 -4v8"/><title>Arraste para criar uma dobra</title></g>`;
        }
        (l.pts || []).forEach((p, i) => { H += `<circle class="mp-bend" data-bend="${i}" cx="${p[0]}" cy="${p[1]}" r="8"><title>Arraste para mover. Duplo clique tira a dobra.</title></circle>`; });
      }
    });
    $("gL").innerHTML = L; $("gB").innerHTML = B; $("gH").innerHTML = H;
    // largura automática: ajusta ao texto de verdade
    $("gB").querySelectorAll(".mp-box:not(.fixed)").forEach((g) => {
      const texts = [...g.querySelectorAll("text")];
      let w = 0;
      try { texts.forEach((t) => { w = Math.max(w, t.getComputedTextLength()); }); } catch (e) { return; }
      if (!w) return;
      const rect = g.querySelector("rect"), old = Number(rect.getAttribute("width")), nw = Math.ceil(w + 20);
      const mm = /translate\(([-\d.]+) ([-\d.]+)\)/.exec(g.getAttribute("transform"));
      rect.setAttribute("width", nw);
      texts.forEach((t) => t.setAttribute("x", nw / 2));
      if (mm) g.setAttribute("transform", `translate(${Number(mm[1]) + (old - nw) / 2} ${mm[2]})`);
    });
  }

  // selo no canto do POP: quantos hosts de dentro estão no ar (vermelho se algum caiu)
  function popBadge(n, sz) {
    const kids = n.kids || [];
    if (!kids.length) return "";
    const sts = kids.map((k) => kidState(k).st), down = sts.filter((x) => x === "down").length, up = sts.filter((x) => x === "up").length;
    const t = down ? `${down} ↓` : `${up}/${kids.length}`;
    const w = t.length * 7 + 12;
    return `<g class="mp-badge${down ? " bad" : ""}" transform="translate(${sz / 2 - 4} ${-sz / 2 + 2})"><rect x="${-w / 2}" y="-10" width="${w}" height="20" rx="10"/><text text-anchor="middle" y="4">${t}</text></g>`;
  }

  const S = 58; // lado do quadrado de cada host
  function render(keepSide) {
    const m = cur();
    st = statuses(m);
    depth = depths(m);
    let N = "", rootColor = FALLBACK.up;
    nodePick = {}; linkPick = {};
    m.nodes.forEach((n) => {
      const s = st[n.id];
      const on = (sel && sel.kind === "node" && sel.id === n.id) || linkFrom === n.id ? " sel" : "";
      const sub = [n.ip, n.port].filter(Boolean).join(" · ");
      const tip = `${n.label || ""}${sub ? "\n" + sub : ""}\n${describe(n, s)}`;
      const root = n.ref === "rb";
      const sz = root ? S + 10 : S;
      const mt = refMetrics(n.ref, n.ip, n.port), pk = pick("hosts", s === "cut" ? "down" : s, mt, n.color);
      nodePick[n.id] = { ...pk, mt };
      if (root) rootColor = pk.color;
      const opening = popAnim && popAnim.id === n.id && popAnim.dir === "in" ? " opening" : "";
      N += `<g class="mp-node ${s}${on}${root ? " root" : ""}${opening}" data-node="${esc(n.id)}" transform="translate(${n.x} ${n.y})" style="--c:${pk.color}">`
        + `<title>${esc(tip + (pk.entry ? "\nCor: " + pk.entry.name : ""))}</title>`
        + (root ? `<circle class="glow" r="${sz * 1.5}"/>` : "")
        + `<rect class="halo" x="${-sz / 2 - 7}" y="${-sz / 2 - 7}" width="${sz + 14}" height="${sz + 14}" rx="14"/>`
        + `<rect class="disc" x="${-sz / 2}" y="${-sz / 2}" width="${sz}" height="${sz}" rx="10"/>`
        + `<g class="ico">${iconSvg(n.icon, root ? 32 : 28)}</g>`
        + `<text class="nl" y="${sz / 2 + 20}" text-anchor="middle">${esc(n.label || "")}</text>`
        + (sub ? `<text class="ns" y="${sz / 2 + 36}" text-anchor="middle">${esc(sub)}</text>` : "")
        + popBadge(n, sz)
        + "</g>";
    });
    svg.innerHTML = `<defs><radialGradient id="mpGlow"><stop offset="0" stop-color="${rootColor}" stop-opacity=".45"/><stop offset="1" stop-color="${rootColor}" stop-opacity="0"/></radialGradient></defs>`
      + `<g id="gKL"></g><g id="gL"></g><g id="gK"></g><g id="gN">${N}</g><g id="gB"></g><g id="gH"></g>`;
    drawLinks();
    $("mpEmpty").hidden = m.nodes.length > 0;
    renderKey();
    drawKids();
    if (keepSide) return;
    if (sel) renderSide(); else side.hidden = true;
  }

  // legenda sobre o mapa (canto de baixo), igual para todos; recolhe e lembra no navegador
  function renderKey() {
    const el = $("mpKey");
    if (!el) return;
    const open = localStorage.getItem("nocMapKey") !== null ? localStorage.getItem("nocMapKey") === "1" : window.innerWidth > 760;
    el.classList.toggle("open", open);
    el.innerHTML = `<button type="button" class="mp-key-h" data-key-toggle>Legenda <span>${open ? "▾" : "▸"}</span></button>`
      + (open ? `<div class="mp-key-l">${legend().map((e) => `<div class="it" title="${esc(condText(e))}"><i style="background:${e.color};color:${e.color}"></i><span><b>${esc(e.name)}</b>${e.desc ? `<small>${esc(e.desc)}</small>` : ""}</span></div>`).join("")}</div>` : "");
  }
  $("mpKey")?.addEventListener("click", (ev) => {
    if (!ev.target.closest("[data-key-toggle]")) return;
    localStorage.setItem("nocMapKey", $("mpKey").classList.contains("open") ? "0" : "1");
    renderKey(); fit();
  });

  /* ---------- painel lateral (detalhes / edição) ---------- */

  function refOptions(curRef) {
    const o = ov || {};
    const opts = [["", "Pelo IP ou porta informados"]];
    if (o.rb_device) opts.push(["rb", `RB · ${o.rb_device.name}`]);
    if (o.wan && o.wan.interface) opts.push(["wan", `Link principal · ${o.wan.label || "Internet"}`]);
    (o.links || []).forEach((l) => opts.push(["link:" + l.interface, `Link · ${l.label}`]));
    if (o.features && o.features.olt) opts.push(["olt", "OLT"]);
    (o.ports || []).forEach((p) => opts.push(["port:" + p.interface, `Porta da RB · ${p.label}`]));
    (o.equip || []).filter((e) => !e.range).forEach((e) => opts.push(["equip:" + e.target, `Equipamento · ${e.label} (${e.target})`]));
    (o.others || []).forEach((x) => opts.push(["host:" + x.id, `Host · ${x.name}`]));
    (o.rbping_targets || []).forEach((t, i) => opts.push(["ping:" + t, `Ping da RB · ${(o.rbping_labels || [])[i] || t}`]));
    if (curRef && !opts.some((x) => x[0] === curRef)) opts.push([curRef, curRef + " (sem leitura agora)"]);
    return opts.map(([v, t]) => `<option value="${esc(v)}"${v === (curRef || "") ? " selected" : ""}>${esc(t)}</option>`).join("");
  }

  function trafficOptions(curT) {
    const o = ov || {};
    const opts = [["", "Não mostrar"]];
    if (o.wan && o.wan.interface) opts.push(["wan", `Link principal · ${o.wan.label || o.wan.interface}`]);
    (o.links || []).forEach((l) => opts.push(["link:" + l.interface, `Link · ${l.label}`]));
    if (o.olt_traffic && o.olt_traffic.source) opts.push(["olt", "Portas da OLT (soma)"]);
    (o.ports || []).forEach((p) => opts.push(["port:" + p.interface, `Porta da RB · ${p.label}`]));
    (o.equip || []).filter((e) => e.down_bps != null).forEach((e) => opts.push(["equip:" + e.target, `Fila do IP · ${e.label}`]));
    if (curT && !opts.some((x) => x[0] === curT)) opts.push([curT, curT + " (sem leitura agora)"]);
    return opts.map(([v, t]) => `<option value="${esc(v)}"${v === (curT || "") ? " selected" : ""}>${esc(t)}</option>`).join("");
  }

  // cor de agora e o motivo (qual cor da legenda), com perda/latência/uso quando houver
  function colorInfo(pk) {
    if (!pk) return "";
    const mt = pk.mt || {};
    const vals = [mt.loss != null ? `perda ${mt.loss}%` : "", mt.rtt != null ? `${Math.round(mt.rtt)} ms` : "",
      pk.sat != null ? `${Math.round(pk.sat)}% da capacidade` : mt.bps != null ? fmtBps(mt.bps) : ""].filter(Boolean).join(" · ");
    return `<div class="mp-cur"><i style="background:${pk.color}"></i><span>${esc(pk.entry ? pk.entry.name : "Cor escolhida")}${vals ? `<small>${esc(vals)}</small>` : ""}</span></div>`;
  }
  // escolha de cor da linha/host: automática (pela legenda), uma cor da legenda ou qualquer outra
  function colorField(obj) {
    const seen = new Set();
    // cores da legenda que não são alerta (ex.: Transporte, Infovia) e algumas prontas
    const opts = legend().filter((e) => !ALERT.has(e.cond)).map((e) => [e.color, e.name]).concat(PRESETS);
    if (obj.color) opts.push([obj.color, "Cor escolhida"]);
    const sw = opts.filter(([c]) => !seen.has(c) && seen.add(c))
      .map(([c, n]) => `<button type="button" class="sw${obj.color === c ? " on" : ""}" data-color="${c}" title="${esc(n)}" style="--c:${c}"></button>`).join("");
    return `<div class="mp-colf"><span>Cor quando no ar</span><div class="mp-sw">
      <button type="button" class="auto${obj.color ? "" : " on"}" data-color="">Automática</button>${sw}
      <input type="color" data-f="color" value="${obj.color || "#4fb8f5"}" title="Outra cor"></div>
      <small>As cores de alerta (abaixo) passam por cima desta.</small></div>${alertColors(obj.a ? "links" : "hosts")}`;
  }
  // cores de alerta da legenda, editáveis aqui mesmo (valem para o mapa todo)
  function alertColors(kind) {
    const rows = legend().map((e, i) => [e, i]).filter(([e]) => ALERT.has(e.cond) && (e.on === "all" || e.on === kind));
    if (!rows.length) return "";
    return `<div class="mp-colf"><span>Cores de alerta <small>(valem para o mapa todo)</small></span><div class="mp-ac">`
      + rows.map(([e, i]) => `<label title="${esc(condText(e))}"><input type="color" data-lgc="${i}" value="${e.color}"><span>${esc(e.name)}</span></label>`).join("")
      + `</div></div>`;
  }

  // hosts de dentro do POP: nome, ícone, IP e "monitorar" (a RB pinga e alarma quando cai)
  function kidsEditor(n) {
    const kids = n.kids || [];
    const icons = (cur) => Object.entries(window.NOC_ICONS).map(([k, v]) => `<option value="${k}"${k === cur ? " selected" : ""}>${esc(v[0])}</option>`).join("");
    return `<fieldset class="mp-kids"><legend>Hosts dentro do POP (${kids.length})</legend>
      ${kids.map((k, i) => { const ks = kidState(k); return `<div class="mp-kid" data-k="${i}">
        <div class="mp-kid-h"><span class="kico ${ks.st}">${window.nocIcon(k.icon, "eqico")}</span><input data-kf="label" maxlength="40" value="${esc(k.label || "")}" placeholder="Nome (ex.: SW Core)"><button type="button" class="del" data-kid-del title="Tirar do POP">×</button></div>
        <div class="mp-kid-r"><select data-kf="icon">${icons(k.icon)}</select><input data-kf="ip" maxlength="80" value="${esc(k.ip || "")}" placeholder="IP"></div>
        <label class="ck"><input type="checkbox" data-kf="mon"${k.mon ? " checked" : ""}> Monitorar e alarmar <small class="st ${ks.st}">${esc(kidText(k, ks))}</small></label>
      </div>`; }).join("")}
      ${kids.length < 40 ? `<button type="button" class="btn sec sm" data-kid-add>+ Host no POP</button>` : ""}
      <p class="mp-muted">Todo host novo já vem monitorado: o IP entra nos equipamentos da RB, ela pinga a cada coleta e o alarme sai em Alarmes quando ele cai. Se qualquer host cair, o POP fica vermelho. Vale ao salvar o mapa.</p>
    </fieldset>`;
  }

  function legendSide() {
    const L = draft.legend;
    side.hidden = false;
    side.innerHTML = `<div class="mp-sh" title="Arraste para mover"><b>Legenda de cores</b><button type="button" class="x" data-close>×</button></div>
      <p class="mp-muted">Cada cor tem um nome, o significado e o que ela marca. A linha ou o host fica com a primeira cor de alerta, de cima para baixo, que bater.</p>
      ${L.map((e, i) => { const u = condOf(e.cond)[2]; return `<div class="mp-lg" data-i="${i}">
        <div class="mp-lg-h"><input type="color" data-lg="color" value="${e.color}" title="Cor"><input data-lg="name" maxlength="40" value="${esc(e.name)}" placeholder="Nome">
          <button type="button" data-lg-mv="-1" title="Subir (mais prioridade)"${i ? "" : " disabled"}>↑</button><button type="button" data-lg-mv="1" title="Descer"${i < L.length - 1 ? "" : " disabled"}>↓</button><button type="button" class="del" data-lg-del title="Apagar">×</button></div>
        <div class="mp-lg-r"><select data-lg="cond">${CONDS.map(([c, n]) => `<option value="${c}"${c === e.cond ? " selected" : ""}>${esc(n)}</option>`).join("")}</select></div>
        <div class="mp-lg-r">${u ? `<span>a partir de</span><input type="number" data-lg="val" min="0" step="any" value="${e.val}"><span>${u}</span>` : ""}<select data-lg="on"><option value="all"${e.on === "all" ? " selected" : ""}>Linhas e hosts</option><option value="links"${e.on === "links" ? " selected" : ""}>Só linhas</option><option value="hosts"${e.on === "hosts" ? " selected" : ""}>Só hosts</option></select></div>
        <input data-lg="desc" maxlength="80" value="${esc(e.desc || "")}" placeholder="Significado (aparece na legenda)">
      </div>`; }).join("")}
      ${L.length < 20 ? `<button type="button" class="btn sec sm" data-lg-add>+ Nova cor</button>` : ""}
      <p class="mp-muted">Saturação usa a capacidade da linha (campo na ligação, a velocidade SPEED ou a do link). Perda e latência vêm do ping que a RB ou o host já fazem. <a href="#" data-lg-reset>Voltar para a legenda padrão</a></p>`;
  }

  /* ---------- POP aberto: hosts de dentro em volta dele, ligados por linhas ---------- */
  const KS = 46; // lado do quadrado dos hosts do POP
  // em leque, do lado oposto de quem liga o POP à RB (assim não ficam em cima da linha que chega nele)
  function kidPos(n, i, total) {
    const m = cur();
    let dir = Math.PI / 2;
    const ups = m.links.map((l) => (l.a === n.id ? l.b : l.b === n.id ? l.a : null)).filter(Boolean).map(nodeById).filter(Boolean)
      .sort((a, b) => (depth[a.id] ?? 99) - (depth[b.id] ?? 99));
    if (ups.length) dir = Math.atan2(n.y - ups[0].y, n.x - ups[0].x);
    const step = Math.min(Math.PI / 3.5, (Math.PI * 1.7) / Math.max(1, total - 1));
    const r = 175 + Math.max(0, total - 5) * 16;
    const a = dir + (i - (total - 1) / 2) * step;
    return [Math.round(n.x + r * Math.cos(a)), Math.round(n.y + r * Math.sin(a))];
  }
  const popShown = (n) => (n.kids || []).length && (openPops.has(n.id) || (editing && sel && sel.kind === "node" && sel.id === n.id));
  function drawKids() {
    let L = "", N = "";
    cur().nodes.forEach((n) => {
      if (!popShown(n)) return;
      const kids = n.kids;
      const an = popAnim && popAnim.id === n.id ? popAnim.dir : "";
      if (an === "in") L += `<circle class="pop-ring" cx="${n.x}" cy="${n.y}" r="36"/>`;
      kids.forEach((k, i) => {
        const [x, y] = kidPos(n, i, kids.length), ks = kidState(k);
        const pk = pick("hosts", ks.st, { loss: ks.loss, rtt: ks.rtt }, null);
        const on = sel && sel.kind === "kid" && sel.pop === n.id && sel.i === i ? " sel" : "";
        // animação: o host sai de dentro do POP e vai para o lugar dele (fechando, volta para dentro)
        const delay = an ? `animation-delay:${(an === "in" ? i : kids.length - 1 - i) * 45}ms;` : "";
        L += `<g class="mp-link kid ${ks.st === "down" ? "down" : ks.st === "up" ? "up" : "unk"}" style="--c:${pk.color}"><path class="ln${an ? " k" + an : ""}"${an ? ` pathLength="1" style="${delay}"` : ""} d="M${n.x} ${n.y} L${x} ${y}"/></g>`;
        N += `<g class="mp-node kid ${ks.st}${on}" data-kid="${esc(n.id)}" data-ki="${i}" transform="translate(${x} ${y})" style="--c:${pk.color}">`
          + (an ? `<g class="kin ${an}" style="--fx:${n.x - x}px;--fy:${n.y - y}px;${delay}">` : "")
          + `<title>${esc(`${k.label}${k.ip ? "\n" + k.ip : ""}\n${kidText(k, ks)}`)}</title>`
          + `<rect class="halo" x="${-KS / 2 - 6}" y="${-KS / 2 - 6}" width="${KS + 12}" height="${KS + 12}" rx="12"/>`
          + `<rect class="disc" x="${-KS / 2}" y="${-KS / 2}" width="${KS}" height="${KS}" rx="9"/>`
          + `<g class="ico">${iconSvg(k.icon, 22)}</g>`
          + `<text class="nl" y="${KS / 2 + 17}" text-anchor="middle">${esc(k.label || "")}</text>`
          + (k.ip ? `<text class="ns" y="${KS / 2 + 31}" text-anchor="middle">${esc(k.ip)}</text>` : "")
          + (an ? "</g>" : "") + "</g>";
      });
    });
    $("gKL").innerHTML = L; $("gK").innerHTML = N;
  }

  // painel lateral e submenu flutuantes: arrastar pelo título para qualquer lugar do mapa (no computador)
  function floating(el, key) {
    if (!el) return;
    const wrap = el.parentElement;
    const place = (x, y) => {
      const W = wrap.clientWidth, H = wrap.clientHeight;
      x = Math.max(0, Math.min(W - el.offsetWidth, x)); y = Math.max(0, Math.min(H - Math.min(el.offsetHeight, 60), y));
      el.style.left = x + "px"; el.style.top = y + "px"; el.style.right = "auto";
      return [x, y];
    };
    if (key) {
      try { const p = JSON.parse(localStorage.getItem(key) || "null"); if (p && window.innerWidth > 760) { el.dataset.moved = "1"; requestAnimationFrame(() => place(p[0], p[1])); } } catch (e) { /* posição salva inválida */ }
    }
    el.addEventListener("pointerdown", (ev) => {
      if (window.innerWidth <= 760 || !ev.target.closest(".mp-sh") || ev.target.closest("button, input, select")) return;
      ev.preventDefault();
      const r = el.getBoundingClientRect(), w = wrap.getBoundingClientRect();
      const ox = ev.clientX - r.left, oy = ev.clientY - r.top;
      el.classList.add("dragging");
      const mv = (e) => { const p = place(e.clientX - w.left - ox, e.clientY - w.top - oy); el.dataset.moved = "1"; if (key) localStorage.setItem(key, JSON.stringify(p)); };
      const up = () => { el.classList.remove("dragging"); window.removeEventListener("pointermove", mv); window.removeEventListener("pointerup", up); };
      window.addEventListener("pointermove", mv); window.addEventListener("pointerup", up);
    });
    el.addEventListener("dblclick", (ev) => {
      // duplo clique no título volta para o canto
      if (!ev.target.closest(".mp-sh") || ev.target.closest("button")) return;
      delete el.dataset.moved; el.style.left = el.style.top = el.style.right = ""; if (key) localStorage.removeItem(key);
    });
  }
  floating(side, "nocMapSide");

  function renderSide() {
    const m = cur();
    const st = statuses(m);
    side.classList.toggle("wide", sel.kind === "legend" || (editing && sel.kind === "node" && !!nodeById(sel.id) && isPop(nodeById(sel.id))));
    if (sel.kind === "legend") { if (editing) legendSide(); else { sel = null; side.hidden = true; } return; }
    if (sel.kind === "kid") {
      const pn = nodeById(sel.pop), k = pn && (pn.kids || [])[sel.i];
      if (!k) { sel = null; side.hidden = true; return; }
      const ks = kidState(k);
      side.hidden = false;
      side.innerHTML = `<div class="mp-sh" title="Arraste para mover"><span class="mp-ico ${ks.st}">${window.nocIcon(k.icon, "eqico")}</span><b>${esc(k.label)}</b><button type="button" class="x" data-close>×</button></div>
        <div class="mp-st ${ks.st}">${{ up: "No ar", down: "Caiu", unk: "Sem monitoramento" }[ks.st]}</div>
        <div class="mp-kv"><span>POP</span><b>${esc(pn.label || "POP")}</b></div>
        ${k.ip ? `<div class="mp-kv"><span>IP</span><b>${esc(k.ip)}</b></div>` : ""}
        ${ks.rtt != null ? `<div class="mp-kv"><span>Latência</span><b>${Math.round(ks.rtt)} ms</b></div>` : ""}
        ${ks.loss != null ? `<div class="mp-kv"><span>Perda</span><b>${ks.loss}%</b></div>` : ""}
        <p class="mp-muted">${k.mon ? "Monitorado pela RB: alarma em Alarmes quando cai." : "Sem monitoramento. Marque “Monitorar e alarmar” em ✎ Editar mapa."}</p>`;
      return;
    }
    if (sel.kind === "link") {
      const l = m.links.find((x) => x.id === sel.id);
      if (!l) { sel = null; side.hidden = true; return; }
      const a = nodeById(l.a), b = nodeById(l.b);
      side.hidden = false;
      const t = l.traffic ? traffic(l.traffic) || {} : null;
      side.innerHTML = `<div class="mp-sh" title="Arraste para mover"><b>Ligação</b><button type="button" class="x" data-close>×</button></div>
        <p class="mp-muted">${esc(a?.label || "?")} ⟷ ${esc(b?.label || "?")}</p>
        ${colorInfo(linkPick[l.id])}
        ${t && !editing ? `<div class="mp-kv"><span>TX</span><b>${fmtBps(t.tx)}</b></div><div class="mp-kv"><span>RX</span><b>${fmtBps(t.rx)}</b></div>
          <div class="mp-kv"><span>↓ Download</span><b>${fmtBps(t.down)}</b></div><div class="mp-kv"><span>↑ Upload</span><b>${fmtBps(t.up)}</b></div>` : ""}
        ${editing ? `<label>Nome da rota<input data-f="label" maxlength="40" value="${esc(l.label || "")}" placeholder="Ex.: DC x POP Centro"></label>
        ${colorField(l)}
        <label>Capacidade da linha (Mbps)<input type="number" data-f="cap" min="0" step="any" value="${l.cap || ""}" placeholder="${(() => { const c = (linkPick[l.id] && linkPick[l.id].mt.cap) || null; return c ? "auto: " + Math.round(c / 1e6) + " Mbps" : "Ex.: 1000 (para a cor de saturação)"; })()}"></label>
        <label>Tráfego na linha<select data-f="traffic">${trafficOptions(l.traffic)}</select></label>
        ${l.traffic ? `<label>Velocidade (SPEED)<input data-f="speed" maxlength="20" value="${esc(l.speed || "")}" placeholder="Ex.: 10 Gbps (vazio = a do link)"></label>
        <fieldset class="mp-fields"><legend>O que aparece no quadro</legend>
          ${FIELDS.map(([k, n]) => `<label class="ck"><input type="checkbox" data-show="${k}"${(l.show || DEF_SHOW).includes(k) ? " checked" : ""}> ${n}</label>`).join("")}
        </fieldset>
        <div class="mp-row2">
          <label>Largura (px)<input type="number" data-f="bw" min="0" max="600" step="10" value="${l.bw || ""}" placeholder="auto"></label>
          <label>Tamanho do texto<input type="range" data-f="bs" min="60" max="250" step="10" value="${l.bs || 100}"><small>${l.bs || 100}%</small></label>
        </div>
        <p class="mp-muted">Arraste o quadro para mudar de lugar.${l.bo ? ' <a href="#" data-box-center>Voltar para o meio da linha</a>' : ""}</p>` : ""}
        <p class="mp-muted">Dobras: arraste o <b>+</b> no meio da linha para criar uma, arraste o ponto para mover, duplo clique no ponto para tirar.</p>
        <div class="mp-row"><button type="button" class="btn sec sm" data-elbow>⌐ Dobra em L</button><button type="button" class="btn sec sm" data-straight>Deixar reta</button></div>
        <button type="button" class="btn danger sm" data-del-link>Apagar ligação</button>` : ""}`;
      return;
    }
    const n = nodeById(sel.id);
    if (!n) { sel = null; side.hidden = true; return; }
    const s = st[n.id];
    const label = { up: "No ar", down: "Caiu", cut: "Sem caminho (caiu antes)", unk: "Sem monitoramento" }[s];
    side.hidden = false;
    if (!editing) {
      side.innerHTML = `<div class="mp-sh" title="Arraste para mover"><span class="mp-ico ${s}">${window.nocIcon(n.icon, "eqico")}</span><b>${esc(n.label || "Host")}</b><button type="button" class="x" data-close>×</button></div>
        <div class="mp-st ${s}">${label}</div>
        ${colorInfo(nodePick[n.id])}
        ${n.ip ? `<div class="mp-kv"><span>IP</span><b>${esc(n.ip)}</b></div>` : ""}
        ${n.port ? `<div class="mp-kv"><span>Porta</span><b>${esc(n.port)}</b></div>` : ""}
        <pre class="mp-desc">${esc(describe(n, s))}</pre>`;
      return;
    }
    const icons = Object.entries(window.NOC_ICONS).map(([k, v]) => `<option value="${k}"${k === n.icon ? " selected" : ""}>${esc(v[0])}</option>`).join("");
    side.innerHTML = `<div class="mp-sh" title="Arraste para mover"><span class="mp-ico ${s}">${window.nocIcon(n.icon, "eqico")}</span><b>Host</b><button type="button" class="x" data-close>×</button></div>
      <div class="mp-st ${s}">${label}</div>
      <label>Nome<input data-f="label" maxlength="40" value="${esc(n.label || "")}"></label>
      <label>Ícone<select data-f="icon">${icons}</select></label>
      <label>Monitorado por<select data-f="ref">${refOptions(n.ref)}</select></label>
      <label>IP<input data-f="ip" maxlength="80" value="${esc(n.ip || "")}" placeholder="Ex.: 10.0.0.2"></label>
      <label>Porta<input data-f="port" maxlength="60" value="${esc(n.port || "")}" placeholder="Ex.: ether5"></label>
      ${isPop(n) ? kidsEditor(n) : ""}
      ${colorField(n)}
      <p class="mp-muted">Fica vermelho quando o que está em "Monitorado por" cai. Sem escolha, o mapa procura o IP ou a porta entre o que a RB e os hosts já acompanham.</p>
      <div class="mp-row">
        <button type="button" class="btn sec sm" data-link-from>⟷ Ligar a outro</button>
        <button type="button" class="btn danger sm" data-del-node>Apagar host</button>
      </div>`;
  }

  side.addEventListener("input", (ev) => {
    if (ev.target.dataset.lgc != null && editing) {
      const e = draft.legend[Number(ev.target.dataset.lgc)];
      if (e) { e.color = ev.target.value; dirty = true; renderNodesOnly(); }
      return;
    }
    const kf = ev.target.dataset.kf;
    if (kf && editing && sel && sel.kind === "node") {
      const n = nodeById(sel.id), k = n && (n.kids || [])[Number(ev.target.closest("[data-k]").dataset.k)];
      if (!k) return;
      if (kf === "mon") k.mon = ev.target.checked; else k[kf] = kf === "label" ? ev.target.value.replace(/[,=]/g, " ") : ev.target.value;
      if (kf === "icon") { const ic = ev.target.closest(".mp-kid").querySelector(".kico"); if (ic) ic.innerHTML = window.nocIcon(k.icon, "eqico"); }
      dirty = true; renderNodesOnly(); return;
    }
    const lg = ev.target.dataset.lg;
    if (lg && editing) {
      const e = draft.legend[Number(ev.target.closest("[data-i]").dataset.i)];
      if (!e) return;
      e[lg] = lg === "val" ? Math.max(0, Number(ev.target.value) || 0) : ev.target.value;
      dirty = true;
      if (lg === "cond") { const u = condOf(e.cond)[2]; if (u && !e.val) e.val = { "%": 90, ms: 100, Mbps: 100 }[u]; render(); } else renderNodesOnly();
      return;
    }
    const f = ev.target.dataset.f;
    const showKey = ev.target.dataset.show;
    if ((!f && !showKey) || !editing || !sel) return;
    const obj = sel.kind === "node" ? nodeById(sel.id) : draft.links.find((x) => x.id === sel.id);
    if (!obj) return;
    if (showKey) {
      const set = new Set(obj.show || DEF_SHOW);
      if (ev.target.checked) set.add(showKey); else set.delete(showKey);
      obj.show = FIELDS.map((x) => x[0]).filter((k) => set.has(k));
      dirty = true; renderNodesOnly(); return;
    }
    if (f === "bw" || f === "bs") {
      const v = Number(ev.target.value) || 0;
      if (f === "bw") { if (v >= 40) obj.bw = Math.min(600, v); else delete obj.bw; }
      else { obj.bs = v; const sm = ev.target.parentElement.querySelector("small"); if (sm) sm.textContent = v + "%"; }
      dirty = true; renderNodesOnly(); return;
    }
    if (f === "cap") {
      const v = Number(ev.target.value) || 0;
      if (v > 0) obj.cap = v; else delete obj.cap;
      dirty = true; renderNodesOnly(); return;
    }
    obj[f] = ev.target.value;
    if (f === "ref") {
      // ao escolher o que monitora, preenche nome, IP e porta que estiverem vazios
      const [kind, ...rest] = ev.target.value.split(":"); const val = rest.join(":");
      const o = ov || {};
      if (kind === "equip") { const e = (o.equip || []).find((x) => x.target === val); obj.ip = obj.ip || val; if (!obj.label && e) obj.label = e.label; }
      if (kind === "port") { const p = (o.ports || []).find((x) => x.interface === val); obj.port = obj.port || val; if (!obj.label && p) obj.label = p.label; }
      if (kind === "link") { const l = (o.links || []).find((x) => x.interface === val); obj.port = obj.port || val; if (!obj.label && l) obj.label = l.label; }
      if (kind === "host") { const h = (o.others || []).find((x) => String(x.id) === val); if (h) { obj.ip = obj.ip || h.host || ""; if (!obj.label) obj.label = h.name; } }
      if (kind === "ping") obj.ip = obj.ip || val;
    }
    dirty = true;
    const keep = f === "label" || f === "ip" || f === "port" || f === "speed" || f === "color";
    if (keep) { renderNodesOnly(); } else { render(); }
  });
  // texto digitado: redesenha o mapa sem refazer o formulário (não perde o cursor)
  function renderNodesOnly() { render(true); }

  side.addEventListener("click", (ev) => {
    if (editing && sel && sel.kind === "legend") {
      const L = draft.legend;
      const row = ev.target.closest("[data-i]"), i = row ? Number(row.dataset.i) : -1;
      const mv = ev.target.closest("[data-lg-mv]");
      if (mv) { const j = i + Number(mv.dataset.lgMv); if (j >= 0 && j < L.length) { [L[i], L[j]] = [L[j], L[i]]; dirty = true; render(); } return; }
      if (ev.target.closest("[data-lg-del]")) { L.splice(i, 1); dirty = true; render(); return; }
      if (ev.target.closest("[data-lg-add]")) {
        L.push({ id: "c" + Date.now().toString(36), name: "Nova cor", color: "#3ddc84", desc: "", cond: "none", val: 0, on: "all" });
        dirty = true; render(); side.querySelector(".mp-lg:last-of-type [data-lg=name]")?.select(); return;
      }
      if (ev.target.closest("[data-lg-reset]")) {
        ev.preventDefault();
        if (confirm("Trocar a legenda deste mapa pela padrão?")) { draft.legend = JSON.parse(JSON.stringify(DEF_LEGEND)); dirty = true; render(); }
        return;
      }
    }
    if (editing && sel && sel.kind === "node" && (ev.target.closest("[data-kid-add]") || ev.target.closest("[data-kid-del]"))) {
      const n = nodeById(sel.id);
      n.kids = n.kids || [];
      if (ev.target.closest("[data-kid-add]")) {
        n.kids.push({ id: "k" + Date.now().toString(36) + (seq++), label: "Host " + (n.kids.length + 1), icon: "switch", ip: "", mon: true });
        dirty = true; render(); const all = side.querySelectorAll(".mp-kid [data-kf=label]"); all[all.length - 1]?.focus();
      } else {
        n.kids.splice(Number(ev.target.closest("[data-k]").dataset.k), 1);
        if (!n.kids.length) delete n.kids;
        dirty = true; render();
      }
      return;
    }
    const sw = ev.target.closest("[data-color]");
    if (sw && editing && sel) {
      const obj = sel.kind === "node" ? nodeById(sel.id) : draft.links.find((x) => x.id === sel.id);
      if (obj) { if (sw.dataset.color) obj.color = sw.dataset.color; else delete obj.color; dirty = true; render(); }
      return;
    }
    if (ev.target.closest("[data-box-center]")) {
      ev.preventDefault();
      const l = draft.links.find((x) => x.id === sel.id); if (l) { delete l.bo; dirty = true; render(); }
      return;
    }
    const t = ev.target.closest("button");
    if (!t) return;
    if (t.hasAttribute("data-close")) { sel = null; render(); }
    if (t.hasAttribute("data-del-node")) {
      draft.links = draft.links.filter((l) => l.a !== sel.id && l.b !== sel.id);
      draft.nodes = draft.nodes.filter((n) => n.id !== sel.id);
      sel = null; dirty = true; render();
    }
    if (t.hasAttribute("data-elbow") || t.hasAttribute("data-straight")) {
      const l = draft.links.find((x) => x.id === sel.id);
      if (l) {
        const a = nodeById(l.a), b = nodeById(l.b);
        if (t.hasAttribute("data-elbow")) l.pts = (l.pts || []).length === 1 && l.pts[0][0] === b.x ? [[a.x, b.y]] : [[b.x, a.y]]; else delete l.pts;
        dirty = true; render();
      }
    }
    if (t.hasAttribute("data-del-link")) { draft.links = draft.links.filter((l) => l.id !== sel.id); sel = null; dirty = true; render(); }
    if (t.hasAttribute("data-link-from")) { setLinkMode(true); linkFrom = sel.id; hint(); render(); }
  });

  /* ---------- arrastar, ligar, aproximar ---------- */

  function toMap(ev) {
    const p = svg.createSVGPoint(); p.x = ev.clientX; p.y = ev.clientY;
    return p.matrixTransform(svg.getScreenCTM().inverse());
  }

  let drag = null;
  const touches = new Map();
  let pinch = null;
  svg.addEventListener("pointerdown", (ev) => {
    touches.set(ev.pointerId, { x: ev.clientX, y: ev.clientY });
    if (touches.size === 2) {
      const [a, b] = [...touches.values()];
      drag = null;
      pinch = { d: Math.hypot(a.x - b.x, a.y - b.y), vb: { ...vb }, c: toMap({ clientX: (a.x + b.x) / 2, clientY: (a.y + b.y) / 2 }) };
      return;
    }
    const g = ev.target.closest("[data-node]");
    const lk = ev.target.closest("[data-link]");
    const p = toMap(ev);
    const bend = ev.target.closest("[data-bend]"), add = ev.target.closest("[data-addpt]");
    if (editing && sel && sel.kind === "link" && (bend || add)) {
      const l = draft.links.find((x) => x.id === sel.id);
      let i = bend ? Number(bend.dataset.bend) : Number(add.dataset.addpt);
      if (add) { l.pts = l.pts || []; l.pts.splice(i, 0, [Math.round(p.x), Math.round(p.y)]); dirty = true; }
      drag = { kind: "bend", l, i, moved: !!add, sx: ev.clientX, sy: ev.clientY };
      svg.setPointerCapture(ev.pointerId);
      return;
    }
    if (g) {
      const id = g.dataset.node;
      if (editing && linkMode) {
        if (!linkFrom) { linkFrom = id; }
        else if (linkFrom !== id) { addLink(linkFrom, id); linkFrom = null; }
        hint(); render(); return;
      }
      const n = nodeById(id);
      drag = { kind: "node", id, dx: p.x - n.x, dy: p.y - n.y, moved: false, sx: ev.clientX, sy: ev.clientY };
      svg.setPointerCapture(ev.pointerId);
      return;
    }
    const kd = ev.target.closest("[data-kid]");
    if (kd) {
      // host de dentro do POP: mostra os detalhes (na edição abre o POP para editar)
      const pop = kd.dataset.kid, i = Number(kd.dataset.ki);
      sel = editing ? { kind: "node", id: pop } : { kind: "kid", pop, i };
      render();
      if (editing) side.querySelectorAll(".mp-kid [data-kf=label]")[i]?.focus();
      return;
    }
    const bx = ev.target.closest("[data-box]");
    if (editing && bx) {
      const l = draft.links.find((x) => x.id === bx.dataset.link);
      const was = sel && sel.kind === "link" && sel.id === l.id;
      sel = { kind: "link", id: l.id };
      if (!was) render();
      drag = { kind: "box", l, sx: ev.clientX, sy: ev.clientY, p0: p, bo0: [...(l.bo || [0, 0])], moved: false };
      svg.setPointerCapture(ev.pointerId);
      return;
    }
    if (lk) { sel = { kind: "link", id: lk.dataset.link }; render(); return; }
    drag = { kind: "pan", sx: ev.clientX, sy: ev.clientY, vb: { ...vb }, moved: false };
    svg.setPointerCapture(ev.pointerId);
  });
  svg.addEventListener("pointermove", (ev) => {
    if (touches.has(ev.pointerId)) touches.set(ev.pointerId, { x: ev.clientX, y: ev.clientY });
    if (pinch && touches.size === 2) {
      const [a, b] = [...touches.values()];
      const d = Math.hypot(a.x - b.x, a.y - b.y);
      vb = { ...pinch.vb };
      zoom(pinch.d / Math.max(10, d), pinch.c.x, pinch.c.y);
      return;
    }
    if (!drag) return;
    if (Math.abs(ev.clientX - drag.sx) + Math.abs(ev.clientY - drag.sy) > 4) drag.moved = true;
    if (!drag.moved) return;
    if (drag.kind === "box") {
      const p = toMap(ev);
      drag.l.bo = [Math.round(drag.bo0[0] + p.x - drag.p0.x), Math.round(drag.bo0[1] + p.y - drag.p0.y)];
      dirty = true; drawLinks();
    } else if (drag.kind === "bend") {
      const p = toMap(ev);
      drag.l.pts[drag.i] = [Math.round(p.x / 10) * 10, Math.round(p.y / 10) * 10];
      dirty = true; drawLinks();
    } else if (drag.kind === "node") {
      if (!editing) return;
      const p = toMap(ev);
      const n = nodeById(drag.id);
      n.x = Math.round(Math.max(0, p.x - drag.dx)); n.y = Math.round(Math.max(0, p.y - drag.dy));
      // encaixe leve numa grade de 10px
      n.x -= n.x % 10; n.y -= n.y % 10;
      dirty = true;
      const g = svg.querySelector(`[data-node="${CSS.escape(n.id)}"]`);
      if (g) g.setAttribute("transform", `translate(${n.x} ${n.y})`);
      drawLinks();
    } else {
      const k = vb.w / svg.getBoundingClientRect().width;
      vb.x = drag.vb.x - (ev.clientX - drag.sx) * k; vb.y = drag.vb.y - (ev.clientY - drag.sy) * k;
      setViewBox();
    }
  });
  const endDrag = (ev) => {
    touches.delete(ev.pointerId);
    if (pinch) { if (touches.size < 2) pinch = null; return; }
    if (!drag) return;
    const d = drag; drag = null;
    if (d.kind === "node" && !d.moved) {
      const n = nodeById(d.id);
      if (n && isPop(n) && (n.kids || []).length && !(popAnim && popAnim.id === n.id)) {
        const wasShown = !!popShown(n);
        if (openPops.has(n.id) && !editing) {
          // fechando: os hosts voltam para dentro do POP e depois somem
          popAnim = { id: n.id, dir: "out" }; sel = null; render();
          setTimeout(() => { openPops.delete(n.id); popAnim = null; render(); }, 380 + n.kids.length * 45);
          return;
        }
        if (openPops.has(n.id)) openPops.delete(n.id); else openPops.add(n.id);
        if (!wasShown) { popAnim = { id: n.id, dir: "in" }; setTimeout(() => { if (popAnim && popAnim.id === n.id && popAnim.dir === "in") popAnim = null; }, 700 + n.kids.length * 45); }
      }
      if (!editing && n && isPop(n)) {
        sel = { kind: "node", id: d.id };
        render(); return;
      }
      sel = { kind: "node", id: d.id }; render();
    }
    else if (d.kind === "node" || d.kind === "bend" || d.kind === "box") render();
    else if (d.kind === "pan" && !d.moved && sel) { sel = null; render(); }
  };
  svg.addEventListener("pointerup", endDrag);
  svg.addEventListener("dblclick", (ev) => {
    const bend = ev.target.closest("[data-bend]");
    if (!editing || !bend || !sel || sel.kind !== "link") return;
    const l = draft.links.find((x) => x.id === sel.id);
    l.pts.splice(Number(bend.dataset.bend), 1);
    if (!l.pts.length) delete l.pts;
    dirty = true; render();
  });
  svg.addEventListener("pointercancel", endDrag);

  function zoom(f, cx, cy) {
    const nw = Math.max(200, Math.min(12000, vb.w * f));
    const k = nw / vb.w;
    if (cx == null) { cx = vb.x + vb.w / 2; cy = vb.y + vb.h / 2; }
    vb = { x: cx - (cx - vb.x) * k, y: cy - (cy - vb.y) * k, w: nw, h: vb.h * k };
    setViewBox();
  }
  svg.addEventListener("wheel", (ev) => { ev.preventDefault(); const p = toMap(ev); zoom(ev.deltaY > 0 ? 1.15 : 1 / 1.15, p.x, p.y); }, { passive: false });
  $("mpZin").onclick = () => zoom(1 / 1.25);
  $("mpZout").onclick = () => zoom(1.25);
  $("mpZfit").onclick = fit;

  function addLink(a, b) {
    if (draft.links.some((l) => (l.a === a && l.b === b) || (l.a === b && l.b === a))) return;
    draft.links.push({ id: "n" + Date.now().toString(36) + (seq++), a, b });
    dirty = true;
  }

  /* ---------- modo edição ---------- */

  function hint() {
    const el = $("mpHint");
    if (!el) return;
    el.textContent = linkMode ? (linkFrom ? `Agora clique no host que vai ligar com "${nodeById(linkFrom)?.label || "?"}". Esc para parar.` : "Clique no primeiro host da ligação. Esc para parar.")
      : "Arraste os hosts para mudar de lugar. Clique para editar.";
    el.classList.toggle("on", linkMode);
  }
  function setLinkMode(on) {
    linkMode = on; linkFrom = null;
    $("mpLinkMode").classList.toggle("on", on);
    svg.classList.toggle("linking", on);
    hint();
  }
  function setEditing(on) {
    editing = on;
    draft = on ? JSON.parse(JSON.stringify(map)) : null;
    dirty = false; sel = null;
    document.body.classList.toggle("mp-editing", on);
    $("mpTools").hidden = !on;
    $("mpEdit").hidden = on;
    if (!on) setLinkMode(false);
    render();
  }

  if (CFG.canEdit) {
    $("mpEdit").onclick = () => setEditing(true);
    $("mpCancel").onclick = () => { if (!dirty || confirm("Descartar as mudanças deste mapa?")) setEditing(false); };
    $("mpLinkMode").onclick = () => setLinkMode(!linkMode);
    $("mpLegend").onclick = () => { setLinkMode(false); sel = { kind: "legend" }; render(); };
    $("mpName").oninput = () => { dirty = true; };
    const pal = $("mpPalette");
    pal.innerHTML = Object.entries(window.NOC_ICONS).map(([k, v]) => `<button type="button" data-icon="${k}" title="${esc(v[0])}">${window.nocIcon(k, "eqico")}<span>${esc(v[0])}</span></button>`).join("");
    $("mpAdd").onclick = (ev) => { ev.stopPropagation(); pal.hidden = !pal.hidden; };
    document.addEventListener("click", (ev) => { if (!pal.hidden && !ev.target.closest(".mp-addwrap")) pal.hidden = true; });
    pal.addEventListener("click", (ev) => {
      const b = ev.target.closest("[data-icon]"); if (!b) return;
      const icon = b.dataset.icon;
      // novo host no meio da área visível, um pouco deslocado se já houver outro ali
      let x = Math.round(vb.x + vb.w / 2), y = Math.round(vb.y + vb.h / 2);
      while (draft.nodes.some((n) => Math.abs(n.x - x) < 40 && Math.abs(n.y - y) < 40)) { x += 50; y += 30; }
      const id = "h" + Date.now().toString(36) + (seq++);
      draft.nodes.push({ id, x, y, icon, label: window.NOC_ICONS[icon][0].split(" /")[0] });
      sel = { kind: "node", id }; dirty = true; pal.hidden = true; render();
      side.querySelector('[data-f="label"]')?.select();
    });
    $("mpSave").onclick = save;
    $("mpGen").onclick = () => { if (confirm("Refazer este mapa com o que a RB e os hosts monitoram hoje? O que foi mexido à mão neste mapa será perdido.")) $("mpGenForm").submit(); };
    $("mpDel").onclick = () => { if (confirm(`Apagar o mapa "${$("mpName").value}"? Não dá para desfazer.`)) $("mpDelForm").submit(); };
    document.addEventListener("keydown", (ev) => {
      if (!editing) return;
      if (ev.key === "Escape") { if (linkMode) setLinkMode(false); sel = null; render(); }
      if ((ev.key === "Delete" || ev.key === "Backspace") && sel && !/INPUT|SELECT|TEXTAREA/.test(document.activeElement.tagName)) {
        side.querySelector(sel.kind === "node" ? "[data-del-node]" : "[data-del-link]")?.click();
      }
    });
    window.addEventListener("beforeunload", (ev) => { if (editing && dirty) { ev.preventDefault(); ev.returnValue = ""; } });
  }

  async function save() {
    const btn = $("mpSave");
    const xs = draft.nodes.map((n) => n.x), ys = draft.nodes.map((n) => n.y);
    draft.w = Math.max(600, Math.min(6000, Math.max(draft.w || 1600, ...xs.map((x) => x + 120))));
    draft.h = Math.max(400, Math.min(6000, Math.max(draft.h || 900, ...ys.map((y) => y + 120))));
    btn.disabled = true; btn.textContent = "Salvando…";
    try {
      const r = await fetch(CFG.save, {
        method: "PUT", headers: { "Content-Type": "application/json", Accept: "application/json", "X-CSRF-TOKEN": csrf },
        body: JSON.stringify({ name: $("mpName").value.trim() || "Mapa", data: draft }),
      });
      if (!r.ok) throw new Error(r.status === 422 ? "confira o nome do mapa" : "erro " + r.status);
      const j = await r.json();
      if (j.warn) alert(j.warn);
      map = { w: j.w, h: j.h, nodes: j.nodes, links: j.links, legend: j.legend || JSON.parse(JSON.stringify(DEF_LEGEND)) };
      const tab = document.querySelector(".mp-tabs a.on"); if (tab) tab.textContent = j.name;
      document.title = document.title.replace(/^[^·]*·/, j.name + " ·");
      setEditing(false);
    } catch (e) {
      btn.textContent = "Não salvou: " + e.message;
      setTimeout(() => { btn.textContent = "Salvar"; }, 3500);
      btn.disabled = false;
      return;
    }
    btn.disabled = false; btn.textContent = "Salvar";
  }

  /* ---------- dados ---------- */

  async function loadOverview() {
    try {
      const r = await fetch("/api/overview", { headers: { Accept: "application/json" } });
      if (r.ok) ov = await r.json();
    } catch (e) { /* tenta de novo no próximo ciclo */ }
    const age = $("mpAge");
    if (age) age.textContent = ov && ov.age != null ? `Atualizado há ${ov.age}s` : "";
    if (!(editing && drag)) {
      if (editing) renderNodesOnlyIfIdle(); else render();
    }
    setTimeout(loadOverview, ((ov && ov.poll_seconds) || 15) * 1000);
  }
  function renderNodesOnlyIfIdle() {
    // na edição só atualiza as cores se ninguém está digitando no painel lateral
    if (side.contains(document.activeElement)) return;
    render();
  }

  (async function init() {
    const r = await fetch(CFG.url, { headers: { Accept: "application/json" } });
    const j = await r.json();
    map = { w: j.w, h: j.h, nodes: j.nodes || [], links: j.links || [], legend: j.legend || JSON.parse(JSON.stringify(DEF_LEGEND)) };
    renderKey();
    fit();
    render();
    loadOverview();
    let t = null;
    new ResizeObserver(() => { clearTimeout(t); t = setTimeout(fit, 120); }).observe(stage);
  })();
})();
