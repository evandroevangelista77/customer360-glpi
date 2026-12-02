<?php
/**
 * Testa as consultas de clientes do assistente do Customer 360 (maior conta, receita, churn, riscos, carteira, contas novas).
 *   sudo -u www-data env GLPI_ROOT=/var/www/glpi php tests/assistente_dados.php
 */
$root = getenv('GLPI_ROOT') ?: '/var/www/glpi';
chdir($root);
require $root . '/vendor/autoload.php';
$kernel = new Glpi\Kernel\Kernel('production');
$kernel->boot();
$user = new User();
$user->getFromDBbyName('glpi');
$auth = new Auth();
$auth->auth_succeded = true;
$auth->user = $user;
Session::init($auth);
$_SESSION['glpi_currenttime'] = date('Y-m-d H:i:s');

$fails = 0;
$cases = [
    'qual a maior?' => 'Maiores contas', 'qual a maior conta?' => 'Maiores contas', 'qual cliente tem a maior receita?' => 'Maiores contas',
    'quais os principais clientes?' => 'Maiores contas', 'qual a menor conta?' => 'Menores contas', 'qual o churn?' => 'Churn de receita',
    'quais clientes estão em risco?' => 'possível churn', 'quais os riscos?' => 'possível churn', 'qual a receita total?' => 'Carteira:',
    'quantos clientes temos?' => 'Carteira:', 'quais clientes novos?' => 'Contas mais recentes', 'O que é o Health Score e como é calculado?' => 'dimensões',
];
foreach ($cases as $q => $needle) {
    $t = GlpiPlugin\Customer360\Assistente::answer($q, true)[0] ?? '';
    $ok = mb_stripos($t, $needle) !== false;
    echo ($ok ? 'OK   ' : 'FALHA') . " $q" . ($ok ? '' : '  -> ' . mb_substr($t, 0, 100)) . "\n";
    $fails += $ok ? 0 : 1;
}
echo $fails ? "\n$fails falha(s)\n" : "\nTudo certo\n";
exit($fails ? 1 : 0);
