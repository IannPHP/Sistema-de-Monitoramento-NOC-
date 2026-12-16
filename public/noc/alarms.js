// Tela de alarmes: duração ao vivo, janela de reconhecimento/comentário e atualização automática.
(function () {
  const dlg = document.getElementById("alDlg");
  const body = document.getElementById("alDlgBody");

  function dur(s) {
    s = Math.max(0, Math.floor(s));
    const d = Math.floor(s / 86400), h = Math.floor((s % 86400) / 3600), m = Math.floor((s % 3600) / 60), x = s % 60;
    if (d) return `${d}d ${h}h ${m}m`;
    if (h) return `${h}h ${m}m ${x}s`;
    return m ? `${m}m ${x}s` : `${x}s`;
  }
  function tick() {
    const now = Date.now() / 1000;
    document.querySelectorAll("td.c-dur[data-start]:not([data-end])").forEach((td) => {
      td.textContent = dur(now - Number(td.dataset.start));
    });
  }
  tick();
  setInterval(tick, 1000);

  document.addEventListener("click", (e) => {
    const open = e.target.closest("[data-open]");
    if (open) {
      const tpl = document.getElementById("al-" + open.dataset.open);
      if (!tpl) return;
      body.replaceChildren(tpl.content.cloneNode(true));
      dlg.showModal();
      const ta = body.querySelector("textarea");
      ta && ta.focus();
      return;
    }
    if (e.target.closest("[data-close]")) dlg.close();
  });
  dlg.addEventListener("click", (e) => { if (e.target === dlg) dlg.close(); });

  // recarrega a lista a cada minuto, menos com a janela aberta ou algo digitado
  setInterval(() => {
    if (!dlg.open && document.visibilityState === "visible") location.reload();
  }, 60000);
})();
