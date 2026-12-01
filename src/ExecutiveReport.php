<?php

namespace GlpiPlugin\Customer360;

use DateTime;

/**
 * Relatório executivo da carteira em PDF (A4 retrato): capa, sumário executivo, saúde e priorização,
 * contas prioritárias, renovações, experiência do cliente, riscos e próximos passos, metodologia.
 * Gráficos desenhados em vetor. Logotipo da OAK em todas as páginas (faixa no topo; a capa tem o logotipo grande).
 */
class ExecutiveReport
{
    private const NAVY = [15, 23, 42];
    private const BLUE = [37, 99, 235];
    private const MUTED = [100, 116, 139];
    private const LIGHT = [241, 245, 249];
    private const LINE = [203, 213, 225];
    private const MONTHS = ['', 'jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
    private const L = 14;   // margem esquerda
    private const W = 182;  // largura útil

    private ReportPdf $p;
    private array $d;

    // ------------------------------------------------------------------ dados

    /** Reúne tudo o que o relatório mostra, a partir do banco. */
    public static function data(): array
    {
        global $DB;
        $all = array_values(array_filter(Account::portfolio(), fn ($a) => $a['status'] !== 'inativo'));
        usort($all, fn ($x, $y) => $y['arr'] <=> $x['arr']);
        $today = date('Y-m-d');
        $window = Settings::int('window_days');
        $limit = date('Y-m-d', strtotime("+$window days"));
        $names = array_column($all, 'name', 'id');
        $status = array_column($all, 'hstatus', 'id');

        $d = ['generated' => date('d/m/Y H:i'), 'window' => $window, 'accounts' => $all, 'total' => count($all), 'arr' => array_sum(array_column($all, 'arr'))];
        $d['scored'] = count(array_filter($all, fn ($a) => $a['hstatus'] !== 'sem'));
        $d['classified'] = count(array_filter($all, fn ($a) => $a['abc'] !== ''));
        $d['byStatus'] = array_fill_keys(array_keys(Health::STATUSES), ['n' => 0, 'arr' => 0.0]);
        $d['byClass'] = [];
        $d['quad'] = ['P1' => [], 'P2' => [], 'P3' => [], 'P4' => []];
        foreach ($all as $a) {
            $d['byStatus'][$a['hstatus']]['n']++;
            $d['byStatus'][$a['hstatus']]['arr'] += $a['arr'];
            $k = $a['abc'] !== '' ? $a['abc'] : '-';
            $d['byClass'][$k] = $d['byClass'][$k] ?? ['n' => 0, 'arr' => 0.0];
            $d['byClass'][$k]['n']++;
            $d['byClass'][$k]['arr'] += $a['arr'];
            if ($a['hstatus'] !== 'sem') {
                $d['quad'][$a['quadrant']][] = $a;
            }
        }
        $d['redArr'] = $d['byStatus']['vermelho']['arr'];
        $d['redPct'] = $d['arr'] > 0 ? 100 * $d['redArr'] / $d['arr'] : 0;

        // contratos: janela de renovação, vencidos e ATR por mês (próximos 6 meses)
        $d['window_rows'] = $d['expired_rows'] = [];
        $d['atr'] = $d['atrRisk'] = 0.0;
        $d['months'] = [];
        for ($i = 0; $i < 6; $i++) {
            $m = date('Y-m', strtotime("first day of +$i month"));
            $d['months'][$m] = ['label' => self::MONTHS[(int) substr($m, 5, 2)] . '/' . substr($m, 2, 2), 'atr' => 0.0, 'n' => 0];
        }
        foreach ($DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['status' => 'ativo', ['NOT' => ['date_end' => null]]], 'ORDER' => 'date_end']) as $c) {
            if (!isset($names[$c['plugin_customer360_accounts_id']])) {
                continue;
            }
            $row = ['account' => $names[$c['plugin_customer360_accounts_id']], 'number' => $c['number'], 'end' => $c['date_end'], 'days' => Contract::daysLeft($c),
                'value' => (float) $c['value_annual'], 'health' => $status[$c['plugin_customer360_accounts_id']] ?? 'sem'];
            if ($c['date_end'] < $today) {
                $d['expired_rows'][] = $row;
            } elseif ($c['date_end'] <= $limit) {
                $d['window_rows'][] = $row;
                $d['atr'] += $row['value'];
                $d['atrRisk'] += in_array($row['health'], ['amarelo', 'vermelho'], true) ? $row['value'] : 0;
            }
            $m = substr((string) $c['date_end'], 0, 7);
            if (isset($d['months'][$m])) {
                $d['months'][$m]['atr'] += $row['value'];
                $d['months'][$m]['n']++;
            }
        }
        $d['rates'] = Renewal::rates(12);
        $d['churn'] = Churn::metrics(365);
        $d['lostAccounts'] = Churn::lostAccounts();
        $d['risk'] = Churn::atRisk();
        $d['open'] = [];
        foreach (Renewal::OPEN as $s) {
            $d['open'][$s] = ['n' => 0, 'atr' => 0.0];
        }
        foreach (Renewal::openList() as $r) {
            $d['open'][$r['stage']]['n']++;
            $d['open'][$r['stage']]['atr'] += (float) $r['atr'];
        }

        // experiência: CSAT, NPS e SLA por conta ligada a uma entidade do GLPI
        $d['csatAvailable'] = Csat::available();
        $d['xp'] = [];
        foreach ($all as $a) {
            $ids = Account::entityIds($a);
            if (!$ids) {
                continue;
            }
            $cs = Csat::summary($ids, Settings::int('csat_days'));
            $sv = Service::summary($ids, Settings::int('sla_days'));
            if ($cs['responses'] || $sv['sla_n'] || $sv['open']) {
                $d['xp'][] = ['name' => $a['name'], 'avg' => $cs['avg'], 'n' => $cs['responses'], 'nps' => $cs['nps'], 'sla' => $sv['sla_pct'], 'sla_n' => $sv['sla_n'], 'open' => $sv['open'], 'late' => $sv['overdue']];
            }
        }
        $with = array_filter($d['xp'], fn ($x) => $x['avg'] !== null && $x['n'] >= Settings::int('csat_min'));
        $d['csat'] = $with ? array_sum(array_column($with, 'avg')) / count($with) : null;
        $d['csatN'] = count($with);
        usort($d['xp'], fn ($x, $y) => ($x['avg'] ?? 99) <=> ($y['avg'] ?? 99));

        // ações atrasadas
        $d['late'] = [];
        foreach ($DB->request(['FROM' => 'glpi_plugin_customer360_actions', 'WHERE' => ['done_at' => null, ['due' => ['<', $today]], ['NOT' => ['due' => null]]], 'ORDER' => 'due', 'LIMIT' => 12]) as $x) {
            if (isset($names[$x['plugin_customer360_accounts_id']])) {
                $d['late'][] = ['account' => $names[$x['plugin_customer360_accounts_id']], 'text' => $x['text'], 'due' => $x['due'], 'user' => Ui::userName((int) $x['users_id'])];
            }
        }
        $d['noPlan'] = count(array_filter($all, fn ($a) => trim((string) $a['success_plan']) === '' && $a['next_end'] && $a['next_end'] <= $limit));
        return $d;
    }

    // ------------------------------------------------------------------ utilidades

    private static function t($v): string
    {
        $s = str_replace(['→', '≥', '≤', '−', '÷', '×', '★', '☆'], ['>', '>=', '<=', '-', '/', 'x', '*', ''], (string) $v);
        return (string) preg_replace('/[^\x{0009}\x{000A}\x{0020}-\x{00FF}\x{2013}\x{2014}\x{2018}\x{2019}\x{201C}\x{201D}\x{2022}\x{2026}]/u', '', $s);
    }

    private static function brl(float $v, bool $short = false): string
    {
        if ($short && abs($v) >= 1000000) {
            return 'R$ ' . number_format($v / 1000000, 2, ',', '.') . ' mi';
        }
        if ($short && abs($v) >= 10000) {
            return 'R$ ' . number_format($v / 1000, 0, ',', '.') . ' mil';
        }
        return 'R$ ' . number_format($v, 2, ',', '.');
    }

    private static function rgb(string $hex): array
    {
        $h = ltrim($hex, '#');
        return [hexdec(substr($h, 0, 2)), hexdec(substr($h, 2, 2)), hexdec(substr($h, 4, 2))];
    }

    private static function dt(?string $d): string
    {
        return $d ? date('d/m/Y', strtotime($d)) : '-';
    }

    private function txt(float $x, float $y, float $w, string $text, float $size = 9, bool $bold = false, array $color = self::NAVY, string $align = 'L'): void
    {
        $p = $this->p;
        $p->SetFont('helvetica', $bold ? 'B' : '', $size);
        $text = self::t($text);
        if ($p->GetStringWidth($text) > $w) {
            $cut = $text;
            while (mb_strlen($cut) > 1 && $p->GetStringWidth(rtrim($cut) . '...') > $w) {
                $cut = mb_substr($cut, 0, -1);
            }
            $text = rtrim($cut, ' ,;:-') . '...';
        }
        $p->SetTextColor(...$color);
        $p->SetXY($x, $y);
        $p->Cell($w, $size * 0.45, $text, 0, 0, $align);
    }

    private function para(float $x, float $y, float $w, string $text, float $size = 9, array $color = self::NAVY, bool $bold = false): float
    {
        $p = $this->p;
        $p->SetFont('helvetica', $bold ? 'B' : '', $size);
        $p->SetTextColor(...$color);
        $p->SetXY($x, $y);
        $p->MultiCell($w, $size * 0.5, self::t($text), 0, 'L', false, 1);
        return $p->GetY();
    }

    private function box(float $x, float $y, float $w, float $h, array $fill = [255, 255, 255], float $r = 2): void
    {
        $this->p->SetFillColor(...$fill);
        $this->p->SetDrawColor(...self::LINE);
        $this->p->SetLineWidth(0.2);
        $this->p->RoundedRect($x, $y, $w, $h, $r, '1111', 'DF');
    }

    private function page(string $title): float
    {
        $this->p->AddPage();
        $this->p->SetFillColor(...self::BLUE);
        $this->p->Rect(self::L, 28, 1.6, 8, 'F');
        $this->txt(self::L + 4, 28.6, self::W - 4, $title, 15, true);
        return 42;
    }

    private function h2(float $y, string $text): float
    {
        $this->txt(self::L, $y, self::W, $text, 10.5, true, self::BLUE);
        $this->p->SetDrawColor(...self::LINE);
        $this->p->Line(self::L, $y + 5.2, self::L + self::W, $y + 5.2);
        return $y + 8;
    }

    /** Cartão de indicador. */
    private function tile(float $x, float $y, float $w, string $label, string $value, string $hint, array $color): void
    {
        $this->box($x, $y, $w, 24);
        $this->p->SetFillColor(...$color);
        $this->p->Rect($x, $y + 1.5, 1.4, 21, 'F');
        $this->txt($x + 4, $y + 3, $w - 6, mb_strtoupper($label), 6.8, true, self::MUTED);
        $this->txt($x + 4, $y + 8.5, $w - 6, $value, 15, true, self::NAVY);
        $this->p->SetFont('helvetica', '', 6.8);
        $this->p->SetTextColor(...self::MUTED);
        $this->p->SetXY($x + 4, $y + 17);
        $this->p->MultiCell($w - 6, 3, self::t($hint), 0, 'L', false, 1, '', '', true, 0, false, true, 6.2, 'T', true);
    }

    /**
     * Tabela: $cols = [[título, largura, alinhamento], ...]; $rows = linhas de células (texto ou [texto, cor]).
     * Quebra de página repete o cabeçalho. Devolve o Y final.
     */
    private function table(float $y, array $cols, array $rows, string $empty = 'Nada a mostrar.'): float
    {
        $head = function (float $y) use ($cols) {
            $this->p->SetFillColor(...self::NAVY);
            $this->p->Rect(self::L, $y, self::W, 6.5, 'F');
            $x = self::L;
            foreach ($cols as [$t, $w, $al]) {
                $this->txt($x + 1.5, $y + 1.7, $w - 3, $t, 7.2, true, [255, 255, 255], $al);
                $x += $w;
            }
            return $y + 6.5;
        };
        $y = $head($y);
        if (!$rows) {
            $this->txt(self::L + 2, $y + 2.5, self::W - 4, $empty, 8.5, false, self::MUTED);
            return $y + 9;
        }
        foreach ($rows as $i => $row) {
            if ($y > 270) {
                $this->p->AddPage();
                $y = $head(28);
            }
            if ($i % 2 === 0) {
                $this->p->SetFillColor(...self::LIGHT);
                $this->p->Rect(self::L, $y, self::W, 6.4, 'F');
            }
            $x = self::L;
            foreach ($cols as $k => [, $w, $al]) {
                $cell = $row[$k] ?? '';
                [$text, $color, $bold] = is_array($cell) ? [$cell[0], $cell[1] ?? self::NAVY, $cell[2] ?? true] : [$cell, self::NAVY, false];
                $this->txt($x + 1.5, $y + 1.6, $w - 3, (string) $text, 8, $bold, $color, $al);
                $x += $w;
            }
            $y += 6.4;
        }
        $this->p->SetDrawColor(...self::LINE);
        $this->p->Line(self::L, $y, self::L + self::W, $y);
        return $y + 4;
    }

    private function status(string $s): array
    {
        return self::rgb(Health::STATUSES[$s][1]);
    }

    // ------------------------------------------------------------------ geração

    public static function pdf(array $d, string $author): string
    {
        return (new self($d, $author))->build($author);
    }

    private function __construct(array $d, private string $author)
    {
        $this->d = $d;
        $this->p = new ReportPdf('P', 'mm', 'A4', true, 'UTF-8');
        $bytes = false;
        foreach ([dirname(__DIR__) . '/public/img/oak-tree.png', (defined('GLPI_ROOT') ? rtrim((string) GLPI_ROOT, '/') : '') . '/plugins/customer360/public/img/oak-tree.png'] as $f) {
            if (is_file($f) && ($bytes = @file_get_contents($f)) !== false) {
                break;
            }
        }
        if ($bytes && ($info = @getimagesizefromstring($bytes))) {
            $this->p->logoData = $bytes;
            $this->p->logoRatio = $info[0] / max(1, $info[1]);
        }
    }

    private function build(string $author): string
    {
        $p = $this->p;
        $d = $this->d;
        $p->SetCreator('Customer 360');
        $p->SetAuthor($author);
        $p->SetTitle('Relatório Executivo de Customer Success');
        $p->SetMargins(self::L, 28, 14);
        $p->SetAutoPageBreak(false);
        $p->footerText = 'Oakmont Group · Customer 360 · ' . $d['generated'] . ' · ' . self::t($author) . ' · Confidencial';
        $p->headerRight = 'Relatório Executivo · ' . date('d/m/Y');
        $p->setFontSubsetting(true);

        $this->cover();
        $this->summary();
        $this->health();
        $this->priority();
        $this->renewals();
        $this->churn();
        $this->experience();
        $this->risks();
        $this->method();
        return $p->Output('relatorio.pdf', 'S');
    }

    private function cover(): void
    {
        $p = $this->p;
        $p->AddPage();
        $p->SetFillColor(...self::NAVY);
        $p->Rect(0, 0, 210, 297, 'F');
        $p->SetFillColor(...self::BLUE);
        $p->Rect(0, 0, 210, 3, 'F');
        if ($p->logoData !== null) {
            $h = 62;
            $p->Image('@' . $p->logoData, 105 - $h * $p->logoRatio / 2, 44, $h * $p->logoRatio, $h, 'PNG', '', '', false, 300);
        }
        $this->txt(0, 124, 210, 'OAKMONT GROUP', 13, true, [148, 163, 184], 'C');
        $p->SetDrawColor(...self::BLUE);
        $p->SetLineWidth(0.6);
        $p->Line(75, 134, 135, 134);
        $this->txt(14, 146, 182, 'Relatório Executivo', 30, true, [255, 255, 255], 'C');
        $this->txt(14, 163, 182, 'Customer Success', 22, false, [255, 255, 255], 'C');
        $this->txt(14, 182, 182, 'Saúde da carteira, receita em renovação e experiência do cliente', 10.5, false, [148, 163, 184], 'C');
        $this->txt(14, 244, 182, 'Posição em ' . $this->d['generated'], 10, true, [203, 213, 225], 'C');
        $this->txt(14, 251, 182, 'Preparado por ' . $this->author, 9, false, [148, 163, 184], 'C');
        $this->txt(14, 280, 182, 'Documento confidencial · uso interno · Customer 360', 8, false, [100, 116, 139], 'C');
    }

    private function summary(): void
    {
        $d = $this->d;
        $y = $this->page('1. Sumário executivo');
        $y = $this->h2($y, 'Indicadores da carteira');
        $w = (self::W - 8) / 3;
        $r = $d['rates'];
        $tiles = [
            ['Contas ativas', (string) $d['total'], $d['classified'] . ' classificadas ABC · ' . $d['scored'] . ' com Health Score', self::BLUE],
            ['Receita recorrente (ARR)', self::brl($d['arr'], true), 'contratos ativos · MRR ' . self::brl($d['arr'] / 12, true), self::BLUE],
            ['Implantação', $d['total'] ? round(100 * $d['scored'] / $d['total']) . '%' : '-', 'contas avaliadas pelo Health Score', [6, 182, 212]],
            ['ATR em ' . $d['window'] . ' dias', self::brl($d['atr'], true), count($d['window_rows']) . ' contrato(s) a renovar', [245, 158, 11]],
            ['ATR em risco', $d['atr'] > 0 ? round(100 * $d['atrRisk'] / $d['atr']) . '%' : '-', self::brl($d['atrRisk'], true) . ' em contas amarelas/vermelhas', [220, 38, 38]],
            ['Receita no vermelho', round($d['redPct'], 1) . '%', self::brl($d['redArr'], true) . ' em clientes vermelhos', [220, 38, 38]],
            ['GRR (12 meses)', $r['grr'] !== null ? $r['grr'] . '%' : '-', 'retenção da receita das renovações fechadas', [14, 165, 233]],
            ['NRR (12 meses)', $r['nrr'] !== null ? $r['nrr'] . '%' : '-', 'receita renovada / ATR (com expansão)', [14, 165, 233]],
            ['CSAT da carteira', $d['csat'] !== null ? number_format($d['csat'], 2, ',', '') . ' / 5' : '-', $d['csatN'] . ' conta(s) com respostas suficientes', [139, 92, 246]],
        ];
        foreach ($tiles as $i => [$l, $v, $h, $c]) {
            $this->tile(self::L + ($i % 3) * ($w + 4), $y + intdiv($i, 3) * 28, $w, $l, $v, $h, $c);
        }
        $y += 3 * 28 + 4;
        $y = $this->h2($y, 'Principais destaques');
        $hl = [];
        $hl[] = 'A carteira tem ' . $d['total'] . ' contas ativas e receita recorrente anual de ' . self::brl($d['arr'], true) . '; ' . $d['scored'] . ' já foram avaliadas pelo Health Score.';
        if ($d['atr'] > 0 || $d['window_rows']) {
            $hl[] = self::brl($d['atr'], true) . ' (' . count($d['window_rows']) . ' contratos) vencem nos próximos ' . $d['window'] . ' dias; ' . ($d['atr'] > 0 ? round(100 * $d['atrRisk'] / $d['atr']) : 0) . '% desse valor está em contas amarelas ou vermelhas.';
        }
        if ($d['expired_rows']) {
            $hl[] = count($d['expired_rows']) . ' contrato(s) já venceram e continuam ativos: renovar ou encerrar com urgência.';
        }
        $p1 = $d['quad']['P1'];
        if ($p1) {
            $hl[] = count($p1) . ' conta(s) estão em P1 (alto impacto, alto risco) e concentram ' . self::brl(array_sum(array_column($p1, 'arr')), true) . ': são o primeiro foco de ação.';
        }
        if ($d['redPct'] > 0) {
            $hl[] = round($d['redPct'], 1) . '% da receita está em clientes vermelhos; o plano de 90 dias pede 100% deles sob gestão intensiva.';
        }
        if ($d['csat'] !== null) {
            $low = array_filter($d['xp'], fn ($x) => $x['avg'] !== null && $x['n'] >= Settings::int('csat_min') && $x['avg'] < (float) Settings::get('csat_alert'));
            $hl[] = 'O CSAT médio é ' . number_format($d['csat'], 2, ',', '') . ' de 5' . ($low ? '; ' . count($low) . ' conta(s) estão abaixo de ' . Settings::get('csat_alert') . ' e pedem conversa com o cliente.' : '.');
        }
        $ch = $d['churn'];
        if ($ch['revenue_churn'] !== null && ($ch['lost'] + $ch['reduction']) > 0) {
            $hl[] = 'O churn de receita dos últimos 12 meses foi de ' . $ch['revenue_churn'] . '% (' . self::brl($ch['lost'], true) . ' perdidos e ' . self::brl($ch['reduction'], true) . ' em reduções); ' . $ch['logos_lost'] . ' conta(s) foram perdidas.';
        }
        if ($r['grr'] !== null) {
            $hl[] = 'Nos últimos 12 meses: GRR de ' . $r['grr'] . '%, NRR de ' . $r['nrr'] . '% e taxa de renovação de ' . $r['rate'] . '% (' . $r['won'] . ' renovadas, ' . $r['lost'] . ' perdidas).';
        }
        foreach ($hl as $line) {
            $this->p->SetFillColor(...self::BLUE);
            $this->p->Rect(self::L + 1, $y + 1.6, 1.6, 1.6, 'F');
            $y = $this->para(self::L + 6, $y, self::W - 6, $line, 9.2) + 2.4;
        }
    }

    private function health(): void
    {
        $d = $this->d;
        $y = $this->page('2. Saúde da carteira e priorização');
        $y = $this->h2($y, 'Carteira por Health Score');
        $total = max(1, $d['total']);
        foreach (Health::STATUSES as $k => [$label]) {
            $b = $d['byStatus'][$k];
            $c = $this->status($k);
            $this->txt(self::L, $y, 34, $label, 8.5, true, $c);
            $this->p->SetFillColor(...self::LIGHT);
            $this->p->Rect(self::L + 36, $y + 0.4, 90, 4.6, 'F');
            $this->p->SetFillColor(...$c);
            $this->p->Rect(self::L + 36, $y + 0.4, max(0.6, 90 * $b['n'] / $total), 4.6, 'F');
            $this->txt(self::L + 130, $y + 0.2, 52, $b['n'] . ' conta(s) · ' . self::brl($b['arr'], true), 8.5, false, self::NAVY, 'R');
            $y += 8;
        }
        $y += 2;
        $y = $this->h2($y, 'Matriz de priorização · impacto financeiro × risco');
        $bw = (self::W - 4) / 2;
        foreach (['P2' => [0, 0], 'P1' => [1, 0], 'P4' => [0, 1], 'P3' => [1, 1]] as $q => [$cx, $cy]) {
            [$label, $hint, $hex] = Health::QUADRANTS[$q];
            $c = self::rgb($hex);
            $x = self::L + $cx * ($bw + 4);
            $yy = $y + $cy * 47;
            $this->box($x, $yy, $bw, 43, self::mixWhite($c, 0.1));
            $this->p->SetFillColor(...$c);
            $this->p->Rect($x, $yy, $bw, 1.4, 'F');
            $rows = $d['quad'][$q];
            $this->txt($x + 3, $yy + 3.2, $bw - 6, $label, 8.6, true, $c);
            $this->txt($x + 3, $yy + 8.2, $bw - 6, count($rows) . ' conta(s) · ' . self::brl(array_sum(array_column($rows, 'arr')), true), 7.6, false, self::MUTED);
            $ly = $yy + 13.5;
            foreach (array_slice($rows, 0, 5) as $a) {
                $this->p->SetFillColor(...$this->status($a['hstatus']));
                $this->p->Circle($x + 5, $ly + 1.7, 1.4, 0, 360, 'F');
                $this->txt($x + 8, $ly, $bw - 30, $a['name'], 8);
                $this->txt($x + $bw - 24, $ly, 21, self::brl($a['arr'], true), 7.6, false, self::MUTED, 'R');
                $ly += 5.6;
            }
            if (count($rows) > 5) {
                $this->txt($x + 8, $ly, $bw - 12, '+ ' . (count($rows) - 5) . ' conta(s)', 7.4, false, self::MUTED);
            }
            if (!$rows) {
                $this->txt($x + 3, $ly, $bw - 6, 'Nenhuma conta neste quadrante.', 8, false, self::MUTED);
            }
        }
        $y += 98;
        $this->para(self::L, $y, self::W, 'Alto impacto: receita anual igual ou maior que ' . self::brl((float) Settings::int('high_revenue')) . '. Alto risco: Health Score amarelo ou vermelho. Somente contas avaliadas entram na matriz.', 7.8, self::MUTED);
        $y += 11;
        $y = $this->h2($y, 'Por classe de cliente (modelo de cobertura)');
        $rows = [];
        foreach (Account::CLASSES + ['-' => ['Sem classe', 'Defina a classe ABC']] as $k => [$label, $cov]) {
            if (!empty($d['byClass'][$k])) {
                $rows[] = [$label, $cov, (string) $d['byClass'][$k]['n'], self::brl($d['byClass'][$k]['arr'], true)];
            }
        }
        $this->table($y, [['Classe', 55, 'L'], ['Cobertura', 65, 'L'], ['Contas', 22, 'R'], ['ARR', 40, 'R']], $rows);
    }

    private static function mixWhite(array $c, float $a): array
    {
        return [(int) (255 - (255 - $c[0]) * $a), (int) (255 - (255 - $c[1]) * $a), (int) (255 - (255 - $c[2]) * $a)];
    }

    private function priority(): void
    {
        $d = $this->d;
        $y = $this->page('3. Contas prioritárias');
        $y = $this->para(self::L, $y, self::W, 'Priorizamos pelo impacto financeiro combinado ao risco do Health Score, não por quem reclama mais. P1 (alto impacto e alto risco) recebe ação imediata; P3 (baixo impacto, alto risco) é monitorada de perto.', 8.8, self::MUTED) + 3;
        foreach (['P1', 'P3'] as $q) {
            $rows = $d['quad'][$q];
            usort($rows, fn ($x, $y2) => $y2['arr'] <=> $x['arr']);
            $y = $this->h2($y, Health::QUADRANTS[$q][0] . ' · ' . Health::QUADRANTS[$q][1]);
            $tr = [];
            foreach ($rows as $a) {
                $days = $a['next_end'] ? (int) (new DateTime(date('Y-m-d')))->diff(new DateTime($a['next_end']))->format('%r%a') : null;
                $tr[] = [[$a['name'], self::NAVY, true], (Account::CLASSES[$a['abc']][0] ?? '-'), Ui::userName((int) $a['users_id_csm']),
                    [$a['score'] !== null ? number_format((float) $a['score'], 0) : '-', $this->status($a['hstatus']), true], self::brl($a['arr'], true), $a['next_end'] ? self::dt($a['next_end']) . ' (' . $days . ' d)' : '-'];
            }
            $y = $this->table($y, [['Conta', 54, 'L'], ['Classe', 30, 'L'], ['CSM', 28, 'L'], ['Score', 14, 'R'], ['ARR', 24, 'R'], ['Vencimento', 32, 'R']], $tr, 'Nenhuma conta neste quadrante.') + 2;
            if ($y > 255 && $q === 'P1') {
                $this->p->AddPage();
                $y = 30;
            }
        }
    }

    private function renewals(): void
    {
        $d = $this->d;
        $y = $this->page('4. Renovações');
        $y = $this->h2($y, 'ATR por mês de vencimento (próximos 6 meses)');
        $max = max(1.0, ...array_column($d['months'], 'atr'));
        $bw = 20;
        $gap = (self::W - 6 * $bw) / 5;
        $base = $y + 50;
        $x = self::L;
        foreach ($d['months'] as $m) {
            $h = 38 * $m['atr'] / $max;
            $this->p->SetFillColor(...self::LIGHT);
            $this->p->Rect($x, $base - 38, $bw, 38, 'F');
            $this->p->SetFillColor(...self::BLUE);
            $this->p->Rect($x, $base - $h, $bw, max(0.4, $h), 'F');
            $this->txt($x - 2, $base - $h - 5, $bw + 4, $m['atr'] > 0 ? self::brl($m['atr'], true) : '-', 7.4, true, self::NAVY, 'C');
            $this->txt($x - 2, $base + 1.8, $bw + 4, $m['label'] . ' · ' . $m['n'] . ' ctr.', 7.4, false, self::MUTED, 'C');
            $x += $bw + $gap;
        }
        $y = $base + 9;
        $y = $this->h2($y, 'Pipeline em aberto (cadência D-90 / D-60 / D-30)');
        $tr = [];
        foreach (Renewal::OPEN as $s) {
            $tr[] = [[Renewal::STAGES[$s][0], self::rgb(Renewal::STAGES[$s][2]), true], Renewal::STAGES[$s][1], (string) $d['open'][$s]['n'], self::brl($d['open'][$s]['atr'], true)];
        }
        $y = $this->table($y, [['Etapa', 36, 'L'], ['O que fazer', 100, 'L'], ['Contratos', 20, 'R'], ['ATR', 26, 'R']], $tr);
        $y = $this->h2($y + 4, 'Contratos que vencem em ' . $d['window'] . ' dias');
        $tr = [];
        foreach ($d['window_rows'] as $r) {
            $tr[] = [[$r['account'], self::NAVY, true], $r['number'], self::dt($r['end']) . ' (' . $r['days'] . ' d)', self::brl($r['value'], true), [Health::STATUSES[$r['health']][0], $this->status($r['health']), true]];
        }
        $y = $this->table($y, [['Conta', 56, 'L'], ['Contrato', 38, 'L'], ['Vencimento', 34, 'R'], ['ATR', 24, 'R'], ['Health', 30, 'R']], $tr, 'Nenhum contrato vence na janela.');
        if ($d['expired_rows']) {
            if ($y > 245) {
                $this->p->AddPage();
                $y = 30;
            }
            $y = $this->h2($y + 1, 'Vencidos e ainda ativos');
            $tr = [];
            foreach ($d['expired_rows'] as $r) {
                $tr[] = [[$r['account'], self::NAVY, true], $r['number'], [self::dt($r['end']) . ' (' . $r['days'] . ' d)', [220, 38, 38], true], self::brl($r['value'], true), [Health::STATUSES[$r['health']][0], $this->status($r['health']), true]];
            }
            $this->table($y, [['Conta', 56, 'L'], ['Contrato', 38, 'L'], ['Vencimento', 34, 'R'], ['ATR', 24, 'R'], ['Health', 30, 'R']], $tr);
        }
    }

    private function churn(): void
    {
        $d = $this->d;
        $m = $d['churn'];
        $y = $this->page('5. Churn');
        $y = $this->para(self::L, $y, self::W, 'Perdas na renovação, cancelamentos e reduções (downsell) dos últimos 12 meses, com motivo padronizado. Churn de receita = (receita perdida + reduções) ÷ ARR no início do período; churn de clientes = contas perdidas ÷ contas ativas no início.', 8.8, self::MUTED) + 3;
        $w = (self::W - 12) / 4;
        $tiles = [
            ['Churn de receita', $m['revenue_churn'] !== null ? $m['revenue_churn'] . '%' : '-', '(perdas + reduções) ÷ ARR inicial', [220, 38, 38]],
            ['Receita perdida', self::brl($m['lost'], true), ($m['by_kind']['perda']['n'] + $m['by_kind']['cancelamento']['n']) . ' perda(s) e cancelamento(s)', [220, 38, 38]],
            ['Reduções (downsell)', self::brl($m['reduction'], true), $m['by_kind']['reducao']['n'] . ' contrato(s) com valor menor', [245, 158, 11]],
            ['Churn de clientes', $m['logo_churn'] !== null ? $m['logo_churn'] . '%' : '-', $m['logos_lost'] . ' de ' . $m['base_accounts'] . ' contas · win-back: ' . $m['winback'], [220, 38, 38]],
        ];
        foreach ($tiles as $i => [$l, $v, $h, $c]) {
            $this->tile(self::L + $i * ($w + 4), $y, $w, $l, $v, $h, $c);
        }
        $y += 30;
        $y = $this->h2($y, 'Motivos do churn (por valor perdido)');
        $total = max(0.0001, array_sum(array_column($m['by_reason'], 'value')));
        $i = 0;
        foreach ($m['by_reason'] as $code => $r) {
            if ($i++ >= 7) {
                break;
            }
            $this->txt(self::L, $y, 70, Churn::reasonLabel($code), 8.4, true);
            $this->p->SetFillColor(...self::LIGHT);
            $this->p->Rect(self::L + 72, $y + 0.4, 70, 4.4, 'F');
            $this->p->SetFillColor(220, 38, 38);
            $this->p->Rect(self::L + 72, $y + 0.4, max(0.6, 70 * $r['value'] / $total), 4.4, 'F');
            $this->txt(self::L + 146, $y + 0.2, 36, $r['n'] . ' · ' . self::brl($r['value'], true), 8.2, false, self::NAVY, 'R');
            $y += 7;
        }
        if (!$m['by_reason']) {
            $this->txt(self::L, $y, self::W, 'Nenhum churn registrado nos últimos 12 meses.', 8.6, false, self::MUTED);
            $y += 7;
        }
        $y = $this->h2($y + 3, 'Clientes em possível churn (sinais de risco agora)');
        $tr = [];
        foreach (array_slice($d['risk'], 0, 5) as $r) {
            [$ll, $lc] = Churn::LEVELS[$r['level']];
            $tr[] = [[$r['account']['name'], self::NAVY, true], implode(', ', array_map(fn ($k) => Churn::SIGNALS[$k][0], array_keys($r['why']))), self::brl((float) $r['account']['arr'], true), [$ll, self::rgb($lc), true]];
        }
        $y = $this->table($y, [['Conta', 50, 'L'], ['Sinais de risco', 92, 'L'], ['ARR', 24, 'R'], ['Risco', 16, 'R']], $tr, 'Nenhuma conta com sinais de churn agora.');
        if ($y > 215) {
            $this->p->AddPage();
            $y = 30;
        }
        $y = $this->h2($y + 3, 'Eventos do período');
        $tr = [];
        foreach (array_slice($m['events'], 0, 5) as $e) {
            [$kl, $kc] = Churn::KINDS[$e['kind']];
            $tr[] = [[$e['account']['name'], self::NAVY, true], [$kl, self::rgb($kc), true], Churn::reasonLabel($e['reason']), self::dt($e['event_date']), self::brl((float) $e['value_lost'], true), $e['reactivated_at'] ? [ 'Win-back', [22, 163, 74], true] : '-'];
        }
        $y = $this->table($y, [['Conta', 42, 'L'], ['Tipo', 32, 'L'], ['Motivo', 42, 'L'], ['Data', 20, 'R'], ['Valor', 24, 'R'], ['Win-back', 20, 'R']], $tr, 'Nenhum evento de churn nos últimos 12 meses.');
        if ($d['lostAccounts']) {
            if ($y > 255) {
                $this->p->AddPage();
                $y = 30;
            }
            $y = $this->h2($y + 1, 'Contas perdidas (sem contrato ativo)');
            $tr = [];
            foreach (array_slice($d['lostAccounts'], 0, 3) as $l) {
                $tr[] = [[$l['account']['name'], self::NAVY, true], Churn::reasonLabel($l['last']['reason']), self::dt($l['last']['event_date']), self::brl($l['lost'], true)];
            }
            $this->table($y, [['Conta', 70, 'L'], ['Último motivo', 62, 'L'], ['Perdida em', 28, 'R'], ['Receita', 22, 'R']], $tr);
        }
    }

    private function experience(): void
    {
        $d = $this->d;
        $y = $this->page('6. Experiência do cliente');
        $y = $this->para(self::L, $y, self::W, 'CSAT e NPS vêm das pesquisas de satisfação dos chamados; SLA e backlog vêm dos chamados do GLPI, ambos por entidade do cliente. Contas sem entidade ligada não aparecem aqui.', 8.8, self::MUTED) + 3;
        $y = $this->h2($y, 'CSAT, NPS e SLA por conta (da menor para a maior satisfação)');
        $tr = [];
        foreach ($d['xp'] as $x) {
            $col = $x['avg'] === null ? self::MUTED : ($x['avg'] >= 4 ? [22, 163, 74] : ($x['avg'] >= 3 ? [217, 119, 6] : [220, 38, 38]));
            $tr[] = [[$x['name'], self::NAVY, true], [$x['avg'] !== null ? number_format($x['avg'], 2, ',', '') : '-', $col, true], (string) $x['n'], $x['nps'] !== null ? (string) $x['nps'] : '-',
                $x['sla'] !== null ? $x['sla'] . '%' : '-', (string) $x['open'], [(string) $x['late'], $x['late'] ? [220, 38, 38] : self::NAVY, (bool) $x['late']]];
        }
        $this->table($y, [['Conta', 64, 'L'], ['CSAT', 18, 'R'], ['Respostas', 22, 'R'], ['NPS', 16, 'R'], ['SLA cumprido', 24, 'R'], ['Abertos', 20, 'R'], ['Vencidos', 18, 'R']], $tr,
            $d['csatAvailable'] ? 'Nenhuma conta com entidade ligada e dados de atendimento.' : 'O plugin Satisfação não está instalado; só os dados de chamados aparecem.');
    }

    private function risks(): void
    {
        $d = $this->d;
        $y = $this->page('7. Riscos e próximos passos');
        $y = $this->h2($y, 'Ações do plano de sucesso em atraso');
        $tr = [];
        foreach ($d['late'] as $a) {
            $tr[] = [[$a['account'], self::NAVY, true], $a['text'], $a['user'], [self::dt($a['due']), [220, 38, 38], true]];
        }
        $y = $this->table($y, [['Conta', 50, 'L'], ['Ação', 80, 'L'], ['Responsável', 30, 'L'], ['Prazo', 22, 'R']], $tr, 'Nenhuma ação em atraso.');
        $y = $this->h2($y + 2, 'Recomendações');
        $rec = [];
        if ($d['quad']['P1']) {
            $rec[] = ['Ação imediata nas contas P1', 'Reunião com o sponsor, plano de mitigação e acompanhamento semanal para ' . count($d['quad']['P1']) . ' conta(s) que somam ' . self::brl(array_sum(array_column($d['quad']['P1'], 'arr')), true) . '.'];
        }
        if ($d['expired_rows']) {
            $rec[] = ['Regularizar contratos vencidos', count($d['expired_rows']) . ' contrato(s) vencido(s) ainda ativos: renovar, formalizar aditivo ou encerrar.'];
        }
        if ($d['window_rows']) {
            $rec[] = ['Cadência de renovação D-90 / D-60 / D-30', 'Mapear decisores e saúde da conta a 90 dias, propor a renovação a 60 e fechar a 30, com cotação via SalesOps.'];
        }
        if ($d['noPlan']) {
            $rec[] = ['Plano de sucesso nas renovações próximas', $d['noPlan'] . ' conta(s) com renovação na janela ainda não têm plano de sucesso registrado.'];
        }
        if ($d['total'] - $d['scored'] > 0) {
            $rec[] = ['Completar a avaliação da carteira', ($d['total'] - $d['scored']) . ' conta(s) sem Health Score: as seis notas são necessárias para entrar na matriz de prioridade.'];
        }
        if ($d['quad']['P2']) {
            $rec[] = ['Expandir nas contas P2', count($d['quad']['P2']) . ' conta(s) de alto impacto e baixo risco: QBR de negócio e oportunidades de cross-sell e upsell qualificadas pelo CS.'];
        }
        if (!$rec) {
            $rec[] = ['Carteira sob controle', 'Sem pontos críticos no período. Mantenha a cadência de QBR e a atualização do Health Score.'];
        }
        foreach ($rec as $i => [$t, $text]) {
            if ($y > 262) {
                $this->p->AddPage();
                $y = 30;
            }
            $this->box(self::L, $y, self::W, 15);
            $this->p->SetFillColor(...self::BLUE);
            $this->p->Circle(self::L + 7, $y + 7.5, 3.6, 0, 360, 'F');
            $this->txt(self::L + 3.4, $y + 5.8, 7.2, (string) ($i + 1), 9, true, [255, 255, 255], 'C');
            $this->txt(self::L + 14, $y + 2.6, self::W - 18, $t, 9, true);
            $this->para(self::L + 14, $y + 7.2, self::W - 18, $text, 8.2, self::MUTED);
            $y += 18;
        }
    }

    private function method(): void
    {
        $y = $this->page('8. Metodologia e fontes');
        $w = Settings::weights();
        $y = $this->h2($y, 'Health Score');
        $y = $this->para(self::L, $y, self::W, 'Seis notas de 1 a 5, com pesos, resultam em um score de 0 a 100: Score = (média ponderada - 1) / 4 x 100. Verde a partir de ' . Settings::int('green_min') . ', Amarelo a partir de ' . Settings::int('yellow_min')
            . ' e Vermelho abaixo disso. Um alerta crítico força o status Vermelho. Entrega e SLA e Satisfação podem vir automaticamente dos chamados e das pesquisas do GLPI; a nota informada pelo CSM sempre prevalece.', 8.8) + 3;
        $tr = [];
        foreach (Health::DIMENSIONS as $k => [$label, $about]) {
            $tr[] = [[$label, self::NAVY, true], $about, round($w[$k] * 100) . '%'];
        }
        $y = $this->table($y, [['Dimensão', 52, 'L'], ['O que avalia', 114, 'L'], ['Peso', 16, 'R']], $tr);
        $y = $this->h2($y + 1, 'Indicadores');
        $items = [
            ['ARR / MRR', 'Receita recorrente anual / mensal dos contratos ativos.'],
            ['ATR', 'Valor anual disponível para renovar: contratos ativos que vencem na janela de ' . Settings::int('window_days') . ' dias.'],
            ['GRR', '(Receita inicial - cancelamentos - reduções) / receita inicial, nas renovações fechadas dos últimos 12 meses. Não conta expansão.'],
            ['NRR', 'Valor renovado / ATR, com expansão e contração, nas renovações fechadas dos últimos 12 meses.'],
            ['CSAT', 'Média das notas de 1 a 5 das pesquisas respondidas nos últimos ' . Settings::int('csat_days') . ' dias; NPS = % promotores - % detratores.'],
            ['Receita no vermelho', 'Parcela do ARR em contas com Health Score Vermelho.'],
            ['Churn', 'Receita: (perdas + cancelamentos + reduções) ÷ ARR no início do período. Clientes: contas perdidas ÷ contas ativas no início. Win-back: conta que volta a ter contrato ativo.'],
        ];
        foreach ($items as [$t, $text]) {
            $this->txt(self::L, $y, 38, $t, 8.6, true);
            $y = max($y + 5.5, $this->para(self::L + 40, $y, self::W - 40, $text, 8.4, self::MUTED) + 1.5);
        }
        $y = $this->h2($y + 2, 'Fontes de dados');
        $src = [
            ['CRM', 'Vendas ganhas viram conta e contrato; renovações viram oportunidades. Chave de ligação: CNPJ.'],
            ['Satisfação (CSAT/NPS)', 'Pesquisas por entidade do GLPI.'],
            ['Chamados do GLPI', 'SLA e backlog por entidade do cliente.'],
            ['RM (ERP)', 'Contratos e itens, hoje por importação de arquivo; a integração direta é uma fase posterior.'],
            ['Customer 360', 'Contas, contratos, Health Score, plano de ação e renovações.'],
        ];
        foreach ($src as [$t, $text]) {
            $this->txt(self::L, $y, 38, $t, 8.6, true);
            $y = max($y + 5.5, $this->para(self::L + 40, $y, self::W - 40, $text, 8.4, self::MUTED) + 1.5);
        }
    }
}
