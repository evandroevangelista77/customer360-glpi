<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Churn;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Crm;
use GlpiPlugin\Customer360\Csat;
use GlpiPlugin\Customer360\Drawer;
use GlpiPlugin\Customer360\Health;
use GlpiPlugin\Customer360\Importer;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Renewal;
use GlpiPlugin\Customer360\Settings;
use GlpiPlugin\Customer360\Ui;

Menu::guard();
Menu::header('Painel executivo', 'painel');
global $DB;

$all = Account::portfolio();
$live = array_filter($all, fn ($a) => $a['status'] !== 'inativo');
usort($live, fn ($x, $y) => $y['arr'] <=> $x['arr']);
$total = count($live);
$arrTotal = array_sum(array_column($live, 'arr'));
$classified = count(array_filter($live, fn ($a) => $a['abc'] !== ''));
$scored = count(array_filter($live, fn ($a) => $a['hstatus'] !== 'sem'));
$window = Settings::int('window_days');
$today = date('Y-m-d');
$limit = date('Y-m-d', strtotime("+$window days"));
$stColor = fn (string $s) => Health::STATUSES[$s][1];

/** Item de conta para as gavetas. */
$accItem = function (array $a) use ($stColor): array {
    $cls = $a['abc'] !== '' ? Account::CLASSES[$a['abc']][0] : 'sem classe';
    return [$a['name'], $cls . ' · CSM ' . Ui::userName((int) $a['users_id_csm']),
        Ui::money($a['arr'], true) . '<div>' . Ui::badge(Health::STATUSES[$a['hstatus']][0] . ($a['score'] !== null ? ' · ' . number_format((float) $a['score'], 0) : ''), $stColor($a['hstatus'])) . '</div>',
        Account::url((int) $a['id']), $stColor($a['hstatus'])];
};
$accList = fn (array $rows, string $lead, string $label = 'Contas') => Drawer::list(array_map($accItem, array_values($rows)), $lead, $label, (string) count($rows), 'Nenhuma conta nesta condição.');

// contratos na janela de renovação
$statusOf = array_column($all, 'hstatus', 'id');
$nameOf = array_column($all, 'name', 'id');
$atr = $atrRisk = 0.0;
$winRows = $riskRows = $expiredRows = [];
$expired = 0;
foreach ($DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['status' => 'ativo', ['NOT' => ['date_end' => null]]], 'ORDER' => 'date_end']) as $c) {
    $hs = $statusOf[$c['plugin_customer360_accounts_id']] ?? 'sem';
    $item = [$nameOf[$c['plugin_customer360_accounts_id']] ?? '—', $c['number'] . ' · vence em ' . Ui::date($c['date_end']) . ' (' . Contract::daysLeft($c) . ' d)', Ui::money($c['value_annual'], true) . '<div>' . Ui::badge(Health::STATUSES[$hs][0], $stColor($hs)) . '</div>',
        Contract::url((int) $c['id']), $stColor($hs)];
    if ($c['date_end'] < $today) {
        $expired++;
        $expiredRows[] = $item;
    } elseif ($c['date_end'] <= $limit) {
        $atr += (float) $c['value_annual'];
        $winRows[] = $item;
        if (in_array($hs, ['amarelo', 'vermelho'], true)) {
            $atrRisk += (float) $c['value_annual'];
            $riskRows[] = $item;
        }
    }
}
$byStatus = [];
foreach (array_keys(Health::STATUSES) as $s) {
    $byStatus[$s] = [];
}
$byQuadrant = ['P1' => [], 'P2' => [], 'P3' => [], 'P4' => []];
$byClass = [];
foreach ($live as $a) {
    $byStatus[$a['hstatus']][] = $a;
    if ($a['hstatus'] !== 'sem') {
        $byQuadrant[$a['quadrant']][] = $a;
    }
    $byClass[$a['abc'] !== '' ? $a['abc'] : '-'][] = $a;
}
$redArr = array_sum(array_column($byStatus['vermelho'], 'arr'));
$redPct = $arrTotal > 0 ? 100 * $redArr / $arrTotal : 0;
$rates = Renewal::rates(12);
$churn = Churn::metrics(365);

// CSAT da carteira: média das médias das contas com respostas suficientes
$csatSum = 0.0;
$csatRows = [];
if (Csat::available()) {
    foreach ($live as $a) {
        $s = Csat::summary(Account::entityIds($a), Settings::int('csat_days'));
        if ($s['avg'] !== null && $s['responses'] >= Settings::int('csat_min')) {
            $csatSum += $s['avg'];
            $col = $s['avg'] >= 4 ? '#22c55e' : ($s['avg'] >= 3 ? '#f59e0b' : '#ef4444');
            $csatRows[] = [$a['name'], $s['responses'] . ' resposta(s)' . ($s['nps'] !== null ? ' · NPS ' . $s['nps'] : ''), '<b>' . number_format($s['avg'], 2, ',', '') . '</b> / 5', Account::url((int) $a['id']), $col];
        }
    }
    usort($csatRows, fn ($x, $y) => strcmp($x[2], $y[2]));
}
$csatN = count($csatRows);
$pending = Crm::wonPending();
$exc = count(Importer::exceptions());

// renovações fechadas (para GRR, NRR e taxa)
$closed = iterator_to_array($DB->request(['FROM' => Renewal::getTable(), 'WHERE' => ['stage' => ['renovado', 'perdido'], ['closed_at' => ['>=', date('Y-m-d', strtotime('-12 months'))]]], 'ORDER' => 'closed_at DESC']), false);
$closedItems = array_map(fn ($r) => [$nameOf[$r['plugin_customer360_accounts_id']] ?? '—', ($r['stage'] === 'renovado' ? 'Renovado' : 'Perdido') . ' em ' . Ui::date($r['closed_at']) . ($r['reason'] ? ' · ' . $r['reason'] : ''),
    'ATR ' . Ui::money($r['atr'], true) . '<div>renovado ' . Ui::money($r['renewed_value'], true) . '</div>', Account::url((int) $r['plugin_customer360_accounts_id']), $r['stage'] === 'renovado' ? '#22c55e' : '#64748b'], $closed);

// ---------------------------------------------------------------- gavetas
$contasUrl = Menu::url('/front/contas.php');
Drawer::add('contas', 'Contas ativas', 'ti-building-community', '#3b82f6', $accList($live, 'Carteira em acompanhamento, da maior para a menor receita.')
    . Drawer::actions([['Abrir lista de contas', $contasUrl, 'ti-arrow-right', 'btn-primary']]));
Drawer::add('arr', 'Receita recorrente (ARR)', 'ti-coin', '#3b82f6', $accList(array_filter($live, fn ($a) => $a['arr'] > 0), 'Soma dos contratos ativos de cada conta.', 'ARR total')
    . "<div class='text-secondary small mt-2'>Total: " . Ui::money($arrTotal) . ' · MRR ' . strip_tags(Ui::money($arrTotal / 12)) . '</div>');
$semImpl = array_filter($live, fn ($a) => $a['abc'] === '' || $a['hstatus'] === 'sem');
Drawer::add('impl', 'Implantação', 'ti-list-check', '#06b6d4', $accList($semImpl, 'Contas que ainda faltam classificar (ABC) ou avaliar (Health Score). Meta do plano de 90 dias: 100% classificadas e avaliadas.', 'Pendentes'));
Drawer::add('atr', 'ATR em ' . $window . ' dias', 'ti-calendar-time', '#f59e0b', Drawer::list($winRows, 'Contratos ativos que vencem na janela: é a receita disponível para renovar.', 'ATR', Ui::money($atr, true), 'Nenhum contrato vence na janela.')
    . ($expired ? Drawer::section('Vencidos e ainda ativos (' . $expired . ')') . Drawer::list($expiredRows) : ''));
Drawer::add('atrrisk', 'ATR em risco', 'ti-alert-triangle', '#ef4444', Drawer::list($riskRows, 'Contratos na janela cuja conta está Amarela ou Vermelha: renovar exige plano de mitigação.', 'ATR em risco', Ui::money($atrRisk, true), 'Nenhum contrato em risco.'));
Drawer::add('vermelho', 'Receita no vermelho', 'ti-flame', '#ef4444', $accList($byStatus['vermelho'], 'Contas com Health Score Vermelho (ou alerta crítico): 100% devem estar sob gestão intensiva.', 'Receita no vermelho')
    . "<div class='text-secondary small mt-2'>" . Ui::money($redArr) . ' de ' . Ui::money($arrTotal) . '</div>');
foreach (['grr' => ['GRR (12 meses)', 'GRR = valor retido ÷ ATR. Considera só a receita original renovada (expansão não conta).'], 'nrr' => ['NRR (12 meses)', 'NRR = valor renovado ÷ ATR, já com expansão e contração.'],
    'rate' => ['Taxa de renovação', 'Renovadas ÷ (renovadas + perdidas).']] as $k => [$t, $lead]) {
    Drawer::add($k, $t, 'ti-refresh', '#0ea5e9', Drawer::list($closedItems, $lead, 'Renovações fechadas', (string) count($closedItems), 'Nenhuma renovação fechada nos últimos 12 meses.'));
}
$skuCov = GlpiPlugin\Customer360\SkuLink::coverage(60);
if ($skuCov['available']) {
    Drawer::add('skus', 'Itens sem SKU do catálogo', 'ti-barcode', '#f59e0b', Drawer::list(array_map(fn ($i) => [($i['solution'] ?: $i['sku'] ?: 'item sem descrição'), $i['account'] . ' · contrato ' . $i['number'] . ($i['sku'] ? ' · código ' . $i['sku'] : ''), Ui::money($i['value']), Contract::url((int) $i['cid']), '#f59e0b'], $skuCov['invalid']),
        'Itens cujo código não está no Catálogo de SKUs (nem no de-para). Mapeie em Catálogo de SKUs → Importar ou escolha o SKU no item.', 'Itens sem SKU válido', (string) ($skuCov['total'] - $skuCov['valid']), 'Todos os itens têm SKU do catálogo.'));
}
Drawer::add('csat', 'CSAT da carteira', 'ti-mood-smile', '#8b5cf6', Drawer::list($csatRows, 'Média de satisfação (1 a 5) das contas com respostas suficientes, da pior para a melhor.', 'Contas com CSAT', (string) $csatN,
    Csat::available() ? 'Nenhuma conta tem respostas suficientes ainda.' : 'O plugin Satisfação não está instalado.'));
foreach (Health::QUADRANTS as $q => [$label, $hint, $color]) {
    $rows = $byQuadrant[$q];
    Drawer::add('q-' . $q, $label, 'ti-target-arrow', $color, $accList($rows, $hint, 'Contas') . "<div class='text-secondary small mt-2'>ARR: " . Ui::money(array_sum(array_column($rows, 'arr'))) . '</div>');
}
foreach (Health::STATUSES as $k => [$label, $color]) {
    Drawer::add('s-' . $k, 'Health Score: ' . $label, 'ti-heartbeat', $color, $accList($byStatus[$k], $k === 'sem' ? 'Contas sem as seis notas: avalie para entrarem na matriz.' : 'Contas com status ' . $label . '.'));
}
foreach (Account::CLASSES + ['-' => ['Sem classe', '']] as $k => [$label, $cov]) {
    Drawer::add('c-' . $k, 'Classe: ' . $label, 'ti-layers-intersect', '#6366f1', $accList($byClass[$k] ?? [], $cov !== '' ? 'Cobertura: ' . $cov . '.' : 'Defina a classe ABC na conta.'));
}

$churnItems = array_map(fn ($e) => [$e['account']['name'], Churn::KINDS[$e['kind']][0] . ' · ' . Churn::reasonLabel($e['reason']) . ' · ' . Ui::date($e['event_date']), Ui::money($e['value_lost'], true), Account::url((int) $e['plugin_customer360_accounts_id']), Churn::KINDS[$e['kind']][1]], array_slice($churn['events'], 0, 15));
Drawer::add('churn-r', 'Churn de receita (12 meses)', 'ti-trending-down', '#ef4444', Drawer::lead('(Receita perdida + reduções) ÷ ARR no início do período. Detalhes, motivos e filtros na tela Churn.')
    . Drawer::item('Receita perdida', 'perdas na renovação e cancelamentos', Ui::money($churn['lost']), '', '#ef4444') . Drawer::item('Reduções (downsell)', '', Ui::money($churn['reduction']), '', '#f59e0b')
    . Drawer::section('Últimos eventos') . Drawer::list($churnItems, '', 'Eventos no período', (string) count($churn['events']), 'Nenhum churn registrado nos últimos 12 meses.') . Drawer::actions([['Abrir Churn', Churn::url(), 'ti-door-exit', 'btn-primary']]));
$lostAcc = Churn::lostAccounts();
$risk = Churn::atRisk();
Drawer::add('churn-risk', 'Clientes em possível churn', 'ti-alert-triangle', '#f97316', Drawer::lead('Contas ativas com sinais de risco agora (Health Score Vermelho, contrato vencido ainda ativo, CSAT baixo, chamados vencidos, renovação próxima com saúde ruim ou sem plano).')
    . Drawer::list(array_map(fn ($r) => [$r['account']['name'], implode(' · ', array_map(fn ($k) => Churn::SIGNALS[$k][0], array_keys($r['why']))), Ui::money($r['account']['arr'], true) . '<div>' . Ui::badge(Churn::LEVELS[$r['level']][0], Churn::LEVELS[$r['level']][1]) . '</div>', Account::url((int) $r['account']['id']), Churn::LEVELS[$r['level']][1]], $risk),
        '', 'Contas em risco', (string) count($risk), 'Nenhuma conta com sinais de churn agora.') . Drawer::actions([['Abrir Churn', Churn::url(), 'ti-door-exit', 'btn-primary']]));
Drawer::add('churn-c', 'Churn de clientes (12 meses)', 'ti-user-minus', '#ef4444', Drawer::lead('Contas perdidas ÷ contas ativas no início do período.')
    . Drawer::list(array_map(fn ($l) => [$l['account']['name'], Churn::reasonLabel($l['last']['reason']) . ' · ' . Ui::date($l['last']['event_date']), Ui::money($l['lost'], true), Account::url((int) $l['account']['id']), '#ef4444'], $lostAcc), '', 'Contas perdidas', (string) count($lostAcc), 'Nenhuma conta perdida.')
    . Drawer::actions([['Abrir Churn', Churn::url(), 'ti-door-exit', 'btn-primary']]));

// ---------------------------------------------------------------- tela
echo "<div class='c360-dash'>";
echo Ui::title('Painel executivo', 'Retenção, aderência, experiência e renovação da carteira. Clique em um cartão para ver as contas e contratos por trás do número.',
    (Account::canFin() ? Ui::button('Relatório executivo (PDF)', Menu::url('/front/relatorio.php'), 'ti-file-type-pdf', 'btn-primary') : '')
    . Ui::button('Contas', $contasUrl, 'ti-building-community', 'btn-outline-secondary') . Ui::button('Renovações', Menu::url('/front/renovacoes.php'), 'ti-refresh', 'btn-outline-secondary'));

if (($pending || $exc) && Account::canUpdate()) {
    echo "<div class='alert alert-warning'><div>";
    if ($pending) {
        echo '<b>' . count($pending) . '</b> venda(s) ganha(s) no CRM ainda sem contrato. <a href="' . Ui::e($contasUrl) . '">Criar contas e contratos</a>. ';
    }
    if ($exc) {
        echo '<b>' . $exc . '</b> linha(s) na fila de exceções da importação. <a href="' . Ui::e(Menu::url('/front/importar.php')) . '">Resolver</a>.';
    }
    echo '</div></div>';
}

echo "<div class='c360-kpis'>";
echo Ui::kpi('Contas ativas', (string) $total, 'carteira em acompanhamento', '#3b82f6', 'contas');
echo Ui::kpi('Receita recorrente (ARR)', Ui::money($arrTotal, true), 'contratos ativos', '#3b82f6', 'arr');
echo Ui::kpi('Implantação', $total ? round(100 * $scored / $total) . '%' : '—', $scored . ' de ' . $total . ' com Health Score · ' . $classified . ' classificadas ABC', '#06b6d4', 'impl');
echo Ui::kpi('ATR em ' . $window . ' dias', Ui::money($atr, true), $atr > 0 || $winRows ? count($winRows) . ' contrato(s) a renovar' . ($expired ? ' · ' . $expired . ' vencido(s)' : '') : 'nenhum contrato na janela', '#f59e0b', 'atr');
echo Ui::kpi('ATR em risco', $atr > 0 ? round(100 * $atrRisk / $atr) . '%' : '—', Account::canFin() ? 'R$ ' . number_format($atrRisk, 0, ',', '.') . ' em contas amarelas/vermelhas' : 'contas amarelas/vermelhas', '#ef4444', 'atrrisk');
echo Ui::kpi('Receita no vermelho', $arrTotal > 0 ? round($redPct, 1) . '%' : '—', 'KPI Risco: % da receita em clientes vermelhos', '#ef4444', 'vermelho');
echo Ui::kpi('GRR (12 meses)', $rates['grr'] !== null ? $rates['grr'] . '%' : '—', 'retenção da receita das renovações fechadas', '#0ea5e9', 'grr');
echo Ui::kpi('NRR (12 meses)', $rates['nrr'] !== null ? $rates['nrr'] . '%' : '—', 'receita renovada ÷ ATR (inclui expansão)', '#0ea5e9', 'nrr');
echo Ui::kpi('Taxa de renovação', $rates['rate'] !== null ? $rates['rate'] . '%' : '—', $rates['won'] . ' renovadas · ' . $rates['lost'] . ' perdidas', '#22c55e', 'rate');
echo Ui::kpi('Churn de receita (12 meses)', $churn['revenue_churn'] !== null ? $churn['revenue_churn'] . '%' : '—', Account::canFin() ? 'R$ ' . number_format($churn['lost'] + $churn['reduction'], 0, ',', '.') . ' perdidos ou reduzidos' : 'perdas e reduções ÷ ARR inicial', '#ef4444', 'churn-r');
echo Ui::kpi('Em possível churn', (string) count($risk), count(array_filter($risk, fn ($r) => $r['level'] === 'alto')) . ' com risco alto · sinais agora', '#f97316', 'churn-risk');
echo Ui::kpi('Churn de clientes (12 meses)', $churn['logo_churn'] !== null ? $churn['logo_churn'] . '%' : '—', $churn['logos_lost'] . ' conta(s) perdida(s)', '#ef4444', 'churn-c');
echo Ui::kpi('CSAT da carteira', $csatN ? number_format($csatSum / $csatN, 2, ',', '') : '—', Csat::available() ? $csatN . ' conta(s) com respostas suficientes' : 'plugin Satisfação não instalado', '#8b5cf6', 'csat');
if ($skuCov['available']) {
    echo Ui::kpi('Itens com SKU do catálogo', $skuCov['total'] ? round(100 * $skuCov['valid'] / $skuCov['total']) . '%' : '—', $skuCov['valid'] . ' de ' . $skuCov['total'] . ' itens de contratos ativos', $skuCov['total'] > $skuCov['valid'] ? '#f59e0b' : '#22c55e', 'skus');
}
echo '</div>';

echo "<div class='row g-3'><div class='col-lg-7'><div class='card'><div class='card-header'><h3 class='card-title'>Matriz de priorização · impacto financeiro × risco</h3></div><div class='card-body'><div class='c360-matrix'>";
foreach (['P2', 'P1', 'P4', 'P3'] as $q) {
    [$label, $hint, $color] = Health::QUADRANTS[$q];
    $rows = $byQuadrant[$q];
    echo "<div class='c360-quad c360-click' tabindex='0' role='button' style='--c:$color' data-drawer='q-$q'><div class='c360-quad-h'><b>" . Ui::e($label) . '</b><span>' . count($rows) . ' · ' . Ui::money(array_sum(array_column($rows, 'arr')), true) . '</span></div>';
    echo "<div class='text-secondary small mb-1'>" . Ui::e($hint) . '</div>';
    foreach (array_slice($rows, 0, 4) as $a) {
        echo "<div class='c360-quad-i'>" . Ui::score($a['score'] !== null ? (float) $a['score'] : null, $a['hstatus']) . ' ' . Ui::e($a['name']) . '</div>';
    }
    if (count($rows) > 4) {
        echo "<div class='small text-secondary'>+ " . (count($rows) - 4) . ' conta(s)</div>';
    }
    echo '</div>';
}
echo "</div><div class='small text-secondary mt-2'>Alto impacto: receita anual ≥ " . Ui::money(Settings::int('high_revenue')) . '. Alto risco: Health Score amarelo ou vermelho. Só contas avaliadas aparecem.</div></div></div></div>';

echo "<div class='col-lg-5'><div class='card mb-3'><div class='card-header'><h3 class='card-title'>Carteira por Health Score</h3></div><div class='card-body'>";
foreach (Health::STATUSES as $k => [$label, $color]) {
    $rows = $byStatus[$k];
    echo "<button type='button' class='c360-row-click' data-drawer='s-$k'><div class='d-flex justify-content-between small'><span>" . Ui::badge($label, $color) . '</span><span>' . count($rows) . ' conta(s) · ' . Ui::money(array_sum(array_column($rows, 'arr')), true) . '</span></div>'
        . Ui::bar($total ? 100 * count($rows) / $total : 0, $color) . '</button>';
}
echo "</div></div><div class='card'><div class='card-header'><h3 class='card-title'>Por classe de cliente</h3></div><div class='card-body'>";
foreach (Account::CLASSES + ['-' => ['Sem classe', '']] as $k => [$label]) {
    if (empty($byClass[$k])) {
        continue;
    }
    echo "<button type='button' class='c360-row-click' data-drawer='c-$k'><div class='d-flex justify-content-between small py-1'><span>" . Ui::e($label) . '</span><span>' . count($byClass[$k]) . ' · ' . Ui::money(array_sum(array_column($byClass[$k], 'arr')), true) . '</span></div></button>';
}
echo '</div></div></div></div>';

// clientes em possível churn e clientes em churn (no meio da tela, como o bloco "Em risco" da Gestão de Eventos)
echo "<div class='row g-3 mt-1'><div class='col-xl-7'><div class='card h-100'><div class='card-header'><h3 class='card-title'><i class='ti ti-alert-triangle me-2 text-orange'></i>Clientes em possível churn</h3><div class='card-actions'><a href='" . Ui::e(Churn::url()) . "'>Ver Churn</a></div></div>";
echo "<div class='table-responsive'><table class='table table-sm card-table table-vcenter table-hover'><thead><tr><th>Conta</th><th>Sinais de risco</th><th>ARR</th><th>Risco</th></tr></thead><tbody>";
foreach (array_slice($risk, 0, 6) as $r) {
    $badges = '';
    foreach ($r['why'] as $k => $detail) {
        $badges .= "<span title='" . Ui::e($detail) . "'>" . Ui::badge(Churn::SIGNALS[$k][0], Churn::SIGNALS[$k][1]) . '</span> ';
    }
    echo '<tr><td><a href="' . Ui::e(Account::url((int) $r['account']['id'])) . '"><b>' . Ui::e($r['account']['name']) . '</b></a></td><td>' . $badges . '</td><td>' . Ui::money($r['account']['arr'], true) . '</td><td>' . Ui::badge(Churn::LEVELS[$r['level']][0], Churn::LEVELS[$r['level']][1]) . '</td></tr>';
}
if (!$risk) {
    echo "<tr><td colspan='4' class='text-secondary small'>Nenhuma conta com sinais de churn agora.</td></tr>";
}
echo '</tbody></table></div></div></div>';
echo "<div class='col-xl-5'><div class='card h-100'><div class='card-header'><h3 class='card-title'><i class='ti ti-user-minus me-2 text-danger'></i>Clientes em churn</h3><div class='card-actions small text-secondary'>" . count($lostAcc) . "</div></div><div class='table-responsive'><table class='table table-sm card-table table-vcenter table-hover'><thead><tr><th>Conta</th><th>Motivo</th><th>Perdida em</th><th>Receita</th></tr></thead><tbody>";
foreach (array_slice($lostAcc, 0, 6) as $l) {
    echo '<tr><td><a href="' . Ui::e(Account::url((int) $l['account']['id'])) . '"><b>' . Ui::e($l['account']['name']) . '</b></a></td><td class="small">' . Ui::e(Churn::reasonLabel($l['last']['reason'])) . '</td><td class="small">' . Ui::date($l['last']['event_date']) . '</td><td>' . Ui::money($l['lost'], true) . '</td></tr>';
}
if (!$lostAcc) {
    echo "<tr><td colspan='4' class='text-secondary small'>Nenhuma conta perdida.</td></tr>";
}
echo '</tbody></table></div></div></div></div>';

// próximas renovações (cada linha abre a gaveta do contrato)
echo "<div class='card mt-3'><div class='card-header'><h3 class='card-title'>Próximas renovações</h3><div class='card-actions'><a href='" . Ui::e(Menu::url('/front/renovacoes.php')) . "'>Ver pipeline</a></div></div>";
echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Conta</th><th>Contrato</th><th>Vence</th><th>ATR</th><th>Etapa</th><th>Health</th></tr></thead><tbody>";
$open = array_slice(Renewal::openList(), 0, 8);
foreach ($open as $r) {
    $d = Contract::daysLeft($r['contract']);
    [$sl, $sh, $sc] = Renewal::STAGES[$r['stage']];
    $hs = $statusOf[$r['account']['id']] ?? 'sem';
    Drawer::add('r-' . $r['id'], $r['account']['name'], 'ti-refresh', $sc, Drawer::lead($sh)
        . Drawer::item('Contrato ' . $r['contract']['number'], 'Vence em ' . Ui::date($r['contract']['date_end']) . ($d !== null ? ' (' . $d . ' dias)' : ''), Ui::money($r['atr']), Contract::url((int) $r['contract']['id']), $sc)
        . Drawer::item('Health Score', 'Situação atual da conta', Ui::badge(Health::STATUSES[$hs][0], $stColor($hs)), Account::url((int) $r['account']['id']), $stColor($hs))
        . Drawer::actions([['Abrir pipeline', Menu::url('/front/renovacoes.php'), 'ti-refresh', 'btn-primary'], ['Ver conta', Account::url((int) $r['account']['id']), 'ti-building-community', 'btn-outline-secondary']]));
    echo "<tr class='c360-click' tabindex='0' role='button' data-drawer='r-" . (int) $r['id'] . "'><td><b>" . Ui::e($r['account']['name']) . '</b></td><td>' . Ui::e($r['contract']['number']) . '</td><td>'
        . Ui::date($r['contract']['date_end']) . ' <span class="text-secondary">(' . ($d === null ? '—' : $d . ' d') . ')</span></td><td>' . Ui::money($r['atr']) . '</td><td>' . Ui::badge($sl, $sc) . '</td><td>'
        . Ui::badge(Health::STATUSES[$hs][0], $stColor($hs)) . '</td></tr>';
}
if (!$open) {
    echo "<tr><td colspan='6' class='text-secondary'>Nenhuma renovação em aberto. Elas são abertas pela rotina diária quando faltam " . Settings::int('open_days') . ' dias.</td></tr>';
}
echo '</tbody></table></div></div></div>';

Menu::footer();
