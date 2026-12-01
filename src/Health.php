<?php

namespace GlpiPlugin\Customer360;

/**
 * Health Score da carteira (metodologia da planilha Health_Score_Carteira_Oakmont).
 *
 * Seis notas de 1 a 5 com pesos; Score (0–100) = (média ponderada − 1) ÷ 4 × 100.
 * Verde ≥ limite verde; Amarelo ≥ limite amarelo; abaixo é Vermelho. "Alerta crítico" força Vermelho.
 * Duas notas podem vir sozinhas dos dados do GLPI: Entrega e SLA (chamados) e Satisfação (CSAT).
 * A nota digitada pelo CSM sempre vence a automática.
 */
class Health
{
    public const TABLE = 'glpi_plugin_customer360_healths';
    public const HISTORY = 'glpi_plugin_customer360_health_history';

    /** chave => [rótulo, o que avalia, nota 1, nota 3, nota 5]. */
    public const DIMENSIONS = [
        'delivery'     => ['Entrega e SLA', 'Cumprimento de SLA, incidentes críticos e estabilidade da operação.',
            'SLA descumprido com recorrência', 'Desvios pontuais de SLA, tratados', 'SLA cumprido; operação estável'],
        'adoption'     => ['Adoção e aderência', 'Contratado × implantado × utilizado de fato.',
            'Menos de 50% do contratado em uso', 'Entre 50% e 80% em uso', 'Mais de 80% em uso e valor percebido'],
        'executive'    => ['Relacionamento executivo', 'Sponsor ativo, acesso a C-level, QBR/EBR em dia.',
            'Sem sponsor ou sem contato executivo', 'Sponsor identificado; QBR irregular', 'Sponsor engajado; QBR/EBR em dia'],
        'satisfaction' => ['Satisfação', 'CSAT/NPS, reclamações recorrentes, escalonamentos.',
            'Detratores ou reclamações recorrentes', 'Neutro; reclamações pontuais', 'Promotor; elogios ou indicações'],
        'financial'    => ['Saúde financeira e comercial', 'Adimplência, pedidos de desconto ou redução.',
            'Inadimplência ou pedido de redução', 'Atrasos pontuais ou pressão de preço', 'Adimplente; sem pressão de redução'],
        'renewal'      => ['Risco de renovação', 'Concorrência, mudança de decisor, orçamento, plano de renovação.',
            'Concorrente ativo ou decisor novo sem relação', 'Sinais de dúvida; plano de renovação em curso', 'Renovação planejada e sinalizada pelo cliente'],
    ];

    public const STATUSES = [
        'verde'    => ['Verde', '#22c55e'],
        'amarelo'  => ['Amarelo', '#f59e0b'],
        'vermelho' => ['Vermelho', '#ef4444'],
        'sem'      => ['Sem avaliação', '#64748b'],
    ];

    /** Quadrantes da matriz impacto financeiro × risco (deck, "Como priorizamos"). */
    public const QUADRANTS = [
        'P1' => ['P1 · Alto impacto · Alto risco', 'Ação imediata para reduzir risco e proteger receita (1º foco).', '#ef4444'],
        'P2' => ['P2 · Alto impacto · Baixo risco', 'Expandir e desenvolver novas oportunidades.', '#22c55e'],
        'P3' => ['P3 · Baixo impacto · Alto risco', 'Monitorar de perto e entender as causas.', '#f59e0b'],
        'P4' => ['P4 · Baixo impacto · Baixo risco', 'Automatizar e atender com eficiência.', '#3b82f6'],
    ];

    public static function row(int $account): ?array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::TABLE, 'WHERE' => ['plugin_customer360_accounts_id' => $account]])->current();
        return $row ?: null;
    }

    /** Notas automáticas do GLPI para uma conta: chave => [nota|null, texto explicativo]. */
    public static function auto(array $account): array
    {
        $ids = Account::entityIds($account);
        $out = ['delivery' => [null, 'Conta sem entidade do GLPI ligada.'], 'satisfaction' => [null, 'Conta sem entidade do GLPI ligada.']];
        if (!$ids) {
            return $out;
        }
        $svc = Service::summary($ids, Settings::int('sla_days'));
        $grade = Service::grade($svc, Settings::int('sla_min'));
        $out['delivery'] = [$grade, $grade === null
            ? 'Poucos chamados com SLA nos últimos ' . Settings::int('sla_days') . ' dias (' . $svc['sla_n'] . ').'
            : $svc['sla_pct'] . '% dos ' . $svc['sla_n'] . ' chamados dentro do prazo; ' . $svc['overdue'] . ' vencidos abertos.'];

        $csat = Csat::summary($ids, Settings::int('csat_days'));
        if (!$csat['available']) {
            $out['satisfaction'] = [null, 'Plugin Satisfação não instalado.'];
        } elseif ($csat['responses'] < Settings::int('csat_min') || $csat['avg'] === null) {
            $out['satisfaction'] = [null, 'Poucas respostas de CSAT (' . $csat['responses'] . ') nos últimos ' . Settings::int('csat_days') . ' dias.'];
        } else {
            $out['satisfaction'] = [round(min(5, max(1, $csat['avg'])), 1), 'CSAT médio ' . number_format($csat['avg'], 2, ',', '') . ' em ' . $csat['responses'] . ' respostas'
                . ($csat['nps'] !== null ? '; NPS ' . $csat['nps'] : '') . '.'];
        }
        return $out;
    }

    /** Nota efetiva de cada dimensão: [nota|null, origem 'manual'|'auto'|'']. */
    public static function effective(?array $row, array $auto): array
    {
        $out = [];
        foreach (self::DIMENSIONS as $k => $_) {
            $manual = $row['n_' . $k] ?? null;
            if ($manual !== null && $manual !== '') {
                $out[$k] = [(float) $manual, 'manual'];
            } elseif (isset($auto[$k]) && $auto[$k][0] !== null) {
                $out[$k] = [(float) $auto[$k][0], 'auto'];
            } else {
                $out[$k] = [null, ''];
            }
        }
        return $out;
    }

    /** @return array{0: ?float, 1: string} score e status */
    public static function calc(array $notes, bool $critical): array
    {
        $w = Settings::weights();
        $sum = 0.0;
        foreach (self::DIMENSIONS as $k => $_) {
            $n = $notes[$k][0] ?? null;
            if ($n === null) {
                return [null, 'sem'];
            }
            $sum += $w[$k] * max(1, min(5, (float) $n));
        }
        $score = round(($sum - 1) / 4 * 100, 1);
        $status = $score >= Settings::int('green_min') ? 'verde' : ($score >= Settings::int('yellow_min') ? 'amarelo' : 'vermelho');
        return [$score, $critical ? 'vermelho' : $status];
    }

    /** Impacto (receita ≥ limite) × risco (não verde, ou crítico) → P1..P4. */
    public static function quadrant(string $status, float $arr): string
    {
        $high = $arr >= Settings::int('high_revenue');
        $risk = in_array($status, ['amarelo', 'vermelho'], true);
        return $high ? ($risk ? 'P1' : 'P2') : ($risk ? 'P3' : 'P4');
    }

    /** Grava as notas digitadas pelo CSM (vazio = usar a automática) e recalcula. */
    public static function save(int $account, array $manual, bool $critical, string $comment = ''): array
    {
        global $DB;
        $data = ['critical' => $critical ? 1 : 0, 'users_id' => (int) \Session::getLoginUserID(), 'comment' => mb_substr($comment, 0, 2000)];
        foreach (self::DIMENSIONS as $k => $_) {
            $v = trim((string) ($manual[$k] ?? ''));
            $data['n_' . $k] = $v === '' ? null : max(1, min(5, round((float) str_replace(',', '.', $v), 1)));
        }
        $row = self::row($account);
        if ($row) {
            $DB->update(self::TABLE, $data, ['plugin_customer360_accounts_id' => $account]);
        } else {
            $DB->insert(self::TABLE, $data + ['plugin_customer360_accounts_id' => $account]);
        }
        return self::refresh($account, true);
    }

    /** Recalcula as notas automáticas, o score e o status; guarda no histórico quando muda. */
    public static function refresh(int $account, bool $force = false): array
    {
        global $DB;
        $acc = Account::get($account);
        if (!$acc) {
            return [null, 'sem'];
        }
        $row = self::row($account);
        $auto = self::auto($acc);
        $notes = self::effective($row, $auto);
        [$score, $status] = self::calc($notes, (bool) ($row['critical'] ?? 0));
        $detail = [];
        foreach ($auto as $k => $a) {
            $detail[$k] = ['n' => $a[0], 't' => $a[1]];
        }
        $data = [
            'a_delivery' => $auto['delivery'][0], 'a_satisfaction' => $auto['satisfaction'][0], 'auto_detail' => json_encode($detail, JSON_UNESCAPED_UNICODE),
            'score' => $score, 'status' => $status, 'evaluated_at' => date('Y-m-d H:i:s'),
        ];
        if ($row) {
            $DB->update(self::TABLE, $data, ['plugin_customer360_accounts_id' => $account]);
        } else {
            $DB->insert(self::TABLE, $data + ['plugin_customer360_accounts_id' => $account]);
        }
        $last = $DB->request(['FROM' => self::HISTORY, 'WHERE' => ['plugin_customer360_accounts_id' => $account], 'ORDER' => 'id DESC', 'LIMIT' => 1])->current();
        $changed = !$last || (string) $last['status'] !== $status || ($score !== null && abs((float) $last['score'] - $score) >= 1);
        if ($score !== null && ($changed || $force)) {
            $DB->insert(self::HISTORY, ['plugin_customer360_accounts_id' => $account, 'score' => $score, 'status' => $status, 'date_creation' => date('Y-m-d H:i:s')]);
            if ($last && $last['status'] !== $status && $status === 'vermelho') {
                Notify::accountRed($acc, $score);
            }
        }
        return [$score, $status];
    }

    public static function history(int $account, int $limit = 12): array
    {
        global $DB;
        return array_reverse(iterator_to_array($DB->request(['FROM' => self::HISTORY, 'WHERE' => ['plugin_customer360_accounts_id' => $account], 'ORDER' => 'id DESC', 'LIMIT' => $limit]), false));
    }
}
