<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Churn;
use GlpiPlugin\Customer360\Crm;
use GlpiPlugin\Customer360\Drawer;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Renewal;
use GlpiPlugin\Customer360\Ui;

Menu::guard();
global $DB;
$id = (int) ($_REQUEST['id'] ?? 0);
$accountId = (int) ($_REQUEST['account'] ?? 0);
$self = Contract::url($id, $accountId);
$canEdit = Account::canUpdate();

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    Menu::guard(true);
    $action = (string) ($_POST['action'] ?? '');
    $go = $self;
    try {
        switch ($action) {
            case 'save':
                if (!$id && !Account::canCreate()) {
                    throw new RuntimeException('Sem permissão para criar contratos.', 403);
                }
                if ($id && !Account::canFin()) { // quem não vê valores não pode zerá-los ao salvar
                    $cur = Contract::get($id);
                    $_POST['value_annual'] = (string) ($cur['value_annual'] ?? 0);
                    $_POST['value_total'] = (string) ($cur['value_total'] ?? 0);
                }
                $new = Contract::save($_POST + ['source' => $id ? (Contract::get($id)['source'] ?? 'manual') : 'manual'], $id);
                Session::addMessageAfterRedirect('Contrato salvo.', false, INFO);
                $go = Contract::url($new);
                break;
            case 'native':
                Contract::createNative($id);
                Session::addMessageAfterRedirect('Contrato criado no GLPI e ligado a este.', false, INFO);
                break;
            case 'open_renewal':
                $c = Contract::get($id);
                if ($c && Renewal::ensureFor($c)) {
                    Session::addMessageAfterRedirect('Renovação aberta.', false, INFO);
                } else {
                    throw new RuntimeException('Só contratos ativos com data de término têm renovação.', 422);
                }
                break;
            case 'cancel':
                Churn::cancel($id, (string) ($_POST['event_date'] ?? ''), (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''));
                Session::addMessageAfterRedirect('Contrato cancelado e churn registrado.', false, INFO);
                break;
            case 'reduce':
                Churn::reduce($id, Ui::parseMoney((string) ($_POST['value'] ?? '0')), (string) ($_POST['event_date'] ?? ''), (string) ($_POST['reason'] ?? ''), (string) ($_POST['note'] ?? ''));
                Session::addMessageAfterRedirect('Redução registrada: o ARR do contrato foi atualizado.', false, INFO);
                break;
            case 'add_item':
                Contract::saveItem($id, $_POST);
                Session::addMessageAfterRedirect('Item adicionado.', false, INFO);
                break;
            case 'del_item':
                $DB->delete('glpi_plugin_customer360_items', ['id' => (int) ($_POST['item'] ?? 0), 'plugin_customer360_contracts_id' => $id]);
                break;
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($go); // fora do try: no GLPI 12 o redirect é uma exceção
}

$c = $id ? Contract::get($id) : null;
if ($id && !$c) {
    throw new \Glpi\Exception\Http\NotFoundHttpException();
}
if (!$id && !Account::canCreate()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}
$v = fn (string $k, $d = '') => $c[$k] ?? ($k === 'plugin_customer360_accounts_id' ? $accountId : $d);
$dis = $canEdit ? '' : 'disabled';
$accounts = array_column(iterator_to_array($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Account::getTable(), 'ORDER' => 'name']), false), 'name', 'id');

Menu::header($c ? 'Contrato ' . $c['number'] : 'Novo contrato', 'contratos');
echo Ui::title($c ? 'Contrato ' . $c['number'] : 'Novo contrato', 'Vigência, receita, itens/SKU e a ligação com o contrato nativo do GLPI e com o CRM.',
    Ui::button('Contratos', Menu::url('/front/contratos.php'), 'ti-arrow-left', 'btn-outline-secondary'), 'Customer 360 · Contrato');

echo "<div class='c360-dash'>";
if ($c) {
    [$sl, $sc] = Contract::situation($c);
    $d = Contract::daysLeft($c);
    $its = Contract::items($id);
    $itemRows = array_map(fn ($i) => [$i['solution'] ?: $i['sku'], trim(($i['sku'] ? $i['sku'] . ' · ' : '') . rtrim(rtrim(number_format((float) $i['quantity'], 2, ',', ''), '0'), ',') . ' ' . $i['unit']), Ui::money($i['value']), '', '#3b82f6'], $its);
    $histRows = array_map(fn ($h) => [$h['text'], date('d/m/Y H:i', strtotime($h['date_creation'])) . ' · ' . (Ui::userName((int) $h['users_id']) === '—' ? 'sistema' : Ui::userName((int) $h['users_id'])), '', '', '#64748b'], Contract::history('contract', $id));
    $ren = $DB->request(['FROM' => Renewal::getTable(), 'WHERE' => ['plugin_customer360_contracts_id' => $id], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
    Drawer::add('k-sit', 'Situação e histórico', 'ti-history', $sc, Drawer::item(Contract::TYPES[$c['type']] ?? '', 'Origem: ' . (Contract::SOURCES[$c['source']] ?? '') . ($c['origin_id'] ? ' · ID ' . $c['origin_id'] : ''), Ui::badge($sl, $sc), '', $sc)
        . Drawer::section('Histórico (trilha de auditoria)') . Drawer::list($histRows, '', '', '', 'Sem registros.'));
    Drawer::add('k-arr', 'Receita anual e itens', 'ti-coin', '#3b82f6', Drawer::list($itemRows, 'Itens/SKU do contrato.', 'Soma dos itens', Ui::money(Contract::itemsTotal($id)), 'Nenhum item cadastrado.')
        . "<div class='text-secondary small mt-2'>ARR " . Ui::money($c['value_annual']) . ' · MRR ' . strip_tags(Ui::money($c['value_annual'] / 12)) . '</div>');
    Drawer::add('k-total', 'Valor total do contrato', 'ti-report-money', '#6366f1', Drawer::item('Valor total', Contract::PERIODICITY[$c['periodicity']] ?? '', Ui::money($c['value_total']), '', '#6366f1')
        . Drawer::item('Receita anual recorrente', 'Base do ARR e do ATR', Ui::money($c['value_annual']), '', '#3b82f6') . Drawer::item('Soma dos itens', 'Deve bater com o valor do contrato', Ui::money(Contract::itemsTotal($id)), '', '#64748b'));
    Drawer::add('k-venc', 'Vencimento e renovação', 'ti-calendar-time', '#f59e0b', Drawer::item('Término da vigência', $d === null ? 'Sem data' : ($d < 0 ? 'Vencido há ' . abs($d) . ' dias' : 'Faltam ' . $d . ' dias'), Ui::date($c['date_end']), '', '#f59e0b')
        . Drawer::item('Aviso prévio', (int) $c['notice_days'] ? 'O cliente precisa avisar com ' . (int) $c['notice_days'] . ' dias' : 'Não informado', (int) $c['notice_days'] ? (int) $c['notice_days'] . ' d' : '—', '', '#64748b')
        . Drawer::item('Renovação', $ren ? (Renewal::STAGES[$ren['stage']][1]) : 'Ainda não aberta (a rotina abre com ' . GlpiPlugin\Customer360\Settings::int('open_days') . ' dias para vencer)', $ren ? Ui::badge(Renewal::STAGES[$ren['stage']][0], Renewal::STAGES[$ren['stage']][2]) : '', Menu::url('/front/renovacoes.php'), '#f59e0b'));
    $missing = array_filter([!$c['date_begin'] ? 'início da vigência' : '', !$c['date_end'] ? 'término da vigência' : '', !(int) $c['notice_days'] ? 'aviso prévio' : '', !$its ? 'itens/SKU' : '']);
    if ($missing && $canEdit) {
        echo "<div class='c360-todo'><i class='ti ti-pencil me-1'></i><b>Falta completar este contrato:</b> " . Ui::e(implode(', ', $missing)) . '. Preencha os campos abaixo e clique em <b>Salvar contrato</b> (botão no fim do formulário)'
            . ($its ? '' : '; os itens são adicionados na seção “Itens do contrato” logo depois') . '. <a href="#c360-save">Ir para o botão</a>.</div>';
    }
    echo "<div class='c360-kpis mb-3'>" . Ui::kpi('Situação', Ui::badge($sl, $sc), 'clique para ver o histórico', $sc, 'k-sit') . Ui::kpi('Receita anual (ARR)', Ui::money($c['value_annual'], true), 'MRR ' . strip_tags(Ui::money($c['value_annual'] / 12, true)), '#3b82f6', 'k-arr')
        . Ui::kpi('Valor total do contrato', Ui::money($c['value_total'], true), Contract::PERIODICITY[$c['periodicity']] ?? '', '#6366f1', 'k-total')
        . Ui::kpi('Vencimento', Ui::date($c['date_end']), $d === null ? '' : ($d < 0 ? 'vencido há ' . abs($d) . ' dias' : 'faltam ' . $d . ' dias') . ($c['notice_days'] ? ' · aviso prévio de ' . (int) $c['notice_days'] . ' dias' : ''), '#f59e0b', 'k-venc')
        . '</div>';
}

echo "<form method='post' action='" . Ui::e($self) . "' class='card mb-3'><input type='hidden' name='action' value='save'><div class='card-header'><h3 class='card-title'>Dados do contrato</h3></div><div class='card-body'><div class='row g-3'>";
echo Ui::field('Conta *', Ui::select('plugin_customer360_accounts_id', $accounts, $v('plugin_customer360_accounts_id'), "required $dis", 'Escolha a conta'), 'col-md-5');
echo Ui::field('Número do contrato *', Ui::input('number', $v('number'), 'text', "required maxlength='100' $dis"), 'col-md-3');
echo Ui::field('ID de origem (RM/CRM)', Ui::input('origin_id', $v('origin_id'), 'text', ($c && $c['source'] !== 'manual' ? 'readonly' : $dis) . " maxlength='64'"), 'col-md-2');
echo Ui::field('Origem', "<input class='form-control' disabled value='" . Ui::e(Contract::SOURCES[$v('source', 'manual')] ?? '') . "'>", 'col-md-2');
echo Ui::field('Tipo', Ui::select('type', Contract::TYPES, $v('type', 'novo'), $dis), 'col-md-2');
echo Ui::field('Situação', Ui::select('status', array_map(fn ($s) => $s[0], Contract::STATUSES), $v('status', 'ativo'), $dis), 'col-md-2');
echo Ui::field('Fabricante principal', Ui::input('manufacturer', $v('manufacturer'), 'text', $dis), 'col-md-3');
echo Ui::field('Periodicidade da receita', Ui::select('periodicity', Contract::PERIODICITY, $v('periodicity', 'anual'), $dis), 'col-md-3');
echo Ui::field('Início da vigência', Ui::input('date_begin', $v('date_begin'), 'date', $dis), 'col-md-3');
echo Ui::field('Término da vigência', Ui::input('date_end', $v('date_end'), 'date', $dis . (!$v('date_end') && $canEdit ? ' autofocus' : '')), 'col-md-3');
echo Ui::field('Aviso prévio (dias)', Ui::input('notice_days', $v('notice_days', 0), 'number', "min='0' max='720' $dis"), 'col-md-3');
if (Account::canFin()) {
    echo Ui::field('Receita anual recorrente (R$)', Ui::input('value_annual', $c ? number_format((float) $c['value_annual'], 2, ',', '.') : '', 'text', "placeholder='0,00' $dis"), 'col-md-3');
    echo Ui::field('Valor total do contrato (R$)', Ui::input('value_total', $c ? number_format((float) $c['value_total'], 2, ',', '.') : '', 'text', "placeholder='0,00' $dis"), 'col-md-3');
} else {
    echo "<div class='col-md-6'><div class='alert alert-info'><div>Você não tem permissão para ver ou editar valores financeiros.</div></div></div>";
}
echo Ui::field('Contrato nativo (GLPI)', "<input class='form-control' type='number' name='contracts_id' value='" . (int) $v('contracts_id', 0) . "' min='0' $dis>", 'col-md-3');
echo Ui::field('Oportunidade do CRM (nº)', "<input class='form-control' type='number' name='crm_conversas_id' value='" . (int) $v('crm_conversas_id', 0) . "' min='0' $dis>", 'col-md-3');
echo "<div class='col-12'><label class='form-label'>Observações</label><textarea class='form-control' name='notes' rows='3' $dis>" . Ui::e($v('notes')) . '</textarea></div>';
echo '</div></div>';
if ($canEdit) {
    echo "<div class='card-footer d-flex justify-content-between'><div>";
    if ($c) {
        if ((int) $c['contracts_id']) {
            echo "<a class='btn btn-outline-secondary' target='_blank' href='" . Ui::e(Contract::nativeUrl((int) $c['contracts_id'])) . "'><i class='ti ti-external-link me-1'></i>Abrir contrato do GLPI</a>";
        }
    }
    echo "</div><button id='c360-save' class='btn btn-primary'><i class='ti ti-device-floppy me-1'></i>Salvar contrato</button></div>";
}
Html::closeForm();

if (!$c) {
    echo '</div>';
    Menu::footer();
    return;
}

// ações do contrato
if ($canEdit) {
    echo "<div class='d-flex flex-wrap gap-2 mb-3'>";
    if (!(int) $c['contracts_id']) {
        echo "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='native'><button class='btn btn-outline-primary'><i class='ti ti-link me-1'></i>Criar contrato no GLPI e ligar</button>";
        Html::closeForm();
    }
    if ($c['status'] === 'ativo' && $c['date_end'] && !countElementsInTable(Renewal::getTable(), ['plugin_customer360_contracts_id' => $id, 'stage' => Renewal::OPEN])) {
        echo "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='open_renewal'><button class='btn btn-outline-primary'><i class='ti ti-refresh me-1'></i>Abrir renovação</button>";
        Html::closeForm();
    }
    if ($c['status'] === 'ativo') {
        $pop = fn (string $label, string $icon, string $cls, string $action, string $fields) => "<details class='c360-pop'><summary class='btn $cls'><i class='ti $icon me-1'></i>$label</summary>"
            . "<form method='post' action='" . Ui::e($self) . "' class='c360-pop-body' style='width:330px'><input type='hidden' name='action' value='$action'>$fields"
            . "<label class='form-label'>Motivo</label>" . Ui::select('reason', Churn::REASONS, '', 'required', 'Escolha o motivo') . "<label class='form-label mt-2'>Observação</label><input class='form-control mb-2' name='note' maxlength='500'>"
            . "<button class='btn btn-sm " . ($action === 'cancel' ? 'btn-danger' : 'btn-warning') . "'>Registrar</button>";
        echo $pop('Cancelar contrato', 'ti-door-exit', 'btn-outline-danger', 'cancel', "<label class='form-label'>Data do cancelamento</label><input class='form-control mb-2' type='date' name='event_date' value='" . date('Y-m-d') . "' max='" . date('Y-m-d') . "'>");
        Html::closeForm();
        echo '</details>';
        echo $pop('Registrar redução', 'ti-arrow-down-right', 'btn-outline-warning', 'reduce', "<label class='form-label'>Novo valor anual (R$)</label><input class='form-control mb-2' name='value' required placeholder='menor que " . Ui::e(number_format((float) $c['value_annual'], 2, ',', '.')) . "'><label class='form-label'>Data</label><input class='form-control mb-2' type='date' name='event_date' value='" . date('Y-m-d') . "' max='" . date('Y-m-d') . "'>");
        Html::closeForm();
        echo '</details>';
    }
    echo "<a class='btn btn-outline-secondary' href='" . Ui::e(Account::url((int) $c['plugin_customer360_accounts_id'])) . "'><i class='ti ti-building-community me-1'></i>Ver conta</a>";
    if ((int) $c['crm_conversas_id'] && Crm::available()) {
        echo "<a class='btn btn-outline-secondary' target='_blank' href='" . Ui::e(Crm::oppUrl((int) $c['crm_conversas_id'])) . "'><i class='ti ti-message-circle me-1'></i>Oportunidade no CRM</a>";
    }
    echo '</div>';
}

// itens / SKU
$items = Contract::items($id);
$itemsSum = Contract::itemsTotal($id);
echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Itens do contrato (SKU)</h3><div class='card-actions small'>Soma dos itens: " . Ui::money($itemsSum);
if (Account::canFin() && $itemsSum > 0 && abs($itemsSum - (float) $c['value_total']) > 0.5 && abs($itemsSum - (float) $c['value_annual']) > 0.5) {
    echo ' ' . Ui::badge('diferente do valor do contrato', '#f59e0b', 'ti-alert-triangle');
}
echo '</div></div>';
echo "<div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>SKU</th><th>Solução</th><th>Fabricante</th><th>Qtd</th><th>Valor</th><th>Vigência do item</th><th></th></tr></thead><tbody>";
foreach ($items as $i) {
    echo '<tr><td>' . Ui::e($i['sku']) . GlpiPlugin\Customer360\SkuLink::badge((string) $i['sku']) . '</td><td>' . Ui::e($i['solution']) . '</td><td>' . Ui::e($i['manufacturer']) . '</td><td>' . rtrim(rtrim(number_format((float) $i['quantity'], 2, ',', ''), '0'), ',') . ' ' . Ui::e($i['unit']) . '</td><td>'
        . Ui::money($i['value']) . '</td><td>' . ($i['date_begin'] || $i['date_end'] ? Ui::date($i['date_begin']) . ' a ' . Ui::date($i['date_end']) : '—') . '</td><td class="text-end">';
    if ($canEdit) {
        echo "<form method='post' action='" . Ui::e($self) . "' class='d-inline'><input type='hidden' name='action' value='del_item'><input type='hidden' name='item' value='" . (int) $i['id'] . "'><button class='btn btn-sm btn-outline-danger'><i class='ti ti-trash'></i></button>";
        Html::closeForm();
    }
    echo '</td></tr>';
}
if (!$items) {
    echo "<tr><td colspan='7' class='text-secondary'>Sem itens. Importe o arquivo do RM ou adicione abaixo.</td></tr>";
}
echo '</tbody></table></div>';
if ($canEdit) {
    echo "<form method='post' action='" . Ui::e($self) . "' class='card-body border-top'><input type='hidden' name='action' value='add_item'><div class='row g-2 align-items-end'>"
        . Ui::field('SKU', Ui::input('sku', '', 'text', "list='c360-skus' autocomplete='off' placeholder='código do catálogo'"), 'col-md-2') . Ui::field('Solução / descrição', Ui::input('solution'), 'col-md-3') . Ui::field('Fabricante', Ui::input('manufacturer', $c['manufacturer']), 'col-md-2')
        . Ui::field('Qtd', Ui::input('quantity', '1'), 'col-md-1') . Ui::field('Valor (R$)', Ui::input('value', '', 'text', "placeholder='0,00'"), 'col-md-2')
        . "<div class='col-md-2'><button class='btn btn-primary w-100'><i class='ti ti-plus me-1'></i>Adicionar</button></div></div>"
        . '<datalist id="c360-skus">' . implode('', array_map(fn ($o) => '<option value="' . Ui::e($o['code']) . '">' . Ui::e($o['description']) . '</option>', GlpiPlugin\Customer360\SkuLink::options())) . '</datalist>';
    Html::closeForm();
}
echo '</div>';

// histórico (trilha de auditoria)
echo "<div class='card mb-4'><div class='card-header'><h3 class='card-title'>Histórico</h3></div><div class='card-body'>";
foreach (Contract::history('contract', $id) as $h) {
    echo "<div class='c360-note'>" . Ui::e($h['text']) . "<div class='small text-secondary'>" . Ui::e(date('d/m/Y H:i', strtotime($h['date_creation']))) . ' · ' . Ui::e(Ui::userName((int) $h['users_id']) === '—' ? 'sistema' : Ui::userName((int) $h['users_id'])) . '</div></div>';
}
echo '</div></div>';

echo '</div>';
Menu::footer();
