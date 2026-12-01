#!/usr/bin/env python3
"""
Monta o manual HTML do Customer 360 (um único arquivo, com as imagens embutidas), no mesmo modelo dos manuais da
Gestão de Demandas, VMO e Gestão de Eventos.

  python3 tools/build_manual.py [pasta-de-saída]

Lê as seções de docs/manual/parts/*.html (a primeira linha de cada arquivo é  <!--id|Título da seção-->) e as capturas de
docs/manual-img/. Grava docs/Manual-Customer360.html e uma cópia em <pasta-de-saída>/Customer360.html (padrão: a mesa).
Marcadores no conteúdo:  [[img:arquivo|Legenda]]  insere uma figura;  [[flow]]  o fluxo ponta a ponta.
"""
import base64
import glob
import html
import os
import re
import sys

ROOT = os.path.dirname(os.path.dirname(os.path.abspath(__file__)))
IMG = os.path.join(ROOT, 'docs', 'manual-img')
PARTS = os.path.join(ROOT, 'docs', 'manual', 'parts')
OUT = os.path.join(ROOT, 'docs', 'Manual-Customer360.html')
DESK = sys.argv[1] if len(sys.argv) > 1 else os.path.expanduser('~/Desktop')
VERSION = '0.3.0'

CSS = """
:root{--bg:#f6f8fb;--card:#fff;--ink:#0f172a;--muted:#64748b;--line:#e2e8f0;--brand:#2563eb;--navy:#0f172a}
*{box-sizing:border-box}html{scroll-behavior:smooth}
body{margin:0;font:15.5px/1.6 -apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif;color:var(--ink);background:var(--bg)}
header.top{background:linear-gradient(135deg,#0f172a,#1e3a8a);color:#fff;padding:2.4rem 1.5rem 2rem}
header.top .in{max-width:1180px;margin:0 auto;display:flex;align-items:center;gap:2rem;flex-wrap:wrap}
header.top .logo{height:112px;width:auto;flex:none}
header.top .txt{flex:1;min-width:280px}
footer .flogo{height:46px;width:auto;display:block;margin:0 0 .6rem;opacity:.85}
header.top small{letter-spacing:.12em;text-transform:uppercase;opacity:.7;font-weight:600}
header.top h1{margin:.3rem 0 .4rem;font-size:2.1rem;line-height:1.15}
header.top p{margin:0;opacity:.85;max-width:70ch}
.wrap{max-width:1180px;margin:0 auto;display:grid;grid-template-columns:250px minmax(0,1fr);gap:2rem;padding:1.5rem}
nav.toc{position:sticky;top:1rem;align-self:start;max-height:calc(100vh - 2rem);overflow:auto;font-size:.88rem;border-right:1px solid var(--line);padding-right:1rem}
nav.toc b{display:block;text-transform:uppercase;letter-spacing:.08em;font-size:.72rem;color:var(--muted);margin-bottom:.5rem}
nav.toc a{display:block;padding:.28rem .5rem;border-radius:.4rem;color:var(--ink);text-decoration:none}
nav.toc a:hover{background:#e8eefc;color:var(--brand)}
nav.toc a.sub{padding-left:1.2rem;color:var(--muted);font-size:.82rem}
main{min-width:0}
section{background:var(--card);border:1px solid var(--line);border-radius:14px;padding:1.6rem 1.8rem;margin-bottom:1.4rem;box-shadow:0 1px 2px rgba(15,23,42,.04)}
h2{margin:.1rem 0 1rem;font-size:1.5rem;padding-bottom:.5rem;border-bottom:3px solid var(--brand);display:inline-block}
h3{margin:1.6rem 0 .6rem;font-size:1.12rem;color:var(--navy)}
h4{margin:1.3rem 0 .5rem;font-size:1rem;color:var(--navy);display:flex;align-items:center;gap:.5rem;flex-wrap:wrap}
p{margin:.5rem 0 .8rem}
table{width:100%;border-collapse:collapse;margin:.7rem 0 1.1rem;font-size:.93rem}
th{background:var(--navy);color:#fff;text-align:left;padding:.55rem .7rem;font-weight:600}
td{padding:.55rem .7rem;border-bottom:1px solid var(--line);vertical-align:top}
tbody tr:nth-child(even) td{background:#f8fafc}
code{background:#eef2f7;padding:.1rem .35rem;border-radius:.3rem;font-size:.88em}
pre{background:#0f172a;color:#e2e8f0;padding:1rem 1.2rem;border-radius:10px;overflow:auto;font-size:.85rem;line-height:1.5}
kbd{background:#fff;border:1px solid #cbd5e1;border-bottom-width:2px;border-radius:.3rem;padding:.05rem .4rem;font-size:.85em}
.muted{color:var(--muted)}.g{color:#16a34a;font-weight:700}.r{color:#dc2626;font-weight:700}.b{color:#2563eb;font-weight:700}
.dot{display:inline-block;width:11px;height:11px;border-radius:3px;margin-right:.45rem;vertical-align:-1px}
.pill{font-size:.7rem;font-weight:600;background:#e0e7ff;color:#3730a3;border-radius:999px;padding:.1rem .6rem}
.note,.tip,.warn{border-radius:10px;padding:.8rem 1rem;margin:.9rem 0;border-left:4px solid}
.note{background:#eff6ff;border-color:#3b82f6}.tip{background:#ecfdf5;border-color:#10b981}.warn{background:#fffbeb;border-color:#f59e0b}
figure{margin:1rem 0 1.4rem}
figure img{display:block;width:100%;max-width:880px;border-radius:10px;border:1px solid #1e293b;box-shadow:0 8px 24px rgba(15,23,42,.18)}
figure.diagram svg{display:block;width:100%;height:auto;border-radius:12px;border:1px solid var(--line);box-shadow:0 8px 24px rgba(15,23,42,.10)}
figcaption{font-size:.84rem;color:var(--muted);margin-top:.45rem}
.cols{display:grid;grid-template-columns:repeat(auto-fit,minmax(210px,1fr));gap:.9rem;margin:1rem 0}
.cols .card{background:#f8fafc;border:1px solid var(--line);border-radius:12px;padding:.8rem 1rem}
.cols .card h4{margin:.1rem 0 .3rem}
.cols2{display:grid;grid-template-columns:repeat(auto-fit,minmax(340px,1fr));gap:1rem}
.cols2 figure img{max-width:100%}
.flow{display:flex;flex-wrap:wrap;gap:.5rem;align-items:center;margin:1rem 0}
.flow span{background:color-mix(in srgb,var(--c) 18%,#fff);border:1px solid var(--c);color:var(--ink);border-radius:999px;padding:.25rem .9rem;font-weight:600;font-size:.85rem}
.flow i{font-style:normal;color:var(--muted)}
.steps{counter-reset:s;list-style:none;padding:0;margin:1rem 0}
.steps>li{counter-increment:s;position:relative;padding:.7rem 1rem .7rem 3.2rem;margin:.5rem 0;background:#f8fafc;border:1px solid var(--line);border-radius:12px}
.steps>li::before{content:counter(s);position:absolute;left:.9rem;top:.7rem;width:1.7rem;height:1.7rem;border-radius:50%;background:var(--brand);color:#fff;font-weight:700;display:flex;align-items:center;justify-content:center;font-size:.85rem}
footer{max-width:1180px;margin:0 auto;padding:1rem 1.5rem 3rem;color:var(--muted);font-size:.85rem}
@media (max-width:900px){.wrap{grid-template-columns:1fr}nav.toc{position:static;max-height:none;border-right:0;border-bottom:1px solid var(--line);padding-bottom:1rem}}
@media print{body{background:#fff;font-size:11pt}nav.toc{display:none}.wrap{display:block;padding:0}section{box-shadow:none;break-inside:auto}figure,table,pre{break-inside:avoid}header.top{background:#0f172a!important;-webkit-print-color-adjust:exact;print-color-adjust:exact}}
"""

FLOW = [('Venda ganha no CRM', '#3b82f6'), ('Conta e contrato', '#6366f1'), ('Itens / SKU e receita', '#8b5cf6'), ('Health Score (CSAT + SLA)', '#f59e0b'),
        ('Renovação D-90 · D-60 · D-30', '#ef4444'), ('Renovou ou perdeu', '#22c55e'), ('Relatório executivo', '#0ea5e9')]


def b64(path, mime):
    with open(path, 'rb') as fh:
        return f'data:{mime};base64,' + base64.b64encode(fh.read()).decode()


def encode(name):
    for ext, mime in (('jpg', 'jpeg'), ('png', 'png')):
        path = os.path.join(IMG, f'{name}.{ext}')
        if os.path.isfile(path):
            return b64(path, f'image/{mime}')
    raise SystemExit(f'imagem não encontrada: {name}')


def figures(body):
    flow = '<div class="flow">' + '<i>→</i>'.join(f'<span style="--c:{c}">{html.escape(t)}</span>' for t, c in FLOW) + '</div>'
    body = body.replace('[[flow]]', flow)
    body = re.sub(r'\[\[svg:(\w+)\|([^\]]+)\]\]', lambda m: '<figure class="diagram">' + open(os.path.join(ROOT, 'docs', 'manual', 'svg', m.group(1) + '.svg'), encoding='utf-8').read()
                  + '<figcaption>' + html.escape(m.group(2)) + '</figcaption></figure>', body)

    def repl(m):
        name, caption = m.group(1), m.group(2)
        return f'<figure><img src="{encode(name)}" alt="{html.escape(caption)}" loading="lazy"><figcaption>{html.escape(caption)}</figcaption></figure>'
    return re.sub(r'\[\[img:([\w-]+)\|([^\]]+)\]\]', repl, body)


def build():
    toc, out = [], []
    for path in sorted(glob.glob(os.path.join(PARTS, '*.html'))):
        raw = open(path, encoding='utf-8').read()
        m = re.match(r'<!--([\w-]+)\|([^>]+?)-->\s*', raw)
        if not m:
            raise SystemExit(f'{path}: falta a primeira linha <!--id|Título-->')
        sid, title, body = m.group(1), m.group(2), raw[m.end():]
        toc.append(f'<a href="#{sid}">{html.escape(title)}</a>')
        for given, h in re.findall(r'<h3(?: id="([^"]*)")?>(\d+\.\d+ [^<]+)</h3>', body):
            hid = given or (sid + '-' + re.sub(r'[^0-9.]', '', h.split(' ')[0]).replace('.', '-'))
            if not given:
                body = body.replace(f'<h3>{h}</h3>', f'<h3 id="{hid}">{h}</h3>', 1)
            toc.append(f'<a class="sub" href="#{hid}">{html.escape(h)}</a>')
        out.append(f'<section id="{sid}"><h2>{html.escape(title)}</h2>{figures(body)}</section>')
    page = f"""<!doctype html>
<html lang="pt-BR"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">
<title>Manual — Customer 360 (Customer Success)</title><style>{CSS}</style></head><body>
<header class="top"><div class="in"><img class="logo" src="{b64(os.path.join(ROOT, 'docs', 'brand', 'oak-logo-branco.png'), 'image/png')}" alt="Oakmont Group"><div class="txt"><small>Oakmont Group · Customer Success · GLPI 11 e 12</small><h1>Manual do Customer 360</h1>
<p>Como usar o plugin de ponta a ponta: contas, contratos, itens e receita, Health Score, renovações, painel executivo e relatório em PDF — e onde cada dado aparece no CRM, na Satisfação (CSAT), nos Avisos, no GLPI e no VMO. Cada tela, cada campo, cada regra. Versão do plugin {VERSION}.</p></div></div></header>
<div class="wrap"><nav class="toc"><b>Conteúdo</b>{''.join(toc)}</nav><main>{''.join(out)}</main></div>
<footer><img class="flogo" src="{b64(os.path.join(ROOT, 'docs', 'brand', 'oak-logo-preto.png'), 'image/png')}" alt="Oakmont Group">Manual gerado por tools/build_manual.py · telas capturadas no GLPI 12 do laboratório com dados de demonstração (clientes fictícios "[Demo]").</footer></body></html>"""
    with open(OUT, 'w', encoding='utf-8') as fh:
        fh.write(page)
    desk = os.path.join(DESK, 'Customer360.html')
    with open(desk, 'w', encoding='utf-8') as fh:
        fh.write(page)
    print(f'ok: {OUT} ({len(page) // 1024} KB) e {desk}')


if __name__ == '__main__':
    build()
