<?php
/**
 * Teste funcional do Customer 360 pela linha de comando: CNPJ, contas, contratos e itens, importação
 * idempotente (RM), fila de exceções, Health Score (fórmula da planilha), CSAT e SLA lidos do GLPI,
 * renovações, rotina diária (avisos sem repetir), CRM nos dois sentidos e o plugin Avisos.
 *
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/smoke.php
 *
 * Cria registros "[Teste C360]" e os remove no fim.
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
global $DB, $CFG_GLPI;
$user = new User();
$user->getFromDBbyName('glpi');
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');

use GlpiPlugin\Customer360\{Account, Churn, Contract, Cron, Crm, Csat, Health, Importer, Notify, Renewal, Service, Settings};

$fails = 0;
$ok = function ($label, $v) use (&$fails) {
    echo ($v ? 'OK   ' : 'FALHA') . " $label\n";
    $fails += $v ? 0 : 1;
    return $v;
};
$throws = function (callable $f) {
    try {
        $f();
        return null;
    } catch (Throwable $e) {
        return $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
};
$P = '[Teste C360] ';
$uid = (int) $user->getID();
$created = ['accounts' => [], 'entities' => [], 'opps' => []];

// ---- limpeza de execuções anteriores
$cleanup = function () use ($DB, $P) {
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => Account::getTable(), 'WHERE' => ['name' => ['LIKE', $P . '%']]]) as $a) {
        $cids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Contract::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $a['id']]]), false), 'id');
        if ($cids) {
            $DB->delete('glpi_plugin_customer360_items', ['plugin_customer360_contracts_id' => $cids]);
            $DB->delete('glpi_plugin_customer360_alerts', ['type' => 'contract', 'items_id' => $cids]);
            $DB->delete('glpi_plugin_customer360_history', ['itemtype' => 'contract', 'items_id' => $cids]);
        }
        $rids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Renewal::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $a['id']]]), false), 'id');
        if ($rids) {
            $DB->delete('glpi_plugin_customer360_alerts', ['type' => ['noplan', 'crmwon'], 'items_id' => $rids]);
        }
        $DB->delete(Churn::TABLE, ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Contract::getTable(), ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Renewal::getTable(), ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Health::TABLE, ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete(Health::HISTORY, ['plugin_customer360_accounts_id' => $a['id']]);
        $DB->delete('glpi_plugin_customer360_alerts', ['type' => ['red', 'csat'], 'items_id' => $a['id']]);
        $DB->delete(Account::getTable(), ['id' => $a['id']]);
    }
    $DB->delete('glpi_plugin_customer360_exceptions', ['ref' => ['LIKE', 'TC360-%']]);
    $DB->delete('glpi_plugin_customer360_exceptions', ['source' => 'carteira', 'ref' => ['LIKE', $P . '%']]);
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => 'glpi_entities', 'WHERE' => ['name' => ['LIKE', $P . '%']]]) as $e) {
        $DB->delete('glpi_tickets', ['entities_id' => $e['id']]);
        $surveys = Csat::available() ? array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Csat::SURVEYS, 'WHERE' => ['entities_id' => $e['id']]]), false), 'id') : [];
        if ($surveys) {
            $DB->delete(Csat::ANSWERS, ['plugin_satisfacao_surveys_id' => $surveys]);
            $DB->delete(Csat::SURVEYS, ['id' => $surveys]);
        }
        $DB->delete('glpi_entities', ['id' => $e['id']]);
    }
    if (class_exists(\GlpiPlugin\Crm\Conversa::class)) {
        $opps = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => \GlpiPlugin\Crm\Conversa::getTable(), 'WHERE' => ['company' => ['LIKE', $P . '%']]]), false), 'id');
        if ($opps) {
            // o CRM registra histórico e alertas (pop-up) ao criar a oportunidade: remove também, para não sobrar aviso no lab
            $DB->delete(\GlpiPlugin\Crm\Historico::getTable(), ['plugin_crm_conversas_id' => $opps]);
            $DB->delete(\GlpiPlugin\Crm\Alerta::getTable(), ['plugin_crm_conversas_id' => $opps]);
            $DB->delete(\GlpiPlugin\Crm\Conversa::getTable(), ['id' => $opps]);
        }
    }
    if (class_exists(\GlpiPlugin\Avisos\Aviso::class)) {
        $DB->delete(\GlpiPlugin\Avisos\Aviso::getTable(), ['source' => 'customer360', 'title' => ['LIKE', '%' . $P . '%']]);
    }
};
$cleanup();

// ---- CNPJ
$ok('CNPJ válido aceito (11.222.333/0001-81)', Account::cnpjValid('11222333000181'));
$ok('CNPJ com dígito errado recusado', !Account::cnpjValid('11222333000182'));
$ok('CNPJ repetido recusado', !Account::cnpjValid('11111111111111'));
$ok('máscara do CNPJ', Account::cnpjMask('11222333000181') === '11.222.333/0001-81');

// ---- conta
$msg = $throws(fn () => Account::save(['name' => $P . 'X', 'cnpj' => '123']));
$ok("conta com CNPJ inválido é recusada ($msg)", (bool) $msg);
$entity = new Entity();
$eid = (int) $entity->add(['name' => $P . 'Entidade Cliente', 'entities_id' => 0]);
$ok('entidade de teste criada', $eid > 0);
$accId = Account::save(['name' => $P . 'Cliente Alfa', 'cnpj' => '11.222.333/0001-81', 'abc' => 'B1', 'segment' => 'Governo', 'users_id_csm' => $uid, 'users_id_commercial' => $uid,
    'customer_entity' => $eid, 'contact_name' => 'Fulana', 'contact_email' => 'fulana@example.com', 'group_name' => $P . 'Grupo Alfa']);
$acc = Account::get($accId);
$ok('conta criada com CNPJ normalizado e entidade ligada', $acc && $acc['cnpj'] === '11222333000181' && (int) $acc['customer_entity'] === $eid);
$msg = $throws(fn () => Account::save(['name' => $P . 'Outra', 'cnpj' => '11222333000181']));
$ok("CNPJ duplicado é recusado ($msg)", (bool) $msg);
$ok('busca por CNPJ com máscara diferente', (Account::lookup('11.222.333/0001-81')['id'] ?? 0) == $accId);
$ok('entidades do cliente incluem a própria', in_array($eid, Account::entityIds($acc), true));

// ---- contrato, itens e histórico
$end = date('Y-m-d', strtotime('+20 days'));
$cid = Contract::save(['plugin_customer360_accounts_id' => $accId, 'number' => 'TC360-MANUAL', 'type' => 'novo', 'date_begin' => date('Y-m-d', strtotime('-345 days')), 'date_end' => $end,
    'notice_days' => 30, 'value_annual' => '120.000,00', 'value_total' => '120.000,00', 'manufacturer' => 'Fortinet']);
$c = Contract::get($cid);
$ok('contrato gravado com valor em pt-BR', abs((float) $c['value_annual'] - 120000) < 0.01 && Contract::daysLeft($c) === 20);
$ok('ARR da conta soma os contratos ativos', abs(Account::arr($accId) - 120000) < 0.01);
$msg = $throws(fn () => Contract::save(['plugin_customer360_accounts_id' => $accId, 'number' => 'X', 'date_begin' => '2026-05-01', 'date_end' => '2026-04-01']));
$ok("término antes do início é recusado ($msg)", (bool) $msg);
Contract::saveItem($cid, ['sku' => 'FG-100F', 'solution' => 'FortiGate 100F', 'quantity' => '2', 'value' => '80.000,00', 'origin_id' => 'I1']);
Contract::saveItem($cid, ['sku' => 'FG-100F', 'solution' => 'FortiGate 100F', 'quantity' => '3', 'value' => '80.000,00', 'origin_id' => 'I1']);
$ok('item com o mesmo ID de origem atualiza em vez de duplicar', count(Contract::items($cid)) === 1 && (float) Contract::items($cid)[0]['quantity'] === 3.0);
$ok('alteração de contrato fica no histórico', (Contract::save(['plugin_customer360_accounts_id' => $accId, 'number' => 'TC360-MANUAL', 'date_end' => $end, 'value_annual' => '130.000,00', 'notice_days' => 30], $cid) && count(Contract::history('contract', $cid)) >= 2));

// ---- importação do RM (idempotente) e fila de exceções
$csv = "id_rm;numero;cnpj;cliente;tipo;situacao;inicio;fim;valor_anual;valor_total;aviso_previo;fabricante;periodicidade;sku;solucao;quantidade;unidade;valor_item;id_item\n"
    . "TC360-RM1;CT-RM-1;11222333000181;{$P}Cliente Alfa;novo;ativo;01/01/2026;31/12/2026;50000,00;50000,00;60;Tenable;anual;TEN-1;Tenable.io;10;un;30000,00;1\n"
    . "TC360-RM1;CT-RM-1;11222333000181;{$P}Cliente Alfa;novo;ativo;01/01/2026;31/12/2026;50000,00;50000,00;60;Tenable;anual;TEN-2;Suporte;1;un;20000,00;2\n"
    . "TC360-RM2;CT-RM-2;11444777000161;{$P}Cliente Inexistente;novo;ativo;01/01/2026;31/12/2026;1000,00;1000,00;0;X;anual;;;;;;\n"
    . "TC360-RM3;CT-RM-3;12345678000100;{$P}Cliente CNPJ ruim;novo;ativo;01/01/2026;31/12/2026;1000,00;1000,00;0;X;anual;;;;;;\n";
$f = tempnam(sys_get_temp_dir(), 'rm');
file_put_contents($f, $csv);
$r1 = Importer::run('contratos', $f);
$ok("importação 1: {$r1['created']} contrato, {$r1['items']} itens, {$r1['exceptions']} exceções", $r1['created'] === 1 && $r1['items'] === 2 && $r1['exceptions'] === 2);
$r2 = Importer::run('contratos', $f);
$ok("reimportação não duplica: {$r2['updated']} atualizado, {$r2['created']} novo", $r2['updated'] === 1 && $r2['created'] === 0);
$rmId = (int) $DB->request(['SELECT' => 'id', 'FROM' => Contract::getTable(), 'WHERE' => ['source' => 'rm', 'origin_id' => 'TC360-RM1']])->current()['id'];
$ok('itens do RM: 2 e sem duplicar após reimportar', count(Contract::items($rmId)) === 2);
$exc = array_filter(Importer::exceptions(), fn ($e) => str_starts_with($e['ref'], 'TC360-'));
$ok('fila de exceções tem 2 linhas (cliente inexistente e CNPJ inválido), sem duplicar no reprocesso', count($exc) === 2);
$r3 = Importer::run('contratos', $f, ['create_accounts' => true]);
$ok('com "criar contas ausentes" o cliente inexistente é criado', $r3['accounts'] === 1);
$cart = tempnam(sys_get_temp_dir(), 'ct');
file_put_contents($cart, "cliente;cnpj;segmento;classe_abc;receita_recorrente_anual;vencimento_do_contrato;entrega_e_sla;adocao_e_aderencia;relacionamento_executivo;satisfacao;saude_financeira_e_comercial;risco_de_renovacao;alerta_critico\n"
    . "{$P}Cliente Beta;;Indústria;B Padrão;500.000,00;31/12/2027;5;5;5;5;5;5;Não\n");
$rc = Importer::run('carteira', $cart);
$beta = Account::lookup('', $P . 'Cliente Beta');
$ok('carteira: conta criada com classe, contrato e as seis notas', $rc['created'] === 1 && $beta && $beta['abc'] === 'B2' && (Health::row((int) $beta['id'])['status'] ?? '') === 'verde');

// ---- Health Score: mesma fórmula da planilha (exemplo AGU: notas 4,3,2,3,4,2 → 51)
$notes = ['delivery' => '4', 'adoption' => '3', 'executive' => '2', 'satisfaction' => '3', 'financial' => '4', 'renewal' => '2'];
[$score, $status] = Health::save($accId, $notes, false);
$ok("Health Score igual ao da planilha: $score / $status (esperado 51,3 amarelo)", abs($score - 51.3) < 0.06 && $status === 'amarelo');
[$score, $status] = Health::save($accId, $notes, true);
$ok('alerta crítico força vermelho', $status === 'vermelho');
[$s2, $st2] = Health::save($accId, array_fill_keys(array_keys($notes), '5'), false);
$ok("notas 5 → score 100 verde ($s2)", abs($s2 - 100) < 0.01 && $st2 === 'verde');
[$s3, $st3] = Health::save($accId, array_fill_keys(array_keys($notes), '1'), false);
$ok("notas 1 → score 0 vermelho ($s3)", abs($s3) < 0.01 && $st3 === 'vermelho');
$ok('quadrante: alto impacto e verde = P2; baixo impacto e amarelo = P3; alto e vermelho = P1',
    Health::quadrant('verde', 400000) === 'P2' && Health::quadrant('amarelo', 1000) === 'P3' && Health::quadrant('vermelho', 400000) === 'P1' && Health::quadrant('verde', 100) === 'P4');
$ok('histórico do Health Score guarda as mudanças', count(Health::history($accId)) >= 3);

// ---- CSAT e SLA lidos do GLPI (entidade do cliente)
$hasCsat = Csat::available();
echo $hasCsat ? "OK   plugin Satisfação disponível (tabelas)\n" : "AVISO plugin Satisfação ausente neste GLPI: testes de CSAT pulados\n";
$now = date('Y-m-d H:i:s');
for ($i = 1; $i <= 4; $i++) {
    $t = new Ticket();
    $tid = (int) $t->add(['name' => $P . "Chamado $i", 'content' => 'teste', 'entities_id' => $eid, 'type' => 1]);
    $DB->update('glpi_tickets', ['status' => 6, 'solvedate' => date('Y-m-d H:i:s', strtotime('-2 days')), 'time_to_resolve' => date('Y-m-d H:i:s', strtotime($i <= 3 ? '-1 day' : '-3 days')),
        'date' => date('Y-m-d H:i:s', strtotime('-5 days'))], ['id' => $tid]);
    if ($hasCsat) {
        $DB->insert(Csat::SURVEYS, ['entities_id' => $eid, 'itemtype' => 'Ticket', 'items_id' => $tid, 'token' => bin2hex(random_bytes(16)), 'status' => 1, 'date_sent' => $now, 'date_answered' => $now, 'date_creation' => $now, 'date_mod' => $now]);
        $sid = (int) $DB->insertId();
        $DB->insert(Csat::ANSWERS, ['plugin_satisfacao_surveys_id' => $sid, 'questions_id' => 0, 'question' => 'Nota geral', 'type' => 'rating', 'score' => $i === 4 ? 2 : 5, 'comment' => $i === 4 ? 'Demorou' : null]);
        $DB->insert(Csat::ANSWERS, ['plugin_satisfacao_surveys_id' => $sid, 'questions_id' => 0, 'question' => 'Recomenda?', 'type' => 'nps', 'score' => $i === 4 ? 4 : 10]);
    }
}
$ids = Account::entityIds($acc);
if ($hasCsat) {
    $cs = Csat::summary($ids, 180);
    $ok("CSAT por entidade: média {$cs['avg']} em {$cs['responses']} respostas, NPS {$cs['nps']}", $cs['responses'] === 4 && abs($cs['avg'] - 4.25) < 0.01 && $cs['nps'] === 50 && $cs['pct_sat'] === 75.0);
    $ok('comentário do cliente vem junto', ($cs['comments'][0]['comment'] ?? '') === 'Demorou');
}
$sv = Service::summary($ids, 90);
$ok("SLA por entidade: {$sv['sla_ok']}/{$sv['sla_n']} no prazo ({$sv['sla_pct']}%)", $sv['sla_n'] === 4 && $sv['sla_ok'] === 3 && $sv['sla_pct'] === 75.0);
$ok('nota de Entrega e SLA a 75% = 3', Service::grade($sv, 3) === 3.0);
$auto = Health::auto($acc);
$ok('nota automática de Satisfação = CSAT médio (4,3 arredondado)', !$hasCsat || ($auto['satisfaction'][0] !== null && abs($auto['satisfaction'][0] - 4.3) < 0.06));
// com as notas manuais vazias, só as duas automáticas existem: faltam 4 → sem score
[$sa] = Health::save($accId, [], false);
$ok('sem as seis notas não há score (só as duas automáticas existem)', $sa === null);
[$sb, $stb] = Health::save($accId, ['adoption' => '4', 'executive' => '4', 'financial' => '4', 'renewal' => '4'], false);
$exp = round(((0.25 * 3 + 0.2 * 4 + 0.2 * 4 + 0.15 * 4.3 + 0.1 * 4 + 0.1 * 4) - 1) / 4 * 100, 1);
$ok("com as 4 manuais + 2 automáticas o score fecha ($sb, esperado $exp)", !$hasCsat || ($sb !== null && abs($sb - $exp) < 0.2));

// ---- renovação e rotina diária
$before = countElementsInTable('glpi_plugin_customer360_alerts');
$n = Cron::run();
$rid = (int) ($DB->request(['SELECT' => 'id', 'FROM' => Renewal::getTable(), 'WHERE' => ['plugin_customer360_contracts_id' => $cid, 'stage' => Renewal::OPEN]])->current()['id'] ?? 0);
$ren = $rid ? Renewal::get($rid) : null;
$ok("rotina abriu a renovação a 20 dias na etapa D-30 Fechar (feitos: $n)", $ren && $ren['stage'] === 'fechar' && abs((float) $ren['atr'] - 130000) < 0.01);
$alerts1 = countElementsInTable('glpi_plugin_customer360_alerts');
$ok('rotina registrou os avisos de vencimento (marco 30 + aviso prévio)', $DB->request(['FROM' => 'glpi_plugin_customer360_alerts', 'WHERE' => ['type' => 'contract', 'items_id' => $cid]])->count() >= 2);
Cron::run();
$ok('segunda execução não repete os avisos', countElementsInTable('glpi_plugin_customer360_alerts') === $alerts1 && countElementsInTable(Renewal::getTable(), ['plugin_customer360_contracts_id' => $cid]) === 1);
if (Notify::available()) {
    $av = $DB->request(['FROM' => \GlpiPlugin\Avisos\Aviso::getTable(), 'WHERE' => ['source' => 'customer360', 'users_id' => $uid, ['title' => ['LIKE', '%' . $P . '%']]]])->count();
    $ok("avisos chegaram pelo plugin Avisos ($av)", $av >= 2);
} else {
    $ok('plugin Avisos não ativo (avisos ignorados sem erro)', true);
}

// ---- CRM: renovação vira oportunidade; venda ganha vira conta e contrato
if (Crm::available()) {
    $opp = Crm::createRenewal($rid);
    $created['opps'][] = $opp;
    $o = $DB->request(['FROM' => Crm::table(), 'WHERE' => ['id' => $opp]])->current();
    $ok("oportunidade de renovação criada no CRM (#$opp, valor {$o['value']})", $o && $o['company'] === $P . 'Cliente Alfa' && abs((float) $o['value'] - 130000) < 0.01);
    $ok('criar de novo devolve a mesma oportunidade', Crm::createRenewal($rid) === $opp);
    $ok('oportunidade aparece na conta (por CNPJ ou nome)', in_array($opp, array_column(Crm::forAccount($acc), 'id'), false));
    $DB->update(Crm::table(), ['status' => \GlpiPlugin\Crm\Conversa::WON, 'date_closed' => $now], ['id' => $opp]);
    $ok('renovação com oportunidade ganha é detectada', in_array($rid, Crm::renewalsWon(), true));
    $ok('oportunidade de renovação ganha NÃO aparece como venda ganha sem contrato', !in_array($opp, array_column(Crm::wonPending(500), 'id'), false));
    // venda ganha nova (sem contrato) → conta + contrato
    $new = \GlpiPlugin\Crm\Conversa::createEntry(['name' => 'Beltrano', 'company' => $P . 'Cliente Gama', 'cnpj' => '', 'email' => 'beltrano@example.com', 'source' => 'indicacao', 'subject' => 'Projeto Gama', 'value' => '75000'], [], []);
    $created['opps'][] = $new;
    $DB->update(Crm::table(), ['status' => \GlpiPlugin\Crm\Conversa::WON, 'date_closed' => $now, 'contract_type' => 'novo', 'contract_start' => '2026-12-01', 'contract_months' => 24, 'contract_notice' => 60], ['id' => $new]);
    $ok('venda ganha sem contrato aparece como pendente', in_array($new, array_column(Crm::wonPending(500), 'id'), false));
    [$gama, $gc] = Crm::importWon($new);
    $ok('venda ganha virou conta + contrato com o valor do CRM', $gama['name'] === $P . 'Cliente Gama' && abs((float) Contract::get($gc)['value_annual'] - 75000) < 0.01 && (int) Contract::get($gc)['crm_conversas_id'] === $new);
    $gc2 = Contract::get($gc);
    $ok('vigência e aviso prévio vieram dos dados do contrato no CRM (2026-12-01 a 2028-11-30, 60 dias)', $gc2['date_begin'] === '2026-12-01' && $gc2['date_end'] === '2028-11-30' && (int) $gc2['notice_days'] === 60);
    $msg = $throws(fn () => Crm::importWon($new));
    $ok("a mesma venda não vira contrato duas vezes ($msg)", (bool) $msg);
} else {
    $ok('plugin CRM não ativo (integração ignorada sem erro)', true);
}

// ---- fechar a renovação: novo contrato ligado ao antigo, GRR/NRR
$newContract = Renewal::close($rid, 'renovado', 140000.0);
$old = Contract::get($cid);
$nc = Contract::get($newContract);
$ok('renovação registrada: contrato antigo "renovado" e novo ativo ligado ao original', $old['status'] === 'renovado' && $nc['status'] === 'ativo' && (int) $nc['renewal_of'] === $cid
    && $nc['date_begin'] === date('Y-m-d', strtotime($end . ' +1 day')) && abs((float) $nc['value_annual'] - 140000) < 0.01);
$ok('renovação fechada não reabre', (bool) $throws(fn () => Renewal::close($rid, 'perdido')));
$rates = Renewal::rates(12);
$ok("GRR/NRR calculados ({$rates['grr']}% / {$rates['nrr']}%)", $rates['won'] >= 1 && $rates['grr'] !== null && $rates['nrr'] >= $rates['grr']);
$ok('conta sem renovar o contrato vencido: nada reabre para contrato renovado', Renewal::ensureFor(Contract::get($cid)) === 0);

// ---- contrato nativo do GLPI
$nid = Contract::createNative($newContract);
$native = new \Contract();
$ok("contrato nativo do GLPI criado e ligado (#$nid)", $nid > 0 && (int) Contract::get($newContract)['contracts_id'] === $nid && $native->getFromDB($nid));
if ($nid) {
    $native->delete(['id' => $nid], true);
}

// ---- churn: perda na renovação, cancelamento, redução, motivos, indicadores e win-back
$chId = Account::save(['name' => $P . 'Cliente Churn', 'abc' => 'B2', 'users_id_csm' => $uid, 'users_id_commercial' => $uid]);
$mk = fn (string $n, float $v) => Contract::save(['plugin_customer360_accounts_id' => $chId, 'number' => $n, 'date_begin' => date('Y-m-d', strtotime('-400 days')), 'date_end' => date('Y-m-d', strtotime('+100 days')),
    'value_annual' => (string) $v, 'value_total' => (string) $v]);
$cA = $mk('TC360-CH-A', 50000);
$cB = $mk('TC360-CH-B', 30000);
$cC = $mk('TC360-CH-C', 20000);
$ok('churn: motivo é obrigatório', (bool) $throws(fn () => Churn::cancel($cB, date('Y-m-d'), '', 'sem motivo')));
$ok('churn: data futura é recusada', (bool) $throws(fn () => Churn::cancel($cB, date('Y-m-d', strtotime('+3 days')), 'preco', '')));
$rA = Renewal::ensureFor(Contract::get($cA));
Renewal::close($rA, 'perdido', 0.0, 'foi para o concorrente X', 'concorrente');
$evA = $DB->request(['FROM' => Churn::TABLE, 'WHERE' => ['plugin_customer360_contracts_id' => $cA]])->current();
$ok('perda na renovação gera evento com motivo padronizado e valor = ATR', $evA && $evA['kind'] === 'perda' && $evA['reason'] === 'concorrente' && abs((float) $evA['value_lost'] - 50000) < 0.01 && Contract::get($cA)['status'] === 'encerrado');
Churn::cancel($cB, date('Y-m-d', strtotime('-10 days')), 'servico', 'insatisfeito com o atendimento');
$evB = $DB->request(['FROM' => Churn::TABLE, 'WHERE' => ['plugin_customer360_contracts_id' => $cB]])->current();
$ok('cancelamento: contrato "Cancelado" e evento com o valor anual inteiro', Contract::get($cB)['status'] === 'cancelado' && $evB['kind'] === 'cancelamento' && abs((float) $evB['value_lost'] - 30000) < 0.01);
$ok('cancelar de novo é recusado', (bool) $throws(fn () => Churn::cancel($cB, date('Y-m-d'), 'preco', '')));
$ok('redução precisa ser menor que o valor atual', (bool) $throws(fn () => Churn::reduce($cC, 25000.0, date('Y-m-d'), 'preco', '')));
Churn::reduce($cC, 15000.0, date('Y-m-d', strtotime('-5 days')), 'orcamento', 'aditivo com escopo menor');
$ok('redução: ARR do contrato cai e o evento guarda a diferença', abs((float) Contract::get($cC)['value_annual'] - 15000) < 0.01
    && (float) $DB->request(['FROM' => Churn::TABLE, 'WHERE' => ['plugin_customer360_contracts_id' => $cC]])->current()['value_lost'] === 5000.0);
$m = Churn::metrics(365);
$mine = array_filter($m['events'], fn ($e) => (int) $e['plugin_customer360_accounts_id'] === $chId);
$ok('indicadores: 3 eventos da conta; perdas + cancelamento >= R$ 80 mil; redução >= R$ 5 mil', count($mine) === 3 && $m['lost'] >= 80000 && $m['reduction'] >= 5000);
$ok('churn de receita calculado sobre o ARR do início do período (' . $m['revenue_churn'] . '%)', $m['revenue_churn'] !== null && $m['revenue_churn'] > 0 && $m['base'] >= 100000);
$ok('ranking de motivos traz concorrente, serviço e orçamento', isset($m['by_reason']['concorrente'], $m['by_reason']['servico'], $m['by_reason']['orcamento']));
$lostIds = fn () => array_map('intval', array_column(array_column(Churn::lostAccounts(), 'account'), 'id'));
$ok('conta com contrato reduzido (ainda ativo) não é conta perdida', !in_array($chId, $lostIds(), true));
Churn::cancel($cC, date('Y-m-d', strtotime('-1 day')), 'fusao', '');
$ok('sem nenhum contrato ativo a conta vira "perdida"', in_array($chId, $lostIds(), true));
$cD = $mk('TC360-CH-WB', 12000);
$wb = $DB->request(['FROM' => Churn::TABLE, 'WHERE' => ['plugin_customer360_accounts_id' => $chId, 'kind' => ['perda', 'cancelamento'], ['NOT' => ['reactivated_at' => null]]]])->count();
$ok("novo contrato (não é renovação) marca a perda como win-back ($wb evento(s) recuperados)", $wb >= 2 && !in_array($chId, $lostIds(), true));

// ---- possível churn (clientes com sinais de risco agora)
$rkId = Account::save(['name' => $P . 'Cliente Risco', 'users_id_csm' => $uid, 'users_id_commercial' => $uid]);
Contract::save(['plugin_customer360_accounts_id' => $rkId, 'number' => 'TC360-RK', 'date_begin' => date('Y-m-d', strtotime('-500 days')), 'date_end' => date('Y-m-d', strtotime('-20 days')), 'value_annual' => '60000', 'value_total' => '60000']);
Health::save($rkId, array_fill_keys(array_keys(Health::DIMENSIONS), '1'), false);
$riskRows = Churn::atRisk();
$mineRisk = array_values(array_filter($riskRows, fn ($r) => (int) $r['account']['id'] === $rkId));
$ok('possível churn: conta vermelha com contrato vencido entra com risco alto e os dois sinais', $mineRisk && $mineRisk[0]['level'] === 'alto' && isset($mineRisk[0]['why']['vermelho'], $mineRisk[0]['why']['vencido']) && $mineRisk[0]['points'] === 6);
$ok('possível churn: conta saudável e sem sinais não entra', !in_array((int) $beta['id'], array_map(fn ($r) => (int) $r['account']['id'], $riskRows), true));
$ok('possível churn: ordenado por pontuação (a conta de risco alto vem antes das de risco baixo)', $riskRows[0]['points'] >= end($riskRows)['points']);

// ---- relatório executivo em PDF
$_SESSION['glpiactiveprofile']['plugin_customer360'] = READ | CREATE | UPDATE | PURGE | Account::FIN;
$pdf = GlpiPlugin\Customer360\ExecutiveReport::pdf(GlpiPlugin\Customer360\ExecutiveReport::data(), 'Teste');
$ok('relatório executivo gera um PDF válido (' . strlen($pdf) . ' bytes)', str_starts_with($pdf, '%PDF') && strlen($pdf) > 20000);
$ok('o PDF tem a capa e as 8 seções (9 páginas ou mais)', preg_match_all('#/Type\s*/Page[^s]#', $pdf) >= 9);

// ---- limpeza
$cleanup();
echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo certo.\n";
exit($fails ? 1 : 0);
