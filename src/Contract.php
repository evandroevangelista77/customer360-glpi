<?php

namespace GlpiPlugin\Customer360;

use DateTime;
use RuntimeException;

/**
 * Contrato da conta. O cabeçalho pode estar ligado ao contrato nativo do GLPI (contracts_id),
 * que dá o vínculo com chamados, documentos e o alerta nativo; aqui ficam os dados de receita,
 * os itens/SKU e a origem (RM, CRM ou manual) com o identificador original, para a
 * importação ser idempotente.
 */
class Contract extends Base
{
    public const TYPES = ['novo' => 'Novo', 'renovacao' => 'Renovação', 'aditivo' => 'Aditivo'];

    /** ativo: vigente; renovado: substituído por uma renovação; encerrado: venceu sem renovar; cancelado: rescindido. */
    public const STATUSES = [
        'ativo'     => ['Ativo', '#22c55e'],
        'renovado'  => ['Renovado', '#0ea5e9'],
        'encerrado' => ['Encerrado', '#64748b'],
        'cancelado' => ['Cancelado', '#ef4444'],
    ];

    public const PERIODICITY = ['mensal' => 'Mensal', 'anual' => 'Anual', 'plurianual' => 'Plurianual', 'unico' => 'Pagamento único'];

    public const SOURCES = ['manual' => 'Manual', 'rm' => 'RM (ERP)', 'crm' => 'CRM'];

    public static function getTypeName($nb = 0)
    {
        return $nb > 1 ? 'Contratos' : 'Contrato';
    }

    public static function getIcon()
    {
        return 'ti ti-file-text';
    }

    public static function url(int $id = 0, int $account = 0): string
    {
        return Menu::url('/front/contrato.php') . ($id ? '?id=' . $id : ($account ? '?account=' . $account : ''));
    }

    public static function get(int $id): ?array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id]])->current();
        return $row ?: null;
    }

    /** Dias até o vencimento (negativo = vencido); null se o contrato não tem fim. */
    public static function daysLeft(array $c): ?int
    {
        if (empty($c['date_end']) || $c['date_end'] === '0000-00-00') {
            return null;
        }
        return (int) (new DateTime(date('Y-m-d')))->diff(new DateTime($c['date_end']))->format('%r%a');
    }

    /** Situação para o usuário: Vencido, A vencer (na janela), Vigente ou a situação gravada. */
    public static function situation(array $c): array
    {
        if ($c['status'] !== 'ativo') {
            return self::STATUSES[$c['status']] ?? ['—', '#64748b'];
        }
        $d = self::daysLeft($c);
        if ($d === null) {
            return ['Sem vigência', '#f59e0b'];
        }
        if ($d < 0) {
            return ['Vencido', '#ef4444'];
        }
        if ($d <= Settings::int('window_days')) {
            return ['Vence em ' . $d . ' d', '#f59e0b'];
        }
        return ['Vigente', '#22c55e'];
    }

    // ------------------------------------------------------------------ gravação

    /** Valida e normaliza os campos do formulário ou da importação. */
    public static function clean(array $in): array
    {
        $account = (int) ($in['plugin_customer360_accounts_id'] ?? 0);
        if (!$account || !Account::get($account)) {
            throw new RuntimeException('Escolha a conta do contrato.', 422);
        }
        $number = mb_substr(trim((string) ($in['number'] ?? '')), 0, 100);
        if ($number === '') {
            throw new RuntimeException('Informe o número do contrato.', 422);
        }
        $begin = Ui::parseDate($in['date_begin'] ?? '');
        $end = Ui::parseDate($in['date_end'] ?? '');
        if ($begin && $end && $end < $begin) {
            throw new RuntimeException('O término do contrato é anterior ao início.', 422);
        }
        $annual = Ui::parseMoney((string) ($in['value_annual'] ?? '0'));
        $total = Ui::parseMoney((string) ($in['value_total'] ?? '0'));
        $source = isset(self::SOURCES[$in['source'] ?? '']) ? $in['source'] : 'manual';
        return [
            'plugin_customer360_accounts_id' => $account,
            'number'       => $number,
            'source'       => $source,
            'origin_id'    => ($o = mb_substr(trim((string) ($in['origin_id'] ?? '')), 0, 64)) !== '' ? $o : null,
            'type'         => isset(self::TYPES[$in['type'] ?? '']) ? $in['type'] : 'novo',
            'status'       => isset(self::STATUSES[$in['status'] ?? '']) ? $in['status'] : 'ativo',
            'manufacturer' => mb_substr(trim((string) ($in['manufacturer'] ?? '')), 0, 100),
            'periodicity'  => isset(self::PERIODICITY[$in['periodicity'] ?? '']) ? $in['periodicity'] : 'anual',
            'date_begin'   => $begin,
            'date_end'     => $end,
            'notice_days'  => max(0, min(720, (int) ($in['notice_days'] ?? 0))),
            'value_annual' => $annual,
            'value_total'  => $total > 0 ? $total : $annual,
            'contracts_id' => (int) ($in['contracts_id'] ?? 0),
            'crm_conversas_id' => (int) ($in['crm_conversas_id'] ?? 0),
            'renewal_of'   => (int) ($in['renewal_of'] ?? 0),
            'notes'        => mb_substr(trim((string) ($in['notes'] ?? '')), 0, 4000),
        ];
    }

    public static function save(array $in, int $id = 0): int
    {
        $f = self::clean($in);
        $o = new self();
        if ($id) {
            if (!$o->getFromDB($id)) {
                throw new RuntimeException('Contrato não encontrado.', 404);
            }
            $before = $o->fields;
            $o->update(['id' => $id] + $f);
            if ((float) $before['value_annual'] !== (float) $f['value_annual'] || $before['date_end'] !== $f['date_end'] || $before['status'] !== $f['status']) {
                self::log($id, 'Alteração de valor/vigência/situação: ' . Ui::date($before['date_end']) . ' → ' . Ui::date($f['date_end'])
                    . ', anual ' . number_format((float) $before['value_annual'], 2, ',', '.') . ' → ' . number_format((float) $f['value_annual'], 2, ',', '.')
                    . ', ' . $before['status'] . ' → ' . $f['status']);
            }
            return $id;
        }
        $new = (int) $o->add($f);
        if (!$new) {
            throw new RuntimeException('Não foi possível gravar o contrato.', 500);
        }
        self::log($new, 'Contrato criado (' . (self::SOURCES[$f['source']] ?? 'Manual') . ').');
        if ($f['status'] === 'ativo' && !(int) $f['renewal_of']) {
            Churn::checkWinback((int) $f['plugin_customer360_accounts_id'], $new); // conta que volta depois de uma perda (win-back)
        }
        return $new;
    }

    /** Histórico do contrato (RN-005: alterações preservam origem e histórico). */
    public static function log(int $contract, string $text): void
    {
        global $DB;
        $DB->insert('glpi_plugin_customer360_history', [
            'itemtype' => 'contract', 'items_id' => $contract, 'users_id' => (int) \Session::getLoginUserID(),
            'text' => mb_substr($text, 0, 1000), 'date_creation' => date('Y-m-d H:i:s'),
        ]);
    }

    public static function history(string $type, int $id, int $limit = 20): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => 'glpi_plugin_customer360_history', 'WHERE' => ['itemtype' => $type, 'items_id' => $id], 'ORDER' => 'id DESC', 'LIMIT' => $limit]), false);
    }

    // ------------------------------------------------------------------ contrato nativo do GLPI

    /** Cria o contrato nativo (entidade do cliente) e liga ao cabeçalho. Devolve o id nativo. */
    public static function createNative(int $id): int
    {
        $c = self::get($id);
        if (!$c) {
            throw new RuntimeException('Contrato não encontrado.', 404);
        }
        if ((int) $c['contracts_id']) {
            return (int) $c['contracts_id'];
        }
        $account = Account::get((int) $c['plugin_customer360_accounts_id']);
        $months = 0;
        if ($c['date_begin'] && $c['date_end']) {
            $diff = (new DateTime($c['date_begin']))->diff(new DateTime($c['date_end']));
            $months = $diff->y * 12 + $diff->m + ($diff->d > 15 ? 1 : 0);
        }
        $native = new \Contract();
        $nid = (int) $native->add([
            'name' => $account['name'] . ' · ' . $c['number'], 'num' => $c['number'], 'entities_id' => (int) ($account['customer_entity'] ?? 0),
            'begin_date' => $c['date_begin'], 'duration' => $months, 'notice' => (int) ceil(((int) $c['notice_days']) / 30),
            'comment' => 'Criado pelo Customer 360.',
        ]);
        if (!$nid) {
            throw new RuntimeException('O GLPI não criou o contrato nativo.', 500);
        }
        global $DB;
        $DB->update(self::getTable(), ['contracts_id' => $nid], ['id' => $id]);
        self::log($id, 'Contrato nativo do GLPI criado (#' . $nid . ').');
        return $nid;
    }

    public static function nativeUrl(int $nid): string
    {
        global $CFG_GLPI;
        return $CFG_GLPI['root_doc'] . '/front/contract.form.php?id=' . $nid;
    }

    // ------------------------------------------------------------------ consultas

    /** Contratos de uma conta, os mais recentes primeiro. */
    public static function forAccount(int $account): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $account], 'ORDER' => ['status ASC', 'date_end DESC']]), false);
    }

    public static function items(int $contract): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => 'glpi_plugin_customer360_items', 'WHERE' => ['plugin_customer360_contracts_id' => $contract], 'ORDER' => 'id']), false);
    }

    /** Grava um item/SKU. Chave de origem (origin_id) evita duplicar na reimportação. */
    public static function saveItem(int $contract, array $in, int $id = 0, bool $lenient = false): int
    {
        global $DB;
        $in = SkuLink::apply($in, self::get($contract) ?: [], $lenient); // Catálogo de SKUs (opcional)
        $solution = mb_substr(trim((string) ($in['solution'] ?? '')), 0, 255);
        $sku = mb_substr(trim((string) ($in['sku'] ?? '')), 0, 100);
        if ($solution === '' && $sku === '') {
            throw new RuntimeException('Informe o SKU ou a solução do item.', 422);
        }
        $f = [
            'plugin_customer360_contracts_id' => $contract, 'sku' => $sku, 'solution' => $solution,
            'manufacturer' => mb_substr(trim((string) ($in['manufacturer'] ?? '')), 0, 100),
            'quantity' => max(0, (float) str_replace(',', '.', (string) ($in['quantity'] ?? '1'))),
            'unit' => mb_substr(trim((string) ($in['unit'] ?? '')), 0, 30),
            'value' => Ui::parseMoney((string) ($in['value'] ?? '0')),
            'date_begin' => Ui::parseDate($in['date_begin'] ?? ''), 'date_end' => Ui::parseDate($in['date_end'] ?? ''),
            'origin_id' => ($o = mb_substr(trim((string) ($in['origin_id'] ?? '')), 0, 64)) !== '' ? $o : null,
        ];
        if (!$id && $f['origin_id'] !== null) {
            $found = $DB->request(['SELECT' => 'id', 'FROM' => 'glpi_plugin_customer360_items', 'WHERE' => ['plugin_customer360_contracts_id' => $contract, 'origin_id' => $f['origin_id']]])->current();
            $id = (int) ($found['id'] ?? 0);
        }
        if ($id) {
            $DB->update('glpi_plugin_customer360_items', $f, ['id' => $id]);
            return $id;
        }
        $DB->insert('glpi_plugin_customer360_items', $f);
        return (int) $DB->insertId();
    }

    /** Soma dos itens: precisa bater com o valor do contrato (regra "sem duplicar receita"). */
    public static function itemsTotal(int $contract): float
    {
        global $DB;
        $row = $DB->request(['SELECT' => ['SUM' => 'value AS t'], 'FROM' => 'glpi_plugin_customer360_items', 'WHERE' => ['plugin_customer360_contracts_id' => $contract]])->current();
        return (float) ($row['t'] ?? 0);
    }
}
