<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Churn;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Crm;
use GlpiPlugin\Customer360\Drawer;
use GlpiPlugin\Customer360\Health;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Renewal;
use GlpiPlugin\Customer360\Ui;

Menu::guard();
global $DB;
$self = Menu::url('/front/renovacoes.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Menu::guard(true);
    $rid = (int) ($_POST['rid'] ?? 0);
    $go = $self;
    try {
        switch ((string) ($_POST['action'] ?? '')) {
            case 'stage':
                Renewal::setStage($rid, (string) ($_POST['stage'] ?? ''));
                break;
            case 'owner':
                $DB->update(Renewal::getTable(), ['users_id_owner' => (int) ($_POST['owner'] ?? 0), 'date_mod' => date('Y-m-d H:i:s')], ['id' => $rid]);
                break;
            case 'crm':
                $opp = Crm::createRenewal($rid);
                Session::addMessageAfterRedirect('Oportunidade de renovação criada no CRM (#' . $opp . ').', false, INFO);
                break;
            case 'renewed':
                $new = Renewal::close($rid, 'renovado', Ui::parseMoney((string) ($_POST['value'] ?? '0')));
                Session::addMessageAfterRedirect('Renovação registrada. Revise a vigência e o valor do novo contrato e clique em "Salvar contrato".', false, INFO);
                $go = Contract::url($new) . '&novo=1';
                break;
            case 'lost':
                Renewal::close($rid, 'perdido', 0.0, trim((string) ($_POST['reason'] ?? '')), (string) ($_POST['reason_code'] ?? ''));
                Session::addMessageAfterRedirect('Renovação marcada como perdida.', false, INFO);
                break;
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

Menu::header('Renovações', 'renovacoes');
$canEdit = Account::canUpdate();
$open = Renewal::openList();
$wonIds = Crm::renewalsWon();
$health = array_column(iterator_to_array($DB->request(['SELECT' => ['plugin_customer360_accounts_id AS aid', 'status'], 'FROM' => Health::TABLE]), false), 'status', 'aid');
$rates = Renewal::rates(12);

$closedRows = iterator_to_array($DB->request(['FROM' => Renewal::getTable(), 'WHERE' => ['stage' => ['renovado', 'perdido']], 'ORDER' => 'closed_at DESC', 'LIMIT' => 30]), false);
$ci = array_map(fn ($r) => [Account::get((int) $r['plugin_customer360_accounts_id'])['name'] ?? '—', ($r['stage'] === 'renovado' ? 'Renovado' : 'Perdido') . ' em ' . Ui::date($r['closed_at']) . ($r['reason'] ? ' · ' . $r['reason'] : ''),
    'ATR ' . Ui::money($r['atr'], true) . '<div>renovado ' . Ui::money($r['renewed_value'], true) . '</div>', Account::url((int) $r['plugin_customer360_accounts_id']), $r['stage'] === 'renovado' ? '#22c55e' : '#64748b'], $closedRows);
$oi = array_map(fn ($r) => [$r['account']['name'], $r['contract']['number'] . ' · vence em ' . Ui::date($r['contract']['date_end']) . ' · ' . Renewal::STAGES[$r['stage']][0], Ui::money($r['atr'], true), Contract::url((int) $r['contract']['id']), Renewal::STAGES[$r['stage']][2]], $open);
Drawer::add('open', 'Renovações em aberto', 'ti-refresh', '#3b82f6', Drawer::list($oi, 'Da mais próxima para a mais distante.', 'ATR em aberto', Ui::money(array_sum(array_column($open, 'atr'))), 'Nenhuma renovação em aberto.'));
foreach (['grr' => ['GRR (12 meses)', 'Valor retido ÷ ATR: só a receita original renovada.'], 'nrr' => ['NRR (12 meses)', 'Valor renovado ÷ ATR, com expansão e contração.'], 'rate' => ['Taxa de renovação', 'Renovadas ÷ (renovadas + perdidas).']] as $k => [$t, $lead]) {
    Drawer::add($k, $t, 'ti-chart-line', '#0ea5e9', Drawer::list($ci, $lead, 'Renovações fechadas', (string) count($ci), 'Nenhuma renovação fechada ainda.'));
}
echo "<div class='c360-dash'>";
echo Ui::title('Renovações', 'Pipeline de renovação por ATR (valor anual disponível para renovar), com a cadência D-90 Mapear, D-60 Propor e D-30 Fechar. Clique nos cartões para ver os detalhes.');
echo "<div class='c360-kpis mb-3'>"
    . Ui::kpi('Em aberto', (string) count($open), Ui::money(array_sum(array_column($open, 'atr')), true) . ' de ATR', '#3b82f6', 'open')
    . Ui::kpi('GRR (12 meses)', $rates['grr'] !== null ? $rates['grr'] . '%' : '—', 'valor retido ÷ ATR', '#0ea5e9', 'grr')
    . Ui::kpi('NRR (12 meses)', $rates['nrr'] !== null ? $rates['nrr'] . '%' : '—', 'valor renovado ÷ ATR', '#0ea5e9', 'nrr')
    . Ui::kpi('Taxa de renovação', $rates['rate'] !== null ? $rates['rate'] . '%' : '—', $rates['won'] . ' renovadas · ' . $rates['lost'] . ' perdidas', '#22c55e', 'rate') . '</div>';

foreach (Renewal::OPEN as $stage) {
    [$label, $hint, $color] = Renewal::STAGES[$stage];
    $rows = array_values(array_filter($open, fn ($r) => $r['stage'] === $stage));
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>" . Ui::badge($label, $color) . " <span class='ms-2 small text-secondary'>" . Ui::e($hint) . '</span></h3><div class="card-actions">' . count($rows) . ' · ' . Ui::money(array_sum(array_column($rows, 'atr')), true) . '</div></div>';
    echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Conta / contrato</th><th>Vence</th><th>ATR</th><th>Health</th><th>Responsável</th><th>CRM</th><th class='text-end'>Ações</th></tr></thead><tbody>";
    foreach ($rows as $r) {
        $c = $r['contract'];
        $a = $r['account'];
        $d = Contract::daysLeft($c);
        $hs = $health[$a['id']] ?? 'sem';
        $won = in_array((int) $r['id'], $wonIds, true);
        Drawer::add('r-' . $r['id'], $a['name'], 'ti-refresh', $color, Drawer::lead($hint)
            . Drawer::item('Contrato ' . $c['number'], 'Vence em ' . Ui::date($c['date_end']) . ($d !== null ? ' (' . $d . ' dias)' : ''), Ui::money($r['atr']), Contract::url((int) $c['id']), $color)
            . Drawer::item('Health Score', 'Situação atual da conta', Ui::badge(Health::STATUSES[$hs][0], Health::STATUSES[$hs][1]), Account::url((int) $a['id']), Health::STATUSES[$hs][1])
            . Drawer::item('Responsável', Ui::userName((int) $r['users_id_owner']), '', '', '#6366f1')
            . ((int) $r['crm_conversas_id'] ? Drawer::item('Oportunidade no CRM', '#' . (int) $r['crm_conversas_id'], $won ? Ui::badge('ganha', '#22c55e') : '', Crm::oppUrl((int) $r['crm_conversas_id']), '#22c55e') : '')
            . Drawer::actions([['Ver conta 360°', Account::url((int) $a['id']), 'ti-building-community', 'btn-primary'], ['Abrir contrato', Contract::url((int) $c['id']), 'ti-file-text', 'btn-outline-secondary']]));
        echo '<tr><td><a href="' . Ui::e(Account::url((int) $a['id'])) . '"><b>' . Ui::e($a['name']) . '</b></a> <button type="button" class="btn btn-sm btn-ghost-secondary" data-drawer="r-' . (int) $r['id'] . '" title="Resumo"><i class="ti ti-layout-sidebar-right"></i></button><div class="small"><a href="' . Ui::e(Contract::url((int) $c['id'])) . '">' . Ui::e($c['number']) . '</a></div></td>'
            . '<td>' . Ui::date($c['date_end']) . '<div class="small ' . ($d !== null && $d < 0 ? 'text-danger' : 'text-secondary') . '">' . ($d === null ? '' : ($d < 0 ? 'vencido há ' . abs($d) . ' d' : 'faltam ' . $d . ' d')) . '</div></td>'
            . '<td>' . Ui::money($r['atr']) . '</td><td>' . Ui::badge(Health::STATUSES[$hs][0], Health::STATUSES[$hs][1]) . '</td><td>';
        if ($canEdit) {
            echo "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='owner'><input type='hidden' name='rid' value='" . (int) $r['id'] . "'>"
                . Ui::select('owner', Ui::users(), (int) $r['users_id_owner'] ?: '', "data-autosubmit='1' style='min-width:140px'", '—');
            Html::closeForm();
        } else {
            echo Ui::e(Ui::userName((int) $r['users_id_owner']));
        }
        echo '</td><td>';
        if ((int) $r['crm_conversas_id'] && Crm::available()) {
            echo '<a href="' . Ui::e(Crm::oppUrl((int) $r['crm_conversas_id'])) . '" target="_blank">#' . (int) $r['crm_conversas_id'] . '</a>' . ($won ? ' ' . Ui::badge('ganha', '#22c55e') : '');
        } elseif ($canEdit && Crm::available()) {
            echo "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='crm'><input type='hidden' name='rid' value='" . (int) $r['id'] . "'><button class='btn btn-sm btn-outline-primary'><i class='ti ti-message-circle me-1'></i>Criar no CRM</button>";
            Html::closeForm();
        } else {
            echo '—';
        }
        echo '</td><td class="text-end">';
        if ($canEdit) {
            echo "<div class='d-flex gap-1 justify-content-end flex-wrap'>";
            echo "<form method='post' action='" . Ui::e($self) . "' class='d-flex gap-1'><input type='hidden' name='action' value='stage'><input type='hidden' name='rid' value='" . (int) $r['id'] . "'>"
                . Ui::select('stage', array_map(fn ($s) => $s[0], array_intersect_key(Renewal::STAGES, array_flip(Renewal::OPEN))), $r['stage'], "data-autosubmit='1'");
            Html::closeForm();
            echo "<details class='c360-pop'><summary class='btn btn-sm btn-success'>Renovou</summary><form method='post' action='" . Ui::e($self) . "' class='c360-pop-body'><input type='hidden' name='action' value='renewed'><input type='hidden' name='rid' value='" . (int) $r['id'] . "'>"
                . "<label class='form-label'>Valor anual renovado (R$)</label><input class='form-control mb-2' name='value' required value='" . Ui::e(number_format((float) $r['atr'], 2, ',', '.')) . "'><button class='btn btn-success btn-sm'>Registrar renovação</button>";
            Html::closeForm();
            echo '</details>';
            echo "<details class='c360-pop'><summary class='btn btn-sm btn-outline-danger'>Perdeu</summary><form method='post' action='" . Ui::e($self) . "' class='c360-pop-body'><input type='hidden' name='action' value='lost'><input type='hidden' name='rid' value='" . (int) $r['id'] . "'>"
                . "<label class='form-label'>Motivo do churn</label>" . Ui::select('reason_code', Churn::REASONS, '', 'required', 'Escolha o motivo') . "<label class='form-label mt-2'>Observação</label><input class='form-control mb-2' name='reason' maxlength='255' placeholder='detalhe (opcional)'><button class='btn btn-danger btn-sm'>Marcar como perdida</button>";
            Html::closeForm();
            echo '</details></div>';
        }
        echo '</td></tr>';
    }
    if (!$rows) {
        echo "<tr><td colspan='7' class='text-secondary'>Nenhum contrato nesta etapa.</td></tr>";
    }
    echo '</tbody></table></div></div>';
}

// fechadas nos últimos 12 meses
$closed = iterator_to_array($DB->request(['FROM' => Renewal::getTable(), 'WHERE' => ['stage' => ['renovado', 'perdido']], 'ORDER' => 'closed_at DESC', 'LIMIT' => 15]), false);
echo "<div class='card mb-4'><div class='card-header'><h3 class='card-title'>Fechadas recentemente</h3></div><div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Conta</th><th>Resultado</th><th>ATR</th><th>Renovado</th><th>Fechada em</th><th>Motivo</th></tr></thead><tbody>";
foreach ($closed as $r) {
    $a = Account::get((int) $r['plugin_customer360_accounts_id']);
    [$l, , $col] = Renewal::STAGES[$r['stage']];
    echo '<tr><td>' . Ui::e($a['name'] ?? '—') . '</td><td>' . Ui::badge($l, $col) . '</td><td>' . Ui::money($r['atr']) . '</td><td>' . Ui::money($r['renewed_value']) . '</td><td>' . Ui::date($r['closed_at']) . '</td><td>' . Ui::e($r['reason']) . '</td></tr>';
}
if (!$closed) {
    echo "<tr><td colspan='6' class='text-secondary'>Nenhuma renovação fechada ainda.</td></tr>";
}
echo '</tbody></table></div></div>';

echo '</div>';
Menu::footer();
