<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Churn;
use GlpiPlugin\Customer360\Contract;
use GlpiPlugin\Customer360\Cron;
use GlpiPlugin\Customer360\Renewal;
use GlpiPlugin\Customer360\Settings;

/** Tabelas, configuração padrão, direitos (com aba em Perfis) e a rotina diária. */
function plugin_customer360_install(): bool
{
    global $DB;

    $charset   = DBConnection::getDefaultCharset();
    $collation = DBConnection::getDefaultCollation();
    $sign      = DBConnection::getDefaultPrimaryKeySignOption();
    $opts      = "ENGINE=InnoDB DEFAULT CHARSET=$charset COLLATE=$collation ROW_FORMAT=DYNAMIC";
    $int       = "int $sign NOT NULL DEFAULT 0";
    $dates     = '`date_creation` timestamp NULL DEFAULT NULL, `date_mod` timestamp NULL DEFAULT NULL';
    $health    = ['delivery', 'adoption', 'executive', 'satisfaction', 'financial', 'renewal'];
    $notes     = implode(', ', array_map(fn ($k) => "`n_$k` decimal(3,1) DEFAULT NULL", $health));

    $tables = [
        // conta (cliente): a chave que liga CRM (CNPJ), chamados/CSAT (entidade do GLPI), contratos e Health Score
        Account::getTable() => "`id` int $sign NOT NULL AUTO_INCREMENT, `name` varchar(255) NOT NULL, `cnpj` varchar(14) DEFAULT NULL, `group_name` varchar(255) DEFAULT NULL,
            `segment` varchar(100) DEFAULT NULL, `abc` varchar(3) DEFAULT NULL, `manufacturer` varchar(100) DEFAULT NULL, `users_id_csm` $int, `users_id_commercial` $int,
            `status` varchar(12) NOT NULL DEFAULT 'ativo', `customer_entity` $int, `contact_name` varchar(150) DEFAULT NULL, `contact_email` varchar(255) DEFAULT NULL,
            `contact_phone` varchar(50) DEFAULT NULL, `cs_since` date DEFAULT NULL, `qbr_last` date DEFAULT NULL, `qbr_next` date DEFAULT NULL, `success_plan` text, $dates,
            PRIMARY KEY (`id`), UNIQUE KEY `cnpj` (`cnpj`), KEY `name` (`name`), KEY `status` (`status`), KEY `users_id_csm` (`users_id_csm`), KEY `customer_entity` (`customer_entity`)",
        // contrato; contracts_id = contrato nativo do GLPI; (source, origin_id) = identificador do RM/CRM (importação idempotente)
        Contract::getTable() => "`id` int $sign NOT NULL AUTO_INCREMENT, `plugin_customer360_accounts_id` $int, `contracts_id` $int, `number` varchar(100) NOT NULL,
            `source` varchar(10) NOT NULL DEFAULT 'manual', `origin_id` varchar(64) DEFAULT NULL, `type` varchar(10) NOT NULL DEFAULT 'novo', `status` varchar(10) NOT NULL DEFAULT 'ativo',
            `manufacturer` varchar(100) DEFAULT NULL, `periodicity` varchar(12) NOT NULL DEFAULT 'anual', `date_begin` date DEFAULT NULL, `date_end` date DEFAULT NULL,
            `notice_days` int NOT NULL DEFAULT 0, `value_annual` decimal(14,2) NOT NULL DEFAULT 0, `value_total` decimal(14,2) NOT NULL DEFAULT 0,
            `crm_conversas_id` $int, `renewal_of` $int, `notes` text, $dates,
            PRIMARY KEY (`id`), UNIQUE KEY `origin` (`source`, `origin_id`), KEY `account` (`plugin_customer360_accounts_id`), KEY `status` (`status`), KEY `date_end` (`date_end`), KEY `crm_conversas_id` (`crm_conversas_id`)",
        'glpi_plugin_customer360_items' => "`id` int $sign NOT NULL AUTO_INCREMENT, `plugin_customer360_contracts_id` $int, `sku` varchar(100) DEFAULT NULL, `solution` varchar(255) DEFAULT NULL,
            `manufacturer` varchar(100) DEFAULT NULL, `quantity` decimal(12,2) NOT NULL DEFAULT 1, `unit` varchar(30) DEFAULT NULL, `value` decimal(14,2) NOT NULL DEFAULT 0,
            `date_begin` date DEFAULT NULL, `date_end` date DEFAULT NULL, `origin_id` varchar(64) DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `origin` (`plugin_customer360_contracts_id`, `origin_id`), KEY `sku` (`sku`)",
        // renovação por contrato: cadência D-90/D-60/D-30; atr = valor anual a renovar
        Renewal::getTable() => "`id` int $sign NOT NULL AUTO_INCREMENT, `plugin_customer360_contracts_id` $int, `plugin_customer360_accounts_id` $int, `stage` varchar(10) NOT NULL DEFAULT 'mapear',
            `users_id_owner` $int, `atr` decimal(14,2) NOT NULL DEFAULT 0, `renewed_value` decimal(14,2) NOT NULL DEFAULT 0, `date_due` date DEFAULT NULL, `crm_conversas_id` $int,
            `new_contract_id` $int, `reason` varchar(255) DEFAULT NULL, `closed_at` datetime DEFAULT NULL, `notes` text, $dates,
            PRIMARY KEY (`id`), KEY `contract` (`plugin_customer360_contracts_id`), KEY `account` (`plugin_customer360_accounts_id`), KEY `stage` (`stage`), KEY `date_due` (`date_due`)",
        // avaliação atual da conta: notas digitadas (n_*), automáticas (a_*), score e status
        'glpi_plugin_customer360_healths' => "`id` int $sign NOT NULL AUTO_INCREMENT, `plugin_customer360_accounts_id` $int, $notes,
            `a_delivery` decimal(3,1) DEFAULT NULL, `a_satisfaction` decimal(3,1) DEFAULT NULL, `auto_detail` text, `critical` tinyint NOT NULL DEFAULT 0, `comment` text,
            `score` decimal(5,1) DEFAULT NULL, `status` varchar(10) NOT NULL DEFAULT 'sem', `users_id` $int, `evaluated_at` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `account` (`plugin_customer360_accounts_id`), KEY `status` (`status`)",
        'glpi_plugin_customer360_health_history' => "`id` int $sign NOT NULL AUTO_INCREMENT, `plugin_customer360_accounts_id` $int, `score` decimal(5,1) NOT NULL DEFAULT 0,
            `status` varchar(10) NOT NULL DEFAULT 'sem', `date_creation` datetime DEFAULT NULL, PRIMARY KEY (`id`), KEY `account` (`plugin_customer360_accounts_id`)",
        // plano de ação do CSM: próximas ações, QBR/EBR, riscos
        'glpi_plugin_customer360_actions' => "`id` int $sign NOT NULL AUTO_INCREMENT, `plugin_customer360_accounts_id` $int, `kind` varchar(10) NOT NULL DEFAULT 'acao',
            `text` varchar(500) NOT NULL, `users_id` $int, `due` date DEFAULT NULL, `done_at` datetime DEFAULT NULL, `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `account` (`plugin_customer360_accounts_id`), KEY `due` (`due`), KEY `done_at` (`done_at`)",
        // avisos já enviados (a rotina diária não repete)
        'glpi_plugin_customer360_alerts' => "`id` int $sign NOT NULL AUTO_INCREMENT, `type` varchar(20) NOT NULL, `items_id` $int, `akey` varchar(40) NOT NULL, `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), UNIQUE KEY `once` (`type`, `items_id`, `akey`)",
        // fila de exceções da importação (contrato sem cliente válido, CNPJ inválido...)
        'glpi_plugin_customer360_exceptions' => "`id` int $sign NOT NULL AUTO_INCREMENT, `source` varchar(20) NOT NULL, `ref` varchar(100) NOT NULL, `reason` varchar(255) NOT NULL,
            `payload` mediumtext, `resolved` tinyint NOT NULL DEFAULT 0, $dates, PRIMARY KEY (`id`), KEY `resolved` (`resolved`), KEY `ref` (`source`, `ref`)",
        // churn: perdas na renovação, cancelamentos e reduções (downsell), com motivo padronizado
        Churn::TABLE => "`id` int $sign NOT NULL AUTO_INCREMENT, `plugin_customer360_accounts_id` $int, `plugin_customer360_contracts_id` $int, `plugin_customer360_renewals_id` $int,
            `kind` varchar(14) NOT NULL, `reason` varchar(20) NOT NULL DEFAULT 'outro', `note` varchar(500) DEFAULT NULL, `value_before` decimal(14,2) NOT NULL DEFAULT 0,
            `value_after` decimal(14,2) NOT NULL DEFAULT 0, `value_lost` decimal(14,2) NOT NULL DEFAULT 0, `event_date` date NOT NULL, `users_id` $int,
            `reactivated_at` datetime DEFAULT NULL, `reactivated_contract_id` $int, `date_creation` datetime DEFAULT NULL,
            PRIMARY KEY (`id`), KEY `account` (`plugin_customer360_accounts_id`), KEY `contract` (`plugin_customer360_contracts_id`), KEY `kind` (`kind`), KEY `event_date` (`event_date`)",
        // trilha de auditoria (contrato, conta)
        'glpi_plugin_customer360_history' => "`id` int $sign NOT NULL AUTO_INCREMENT, `itemtype` varchar(20) NOT NULL, `items_id` $int, `users_id` $int, `text` varchar(1000) NOT NULL,
            `date_creation` datetime DEFAULT NULL, PRIMARY KEY (`id`), KEY `item` (`itemtype`, `items_id`)",
    ];
    foreach ($tables as $table => $def) {
        if (!$DB->tableExists($table)) {
            $DB->doQuery("CREATE TABLE `$table` ($def) $opts");
        }
    }

    // configuração padrão (só o que ainda não existe)
    $current = Config::getConfigurationValues(Settings::CONTEXT);
    $missing = array_diff_key(Settings::DEFAULTS, $current);
    if ($missing) {
        Config::setConfigurationValues(Settings::CONTEXT, $missing);
    }

    // direito do plugin: administrador (quem edita a configuração) = tudo, inclusive valores; demais perfis = só leitura
    $right = Account::$rightname;
    if (!countElementsInTable(ProfileRight::getTable(), ['name' => $right])) {
        ProfileRight::addProfileRights([$right]);
        $admin = READ | CREATE | UPDATE | PURGE | Account::FIN;
        foreach ($DB->request(['SELECT' => ['id'], 'FROM' => Profile::getTable(), 'WHERE' => ['interface' => 'central']]) as $row) {
            $config = ProfileRight::getProfileRights($row['id'], ['config'])['config'] ?? 0;
            $DB->update(ProfileRight::getTable(), ['rights' => ($config & UPDATE) ? $admin : READ], ['profiles_id' => $row['id'], 'name' => $right]);
        }
    }
    // vale já na sessão aberta, sem novo login
    if (isset($_SESSION['glpiactiveprofile']['id'])) {
        $now = ProfileRight::getProfileRights($_SESSION['glpiactiveprofile']['id'], [$right]);
        $_SESSION['glpiactiveprofile'][$right] = (int) ($now[$right] ?? 0);
    }
    unset($_SESSION['glpimenu']);

    CronTask::register(Cron::class, 'customer360daily', DAY_TIMESTAMP, [
        'comment' => 'Customer 360: abre renovações, avisa vencimentos e recalcula o Health Score',
        'mode'    => CronTask::MODE_EXTERNAL,
    ]);

    // Central de Ajuda: liga o assunto Customer 360 no assistente uma vez (depois o administrador decide em Configuração → "O assistente conversa com")
    try {
        if (class_exists(\GlpiPlugin\Ajuda\Settings::class) && Settings::get('assist_on', '0') !== '1') {
            $keys = array_filter(array_map('trim', explode(',', \GlpiPlugin\Ajuda\Settings::get('assist_plugins'))));
            if (!in_array('customer360', $keys, true)) {
                $keys[] = 'customer360';
                \GlpiPlugin\Ajuda\Settings::set(['assist_plugins' => implode(',', $keys)]);
            }
            Settings::set(['assist_on' => '1']);
        }
    } catch (\Throwable $e) {
        // sem a Central de Ajuda, segue sem o assistente
    }
    return true;
}

function plugin_customer360_uninstall(): bool
{
    global $DB;
    foreach ([Churn::TABLE, 'glpi_plugin_customer360_history', 'glpi_plugin_customer360_exceptions', 'glpi_plugin_customer360_alerts', 'glpi_plugin_customer360_actions',
        'glpi_plugin_customer360_health_history', 'glpi_plugin_customer360_healths', Renewal::getTable(), 'glpi_plugin_customer360_items', Contract::getTable(), Account::getTable()] as $table) {
        $DB->dropTable($table, true);
    }
    Config::deleteConfigurationValues(Settings::CONTEXT, array_keys(Settings::DEFAULTS));
    ProfileRight::deleteProfileRights([Account::$rightname]);
    CronTask::unregister('customer360');
    unset($_SESSION['glpimenu']);
    return true;
}
