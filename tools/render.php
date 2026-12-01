<?php
/**
 * Renderiza as telas do plugin pela linha de comando (sessão simulada do usuário glpi, perfil Super-Admin)
 * e confere se alguma devolve erro/aviso PHP. Com --save grava os HTML em um diretório (para ver no navegador).
 *
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tools/render.php [--only=conta] [--save=/var/www/glpi/public/c360-snaps]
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
// o GLPI 12 valida a sessão pelo registro em glpi_users_sessions: cria um provisório e remove ao terminar
$_SESSION['glpiname'] = $user->fields['name'];
$_SESSION['valid_id'] = session_id();
$_SESSION['login_session_uid'] = 'c360-render-' . bin2hex(random_bytes(4));
if ($DB->tableExists('glpi_users_sessions')) {
    $DB->insert('glpi_users_sessions', ['users_id' => (int) $user->getID(), 'login_session_uid' => $_SESSION['login_session_uid'], 'session_file' => 'c360-render',
        'ip_address' => '127.0.0.1', 'user_agent' => 'c360-render', 'auth_type' => 1, 'created_at' => date('Y-m-d H:i:s')]);
    register_shutdown_function(fn () => $DB->delete('glpi_users_sessions', ['login_session_uid' => $_SESSION['login_session_uid']]));
}
$_SESSION['glpiactiveprofile']['plugin_customer360'] = READ | CREATE | UPDATE | PURGE | GlpiPlugin\Customer360\Account::FIN;

$save = null;
$only = null;
foreach ($argv as $a) {
    if (str_starts_with($a, '--save=')) {
        $save = substr($a, 7);
        @mkdir($save, 0775, true);
    }
    if (str_starts_with($a, '--only=')) { // o Html::header só imprime o layout uma vez por processo: uma tela por execução
        $only = substr($a, 7);
    }
}
$acc = $DB->request(['SELECT' => 'id', 'FROM' => GlpiPlugin\Customer360\Account::getTable(), 'ORDER' => 'id', 'LIMIT' => 1])->current();
$ctr = $DB->request(['SELECT' => 'id', 'FROM' => GlpiPlugin\Customer360\Contract::getTable(), 'ORDER' => 'id', 'LIMIT' => 1])->current();
$pages = [
    'painel' => ['/front/painel.php', []], 'contas' => ['/front/contas.php', []], 'conta' => ['/front/conta.php', ['id' => (int) ($acc['id'] ?? 0)]], 'conta-nova' => ['/front/conta.php', []],
    'contratos' => ['/front/contratos.php', []], 'contrato' => ['/front/contrato.php', ['id' => (int) ($ctr['id'] ?? 0)]], 'renovacoes' => ['/front/renovacoes.php', []], 'churn' => ['/front/churn.php', []],
    'importar' => ['/front/importar.php', []], 'config' => ['/front/config.php', []],
];
$bad = 0;
foreach ($pages as $key => [$path, $get]) {
    if ($only !== null && $only !== $key) {
        continue;
    }
    $_GET = $_REQUEST = $get;
    $_POST = [];
    $_SERVER['REQUEST_METHOD'] = 'GET';
    $_SERVER['REQUEST_URI'] = '/plugins/customer360' . $path;
    $warnings = [];
    set_error_handler(function ($no, $str, $file, $line) use (&$warnings) {
        $warnings[] = "$str @ " . basename($file) . ":$line";
        return true;
    });
    ob_start();
    try {
        include $root . '/plugins/customer360' . $path;
    } catch (Throwable $e) {
        echo '<!--EXC ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine() . '-->';
        $warnings[] = 'EXCEÇÃO: ' . $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine();
    }
    $html = ob_get_clean();
    restore_error_handler();
    $ok = !$warnings && strlen($html) > 2000 && !preg_match('/Fatal error|Stack trace/', $html);
    $bad += $ok ? 0 : 1;
    echo ($ok ? 'OK   ' : 'FALHA') . " $key (" . strlen($html) . " bytes)\n";
    foreach (array_slice($warnings, 0, 5) as $w) {
        echo "       $w\n";
    }
    if ($save) {
        file_put_contents("$save/$key.html", $html);
    }
}
exit($bad ? 1 : 0);
