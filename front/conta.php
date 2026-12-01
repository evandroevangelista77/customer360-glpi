<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Crm;
use GlpiPlugin\Customer360\Csat;
use GlpiPlugin\Customer360\Drawer;
use GlpiPlugin\Customer360\Health;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Renewal;
use GlpiPlugin\Customer360\Service;
use GlpiPlugin\Customer360\Settings;
use GlpiPlugin\Customer360\Ui;

Menu::guard();
global $DB, $CFG_GLPI;
$id = (int) ($_REQUEST['id'] ?? 0);
$self = Account::url($id);
$canEdit = Account::canUpdate();
$act = 'glpi_plugin_customer360_actions';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Menu::guard(true);
    $action = (string) ($_POST['action'] ?? '');
    $go = $self;
    try {
        switch ($action) {
            case 'save_account':
                if (!$id && !Account::canCreate()) {
                    throw new RuntimeException('Sem permissão para criar contas.', 403);
                }
                $new = Account::save($_POST, $id);
                if (!$id) {
                    Health::refresh($new);
                }
                Session::addMessageAfterRedirect('Conta salva.', false, INFO);
                $go = Account::url($new);
                break;
            case 'save_health':
                Health::save($id, (array) ($_POST['n'] ?? []), !empty($_POST['critical']), (string) ($_POST['comment'] ?? ''));
                Session::addMessageAfterRedirect('Avaliação salva e Health Score recalculado.', false, INFO);
                break;
            case 'refresh_health':
                Health::refresh($id, true);
                Session::addMessageAfterRedirect('Notas automáticas (chamados e CSAT) recalculadas.', false, INFO);
                break;
            case 'add_action':
                $text = mb_substr(trim((string) ($_POST['text'] ?? '')), 0, 500);
                if ($text === '') {
                    throw new RuntimeException('Descreva a ação.', 422);
                }
                $DB->insert($act, ['plugin_customer360_accounts_id' => $id, 'kind' => in_array($_POST['kind'] ?? '', ['acao', 'qbr', 'ebr', 'checkin', 'risco'], true) ? $_POST['kind'] : 'acao',
                    'text' => $text, 'users_id' => (int) ($_POST['users_id'] ?? 0) ?: (int) Session::getLoginUserID(), 'due' => Ui::parseDate($_POST['due'] ?? ''), 'date_creation' => date('Y-m-d H:i:s')]);
                Session::addMessageAfterRedirect('Ação registrada.', false, INFO);
                break;
            case 'done_action':
                $DB->update($act, ['done_at' => date('Y-m-d H:i:s')], ['id' => (int) ($_POST['aid'] ?? 0), 'plugin_customer360_accounts_id' => $id]);
                break;
            case 'del_action':
                $DB->delete($act, ['id' => (int) ($_POST['aid'] ?? 0), 'plugin_customer360_accounts_id' => $id]);
                break;
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

$acc = $id ? Account::get($id) : null;
if ($id && !$acc) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
if (!$id && !Account::canCreate()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
Menu::header($acc ? $acc['name'] : 'Nova conta', 'contas');
$v = fn (string $k) => $acc[$k] ?? '';
$dis = $canEdit ? '' : 'disabled';

echo Ui::title($acc ? $acc['name'] : 'Nova conta', $acc ? 'Visão 360° do cliente: contratos, saúde, satisfação, atendimento, CRM e plano de ação.' : 'Cadastre o cliente. Ligue a entidade do GLPI para trazer chamados e CSAT.',
    Ui::button('Contas', Menu::url('/front/contas.php'), 'ti-arrow-left', 'btn-outline-secondary'), 'Customer 360 · Conta');

// ---------------------------------------------------------------- cabeçalho 360 (cada cartão abre a gaveta)
echo "<div class='c360-dash'>";
if ($acc) {
    $hrow = Health::row($id);
    $status = $hrow['status'] ?? 'sem';
    $hc = Health::STATUSES[$status][1];
    $arr = Account::arr($id);
    $quad = Health::quadrant($status, $arr);
    $next = Account::nextEnd($id);
    $nextDays = $next ? (int) (new DateTime(date('Y-m-d')))->diff(new DateTime($next))->format('%r%a') : null;
    $contractsAll = Contract::forAccount($id);
    $cItems = $nItems = [];
    foreach ($contractsAll as $c) {
        [$sl, $sc] = Contract::situation($c);
        $d = Contract::daysLeft($c);
        $cItems[] = [$c['number'], Ui::date($c['date_begin']) . ' a ' . Ui::date($c['date_end']) . ($c['manufacturer'] ? ' · ' . $c['manufacturer'] : ''), Ui::money($c['value_annual'], true) . '<div>' . Ui::badge($sl, $sc) . '</div>', Contract::url((int) $c['id']), $sc];
        if ($c['status'] === 'ativo' && $c['date_end']) {
            $nItems[] = [$c['number'], 'Vence em ' . Ui::date($c['date_end']) . ($d !== null ? ' (' . $d . ' dias)' : '') . ((int) $c['notice_days'] ? ' · aviso prévio de ' . (int) $c['notice_days'] . ' dias' : ''), Ui::badge($sl, $sc), Contract::url((int) $c['id']), $sc];
        }
    }
    $autoH = Health::auto($acc);
    $effH = Health::effective($hrow, $autoH);
    $wH = Settings::weights();
    $dimItems = [];
    foreach (Health::DIMENSIONS as $k => [$label]) {
        [$n, $origin] = $effH[$k];
        $dimItems[] = [$label . ' · peso ' . round($wH[$k] * 100) . '%', $origin === 'manual' ? 'Nota informada pelo CSM' : ($origin === 'auto' ? 'Automática: ' . ($autoH[$k][1] ?? '') : 'Sem nota ainda'),
            $n === null ? '—' : '<b>' . number_format($n, 1, ',', '') . '</b>', '', $n === null ? '#64748b' : ($n >= 4 ? '#22c55e' : ($n >= 3 ? '#f59e0b' : '#ef4444'))];
    }
    Drawer::add('k-health', 'Health Score', 'ti-heartbeat', $hc, Drawer::list($dimItems, 'Seis notas de 1 a 5. Score = (média ponderada − 1) ÷ 4 × 100.', 'Score', Ui::score(isset($hrow['score']) ? (float) $hrow['score'] : null, $status))
        . (!empty($hrow['critical']) ? "<div class='alert alert-danger mt-2'><div>Alerta crítico marcado: a conta fica Vermelha.</div></div>" : '')
        . Drawer::actions([['Editar a avaliação', '#c360-health', 'ti-pencil', 'btn-primary']]));
    Drawer::add('k-arr', 'Receita anual (ARR)', 'ti-coin', '#3b82f6', Drawer::list($cItems, 'Contratos da conta. O ARR conta só os ativos.', 'ARR (ativos)', Ui::money($arr), 'Nenhum contrato.')
        . Drawer::actions(array_filter([Account::canCreate() ? ['Novo contrato', Contract::url(0, $id), 'ti-plus', 'btn-primary'] : null])));
    Drawer::add('k-next', 'Próximo vencimento', 'ti-calendar-time', '#f59e0b', Drawer::list($nItems, 'Contratos ativos com data de término, do mais próximo para o mais distante.', '', '', 'Nenhum contrato ativo com vigência definida.'));
    Drawer::add('k-prio', 'Prioridade ' . substr(Health::QUADRANTS[$quad][0], 0, 2), 'ti-target-arrow', Health::QUADRANTS[$quad][2], Drawer::lead('Matriz impacto financeiro × risco do Health Score.')
        . Drawer::item(Health::QUADRANTS[$quad][0], Health::QUADRANTS[$quad][1], '', '', Health::QUADRANTS[$quad][2])
        . Drawer::item('Impacto', 'Alto quando a receita anual é maior ou igual a R$ ' . number_format(Settings::int('high_revenue'), 0, ',', '.'), Ui::money($arr, true), '', '#3b82f6')
        . Drawer::item('Risco', 'Alto quando o Health Score é Amarelo ou Vermelho', Ui::badge(Health::STATUSES[$status][0], $hc), '', $hc));
    $cov = $acc['abc'] !== '' ? Account::CLASSES[$acc['abc']] : null;
    Drawer::add('k-cov', 'Cobertura', 'ti-users-group', '#6366f1', Drawer::lead('Modelo de cobertura do Customer Success.') . ($cov ? Drawer::item($cov[0], $cov[1], '', '', '#6366f1') : Drawer::item('Sem classe', 'Defina a classe ABC nos dados da conta.', '', '', '#64748b'))
        . Drawer::item('CSM', Ui::userName((int) $acc['users_id_csm']), '', '', '#6366f1') . Drawer::item('Executivo comercial', Ui::userName((int) $acc['users_id_commercial']), '', '', '#6366f1')
        . Drawer::item('QBR', 'Último: ' . Ui::date($acc['qbr_last']) . ' · Próximo: ' . Ui::date($acc['qbr_next']), '', '', '#6366f1'));
    echo "<div class='c360-kpis mb-3'>"
        . Ui::kpi('Health Score', Ui::score(isset($hrow['score']) ? (float) $hrow['score'] : null, $status) . ' ' . Ui::badge(Health::STATUSES[$status][0] . (!empty($hrow['critical']) ? ' · crítico' : ''), $hc), '', $hc, 'k-health')
        . Ui::kpi('Receita anual (ARR)', Ui::money($arr, true), 'MRR ' . strip_tags(Ui::money($arr / 12, true)), '#3b82f6', 'k-arr')
        . Ui::kpi('Próximo vencimento', $next ? Ui::date($next) : '—', $nextDays !== null ? ($nextDays < 0 ? 'vencido há ' . abs($nextDays) . ' dias' : 'em ' . $nextDays . ' dias') : 'sem contrato com vigência', $nextDays !== null && $nextDays <= 90 ? '#f59e0b' : '#3b82f6', 'k-next')
        . Ui::kpi('Prioridade', Ui::e(substr(Health::QUADRANTS[$quad][0], 0, 2)), Health::QUADRANTS[$quad][1], Health::QUADRANTS[$quad][2], 'k-prio')
        . Ui::kpi('Cobertura', Ui::e($acc['abc'] !== '' ? Account::CLASSES[$acc['abc']][1] : '—'), $acc['abc'] !== '' ? Account::CLASSES[$acc['abc']][0] : 'defina a classe ABC', '#6366f1', 'k-cov')
        . '</div>';
}

// ---------------------------------------------------------------- dados da conta
echo "<form method='post' action='" . Ui::e($self) . "' class='card mb-3'><input type='hidden' name='action' value='save_account'><div class='card-header'><h3 class='card-title'>Dados da conta</h3></div><div class='card-body'><div class='row g-3'>";
echo Ui::field('Nome do cliente *', Ui::input('name', $v('name'), 'text', "required maxlength='255' $dis"), 'col-md-5');
echo Ui::field('CNPJ', Ui::input('cnpj', Account::cnpjMask($v('cnpj')) === '—' ? '' : Account::cnpjMask($v('cnpj')), 'text', "placeholder='só números ou com máscara' $dis"), 'col-md-3');
echo Ui::field('Grupo econômico', Ui::input('group_name', $v('group_name'), 'text', "maxlength='255' $dis"), 'col-md-4');
echo Ui::field('Segmento', Ui::input('segment', $v('segment'), 'text', "$dis"), 'col-md-3');
echo Ui::field('Classe ABC', Ui::select('abc', array_map(fn ($c) => $c[0], Account::CLASSES), $v('abc'), $dis, 'Sem classe'), 'col-md-3');
echo Ui::field('Fabricante principal', Ui::input('manufacturer', $v('manufacturer'), 'text', "$dis"), 'col-md-3');
echo Ui::field('Situação', Ui::select('status', array_map(fn ($s) => $s[0], Account::STATUSES), $v('status') ?: 'ativo', $dis), 'col-md-3');
echo Ui::field('CSM responsável', Ui::select('users_id_csm', Ui::users(), $v('users_id_csm') ?: '', $dis, '—'), 'col-md-3');
echo Ui::field('Executivo comercial', Ui::select('users_id_commercial', Ui::users(), $v('users_id_commercial') ?: '', $dis, '—'), 'col-md-3');
echo Ui::field('Entidade do GLPI (chamados e CSAT)', Ui::select('customer_entity', Ui::entities(), $v('customer_entity') ?: '', $dis, 'Sem entidade'), 'col-md-6');
echo Ui::field('Contato (nome)', Ui::input('contact_name', $v('contact_name'), 'text', "$dis"), 'col-md-4');
echo Ui::field('Contato (e-mail)', Ui::input('contact_email', $v('contact_email'), 'email', "$dis"), 'col-md-4');
echo Ui::field('Contato (telefone)', Ui::input('contact_phone', $v('contact_phone'), 'text', "$dis"), 'col-md-4');
echo Ui::field('Em CS desde', Ui::input('cs_since', $v('cs_since'), 'date', $dis), 'col-md-3');
echo Ui::field('Último QBR', Ui::input('qbr_last', $v('qbr_last'), 'date', $dis), 'col-md-3');
echo Ui::field('Próximo QBR', Ui::input('qbr_next', $v('qbr_next'), 'date', $dis), 'col-md-3');
echo "<div class='col-12'><label class='form-label'>Plano de sucesso (Joint Action Plan: resultado desejado, papéis do CSM e do SDM/NOC, marcos)</label><textarea class='form-control' name='success_plan' rows='4' $dis>" . Ui::e($v('success_plan')) . '</textarea></div>';
echo '</div></div>';
if ($canEdit) {
    echo "<div class='card-footer text-end'><button class='btn btn-primary'><i class='ti ti-device-floppy me-1'></i>Salvar conta</button></div>";
}
Html::closeForm();

if (!$acc) {
    echo '</div>';
    Menu::footer();
    return;
}

// ---------------------------------------------------------------- Health Score
$hrow = Health::row($id);
$auto = Health::auto($acc);
$eff = Health::effective($hrow, $auto);
[$score, $hstatus] = Health::calc($eff, (bool) ($hrow['critical'] ?? 0));
$w = Settings::weights();
echo "<form id='c360-health' method='post' action='" . Ui::e($self) . "' class='card mb-3'><input type='hidden' name='action' value='save_health'><div class='card-header'><h3 class='card-title'>Health Score</h3>"
    . "<div class='card-actions'>" . Ui::score($score, $hstatus) . '</div></div>';
echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Dimensão</th><th>Peso</th><th>Nota em uso</th><th>De onde vem</th><th>Sua nota (1 a 5)</th></tr></thead><tbody>";
foreach (Health::DIMENSIONS as $k => [$label, $about, $n1, $n3, $n5]) {
    [$n, $origin] = $eff[$k];
    $manual = $hrow['n_' . $k] ?? '';
    $why = isset($auto[$k]) ? $auto[$k][1] : '';
    echo '<tr><td><b>' . Ui::e($label) . '</b><div class="small text-secondary">' . Ui::e($about) . '</div><div class="small text-secondary"><b>1</b> ' . Ui::e($n1) . ' · <b>3</b> ' . Ui::e($n3) . ' · <b>5</b> ' . Ui::e($n5) . '</div></td>'
        . '<td>' . round($w[$k] * 100) . '%</td><td>' . ($n === null ? '<span class="text-secondary">sem nota</span>' : '<b>' . number_format($n, 1, ',', '') . '</b>') . '</td>'
        . '<td>' . ($origin === 'manual' ? Ui::badge('Informada pelo CSM', '#6366f1') : ($origin === 'auto' ? Ui::badge('Automática', '#0ea5e9') : '')) . ($why !== '' ? '<div class="small text-secondary">' . Ui::e($why) . '</div>' : '') . '</td>'
        . "<td style='width:150px'><input class='form-control' type='number' step='0.5' min='1' max='5' name='n[" . Ui::e($k) . "]' value='" . Ui::e($manual !== null && $manual !== '' ? rtrim(rtrim((string) $manual, '0'), '.') : '') . "' placeholder='" . (isset($auto[$k]) && $auto[$k][0] !== null ? 'auto ' . $auto[$k][0] : '') . "' $dis></td></tr>";
}
echo '</tbody></table></div><div class="card-body"><div class="row g-3">';
echo "<div class='col-md-3'><label class='form-check'><input class='form-check-input' type='checkbox' name='critical' value='1'" . (!empty($hrow['critical']) ? ' checked' : '') . " $dis><span class='form-check-label'>Alerta crítico (força Vermelho)</span></label></div>";
echo "<div class='col-md-9'><label class='form-label'>Observações</label><input class='form-control' name='comment' maxlength='2000' value='" . Ui::e($hrow['comment'] ?? '') . "' $dis></div>";
echo '</div><div class="small text-secondary mt-2">Score = (média ponderada − 1) ÷ 4 × 100. Verde a partir de ' . Settings::int('green_min') . ', Amarelo a partir de ' . Settings::int('yellow_min')
    . '. Deixe a nota em branco para usar a automática (quando existir). São necessárias as seis notas para calcular.</div>';
$hist = Health::history($id);
if (count($hist) > 1) {
    echo "<div class='mt-2 small'><b>Histórico:</b> ";
    foreach ($hist as $h) {
        echo Ui::badge(date('d/m', strtotime($h['date_creation'])) . ' · ' . number_format((float) $h['score'], 0), Health::STATUSES[$h['status']][1] ?? '#64748b') . ' ';
    }
    echo '</div>';
}
echo '</div>';
if ($canEdit) {
    echo "<div class='card-footer text-end'><button class='btn btn-primary'><i class='ti ti-heartbeat me-1'></i>Salvar avaliação</button></div>";
}
Html::closeForm();
if ($canEdit) {
    echo "<form method='post' action='" . Ui::e($self) . "' class='mb-3 text-end'><input type='hidden' name='action' value='refresh_health'><button class='btn btn-outline-secondary btn-sm'><i class='ti ti-refresh me-1'></i>Recalcular notas automáticas agora</button>";
    Html::closeForm();
}

// ---------------------------------------------------------------- contratos
$contracts = Contract::forAccount($id);
echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Contratos</h3><div class='card-actions'>" . (Account::canCreate() ? Ui::button('Novo contrato', Contract::url(0, $id), 'ti-plus', 'btn-sm btn-primary') : '') . '</div></div>';
echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Contrato</th><th>Origem</th><th>Vigência</th><th>ARR</th><th>Itens</th><th>Situação</th></tr></thead><tbody>";
foreach ($contracts as $c) {
    [$sl, $sc] = Contract::situation($c);
    $nItems = countElementsInTable('glpi_plugin_customer360_items', ['plugin_customer360_contracts_id' => $c['id']]);
    echo '<tr><td><a href="' . Ui::e(Contract::url((int) $c['id'])) . '"><b>' . Ui::e($c['number']) . '</b></a><div class="small text-secondary">' . Ui::e(Contract::TYPES[$c['type']] ?? '') . ($c['manufacturer'] ? ' · ' . Ui::e($c['manufacturer']) : '') . '</div></td>'
        . '<td>' . Ui::e(Contract::SOURCES[$c['source']] ?? '') . '</td><td>' . Ui::date($c['date_begin']) . ' a ' . Ui::date($c['date_end']) . '</td><td>' . Ui::money($c['value_annual']) . '</td><td>' . $nItems . '</td><td>' . Ui::badge($sl, $sc) . '</td></tr>';
}
if (!$contracts) {
    echo "<tr><td colspan='6' class='text-secondary'>Nenhum contrato. Cadastre, importe do RM ou crie a partir de uma venda ganha no CRM.</td></tr>";
}
echo '</tbody></table></div></div>';

// ---------------------------------------------------------------- satisfação e atendimento
$ids = Account::entityIds($acc);
echo "<div class='row g-3 mb-3'><div class='col-lg-6'><div class='card h-100'><div class='card-header'><h3 class='card-title'>Satisfação (CSAT / NPS)</h3></div><div class='card-body'>";
if (!$ids) {
    echo "<div class='text-secondary'>Ligue uma entidade do GLPI à conta (campo acima) para trazer as pesquisas de satisfação dos chamados desse cliente.</div>";
} else {
    $cs = Csat::summary($ids, Settings::int('csat_days'));
    if (!$cs['available']) {
        echo "<div class='text-secondary'>O plugin Satisfação não está instalado neste GLPI.</div>";
    } else {
        $cm = array_map(fn ($c) => [str_repeat('★', (int) $c['score']) . str_repeat('☆', max(0, 5 - (int) $c['score'])), Ui::date($c['date_answered']), '', '', (int) $c['score'] <= 2 ? '#ef4444' : '#22c55e'], $cs['comments']);
        Drawer::add('k-csat', 'Satisfação (CSAT / NPS)', 'ti-mood-smile', '#8b5cf6', Drawer::lead('Pesquisas respondidas nos últimos ' . Settings::int('csat_days') . ' dias pelos chamados deste cliente.')
            . Drawer::item('CSAT médio', $cs['responses'] . ' resposta(s)', $cs['avg'] !== null ? '<b>' . number_format($cs['avg'], 2, ',', '') . '</b> / 5' : '—', '', '#8b5cf6')
            . Drawer::item('Satisfeitos (notas 4 e 5)', '', $cs['pct_sat'] !== null ? $cs['pct_sat'] . '%' : '—', '', '#22c55e')
            . Drawer::item('NPS', $cs['nps_n'] . ' resposta(s)', $cs['nps'] !== null ? (string) $cs['nps'] : '—', '', '#0ea5e9')
            . Drawer::item('Pesquisas enviadas', $cs['sent'] ? round(100 * $cs['responses'] / max(1, $cs['sent'])) . '% responderam' : '', (string) $cs['sent'], '', '#64748b')
            . Drawer::section('Comentários recentes') . Drawer::list(array_map(fn ($c, $o) => [$o['comment'], $c[0] . ' · ' . $c[1], '', '', $c[4]], $cm, $cs['comments']), '', '', '', 'Nenhum comentário.'));
        echo "<div class='c360-kpis c360-kpis-sm'>" . Ui::kpi('CSAT médio', $cs['avg'] !== null ? number_format($cs['avg'], 2, ',', '') . ' / 5' : '—', $cs['responses'] . ' resposta(s) em ' . Settings::int('csat_days') . ' dias', '#8b5cf6', 'k-csat')
            . Ui::kpi('Satisfeitos', $cs['pct_sat'] !== null ? $cs['pct_sat'] . '%' : '—', 'notas 4 e 5', '#22c55e', 'k-csat')
            . Ui::kpi('NPS', $cs['nps'] !== null ? (string) $cs['nps'] : '—', $cs['nps_n'] . ' resposta(s)', '#0ea5e9', 'k-csat')
            . Ui::kpi('Pesquisas enviadas', (string) $cs['sent'], $cs['sent'] ? round(100 * $cs['responses'] / max(1, $cs['sent'])) . '% responderam' : '', '#64748b', 'k-csat') . '</div>';
        foreach ($cs['comments'] as $cm) {
            echo "<div class='c360-note'><span class='c360-stars'>" . str_repeat('★', (int) $cm['score']) . str_repeat('☆', max(0, 5 - (int) $cm['score'])) . '</span> '
                . Ui::e($cm['comment']) . "<div class='small text-secondary'>" . Ui::date($cm['date_answered']) . '</div></div>';
        }
        if ($cs['responses'] < Settings::int('csat_min')) {
            echo "<div class='small text-secondary mt-2'>Menos de " . Settings::int('csat_min') . ' respostas: o CSAT ainda não entra sozinho no Health Score.</div>';
        }
    }
}
echo '</div></div></div>';

echo "<div class='col-lg-6'><div class='card h-100'><div class='card-header'><h3 class='card-title'>Atendimento (chamados)</h3></div><div class='card-body'>";
if (!$ids) {
    echo "<div class='text-secondary'>Ligue uma entidade do GLPI à conta para ver chamados e SLA.</div>";
} else {
    $sv = Service::summary($ids, Settings::int('sla_days'));
    $tk = array_map(fn ($t) => ['#' . (int) $t['id'] . ' · ' . $t['name'], 'Aberto em ' . Ui::date($t['date']) . ($t['time_to_resolve'] ? ' · prazo ' . Ui::date($t['time_to_resolve']) : ''), $t['time_to_resolve'] && $t['time_to_resolve'] < date('Y-m-d H:i:s') ? Ui::badge('vencido', '#ef4444') : '',
        $CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . (int) $t['id'], $t['time_to_resolve'] && $t['time_to_resolve'] < date('Y-m-d H:i:s') ? '#ef4444' : '#3b82f6'], $sv['recent']);
    Drawer::add('k-svc', 'Atendimento (chamados)', 'ti-headset', '#0ea5e9', Drawer::lead('SLA dos chamados resolvidos nos últimos ' . Settings::int('sla_days') . ' dias e chamados ainda abertos.')
        . Drawer::item('SLA cumprido', $sv['sla_ok'] . ' de ' . $sv['sla_n'] . ' chamados com SLA', $sv['sla_pct'] !== null ? $sv['sla_pct'] . '%' : '—', '', '#0ea5e9')
        . Drawer::item('Chamados resolvidos', 'no período', (string) $sv['total'], '', '#22c55e') . Drawer::section('Abertos agora (' . $sv['open'] . ')') . Drawer::list($tk, '', '', '', 'Nenhum chamado aberto.'));
    echo "<div class='c360-kpis c360-kpis-sm'>" . Ui::kpi('SLA cumprido', $sv['sla_pct'] !== null ? $sv['sla_pct'] . '%' : '—', $sv['sla_n'] . ' chamado(s) com SLA em ' . Settings::int('sla_days') . ' dias', '#0ea5e9', 'k-svc')
        . Ui::kpi('Chamados abertos', (string) $sv['open'], $sv['overdue'] . ' com prazo vencido', $sv['overdue'] ? '#ef4444' : '#0ea5e9', 'k-svc')
        . Ui::kpi('Resolvidos no período', (string) $sv['total'], '', '#22c55e', 'k-svc') . '</div>';
    if ($sv['recent']) {
        echo "<table class='table table-sm'><tbody>";
        foreach ($sv['recent'] as $t) {
            echo '<tr><td><a href="' . Ui::e($CFG_GLPI['root_doc'] . '/front/ticket.form.php?id=' . (int) $t['id']) . '" target="_blank">#' . (int) $t['id'] . '</a></td><td>' . Ui::e($t['name']) . '</td><td class="text-secondary">' . Ui::date($t['date']) . '</td></tr>';
        }
        echo '</tbody></table>';
    }
}
echo '</div></div></div></div>';

// ---------------------------------------------------------------- CRM
echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Oportunidades no CRM</h3></div>";
if (!Crm::available()) {
    echo "<div class='card-body text-secondary'>O plugin CRM não está ativo neste GLPI.</div>";
} else {
    $opps = Crm::forAccount($acc);
    echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Oportunidade</th><th>Situação</th><th>Valor</th><th>Fechada em</th></tr></thead><tbody>";
    foreach ($opps as $o) {
        $st = [1 => ['Aberta', '#3b82f6'], 2 => ['Ganha', '#22c55e'], 3 => ['Perdida', '#ef4444']][(int) $o['status']] ?? ['—', '#64748b'];
        echo '<tr><td><a href="' . Ui::e(Crm::oppUrl((int) $o['id'])) . '" target="_blank">' . Ui::e($o['subject'] ?: ($o['name'] ?: '#' . $o['id'])) . '</a></td><td>' . Ui::badge($st[0], $st[1]) . '</td><td>' . Ui::money($o['value']) . '</td><td>' . Ui::date($o['date_closed']) . '</td></tr>';
    }
    if (!$opps) {
        echo "<tr><td colspan='4' class='text-secondary'>Nenhuma oportunidade do CRM com este CNPJ" . ($acc['cnpj'] ? '' : ' (a conta não tem CNPJ; a busca usou só o nome)') . '.</td></tr>';
    }
    echo '</tbody></table></div>';
}
echo '</div>';

// ---------------------------------------------------------------- plano de ação
$acts = iterator_to_array($DB->request(['FROM' => $act, 'WHERE' => ['plugin_customer360_accounts_id' => $id], 'ORDER' => 'id DESC', 'LIMIT' => 60]), false);
// abertas primeiro, pelo prazo; concluídas depois
usort($acts, fn ($x, $y) => [(bool) $x['done_at'], $x['due'] ?: '9999-12-31'] <=> [(bool) $y['done_at'], $y['due'] ?: '9999-12-31']);
$kinds = ['acao' => 'Ação', 'qbr' => 'QBR', 'ebr' => 'EBR', 'checkin' => 'Check-in', 'risco' => 'Mitigação de risco'];
echo "<div class='card mb-4'><div class='card-header'><h3 class='card-title'>Plano de ação do CSM</h3></div>";
echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Tipo</th><th>Ação</th><th>Responsável</th><th>Prazo</th><th></th></tr></thead><tbody>";
foreach ($acts as $a) {
    $late = !$a['done_at'] && $a['due'] && $a['due'] < date('Y-m-d');
    echo '<tr class="' . ($a['done_at'] ? 'text-secondary' : '') . '"><td>' . Ui::badge($kinds[$a['kind']] ?? 'Ação', '#6366f1') . '</td><td>' . ($a['done_at'] ? '<s>' . Ui::e($a['text']) . '</s>' : Ui::e($a['text'])) . '</td><td>'
        . Ui::e(Ui::userName((int) $a['users_id'])) . '</td><td>' . ($late ? '<span class="text-danger">' . Ui::date($a['due']) . ' (atrasada)</span>' : Ui::date($a['due'])) . '</td><td class="text-end">';
    if ($canEdit) {
        echo "<form method='post' action='" . Ui::e($self) . "' class='d-inline'><input type='hidden' name='aid' value='" . (int) $a['id'] . "'>"
            . (!$a['done_at'] ? "<button name='action' value='done_action' class='btn btn-sm btn-outline-success' title='Concluir'><i class='ti ti-check'></i></button> " : '')
            . "<button name='action' value='del_action' class='btn btn-sm btn-outline-danger' title='Excluir'><i class='ti ti-trash'></i></button>";
        Html::closeForm();
    }
    echo '</td></tr>';
}
if (!$acts) {
    echo "<tr><td colspan='5' class='text-secondary'>Nenhuma ação registrada.</td></tr>";
}
echo '</tbody></table></div>';
if ($canEdit) {
    echo "<form method='post' action='" . Ui::e($self) . "' class='card-body border-top'><input type='hidden' name='action' value='add_action'><div class='row g-2 align-items-end'>"
        . Ui::field('Tipo', Ui::select('kind', $kinds, 'acao'), 'col-md-2') . Ui::field('Ação *', Ui::input('text', '', 'text', "required maxlength='500'"), 'col-md-5')
        . Ui::field('Responsável', Ui::select('users_id', Ui::users(), (int) Session::getLoginUserID()), 'col-md-2') . Ui::field('Prazo', Ui::input('due', '', 'date'), 'col-md-2')
        . "<div class='col-md-1'><button class='btn btn-primary w-100'><i class='ti ti-plus'></i></button></div></div>";
    Html::closeForm();
}
echo '</div>';

echo '</div>';
Menu::footer();
