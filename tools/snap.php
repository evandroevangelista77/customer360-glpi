<?php
/**
 * Gera instantâneos HTML das telas (do Customer 360 e das telas dos plugins ligados a ele) para o manual.
 * Roda no lab, com sessão simulada do usuário glpi (Super-Admin), e grava em public/c360-snaps/<nome>.html,
 * de onde o navegador sem login (Brave headless) tira as capturas. Remova a pasta depois.
 *
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/snap.php prep         # cria os dados temporários
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/snap.php <nome>       # um instantâneo (um por processo)
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/snap.php list         # nomes disponíveis
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/snap.php clean        # remove os dados temporários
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
Session::initEntityProfiles((int) $user->getID());
foreach ($_SESSION['glpiprofiles'] ?? [] as $pid => $p) {
    if (($p['name'] ?? '') === 'Super-Admin') {
        Session::changeProfile($pid);
        break;
    }
}
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');
$_SESSION['glpiname'] = $user->fields['name'];
$_SESSION['valid_id'] = session_id();
$_SESSION['login_session_uid'] = 'c360-snap-' . bin2hex(random_bytes(4));
if ($DB->tableExists('glpi_users_sessions')) {
    $DB->insert('glpi_users_sessions', ['users_id' => (int) $user->getID(), 'login_session_uid' => $_SESSION['login_session_uid'], 'session_file' => 'c360-snap',
        'ip_address' => '127.0.0.1', 'user_agent' => 'c360-snap', 'auth_type' => 1, 'created_at' => date('Y-m-d H:i:s')]);
    register_shutdown_function(fn () => $DB->delete('glpi_users_sessions', ['login_session_uid' => $_SESSION['login_session_uid']]));
}
$_SESSION['glpiactiveprofile']['plugin_customer360'] = READ | CREATE | UPDATE | PURGE | GlpiPlugin\Customer360\Account::FIN;

use GlpiPlugin\Customer360\{Account, Churn, Contract, Importer, Renewal};

$name = $argv[1] ?? 'list';
$one = fn (string $table, array $where, string $field = 'id') => (int) ($DB->request(['SELECT' => $field, 'FROM' => $table, 'WHERE' => $where, 'LIMIT' => 1])->current()[$field] ?? 0);

// ------------------------------------------------------------------ dados temporários
if ($name === 'prep') {
    $acc = Account::lookup('', '[Demo] Prefeitura Aurora');
    $main = $one(Contract::getTable(), ['plugin_customer360_accounts_id' => $acc['id'], 'number' => 'DEMO-010001']);
    Contract::createNative($main);
    if (!$one(Contract::getTable(), ['number' => 'DEMO-NOVO'])) {
        Contract::save(['plugin_customer360_accounts_id' => $acc['id'], 'number' => 'DEMO-NOVO', 'source' => 'crm', 'origin_id' => 'DEMO-CRM-901', 'type' => 'novo', 'value_annual' => '180000', 'value_total' => '180000',
            'notes' => 'Criado a partir da venda ganha no CRM. Complete vigência, itens e aviso prévio.']);
    }
    $f = tempnam(sys_get_temp_dir(), 'ex');
    file_put_contents($f, "id_rm;numero;cnpj;cliente;tipo;situacao;inicio;fim;valor_anual\nRM-DEMO-901;CT-901;99888777000166;Cliente Sem Cadastro Ltda;novo;ativo;01/01/2026;31/12/2026;40000,00\nRM-DEMO-902;CT-902;12345678000100;Comercial Exemplo S.A.;novo;ativo;01/01/2026;31/12/2026;25000,00\n");
    Importer::run('contratos', $f);
    echo "dados temporários criados\n";
    exit;
}
if ($name === 'clean') {
    foreach ($DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['number' => 'DEMO-NOVO']]) as $c) {
        $DB->delete('glpi_plugin_customer360_history', ['itemtype' => 'contract', 'items_id' => $c['id']]);
        $DB->delete(Contract::getTable(), ['id' => $c['id']]);
    }
    $acc = Account::lookup('', '[Demo] Prefeitura Aurora');
    $main = $one(Contract::getTable(), ['plugin_customer360_accounts_id' => $acc['id'], 'number' => 'DEMO-010001']);
    $row = Contract::get($main);
    if ($row && (int) $row['contracts_id']) {
        (new \Contract())->delete(['id' => (int) $row['contracts_id']], true); // contrato nativo do GLPI
        $DB->update(Contract::getTable(), ['contracts_id' => 0], ['id' => $main]);
        $DB->delete('glpi_plugin_customer360_exceptions', ['ref' => ['LIKE', 'RM-DEMO-9%']]);
    }
    echo "dados temporários removidos\n";
    exit;
}

// ------------------------------------------------------------------ definição dos instantâneos
$aurora = Account::lookup('', '[Demo] Prefeitura Aurora');
$auroraId = (int) ($aurora['id'] ?? 0);
$bh = Account::lookup('', '[Demo] Banco Horizonte');
$bhId = (int) ($bh['id'] ?? 0);
$slz = Account::lookup('', 'Hospital Municipal Santa Luzia');
$slzId = (int) ($slz['id'] ?? 0);
$auroraCtr = $one(Contract::getTable(), ['plugin_customer360_accounts_id' => $auroraId, 'number' => 'DEMO-010001']);
$tempCtr = $one(Contract::getTable(), ['number' => 'DEMO-NOVO']);
$firstRenewal = $one(Renewal::getTable(), ['stage' => Renewal::OPEN], 'id');
$nativeId = (int) (Contract::get($auroraCtr)['contracts_id'] ?? 0);
$cronId = $one('glpi_crontasks', ['name' => 'customer360daily']);
$oppOk = $one('glpi_plugin_crm_conversas', ['company' => ['LIKE', '%Horizonte Diagn%']]) ?: $one('glpi_plugin_crm_conversas', ['status' => 1]);
$oppNoCnpj = $one('glpi_plugin_crm_conversas', ['status' => 1, ['OR' => [['cnpj' => null], ['cnpj' => '']]]]) ?: $oppOk;
$vmoId = $one('glpi_plugin_vmo_initiatives', ['name' => ['LIKE', 'Plugin Customer 360%']]);
$firstRisk = (int) (Churn::atRisk()[0]['account']['id'] ?? 0);
$firstEvent = (int) ($DB->request(['SELECT' => 'id', 'FROM' => Churn::TABLE, 'WHERE' => ['kind' => 'cancelamento'], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current()['id'] ?? 0);
$c360 = 'plugins/customer360/front/';
$jobs = [
    'menu'                => [$c360 . 'painel.php', [], ['menu' => true, 'fixed' => 900]],
    'painel'              => [$c360 . 'painel.php'],
    'painel-d-atr'        => [$c360 . 'painel.php', [], ['open' => 'atr', 'fixed' => 900]],
    'painel-d-q1'         => [$c360 . 'painel.php', [], ['open' => 'q-P1', 'fixed' => 900]],
    'painel-d-csat'       => [$c360 . 'painel.php', [], ['open' => 'csat', 'fixed' => 900]],
    'painel-d-vermelho'   => [$c360 . 'painel.php', [], ['open' => 's-vermelho', 'fixed' => 900]],
    'painel-d-renov'      => [$c360 . 'painel.php', [], ['open' => 'r-' . $firstRenewal, 'fixed' => 900]],
    'contas'              => [$c360 . 'contas.php'],
    'contas-d'            => [$c360 . 'contas.php', [], ['open' => 'a-' . $auroraId, 'fixed' => 900]],
    'conta-nova'          => [$c360 . 'conta.php'],
    'conta'               => [$c360 . 'conta.php', ['id' => $bhId]],
    'conta-crm'           => [$c360 . 'conta.php', ['id' => $slzId]],
    'conta-d-health'      => [$c360 . 'conta.php', ['id' => $bhId], ['open' => 'k-health', 'fixed' => 900]],
    'conta-d-csat'        => [$c360 . 'conta.php', ['id' => $bhId], ['open' => 'k-csat', 'fixed' => 900]],
    'conta-d-svc'         => [$c360 . 'conta.php', ['id' => $bhId], ['open' => 'k-svc', 'fixed' => 900]],
    'conta-d-prio'        => [$c360 . 'conta.php', ['id' => $bhId], ['open' => 'k-prio', 'fixed' => 900]],
    'contratos'           => [$c360 . 'contratos.php', ['st' => 'ativo']],
    'contratos-d'         => [$c360 . 'contratos.php', ['st' => 'ativo'], ['open' => 'c-' . $auroraCtr, 'fixed' => 900]],
    'contrato'            => [$c360 . 'contrato.php', ['id' => $auroraCtr]],
    'contrato-novo'       => [$c360 . 'contrato.php', ['account' => $auroraId]],
    'contrato-incompleto' => [$c360 . 'contrato.php', ['id' => $tempCtr, 'novo' => 1]],
    'contrato-d-venc'     => [$c360 . 'contrato.php', ['id' => $auroraCtr], ['open' => 'k-venc', 'fixed' => 900]],
    'renovacoes'          => [$c360 . 'renovacoes.php'],
    'renovacoes-renovou'  => [$c360 . 'renovacoes.php', [], ['details' => 0]],
    'renovacoes-d'        => [$c360 . 'renovacoes.php', [], ['open' => 'r-' . $firstRenewal, 'fixed' => 900]],
    'painel-risco'        => [$c360 . 'painel.php'],
    'painel-d-risco'      => [$c360 . 'painel.php', [], ['open' => 'churn-risk', 'fixed' => 900]],
    'churn'               => [$c360 . 'churn.php'],
    'churn-d-risco'       => [$c360 . 'churn.php', [], ['open' => 'k-risk', 'fixed' => 900]],
    'churn-d-conta'       => [$c360 . 'churn.php', [], ['open' => 'rk-' . $firstRisk, 'fixed' => 900]],
    'churn-d-evento'      => [$c360 . 'churn.php', [], ['open' => 'e-' . $firstEvent, 'fixed' => 900]],
    'contrato-churn'      => [$c360 . 'contrato.php', ['id' => $auroraCtr], ['details' => 0]],
    'renovacoes-perdeu'   => [$c360 . 'renovacoes.php', [], ['details' => 1]],
    'importar'            => [$c360 . 'importar.php'],
    'config'              => [$c360 . 'config.php'],
    'perfis'              => ['@perfis'],
    'crm-oportunidade'    => ['plugins/crm/front/oportunidade.php', ['id' => $oppOk]],
    'crm-oportunidade-erro' => ['plugins/crm/front/oportunidade.php', ['id' => $oppNoCnpj], ['flash' => '@assertCanWin']],
    'crm-funil'           => ['plugins/crm/front/funil.php'],
    'crm-entrada-erro'    => ['plugins/crm/front/entrada.php', [], ['flash' => 'CNPJ inválido: confira os 14 dígitos.']],
    'sat-painel'          => ['plugins/satisfacao/front/painel.php'],
    'avisos'              => ['plugins/avisos/front/avisos.php', ['source' => 'customer360']],
    'avisos-config'       => ['plugins/avisos/front/config.php'],
    'glpi-contrato'       => ['@nativo', ['id' => $nativeId]],
    'vmo-docs'            => ['plugins/vmo/front/initiative.php', ['id' => $vmoId, 'tab' => 'docs']],
    'vmo-resumo'          => ['plugins/vmo/front/initiative.php', ['id' => $vmoId]],
    'vmo-roadmap'         => ['plugins/vmo/front/roadmap.php'],
    'glpi-cron'           => ['front/crontask.form.php', ['id' => $cronId]],
];
if ($name === 'list') {
    echo implode("\n", array_keys($jobs)) . "\n";
    exit;
}
if (!isset($jobs[$name])) {
    fwrite(STDERR, "instantâneo desconhecido: $name\n");
    exit(1);
}
$outFile = $root . '/public/c360-snaps/' . $name . '.html'; // (as telas incluídas podem reusar $name)
@mkdir(dirname($outFile), 0775, true);
$root0 = $root;
[$script, $get, $opt] = $jobs[$name] + [1 => [], 2 => []];
$_GET = $_REQUEST = $get;
$_POST = [];
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/' . $script;

if (!empty($opt['flash'])) {
    $msg = $opt['flash'];
    if ($msg === '@assertCanWin') {
        try {
            GlpiPlugin\Crm\Conversa::load($oppNoCnpj, true)->assertCanWin();
            $msg = 'Falta preencher dados da oportunidade.';
        } catch (Throwable $e) {
            $msg = $e->getMessage();
        }
    }
    Session::addMessageAfterRedirect($msg, false, ERROR);
}

ob_start();
try {
    if ($script === '@perfis') {
        Html::header('Perfis', '', 'admin', 'profile');
        $p = new Profile();
        $p->getFromDB(4);
        echo "<div class='card'><div class='card-header'><ul class='nav nav-tabs card-header-tabs'><li class='nav-item'><a class='nav-link'>Perfil</a></li><li class='nav-item'><a class='nav-link'>Ativos</a></li>"
            . "<li class='nav-item'><a class='nav-link'>Administração</a></li><li class='nav-item'><a class='nav-link'>CRM</a></li><li class='nav-item'><a class='nav-link active'><i class='ti ti-target-arrow me-1'></i>Customer 360</a></li><li class='nav-item'><a class='nav-link'>Marketing</a></li></ul></div><div class='card-body'>";
        echo "<h3 class='mb-3'>Perfil: " . htmlspecialchars((string) $p->fields['name']) . '</h3>';
        GlpiPlugin\Customer360\ProfileTab::displayTabContentForItem($p);
        echo '</div></div>';
        Html::footer();
    } elseif ($script === '@nativo') {
        Html::header('Contratos', '', 'management', 'contract');
        (new \Contract())->display(['id' => $get['id']]);
        Html::footer();
    } else {
        include $root . '/' . $script;
    }
} catch (Throwable $e) {
    echo '<!--EXC ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . '-->';
}
$html = ob_get_clean();

// ajustes só para a captura: sem barra lateral (exceto na foto do menu), página inteira visível, gaveta aberta se pedido
$fix = '<style id="snapfix">html,body{height:auto!important;overflow:visible!important}.page,.page-wrapper,.page-body,.page-center{height:auto!important;min-height:0!important;overflow:visible!important}'
    . '.toast-container,.alert-dismissible .btn-close{}'
    . (empty($opt['menu']) ? 'aside.navbar-vertical,.navbar-vertical{display:none!important}.page-wrapper,.page{margin-left:0!important;padding-left:0!important}' : '')
    . '</style>';
$js = '<script>window.addEventListener("load",function(){setTimeout(function(){'
    . (!empty($opt['open']) ? 'var k=document.querySelector(\'[data-drawer="' . $opt['open'] . '"]\');if(k){k.click();}' : '')
    . (isset($opt['details']) ? 'var d=document.querySelectorAll("details.c360-pop")[' . (int) $opt['details'] . '];if(d){d.open=true;}' : '')
    . 'setTimeout(function(){document.documentElement.setAttribute("data-snap-h",String(Math.max(document.documentElement.scrollHeight,document.body.scrollHeight)));},700);},900);});</script>';
$root = $root0;
// só o necessário roda no navegador de captura: os scripts do GLPI (editores, polling) travam a captura sem login
$html = preg_replace_callback('#<script\\b[^>]*>.*?</script>#is', fn ($m) => str_contains($m[0], 'drawer.js') || str_contains($m[0], 'customer360.js') ? $m[0] : '', $html);
$html = str_replace('</head>', $fix . '</head>', $html);
$html = str_replace('</body>', $js . '</body>', $html);
file_put_contents($outFile, $html);
echo basename($outFile) . ' ' . strlen($html) . " bytes\n";
