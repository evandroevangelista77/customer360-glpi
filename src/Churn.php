<?php

namespace GlpiPlugin\Customer360;

use DateTime;
use RuntimeException;

/**
 * Controle de churn: perdas na renovação, cancelamentos no meio da vigência e reduções (downsell), cada um como um
 * evento com data, valor, motivo padronizado e quem registrou. Dos eventos saem o churn de receita e o churn de
 * clientes (logo churn) por período, o ranking de motivos, as contas perdidas e o win-back (conta que volta a ter
 * contrato ativo depois da perda).
 *
 *  - Churn de receita bruto = (receita perdida + reduções) ÷ ARR dos contratos ativos no início do período.
 *  - Churn de clientes      = contas perdidas no período (perda ou cancelamento e nenhum contrato ativo hoje) ÷ contas ativas no início.
 */
class Churn
{
    public const TABLE = 'glpi_plugin_customer360_churn';

    public const KINDS = [
        'perda'        => ['Perda na renovação', '#64748b'],
        'cancelamento' => ['Cancelamento', '#ef4444'],
        'reducao'      => ['Redução (downsell)', '#f59e0b'],
    ];

    public const REASONS = [
        'preco'        => 'Preço',
        'concorrente'  => 'Concorrente',
        'orcamento'    => 'Orçamento / verba',
        'decisor'      => 'Troca de decisor',
        'servico'      => 'Insatisfação com o serviço',
        'produto'      => 'Produto / tecnologia',
        'fim'          => 'Fim do projeto ou da necessidade',
        'fusao'        => 'Fusão, aquisição ou encerramento do cliente',
        'inadimplencia' => 'Inadimplência',
        'outro'        => 'Outro',
    ];

    public const PERIODS = [90 => 'Últimos 90 dias', 180 => 'Últimos 180 dias', 365 => 'Últimos 12 meses', 730 => 'Últimos 24 meses'];

    /** Sinais de possível churn: rótulo, cor e peso na pontuação de risco. */
    public const SIGNALS = [
        'vermelho'    => ['Health Score Vermelho', '#ef4444', 3],
        'vencido'     => ['Contrato vencido e ainda ativo', '#ef4444', 3],
        'csat'        => ['CSAT abaixo do limite', '#f59e0b', 2],
        'sla'         => ['Chamados com prazo vencido', '#f59e0b', 2],
        'renov_risco' => ['Renovação próxima com saúde em risco', '#f59e0b', 2],
        'sem_plano'   => ['Renovação próxima sem plano de sucesso', '#6366f1', 1],
    ];

    public const LEVELS = ['alto' => ['Alto', '#ef4444'], 'medio' => ['Médio', '#f59e0b'], 'baixo' => ['Baixo', '#3b82f6']];

    public static function reasonLabel(string $code): string
    {
        return self::REASONS[$code] ?? 'Outro';
    }

    // ------------------------------------------------------------------ registro

    /**
     * Grava um evento de churn. Campos: kind, plugin_customer360_accounts_id, plugin_customer360_contracts_id, reason, note,
     * value_before, value_after, value_lost, event_date, plugin_customer360_renewals_id, notify (bool).
     */
    public static function record(array $in): int
    {
        global $DB;
        $kind = $in['kind'] ?? '';
        if (!isset(self::KINDS[$kind])) {
            throw new RuntimeException('Tipo de evento inválido.', 422);
        }
        $account = Account::get((int) ($in['plugin_customer360_accounts_id'] ?? 0));
        if (!$account) {
            throw new RuntimeException('Conta não encontrada.', 404);
        }
        $reason = (string) ($in['reason'] ?? '');
        if (!isset(self::REASONS[$reason])) {
            throw new RuntimeException('Escolha o motivo do churn.', 422);
        }
        $date = Ui::parseDate($in['event_date'] ?? '') ?: date('Y-m-d');
        if ($date > date('Y-m-d')) {
            throw new RuntimeException('A data do evento não pode ser futura.', 422);
        }
        $lost = max(0.0, round((float) ($in['value_lost'] ?? 0), 2));
        $DB->insert(self::TABLE, [
            'plugin_customer360_accounts_id' => (int) $account['id'], 'plugin_customer360_contracts_id' => (int) ($in['plugin_customer360_contracts_id'] ?? 0),
            'plugin_customer360_renewals_id' => (int) ($in['plugin_customer360_renewals_id'] ?? 0), 'kind' => $kind, 'reason' => $reason,
            'note' => mb_substr(trim((string) ($in['note'] ?? '')), 0, 500), 'value_before' => round((float) ($in['value_before'] ?? 0), 2),
            'value_after' => round((float) ($in['value_after'] ?? 0), 2), 'value_lost' => $lost, 'event_date' => $date,
            'users_id' => (int) \Session::getLoginUserID(), 'date_creation' => date('Y-m-d H:i:s'),
        ]);
        $id = (int) $DB->insertId();
        if (!empty($in['plugin_customer360_contracts_id'])) {
            Contract::log((int) $in['plugin_customer360_contracts_id'], self::KINDS[$kind][0] . ' registrada (' . self::reasonLabel($reason) . ', R$ ' . number_format($lost, 2, ',', '.') . ').');
        }
        if (($in['notify'] ?? true) && $kind !== 'perda') {
            Notify::send('churn', Notify::owners($account), self::KINDS[$kind][0] . ': ' . $account['name'],
                self::reasonLabel($reason) . (Account::canFin() ? ' · R$ ' . number_format($lost, 2, ',', '.') . ' de receita anual' : '') . '. Registre o plano de recuperação (win-back).', 'danger',
                Menu::page('/front/churn.php'), ['Conta' => $account['name'], 'Motivo' => self::reasonLabel($reason)], [Account::class, (int) $account['id']]);
        }
        return $id;
    }

    /** Perda na renovação (chamada por Renewal::close). */
    public static function fromRenewal(array $renewal, array $contract, string $reason, string $note): int
    {
        return self::record([
            'kind' => 'perda', 'plugin_customer360_accounts_id' => $contract['plugin_customer360_accounts_id'], 'plugin_customer360_contracts_id' => $contract['id'],
            'plugin_customer360_renewals_id' => $renewal['id'], 'reason' => $reason, 'note' => $note, 'value_before' => $renewal['atr'], 'value_after' => 0,
            'value_lost' => $renewal['atr'], 'event_date' => date('Y-m-d'), 'notify' => false,
        ]);
    }

    /** Cancelamento no meio da vigência: o contrato passa a "Cancelado" e a renovação aberta, se houver, é encerrada como perdida. */
    public static function cancel(int $contractId, string $date, string $reason, string $note): int
    {
        global $DB;
        $c = Contract::get($contractId);
        if (!$c || $c['status'] !== 'ativo') {
            throw new RuntimeException('Só contratos ativos podem ser cancelados.', 422);
        }
        $id = self::record([
            'kind' => 'cancelamento', 'plugin_customer360_accounts_id' => $c['plugin_customer360_accounts_id'], 'plugin_customer360_contracts_id' => $contractId, 'reason' => $reason,
            'note' => $note, 'value_before' => $c['value_annual'], 'value_after' => 0, 'value_lost' => $c['value_annual'], 'event_date' => $date,
        ]);
        $now = date('Y-m-d H:i:s');
        $DB->update(Contract::getTable(), ['status' => 'cancelado', 'date_mod' => $now], ['id' => $contractId]);
        $DB->update(Renewal::getTable(), ['stage' => 'perdido', 'reason' => self::reasonLabel($reason), 'closed_at' => $now, 'date_mod' => $now], ['plugin_customer360_contracts_id' => $contractId, 'stage' => Renewal::OPEN]);
        return $id;
    }

    /** Redução de valor (downsell): o ARR do contrato cai e a diferença vira evento. */
    public static function reduce(int $contractId, float $newAnnual, string $date, string $reason, string $note): int
    {
        global $DB;
        $c = Contract::get($contractId);
        if (!$c || $c['status'] !== 'ativo') {
            throw new RuntimeException('Só contratos ativos podem ter o valor reduzido.', 422);
        }
        $old = (float) $c['value_annual'];
        if ($newAnnual < 0 || $newAnnual >= $old) {
            throw new RuntimeException('O novo valor anual precisa ser menor que o atual (R$ ' . number_format($old, 2, ',', '.') . ').', 422);
        }
        $id = self::record([
            'kind' => 'reducao', 'plugin_customer360_accounts_id' => $c['plugin_customer360_accounts_id'], 'plugin_customer360_contracts_id' => $contractId, 'reason' => $reason,
            'note' => $note, 'value_before' => $old, 'value_after' => $newAnnual, 'value_lost' => $old - $newAnnual, 'event_date' => $date,
        ]);
        $DB->update(Contract::getTable(), ['value_annual' => $newAnnual, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $contractId]);
        return $id;
    }

    /** Um novo contrato ativo (que não é renovação) numa conta com perda registrada marca os eventos como recuperados (win-back). */
    public static function checkWinback(int $accountId, int $contractId): void
    {
        global $DB;
        $DB->update(self::TABLE, ['reactivated_at' => date('Y-m-d H:i:s'), 'reactivated_contract_id' => $contractId], [
            'plugin_customer360_accounts_id' => $accountId, 'kind' => ['perda', 'cancelamento'], 'reactivated_at' => null, ['event_date' => ['<=', date('Y-m-d')]],
        ]);
    }

    // ------------------------------------------------------------------ cálculo

    /** ARR dos contratos que estavam ativos na data (e o número de contas com contrato ativo). */
    public static function arrAt(string $date): array
    {
        global $DB;
        $ev = [];
        foreach ($DB->request(['SELECT' => ['plugin_customer360_contracts_id AS cid', 'MIN' => 'event_date AS d'], 'FROM' => self::TABLE, 'WHERE' => ['kind' => ['perda', 'cancelamento']], 'GROUPBY' => 'plugin_customer360_contracts_id']) as $r) {
            $ev[(int) $r['cid']] = $r['d'];
        }
        $arr = 0.0;
        $accounts = [];
        foreach ($DB->request(['FROM' => Contract::getTable()]) as $c) {
            if ($c['date_begin'] && $c['date_begin'] > $date) {
                continue;
            }
            $end = in_array($c['status'], ['encerrado', 'cancelado'], true) ? ($ev[(int) $c['id']] ?? $c['date_end']) : $c['date_end'];
            if ($end && $end < $date) {
                continue;
            }
            if (!$c['date_begin'] && !$end) {
                continue; // sem vigência conhecida: fora da base histórica
            }
            $arr += (float) $c['value_annual'];
            $accounts[(int) $c['plugin_customer360_accounts_id']] = true;
        }
        return [$arr, count($accounts)];
    }

    /** Eventos do período com conta, CSM e classe; filtros opcionais: kind, reason, abc, csm. */
    public static function events(int $days = 365, array $f = []): array
    {
        global $DB;
        $since = date('Y-m-d', strtotime("-$days days"));
        $where = [['event_date' => ['>=', $since]]];
        foreach (['kind', 'reason'] as $k) {
            if (!empty($f[$k])) {
                $where[$k] = $f[$k];
            }
        }
        $rows = [];
        foreach ($DB->request(['FROM' => self::TABLE, 'WHERE' => $where, 'ORDER' => ['event_date DESC', 'id DESC']]) as $e) {
            $a = Account::get((int) $e['plugin_customer360_accounts_id']);
            if (!$a || (!empty($f['abc']) && $a['abc'] !== $f['abc']) || (!empty($f['csm']) && (int) $a['users_id_csm'] !== (int) $f['csm'])) {
                continue;
            }
            $e['account'] = $a;
            $e['contract'] = $e['plugin_customer360_contracts_id'] ? Contract::get((int) $e['plugin_customer360_contracts_id']) : null;
            $rows[] = $e;
        }
        return $rows;
    }

    /** Contas com perda ou cancelamento e nenhum contrato ativo hoje. */
    public static function lostAccounts(): array
    {
        global $DB;
        $out = [];
        foreach ($DB->request(['SELECT' => ['plugin_customer360_accounts_id AS aid'], 'DISTINCT' => true, 'FROM' => self::TABLE, 'WHERE' => ['kind' => ['perda', 'cancelamento']]]) as $r) {
            $aid = (int) $r['aid'];
            if (countElementsInTable(Contract::getTable(), ['plugin_customer360_accounts_id' => $aid, 'status' => 'ativo'])) {
                continue;
            }
            $a = Account::get($aid);
            if (!$a) {
                continue;
            }
            $last = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_customer360_accounts_id' => $aid, 'kind' => ['perda', 'cancelamento']], 'ORDER' => ['event_date DESC', 'id DESC'], 'LIMIT' => 1])->current();
            $sum = $DB->request(['SELECT' => ['SUM' => 'value_lost AS t'], 'FROM' => self::TABLE, 'WHERE' => ['plugin_customer360_accounts_id' => $aid, 'kind' => ['perda', 'cancelamento']]])->current();
            $out[] = ['account' => $a, 'last' => $last, 'lost' => (float) ($sum['t'] ?? 0)];
        }
        usort($out, fn ($x, $y) => strcmp((string) $y['last']['event_date'], (string) $x['last']['event_date']));
        return $out;
    }

    /** Indicadores do período (e a lista de eventos). */
    public static function metrics(int $days = 365): array
    {
        $events = self::events($days);
        $since = date('Y-m-d', strtotime("-$days days"));
        [$base, $baseAccounts] = self::arrAt($since);
        $lost = $red = 0.0;
        $byReason = [];
        $byKind = array_fill_keys(array_keys(self::KINDS), ['n' => 0, 'value' => 0.0]);
        $lostAccounts = [];
        $winback = 0;
        foreach ($events as $e) {
            $v = (float) $e['value_lost'];
            $e['kind'] === 'reducao' ? $red += $v : $lost += $v;
            $byKind[$e['kind']]['n']++;
            $byKind[$e['kind']]['value'] += $v;
            $byReason[$e['reason']] = $byReason[$e['reason']] ?? ['n' => 0, 'value' => 0.0];
            $byReason[$e['reason']]['n']++;
            $byReason[$e['reason']]['value'] += $v;
            if ($e['kind'] !== 'reducao') {
                $aid = (int) $e['plugin_customer360_accounts_id'];
                if (!countElementsInTable(Contract::getTable(), ['plugin_customer360_accounts_id' => $aid, 'status' => 'ativo'])) {
                    $lostAccounts[$aid] = true;
                }
                if ($e['reactivated_at']) {
                    $winback++;
                }
            }
        }
        uasort($byReason, fn ($x, $y) => $y['value'] <=> $x['value']);
        return [
            'days' => $days, 'since' => $since, 'events' => $events, 'base' => $base, 'base_accounts' => $baseAccounts, 'lost' => $lost, 'reduction' => $red,
            'revenue_churn' => $base > 0 ? round(100 * ($lost + $red) / $base, 1) : null, 'lost_churn' => $base > 0 ? round(100 * $lost / $base, 1) : null,
            'logos_lost' => count($lostAccounts), 'logo_churn' => $baseAccounts > 0 ? round(100 * count($lostAccounts) / $baseAccounts, 1) : null,
            'winback' => $winback, 'by_reason' => $byReason, 'by_kind' => $byKind,
        ];
    }

    /**
     * Clientes em possível churn: contas ativas com sinais de risco agora (Health Score Vermelho, contrato vencido ainda ativo,
     * CSAT baixo, chamados vencidos, renovação próxima com saúde ruim ou sem plano de sucesso). Cada linha traz os sinais com o detalhe,
     * a pontuação (soma dos pesos) e o nível: Alto (5 ou mais), Médio (3 ou 4) ou Baixo.
     */
    public static function atRisk(): array
    {
        global $DB;
        $today = date('Y-m-d');
        $expired = [];
        foreach ($DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['status' => 'ativo', ['date_end' => ['<', $today]], ['NOT' => ['date_end' => null]]]]) as $c) {
            $expired[(int) $c['plugin_customer360_accounts_id']] = max($expired[(int) $c['plugin_customer360_accounts_id']] ?? 0, -1 * (int) Contract::daysLeft($c));
        }
        $renewDays = [];
        foreach (Renewal::openList() as $r) {
            $d = Contract::daysLeft($r['contract']);
            if ($d !== null && $d >= 0) {
                $aid = (int) $r['account']['id'];
                $renewDays[$aid] = isset($renewDays[$aid]) ? min($renewDays[$aid], $d) : $d;
            }
        }
        $alertCsat = (float) Settings::get('csat_alert');
        $out = [];
        foreach (Account::portfolio() as $a) {
            if ($a['status'] === 'inativo') {
                continue;
            }
            $aid = (int) $a['id'];
            $why = [];
            if ($a['hstatus'] === 'vermelho') {
                $why['vermelho'] = 'score ' . ($a['score'] !== null ? number_format((float) $a['score'], 0) : '—') . (!empty($a['critical']) ? ' · alerta crítico' : '');
            }
            if (isset($expired[$aid])) {
                $why['vencido'] = 'vencido há ' . $expired[$aid] . ' dias';
            }
            $ids = Account::entityIds($a);
            if ($ids) {
                $cs = Csat::summary($ids, Settings::int('csat_days'));
                if ($cs['avg'] !== null && $cs['responses'] >= Settings::int('csat_min') && $cs['avg'] < $alertCsat) {
                    $why['csat'] = 'média ' . number_format($cs['avg'], 2, ',', '') . ' em ' . $cs['responses'] . ' respostas';
                }
                $sv = Service::summary($ids, Settings::int('sla_days'));
                if ($sv['overdue'] >= 3) {
                    $why['sla'] = $sv['overdue'] . ' chamados vencidos';
                }
            }
            $rd = $renewDays[$aid] ?? null;
            if ($rd !== null && $rd <= 60 && $a['hstatus'] === 'amarelo') {
                $why['renov_risco'] = 'vence em ' . $rd . ' dias, saúde amarela';
            }
            if ($rd !== null && $rd <= 90 && trim((string) $a['success_plan']) === '') {
                $why['sem_plano'] = 'vence em ' . $rd . ' dias';
            }
            if (!$why) {
                continue;
            }
            $points = array_sum(array_map(fn ($k) => self::SIGNALS[$k][2], array_keys($why)));
            $out[] = ['account' => $a, 'why' => $why, 'points' => $points, 'level' => $points >= 5 ? 'alto' : ($points >= 3 ? 'medio' : 'baixo')];
        }
        usort($out, fn ($x, $y) => [$y['points'], $y['account']['arr']] <=> [$x['points'], $x['account']['arr']]);
        return $out;
    }

    /** Eventos de uma conta (para a ficha). */
    public static function forAccount(int $accountId): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_customer360_accounts_id' => $accountId], 'ORDER' => ['event_date DESC', 'id DESC']]), false);
    }

    public static function url(): string
    {
        return Menu::url('/front/churn.php');
    }
}
