<?php

namespace GlpiPlugin\Customer360;

use Ticket;

/** Sinais de serviço do cliente tirados dos chamados do GLPI (SLA, backlog), por entidade. */
class Service
{
    public static function empty(): array
    {
        return ['total' => 0, 'sla_n' => 0, 'sla_ok' => 0, 'sla_pct' => null, 'open' => 0, 'overdue' => 0, 'recent' => []];
    }

    /** @param int[] $entityIds */
    public static function summary(array $entityIds, int $days = 90): array
    {
        global $DB;
        $out = self::empty();
        $ids = implode(',', array_filter(array_map('intval', $entityIds), fn ($i) => $i >= 0));
        if ($ids === '' || !$entityIds) {
            return $out;
        }
        $since = date('Y-m-d', strtotime('-' . max(1, $days) . ' days'));
        $base = "FROM glpi_tickets WHERE is_deleted = 0 AND entities_id IN ($ids)";
        $final = (int) Ticket::SOLVED . ',' . (int) Ticket::CLOSED;

        $r = $DB->doQuery("SELECT COUNT(*) AS n, SUM(time_to_resolve IS NOT NULL AND solvedate IS NOT NULL) AS sla_n,
            SUM(time_to_resolve IS NOT NULL AND solvedate IS NOT NULL AND solvedate <= time_to_resolve) AS sla_ok
            $base AND status IN ($final) AND date >= '$since'");
        if ($r && ($row = $r->fetch_assoc())) {
            $out['total'] = (int) $row['n'];
            $out['sla_n'] = (int) $row['sla_n'];
            $out['sla_ok'] = (int) $row['sla_ok'];
            $out['sla_pct'] = $out['sla_n'] > 0 ? round(100 * $out['sla_ok'] / $out['sla_n'], 1) : null;
        }
        $now = date('Y-m-d H:i:s');
        $r = $DB->doQuery("SELECT COUNT(*) AS n, SUM(time_to_resolve IS NOT NULL AND time_to_resolve < '$now') AS late $base AND status NOT IN ($final)");
        if ($r && ($row = $r->fetch_assoc())) {
            $out['open'] = (int) $row['n'];
            $out['overdue'] = (int) $row['late'];
        }
        $r = $DB->doQuery("SELECT id, name, status, priority, date, time_to_resolve $base AND status NOT IN ($final) ORDER BY priority DESC, date DESC LIMIT 6");
        while ($r && ($row = $r->fetch_assoc())) {
            $out['recent'][] = $row;
        }
        return $out;
    }

    /** Nota de 1 a 5 para "Entrega e SLA" a partir do % de chamados dentro do prazo. */
    public static function grade(array $s, int $min): ?float
    {
        if ($s['sla_n'] < $min || $s['sla_pct'] === null) {
            return null;
        }
        $p = $s['sla_pct'];
        $grade = $p >= 95 ? 5 : ($p >= 85 ? 4 : ($p >= 70 ? 3 : ($p >= 50 ? 2 : 1)));
        // chamados vencidos ainda abertos puxam a nota para baixo
        if ($s['overdue'] >= 3) {
            $grade = max(1, $grade - 1);
        }
        return (float) $grade;
    }
}
