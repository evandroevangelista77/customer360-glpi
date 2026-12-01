<?php

namespace GlpiPlugin\Customer360;

use Plugin;
use RuntimeException;

/**
 * Ponte com o plugin CRM (somente por classes públicas e tabelas dele).
 *  - CRM → CS: venda ganha (status 2) vira conta + contrato.
 *  - CS → CRM: a renovação gera uma oportunidade de renovação no funil do CRM.
 * A chave de ligação é o CNPJ (o CRM guarda como texto), com o nome da empresa como alternativa.
 */
class Crm
{
    public static function available(): bool
    {
        return Plugin::isPluginActive('crm') && class_exists(\GlpiPlugin\Crm\Conversa::class);
    }

    public static function table(): string
    {
        return \GlpiPlugin\Crm\Conversa::getTable();
    }

    /** Endereço da oportunidade no CRM (a raiz do plugin crm, não a do Customer 360). */
    public static function oppUrl(int $id): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/plugins/crm/front/oportunidade.php?id=' . $id;
    }

    private static function cnpjSql(): string
    {
        return "REPLACE(REPLACE(REPLACE(IFNULL(cnpj, ''), '.', ''), '/', ''), '-', '')";
    }

    /** Oportunidades do CRM desta conta (por CNPJ ou nome da empresa), das mais novas para as mais antigas. */
    public static function forAccount(array $account, int $limit = 15): array
    {
        global $DB;
        if (!self::available()) {
            return [];
        }
        $t = self::table();
        $or = [];
        if (!empty($account['cnpj'])) {
            $or[] = self::cnpjSql() . " = '" . $DB->escape($account['cnpj']) . "'";
        }
        $or[] = "company = '" . $DB->escape($account['name']) . "'";
        $r = $DB->doQuery('SELECT id, name, company, status, value, subject, date_closed, date_creation FROM `' . $t . '` WHERE (' . implode(' OR ', $or) . ') ORDER BY id DESC LIMIT ' . (int) $limit);
        $rows = [];
        while ($r && ($row = $r->fetch_assoc())) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** Vendas ganhas no CRM que ainda não viraram contrato no Customer 360. */
    public static function wonPending(int $limit = 50): array
    {
        global $DB;
        if (!self::available()) {
            return [];
        }
        $t = self::table();
        $c = Contract::getTable();
        $r = $DB->doQuery("SELECT o.id, o.name, o.company, o.cnpj, o.value, o.subject, o.date_closed FROM `$t` o
            WHERE o.status = " . (int) \GlpiPlugin\Crm\Conversa::WON . " AND NOT EXISTS (SELECT 1 FROM `$c` k WHERE k.crm_conversas_id = o.id)
            AND NOT EXISTS (SELECT 1 FROM `" . Renewal::getTable() . "` r WHERE r.crm_conversas_id = o.id)
            ORDER BY o.date_closed DESC LIMIT " . (int) $limit);
        $rows = [];
        while ($r && ($row = $r->fetch_assoc())) {
            $rows[] = $row;
        }
        return $rows;
    }

    /** Venda ganha → conta (achada pelo CNPJ/nome ou criada) + contrato "novo". Devolve [conta, contrato]. */
    public static function importWon(int $oppId): array
    {
        global $DB;
        $o = $DB->request(['FROM' => self::table(), 'WHERE' => ['id' => $oppId, 'status' => \GlpiPlugin\Crm\Conversa::WON]])->current();
        if (!$o) {
            throw new RuntimeException('Oportunidade ganha não encontrada no CRM.', 404);
        }
        if (countElementsInTable(Contract::getTable(), ['crm_conversas_id' => $oppId])) {
            throw new RuntimeException('Esta venda já virou contrato.', 422);
        }
        $name = trim((string) ($o['company'] ?: $o['name']));
        if ($name === '') {
            throw new RuntimeException('A oportunidade não tem empresa nem nome.', 422);
        }
        $cnpj = Account::cnpj($o['cnpj']);
        if ($cnpj !== '' && !Account::cnpjValid($cnpj)) {
            $cnpj = '';
        }
        [$acc] = Account::findOrCreate($name, $cnpj, ['status' => 'onboarding', 'contact_name' => (string) $o['name'], 'contact_email' => filter_var($o['email'] ?? '', FILTER_VALIDATE_EMAIL) ? $o['email'] : '']);
        $closed = $o['date_closed'] ? substr((string) $o['date_closed'], 0, 10) : date('Y-m-d');
        // dados do contrato preenchidos no CRM (0.8.0): início, duração, aviso prévio e tipo
        $start = !empty($o['contract_start']) ? substr((string) $o['contract_start'], 0, 10) : $closed;
        $months = (int) ($o['contract_months'] ?? 0);
        $end = $months > 0 ? (new \DateTime($start))->modify("+$months months")->modify('-1 day')->format('Y-m-d') : '';
        $contract = Contract::save([
            'plugin_customer360_accounts_id' => $acc['id'], 'number' => 'CRM-' . $oppId, 'source' => 'crm', 'origin_id' => (string) $oppId, 'type' => $o['contract_type'] ?? 'novo', 'status' => 'ativo',
            'date_begin' => $start, 'date_end' => $end, 'notice_days' => (int) ($o['contract_notice'] ?? 0), 'value_annual' => $o['value'], 'value_total' => $o['value'], 'crm_conversas_id' => $oppId,
            'notes' => 'Criado a partir da venda ganha no CRM: ' . ($o['subject'] ?: $name) . '. ' . ($end !== '' ? 'Vigência e aviso prévio vieram do CRM; falta conferir os itens.' : 'Complete vigência, itens e aviso prévio.'),
        ]);
        // itens da proposta (SKU) seguem para o contrato
        if (class_exists(\GlpiPlugin\Crm\Item::class) && $DB->tableExists(\GlpiPlugin\Crm\Item::getTable())) {
            foreach (\GlpiPlugin\Crm\Item::forConversa($oppId) as $i) {
                Contract::saveItem($contract, ['sku' => (string) $i['sku'], 'solution' => $i['description'], 'quantity' => (string) $i['quantity'], 'unit' => (string) $i['unit'],
                    'value' => number_format((float) $i['quantity'] * (float) $i['unit_price'], 2, ',', '.'), 'origin_id' => 'crm-' . $i['id']], 0, true);
            }
        }
        return [$acc, $contract];
    }

    /** Renovação → oportunidade no funil do CRM. Devolve o id da oportunidade. */
    public static function createRenewal(int $renewalId): int
    {
        global $DB;
        if (!self::available()) {
            throw new RuntimeException('O plugin CRM não está ativo.', 422);
        }
        $r = Renewal::get($renewalId);
        $c = $r ? Contract::get((int) $r['plugin_customer360_contracts_id']) : null;
        $acc = $r ? Account::get((int) $r['plugin_customer360_accounts_id']) : null;
        if (!$r || !$c || !$acc) {
            throw new RuntimeException('Renovação não encontrada.', 404);
        }
        if ((int) $r['crm_conversas_id'] && countElementsInTable(self::table(), ['id' => (int) $r['crm_conversas_id']])) {
            return (int) $r['crm_conversas_id'];
        }
        if ($acc['contact_email'] === '' && $acc['contact_phone'] === '') {
            throw new RuntimeException('Informe o e-mail ou o telefone do contato na conta: o CRM exige um contato.', 422);
        }
        $opp = \GlpiPlugin\Crm\Conversa::createEntry([
            'name' => $acc['contact_name'] !== '' ? $acc['contact_name'] : $acc['name'], 'company' => $acc['name'], 'cnpj' => $acc['cnpj'] ?? '',
            'email' => $acc['contact_email'], 'numero_wa' => $acc['contact_phone'], 'client_type' => 'privado', 'source' => 'indicacao',
            'subject' => 'Renovação · ' . $c['number'] . ' · vence em ' . Ui::date($c['date_end']),
            'notes' => 'Aberta pelo Customer 360 (renovação do contrato ' . $c['number'] . ').', 'value' => (string) $r['atr'],
        ], [], []);
        $owner = (int) $r['users_id_owner'];
        if ($owner) {
            $DB->update(self::table(), ['users_id_attendant' => $owner], ['id' => $opp]);
        }
        $DB->update(self::table(), ['contract_type' => 'renovacao'], ['id' => $opp]);
        if (class_exists(\GlpiPlugin\Crm\Item::class) && $DB->tableExists(\GlpiPlugin\Crm\Item::getTable())) {
            \GlpiPlugin\Crm\Item::copyFromContract($opp, Contract::items((int) $c['id'])); // a renovação nasce com os itens do contrato
        }
        $DB->update(Renewal::getTable(), ['crm_conversas_id' => $opp, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $renewalId]);
        Contract::log((int) $c['id'], 'Oportunidade de renovação criada no CRM (#' . $opp . ').');
        return $opp;
    }

    /** Renovações em aberto cuja oportunidade já foi ganha no CRM (falta registrar a renovação). */
    public static function renewalsWon(): array
    {
        global $DB;
        if (!self::available()) {
            return [];
        }
        $ids = [];
        $r = $DB->doQuery('SELECT r.id FROM `' . Renewal::getTable() . '` r JOIN `' . self::table() . '` o ON o.id = r.crm_conversas_id WHERE r.stage IN (\'mapear\',\'propor\',\'fechar\') AND o.status = ' . (int) \GlpiPlugin\Crm\Conversa::WON);
        while ($r && ($row = $r->fetch_assoc())) {
            $ids[] = (int) $row['id'];
        }
        return $ids;
    }
}
