<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Churn;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Drawer;
use GlpiPlugin\Customer360\Health;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Ui;

Menu::guard();
Menu::header('Churn', 'churn');

$daysIn = (int) ($_GET['dias'] ?? 365);
$days = isset(Churn::PERIODS[$daysIn]) ? $daysIn : 365;
$fKind = isset(Churn::KINDS[$_GET['tipo'] ?? '']) ? $_GET['tipo'] : '';
$fReason = isset(Churn::REASONS[$_GET['motivo'] ?? '']) ? $_GET['motivo'] : '';
$fAbc = isset(Account::CLASSES[$_GET['abc'] ?? '']) ? $_GET['abc'] : '';
$fCsm = (int) ($_GET['csm'] ?? 0);
$self = Menu::url('/front/churn.php');

$m = Churn::metrics($days);
$events = Churn::events($days, ['kind' => $fKind, 'reason' => $fReason, 'abc' => $fAbc, 'csm' => $fCsm]);
$lostAccounts = Churn::lostAccounts();
$risk = Churn::atRisk();
$riskHigh = count(array_filter($risk, fn ($r) => $r['level'] === 'alto'));
$months = ['', 'janeiro', 'fevereiro', 'março', 'abril', 'maio', 'junho', 'julho', 'agosto', 'setembro', 'outubro', 'novembro', 'dezembro'];

/** Item de evento para as gavetas. */
$evItem = function (array $e): array {
    [$kl, $kc] = Churn::KINDS[$e['kind']];
    return [$e['account']['name'], $kl . ' · ' . Churn::reasonLabel($e['reason']) . ' · ' . Ui::date($e['event_date']),
        Ui::money($e['value_lost'], true) . ($e['reactivated_at'] ? '<div>' . Ui::badge('Win-back', '#22c55e') . '</div>' : ''), Account::url((int) $e['plugin_customer360_accounts_id']), $kc];
};
$evList = fn (array $rows, string $lead, string $empty = 'Nenhum evento no período.') => Drawer::list(array_map($evItem, array_values($rows)), $lead, 'Eventos', (string) count($rows), $empty)
    . "<div class='text-secondary small mt-2'>Valor perdido: " . Ui::money(array_sum(array_column($rows, 'value_lost'))) . '</div>';
$only = fn (array $kinds) => array_filter($m['events'], fn ($e) => in_array($e['kind'], $kinds, true));

$periodLabel = Churn::PERIODS[$days];
Drawer::add('k-rev', 'Churn de receita', 'ti-trending-down', '#ef4444', Drawer::lead('Churn bruto = (receita perdida + reduções) ÷ ARR dos contratos ativos no início do período (' . Ui::date($m['since']) . ').')
    . Drawer::item('ARR no início do período', $m['base_accounts'] . ' conta(s) ativas', Ui::money($m['base']), '', '#3b82f6')
    . Drawer::item('Receita perdida', 'perdas na renovação e cancelamentos', Ui::money($m['lost']), '', '#ef4444')
    . Drawer::item('Reduções (downsell)', 'valor que caiu em contratos mantidos', Ui::money($m['reduction']), '', '#f59e0b')
    . Drawer::section('Eventos do período') . $evList($m['events'], ''));
Drawer::add('k-lost', 'Receita perdida', 'ti-coin-off', '#ef4444', $evList($only(['perda', 'cancelamento']), 'Perdas na renovação e cancelamentos no período.'));
Drawer::add('k-red', 'Reduções (downsell)', 'ti-arrow-down-right', '#f59e0b', $evList($only(['reducao']), 'Contratos mantidos com valor menor.'));
$accItems = array_map(fn ($l) => [$l['account']['name'], Churn::reasonLabel($l['last']['reason']) . ' · ' . Ui::date($l['last']['event_date']), Ui::money($l['lost'], true), Account::url((int) $l['account']['id']), '#ef4444'], $lostAccounts);
Drawer::add('k-logo', 'Churn de clientes', 'ti-user-minus', '#ef4444', Drawer::lead('Contas com perda ou cancelamento e nenhum contrato ativo hoje.')
    . Drawer::item('Contas ativas no início', 'base do cálculo', (string) $m['base_accounts'], '', '#3b82f6') . Drawer::item('Contas perdidas no período', $m['logo_churn'] !== null ? $m['logo_churn'] . '% da base' : '', (string) $m['logos_lost'], '', '#ef4444')
    . Drawer::section('Contas perdidas (todas)') . Drawer::list($accItems, '', 'Contas', (string) count($accItems), 'Nenhuma conta perdida.'));
$wb = array_filter($m['events'], fn ($e) => $e['reactivated_at']);
Drawer::add('k-wb', 'Win-back', 'ti-rotate-clockwise-2', '#22c55e', Drawer::lead('Contas que voltaram a ter contrato ativo depois de uma perda ou cancelamento.')
    . Drawer::list(array_map(fn ($e) => [$e['account']['name'], 'Perdida em ' . Ui::date($e['event_date']) . ' · recuperada em ' . Ui::date($e['reactivated_at']), Ui::money($e['value_lost'], true), Account::url((int) $e['plugin_customer360_accounts_id']), '#22c55e'], array_values($wb)), '', 'Recuperadas', (string) count($wb), 'Nenhuma conta recuperada no período.'));
$riskItem = function (array $r): array {
    [$ll, $lc] = Churn::LEVELS[$r['level']];
    return [$r['account']['name'], implode(' · ', array_map(fn ($k) => Churn::SIGNALS[$k][0], array_keys($r['why']))), Ui::money($r['account']['arr'], true) . '<div>' . Ui::badge($ll, $lc) . '</div>', Account::url((int) $r['account']['id']), $lc];
};
Drawer::add('k-risk', 'Clientes em possível churn', 'ti-alert-triangle', '#f97316', Drawer::lead('Contas ativas com sinais de risco agora: Health Score Vermelho, contrato vencido ainda ativo, CSAT baixo, chamados vencidos, renovação próxima com saúde ruim ou sem plano de sucesso.')
    . Drawer::list(array_map($riskItem, $risk), '', 'Contas em risco', (string) count($risk), 'Nenhuma conta com sinais de churn agora.')
    . "<div class='text-secondary small mt-2'>ARR em risco: " . Ui::money(array_sum(array_map(fn ($r) => $r['account']['arr'], $risk))) . '</div>');
foreach ($risk as $r) {
    [$ll, $lc] = Churn::LEVELS[$r['level']];
    $why = '';
    foreach ($r['why'] as $k => $detail) {
        $why .= Drawer::item(Churn::SIGNALS[$k][0], $detail, '', '', Churn::SIGNALS[$k][1]);
    }
    Drawer::add('rk-' . $r['account']['id'], $r['account']['name'], 'ti-alert-triangle', $lc, Drawer::lead('Risco ' . mb_strtolower($ll) . ' · ' . $r['points'] . ' ponto(s) de risco')
        . "<div class='c360-kpis c360-kpis-sm'>" . Ui::kpi('ARR', Ui::money($r['account']['arr'], true), '', '#3b82f6') . Ui::kpi('Health Score', Ui::badge(Health::STATUSES[$r['account']['hstatus']][0], Health::STATUSES[$r['account']['hstatus']][1]), '', Health::STATUSES[$r['account']['hstatus']][1])
        . Ui::kpi('Próx. vencimento', $r['account']['next_end'] ? Ui::date($r['account']['next_end']) : '—', '', '#f59e0b') . '</div>'
        . Drawer::section('Sinais de risco') . $why
        . Drawer::actions([['Abrir conta 360°', Account::url((int) $r['account']['id']), 'ti-building-community', 'btn-primary'], ['Plano de ação', Account::url((int) $r['account']['id']) . '#c360-health', 'ti-list-check', 'btn-outline-secondary']]));
}
foreach (Churn::REASONS as $code => $label) {
    $rows = array_filter($m['events'], fn ($e) => $e['reason'] === $code);
    Drawer::add('r-' . $code, 'Motivo: ' . $label, 'ti-help-circle', '#6366f1', $evList($rows, 'Eventos do período com este motivo.', 'Nenhum evento com este motivo.'));
}

echo "<div class='c360-dash'>";
echo Ui::title('Churn', 'Perdas na renovação, cancelamentos e reduções, com motivo padronizado, churn de receita e de clientes, contas perdidas e win-back. Clique nos cartões e nas linhas para ver os detalhes.',
    Ui::button('Renovações', Menu::url('/front/renovacoes.php'), 'ti-refresh', 'btn-outline-secondary'));

echo "<form method='get' action='" . Ui::e($self) . "' class='card card-body mb-3'><div class='c360-filters'>"
    . Ui::filter('Período', Ui::select('dias', Churn::PERIODS, $days))
    . Ui::filter('Tipo', Ui::select('tipo', array_map(fn ($k) => $k[0], Churn::KINDS), $fKind, '', 'Todos'))
    . Ui::filter('Motivo', Ui::select('motivo', Churn::REASONS, $fReason, '', 'Todos'))
    . Ui::filter('Classe', Ui::select('abc', array_map(fn ($c) => $c[0], Account::CLASSES), $fAbc, '', 'Todas'))
    . Ui::filter('CSM', Ui::select('csm', Ui::users(), $fCsm ?: '', '', 'Todos'))
    . "<div><button class='btn btn-primary'><i class='ti ti-search me-1'></i>Filtrar</button></div></div></form>";

$churnColor = fn (?float $v) => $v === null ? '#64748b' : ($v >= 15 ? '#ef4444' : ($v >= 8 ? '#f59e0b' : '#22c55e'));
echo "<div class='c360-kpis'>";
echo Ui::kpi('Em possível churn', (string) count($risk), $riskHigh . ' com risco alto · sinais de risco agora', '#f97316', 'k-risk');
echo Ui::kpi('Churn de receita', $m['revenue_churn'] !== null ? $m['revenue_churn'] . '%' : '—', $periodLabel . ' · (perdas + reduções) ÷ ARR inicial', $churnColor($m['revenue_churn']), 'k-rev');
echo Ui::kpi('Receita perdida', Ui::money($m['lost'], true), ($m['by_kind']['perda']['n'] + $m['by_kind']['cancelamento']['n']) . ' evento(s): perdas e cancelamentos', '#ef4444', 'k-lost');
echo Ui::kpi('Reduções (downsell)', Ui::money($m['reduction'], true), $m['by_kind']['reducao']['n'] . ' contrato(s) com valor menor', '#f59e0b', 'k-red');
echo Ui::kpi('Churn de clientes', $m['logo_churn'] !== null ? $m['logo_churn'] . '%' : '—', $m['logos_lost'] . ' de ' . $m['base_accounts'] . ' conta(s) ativas no início', $churnColor($m['logo_churn']), 'k-logo');
echo Ui::kpi('Contas perdidas (hoje)', (string) count($lostAccounts), 'sem contrato ativo após perda ou cancelamento', '#ef4444', 'k-logo');
echo Ui::kpi('Win-back', (string) $m['winback'], 'contas recuperadas no período', '#22c55e', 'k-wb');
echo '</div>';

// no meio da tela: clientes em possível churn (como o bloco "Em risco" da Gestão de Eventos) e contas perdidas
echo "<div class='row g-3 mb-3'><div class='col-xl-7'><div class='card h-100'><div class='card-header'><h3 class='card-title'><i class='ti ti-alert-triangle me-2 text-orange'></i>Clientes em possível churn</h3><div class='card-actions small text-secondary'>" . count($risk) . ' · ARR em risco ' . Ui::money(array_sum(array_map(fn ($r) => $r['account']['arr'], $risk)), true) . '</div></div>';
echo "<div class='table-responsive'><table class='table table-sm card-table table-vcenter table-hover'><thead><tr><th>Conta</th><th>Sinais de risco</th><th>ARR</th><th>Vence</th><th>Risco</th></tr></thead><tbody>";
foreach (array_slice($risk, 0, 10) as $r) {
    $a = $r['account'];
    [$ll, $lc] = Churn::LEVELS[$r['level']];
    $badges = '';
    foreach ($r['why'] as $k => $detail) {
        $badges .= "<span title='" . Ui::e($detail) . "'>" . Ui::badge(Churn::SIGNALS[$k][0], Churn::SIGNALS[$k][1]) . '</span> ';
    }
    echo "<tr class='c360-click' tabindex='0' role='button' data-drawer='rk-" . (int) $a['id'] . "'><td><a href='" . Ui::e(Account::url((int) $a['id'])) . "'><b>" . Ui::e($a['name']) . '</b></a><div class="small text-secondary">' . Ui::e(Account::CLASSES[$a['abc']][0] ?? 'sem classe') . ' · CSM ' . Ui::e(Ui::userName((int) $a['users_id_csm'])) . '</div></td>'
        . '<td>' . $badges . '</td><td>' . Ui::money($a['arr'], true) . '</td><td class="small">' . ($a['next_end'] ? Ui::date($a['next_end']) : '—') . '</td><td>' . Ui::badge($ll, $lc) . '</td></tr>';
}
if (!$risk) {
    echo "<tr><td colspan='5' class='text-secondary small'>Nenhuma conta com sinais de churn agora.</td></tr>";
}
echo '</tbody></table></div>' . (count($risk) > 10 ? "<div class='card-footer small text-secondary'>+ " . (count($risk) - 10) . ' conta(s): clique no cartão “Em possível churn”.</div>' : '') . '</div></div>';

echo "<div class='col-xl-5'><div class='card h-100'><div class='card-header'><h3 class='card-title'><i class='ti ti-user-minus me-2 text-danger'></i>Clientes em churn (contas perdidas)</h3><div class='card-actions small text-secondary'>" . count($lostAccounts) . "</div></div><div class='table-responsive'><table class='table table-sm card-table table-vcenter table-hover'><thead><tr><th>Conta</th><th>Último motivo</th><th>Perdida em</th><th>Receita</th></tr></thead><tbody>";
foreach (array_slice($lostAccounts, 0, 10) as $l) {
    echo '<tr><td><a href="' . Ui::e(Account::url((int) $l['account']['id'])) . '"><b>' . Ui::e($l['account']['name']) . '</b></a></td><td class="small">' . Ui::e(Churn::reasonLabel($l['last']['reason'])) . '</td><td class="small">' . Ui::date($l['last']['event_date']) . '</td><td>' . Ui::money($l['lost'], true) . '</td></tr>';
}
if (!$lostAccounts) {
    echo "<tr><td colspan='4' class='text-secondary small'>Nenhuma conta perdida.</td></tr>";
}
echo '</tbody></table></div></div></div></div>';

// motivos
$totalLost = max(0.0001, array_sum(array_column($m['by_reason'], 'value')));
echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-help-circle me-2'></i>Motivos do churn</h3><div class='card-actions small text-secondary'>por valor perdido no período</div></div><div class='card-body'><div class='row g-3'>";
foreach ($m['by_reason'] as $code => $r) {
    echo "<div class='col-md-6'><button type='button' class='c360-row-click' data-drawer='r-" . Ui::e($code) . "'><div class='d-flex justify-content-between small'><span><b>" . Ui::e(Churn::reasonLabel($code)) . '</b></span><span>' . $r['n'] . ' evento(s) · ' . Ui::money($r['value'], true) . '</span></div>'
        . Ui::bar(100 * $r['value'] / $totalLost, '#ef4444') . '</button></div>';
}
if (!$m['by_reason']) {
    echo "<div class='col-12 text-secondary'>Nenhum churn registrado no período.</div>";
}
echo '</div></div></div>';

// eventos agrupados por mês (Tabela principal)
$palette = ['#ef4444', '#f97316', '#eab308', '#14b8a6', '#0ea5e9', '#a855f7'];
$groups = [];
$maxLost = max(1.0, ...array_map(fn ($e) => (float) $e['value_lost'], $events ?: [['value_lost' => 1]]));
foreach ($events as $e) {
    [$kl, $kc] = Churn::KINDS[$e['kind']];
    $key = substr($e['event_date'], 0, 7);
    $groups[$key] = $groups[$key] ?? ['title' => ucfirst($months[(int) substr($key, 5, 2)]) . ' de ' . substr($key, 0, 4), 'color' => $palette[((int) substr($key, 5, 2)) % count($palette)], 'rows' => []];
    $a = $e['account'];
    Drawer::add('e-' . $e['id'], $a['name'], 'ti-door-exit', $kc, Drawer::lead($kl . ' em ' . Ui::date($e['event_date']))
        . Drawer::item('Motivo', Churn::reasonLabel($e['reason']), '', '', $kc)
        . ($e['note'] ? Drawer::item('Observação', $e['note'], '', '', '#64748b') : '')
        . Drawer::item('Valor perdido', 'antes ' . strip_tags(Ui::money($e['value_before'])) . ' · depois ' . strip_tags(Ui::money($e['value_after'])), Ui::money($e['value_lost']), '', '#ef4444')
        . ($e['contract'] ? Drawer::item('Contrato', $e['contract']['number'], '', Contract::url((int) $e['contract']['id']), '#6366f1') : '')
        . Drawer::item('Registrado por', Ui::userName((int) $e['users_id']), '', '', '#64748b')
        . ($e['reactivated_at'] ? Drawer::item('Win-back', 'Conta recuperada em ' . Ui::date($e['reactivated_at']), Ui::badge('recuperada', '#22c55e'), $e['reactivated_contract_id'] ? Contract::url((int) $e['reactivated_contract_id']) : '', '#22c55e') : '')
        . Drawer::actions([['Abrir conta 360°', Account::url((int) $a['id']), 'ti-building-community', 'btn-primary']]));
    $groups[$key]['rows'][] = [
        'name' => $a['name'], 'sub' => ($e['contract']['number'] ?? '') . ($e['note'] ? ' · ' . mb_substr($e['note'], 0, 60) : ''), 'url' => Account::url((int) $a['id']), 'drawer' => 'e-' . $e['id'],
        'cells' => [
            [Ui::avatar(Ui::userName((int) $a['users_id_csm']), 'CSM ' . Ui::userName((int) $a['users_id_csm'])), ''],
            [Ui::stCell($kl, $kc), 'c360-cell-st'],
            [Ui::e(Churn::reasonLabel($e['reason'])), ''],
            [Ui::timeline(100 * (float) $e['value_lost'] / $maxLost), 'c360-cell-tl'],
            [Ui::date($e['event_date']), 'c360-cell-dl'],
            [Ui::money($e['value_lost'], true), 'c360-cell-val'],
            [$e['reactivated_at'] ? Ui::badge('Win-back', '#22c55e') : '<span class="text-secondary">—</span>', ''],
        ],
    ];
}
krsort($groups);
echo "<div class='d-flex justify-content-between align-items-center mb-2'><div class='fw-bold'>" . count($events) . ' evento(s) de churn</div><div class="small text-secondary">Para registrar: perda = botão “Perdeu” em Renovações · cancelamento e redução = ficha do contrato</div></div>';
echo Ui::mainTable([['Resp.', '64px'], ['Tipo', '160px'], ['Motivo', '210px'], ['Tamanho', '170px'], ['Data', '110px'], ['Valor perdido', '130px'], ['Win-back', '110px']], array_values($groups), 'Nenhum evento de churn neste filtro.');
echo '</div>';

Menu::footer();
