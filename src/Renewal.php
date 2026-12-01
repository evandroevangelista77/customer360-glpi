<?php

namespace GlpiPlugin\Customer360;

use DateTime;
use RuntimeException;

/**
 * Renovação de um contrato (fase RENEW do LAER): cadência D-90 Mapear, D-60 Propor, D-30 Fechar.
 * ATR = valor anual disponível para renovar. Ao fechar como renovado, nasce o novo contrato
 * ligado ao original (renewal_of); como perdido, a perda fica registrada com o motivo.
 */
class Renewal extends Base
{
    public const STAGES = [
        'mapear'   => ['D-90 · Mapear', 'ATR do período, saúde da conta e decisores.', '#3b82f6'],
        'propor'   => ['D-60 · Propor', 'Revisão do valor entregue e proposta de renovação com o Comercial.', '#f59e0b'],
        'fechar'   => ['D-30 · Fechar', 'Negociação, cotação via SalesOps e renovação antes do vencimento.', '#ef4444'],
        'renovado' => ['Renovado', 'Renovação concluída.', '#22c55e'],
        'perdido'  => ['Perdido', 'Contrato não renovado.', '#64748b'],
    ];

    public const OPEN = ['mapear', 'propor', 'fechar'];

    public static function getTypeName($nb = 0)
    {
        return $nb > 1 ? 'Renovações' : 'Renovação';
    }

    public static function getIcon()
    {
        return 'ti ti-refresh';
    }

    public static function get(int $id): ?array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id]])->current();
        return $row ?: null;
    }

    /** Responsável da renovação em aberto do contrato (0 se não há). */
    public static function ownerOf(int $contract): int
    {
        global $DB;
        $r = $DB->request(['SELECT' => 'users_id_owner', 'FROM' => self::getTable(), 'WHERE' => ['plugin_customer360_contracts_id' => $contract, 'stage' => self::OPEN], 'LIMIT' => 1])->current();
        return (int) ($r['users_id_owner'] ?? 0);
    }

    /** Etapa da cadência para os dias que faltam. */
    public static function suggested(?int $days): string
    {
        if ($days === null || $days > 60) {
            return 'mapear';
        }
        return $days > 30 ? 'propor' : 'fechar';
    }

    /** Abre a renovação do contrato se ainda não houver uma em aberto. Devolve o id (ou 0 se não cabe). */
    public static function ensureFor(array $contract): int
    {
        global $DB;
        if ($contract['status'] !== 'ativo' || empty($contract['date_end'])) {
            return 0;
        }
        $open = $DB->request(['SELECT' => 'id', 'FROM' => self::getTable(), 'WHERE' => ['plugin_customer360_contracts_id' => $contract['id'], 'stage' => self::OPEN]])->current();
        if ($open) {
            return (int) $open['id'];
        }
        $done = countElementsInTable(self::getTable(), ['plugin_customer360_contracts_id' => $contract['id'], 'stage' => ['renovado', 'perdido']]);
        if ($done) {
            return 0;
        }
        $acc = Account::get((int) $contract['plugin_customer360_accounts_id']);
        $r = new self();
        $id = (int) $r->add([
            'plugin_customer360_contracts_id' => (int) $contract['id'], 'plugin_customer360_accounts_id' => (int) $contract['plugin_customer360_accounts_id'],
            'stage' => self::suggested(Contract::daysLeft($contract)), 'users_id_owner' => (int) ($acc['users_id_commercial'] ?: $acc['users_id_csm'] ?: 0),
            'atr' => (float) $contract['value_annual'], 'date_due' => $contract['date_end'],
        ]);
        if ($id) {
            Contract::log((int) $contract['id'], 'Renovação aberta (ATR ' . number_format((float) $contract['value_annual'], 2, ',', '.') . ').');
        }
        return $id;
    }

    public static function setStage(int $id, string $stage): void
    {
        global $DB;
        if (!in_array($stage, self::OPEN, true)) {
            throw new RuntimeException('Etapa inválida.', 422);
        }
        $DB->update(self::getTable(), ['stage' => $stage, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
    }

    /** Renovado: baixa o contrato antigo e cria o novo. Perdido: registra o motivo. Devolve o id do novo contrato (ou 0). */
    public static function close(int $id, string $result, float $renewed = 0.0, string $reason = '', string $reasonCode = 'outro'): int
    {
        global $DB;
        $r = self::get($id);
        $c = $r ? Contract::get((int) $r['plugin_customer360_contracts_id']) : null;
        if (!$r || !$c || !in_array($r['stage'], self::OPEN, true)) {
            throw new RuntimeException('Renovação não encontrada ou já encerrada.', 404);
        }
        $acc = Account::get((int) $r['plugin_customer360_accounts_id']);
        $now = date('Y-m-d H:i:s');
        $new = 0;
        if ($result === 'renovado') {
            if ($renewed <= 0) {
                throw new RuntimeException('Informe o valor anual renovado.', 422);
            }
            $months = 12;
            if ($c['date_begin'] && $c['date_end']) {
                $d = (new DateTime($c['date_begin']))->diff((new DateTime($c['date_end']))->modify('+1 day'));
                $months = max(1, $d->y * 12 + $d->m);
            }
            $begin = $c['date_end'] ? (new DateTime($c['date_end']))->modify('+1 day')->format('Y-m-d') : date('Y-m-d');
            $end = (new DateTime($begin))->modify("+$months months")->modify('-1 day')->format('Y-m-d');
            $new = Contract::save([
                'plugin_customer360_accounts_id' => $c['plugin_customer360_accounts_id'], 'number' => $c['number'] . ' (renovação ' . substr($begin, 0, 4) . ')',
                'source' => 'manual', 'type' => 'renovacao', 'status' => 'ativo', 'manufacturer' => $c['manufacturer'], 'periodicity' => $c['periodicity'],
                'date_begin' => $begin, 'date_end' => $end, 'notice_days' => $c['notice_days'], 'value_annual' => $renewed, 'value_total' => $renewed * ($months / 12),
                'renewal_of' => $c['id'], 'crm_conversas_id' => $r['crm_conversas_id'],
            ]);
            $DB->update(Contract::getTable(), ['status' => 'renovado', 'date_mod' => $now], ['id' => $c['id']]);
            Contract::log((int) $c['id'], 'Renovado: novo contrato #' . $new . ' com valor anual ' . number_format($renewed, 2, ',', '.') . '.');
            $DB->update(self::getTable(), ['stage' => 'renovado', 'renewed_value' => $renewed, 'new_contract_id' => $new, 'closed_at' => $now, 'date_mod' => $now], ['id' => $id]);
            Notify::send('renovado', Notify::owners($acc), 'Renovação concluída: ' . $acc['name'],
                'Contrato ' . $c['number'] . ' renovado' . (Account::canFin() ? ' por R$ ' . number_format($renewed, 2, ',', '.') . '/ano' : '') . '.', 'success',
                Menu::page('/front/renovacoes.php'), ['Conta' => $acc['name'], 'Contrato' => $c['number']], [Account::class, (int) $acc['id']]);
            return $new;
        }
        if ($result !== 'perdido') {
            throw new RuntimeException('Resultado inválido.', 422);
        }
        $reasonCode = isset(Churn::REASONS[$reasonCode]) ? $reasonCode : 'outro';
        $label = Churn::reasonLabel($reasonCode) . ($reason !== '' ? ': ' . $reason : '');
        $DB->update(self::getTable(), ['stage' => 'perdido', 'renewed_value' => 0, 'reason' => mb_substr($label, 0, 255), 'closed_at' => $now, 'date_mod' => $now], ['id' => $id]);
        Churn::fromRenewal($r, $c, $reasonCode, $reason);
        $DB->update(Contract::getTable(), ['status' => 'encerrado', 'date_mod' => $now], ['id' => $c['id']]);
        Contract::log((int) $c['id'], 'Não renovado (' . Churn::reasonLabel($reasonCode) . ')' . ($reason !== '' ? ': ' . $reason : '') . '.');
        Notify::send('perdido', Notify::owners($acc), 'Renovação perdida: ' . $acc['name'], 'Contrato ' . $c['number'] . ' não foi renovado' . ($reason !== '' ? ': ' . $reason : '') . '.', 'danger',
            Menu::page('/front/renovacoes.php'), ['Conta' => $acc['name'], 'Contrato' => $c['number']], [Account::class, (int) $acc['id']]);
        return 0;
    }

    /** Renovações em aberto com contrato e conta, da mais próxima para a mais distante. */
    public static function openList(): array
    {
        global $DB;
        $rows = [];
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['stage' => self::OPEN], 'ORDER' => 'date_due ASC']) as $r) {
            $r['contract'] = Contract::get((int) $r['plugin_customer360_contracts_id']);
            $r['account'] = Account::get((int) $r['plugin_customer360_accounts_id']);
            if ($r['contract'] && $r['account']) {
                $rows[] = $r;
            }
        }
        return $rows;
    }

    /** Taxas dos últimos 12 meses sobre as renovações fechadas. */
    public static function rates(int $months = 12): array
    {
        global $DB;
        $since = date('Y-m-d', strtotime("-$months months"));
        $atr = $kept = $renewed = 0.0;
        $won = $lost = 0;
        foreach ($DB->request(['FROM' => self::getTable(), 'WHERE' => ['stage' => ['renovado', 'perdido'], ['closed_at' => ['>=', $since]]]]) as $r) {
            $atr += (float) $r['atr'];
            if ($r['stage'] === 'renovado') {
                $won++;
                $renewed += (float) $r['renewed_value'];
                $kept += min((float) $r['atr'], (float) $r['renewed_value']);
            } else {
                $lost++;
            }
        }
        return [
            'atr' => $atr, 'renewed' => $renewed, 'won' => $won, 'lost' => $lost,
            'grr' => $atr > 0 ? round(100 * $kept / $atr, 1) : null,
            'nrr' => $atr > 0 ? round(100 * $renewed / $atr, 1) : null,
            'rate' => $won + $lost > 0 ? round(100 * $won / ($won + $lost), 1) : null,
        ];
    }
}
