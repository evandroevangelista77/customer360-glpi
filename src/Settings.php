<?php

namespace GlpiPlugin\Customer360;

use Config;

/** Configuração global (Configurar → Geral, contexto plugin:customer360). Os padrões vêm da planilha Health Score da Carteira. */
class Settings
{
    public const CONTEXT = 'plugin:customer360';

    public const DEFAULTS = [
        'w_delivery' => '25', 'w_adoption' => '20', 'w_executive' => '20', 'w_satisfaction' => '15', 'w_financial' => '10', 'w_renewal' => '10',
        'green_min' => '70',        // score >= verde
        'yellow_min' => '50',       // score >= amarelo; abaixo é vermelho
        'high_revenue' => '300000', // receita anual para "alto impacto"
        'window_days' => '90',      // janela de renovação (D-90 / D-60 / D-30)
        'alert_days' => '180,120,90,60,30',
        'open_days' => '180',       // abre a renovação com tantos dias para vencer
        'csat_days' => '180',       // período do CSAT que entra no Health Score
        'csat_min' => '3',          // respostas mínimas para o CSAT valer sozinho
        'csat_alert' => '3',        // média de CSAT abaixo da qual avisa o CSM
        'sla_days' => '90',         // período dos chamados para a nota de Entrega e SLA
        'sla_min' => '3',           // chamados com SLA mínimos
        'avisos' => '1',            // enviar pelo plugin Avisos
        'auto_health' => '1',       // a rotina diária recalcula as notas automáticas
        'sku_strict' => '0',        // exige SKU do Catálogo de SKUs em todo item (só vale com o plugin ativo)
    ];

    public static function get(string $key, ?string $default = null): string
    {
        $value = Config::getConfigurationValues(self::CONTEXT)[$key] ?? null;
        return $value === null || $value === '' ? (string) ($default ?? self::DEFAULTS[$key] ?? '') : (string) $value;
    }

    public static function int(string $key): int
    {
        return (int) self::get($key);
    }

    public static function set(array $values): void
    {
        Config::setConfigurationValues(self::CONTEXT, array_map('strval', $values));
    }

    /** Pesos normalizados (soma 1) por dimensão. */
    public static function weights(): array
    {
        $w = [];
        foreach (Health::DIMENSIONS as $key => $_) {
            $w[$key] = max(0, (float) self::get('w_' . $key));
        }
        $sum = array_sum($w) ?: 1;
        return array_map(fn ($v) => $v / $sum, $w);
    }

    /** Dias de aviso de renovação, do maior para o menor. */
    public static function alertDays(): array
    {
        $days = array_filter(array_map('intval', explode(',', self::get('alert_days'))));
        rsort($days);
        return array_values(array_unique($days));
    }
}
