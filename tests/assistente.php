<?php
/**
 * Testa o assistente do Customer 360 (Central de Ajuda): perguntas e respostas do plugin, o CRM dentro do assunto,
 * a separação de assuntos (chamados ficam de fora), valores ocultos sem o direito financeiro e as consultas ao vivo.
 *
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/assistente.php
 *
 * Cria a conta "Zorbatech Conta Teste" (com contrato e Health Score vermelho) e remove tudo no fim.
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

use GlpiPlugin\Customer360\{Account, Assistente, Churn, Contract, Health, Renewal};

$fails = 0;
$ok = function ($label, $v) use (&$fails) { echo ($v ? 'OK   ' : 'FALHA') . " $label\n"; $fails += $v ? 0 : 1; };
$ask = fn (string $q, bool $strict = true) => Assistente::answer($q, $strict);
$text = fn (?array $r) => $r[0] ?? '';

$cleanup = function () use ($DB) {
    foreach ($DB->request(['SELECT' => 'id', 'FROM' => Account::getTable(), 'WHERE' => ['name' => ['LIKE', 'Zorbatech%']]]) as $a) {
        $id = (int) $a['id'];
        $cids = array_column(iterator_to_array($DB->request(['SELECT' => 'id', 'FROM' => Contract::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $id]]), false), 'id');
        $DB->delete(Renewal::getTable(), ['plugin_customer360_accounts_id' => $id]);
        $DB->delete(Health::TABLE, ['plugin_customer360_accounts_id' => $id]);
        $DB->delete(Health::HISTORY, ['plugin_customer360_accounts_id' => $id]);
        $DB->delete(Churn::TABLE, ['plugin_customer360_accounts_id' => $id]);
        if ($cids) {
            $DB->delete('glpi_plugin_customer360_history', ['itemtype' => 'contract', 'items_id' => $cids]);
        }
        $DB->delete(Contract::getTable(), ['plugin_customer360_accounts_id' => $id]);
        $DB->delete(Account::getTable(), ['id' => $id]);
    }
};
$cleanup();

// ---------------------------------------------------------------- registro, base e separação
$reg = Assistente::registration();
$ok('registro: assunto próprio "customer360", aberto antes dos outros, com exemplos', $reg['key'] === 'customer360' && $reg['subject'] === 'customer360' && !empty($reg['first']) && is_callable($reg['claims']) && count($reg['examples']()) >= 2);
$ok('base: pelo menos 55 perguntas em 11 grupos, sem grupo desconhecido', count(Assistente::topics()) >= 55 && count(Assistente::GROUPS) === 11
    && !array_diff(array_unique(array_column(Assistente::topics(), 0)), array_keys(Assistente::GROUPS)) && !array_diff(array_keys(Assistente::GROUPS), array_unique(array_column(Assistente::topics(), 0))));
$bad = [];
foreach (Assistente::topics() as $k => [, $title, $kw, $txt]) {
    if ($title === '' || !$kw || mb_strlen($txt) < 40) {
        $bad[] = $k;
    }
}
$ok('base: toda pergunta tem título, palavras-chave e resposta (' . implode(',', $bad) . ')', !$bad);
$wrong = [];
foreach (Assistente::topics() as $k => [, $title]) {
    $r = $ask($title);
    if (!$r || !str_starts_with($r[0], $title)) {
        $wrong[] = $k . ' → ' . substr((string) ($r[0] ?? 'null'), 0, 40);
    }
}
$ok('base: o título de cada pergunta leva à própria resposta (' . implode(' | ', array_slice($wrong, 0, 4)) . ')', !$wrong);

$cases = [
    'o que é o customer 360' => 'O que é o Customer 360',
    'como é calculado o health score' => 'Health Score e como é calculado',
    'qual a fórmula do health score' => 'Health Score e como é calculado',
    'o que significa ARR' => 'ARR, ATR, GRR',
    'o que é ATR' => 'ARR, ATR, GRR',
    'quais as permissões do customer 360' => 'permissões do Customer 360',
    'por que não vejo os valores' => 'valores aparecem',
    'o que são os quadrantes P1 P2' => 'quadrantes P1',
    'como gero o relatório em pdf' => 'relatório executivo em PDF',
    'como cadastro uma conta nova' => 'cadastro uma conta',
    'como ligo a conta à entidade do glpi' => 'ligo a conta à entidade',
    'o csat não aparece na conta' => 'CSAT ou o SLA não aparecem',
    'como uma venda do crm vira contrato' => 'venda ganha no CRM vira conta e contrato',
    'como funciona a cadência D-90 D-60 D-30' => 'cadência de renovação',
    'como marco que o cliente renovou' => 'marco uma renovação como renovada',
    'como registro que o cliente não renovou' => 'cliente não renovou',
    'como criar a oportunidade de renovação no crm' => 'oportunidade de renovação no CRM',
    'como calcular GRR e NRR' => 'GRR, NRR e a taxa',
    'o que é possível churn' => 'possível churn',
    'quais os motivos de churn' => 'motivos de churn',
    'o que é win-back' => 'win-back',
    'como importo contratos do rm' => 'importo contratos do RM',
    'o que faz a rotina diária' => 'rotina diária',
    'como cadastro os itens do contrato' => 'itens (SKU) do contrato',
    'como crio o contrato nativo' => 'contrato nativo do GLPI',
    'por que a conta está sem avaliação' => 'Sem avaliação',
    'como cancelo um contrato' => 'cancelo um contrato',
    'o customer 360 conversa com o ciclo financeiro' => 'conversa com o Ciclo Financeiro',
    'de onde vem o csat e o sla' => 'CSAT, o NPS e o SLA',
];
$miss = [];
foreach ($cases as $q => $expect) {
    $r = $ask($q);
    if (!$r || stripos(implode(' ', array_slice(array_values(array_filter(explode("\n", $r[0]))), 0, 2)), $expect) === false) {
        $miss[] = "\"$q\" → " . substr((string) explode("\n", (string) ($r[0] ?? 'null'))[0], 0, 55);
    }
}
$ok(count($cases) . ' perguntas escritas do jeito do usuário caem no assunto certo' . ($miss ? ' (erradas: ' . implode(' | ', array_slice($miss, 0, 5)) . ')' : ''), !$miss);

$tickets = ['status do chamado 1097', 'meus chamados abertos', 'chamados com SLA vencido do cliente X', 'quero abrir um chamado de impressora', 'como anexar arquivo no chamado'];
$leak = array_filter($tickets, fn ($q) => $ask($q) !== null);
$ok('assunto fechado: perguntas de chamado não são respondidas (' . implode(' | ', $leak) . ')', !$leak);
$ok('assunto fechado: fora do contexto não é respondido', $ask('receita de bolo de chocolate') === null && $ask('qual a previsão do tempo amanhã') === null);
$ok('conversa geral: reivindica o que é dele e não o de outros assuntos', Assistente::claims('como está o health score da carteira') && Assistente::claims('quais renovações vencem') && !Assistente::claims('status do chamado 1097')
    && !Assistente::claims('como trocar de área no GLPI') && !Assistente::claims('onde peço férias') && !Assistente::claims('quais clientes fecharam este mês?'));
$ok('conversa geral: pergunta do CRM NÃO é respondida pelo Customer 360 (o CRM responde as dele)', $ask('quais clientes fecharam este mês?', false) === null && $ask('como registro uma entrada no funil', false) === null);
$ok('conversa geral: pergunta dele é respondida', str_contains($text($ask('como é calculado o health score da conta', false)), 'Health Score'));
$ok('saudação e ajuda trazem atalhos', str_contains($text($ask('oi')), 'Customer 360') && count($ask('ajuda')[2]) >= 3);

// ---------------------------------------------------------------- o CRM dentro do assunto
$crm = Plugin::isPluginActive('crm') && class_exists(GlpiPlugin\Crm\Assistente::class);
if ($crm) {
    $ex = $reg['examples']();
    $ok('CRM dentro: a saudação traz um grupo "Do CRM (integrado)"', (bool) array_filter($ex, fn ($g) => str_contains($g['title'], 'CRM')));
    $r = $ask('Quais clientes fecharam?');
    $ok('CRM dentro: "quais clientes fecharam?" é respondido pelo assunto CRM (com o ciclo financeiro)', $r && (str_contains($r[0], 'Últimas vendas fechadas') || str_contains($r[0], 'Clientes fechados') || str_contains($r[0], 'Não encontrei clientes fechados')));
    $r = $ask('Como marco a venda como ganha?');
    $ok('CRM dentro: dúvida de uso do CRM é respondida', $r && str_starts_with($r[0], 'Como marco a venda como ganha'));
    $r = $ask('o que é o aviso de fechamento');
    $ok('CRM dentro: aviso de fechamento e ciclo financeiro', $r && str_contains($r[0], 'Tem certeza'));
    $r = $ask('quanto tenho em aberto no funil?');
    $ok('CRM dentro: funil em aberto', $r && str_contains($r[0], 'Funil agora'));
    $ok('CRM dentro: a pergunta de chamado continua de fora, mesmo com o CRM', $ask('qual o status do chamado 1097?') === null);
    $keepAssist = GlpiPlugin\Ajuda\Settings::get('assist_plugins');
    GlpiPlugin\Ajuda\Settings::set(['assist_plugins' => implode(',', array_diff(explode(',', $keepAssist), ['crm']))]);
    $ok('CRM dentro: se o administrador desligar o assunto CRM, o Customer 360 também deixa de responder por ele', $ask('Quais clientes fecharam?') === null || !str_contains($text($ask('Quais clientes fecharam?')), 'Últimas vendas fechadas'));
    GlpiPlugin\Ajuda\Settings::set(['assist_plugins' => $keepAssist]);
} else {
    echo "     (plugin CRM indisponível: testes do CRM dentro do assunto pulados)\n";
}

// ---------------------------------------------------------------- dados ao vivo
$uid = (int) Session::getLoginUserID();
$accId = Account::save(['name' => 'Zorbatech Conta Teste', 'cnpj' => '11.222.333/0001-81', 'abc' => 'A', 'segment' => 'Governo', 'users_id_csm' => $uid, 'users_id_commercial' => $uid]);
$cid = Contract::save(['plugin_customer360_accounts_id' => $accId, 'number' => 'ZORBA-001', 'type' => 'novo', 'date_begin' => date('Y-m-d', strtotime('-320 days')), 'date_end' => date('Y-m-d', strtotime('+45 days')),
    'value_annual' => '120.000,00', 'value_total' => '120.000,00', 'notice_days' => 30]);
Renewal::ensureFor(Contract::get($cid));
Health::save($accId, array_fill_keys(array_keys(Health::DIMENSIONS), 1), true, 'teste do assistente');

$r = $ask('Como está a carteira?');
$ok('carteira: contas ativas, ARR e Health Score', str_contains($text($r), 'Carteira:') && str_contains($text($r), 'ARR R$') && str_contains($text($r), 'Health Score:') && !empty($r[1][0]['url']));
$r = $ask('como está a conta Zorbatech Conta Teste?');
$ok('conta: ficha resumida com Health Score, ARR, contratos e vencimento', str_contains($text($r), 'Conta Zorbatech Conta Teste') && str_contains($text($r), 'Health Score: Vermelho') && str_contains($text($r), 'R$ 120.000,00') && str_contains($text($r), '1 contrato(s)') && str_contains($text($r), 'próximo vencimento'));
$ok('conta: mostra a renovação em aberto e o possível churn, com botão para a conta 360°', str_contains($text($r), 'Renovação em aberto') && str_contains($text($r), 'Possível churn') && str_contains($r[1][0]['label'], 'conta 360') && str_contains($r[1][0]['url'], 'id=' . $accId));
$ok('conta: pergunta curta com o nome também resolve', str_contains($text($ask('status da Zorbatech Conta Teste')), 'Conta Zorbatech Conta Teste'));
$r = $ask('quais contas estão no vermelho?');
$ok('Health Score: lista as contas vermelhas', str_contains($text($r), 'Contas com Health Score vermelho') && str_contains($text($r), 'Zorbatech Conta Teste'));
$r = $ask('quais contas estão em possível churn?');
$ok('churn: lista as contas em risco com nível e sinais', str_contains($text($r), 'Em possível churn') && str_contains($text($r), 'Zorbatech Conta Teste') && str_contains($text($r), 'Health Score Vermelho'));
$r = $ask('quais renovações vencem nos próximos 90 dias?');
$ok('renovações: lista a renovação em aberto com etapa, vencimento e ATR', str_contains($text($r), 'Renovações em aberto') && str_contains($text($r), 'Zorbatech Conta Teste') && str_contains($text($r), 'ZORBA-001'));
$r = $ask('quais contratos vencem nos próximos 60 dias?');
$ok('contratos: lista o contrato que vence na janela', str_contains($text($r), 'Contratos que vencem nos próximos 60 dias') && str_contains($text($r), 'ZORBA-001'));
$r = $ask('quais contratos vencem nos próximos 10 dias?');
$ok('contratos: fora da janela não aparece', !str_contains($text($r), 'ZORBA-001'));
$r = $ask('quais são as minhas contas?');
$ok('minhas contas: mostra as contas em que sou CSM ou comercial', str_contains($text($r), 'Suas contas') && str_contains($text($r), 'Zorbatech Conta Teste'));
$ok('prioridade, taxas e vendas sem contrato respondem sem erro', $text($ask('quais contas são P1?')) !== '' && $text($ask('qual o GRR e NRR?')) !== '' && $text($ask('quais vendas ganhas do CRM ainda não viraram contrato?')) !== '' && $text($ask('quais contas foram perdidas?')) !== '');

// valores só com o direito financeiro
$right = Account::$rightname;
$keep = $_SESSION['glpiactiveprofile'][$right] ?? 0;
$_SESSION['glpiactiveprofile'][$right] = READ;
$r = $ask('como está a conta Zorbatech Conta Teste?');
$ok('sem o direito financeiro: valores aparecem como ••• e nenhum R$ vaza', str_contains($text($r), '•••') && !str_contains($text($r), 'R$') && !str_contains($text($ask('Como está a carteira?')), 'R$ '));
$_SESSION['glpiactiveprofile'][$right] = 0;
$ok('sem o direito Customer 360: conversa geral não responde e as telas avisam', $ask('como está a carteira', false) === null && str_contains($text($ask('como está a carteira')), 'não tem o direito Customer 360'));
$_SESSION['glpiactiveprofile'][$right] = $keep;

$cleanup();
echo $fails ? "\n$fails FALHA(S)\n" : "\nTudo certo.\n";
exit($fails ? 1 : 0);
