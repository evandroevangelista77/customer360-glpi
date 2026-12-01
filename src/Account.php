<?php

namespace GlpiPlugin\Customer360;

use RuntimeException;
use Session;

/**
 * Conta (cliente) do Customer 360: a chave que liga o CRM (CNPJ), os chamados e o CSAT
 * (entidade do GLPI), os contratos e o Health Score. Um grupo econômico reúne várias
 * contas com CNPJs diferentes (campo group_name).
 */
class Account extends Base
{
    /** Direito extra: enxergar valores financeiros. */
    public const FIN = 1024;

    /** Modelo de cobertura (deck "Customer Success na Oakmont"). */
    public const CLASSES = [
        'A'  => ['A · Top account', 'CS + TAM dedicados'],
        'B1' => ['B · Estratégico', 'CS dedicado'],
        'B2' => ['B · Padrão', 'CS compartilhado'],
        'C'  => ['C · Escalável', 'Modelo digital'],
    ];

    public const STATUSES = [
        'ativo'      => ['Ativo', '#22c55e'],
        'onboarding' => ['Em onboarding', '#3b82f6'],
        'inativo'    => ['Inativo', '#64748b'],
    ];

    public static function getTypeName($nb = 0)
    {
        return $nb > 1 ? 'Contas' : 'Conta';
    }

    public static function getIcon()
    {
        return 'ti ti-building-community';
    }

    public static function canFin(): bool
    {
        return (bool) Session::haveRight(self::$rightname, self::FIN);
    }

    public static function url(int $id = 0): string
    {
        return Menu::url('/front/conta.php') . ($id ? '?id=' . $id : '');
    }

    // ------------------------------------------------------------------ CNPJ

    /** Só os 14 dígitos; vazio se não for um CNPJ. */
    public static function cnpj(?string $v): string
    {
        $d = preg_replace('/\D+/', '', (string) $v);
        return strlen($d) === 14 ? $d : '';
    }

    public static function cnpjValid(string $d): bool
    {
        if (!preg_match('/^\d{14}$/', $d) || preg_match('/^(\d)\1{13}$/', $d)) {
            return false;
        }
        foreach ([12, 13] as $n) {
            $sum = 0;
            $pos = $n - 7;
            for ($i = $n; $i >= 1; $i--) {
                $sum += (int) $d[$n - $i] * $pos--;
                if ($pos < 2) {
                    $pos = 9;
                }
            }
            $digit = $sum % 11 < 2 ? 0 : 11 - $sum % 11;
            if ((int) $d[$n] !== $digit) {
                return false;
            }
        }
        return true;
    }

    public static function cnpjMask(?string $d): string
    {
        $d = self::cnpj($d);
        return $d === '' ? '—' : preg_replace('/(\d{2})(\d{3})(\d{3})(\d{4})(\d{2})/', '$1.$2.$3/$4-$5', $d);
    }

    /** Conta pelo CNPJ ou, na falta dele, pelo nome exato. Devolve a linha ou null. */
    public static function lookup(string $cnpj = '', string $name = ''): ?array
    {
        global $DB;
        $cnpj = self::cnpj($cnpj);
        if ($cnpj !== '') {
            $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['cnpj' => $cnpj], 'LIMIT' => 1])->current();
            if ($row) {
                return $row;
            }
        }
        if ($name !== '') {
            $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['name' => $name], 'LIMIT' => 1])->current();
            return $row ?: null;
        }
        return null;
    }

    public static function get(int $id): ?array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::getTable(), 'WHERE' => ['id' => $id]])->current();
        return $row ?: null;
    }

    // ------------------------------------------------------------------ gravação

    /** Valida e grava. Devolve o id da conta. Lança RuntimeException com a mensagem para o usuário. */
    public static function save(array $in, int $id = 0): int
    {
        $name = mb_substr(trim((string) ($in['name'] ?? '')), 0, 255);
        if ($name === '') {
            throw new RuntimeException('Informe o nome do cliente.', 422);
        }
        $raw = trim((string) ($in['cnpj'] ?? ''));
        $cnpj = self::cnpj($raw);
        if ($raw !== '' && ($cnpj === '' || !self::cnpjValid($cnpj))) {
            throw new RuntimeException('CNPJ inválido (confira os 14 dígitos).', 422);
        }
        if ($cnpj !== '') {
            $other = self::lookup($cnpj);
            if ($other && (int) $other['id'] !== $id) {
                throw new RuntimeException('Já existe a conta "' . $other['name'] . '" com este CNPJ.', 422);
            }
        }
        $class = isset(self::CLASSES[$in['abc'] ?? '']) ? $in['abc'] : '';
        $status = isset(self::STATUSES[$in['status'] ?? '']) ? $in['status'] : 'ativo';
        $email = mb_strtolower(trim((string) ($in['contact_email'] ?? '')));
        if ($email !== '' && !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            throw new RuntimeException('E-mail do contato inválido.', 422);
        }
        $f = [
            'name'             => $name,
            'cnpj'             => $cnpj !== '' ? $cnpj : null,
            'group_name'       => mb_substr(trim((string) ($in['group_name'] ?? '')), 0, 255),
            'segment'          => mb_substr(trim((string) ($in['segment'] ?? '')), 0, 100),
            'abc'              => $class,
            'manufacturer'     => mb_substr(trim((string) ($in['manufacturer'] ?? '')), 0, 100),
            'users_id_csm'     => (int) ($in['users_id_csm'] ?? 0),
            'users_id_commercial' => (int) ($in['users_id_commercial'] ?? 0),
            'status'           => $status,
            'customer_entity'  => isset(Ui::entities()[(int) ($in['customer_entity'] ?? 0)]) ? (int) $in['customer_entity'] : 0,
            'contact_name'     => mb_substr(trim((string) ($in['contact_name'] ?? '')), 0, 150),
            'contact_email'    => $email,
            'contact_phone'    => mb_substr(preg_replace('/[^\d+() -]/', '', (string) ($in['contact_phone'] ?? '')), 0, 50),
            'cs_since'         => Ui::parseDate($in['cs_since'] ?? ''),
            'qbr_last'         => Ui::parseDate($in['qbr_last'] ?? ''),
            'qbr_next'         => Ui::parseDate($in['qbr_next'] ?? ''),
            'success_plan'     => mb_substr(trim((string) ($in['success_plan'] ?? '')), 0, 8000),
        ];
        $o = new self();
        if ($id) {
            if (!$o->getFromDB($id)) {
                throw new RuntimeException('Conta não encontrada.', 404);
            }
            $o->update(['id' => $id] + $f);
            return $id;
        }
        $new = (int) $o->add($f);
        if (!$new) {
            throw new RuntimeException('Não foi possível gravar a conta.', 500);
        }
        return $new;
    }

    /** Acha a conta pelo CNPJ/nome ou cria uma básica (usado pelas importações). */
    public static function findOrCreate(string $name, string $cnpj = '', array $extra = []): array
    {
        $row = self::lookup($cnpj, $name);
        if ($row) {
            return [$row, false];
        }
        $id = self::save(['name' => $name, 'cnpj' => $cnpj] + $extra);
        return [self::get($id), true];
    }

    // ------------------------------------------------------------------ números da conta

    /** Receita recorrente anual (ARR) dos contratos vigentes da conta. */
    public static function arr(int $id): float
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => ['SUM' => 'value_annual AS total'], 'FROM' => Contract::getTable(),
            'WHERE'  => ['plugin_customer360_accounts_id' => $id, 'status' => 'ativo'],
        ])->current();
        return (float) ($row['total'] ?? 0);
    }

    /** Próximo vencimento entre os contratos ativos. */
    public static function nextEnd(int $id): ?string
    {
        global $DB;
        $row = $DB->request([
            'SELECT' => ['MIN' => 'date_end AS d'], 'FROM' => Contract::getTable(),
            'WHERE'  => ['plugin_customer360_accounts_id' => $id, 'status' => 'ativo', ['NOT' => ['date_end' => null]]],
        ])->current();
        return $row['d'] ?? null;
    }

    /**
     * Carteira: cada conta com receita anual (contratos ativos), próximo vencimento e Health Score.
     * Cada linha traz: arr, next_end, n_contracts, score, hstatus (verde/amarelo/vermelho/sem) e quadrant (P1..P4).
     */
    public static function portfolio(): array
    {
        global $DB;
        $a = self::getTable();
        $c = Contract::getTable();
        $r = $DB->doQuery("SELECT a.*, h.score, h.status AS hstatus, h.critical, IFNULL(k.arr, 0) AS arr, k.next_end, IFNULL(k.n, 0) AS n_contracts
            FROM `$a` a LEFT JOIN `" . Health::TABLE . "` h ON h.plugin_customer360_accounts_id = a.id
            LEFT JOIN (SELECT plugin_customer360_accounts_id AS acc, SUM(value_annual) AS arr, MIN(date_end) AS next_end, COUNT(*) AS n FROM `$c` WHERE status = 'ativo' GROUP BY plugin_customer360_accounts_id) k
              ON k.acc = a.id
            ORDER BY a.name");
        $rows = [];
        while ($r && ($row = $r->fetch_assoc())) {
            $row['hstatus'] = $row['hstatus'] ?: 'sem';
            $row['arr'] = (float) $row['arr'];
            $row['quadrant'] = Health::quadrant($row['hstatus'], $row['arr']);
            $rows[] = $row;
        }
        return $rows;
    }

    /** Entidade do cliente e as filhas, para consultar chamados e pesquisas. */
    public static function entityIds(array $account): array
    {
        $e = (int) ($account['customer_entity'] ?? 0);
        if ($e <= 0) {
            return [];
        }
        return array_values(array_map('intval', getSonsOf('glpi_entities', $e)));
    }
}
