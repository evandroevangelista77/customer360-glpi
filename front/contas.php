<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Crm;
use GlpiPlugin\Customer360\Drawer;
use GlpiPlugin\Customer360\Health;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Ui;

Menu::guard();
global $DB;
$self = Menu::url('/front/contas.php');

// importar venda ganha do CRM como conta + contrato; depois leva o usuário à tela do contrato
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'import_won') {
    Menu::guard(true);
    $go = $self;
    try {
        [$acc, $contract] = Crm::importWon((int) ($_POST['opp'] ?? 0));
        Session::addMessageAfterRedirect('Conta "' . $acc['name'] . '" e contrato criados a partir do CRM. Falta completar o contrato: informe a vigência (início e término) e o aviso prévio e clique em "Salvar contrato".', false, INFO);
        $go = Contract::url($contract) . '&novo=1';
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

Menu::header('Contas', 'contas');

$q = trim((string) ($_GET['q'] ?? ''));
$fAbc = (string) ($_GET['abc'] ?? '');
$fSt = (string) ($_GET['st'] ?? '');
$fCsm = (int) ($_GET['csm'] ?? 0);
$fGroup = trim((string) ($_GET['grupo'] ?? ''));
$portfolio = Account::portfolio();
$rows = array_filter($portfolio, function ($a) use ($q, $fAbc, $fSt, $fCsm, $fGroup) {
    return ($q === '' || mb_stripos($a['name'] . ' ' . $a['cnpj'] . ' ' . $a['group_name'], $q) !== false)
        && ($fAbc === '' || $a['abc'] === $fAbc) && ($fSt === '' || $a['hstatus'] === $fSt) && (!$fCsm || (int) $a['users_id_csm'] === $fCsm)
        && ($fGroup === '' || $a['group_name'] === $fGroup);
});

$total = count($rows);
$perPage = 50;
$page = max(1, (int) ($_GET['page'] ?? 1));
$rows = array_slice(array_values($rows), ($page - 1) * $perPage, $perPage);

// contratos e ações em aberto das contas listadas (para a gaveta de cada linha)
$ids = array_column($rows, 'id');
$contracts = $actions = [];
if ($ids) {
    foreach ($DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $ids], 'ORDER' => ['status', 'date_end']]) as $c) {
        $contracts[$c['plugin_customer360_accounts_id']][] = $c;
    }
    foreach ($DB->request(['FROM' => 'glpi_plugin_customer360_actions', 'WHERE' => ['plugin_customer360_accounts_id' => $ids, 'done_at' => null], 'ORDER' => 'due', 'LIMIT' => 500]) as $a) {
        $actions[$a['plugin_customer360_accounts_id']][] = $a;
    }
}

echo "<div class='c360-dash'>";
echo Ui::title('Contas', 'Clientes com contratos, receita, Health Score e responsáveis. Tabela agrupada pelo Health Score; clique em uma conta para ver o resumo na gaveta lateral e no nome do grupo para recolher. O grupo econômico reúne contas com CNPJs diferentes.',
    Account::canCreate() ? Ui::button('Nova conta', Account::url(), 'ti-plus') : '');

// vendas ganhas no CRM aguardando contrato
$pending = Account::canCreate() ? Crm::wonPending(20) : [];
if ($pending) {
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'><i class='ti ti-arrow-big-right-lines me-1'></i>Vendas ganhas no CRM sem contrato (" . count($pending) . ')</h3></div>';
    echo "<div class='card-body pb-0'><div class='text-secondary small'>Clique em <b>Criar conta e contrato</b>: o sistema cria a conta, cria o contrato com o valor da venda e abre a tela do contrato para você completar a vigência e clicar em <b>Salvar contrato</b>.</div></div>";
    echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Oportunidade</th><th>Empresa</th><th>CNPJ</th><th>Valor</th><th>Ganha em</th><th></th></tr></thead><tbody>";
    foreach ($pending as $o) {
        echo '<tr><td><a href="' . Ui::e(Crm::oppUrl((int) $o['id'])) . '" target="_blank">' . Ui::e($o['subject'] ?: $o['name']) . '</a></td><td>' . Ui::e($o['company'] ?: $o['name']) . '</td><td>'
            . Ui::e(Account::cnpjMask($o['cnpj'])) . '</td><td>' . Ui::money($o['value']) . '</td><td>' . Ui::date($o['date_closed']) . '</td><td class="text-end">'
            . "<form method='post' action='" . Ui::e($self) . "' class='d-inline'><input type='hidden' name='action' value='import_won'><input type='hidden' name='opp' value='" . (int) $o['id'] . "'>"
            . "<button class='btn btn-sm btn-primary'><i class='ti ti-user-plus me-1'></i>Criar conta e contrato</button>";
        Html::closeForm();
        echo '</td></tr>';
    }
    echo '</tbody></table></div></div>';
}

// filtros (GET: sem token)
$groups = array_values(array_unique(array_filter(array_column($portfolio, 'group_name'))));
sort($groups);
echo "<form method='get' action='" . Ui::e($self) . "' class='card card-body mb-3'><div class='c360-filters'>"
    . Ui::filter('Buscar', Ui::input('q', $q, 'search', "placeholder='Nome, CNPJ ou grupo'"), 'min-width:220px')
    . Ui::filter('Classe', Ui::select('abc', array_map(fn ($c) => $c[0], Account::CLASSES), $fAbc, '', 'Todas'))
    . Ui::filter('Health Score', Ui::select('st', array_map(fn ($s) => $s[0], Health::STATUSES), $fSt, '', 'Todos'))
    . Ui::filter('CSM', Ui::select('csm', Ui::users(), $fCsm ?: '', '', 'Todos'))
    . Ui::filter('Grupo econômico', Ui::select('grupo', array_combine($groups, $groups), $fGroup, '', 'Todos'))
    . "<div><button class='btn btn-primary'><i class='ti ti-search me-1'></i>Filtrar</button></div></div></form>";

$statusOrder = ['vermelho' => 0, 'amarelo' => 1, 'verde' => 2, 'sem' => 3];
$qStars = ['P1' => 5, 'P3' => 4, 'P2' => 3, 'P4' => 2];
$groups = [];
foreach ($rows as $a) {
    [$cl, $cov] = Account::CLASSES[$a['abc']] ?? ['—', ''];
    $days = $a['next_end'] ? (int) (new DateTime(date('Y-m-d')))->diff(new DateTime($a['next_end']))->format('%r%a') : null;
    [$ql, $qh, $qc] = Health::QUADRANTS[$a['quadrant']];
    $hc = Health::STATUSES[$a['hstatus']][1];
    // gaveta da conta
    $html = Drawer::lead($a['group_name'] !== '' ? 'Grupo econômico: ' . $a['group_name'] : 'Resumo da conta');
    $html .= "<div class='c360-kpis c360-kpis-sm'>" . Ui::kpi('Health Score', Ui::score($a['score'] !== null ? (float) $a['score'] : null, $a['hstatus']) . ' ' . Ui::badge(Health::STATUSES[$a['hstatus']][0], $hc), '', $hc)
        . Ui::kpi('ARR', Ui::money($a['arr'], true), (int) $a['n_contracts'] . ' contrato(s) ativo(s)', '#3b82f6')
        . Ui::kpi('Prioridade', Ui::e(substr($ql, 0, 2)), $a['hstatus'] === 'sem' ? 'conta ainda não avaliada' : $qh, $qc) . '</div>';
    $html .= Drawer::item('Responsáveis', 'CSM ' . Ui::userName((int) $a['users_id_csm']) . ' · Comercial ' . Ui::userName((int) $a['users_id_commercial']), '', '', '#6366f1');
    $html .= Drawer::item('Cobertura', $cov !== '' ? $cl . ' · ' . $cov : 'Defina a classe ABC na conta', '', '', '#6366f1');
    $html .= Drawer::section('Contratos');
    $items = [];
    foreach ($contracts[$a['id']] ?? [] as $c) {
        [$sl, $sc] = Contract::situation($c);
        $items[] = [$c['number'], Ui::date($c['date_begin']) . ' a ' . Ui::date($c['date_end']), Ui::money($c['value_annual'], true) . '<div>' . Ui::badge($sl, $sc) . '</div>', Contract::url((int) $c['id']), $sc];
    }
    $html .= Drawer::list($items, '', '', '', 'Nenhum contrato cadastrado.');
    if (!empty($actions[$a['id']])) {
        $html .= Drawer::section('Próximas ações');
        foreach (array_slice($actions[$a['id']], 0, 4) as $ac) {
            $late = $ac['due'] && $ac['due'] < date('Y-m-d');
            $html .= Drawer::item($ac['text'], 'Prazo ' . Ui::date($ac['due']) . ' · ' . Ui::userName((int) $ac['users_id']), $late ? Ui::badge('atrasada', '#ef4444') : '', '', $late ? '#ef4444' : '#3b82f6');
        }
    }
    $html .= Drawer::actions(array_filter([['Abrir conta 360°', Account::url((int) $a['id']), 'ti-external-link', 'btn-primary'],
        Account::canCreate() ? ['Novo contrato', Contract::url(0, (int) $a['id']), 'ti-plus', 'btn-outline-secondary'] : null]));
    Drawer::add('a-' . $a['id'], $a['name'], 'ti-building-community', $hc, $html);

    $o = $statusOrder[$a['hstatus']];
    $groups[$o] = $groups[$o] ?? ['title' => 'Health Score: ' . Health::STATUSES[$a['hstatus']][0], 'color' => $hc, 'rows' => []];
    $groups[$o]['rows'][] = [
        'name' => $a['name'], 'sub' => trim(Account::cnpjMask($a['cnpj']) . ($a['group_name'] !== '' ? ' · ' . $a['group_name'] : '') . ($a['status'] !== 'ativo' ? ' · ' . (Account::STATUSES[$a['status']][0] ?? '') : ''), ' ·—'),
        'url' => Account::url((int) $a['id']), 'drawer' => 'a-' . $a['id'], 'late' => $days !== null && $days < 0,
        'cells' => [
            [Ui::avatar(Ui::userName((int) $a['users_id_csm']), 'CSM ' . Ui::userName((int) $a['users_id_csm'])), ''],
            [Ui::stCell(Health::STATUSES[$a['hstatus']][0] . ($a['score'] !== null ? ' · ' . number_format((float) $a['score'], 0) : ''), $hc), 'c360-cell-st'],
            [Ui::e($cl), ''],
            [Ui::timeline($a['score'] !== null ? (float) $a['score'] : 0), 'c360-cell-tl'],
            [$a['next_end'] ? Ui::date($a['next_end']) . ' <small class="text-secondary ms-1">(' . $days . ' d)</small>' : '—', 'c360-cell-dl' . ($days !== null && $days < 0 ? ' late' : '')],
            [Ui::money($a['arr'], true), 'c360-cell-val'],
            [$a['hstatus'] === 'sem' ? '<span class="text-secondary">—</span>' : Ui::stars($qStars[$a['quadrant']], $ql), ''],
        ],
    ];
}
ksort($groups);
echo "<div class='d-flex justify-content-between align-items-center mb-2'><div class='fw-bold'>$total conta(s)</div><div class='small text-secondary'>Prioridade (estrelas): P1 alto impacto e alto risco (1º foco) · P3 baixo impacto, alto risco · P2 alto impacto, baixo risco · P4 baixo impacto, baixo risco</div></div>";
echo Ui::mainTable([['Resp.', '64px'], ['Health Score', '170px'], ['Classe', '150px'], ['Score', '190px'], ['Próx. vencimento', '150px'], ['ARR', '130px'], ['Prioridade', '116px']], array_values($groups),
    'Nenhuma conta. Cadastre uma conta, importe a carteira ou crie a partir de uma venda ganha no CRM.');
echo "<div class='card mt-2'>" . Ui::pager($total, $page, $perPage, ['q' => $q, 'abc' => $fAbc, 'st' => $fSt, 'csm' => $fCsm, 'grupo' => $fGroup]) . '</div></div>';

Menu::footer();
