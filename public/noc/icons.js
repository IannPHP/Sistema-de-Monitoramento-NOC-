/* Ícones dos equipamentos e portas da rede (escolhidos na Administração, mostrados antes do nome no painel).
   Os códigos precisam ser os mesmos de App\Models\Device::ICONS. */
window.NOC_ICONS = {
  roteador: ["Roteador", '<rect x="3" y="13" width="18" height="7" rx="2"/><path d="M7 13 5 6M17 13l2-7M7 16.5h.01M10.5 16.5h.01"/>'],
  wifi: ["Wi-Fi / Deco", '<path d="M2 9a15 15 0 0 1 20 0M5 12.5a10 10 0 0 1 14 0M8.5 16a5 5 0 0 1 7 0"/><circle cx="12" cy="19.5" r=".8"/>'],
  switch: ["Switch", '<rect x="2" y="8" width="20" height="8" rx="2"/><path d="M6 12h.01M9 12h.01M12 12h.01M15 12h.01M18 12h.01"/>'],
  camera: ["Câmera", '<path d="M3 7h11a2 2 0 0 1 2 2v1l5-3v10l-5-3v1a2 2 0 0 1-2 2H3a1 1 0 0 1-1-1V8a1 1 0 0 1 1-1z"/>'],
  dvr: ["DVR / NVR", '<rect x="2" y="7" width="20" height="10" rx="2"/><circle cx="7" cy="12" r="1.5"/><path d="M12 12h6"/>'],
  tv: ["TV", '<rect x="2" y="4" width="20" height="13" rx="2"/><path d="M8 21h8M12 17v4"/>'],
  computador: ["Computador", '<rect x="3" y="4" width="18" height="12" rx="2"/><path d="M12 16v4M8 20h8"/>'],
  notebook: ["Notebook", '<rect x="4" y="5" width="16" height="10" rx="1"/><path d="M2 19h20"/>'],
  celular: ["Celular", '<rect x="7" y="2" width="10" height="20" rx="2"/><path d="M11 18h2"/>'],
  servidor: ["Servidor", '<rect x="3" y="4" width="18" height="7" rx="1"/><rect x="3" y="13" width="18" height="7" rx="1"/><path d="M7 7.5h.01M7 16.5h.01"/>'],
  impressora: ["Impressora", '<path d="M6 9V3h12v6"/><rect x="3" y="9" width="18" height="8" rx="2"/><path d="M7 14h10v7H7z"/>'],
  videogame: ["Videogame", '<path d="M6 8h12a4 4 0 0 1 4 4v1a3 3 0 0 1-5.2 2H7.2A3 3 0 0 1 2 13v-1a4 4 0 0 1 4-4z"/><path d="M7 10.5v3M5.5 12h3M16 11h.01M18 13h.01"/>'],
  som: ["Caixa de som", '<rect x="6" y="2" width="12" height="20" rx="2"/><circle cx="12" cy="14" r="3"/><path d="M12 6h.01"/>'],
  lampada: ["Lâmpada / casa inteligente", '<path d="M9 18h6M10 21h4M12 3a6 6 0 0 0-3.5 10.9c.6.5 1 1.2 1 2.1h5c0-.9.4-1.6 1-2.1A6 6 0 0 0 12 3z"/>'],
  casa: ["Casa", '<path d="M3 11l9-7 9 7v9a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z"/>'],
  nuvem: ["Internet", '<path d="M7 18h10a4 4 0 0 0 .5-7.97A6 6 0 0 0 6 10a4 4 0 0 0 1 8z"/>'],
  telefone: ["Telefone", '<path d="M5 3h4l2 5-2.5 1.5a11 11 0 0 0 6 6L16 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 5a2 2 0 0 1 2-2z"/>'],
  porta: ["Porta de rede", '<rect x="4" y="5" width="16" height="14" rx="1"/><path d="M8 15v-3h2v-2h4v2h2v3z"/>'],
  starlink: ["Starlink / antena satélite", '<path d="M4 15a9 9 0 0 1 9-9l-9 9z"/><path d="M4 15l9-9M8.5 10.5l3 3"/><path d="M9 17l-2 4h8l-2-4"/><path d="M15 3a6 6 0 0 1 6 6M15 6.5a2.5 2.5 0 0 1 2.5 2.5"/>'],
  radio: ["Rádio / enlace PTP", '<rect x="8" y="3" width="8" height="12" rx="2"/><path d="M12 15v6M9 21h6M4 6a9 9 0 0 0 0 6M20 6a9 9 0 0 1 0 6"/>'],
  torre: ["Torre", '<path d="M12 3l-6 18M12 3l6 18M8.5 13h7M7.2 17h9.6M10 8.5h4"/><path d="M5 5a10 10 0 0 0 0 5M19 5a10 10 0 0 1 0 5"/>'],
  olt: ["OLT", '<rect x="2" y="6" width="20" height="12" rx="2"/><circle cx="6" cy="12" r="1.2"/><circle cx="10" cy="12" r="1.2"/><circle cx="14" cy="12" r="1.2"/><circle cx="18" cy="12" r="1.2"/><path d="M6 6V4M18 6V4"/>'],
  onu: ["ONU / ONT", '<rect x="4" y="9" width="16" height="9" rx="2"/><path d="M8 13.5h.01M11 13.5h.01M14 13.5h3M9 9 7 4M15 9l2-5"/>'],
  cto: ["Caixa de fibra (CTO)", '<rect x="5" y="4" width="14" height="16" rx="2"/><path d="M9 4v-1M15 4v-1M8 9h8M8 13h8M8 17h5"/>'],
  firewall: ["Firewall", '<rect x="3" y="4" width="18" height="16" rx="1"/><path d="M3 9h18M3 14h18M9 4v5M15 9v5M9 14v6"/>'],
  ap: ["Access point", '<ellipse cx="12" cy="15" rx="8" ry="3"/><path d="M4 15v1c0 1.7 3.6 3 8 3s8-1.3 8-3v-1M8 8a6 6 0 0 1 8 0M10 10.5a2.8 2.8 0 0 1 4 0"/>'],
  nobreak: ["Nobreak / bateria", '<rect x="3" y="7" width="16" height="10" rx="2"/><path d="M21 10v4M11 9l-2 3h4l-2 3"/>'],
  rack: ["Rack / POP (datacenter)", '<rect x="5" y="2" width="14" height="20" rx="1.5"/><path d="M5 8.5h14M5 15.5h14"/><path d="M8 5.2h.01M8 12h.01M8 18.8h.01M11 5.2h5M11 12h5M11 18.8h5"/>'],
  predio: ["Prédio / POP", '<rect x="5" y="3" width="14" height="18" rx="1"/><path d="M9 7h.01M12 7h.01M15 7h.01M9 11h.01M12 11h.01M15 11h.01M9 15h.01M15 15h.01M11 21v-4h2v4"/>'],
  satelite: ["Satélite", '<path d="M13 7l4 4-6 6-4-4z"/><path d="M14 6l2-2 4 4-2 2M8 16l-2 2-4-4 2-2M15 15a5 5 0 0 1-2 3M18 15a8 8 0 0 1-3 5"/>'],
  provedor: ["Operadora / provedor", '<path d="M12 3a9 9 0 1 0 0 18 9 9 0 0 0 0-18z"/><path d="M3 12h18M12 3c3 3.5 3 14.5 0 18M12 3c-3 3.5-3 14.5 0 18"/>'],
};
window.nocIcon = function (code, cls) {
  const i = window.NOC_ICONS[code];
  return i ? `<svg class="${cls || "eqico"}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-label="${i[0]}">${i[1]}</svg>` : "";
};
