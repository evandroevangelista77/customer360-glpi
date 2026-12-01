<?php
/**
 * Dados de demonstração do Customer 360 (clientes fictícios marcados "[Demo]").
 *
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/seed_demo.php          # cria
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/seed_demo.php --reset  # remove
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
global $DB;
$user = new User();
$user->getFromDBbyName('glpi');
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');

use GlpiPlugin\Customer360\{Account, Churn, Contract, Cron, Csat, Health, Renewal};

$P = '[Demo] ';
$uid = (int) $user->getID();

$reset = function () use ($DB, $P) {
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => Account::getTable(), 'WHERE' => ['name' => ['LIKE', $P . '%']]]) as $a) {
        $cids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Contract::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $a['id']]]), false), 'id');
        $rids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Renewal::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $a['id']]]), false), 'id');
        if ($cids) {
            $DB->delete('glpi_plugin_customer360_items', ['plugin_customer360_contracts_id' => $cids]);
            $DB->delete('glpi_plugin_customer360_alerts', ['type' => 'contract', 'items_id' => $cids]);
            $DB->delete('glpi_plugin_customer360_history', ['itemtype' => 'contract', 'items_id' => $cids]);
        }
        if ($rids) {
            $DB->delete('glpi_plugin_customer360_alerts', ['type' => ['noplan', 'crmwon'], 'items_id' => $rids]);
        }
        $DB->delete('glpi_plugin_customer360_alerts', ['type' => ['red', 'csat'], 'items_id' => $a['id']]);
        $DB->delete('glpi_plugin_customer360_actions', ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Contract::getTable(), ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Renewal::getTable(), ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Health::TABLE, ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Health::HISTORY, ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Churn::TABLE, ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Account::getTable(), ['id' => $a['id']]);
    }
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_entities', 'WHERE' => ['name' => ['LIKE', $P . '%']]]) as $e) {
        $DB->delete('glpi_tickets', ['entities_id' => $e['id']]);
        if (Csat::available()) {
            $sv = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Csat::SURVEYS, 'WHERE' => ['entities_id' => $e['id']]]), false), 'id');
            if ($sv) {
                $DB->delete(Csat::ANSWERS, ['plugin_satisfacao_surveys_id' => $sv]);
                $DB->delete(Csat::SURVEYS, ['id' => $sv]);
            }
        }
        $DB->delete('glpi_entities', ['id' => $e['id']]);
    }
    if (class_exists(\GlpiPlugin\Avisos\Aviso::class)) {
        $DB->delete(\GlpiPlugin\Avisos\Aviso::getTable(), ['source' => 'customer360', 'title' => ['LIKE', '%' . $P . '%']]);
    }
};
$reset();
if (in_array('--reset', $argv, true)) {
    echo "Dados de demonstração removidos.\n";
    exit(0);
}

/** CNPJ válido a partir de 12 dígitos-base. */
$cnpj = function (string $base): string {
    foreach ([12, 13] as $n) {
        $sum = 0;
        $pos = $n - 7;
        for ($i = $n; $i >= 1; $i--) {
            $sum += (int) $base[$n - $i] * $pos--;
            if ($pos < 2) {
                $pos = 9;
            }
        }
        $base .= $sum % 11 < 2 ? 0 : 11 - $sum % 11;
    }
    return $base;
};
$day = fn (int $d) => date('Y-m-d', strtotime(($d >= 0 ? '+' : '') . $d . ' days'));

$green = ['delivery' => 5, 'adoption' => 4, 'executive' => 4, 'satisfaction' => 5, 'financial' => 4, 'renewal' => 4];
$yellow = ['delivery' => 3, 'adoption' => 3, 'executive' => 3, 'satisfaction' => 4, 'financial' => 3, 'renewal' => 3];
$red = ['delivery' => 2, 'adoption' => 1, 'executive' => 2, 'satisfaction' => 2, 'financial' => 3, 'renewal' => 2];

// nome, base cnpj, classe, segmento, fabricante, grupo, ARR, dias p/ vencer, notas, crítico, entidade com CSAT (nota média alvo)
$rows = [
    ['Prefeitura Aurora', '100000010001', 'A', 'Governo', 'Fortinet', '', 1850000, 75, $yellow, false, 3],
    ['Banco Horizonte', '100000020001', 'A', 'Financeiro', 'Tenable', 'Grupo Horizonte', 920000, 140, $green, false, 5],
    ['Horizonte Seguros', '100000020002', 'B1', 'Financeiro', 'Tenable', 'Grupo Horizonte', 410000, 22, $green, false, 0],
    ['Indústria Vale Norte', '100000030001', 'B1', 'Indústria', 'Fortinet', '', 640000, 48, $red, true, 2],
    ['Hospital Santa Clara', '100000040001', 'B1', 'Saúde', 'Oracle', '', 330000, 95, $yellow, false, 0],
    ['Universidade Federal Sul', '100000050001', 'B2', 'Educação', 'Fortinet', '', 210000, 28, $green, false, 0],
    ['Faculdade Nova Era', '100000050002', 'B2', 'Educação', 'Fortinet', '', 140000, 160, $green, false, 0],
    ['Varejo Ponto Certo', '100000060001', 'C', 'Varejo', 'Cisco', '', 75000, 15, $red, false, 0],
    ['Logística Rota 66', '100000070001', 'C', 'Logística', 'Cisco', '', 52000, -12, null, false, 0],
    ['Cooperativa Campo Verde', '100000080001', 'C', 'Agro', '', '', 38000, 310, null, false, 0],
];
$ents = [];
foreach ($rows as [$name, $base, $abc, $seg, $mfr, $group, $arr, $days, $notes, $critical, $csat]) {
    $eid = 0;
    if ($csat > 0) {
        $e = new Entity();
        $eid = (int) $e->add(['name' => $P . $name, 'entities_id' => 0]);
        for ($i = 0; $i < 6; $i++) {
            $t = new Ticket();
            $tid = (int) $t->add(['name' => $P . 'Chamado ' . ($i + 1) . ' de ' . $name, 'content' => 'demonstração', 'entities_id' => $eid, 'type' => 1]);
            $late = $csat <= 3 && $i % 2 === 0;
            $DB->update('glpi_tickets', ['status' => $i < 5 ? 6 : 2, 'date' => date('Y-m-d H:i:s', strtotime('-' . (8 + $i * 6) . ' days')),
                'solvedate' => $i < 5 ? date('Y-m-d H:i:s', strtotime('-' . (6 + $i * 6) . ' days')) : null,
                'time_to_resolve' => date('Y-m-d H:i:s', strtotime($late ? '-' . (9 + $i * 6) . ' days' : '-' . (4 + $i * 6) . ' days'))], ['id' => $tid]);
            if ($i < 5 && Csat::available()) {
                $score = max(1, min(5, $csat + ($i % 2 ? 0 : ($csat >= 4 ? 0 : -1))));
                $DB->insert(Csat::SURVEYS, ['entities_id' => $eid, 'itemtype' => 'Ticket', 'items_id' => $tid, 'token' => bin2hex(random_bytes(16)), 'status' => 1,
                    'date_sent' => date('Y-m-d H:i:s'), 'date_answered' => date('Y-m-d H:i:s', strtotime('-' . (5 + $i * 6) . ' days')), 'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')]);
                $sid = (int) $DB->insertId();
                $DB->insert(Csat::ANSWERS, ['plugin_satisfacao_surveys_id' => $sid, 'questions_id' => 0, 'question' => 'Nota geral', 'type' => 'rating', 'score' => $score,
                    'comment' => $score <= 2 ? 'Demora na resolução e pouca comunicação.' : ($score >= 5 && $i === 1 ? 'Equipe muito atenciosa.' : null)]);
            }
        }
    }
    $id = Account::save(['name' => $P . $name, 'cnpj' => $cnpj($base), 'abc' => $abc, 'segment' => $seg, 'manufacturer' => $mfr, 'group_name' => $group !== '' ? $P . $group : '',
        'users_id_csm' => $uid, 'users_id_commercial' => $uid, 'customer_entity' => $eid, 'contact_name' => 'Contato ' . $name, 'contact_email' => 'contato@example.com',
        'status' => $days < 0 ? 'ativo' : 'ativo', 'cs_since' => $day(-200), 'qbr_last' => $day(-70), 'qbr_next' => $day(20)]);
    if ($eid) { // (a lista de entidades do Ui é guardada em cache na 1ª conta: liga direto)
        $DB->update(Account::getTable(), ['customer_entity' => $eid], ['id' => $id]);
    }
    $cid = Contract::save(['plugin_customer360_accounts_id' => $id, 'number' => 'DEMO-' . substr($base, 6), 'source' => 'rm', 'origin_id' => 'DEMO-' . $base,
        'type' => 'novo', 'manufacturer' => $mfr, 'date_begin' => $day(min($days - 365, -400)), 'date_end' => $day($days), 'notice_days' => 60, 'value_annual' => (string) $arr, 'value_total' => (string) ($arr * 2)]);
    Contract::saveItem($cid, ['sku' => strtoupper(substr($mfr ?: 'GEN', 0, 3)) . '-SUP', 'solution' => 'Suporte e licenças ' . ($mfr ?: 'gerais'), 'manufacturer' => $mfr, 'quantity' => '1', 'value' => (string) ($arr * 0.6), 'origin_id' => '1']);
    Contract::saveItem($cid, ['sku' => 'SRV-MGD', 'solution' => 'Serviço gerenciado', 'manufacturer' => '', 'quantity' => '12', 'unit' => 'meses', 'value' => (string) ($arr * 0.4), 'origin_id' => '2']);
    if ($notes) {
        Health::save($id, array_map('strval', $notes), $critical, $critical ? 'Sponsor trocou e há concorrente avaliando.' : '');
    } else {
        Health::refresh($id);
    }
}
$a = Account::lookup($cnpj('100000010001'));
$DB->update(Account::getTable(), ['success_plan' => "Resultado desejado: reduzir incidentes críticos em 40%.\nPapéis: CSM conduz QBR; SDM/NOC acompanha SLA."], ['id' => $a['id']]);
foreach ([['qbr', 'Agendar QBR do trimestre com o sponsor', 20], ['acao', 'Revisar uso das licenças e propor ampliação', 7], ['risco', 'Plano de mitigação: reunião com o decisor novo', -3]] as [$k, $text, $d]) {
    $DB->insert('glpi_plugin_customer360_actions', ['plugin_customer360_accounts_id' => $a['id'], 'kind' => $k, 'text' => $text, 'users_id' => $uid, 'due' => $day($d), 'date_creation' => date('Y-m-d H:i:s')]);
}
// churn: contas perdidas, cancelamentos, uma redução e um win-back (datas espalhadas pelos últimos meses)
$lostRows = [
    ['Rede Café Aroma', '100000090001', 'C', 'Varejo', 18700, 'perda', 'concorrente', -110, 'Migrou para um concorrente com preço menor'],
    ['Clínica Sorriso', '100000090002', 'C', 'Saúde', 23500, 'cancelamento', 'servico', -75, 'Reclamações recorrentes de lentidão no atendimento'],
    ['Papelaria Central', '100000090003', 'C', 'Varejo', 4300, 'perda', 'orcamento', -200, 'Corte de verba no ano'],
    ['Oficina Mecânica 2000', '100000090004', 'C', 'Serviços', 7800, 'cancelamento', 'fim', -40, 'Projeto encerrado'],
    ['Supermercado União', '100000090005', 'B2', 'Varejo', 98000, 'perda', 'preco', -150, 'Pediu desconto de 30% e não houve acordo'],
];
foreach ($lostRows as [$name, $base, $abc, $seg, $arr, $kind, $reason, $dayOffset, $note]) {
    $id = Account::save(['name' => $P . $name, 'cnpj' => $cnpj($base), 'abc' => $abc, 'segment' => $seg, 'users_id_csm' => $uid, 'users_id_commercial' => $uid, 'status' => 'ativo']);
    $cid = Contract::save(['plugin_customer360_accounts_id' => $id, 'number' => 'DEMO-' . substr($base, 6), 'source' => 'rm', 'origin_id' => 'DEMO-' . $base, 'date_begin' => $day($dayOffset - 365),
        'date_end' => $day($dayOffset + 5), 'notice_days' => 30, 'value_annual' => (string) $arr, 'value_total' => (string) $arr]);
    if ($kind === 'cancelamento') {
        $eid = Churn::cancel($cid, $day($dayOffset), $reason, $note);
    } else {
        $rid = Renewal::ensureFor(Contract::get($cid));
        Renewal::close($rid, 'perdido', 0.0, $note, $reason);
        $eid = (int) $DB->request(['SELECT' => 'id', 'FROM' => Churn::TABLE, 'WHERE' => ['plugin_customer360_contracts_id' => $cid], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['id'];
        $DB->update(Churn::TABLE, ['event_date' => $day($dayOffset + 5)], ['id' => $eid]);
    }
    if ($kind === 'cancelamento') {
        $DB->update(Churn::TABLE, ['event_date' => $day($dayOffset)], ['id' => $eid]);
    }
}
$hsc = Account::lookup('', $P . 'Hospital Santa Clara');
$hscC = (int) $DB->request(['SELECT' => 'id', 'FROM' => Contract::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $hsc['id'], 'status' => 'ativo'], 'LIMIT' => 1])->current()['id'];
$rid = Churn::reduce($hscC, 280000.0, $day(-30), 'orcamento', 'Redução do escopo de licenças no aditivo');
$pap = Account::lookup('', $P . 'Papelaria Central');
Contract::save(['plugin_customer360_accounts_id' => $pap['id'], 'number' => 'DEMO-WB-001', 'source' => 'manual', 'date_begin' => $day(-20), 'date_end' => $day(345), 'notice_days' => 30, 'value_annual' => '6200', 'value_total' => '6200', 'notes' => 'Win-back: cliente voltou']);
$n = Cron::run();
echo 'Demonstração criada: ' . count($rows) . " contas; rotina diária executou $n ação(ões).\n";
