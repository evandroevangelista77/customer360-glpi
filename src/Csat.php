<?php

namespace GlpiPlugin\Customer360;

/**
 * Leitura (somente consulta) das pesquisas do plugin Satisfação, por cliente.
 * A ligação é a entidade do GLPI: a pesquisa herda a entidade do chamado/projeto/ciclo.
 * CSAT = média das notas de 1 a 5; NPS = % promotores (9-10) − % detratores (0-6).
 */
class Csat
{
    public const SURVEYS = 'glpi_plugin_satisfacao_surveys';
    public const ANSWERS = 'glpi_plugin_satisfacao_answers';

    /** O plugin Satisfação está instalado (tabelas existem)? */
    public static function available(): bool
    {
        global $DB;
        return $DB->tableExists(self::SURVEYS) && $DB->tableExists(self::ANSWERS);
    }

    public static function empty(bool $available = true): array
    {
        return ['available' => $available, 'avg' => null, 'responses' => 0, 'sent' => 0, 'pct_sat' => null, 'nps' => null, 'nps_n' => 0, 'comments' => []];
    }

    /**
     * @param int[] $entityIds entidades do cliente (a própria e as filhas)
     */
    public static function summary(array $entityIds, int $days = 180): array
    {
        global $DB;
        if (!self::available()) {
            return self::empty(false);
        }
        $out = self::empty();
        $ids = implode(',', array_filter(array_map('intval', $entityIds), fn ($i) => $i >= 0));
        if ($ids === '' || !$entityIds) {
            return $out;
        }
        $since = date('Y-m-d', strtotime('-' . max(1, $days) . ' days'));
        $s = self::SURVEYS;
        $a = self::ANSWERS;
        $base = "FROM `$s` s JOIN `$a` a ON a.plugin_satisfacao_surveys_id = s.id WHERE s.status = 1 AND s.itemtype <> 'eNPS' AND s.entities_id IN ($ids) AND s.date_answered >= '$since'";

        $r = $DB->doQuery("SELECT AVG(a.score) AS avg, COUNT(DISTINCT s.id) AS n, SUM(a.score >= 4) AS sat, COUNT(*) AS answers $base AND a.type = 'rating' AND a.score IS NOT NULL");
        if ($r && ($row = $r->fetch_assoc()) && (int) $row['answers'] > 0) {
            $out['avg'] = round((float) $row['avg'], 2);
            $out['responses'] = (int) $row['n'];
            $out['pct_sat'] = round(100 * (int) $row['sat'] / (int) $row['answers'], 1);
        }
        $r = $DB->doQuery("SELECT SUM(a.score >= 9) AS pro, SUM(a.score <= 6) AS det, COUNT(*) AS n $base AND a.type = 'nps' AND a.score IS NOT NULL");
        if ($r && ($row = $r->fetch_assoc()) && (int) $row['n'] > 0) {
            $out['nps_n'] = (int) $row['n'];
            $out['nps'] = (int) round(100 * ((int) $row['pro'] - (int) $row['det']) / (int) $row['n']);
        }
        $r = $DB->doQuery("SELECT COUNT(*) AS n FROM `$s` s WHERE s.itemtype <> 'eNPS' AND s.entities_id IN ($ids) AND s.date_sent >= '$since'");
        if ($r && ($row = $r->fetch_assoc())) {
            $out['sent'] = (int) $row['n'];
        }
        $r = $DB->doQuery("SELECT a.score, a.comment, s.date_answered, s.itemtype, s.items_id $base AND a.comment IS NOT NULL AND a.comment <> '' ORDER BY s.date_answered DESC LIMIT 5");
        while ($r && ($row = $r->fetch_assoc())) {
            $out['comments'][] = $row;
        }
        return $out;
    }
}
