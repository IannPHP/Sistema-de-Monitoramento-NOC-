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
};
window.nocIcon = function (code, cls) {
  const i = window.NOC_ICONS[code];
  return i ? `<svg class="${cls || "eqico"}" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8" stroke-linecap="round" stroke-linejoin="round" aria-label="${i[0]}">${i[1]}</svg>` : "";
};
