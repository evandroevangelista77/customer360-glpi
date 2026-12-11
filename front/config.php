<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Cron;
use GlpiPlugin\Customer360\Crm;
use GlpiPlugin\Customer360\Csat;
use GlpiPlugin\Customer360\Health;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Notify;
use GlpiPlugin\Customer360\Settings;
use GlpiPlugin\Customer360\Ui;

Menu::guard(true);
$self = Menu::url('/front/config.php');

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    // Html::redirect só no fim, fora do try: no GLPI 12 ele lança exceção e o catch a trataria como erro
    try {
        if (($_POST['action'] ?? '') === 'run') {
            $n = Cron::run();
            Session::addMessageAfterRedirect('Rotina executada: ' . $n . ' ação(ões).', false, INFO);
        } else {
            $in = [];
            foreach (Settings::DEFAULTS as $k => $default) {
                $in[$k] = trim((string) ($_POST[$k] ?? ''));
            }
            foreach (['avisos', 'auto_health', 'sku_strict'] as $flag) {
                $in[$flag] = !empty($_POST[$flag]) ? '1' : '0';
            }
            foreach (['green_min', 'yellow_min', 'high_revenue', 'window_days', 'open_days', 'csat_days', 'csat_min', 'sla_days', 'sla_min'] as $n) {
                $in[$n] = (string) max(0, (int) $in[$n]);
            }
            $in['csat_alert'] = (string) max(1, min(5, (float) str_replace(',', '.', $in['csat_alert'])));
            foreach (array_keys(Health::DIMENSIONS) as $k) {
                $in['w_' . $k] = (string) max(0, (int) $in['w_' . $k]);
            }
            $days = array_filter(array_map('intval', explode(',', $in['alert_days'])));
            $in['alert_days'] = $days ? implode(',', $days) : Settings::DEFAULTS['alert_days'];
            if ((int) $in['yellow_min'] >= (int) $in['green_min']) {
                throw new RuntimeException('O limite do Amarelo precisa ser menor que o do Verde.', 422);
            }
            Settings::set($in);
            Session::addMessageAfterRedirect('Configuração salva.', false, INFO);
        }
    } catch (Throwable $e) {
        Session::addMessageAfterRedirect($e->getMessage(), false, ERROR);
    }
    Html::redirect($self);
}

Menu::header('Configurações', 'config');
echo Ui::title('Configurações', 'Metodologia do Health Score, faixas, janelas de renovação e integrações. Os padrões vêm da planilha Health Score da Carteira.');

$ok = fn (bool $b, string $yes, string $no) => $b ? Ui::badge($yes, '#22c55e', 'ti-check') : Ui::badge($no, '#f59e0b', 'ti-alert-triangle');
echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Integrações</h3></div><div class='card-body'><div class='row g-3'>"
    . "<div class='col-md-3'><b>CRM</b><div>" . $ok(Crm::available(), 'Ativo', 'Não ativo') . "</div><div class='small text-secondary'>Vendas ganhas viram conta e contrato; renovações viram oportunidades.</div></div>"
    . "<div class='col-md-3'><b>Satisfação (CSAT/NPS)</b><div>" . $ok(Csat::available(), 'Instalado', 'Não instalado') . "</div><div class='small text-secondary'>Lê as pesquisas por entidade do GLPI e alimenta a nota de Satisfação.</div></div>"
    . "<div class='col-md-3'><b>Avisos</b><div>" . $ok(Notify::available(), 'Ativo', 'Inativo ou desligado') . "</div><div class='small text-secondary'>Sino, pop-up e canal do Teams (origem “customer360”).</div></div>"
    . "<div class='col-md-3'><b>Chamados do GLPI</b><div>" . Ui::badge('Nativo', '#22c55e', 'ti-check') . "</div><div class='small text-secondary'>SLA e backlog por entidade alimentam a nota de Entrega e SLA.</div></div>"
    . '</div></div></div>';

$f = fn (string $k, string $type = 'number', string $attrs = "min='0'") => Ui::input($k, Settings::get($k), $type, $attrs);
echo "<form method='post' action='" . Ui::e($self) . "' class='card mb-3'><div class='card-header'><h3 class='card-title'>Health Score</h3></div><div class='card-body'><div class='row g-3'>";
foreach (Health::DIMENSIONS as $k => [$label]) {
    echo Ui::field('Peso · ' . $label . ' (%)', $f('w_' . $k), 'col-md-2');
}
echo Ui::field('Verde a partir de (score)', $f('green_min'), 'col-md-3') . Ui::field('Amarelo a partir de (score)', $f('yellow_min'), 'col-md-3')
    . Ui::field('Alto impacto: receita anual ≥ (R$)', $f('high_revenue'), 'col-md-3') . Ui::field('Janela de renovação (dias)', $f('window_days'), 'col-md-3');
echo '</div><div class="small text-secondary mt-2">Os pesos são normalizados (a soma não precisa ser 100). Score = (média ponderada − 1) ÷ 4 × 100.</div></div>';
echo "<div class='card-header border-top'><h3 class='card-title'>Renovações e avisos</h3></div><div class='card-body'><div class='row g-3'>"
    . Ui::field('Abrir renovação com quantos dias para vencer', $f('open_days'), 'col-md-4')
    . Ui::field('Marcos de aviso (dias, separados por vírgula)', $f('alert_days', 'text', ''), 'col-md-4')
    . "<div class='col-md-4'><label class='form-label'>&nbsp;</label><label class='form-check'><input class='form-check-input' type='checkbox' name='avisos' value='1'" . (Settings::get('avisos') === '1' ? ' checked' : '') . "><span class='form-check-label'>Enviar avisos pelo plugin Avisos</span></label>"
    . "<label class='form-check'><input class='form-check-input' type='checkbox' name='auto_health' value='1'" . (Settings::get('auto_health') === '1' ? ' checked' : '') . "><span class='form-check-label'>Recalcular o Health Score na rotina diária</span></label>"
    . "<label class='form-check'><input class='form-check-input' type='checkbox' name='sku_strict' value='1'" . (Settings::get('sku_strict') === '1' ? ' checked' : '') . "><span class='form-check-label'>Exigir SKU do Catálogo de SKUs em todo item de contrato</span></label></div>"
    . '</div></div>';
echo "<div class='card-header border-top'><h3 class='card-title'>Notas automáticas (CSAT e chamados)</h3></div><div class='card-body'><div class='row g-3'>"
    . Ui::field('Período do CSAT (dias)', $f('csat_days'), 'col-md-3') . Ui::field('Respostas mínimas de CSAT', $f('csat_min'), 'col-md-3')
    . Ui::field('Avisar o CSM se o CSAT médio ficar abaixo de', $f('csat_alert', 'number', "min='1' max='5' step='0.1'"), 'col-md-3')
    . Ui::field('Período dos chamados para o SLA (dias)', $f('sla_days'), 'col-md-3') . Ui::field('Chamados com SLA mínimos', $f('sla_min'), 'col-md-3')
    . '</div></div><div class="card-footer text-end"><button class="btn btn-primary"><i class="ti ti-device-floppy me-1"></i>Salvar configuração</button></div>';
Html::closeForm();

echo "<form method='post' action='" . Ui::e($self) . "' class='card mb-4'><input type='hidden' name='action' value='run'><div class='card-body d-flex justify-content-between align-items-center'>"
    . "<div><b>Rotina diária</b><div class='small text-secondary'>Abre renovações, avisa vencimentos e recalcula o Health Score. Roda sozinha em Configurar → Ações automáticas (customer360daily); execute agora para testar.</div></div>"
    . "<button class='btn btn-outline-primary'><i class='ti ti-player-play me-1'></i>Executar agora</button></div>";
Html::closeForm();

Menu::footer();
