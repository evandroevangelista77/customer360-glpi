<?php

namespace GlpiPlugin\Customer360;

use RuntimeException;
use Throwable;

/**
 * Importação por arquivo CSV (exportação do RM, planilha da carteira). Enquanto o RM não está
 * integrado, esta é a porta de entrada dos contratos: o identificador original (origin_id) torna
 * a importação idempotente — reprocessar o mesmo arquivo atualiza, não duplica. Linhas sem cliente
 * válido vão para a fila de exceções (RN-003), com o motivo, para o SalesOps resolver.
 */
class Importer
{
    public const MODES = [
        'contratos' => 'Contratos e itens (exportação do RM)',
        'carteira'  => 'Carteira de clientes (planilha Health Score)',
    ];

    /** Cabeçalho normalizado → campo interno. */
    private const ALIASES = [
        'origin_id' => ['id_rm', 'id_contrato', 'codigo_contrato', 'rm_id', 'id_origem', 'codcontrato'],
        'number' => ['numero', 'numero_contrato', 'contrato', 'n_contrato', 'num_contrato'],
        'cnpj' => ['cnpj', 'cnpj_cliente', 'cpf_cnpj'],
        'name' => ['cliente', 'razao_social', 'nome_cliente', 'nome', 'empresa'],
        'type' => ['tipo', 'tipo_contrato'],
        'status' => ['situacao', 'status', 'status_contrato'],
        'date_begin' => ['inicio', 'data_inicio', 'vigencia_inicio', 'dt_inicio'],
        'date_end' => ['fim', 'termino', 'data_fim', 'vigencia_fim', 'dt_fim', 'vencimento', 'vencimento_do_contrato'],
        'value_annual' => ['valor_anual', 'receita_anual', 'arr', 'receita_recorrente_anual', 'receita_recorrente_anual_r'],
        'value_total' => ['valor_total', 'valor_contrato', 'valor_global'],
        'notice_days' => ['aviso_previo', 'aviso_dias', 'aviso_previo_dias'],
        'manufacturer' => ['fabricante', 'fabricante_principal'],
        'periodicity' => ['periodicidade'],
        'sku' => ['sku', 'codigo_sku', 'cod_sku'],
        'solution' => ['solucao', 'descricao_item', 'item', 'descricao', 'produto'],
        'quantity' => ['quantidade', 'qtd', 'qtde'],
        'unit' => ['unidade', 'un'],
        'item_value' => ['valor_item', 'valor_do_item'],
        'item_id' => ['id_item', 'codigo_item'],
        'segment' => ['segmento'],
        'abc' => ['classe_abc', 'classe', 'abc'],
        'csm' => ['csm_responsavel', 'csm'],
        'commercial' => ['comercial', 'executivo_comercial', 'executivo'],
        'n_delivery' => ['entrega_e_sla', 'entrega'],
        'n_adoption' => ['adocao_e_aderencia', 'adocao'],
        'n_executive' => ['relacionamento_executivo', 'relacionamento'],
        'n_satisfaction' => ['satisfacao'],
        'n_financial' => ['saude_financeira_e_comercial', 'saude_financeira'],
        'n_renewal' => ['risco_de_renovacao', 'risco_renovacao'],
        'critical' => ['alerta_critico'],
    ];

    public const TEMPLATES = [
        'contratos' => "id_rm;numero;cnpj;cliente;tipo;situacao;inicio;fim;valor_anual;valor_total;aviso_previo;fabricante;periodicidade;sku;solucao;quantidade;unidade;valor_item;id_item\n"
            . "RM-1001;CT-2026-001;11222333000181;Cliente Exemplo S.A.;novo;ativo;01/01/2026;31/12/2026;120000,00;120000,00;90;Fortinet;anual;FG-100F;FortiGate 100F;2;un;80000,00;1\n"
            . "RM-1001;CT-2026-001;11222333000181;Cliente Exemplo S.A.;novo;ativo;01/01/2026;31/12/2026;120000,00;120000,00;90;Fortinet;anual;FC-10-SUP;Suporte FortiCare;2;un;40000,00;2\n",
        'carteira' => "cliente;cnpj;segmento;classe_abc;fabricante_principal;csm_responsavel;receita_recorrente_anual;vencimento_do_contrato;entrega_e_sla;adocao_e_aderencia;relacionamento_executivo;satisfacao;saude_financeira_e_comercial;risco_de_renovacao;alerta_critico\n"
            . "Cliente Exemplo S.A.;11222333000181;Governo;B Estratégico;Fortinet;;120000,00;31/12/2026;4;3;3;4;4;3;Não\n",
    ];

    // ------------------------------------------------------------------ leitura do arquivo

    public static function norm(string $h): string
    {
        $h = mb_strtolower(trim($h));
        $h = strtr($h, ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'ä' => 'a', 'é' => 'e', 'ê' => 'e', 'è' => 'e', 'í' => 'i', 'ì' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ò' => 'o', 'ú' => 'u', 'ù' => 'u', 'ü' => 'u', 'ç' => 'c']);
        return trim(preg_replace('/[^a-z0-9]+/', '_', $h), '_');
    }

    /** @return array{0: string[], 1: array<int, array<string,string>>} campos internos e linhas */
    public static function read(string $path): array
    {
        $raw = @file_get_contents($path);
        if ($raw === false || trim($raw) === '') {
            throw new RuntimeException('Arquivo vazio ou ilegível.', 422);
        }
        if (str_starts_with($raw, "\xEF\xBB\xBF")) {
            $raw = substr($raw, 3);
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            $raw = mb_convert_encoding($raw, 'UTF-8', 'Windows-1252');
        }
        $first = strtok($raw, "\n");
        $delim = substr_count($first, ';') >= substr_count($first, ',') ? ';' : ',';
        $fh = fopen('php://temp', 'r+');
        fwrite($fh, $raw);
        rewind($fh);
        $head = fgetcsv($fh, 0, $delim, '"', '');
        if (!$head) {
            throw new RuntimeException('Cabeçalho não encontrado.', 422);
        }
        $map = [];
        foreach ($head as $i => $h) {
            $n = self::norm((string) $h);
            foreach (self::ALIASES as $field => $names) {
                if ($n === $field || in_array($n, $names, true)) {
                    $map[$i] = $field;
                    break;
                }
            }
        }
        $rows = [];
        while (($line = fgetcsv($fh, 0, $delim, '"', '')) !== false) {
            if (!array_filter($line, fn ($v) => trim((string) $v) !== '')) {
                continue;
            }
            $row = [];
            foreach ($map as $i => $field) {
                $row[$field] = trim((string) ($line[$i] ?? ''));
            }
            $rows[] = $row;
            if (count($rows) > 20000) {
                throw new RuntimeException('Arquivo grande demais (limite de 20.000 linhas).', 422);
            }
        }
        fclose($fh);
        return [array_values(array_unique($map)), $rows];
    }

    // ------------------------------------------------------------------ fila de exceções

    private static function exception(string $source, string $ref, string $reason, array $row): void
    {
        global $DB;
        $t = 'glpi_plugin_customer360_exceptions';
        $payload = json_encode($row, JSON_UNESCAPED_UNICODE);
        $found = $DB->request(['SELECT' => 'id', 'FROM' => $t, 'WHERE' => ['source' => $source, 'ref' => $ref, 'resolved' => 0]])->current();
        if ($found) {
            $DB->update($t, ['reason' => $reason, 'payload' => $payload, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $found['id']]);
        } else {
            $DB->insert($t, ['source' => $source, 'ref' => mb_substr($ref, 0, 100), 'reason' => mb_substr($reason, 0, 255), 'payload' => $payload, 'resolved' => 0,
                'date_creation' => date('Y-m-d H:i:s'), 'date_mod' => date('Y-m-d H:i:s')]);
        }
    }

    private static function resolve(string $source, string $ref): void
    {
        global $DB;
        $DB->update('glpi_plugin_customer360_exceptions', ['resolved' => 1, 'date_mod' => date('Y-m-d H:i:s')], ['source' => $source, 'ref' => $ref, 'resolved' => 0]);
    }

    // ------------------------------------------------------------------ importação

    /** @return array{created:int, updated:int, items:int, exceptions:int, accounts:int, messages:string[]} */
    public static function run(string $mode, string $path, array $opts = []): array
    {
        [, $rows] = self::read($path);
        $sum = ['created' => 0, 'updated' => 0, 'items' => 0, 'exceptions' => 0, 'accounts' => 0, 'messages' => [], 'rows' => count($rows)];
        if ($mode === 'carteira') {
            foreach ($rows as $i => $row) {
                try {
                    self::carteiraRow($row, $sum);
                } catch (Throwable $e) {
                    $sum['messages'][] = 'Linha ' . ($i + 2) . ': ' . $e->getMessage();
                }
            }
            return $sum;
        }
        // contratos: agrupa as linhas por contrato (uma linha por item)
        $groups = [];
        foreach ($rows as $i => $row) {
            $key = ($row['origin_id'] ?? '') !== '' ? 'o:' . $row['origin_id'] : 'n:' . ($row['cnpj'] ?? '') . '|' . ($row['number'] ?? '');
            $groups[$key][] = [$i + 2, $row];
        }
        foreach ($groups as $key => $lines) {
            try {
                self::contractGroup($key, $lines, $sum, !empty($opts['create_accounts']));
            } catch (Throwable $e) {
                $sum['messages'][] = 'Contrato ' . $key . ': ' . $e->getMessage();
            }
        }
        return $sum;
    }

    private static function map(array $table, string $v, string $default): string
    {
        $n = self::norm($v);
        foreach ($table as $to => $names) {
            if ($n === $to || in_array($n, $names, true)) {
                return $to;
            }
        }
        return $default;
    }

    private static function contractGroup(string $key, array $lines, array &$sum, bool $createAccounts): void
    {
        [$lineNo, $h] = $lines[0];
        $source = 'rm';
        $ref = $h['origin_id'] ?? '' ?: ($h['number'] ?? $key);
        $name = (string) ($h['name'] ?? '');
        $cnpj = Account::cnpj($h['cnpj'] ?? '');
        if (($h['cnpj'] ?? '') !== '' && ($cnpj === '' || !Account::cnpjValid($cnpj))) {
            self::exception($source, $ref, 'CNPJ inválido: ' . $h['cnpj'], $h);
            $sum['exceptions']++;
            return;
        }
        $acc = Account::lookup($cnpj, $name);
        if (!$acc) {
            if ($createAccounts && $name !== '') {
                [$acc] = Account::findOrCreate($name, $cnpj);
                $sum['accounts']++;
            } else {
                self::exception($source, $ref, 'Cliente não encontrado (CNPJ ' . ($cnpj !== '' ? Account::cnpjMask($cnpj) : 'vazio') . ', nome "' . $name . '"). Cadastre a conta e reimporte.', $h);
                $sum['exceptions']++;
                return;
            }
        }
        $number = $h['number'] ?? '' ?: $ref;
        $status = self::map(['ativo' => ['vigente', 'em_vigor', 'a'], 'cancelado' => ['rescindido', 'cancelada'], 'encerrado' => ['vencido', 'finalizado', 'encerrada'], 'renovado' => []], $h['status'] ?? '', 'ativo');
        $in = [
            'plugin_customer360_accounts_id' => $acc['id'], 'number' => $number, 'source' => $source, 'origin_id' => $ref,
            'type' => self::map(['novo' => [], 'renovacao' => ['renovacao_contratual'], 'aditivo' => ['termo_aditivo']], $h['type'] ?? '', 'novo'),
            'status' => $status, 'manufacturer' => $h['manufacturer'] ?? '',
            'periodicity' => self::map(['mensal' => [], 'anual' => [], 'plurianual' => [], 'unico' => ['unica', 'pagamento_unico']], $h['periodicity'] ?? '', 'anual'),
            'date_begin' => $h['date_begin'] ?? '', 'date_end' => $h['date_end'] ?? '', 'notice_days' => $h['notice_days'] ?? '0',
            'value_annual' => $h['value_annual'] ?? '0', 'value_total' => $h['value_total'] ?? '0',
        ];
        global $DB;
        $existing = $DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['source' => $source, 'origin_id' => $ref]])->current()
            ?: $DB->request(['FROM' => Contract::getTable(), 'WHERE' => ['plugin_customer360_accounts_id' => $acc['id'], 'number' => $number]])->current();
        if ($existing) {
            // a importação não muda a situação nem a ligação com o CRM/GLPI feitas à mão
            $in['contracts_id'] = (int) $existing['contracts_id'];
            $in['crm_conversas_id'] = (int) $existing['crm_conversas_id'];
            $in['renewal_of'] = (int) $existing['renewal_of'];
            $in['notes'] = (string) $existing['notes'];
            if ($existing['status'] !== 'ativo' && $status === 'ativo') {
                $in['status'] = $existing['status'];
            }
        }
        $id = Contract::save($in, (int) ($existing['id'] ?? 0));
        $existing ? $sum['updated']++ : $sum['created']++;
        foreach ($lines as $k => [$ln, $row]) {
            if (($row['sku'] ?? '') === '' && ($row['solution'] ?? '') === '') {
                continue;
            }
            Contract::saveItem($id, [
                'sku' => $row['sku'] ?? '', 'solution' => $row['solution'] ?? '', 'manufacturer' => $row['manufacturer'] ?? '', 'quantity' => $row['quantity'] ?? '1',
                'unit' => $row['unit'] ?? '', 'value' => $row['item_value'] ?? '0', 'date_begin' => $row['date_begin'] ?? '', 'date_end' => $row['date_end'] ?? '',
                'origin_id' => ($row['item_id'] ?? '') !== '' ? $row['item_id'] : ($row['sku'] ?? '') . '#' . $k,
            ], 0, true);
            $sum['items']++;
        }
        self::resolve($source, $ref);
    }

    private static function carteiraRow(array $h, array &$sum): void
    {
        $name = trim((string) ($h['name'] ?? ''));
        if ($name === '') {
            return;
        }
        $cnpj = Account::cnpj($h['cnpj'] ?? '');
        if (($h['cnpj'] ?? '') !== '' && ($cnpj === '' || !Account::cnpjValid($cnpj))) {
            self::exception('carteira', $name, 'CNPJ inválido: ' . $h['cnpj'], $h);
            $sum['exceptions']++;
            return;
        }
        $abc = self::norm($h['abc'] ?? '');
        $class = str_starts_with($abc, 'a') ? 'A' : (str_contains($abc, 'estrat') ? 'B1' : (str_starts_with($abc, 'b') ? 'B2' : (str_starts_with($abc, 'c') ? 'C' : '')));
        $csm = self::userByName($h['csm'] ?? '');
        $commercial = self::userByName($h['commercial'] ?? '');
        $extra = ['segment' => $h['segment'] ?? '', 'abc' => $class, 'manufacturer' => $h['manufacturer'] ?? '', 'users_id_csm' => $csm, 'users_id_commercial' => $commercial];
        $acc = Account::lookup($cnpj, $name);
        if ($acc) {
            // só preenche o que veio no arquivo; não apaga o que já existe
            $merged = array_merge($acc, array_filter($extra, fn ($v) => $v !== '' && $v !== 0));
            $merged['cnpj'] = $acc['cnpj'] ?: $cnpj;
            Account::save($merged, (int) $acc['id']);
            $sum['updated']++;
        } else {
            $accId = Account::save(['name' => $name, 'cnpj' => $cnpj] + $extra + ['status' => 'ativo']);
            $acc = Account::get($accId);
            $sum['created']++;
        }
        // receita + vencimento viram um contrato (só se a conta ainda não tem nenhum)
        $arr = Ui::parseMoney($h['value_annual'] ?? '');
        $end = Ui::parseDate($h['date_end'] ?? '');
        if ($arr > 0 && $end && !countElementsInTable(Contract::getTable(), ['plugin_customer360_accounts_id' => $acc['id']])) {
            Contract::save(['plugin_customer360_accounts_id' => $acc['id'], 'number' => 'CARTEIRA-' . $acc['id'], 'source' => 'manual', 'origin_id' => 'carteira:' . $acc['id'],
                'date_end' => $end, 'value_annual' => $arr, 'value_total' => $arr, 'manufacturer' => $h['manufacturer'] ?? '', 'notes' => 'Criado pela importação da carteira; confira vigência e valores.']);
            $sum['items']++;
        }
        $notes = [];
        foreach (array_keys(Health::DIMENSIONS) as $k) {
            $notes[$k] = (string) ($h['n_' . $k] ?? '');
        }
        if (array_filter($notes, fn ($v) => $v !== '')) {
            Health::save((int) $acc['id'], $notes, in_array(self::norm($h['critical'] ?? ''), ['sim', 's', '1', 'true'], true));
        }
    }

    private static function userByName(string $name): int
    {
        $name = trim($name);
        if ($name === '' || $name[0] === '[') {
            return 0;
        }
        foreach (Ui::users() as $id => $full) {
            if (mb_strtolower($full) === mb_strtolower($name)) {
                return $id;
            }
        }
        return 0;
    }

    // ------------------------------------------------------------------ fila de exceções (consulta)

    public static function exceptions(bool $open = true, int $limit = 100): array
    {
        global $DB;
        return iterator_to_array($DB->request(['FROM' => 'glpi_plugin_customer360_exceptions', 'WHERE' => ['resolved' => $open ? 0 : 1], 'ORDER' => 'id DESC', 'LIMIT' => $limit]), false);
    }

    public static function dismiss(int $id): void
    {
        global $DB;
        $DB->update('glpi_plugin_customer360_exceptions', ['resolved' => 1, 'date_mod' => date('Y-m-d H:i:s')], ['id' => $id]);
    }
}
