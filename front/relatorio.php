<?php

/** Baixa o relatório executivo da carteira em PDF (logo da OAK em todas as páginas). Exige o direito de ver valores financeiros. */

use GlpiPlugin\Customer360\Account;
use GlpiPlugin\Customer360\ExecutiveReport;
use GlpiPlugin\Customer360\Menu;

Menu::guard();
if (!Account::canFin()) {
    throw new \Glpi\Exception\Http\AccessDeniedHttpException();
}

$pdf = ExecutiveReport::pdf(ExecutiveReport::data(), getUserName((int) Session::getLoginUserID()));
$name = 'relatorio-executivo-customer-success-' . date('Ymd-His') . '.pdf';
header('Content-Type: application/pdf');
header('Content-Disposition: attachment; filename="' . $name . '"');
header('Content-Length: ' . strlen($pdf));
header('Cache-Control: private, no-store');
echo $pdf;
