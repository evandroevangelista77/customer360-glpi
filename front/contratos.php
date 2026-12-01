<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Drawer;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Renewal;
use GlpiPlugin\Customer360\Settings;
use GlpiPlugin\Customer360\Ui;

Menu::guard();
Menu::header('Contratos', 'contratos');
global $DB;

$q = trim((string) ($_GET['q'] ?? ''));
$fSt = (string) ($_GET['st'] ?? 'ativo');
$fWin = (string) ($_GET['janela'] ?? '');
$fSrc = (string) ($_GET['origem'] ?? '');
$names = array_column(iterator_to_array($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Account::getTable()]), false), 'name', 'id');
$stage = array_column(iterator_to_array($DB->request(['SELECT' => ['plugin_customer360_contracts_id AS cid', 'stage'], 'FROM' => Renewal::getTable(), 'WHERE' => ['stage' => Renewal::OPEN]]), false), 'stage', 'cid');

$rows = [];
foreach ($DB->request(['FROM' => Contract::getTable(), 'ORDER' => ['date_end ASC', 'id DESC']]) as $c) {
    $d = Contract::daysLeft($c);
    if (($fSt !== '' && $c['status'] !== $fSt) || ($fSrc !== '' && $c['source'] !== $fSrc)) {
        continue;
    }
    if ($q !== '' && mb_stripos($c['number'] . ' ' . ($names[$c['plugin_customer360_accounts_id']] ?? '') . ' ' . $c['manufacturer'], $q) === false) {
        continue;
    }
    if ($fWin === 'vencidos' && !($d !== null && $d < 0 && $c['status'] === 'ativo')) {
        continue;
    }
    if ($fWin !== '' && $fWin !== 'vencidos' && !($d !== null && $d >= 0 && $d <= (int) $fWin)) {
        continue;
    }
    $c['days'] = $d;
    $rows[] = $c;
}

echo "<div class='c360-dash'>";
echo Ui::title('Contratos', 'Cabeçalho do contrato (ligado ao contrato nativo do GLPI), receita anual, itens/SKU e a renovação em curso. Tabela agrupada pelo mês do término; clique em uma linha para ver o resumo na gaveta lateral e no nome do grupo para recolher.',
    Account::canCreate() ? Ui::button('Novo contrato', Contract::url(), 'ti-plus') : '');
echo "<form method='get' action='" . Ui::e(Menu::url('/front/contratos.php')) . "' class='card card-body mb-3'><div class='c360-filters'>"
    . Ui::filter('Buscar', Ui::input('q', $q, 'search', "placeholder='Contrato, cliente ou fabricante'"), 'min-width:220px')
    . Ui::filter('Situação', Ui::select('st', array_map(fn ($s) => $s[0], Contract::STATUSES), $fSt, '', 'Todas'))
    . Ui::filter('Vence em', Ui::select('janela', ['vencidos' => 'Vencidos', '30' => '30 dias', '60' => '60 dias', '90' => '90 dias', '120' => '120 dias', '180' => '180 dias'], $fWin, '', 'Qualquer prazo'))
    . Ui::filter('Origem', Ui::select('origem', Contract::SOURCES, $fSrc, '', 'Todas'))
    . "<div><button class='btn btn-primary'><i class='ti ti-search me-1'></i>Filtrar</button></div></div></form>";

$total = count($rows);
$sum = array_sum(array_map(fn ($c) => $c['status'] === 'ativo' ? (float) $c['value_annual'] : 0, $rows));
$perPage = 50;
$page = max(1, (int) ($_GET['page'] ?? 1));
$pageRows = array_slice($rows, ($page - 1) * $perPage, $perPage);
$itemsBy = [];
if ($pageRows) {
    foreach ($DB->request(['FROM' => 'glpi_plugin_customer360_items', 'WHERE' => ['plugin_customer360_contracts_id' => array_column($pageRows, 'id')], 'ORDER' => 'id']) as $i) {
        $itemsBy[$i['plugin_customer360_contracts_id']][] = $i;
    }
}
$accounts = array_column(Account::portfolio(), null, 'id');
$today = date('Y-m-d');

// grupos por mês do término (mesmo padrão da Tabela principal do Marketing)
$groups = [];
foreach ($pageRows as $c) {
    [$sl, $sc] = Contract::situation($c);
    $st = $stage[$c['id']] ?? '';
    $acc = $accounts[$c['plugin_customer360_accounts_id']] ?? null;
    $late = $c['status'] === 'ativo' && $c['date_end'] && $c['date_end'] < $today;
    $its = array_map(fn ($i) => [$i['solution'] ?: $i['sku'], trim(($i['sku'] ? $i['sku'] . ' · ' : '') . rtrim(rtrim(number_format((float) $i['quantity'], 2, ',', ''), '0'), ',') . ' ' . $i['unit']), Ui::money($i['value']), '', '#3b82f6'], $itemsBy[$c['id']] ?? []);
    Drawer::add('c-' . $c['id'], 'Contrato ' . $c['number'], 'ti-file-text', $sc, Drawer::lead(($names[$c['plugin_customer360_accounts_id']] ?? '—') . ' · ' . (Contract::TYPES[$c['type']] ?? '') . ' · origem ' . (Contract::SOURCES[$c['source']] ?? ''))
        . "<div class='c360-kpis c360-kpis-sm'>" . Ui::kpi('ARR', Ui::money($c['value_annual'], true), '', '#3b82f6') . Ui::kpi('Situação', Ui::badge($sl, $sc), '', $sc)
        . Ui::kpi('Término', Ui::date($c['date_end']), $c['days'] === null ? 'sem término' : $c['days'] . ' dias', '#f59e0b') . '</div>'
        . Drawer::item('Vigência', Ui::period($c['date_begin'], $c['date_end']) . ((int) $c['notice_days'] ? ' · aviso prévio de ' . (int) $c['notice_days'] . ' dias' : ''), '', '', '#f59e0b')
        . ($st ? Drawer::item('Renovação em curso', Renewal::STAGES[$st][1], Ui::badge(Renewal::STAGES[$st][0], Renewal::STAGES[$st][2]), Menu::url('/front/renovacoes.php'), Renewal::STAGES[$st][2]) : '')
        . Drawer::section('Itens (SKU)') . Drawer::list($its, '', 'Soma dos itens', Ui::money(array_sum(array_column($itemsBy[$c['id']] ?? [], 'value'))), 'Sem itens cadastrados.')
        . Drawer::actions([['Abrir contrato', Contract::url((int) $c['id']), 'ti-external-link', 'btn-primary'], ['Ver conta', Account::url((int) $c['plugin_customer360_accounts_id']), 'ti-building-community', 'btn-outline-secondary']]));
    // linha do tempo: quanto da vigência já passou
    $pct = 0;
    if ($c['date_begin'] && $c['date_end'] && $c['date_end'] > $c['date_begin']) {
        $pct = 100 * (strtotime($today) - strtotime($c['date_begin'])) / (strtotime($c['date_end']) - strtotime($c['date_begin']));
    }
    $stars = $acc && $acc['score'] !== null ? (int) max(1, ceil((float) $acc['score'] / 20)) : null;
    [$gk, $gt, $gc] = Ui::monthGroup($c['date_end']);
    $groups[$gk] = $groups[$gk] ?? ['title' => $gt, 'color' => $gc, 'rows' => []];
    $groups[$gk]['rows'][] = [
        'name' => $c['number'], 'sub' => ($names[$c['plugin_customer360_accounts_id']] ?? '—') . ' · ' . (Contract::TYPES[$c['type']] ?? '') . ($c['manufacturer'] ? ' · ' . $c['manufacturer'] : ''),
        'url' => Contract::url((int) $c['id']), 'late' => $late, 'drawer' => 'c-' . $c['id'],
        'cells' => [
            [Ui::avatar($acc ? Ui::userName((int) $acc['users_id_csm']) : '', $acc ? 'CSM ' . Ui::userName((int) $acc['users_id_csm']) : ''), ''],
            [Ui::stCell($sl, $sc), 'c360-cell-st'],
            [$st ? Ui::badge(Renewal::STAGES[$st][0], Renewal::STAGES[$st][2]) : '<span class="text-secondary">—</span>', ''],
            [Ui::timeline($pct), 'c360-cell-tl'],
            [$c['date_end'] ? Ui::date($c['date_end']) : '—', 'c360-cell-dl' . ($late ? ' late' : '')],
            [Ui::money($c['value_annual'], true), 'c360-cell-val'],
            [$stars === null ? '<span class="text-secondary">—</span>' : Ui::stars($stars, 'Health Score ' . number_format((float) $acc['score'], 0)), ''],
        ],
    ];
}
ksort($groups);

echo "<div class='d-flex justify-content-between align-items-center mb-2'><div class='fw-bold'>$total contrato(s)</div><div class='small text-secondary'>ARR dos ativos listados: " . Ui::money($sum) . ' · janela de renovação: ' . Settings::int('window_days') . ' dias · saúde = Health Score da conta</div></div>';
echo Ui::mainTable([['Resp.', '64px'], ['Situação', '170px'], ['Renovação', '150px'], ['Timeline', '190px'], ['Prazo', '110px'], ['ARR', '130px'], ['Saúde', '116px']], array_values($groups), 'Nenhum contrato neste filtro.');
echo "<div class='card mt-2'>" . Ui::pager($total, $page, $perPage, ['q' => $q, 'st' => $fSt, 'janela' => $fWin, 'origem' => $fSrc]) . '</div>';

echo '</div>';
Menu::footer();
