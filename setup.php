<?php

/**
 * Plugin "Customer 360" para GLPI 11 e 12.
 *
 * Visão única do cliente (conta → contratos → itens/SKU → receita), renovações
 * (LAER: Land, Adopt, Expand, Renew), Health Score da carteira e priorização.
 * Lê o CRM (oportunidades), a Satisfação (CSAT/NPS) e os chamados do GLPI, e avisa
 * pelo plugin Avisos.
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Menu;

define('PLUGIN_CUSTOMER360_VERSION', '0.4.0');
define('PLUGIN_CUSTOMER360_MIN_GLPI', '11.0.0');
define('PLUGIN_CUSTOMER360_MAX_GLPI', '12.0.99');

function plugin_init_customer360(): void
{
    global $PLUGIN_HOOKS;

    // aba do plugin em Administração → Perfis
    Plugin::registerClass(GlpiPlugin\Customer360\ProfileTab::class, ['addtabon' => [Profile::class]]);
    Plugin::registerClass(Account::class);
    Plugin::registerClass(Contract::class);

    // sessões abertas antes da instalação ainda não têm o direito do plugin
    if (isset($_SESSION['glpiactiveprofile']['id']) && !isset($_SESSION['glpiactiveprofile'][Account::$rightname])) {
        $rights = ProfileRight::getProfileRights($_SESSION['glpiactiveprofile']['id'], [Account::$rightname]);
        $_SESSION['glpiactiveprofile'][Account::$rightname] = (int) ($rights[Account::$rightname] ?? 0);
    }

    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['customer360']     = [Menu::SECTOR => [Account::class]];
    $PLUGIN_HOOKS[Hooks::REDEFINE_MENUS]['customer360'] = 'plugin_customer360_redefine_menus';
    $PLUGIN_HOOKS[Hooks::ADD_CSS]['customer360']        = ['css/customer360.css'];
    $PLUGIN_HOOKS[Hooks::ADD_JAVASCRIPT]['customer360'] = ['js/customer360.js'];

    // Central de Ajuda (assistente): o Customer 360 é um assunto próprio e, nas suas telas, o assistente também responde tudo do CRM
    // (que o alimenta), sem saber de chamados. Só age se a Central estiver ativa.
    $PLUGIN_HOOKS['ajuda_assist']['customer360'] = fn () => \GlpiPlugin\Customer360\Assistente::registration();
}

/** Seção "Customer 360" no menu lateral, logo abaixo do CRM (ou de RH/Financeiro, se o CRM não estiver ativo). */
function plugin_customer360_redefine_menus(array $menu): array
{
    $content = Menu::sideContent();
    unset($menu[Menu::SECTOR]);
    if (!$content) {
        return $menu;
    }
    $section = [Menu::SECTOR => [
        'title'   => 'Customer 360',
        'icon'    => 'ti ti-target-arrow',
        'types'   => [Account::class],
        'content' => $content,
        'default' => reset($content)['page'],
    ]];
    foreach (['crm', 'rh', 'financeiro', 'pmo', 'dashboard'] as $after) {
        if (isset($menu[$after])) {
            $out = [];
            foreach ($menu as $key => $value) {
                $out[$key] = $value;
                if ($key === $after) {
                    $out += $section;
                }
            }
            return $out;
        }
    }
    return $section + $menu;
}

function plugin_version_customer360(): array
{
    return [
        'name'         => 'Customer 360',
        'version'      => PLUGIN_CUSTOMER360_VERSION,
        'author'       => 'Evandro Evangelista',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => ['min' => PLUGIN_CUSTOMER360_MIN_GLPI, 'max' => PLUGIN_CUSTOMER360_MAX_GLPI],
        ],
    ];
}

function plugin_customer360_check_prerequisites(): bool
{
    return true;
}

function plugin_customer360_check_config($verbose = false): bool
{
    return true;
}
