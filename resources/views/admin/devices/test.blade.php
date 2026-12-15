<div class="test-out" id="testOut">
  <h2 style="font-size:14px;margin:14px 0 6px" id="testTitle"></h2>
  <div id="testMsg"></div>
  <table id="testRows"></table>
  <div id="testTable"></div>
  <details id="testRawBox"><summary>Resposta completa do equipamento</summary><pre id="testRaw"></pre></details>
</div>
@push('scripts')
<script>
{
  const esc = (s) => String(s ?? "").replace(/[&<>"']/g, (c) => ({ "&": "&amp;", "<": "&lt;", ">": "&gt;", '"': "&quot;", "'": "&#39;" }[c]));
  const token = @json(csrf_token());
  const $ = (id) => document.getElementById(id);
  document.querySelectorAll("[data-test]").forEach((b) => b.addEventListener("click", async () => {
    const out = $("testOut");
    out.classList.add("show");
    $("testTitle").textContent = "Testando " + b.dataset.name + "…";
    $("testMsg").innerHTML = '<span class="muted">Conectando, pode levar até 30 segundos.</span>';
    $("testRows").innerHTML = ""; $("testTable").innerHTML = ""; $("testRaw").textContent = ""; $("testRawBox").style.display = "none";
    out.scrollIntoView({ behavior: "smooth", block: "nearest" });
    b.disabled = true;
    try {
      const r = await fetch(b.dataset.test, { method: "POST", headers: { "X-CSRF-TOKEN": token, Accept: "application/json" } });
      const j = await r.json();
      if (!r.ok) throw new Error(j.message || ("HTTP " + r.status));
      $("testTitle").textContent = "Teste de " + b.dataset.name;
      $("testMsg").innerHTML = `<span class="st ${j.ok ? "ok" : "bad"}">${esc(j.message)}</span>`;
      $("testRows").innerHTML = (j.rows || []).map(([k, v]) => `<tr><td class="muted">${esc(k)}</td><td>${esc(v)}</td></tr>`).join("");
      if (j.table && j.table.rows.length) {
        $("testTable").innerHTML = `<h3 style="font-size:13px;margin:12px 0 0" class="muted">${esc(j.table.title)}</h3><table><thead><tr>${j.table.head.map((h) => `<th>${esc(h)}</th>`).join("")}</tr></thead><tbody>${j.table.rows.map((row) => `<tr>${row.map((c) => `<td>${esc(c)}</td>`).join("")}</tr>`).join("")}</tbody></table>`;
      }
      if (j.raw) { $("testRaw").textContent = j.raw; $("testRawBox").style.display = ""; }
    } catch (e) {
      $("testMsg").innerHTML = `<span class="st bad">Erro: ${esc(e.message)}</span>`;
    } finally { b.disabled = false; }
  }));
  document.querySelectorAll("form[data-confirm]").forEach((f) => f.addEventListener("submit", (e) => {
    if (!window.confirm(f.dataset.confirm)) e.preventDefault();
  }));
}
</script>
@endpush
