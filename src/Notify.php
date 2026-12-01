<?php

namespace GlpiPlugin\Customer360;

use Plugin;
use Throwable;

/**
 * Avisos no sino, no pop-up e no canal do Teams, pelo plugin "Avisos" (fonte 'customer360').
 * Sem o plugin Avisos, ou com o envio desligado na configuração, nada é enviado.
 * Cada aviso importante é registrado uma vez só (tabela alerts), para a rotina diária não repetir.
 */
class Notify
{
    public const SOURCE = 'customer360';

    public static function available(): bool
    {
        return Settings::get('avisos') === '1' && Plugin::isPluginActive('avisos') && class_exists(\GlpiPlugin\Avisos\Aviso::class);
    }

    public static function send(string $event, array $users, string $title, string $message, string $level, string $url, array $facts = [], ?array $item = null): int
    {
        if (!self::available()) {
            return 0;
        }
        $users = array_values(array_unique(array_filter(array_map('intval', $users))));
        if (!$users) {
            return 0;
        }
        try {
            return (int) \GlpiPlugin\Avisos\Aviso::send([
                'source' => self::SOURCE, 'event' => $event, 'users' => $users, 'title' => $title, 'message' => $message, 'level' => $level,
                'url' => $url, 'facts' => $facts, 'item' => $item ?? [null, 0], 'include_self' => true,
            ]);
        } catch (Throwable $e) {
            trigger_error('Customer 360: aviso não enviado: ' . $e->getMessage(), E_USER_WARNING);
            return 0;
        }
    }

    /** Já avisou isto? Registra e devolve true na primeira vez (chave única tipo + item + chave). */
    public static function once(string $type, int $id, string $key): bool
    {
        global $DB;
        if (countElementsInTable('glpi_plugin_customer360_alerts', ['type' => $type, 'items_id' => $id, 'akey' => $key])) {
            return false;
        }
        $DB->insert('glpi_plugin_customer360_alerts', ['type' => $type, 'items_id' => $id, 'akey' => $key, 'date_creation' => date('Y-m-d H:i:s')]);
        return true;
    }

    /** Escalonamento (plugin Escalations): só age se o plugin estiver ativo; nunca atrapalha a rotina. */
    public static function escalate(string $type, int $contractId, string $title, string $summary, int $severity, string $url, array $facts = []): void
    {
        if (!class_exists(\GlpiPlugin\Escalations\Api::class) || !\GlpiPlugin\Escalations\Api::available()) {
            return;
        }
        \GlpiPlugin\Escalations\Api::escalate(['plugin' => 'customer360', 'type' => $type, 'key' => 'contrato:' . $contractId, 'title' => $title, 'summary' => $summary,
            'severity' => $severity, 'url' => $url, 'facts' => $facts, 'label' => $type === 'contrato_vencido' ? 'Contrato vencido e ativo' : 'Contrato vence em até 30 dias']);
    }

    /** Contrato renovado, encerrado ou cancelado: encerra os escalonamentos dele. */
    public static function escalationResolved(int $contractId): void
    {
        if (!class_exists(\GlpiPlugin\Escalations\Api::class) || !\GlpiPlugin\Escalations\Api::available()) {
            return;
        }
        foreach (['contrato_vencido', 'contrato_vence_30d'] as $type) {
            \GlpiPlugin\Escalations\Api::resolve('customer360', $type, 'contrato:' . $contractId, 'Contrato não está mais ativo.');
        }
    }

    /** Responsáveis da conta: CSM e comercial. */
    public static function owners(array $account): array
    {
        return array_values(array_filter([(int) $account['users_id_csm'], (int) $account['users_id_commercial']]));
    }

    public static function accountRed(array $account, float $score): void
    {
        if (!self::once('red', (int) $account['id'], date('Y-m'))) {
            return;
        }
        self::send('conta_vermelha', self::owners($account), 'Conta no vermelho: ' . $account['name'],
            'O Health Score caiu para ' . number_format($score, 0) . ' e a conta passou para Vermelho. Defina um plano de mitigação.', 'danger',
            Account::url((int) $account['id']), ['Conta' => $account['name'], 'Health Score' => number_format($score, 0), 'CSM' => Ui::userName((int) $account['users_id_csm'])],
            [Account::class, (int) $account['id']]);
    }
}
