/* Dados simulados para a prévia/demonstração do painel (sem servidor). */
(function () {
  "use strict";
  let seed = 42;
  const rnd = () => ((seed = (seed * 16807) % 2147483647) / 2147483647);
  const noise = (t, k) => { const x = Math.sin(t * 12.9898 + k * 78.233) * 43758.5453; return x - Math.floor(x); };
  const prof = (t) => {
    const h = (new Date(t * 1000).getHours() + new Date(t * 1000).getMinutes() / 60);
    return 0.18 + 0.82 * Math.pow(0.5 + 0.5 * Math.cos(((h - 21) / 24) * 2 * Math.PI), 1.6);
  };
  const CAP = 1e9;
  const down = (t) => CAP * (0.12 + 0.66 * prof(t)) * (0.94 + 0.12 * noise(Math.floor(t / 60), 1));
  const up = (t) => down(t) * (0.11 + 0.05 * noise(Math.floor(t / 60), 2));
  const ppp = (t) => Math.round(296 + 14 * prof(t) + 4 * noise(Math.floor(t / 300), 3) - 2);
  // uma queda simulada há ~5 dias para o gráfico mostrar como fica
  const outage = (t, now) => t > now - 5 * 86400 && t < now - 5 * 86400 + 1500;

  const nomes = ["joao.silva", "maria.souza", "ana.lima", "carlos.rocha", "fernanda.alves", "pedro.santos", "lucas.oliveira",
    "juliana.costa", "rafael.pereira", "camila.ribeiro", "bruno.martins", "patricia.gomes", "mercado.central", "padaria.bompao",
    "escola.municipal", "posto.estrela", "clinica.vida", "igreja.matriz", "oficina.ze", "farmacia.saude", "academia.fit",
    "hotel.rio", "restaurante.sabor", "loja.moda", "auto.pecas"];
  const hex = () => Math.floor(rnd() * 256).toString(16).padStart(2, "0").toUpperCase();
  const users = Array.from({ length: 318 }, (_, i) => ({
    user: nomes[i % nomes.length] + (i < nomes.length ? "" : (i + 10)),
    address: `100.64.${Math.floor(i / 250)}.${(i % 250) + 2}`,
    mac: Array.from({ length: 6 }, hex).join(":"),
    uptime_s: Math.floor(600 + rnd() * 9 * 86400),
    w: Math.pow(1 - rnd(), -1 / 1.6),
    today: rnd(),
  }));
  const PONS = 8;
  const onus = [];
  for (let p = 1; p <= PONS; p++) {
    const n = 36 + Math.floor(rnd() * 12);
    for (let k = 1; k <= n; k++) {
      const u = users[onus.length % users.length];
      const weakPon = p === 6 ? -2.5 : 0;
      const online = rnd() > 0.035;
      onus.push({
        id: `0/${p}:${k}`, pon: p, mac: Array.from({ length: 6 }, hex).join(":"), name: u.user,
        online, rx_dbm: !online ? null : +(-17 - rnd() * 8.5 + weakPon - (rnd() > 0.97 ? 4 : 0)).toFixed(1),
      });
    }
  }

  const RANGES = { "1h": 3600, "6h": 21600, "24h": 86400, "7d": 604800, "30d": 2592000 };
  function series(group, range) {
    const now = Math.floor(Date.now() / 1000), span = RANGES[range], step = Math.max(15, Math.floor(span / 360));
    const ts = [];
    for (let t = now - span - ((now - span) % step) + step; t <= now; t += step) ts.push(t);
    const f = {
      wan: [(t) => (outage(t, now) ? 0 : down(t)), (t) => (outage(t, now) ? 0 : up(t))],
      pppoe: [(t) => (outage(t, now) ? 41 : ppp(t))],
      olt: [(t) => (outage(t, now) ? 0 : down(t) * 0.92), (t) => (outage(t, now) ? 0 : up(t) * 0.9)],
      onu: [(t) => Math.round(onus.length * 0.962 + 2 * noise(Math.floor(t / 7200), 5) - (outage(t, now) ? 9 : 0))],
      ping: [(t) => 0.7 + 1.1 * noise(Math.floor(t / step), 6) + (prof(t) > 0.85 ? 0.8 : 0)],
      rb: [(t) => 8 + 30 * prof(t) + 4 * noise(Math.floor(t / step), 7), (t) => 23 + noise(Math.floor(t / 3600), 8)],
    }[group];
    return { step, ts, series: f.map((fn) => ts.map(fn)) };
  }

  function overview() {
    const now = Math.floor(Date.now() / 1000);
    const on = onus.filter((o) => o.online);
    const pons = [];
    for (let p = 1; p <= PONS; p++) {
      const all = onus.filter((o) => o.pon === p), ok = all.filter((o) => o.online);
      const rx = ok.map((o) => o.rx_dbm);
      pons.push({ pon: `0/${p}`, online: ok.length, offline: all.length - ok.length,
        avg_rx: rx.reduce((a, b) => a + b, 0) / rx.length, worst_rx: Math.min(...rx) });
    }
    const midnight = new Date(); midnight.setHours(0, 0, 0, 0);
    let rxT = 0, txT = 0, peak = 0;
    for (let t = midnight / 1000; t < now; t += 300) { rxT += down(t) / 8 * 300; txT += up(t) / 8 * 300; peak = Math.max(peak, down(t)); }
    return {
      client: "DW Telecom", rb_device: { id: 1, name: "RB Borda" }, olt_device: { id: 2, name: "OLT Hioso" }, now, poll_seconds: 15, age: 3,
      wan: { interface: "ether1", up: true, link_rate: "1Gbps", capacity_bps: CAP, rx_bps: down(now), tx_bps: up(now),
        today_rx_bytes: rxT, today_tx_bytes: txT, peak_today_bps: peak },
      rb: { identity: "RB-DW-BORDA", board: "CCR2004-1G-12S+2XS", version: "7.16.2", uptime_s: 41 * 86400 + 3600 * 5,
        cpu: 8 + 30 * prof(now), mem_pct: 23 },
      olt: { name: "OLT Hioso", model: "HA7304", host: "10.0.0.2", up: true, ping_ms: 0.9 + rnd() * 0.6, weak_dbm: -27,
        onu_online: on.length, onu_total: onus.length, onu_weak: on.filter((o) => o.rx_dbm < -27).length,
        temp_c: 41 + 4 * prof(now), telnet_age: 40, pons },
      olt_traffic: { down_bps: down(now) * 0.92, up_bps: up(now) * 0.9, source: "rb" },
      pppoe: { count: ppp(now) },
      alerts: [],
    };
  }

  function pppoe() {
    const now = Math.floor(Date.now() / 1000), total = down(now), n = ppp(now);
    const act = users.slice(0, n), ws = act.reduce((a, u) => a + u.w, 0);
    return { sessions: act.map((u) => {
      const d = total * (u.w / ws) * (0.4 + rnd() * 1.2);
      return { user: u.user, address: u.address, mac: u.mac, uptime_s: u.uptime_s + (now % 86400),
        down_bps: d, up_bps: d * (0.05 + rnd() * 0.2), today_down_bytes: u.w * u.today * 9e9, today_up_bytes: u.w * u.today * 1.2e9 };
    }) };
  }

  function usage() {
    const out = [], d0 = new Date(); d0.setHours(12, 0, 0, 0);
    for (let i = 29; i >= 0; i--) {
      const d = new Date(d0 - i * 86400000), wk = [0, 6].includes(d.getDay()) ? 1.12 : 1;
      const rx = (4.2e12 + 0.6e12 * noise(i, 9)) * wk * (i === 0 ? (new Date().getHours() + 1) / 24 : 1);
      out.push({ day: d.toISOString().slice(0, 10), rx_bytes: rx, tx_bytes: rx * 0.13 });
    }
    return out;
  }

  function events() {
    const now = Math.floor(Date.now() / 1000);
    return [
      { ts: now - 420, level: "info", source: "PPPoE", message: "padaria.bompao conectou" },
      { ts: now - 1260, level: "info", source: "PPPoE", message: "oficina.ze desconectou" },
      { ts: now - 3 * 3600, level: "aviso", source: "OLT Hioso", message: "ONU 0/6:14 com sinal fraco (-28,9 dBm)" },
      { ts: now - 26 * 3600, level: "ok", source: "Link ether1", message: "Consumo do link normalizado" },
      { ts: now - 26.4 * 3600, level: "aviso", source: "Link ether1", message: "Link acima de 90% da capacidade" },
      { ts: now - 5 * 86400 + 1500, level: "ok", source: "PPPoE", message: "Sessões voltando: 298 online" },
      { ts: now - 5 * 86400 + 1480, level: "ok", source: "Link ether1", message: "Porta do link voltou" },
      { ts: now - 5 * 86400 + 30, level: "critico", source: "PPPoE", message: "Queda em massa: 304 → 41 sessões (87%)" },
      { ts: now - 5 * 86400, level: "critico", source: "Link ether1", message: "Porta do link CAIU (sem link)" },
    ];
  }

  window.API = {
    async get(path) {
      const [p, qs] = path.split("?");
      const q = Object.fromEntries(new URLSearchParams(qs || ""));
      switch (p) {
        case "devices": return [{ id: 1, name: "RB Borda", type: "mikrotik" }, { id: 2, name: "OLT Hioso", type: "hioso" }];
        case "overview": return overview();
        case "series": return series(q.group, q.range);
        case "pppoe": return pppoe();
        case "onus": return onus;
        case "usage": return usage();
        case "events": return events();
      }
      throw new Error("rota desconhecida " + p);
    },
  };
})();
