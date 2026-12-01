<?php

namespace GlpiPlugin\Customer360;

use CronTask;
use Throwable;

/**
 * Rotina diária (Configurar → Ações automáticas):
 *  1. abre a renovação dos contratos que vencem em até N dias e avança a etapa da cadência;
 *  2. avisa os marcos de vencimento (180/120/90/60/30), o aviso prévio e o contrato vencido, uma vez cada;
 *  3. avisa renovação sem plano de sucesso (D-90), oportunidade de renovação ganha no CRM e CSAT baixo;
 *  4. recalcula o Health Score das contas ativas.
 */
class Cron
{
    public static function cronInfo(string $name): array
    {
        return ['description' => 'Customer 360: abre renovações, avisa vencimentos e recalcula o Health Score'];
    }

    public static function cronCustomer360daily(CronTask $task): int
    {
        $n = self::run();
        $task->addVolume($n);
        return $n > 0 ? 1 : 0;
    }

    /** Executa a rotina; devolve quantas coisas fez (renovações abertas + avisos + contas recalculadas). */
    public static function run(): int
    {
        global $DB;
        $done = 0;
        $window = Settings::int('open_days');
        $baseWindow = $window;
        $marks = Settings::alertDays();

        foreach ($DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['status' => 'ativo', ['NOT' => ['date_end' => null]]]]) as $c) {
            try {
                $days = Contract::daysLeft($c);
                $acc = Account::get((int) $c['plugin_customer360_accounts_id']);
                if ($days === null || !$acc || $acc['status'] === 'inativo') {
                    continue;
                }
                $window = max($baseWindow, SkuLink::triggerDays((int) $c['id'])); // gatilho de renovação definido no SKU
                if ($days <= $window) {
                    $before = countElementsInTable(Renewal::getTable(), ['plugin_customer360_contracts_id' => $c['id']]);
                    $rid = Renewal::ensureFor($c);
                    $done += $rid && !$before ? 1 : 0;
                    $r = $rid ? Renewal::get($rid) : null;
                    if ($r && in_array($r['stage'], Renewal::OPEN, true)) {
                        $sug = Renewal::suggested($days);
                        if (array_search($sug, Renewal::OPEN) > array_search($r['stage'], Renewal::OPEN)) {
                            Renewal::setStage($rid, $sug);
                        }
                    }
                }
                $done += self::alerts($c, $acc, $days, $marks);
            } catch (Throwable $e) {
                \Toolbox::logInFile('customer360', 'Rotina: contrato ' . $c['id'] . ': ' . $e->getMessage() . "\n");
            }
        }

        // contratos que deixaram de estar ativos nos últimos dias: encerra os escalonamentos deles
        foreach ($DB->request(['SELECT' => 'id', 'FROM' => Contract::getTable(), 'WHERE' => ['status' => ['<>', 'ativo'], 'date_mod' => ['>=', date('Y-m-d H:i:s', time() - 3 * 86400)]]]) as $c) {
            Notify::escalationResolved((int) $c['id']);
        }

        // renovação sem plano de sucesso a 90 dias (AUT-003)
        foreach (Renewal::openList() as $r) {
            $days = Contract::daysLeft($r['contract']);
            if ($days !== null && $days <= 90 && trim((string) $r['account']['success_plan']) === '' && Notify::once('noplan', (int) $r['id'], 'D90')) {
                $done += Notify::send('renovacao_sem_plano', Notify::owners($r['account']), 'Renovação sem plano de sucesso: ' . $r['account']['name'],
                    'Faltam ' . $days . ' dias para o vencimento do contrato ' . $r['contract']['number'] . ' e a conta não tem plano de sucesso.', 'warning',
                    Account::url((int) $r['account']['id']), ['Conta' => $r['account']['name'], 'Contrato' => $r['contract']['number']], [Account::class, (int) $r['account']['id']]) ? 1 : 0;
            }
        }
        // oportunidade de renovação ganha no CRM: falta registrar a renovação aqui
        foreach (Crm::renewalsWon() as $rid) {
            $r = Renewal::get($rid);
            $acc = $r ? Account::get((int) $r['plugin_customer360_accounts_id']) : null;
            if ($acc && Notify::once('crmwon', $rid, 'won')) {
                $done += Notify::send('renovacao_ganha_crm', Notify::owners($acc), 'Renovação ganha no CRM: ' . $acc['name'],
                    'A oportunidade de renovação foi ganha. Registre a renovação (novo valor e vigência) no Customer 360.', 'success',
                    Menu::page('/front/renovacoes.php'), ['Conta' => $acc['name']], [Account::class, (int) $acc['id']]) ? 1 : 0;
            }
        }

        // Health Score e CSAT
        if (Settings::get('auto_health') === '1') {
            foreach ($DB->request(['SELECT' => 'id', 'FROM' => Account::getTable(), 'WHERE' => ['status' => ['ativo', 'onboarding']]]) as $a) {
                try {
                    Health::refresh((int) $a['id']);
                    $done++;
                    $acc = Account::get((int) $a['id']);
                    if (Csat::available() && Account::entityIds($acc)) {
                        $s = Csat::summary(Account::entityIds($acc), Settings::int('csat_days'));
                        if ($s['avg'] !== null && $s['responses'] >= Settings::int('csat_min') && $s['avg'] < (float) Settings::get('csat_alert') && Notify::once('csat', (int) $acc['id'], date('Y-m'))) {
                            $done += Notify::send('csat_baixo', Notify::owners($acc), 'CSAT baixo: ' . $acc['name'],
                                'Média de ' . number_format($s['avg'], 2, ',', '') . ' em ' . $s['responses'] . ' respostas. Converse com o cliente.', 'warning',
                                Account::url((int) $acc['id']), ['Conta' => $acc['name'], 'CSAT' => number_format($s['avg'], 2, ',', '')], [Account::class, (int) $acc['id']]) ? 1 : 0;
                        }
                    }
                } catch (Throwable $e) {
                    \Toolbox::logInFile('customer360', 'Rotina: saúde da conta ' . $a['id'] . ': ' . $e->getMessage() . "\n");
                }
            }
        }
        return $done;
    }

    /** Avisos de vencimento: só o marco mais próximo é enviado; os maiores já ultrapassados ficam registrados em silêncio. */
    private static function alerts(array $c, array $acc, int $days, array $marks): int
    {
        $sent = 0;
        $users = array_merge(Notify::owners($acc), [(int) (Renewal::ownerOf((int) $c['id']))]);
        $facts = ['Conta' => $acc['name'], 'Contrato' => $c['number'], 'Vencimento' => Ui::date($c['date_end'])];
        $url = Account::url((int) $acc['id']);
        $item = [Account::class, (int) $acc['id']];

        if ($days < 0) {
            if (Notify::once('contract', (int) $c['id'], 'expired')) {
                $sent += Notify::send('contrato_vencido', $users, 'Contrato vencido: ' . $acc['name'], 'O contrato ' . $c['number'] . ' venceu há ' . abs($days) . ' dias e continua ativo. Renove ou encerre.', 'danger', $url, $facts, $item) ? 1 : 0;
                Notify::escalate('contrato_vencido', (int) $c['id'], 'Contrato vencido: ' . $acc['name'] . ' · ' . $c['number'], 'Venceu há ' . abs($days) . ' dias e continua ativo.', 5, Menu::page('/front/contrato.php?id=' . (int) $c['id']), $facts);
            }
            return $sent;
        }
        $hit = null;
        foreach ($marks as $w) { // do maior para o menor
            if ($days <= $w) {
                $hit = $w;
            }
        }
        if ($hit !== null) {
            foreach ($marks as $w) {
                if ($w > $hit) {
                    Notify::once('contract', (int) $c['id'], 'd' . $w);
                }
            }
            if (Notify::once('contract', (int) $c['id'], 'd' . $hit)) {
                $level = $hit <= 30 ? 'danger' : ($hit <= 90 ? 'warning' : 'info');
                $sent += Notify::send('contrato_vence', $users, 'Contrato vence em ' . $days . ' dias: ' . $acc['name'],
                    'O contrato ' . $c['number'] . ' vence em ' . Ui::date($c['date_end']) . ' (marco de ' . $hit . ' dias).', $level, $url, $facts, $item) ? 1 : 0;
                if ($hit <= 30) {
                    Notify::escalate('contrato_vence_30d', (int) $c['id'], 'Contrato vence em ' . $days . ' dias: ' . $acc['name'] . ' · ' . $c['number'], 'Vence em ' . Ui::date($c['date_end']) . ' (marco de ' . $hit . ' dias).', 4, Menu::page('/front/contrato.php?id=' . (int) $c['id']), $facts);
                }
            }
        }
        if ((int) $c['notice_days'] > 0 && $days <= (int) $c['notice_days'] && Notify::once('contract', (int) $c['id'], 'notice')) {
            $sent += Notify::send('aviso_previo', $users, 'Prazo de aviso prévio: ' . $acc['name'], 'O contrato ' . $c['number'] . ' exige aviso prévio de ' . $c['notice_days'] . ' dias e faltam ' . $days . ' para o vencimento.', 'warning', $url, $facts, $item) ? 1 : 0;
        }
        return $sent;
    }
}
