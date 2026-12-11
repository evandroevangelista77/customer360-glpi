<?php

namespace GlpiPlugin\Customer360;

use Session;

/** Seção "Customer 360" do menu lateral e endereços dos recursos do plugin. */
class Menu
{
    public const SECTOR = 'customer360';

    public static function url(string $path): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/customer360' . $path;
    }

    /** Endereço relativo, como o menu do GLPI espera. */
    public static function page(string $path): string
    {
        return '/plugins/customer360' . $path;
    }

    public static function css(): string
    {
        $file = dirname(__DIR__) . '/public/css/customer360.css';
        $v = PLUGIN_CUSTOMER360_VERSION . '-' . (is_file($file) ? filemtime($file) : 0);
        return "<link rel='stylesheet' href='" . htmlspecialchars(self::url('/css/customer360.css') . '?m=' . $v, ENT_QUOTES) . "'>";
    }

    /** Itens da seção conforme os direitos. */
    public static function content(): array
    {
        $items = [];
        if (Account::canView()) {
            $items['painel'] = ['title' => 'Painel executivo', 'page' => self::page('/front/painel.php'), 'icon' => 'ti ti-chart-donut-3'];
            $items['contas'] = ['title' => 'Contas', 'page' => self::page('/front/contas.php'), 'icon' => 'ti ti-building-community',
                'links' => Account::canCreate() ? ['add' => self::page('/front/conta.php'), 'search' => self::page('/front/contas.php')] : []];
            $items['contratos'] = ['title' => 'Contratos', 'page' => self::page('/front/contratos.php'), 'icon' => 'ti ti-file-text',
                'links' => Account::canCreate() ? ['add' => self::page('/front/contrato.php'), 'search' => self::page('/front/contratos.php')] : []];
            $items['renovacoes'] = ['title' => 'Renovações', 'page' => self::page('/front/renovacoes.php'), 'icon' => 'ti ti-refresh'];
            $items['churn'] = ['title' => 'Churn', 'page' => self::page('/front/churn.php'), 'icon' => 'ti ti-door-exit'];
            if (Account::canUpdate()) {
                $items['importar'] = ['title' => 'Importar (RM, CRM, carteira)', 'page' => self::page('/front/importar.php'), 'icon' => 'ti ti-file-import'];
                $items['config'] = ['title' => 'Configurações', 'page' => self::page('/front/config.php'), 'icon' => 'ti ti-settings'];
            }
        }
        return $items;
    }

    /** Menu lateral: uma só entrada. As telas do plugin ficam em abas no topo de cada página (padrão do NOC 360). */
    public static function sideContent(): array
    {
        $items = self::content();
        if (!$items) {
            return [];
        }
        $first = reset($items);
        return [self::SECTOR => ['title' => 'Customer 360', 'page' => $first['page'], 'icon' => $first['icon']]];
    }

    /** Barra do plugin no topo: marca + abas (padrão OAK; ver AppBar). Sem $active, acha a aba pelo endereço. */
    public static function tabs(string $active = ''): string
    {
        $items = self::content();
        return count($items) < 2 ? '' : AppBar::render($items, $active, ['key' => 'customer360', 'name' => 'Customer 360', 'icon' => 'ti ti-building-community', 'color' => '#0891b2']);
    }

    public static function header(string $title, string $item): void
    {
        \Html::header($title, '', self::SECTOR, self::SECTOR);
        echo self::css();
        echo \Html::script(self::url('/js/drawer.js'), ['version' => PLUGIN_CUSTOMER360_VERSION . '-' . @filemtime(dirname(__DIR__) . '/public/js/drawer.js')], false);
        echo self::assistant($item);
        echo self::tabs($item);
    }

    /**
     * Botão "Dúvida sobre Customer 360?" com o assistente da Central de Ajuda fechado nesse assunto (e no do CRM, que o alimenta).
     * Sem a Central, ou com o assunto desligado em Configuração → "O assistente conversa com", não mostra nada.
     */
    public static function assistant(string $screen = ''): string
    {
        if (!\Plugin::isPluginActive('ajuda') || !class_exists(\GlpiPlugin\Ajuda\Embed::class)) {
            return '';
        }
        try {
            return \GlpiPlugin\Ajuda\Embed::assistant(['context' => ['subject' => Assistente::KEY, 'screen' => $screen]]);
        } catch (\Throwable $e) {
            return '';
        }
    }

    /** Fecha a página: imprime as gavetas registradas e o rodapé do GLPI. */
    public static function footer(): void
    {
        echo Drawer::flush();
        \Html::footer();
    }

    /** Página protegida: exige login e o direito (e, se pedido, o de edição). */
    public static function guard(bool $edit = false): void
    {
        Session::checkLoginUser();
        if (!Account::canView() || ($edit && !Account::canUpdate())) {
            throw new \Glpi\Exception\Http\AccessDeniedHttpException();
        }
    }
}
