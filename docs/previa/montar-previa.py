"""Gera docs/previa/previa.html: o painel inteiro num HTML só, com dados simulados.

Uso (na raiz do projeto):  python3 docs/previa/montar-previa.py
"""
import base64, os, re

raiz = os.path.dirname(os.path.dirname(os.path.dirname(os.path.abspath(__file__))))
d = os.path.join(raiz, "public", "noc")
out = os.path.join(raiz, "docs", "previa", "previa.html")
mock = os.path.join(raiz, "docs", "previa", "mock.js")
s = open(os.path.join(raiz, "resources", "views", "dashboard.blade.php"), encoding="utf-8").read()
s = re.sub(r"\{\{ config\('noc.client_name'\) \}\}", "DW Telecom", s)
s = re.sub(r'<form method="post".*?</form>', '<span class="btn-ghost">Prévia</span>', s, flags=re.S)
s = re.sub(r'<div class="banner info" id="setup">.*?</div>', '<div class="banner info" id="setup"></div>', s, flags=re.S)
s = re.sub(r'@if \(auth\(\)->user\(\)->canManageDevices\(\)\).*?@endif', '', s, flags=re.S)
s = re.sub(r'\?v=\{\{[^}]*\}\}', '', s)
s = s.replace('href="/noc/', 'href="static/').replace('src="/noc/', 'src="static/')
def b64(p, mime): return f"data:{mime};base64," + base64.b64encode(open(f"{d}/{p}", "rb").read()).decode()
css = open(f"{d}/style.css").read().replace("url(brand/icone-branco.png)", f"url({b64('brand/icone-branco.png','image/png')})")
s = s.replace('<link rel="stylesheet" href="static/uPlot.min.css">', "<style>" + open(f"{d}/uPlot.min.css").read() + "</style>")
s = s.replace('<link rel="stylesheet" href="static/style.css">', "<style>" + css + "</style>")
s = s.replace('<link rel="icon" href="static/brand/icone-branco.png">', "")
for p, m in [("brand/codexbox-branco.png", "image/png"), ("brand/dw-telecom.jpg", "image/jpeg"), ("brand/icone-branco.png", "image/png")]:
    s = s.replace(f'src="static/{p}"', f'src="{b64(p, m)}"')
s = s.replace('<script src="static/uPlot.iife.min.js"></script>', "<script>" + open(f"{d}/uPlot.iife.min.js").read() + "</script>")
s = s.replace('<script src="static/app.js"></script>', "<script>" + open(mock).read() + "</script>\n<script>" + open(f"{d}/app.js").read() + "</script>")
s = s.replace("Modo demonstração: os números abaixo são simulados. Ao ligar a RB e a OLT, o painel passa a mostrar os dados reais.",
              "Prévia da tela com dados simulados. No sistema real, os números vêm da RB (SSH) e da OLT Hioso (Telnet).")
open(out, "w", encoding="utf-8").write(s)
print("gerado:", out)
