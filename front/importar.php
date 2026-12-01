<?php

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\Crm;
use GlpiPlugin\Customer360\Importer;
use GlpiPlugin\Customer360\Menu;
use GlpiPlugin\Customer360\Ui;

Menu::guard(true);
$self = Menu::url('/front/importar.php');

// modelo CSV para download
if (isset($_GET['modelo'], Importer::TEMPLATES[$_GET['modelo']])) {
    header('Content-Type: text/csv; charset=utf-8');
    header('Content-Disposition: attachment; filename="modelo-' . $_GET['modelo'] . '.csv"');
    echo "\xEF\xBB\xBF" . Importer::TEMPLATES[$_GET['modelo']];
    exit;
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['action'] ?? '') === 'dismiss') {
    Importer::dismiss((int) ($_POST['eid'] ?? 0));
    Html::redirect($self); // fora do try: no GLPI 12 o redirect é uma exceção
}
$result = null;
$error = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    try {
        $mode = (string) ($_POST['mode'] ?? '');
        $file = $_FILES['file'] ?? null;
        if (!isset(Importer::MODES[$mode]) || !$file || (int) $file['error'] !== UPLOAD_ERR_OK || !is_uploaded_file($file['tmp_name'])) {
            throw new RuntimeException('Escolha o tipo e envie um arquivo CSV.', 422);
        }
        if ($file['size'] > 10 * 1024 * 1024) {
            throw new RuntimeException('Arquivo maior que 10 MB.', 422);
        }
        $result = Importer::run($mode, $file['tmp_name'], ['create_accounts' => !empty($_POST['create_accounts'])]) + ['mode' => $mode, 'name' => (string) $file['name']];
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

Menu::header('Importar', 'importar');
echo Ui::title('Importar dados', 'Enquanto o RM não está integrado, os contratos entram por arquivo CSV exportado do RM. Reenviar o mesmo arquivo atualiza, não duplica (a chave é o ID do RM).');

if ($error !== '') {
    echo Ui::flash($error, 'danger');
}
if ($result) {
    echo "<div class='card mb-3'><div class='card-header'><h3 class='card-title'>Resultado · " . Ui::e($result['name']) . "</h3></div><div class='card-body'><div class='c360-kpis c360-kpis-sm'>"
        . Ui::kpi('Linhas lidas', (string) $result['rows']) . Ui::kpi('Criados', (string) $result['created'], '', '#22c55e') . Ui::kpi('Atualizados', (string) $result['updated'], '', '#0ea5e9')
        . Ui::kpi('Itens/contratos extras', (string) $result['items']) . Ui::kpi('Contas criadas', (string) $result['accounts'])
        . Ui::kpi('Na fila de exceções', (string) $result['exceptions'], '', $result['exceptions'] ? '#f59e0b' : '') . '</div>';
    foreach ($result['messages'] as $m) {
        echo "<div class='c360-note text-danger'>" . Ui::e($m) . '</div>';
    }
    echo '</div></div>';
}

echo "<form method='post' action='" . Ui::e($self) . "' enctype='multipart/form-data' class='card mb-3'><div class='card-header'><h3 class='card-title'>Enviar arquivo</h3></div><div class='card-body'><div class='row g-3'>"
    . Ui::field('O que importar', Ui::select('mode', Importer::MODES, 'contratos'), 'col-md-5')
    . "<div class='col-md-4'><label class='form-label'>Arquivo CSV (separador ; ou ,)</label><input class='form-control' type='file' name='file' accept='.csv,text/csv' required></div>"
    . "<div class='col-md-3'><label class='form-label'>&nbsp;</label><label class='form-check'><input class='form-check-input' type='checkbox' name='create_accounts' value='1'><span class='form-check-label'>Criar contas que não existem</span></label></div>"
    . '</div><div class="small text-secondary mt-3">Cabeçalhos aceitos (sem acento, em qualquer ordem): <b>contratos</b> — id_rm, numero, cnpj, cliente, tipo, situacao, inicio, fim, valor_anual, valor_total, aviso_previo, fabricante, periodicidade, sku, solucao, quantidade, unidade, valor_item, id_item (uma linha por item; as colunas do contrato se repetem). '
    . '<b>carteira</b> — cliente, cnpj, segmento, classe_abc, fabricante_principal, csm_responsavel, receita_recorrente_anual, vencimento_do_contrato e as seis notas do Health Score. Datas em dd/mm/aaaa ou aaaa-mm-dd; valores em 1.234,56. '
    . 'Contrato sem cliente válido vai para a fila de exceções abaixo.</div></div>'
    . "<div class='card-footer d-flex justify-content-between'><div>"
    . Ui::button('Modelo de contratos', $self . '?modelo=contratos', 'ti-download', 'btn-outline-secondary btn-sm') . ' ' . Ui::button('Modelo da carteira', $self . '?modelo=carteira', 'ti-download', 'btn-outline-secondary btn-sm')
    . "</div><button class='btn btn-primary'><i class='ti ti-file-import me-1'></i>Importar</button></div>";
Html::closeForm();

// CRM: vendas ganhas sem contrato
if (Crm::available()) {
    $n = count(Crm::wonPending(200));
    echo "<div class='card mb-3'><div class='card-body d-flex justify-content-between align-items-center'><div><b>CRM</b>: " . ($n ? $n . ' venda(s) ganha(s) ainda sem contrato.' : 'todas as vendas ganhas já têm contrato.')
        . '</div>' . ($n ? Ui::button('Revisar em Contas', Menu::url('/front/contas.php'), 'ti-arrow-right', 'btn-sm btn-primary') : '') . '</div></div>';
}

// fila de exceções
$exc = Importer::exceptions();
echo "<div class='card mb-4'><div class='card-header'><h3 class='card-title'>Fila de exceções (" . count($exc) . ")</h3></div><div class='table-responsive'><table class='table table-vcenter card-table'><thead><tr><th>Origem</th><th>Referência</th><th>Motivo</th><th>Quando</th><th></th></tr></thead><tbody>";
foreach ($exc as $e) {
    echo '<tr><td>' . Ui::e($e['source']) . '</td><td>' . Ui::e($e['ref']) . '</td><td>' . Ui::e($e['reason']) . '</td><td>' . Ui::e(date('d/m/Y H:i', strtotime($e['date_mod'] ?: $e['date_creation']))) . '</td><td class="text-end">'
        . "<form method='post' action='" . Ui::e($self) . "'><input type='hidden' name='action' value='dismiss'><input type='hidden' name='eid' value='" . (int) $e['id'] . "'><button class='btn btn-sm btn-outline-secondary'>Descartar</button>";
    Html::closeForm();
    echo '</td></tr>';
}
if (!$exc) {
    echo "<tr><td colspan='5' class='text-secondary'>Nenhuma exceção. Linhas que não casam com uma conta aparecem aqui; cadastre a conta e reimporte o arquivo.</td></tr>";
}
echo '</tbody></table></div></div>';

Menu::footer();
