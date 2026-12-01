# Customer 360 (plugin GLPI 11 e 12)

Visão única do cliente para Customer Success: **conta → contratos → itens/SKU → receita**, renovações (LAER),
Health Score da carteira e priorização por impacto financeiro × risco. Baseado na *Especificação Funcional Customer 360*,
no deck *Customer Success na Oakmont* e na planilha *Health Score da Carteira*.

Pasta no GLPI: `plugins/customer360` · namespace `GlpiPlugin\Customer360` · tabelas `glpi_plugin_customer360_*` · direito `plugin_customer360`.

## O que faz (v0.3.0)

| Tela | Para quê |
|---|---|
| Painel executivo | botão **Relatório executivo (PDF)** (A4, capa + 8 seções, logotipo da OAK em todas as páginas; exige o direito financeiro); ARR, ATR na janela, % ATR em risco, % receita no vermelho, GRR/NRR, CSAT da carteira, matriz P1–P4 |
| Contas | carteira com classe ABC, CSM, Health Score, ARR e próximo vencimento; grupo econômico |
| Conta (360°) | dados, Health Score, contratos, CSAT/NPS, chamados/SLA, oportunidades do CRM, plano de ação |
| Contratos | cabeçalho + itens/SKU + histórico; liga ao contrato nativo do GLPI; abre a renovação |
| Renovações | pipeline D-90 Mapear / D-60 Propor / D-30 Fechar; “Renovou” cria o novo contrato; “Perdeu” exige o motivo e alimenta o Churn |
| Churn | perdas na renovação, cancelamentos e reduções com motivo padronizado; churn de receita e de clientes, contas perdidas, win-back; **clientes em possível churn** (sinais de risco) no meio da tela e no painel |
| Importar | CSV do RM (idempotente pelo ID do RM) e da carteira; fila de exceções (contrato sem cliente válido) |
| Configurações | pesos, faixas, janelas, integrações; botão para executar a rotina diária |

## Integrações

- **Catálogo de SKUs** (plugin `skus`, opcional): o item de contrato escolhe o SKU do cadastro-mestre (confere status, preenche descrição/unidade, selo na linha), o gatilho de renovação vem do SKU, a descontinuação cria o plano de migração e o painel mostra a cobertura de itens com SKU válido.

- **CRM** (plugin `crm`): venda ganha vira conta + contrato; a renovação vira oportunidade no funil; chave = CNPJ (ou nome).
- **Satisfação** (plugin `satisfacao`): lê as pesquisas por **entidade do GLPI** (CSAT médio, % satisfeitos, NPS, comentários) e alimenta a nota de Satisfação.
- **Chamados do GLPI**: SLA cumprido e backlog por entidade alimentam a nota de Entrega e SLA.
- **Avisos** (plugin `avisos`, origem `customer360`): vencimentos (180/120/90/60/30), aviso prévio, contrato vencido, renovação sem plano, conta no vermelho, CSAT baixo, renovação ganha no CRM.
  O plugin Avisos precisa ter `customer360` em `Canal::SOURCES` para aparecer com nome e ícone próprios.
- **RM (ERP)**: ainda sem integração; entra por CSV. Cada registro guarda `source` e `origin_id`, então trocar o CSV por API/consulta não muda telas nem regras.

## Health Score

Seis notas de 1 a 5 com pesos (25/20/20/15/10/10). **Score = (média ponderada − 1) ÷ 4 × 100.** Verde ≥ 70, Amarelo ≥ 50, Vermelho abaixo.
“Alerta crítico” força Vermelho. Entrega e SLA e Satisfação podem vir sozinhas dos dados do GLPI; a nota digitada pelo CSM sempre vence.
Alto impacto = receita anual ≥ R$ 300 mil; alto risco = Amarelo ou Vermelho (todos ajustáveis).

## Instalação e testes

```bash
# copiar para plugins/customer360, chown www-data e:
sudo -u www-data php bin/console plugin:install customer360
sudo -u www-data php bin/console plugin:activate customer360

sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/smoke.php        # 54 verificações (cria e remove dados [Teste C360])
sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/seed_demo.php    # dados "[Demo]" (--reset remove)
sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/render.php --only=painel   # renderiza as telas por CLI
```

## Permissões

Aba **Customer 360** em Administração → Perfis: Ler, Criar, Atualizar, Excluir e **Ver valores financeiros** (sem ele, receita e valores aparecem ocultos).
Na instalação, o administrador recebe tudo e os demais perfis só leitura.

## Fora do MVP

Integração direta com o RM, adoção/utilização por fabricante, QBR/EBR agendados com pauta, cobertura por TAM, painel por CSM, restrição de visibilidade por carteira.
