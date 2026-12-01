<?php

namespace GlpiPlugin\Customer360;

use RuntimeException;

/**
 * Ponte com o plugin Catálogo de SKUs (opcional). Com ele ativo, o SKU do item de contrato vem do cadastro-mestre:
 * o código é conferido (existe? está vendável/renovável?), a descrição e a unidade são preenchidas e o gatilho de renovação do SKU
 * entra na janela do contrato. Sem ele, tudo continua como antes (SKU em texto livre).
 */
class SkuLink
{
    public static function available(): bool
    {
        return class_exists('GlpiPlugin\\Skus\\Api') && \GlpiPlugin\Skus\Api::available();
    }

    /**
     * Normaliza e confere o SKU de um item. $lenient (importação do RM): não bloqueia, só normaliza o que reconhece.
     * Código com a máscara Oakmont que não existe, ou SKU fora de status, bloqueia; código legado sem de-para passa (a menos que "SKU obrigatório" esteja ligado).
     */
    public static function apply(array $in, array $contract, bool $lenient = false): array
    {
        if (!self::available()) {
            return $in;
        }
        $code = strtoupper(trim((string) ($in['sku'] ?? '')));
        if ($code === '') {
            if (!$lenient && Settings::get('sku_strict') === '1') {
                throw new RuntimeException('Informe o SKU do catálogo para o item.', 422);
            }
            return $in;
        }
        $renewal = ($contract['type'] ?? '') === 'renovacao' || !empty($contract['renewal_of']);
        $api = \GlpiPlugin\Skus\Api::class;
        $sku = $api::resolve($code);
        if (!$sku) {
            $mask = \GlpiPlugin\Skus\Sku::isMask($code);
            if (!$lenient && ($mask || Settings::get('sku_strict') === '1')) {
                throw new RuntimeException($mask ? "O SKU $code não existe no catálogo." : "O código $code não está no catálogo nem no de-para (Catálogo de SKUs → Importar).", 422);
            }
            return $in;
        }
        $chk = $api::check($code, $renewal);
        if (!$chk['ok'] && !$lenient) {
            throw new RuntimeException($chk['message'], 422);
        }
        $in['sku'] = $sku['code'];
        foreach (['solution' => 'description', 'manufacturer' => 'manufacturer', 'unit' => 'unit'] as $field => $key) {
            if (trim((string) ($in[$field] ?? '')) === '' && (string) $sku[$key] !== '') {
                $in[$field] = $sku[$key];
            }
        }
        return $in;
    }

    /** SKU válido (do catálogo, direto ou pelo de-para) para este código? Devolve o SKU ou null. */
    public static function resolve(string $code): ?array
    {
        return self::available() && trim($code) !== '' ? \GlpiPlugin\Skus\Api::resolve($code) : null;
    }

    /** Selo de status do SKU na linha do item. */
    public static function badge(string $code): string
    {
        $s = self::resolve($code);
        if (!$s) {
            return self::available() && trim($code) !== '' ? Ui::badge('fora do catálogo', '#f59e0b') : '';
        }
        $st = \GlpiPlugin\Skus\Sku::STATUSES[$s['status']] ?? null;
        return $st ? ' ' . Ui::badge($st[0], $st[1]) : '';
    }

    /** Maior gatilho de renovação (dias) entre os SKUs dos itens do contrato, ou 0. */
    public static function triggerDays(int $contract): int
    {
        if (!self::available()) {
            return 0;
        }
        $max = 0;
        foreach (Contract::items($contract) as $i) {
            $max = max($max, (int) \GlpiPlugin\Skus\Api::renewalDays((string) $i['sku']));
        }
        return $max;
    }

    /** Opções do catálogo para o campo SKU do item (autocompletar). */
    public static function options(): array
    {
        return self::available() ? \GlpiPlugin\Skus\Api::search('', 300, true) : [];
    }

    /** Cobertura dos itens de contratos ativos: quantos têm SKU do catálogo, e a lista dos que não têm. */
    public static function coverage(int $limit = 60): array
    {
        global $DB;
        $out = ['available' => self::available(), 'total' => 0, 'valid' => 0, 'invalid' => []];
        if (!$out['available']) {
            return $out;
        }
        $names = array_column(iterator_to_array($DB->request(['SELECT' => ['id', 'name'], 'FROM' => Account::getTable()]), false), 'name', 'id');
        foreach ($DB->request(['SELECT' => ['i.sku', 'i.solution', 'i.value', 'c.id AS cid', 'c.number', 'c.plugin_customer360_accounts_id AS aid'], 'FROM' => 'glpi_plugin_customer360_items AS i',
            'INNER JOIN' => [Contract::getTable() . ' AS c' => ['ON' => ['i' => 'plugin_customer360_contracts_id', 'c' => 'id']]], 'WHERE' => ['c.status' => 'ativo']]) as $r) {
            $out['total']++;
            if (self::resolve((string) $r['sku'])) {
                $out['valid']++;
            } elseif (count($out['invalid']) < $limit) {
                $out['invalid'][] = $r + ['account' => $names[$r['aid']] ?? '—'];
            }
        }
        return $out;
    }
}
