<?php

namespace GlpiPlugin\Customer360;

use Plugin;

/**
 * Assistente do Customer 360: perguntas e respostas para a Central de Ajuda (gancho ajuda_assist), como assunto próprio.
 *
 *  - Nas telas do Customer 360 o chat abre "fechado" no assunto Customer 360 e TAMBÉM no do CRM, que o alimenta
 *    (venda ganha → conta e contrato; renovação → oportunidade): o que o Customer 360 não souber, o assistente do CRM responde
 *    (oportunidades, funil, leads, clientes fechados com o ciclo financeiro). Chamados, artigos gerais e formulários continuam de fora.
 *  - Na conversa geral do Portal só responde quando a pergunta é claramente do Customer 360 (o CRM responde as dele sozinho).
 *  - Duas fontes: o conhecimento escrito (self::topics(), do manual) e dados ao vivo da carteira (contas, Health Score, contratos,
 *    renovações, churn), sempre com o direito de ler do plugin; valores em R$ só com o direito financeiro (senão •••).
 */
class Assistente
{
    public const KEY = 'customer360';

    public static function registration(): array
    {
        return [
            'key' => self::KEY, 'subject' => self::KEY, 'subject_name' => 'Customer 360', 'includes' => ['crm'],
            'name' => 'Customer 360: contas, contratos, Health Score, renovações e churn (e CRM)', 'icon' => 'ti-target-arrow', 'color' => '#6366f1', 'first' => true,
            'desc' => 'Tira dúvidas sobre o Customer 360 e consulta, com as suas permissões, contas, Health Score, contratos, renovações e churn. Nas telas do Customer 360 o assistente '
                . 'também responde tudo do CRM (oportunidades, funil, leads e clientes fechados com o ciclo financeiro), mas não sabe de chamados.',
            'answer' => fn (string $q, bool $strict = false): ?array => self::answer($q, $strict),
            'claims' => fn (string $q): bool => self::claims($q),
            'examples' => fn (): array => self::examples(),
            'snapshot' => fn (): ?array => self::snapshot(),
            'pulse' => fn (): string => self::pulse(),
        ];
    }

    private static function head(string $text, int $lines): string
    {
        return implode("\n", array_slice(explode("\n", trim($text)), 0, $lines));
    }

    /** O que está acontecendo agora: carteira, renovações em aberto e contas em risco (e, se houver CRM, o funil). */
    public static function snapshot(): ?array
    {
        if (!Account::canView()) {
            return null;
        }
        [$t1, $a1] = self::portfolio();
        [$t2] = self::renewals('');
        [$t3] = self::atRisk();
        $text = $t1 . "\n\n" . self::head($t2, 7) . "\n\n" . self::head($t3, 7);
        $actions = $a1;
        if (self::crmReady() && ($c = \GlpiPlugin\Crm\Assistente::pulse()) !== '') {
            $text .= "\n\nNo CRM: " . $c . '.';
        }
        return [$text, $actions, []];
    }

    public static function pulse(): string
    {
        if (!Account::canView()) {
            return '';
        }
        $rows = array_values(array_filter(Account::portfolio(), fn ($a) => $a['status'] !== 'inativo'));
        $red = count(array_filter($rows, fn ($a) => $a['hstatus'] === 'vermelho'));
        return count($rows) . ' conta(s) ativa(s) · ARR ' . self::money(array_sum(array_column($rows, 'arr'))) . ' · ' . $red . ' no vermelho · ' . count(Renewal::openList()) . ' renovação(ões) em aberto';
    }

    // ------------------------------------------------------------------ texto

    public static function fold(string $s): string
    {
        return strtr(mb_strtolower(trim($s)), ['á' => 'a', 'à' => 'a', 'â' => 'a', 'ã' => 'a', 'é' => 'e', 'ê' => 'e', 'í' => 'i', 'ó' => 'o', 'ô' => 'o', 'õ' => 'o', 'ú' => 'u', 'ü' => 'u', 'ç' => 'c']);
    }

    private const STOP = ['a', 'o', 'as', 'os', 'um', 'uma', 'uns', 'umas', 'de', 'do', 'da', 'dos', 'das', 'para', 'pra', 'pro', 'por', 'no', 'na', 'nos', 'nas', 'meu', 'minha', 'meus', 'minhas',
        'e', 'ou', 'esse', 'essa', 'este', 'esta', 'esses', 'essas', 'ao', 'aos', 'pelo', 'pela', 'em', 'eu', 'me', 'se', 'que', 'com', 'sem', 'ja', 'so', 'mais', 'muito', 'tem', 'ter', 'sao', 'ser', 'foi', 'vai', 'estao'];

    private static function stems(string $s): array
    {
        $out = [];
        foreach (preg_split('/[^a-z0-9]+/', self::fold($s)) ?: [] as $w) {
            if ($w === '' || in_array($w, self::STOP, true)) {
                continue;
            }
            $out[] = strlen($w) > 5 ? substr($w, 0, 5) : (strlen($w) === 5 && str_ends_with($w, 's') ? substr($w, 0, 4) : $w);
        }
        return array_values(array_unique($out));
    }

    private const TICKET_RE = '/\b(chamad\w*|tickets?|incidentes?)\b/';
    /** Termos do Customer 360: pergunta com eles é do assunto. */
    private const ANCHOR_RE = '/\b(customer ?360|health ?score|healthscore|churn|win-?back|downsell|renovac\w*|renovou|renovar|arr|atr|grr|nrr|mrr|csm|csat|nps|laer|qbr|ebr|conta 360|carteira|prioridade p[1-4]|contratos?|clientes? em risco|plano de sucesso|customer success)\b/';

    public static function claims(string $q): bool
    {
        $f = self::fold($q);
        // chamado é de outro assunto, sempre
        if (preg_match(self::TICKET_RE, $f)) {
            return false;
        }
        // termos do assunto ou uma pergunta que a base escrita responde com segurança (usado para avisar nas telas de outros assuntos)
        return self::anchored($q) || self::topicAnswer($q, $f, false, false) !== null;
    }

    /** Só os termos que são do assunto (gate da conversa geral do Portal: nunca responde pergunta de outro lugar). */
    public static function anchored(string $q): bool
    {
        $f = self::fold($q);
        return !preg_match(self::TICKET_RE, $f) && (bool) preg_match(self::ANCHOR_RE, $f);
    }

    // ------------------------------------------------------------------ resposta

    private static function crmReady(): bool
    {
        if (!Plugin::isPluginActive('crm') || !class_exists(\GlpiPlugin\Crm\Assistente::class) || !\GlpiPlugin\Crm\Conversa::canView()) {
            return false;
        }
        // respeita a escolha do administrador em Central de Ajuda → "O assistente conversa com"
        return !class_exists(\GlpiPlugin\Ajuda\Integrations::class) || \GlpiPlugin\Ajuda\Integrations::enabled('crm');
    }

    /**
     * @return array{0:string,1:array,2?:array}|null texto, ações e atalhos; null = não é com o Customer 360 (nem, nas telas, com o CRM)
     */
    public static function answer(string $q, bool $strict = false): ?array
    {
        if (!Account::canView()) {
            return $strict ? ['Seu perfil não tem o direito Customer 360, por isso não consigo consultar nem explicar o plugin para você. Peça ao administrador para liberar em Administração → Perfis → aba Customer 360.', []] : null;
        }
        $f = self::fold($q);
        $hasTicket = (bool) preg_match(self::TICKET_RE, $f);
        if ($strict) {
            // pergunta de chamado nunca é respondida aqui: o núcleo avisa que é outro assunto
            if ($hasTicket) {
                return null;
            }
        } elseif (!self::anchored($q)) {
            return null;
        }
        // "como aprendo a usar o Customer 360?": a trilha de aprendizado (artigos da base)
        if (class_exists(\GlpiPlugin\Ajuda\Training::class) && \GlpiPlugin\Ajuda\Training::isLearn($q) && ($strict || preg_match('/customer ?360/', $f))) {
            return \GlpiPlugin\Ajuda\Training::learn('customer360');
        }
        if (preg_match('/^(oi|ola|bom dia|boa tarde|boa noite|ajuda|help|menu|o que voce (sabe|faz|responde)|o que posso perguntar|no que voce (ajuda|pode ajudar)|com o que voce ajuda)\W*$/', $f)) {
            return self::help();
        }
        // 1) o que é do Customer 360 (consulta ao vivo ou conhecimento escrito, sem adivinhar)
        try {
            if (($d = self::dynamic($q, $f))) {
                return $d;
            }
        } catch (\Throwable $e) {
            \Toolbox::logInFile('customer360', 'Assistente (dados) falhou: ' . $e->getMessage() . "\n");
        }
        if (($t = self::topicAnswer($q, $f, $strict, false))) {
            return $t;
        }
        if (!$strict) {
            return null;
        }
        // 2) nas telas do Customer 360 o assunto CRM também vale (resposta exata)
        $crm = self::crmReady();
        if ($crm && ($r = \GlpiPlugin\Crm\Assistente::answer($q, true, false))) {
            return $r;
        }
        // 3) sem acerto exato: o parecido do Customer 360 (se cobrir bem a pergunta), senão o do CRM, senão o parecido do Customer 360
        $own = self::lenient(self::stems($q));
        if ($own && $own[2] >= 0.8) {
            return self::lenientAnswer($own);
        }
        if ($crm && ($r = \GlpiPlugin\Crm\Assistente::answer($q, true, true))) {
            return $r;
        }
        return $own ? self::lenientAnswer($own) : null;
    }

    private static function help(): array
    {
        $crm = self::crmReady() ? "\nO assunto CRM também vale aqui: oportunidades, funil, leads e clientes fechados com o ciclo financeiro." : '';
        $text = "Eu respondo sobre o Customer 360 (contas, contratos, Health Score, renovações, churn e painel) e posso consultar a carteira, com as suas permissões." . $crm
            . "\n\nAlguns exemplos:\n• \"Como está a carteira?\"\n• \"Como está a conta <cliente>?\"\n• \"Quais renovações vencem nos próximos dias?\"\n• \"Quais contas estão em possível churn?\"\n• \"Como é calculado o Health Score?\"";
        return [$text, [], self::chips(array_keys(self::topics()), 6)];
    }

    // ------------------------------------------------------------------ conhecimento (do manual)

    public const GROUPS = [
        'visao' => ['O Customer 360 em geral', 'ti-info-circle'], 'acesso' => ['Acesso e permissões', 'ti-lock'], 'painel' => ['Painel executivo', 'ti-chart-donut-3'],
        'contas' => ['Contas', 'ti-building-community'], 'health' => ['Health Score', 'ti-heartbeat'], 'contratos' => ['Contratos e itens', 'ti-file-text'],
        'renov' => ['Renovações', 'ti-refresh'], 'churn' => ['Churn', 'ti-door-exit'], 'integ' => ['Ligações com outros plugins', 'ti-plug-connected'],
        'config' => ['Configuração e importação', 'ti-settings'], 'erros' => ['Quando algo não funciona', 'ti-alert-triangle'],
    ];

    /** chave => [grupo, pergunta (título), palavras-chave, texto, botões [rótulo, ícone, caminho]] */
    public static function topics(): array
    {
        $T = [];
        $add = function (string $key, string $group, string $title, array $kw, string $text, array $btn = []) use (&$T): void {
            $T[$key] = [$group, $title, $kw, $text, $btn];
        };
        $painel = ['Abrir o painel', 'ti-chart-donut-3', '/front/painel.php'];
        $contas = ['Abrir as contas', 'ti-building-community', '/front/contas.php'];
        $contratos = ['Abrir os contratos', 'ti-file-text', '/front/contratos.php'];
        $renov = ['Abrir as renovações', 'ti-refresh', '/front/renovacoes.php'];
        $churn = ['Abrir o churn', 'ti-door-exit', '/front/churn.php'];
        $cfg = ['Abrir as configurações', 'ti-settings', '/front/config.php'];
        $imp = ['Importar', 'ti-file-import', '/front/importar.php'];

        // ---- visão geral
        $add('oque_e', 'visao', 'O que é o Customer 360 e para que serve?', ['o que e customer 360', 'para que serve customer 360', 'o que faz customer 360', 'sobre customer 360', 'funcionalidades customer 360', 'customer success plugin', 'resumo customer 360'],
            "O Customer 360 dá ao time de Customer Success e ao Comercial uma visão única do cliente: quem é a conta, quais contratos ela tem, quanto isso representa de receita recorrente, como está a saúde da relação (chamados, SLA e satisfação) e o que precisa ser renovado.\nEntrega: contas com CNPJ validado, contratos com itens/SKU e histórico, Health Score com seis notas, priorização P1 a P4, pipeline de renovações (D-90, D-60, D-30), churn, painel executivo com gaveta lateral e relatório executivo em PDF.\nEle liga o que já existe (CRM, RM, Satisfação e chamados do GLPI) sem guardar uma segunda cópia do cliente.", [$painel]);
        $add('fluxo', 'visao', 'Qual é o fluxo do cliente, da venda à renovação?', ['fluxo do customer 360', 'da venda a renovacao', 'passo a passo do customer 360', 'como funciona customer 360', 'fluxo de ponta a ponta', 'laer'],
            "1. A venda é ganha no CRM (que exige CNPJ válido e os dados do contrato).\n2. Em Contas, a venda aparece em \"Vendas ganhas no CRM sem contrato\": Criar conta e contrato.\n3. Complete o contrato (vigência, aviso prévio, itens/SKU).\n4. Avalie o Health Score (Entrega e SLA e Satisfação vêm automáticas).\n5. Acompanhe o painel e a matriz de prioridade.\n6. A rotina diária abre a renovação 180 dias antes do vencimento e avança D-90 Mapear, D-60 Propor e D-30 Fechar, avisando o responsável.\n7. Renovou cria o novo contrato; Perdeu registra o motivo (e vira churn).\n8. O PDF executivo resume a carteira.\nO framework é o LAER: Land, Adopt, Expand, Renew.", [$painel]);
        $add('glossario', 'visao', 'O que significam ARR, ATR, GRR, NRR, CSAT e NPS?', ['o que e arr', 'o que e atr', 'o que e grr', 'o que e nrr', 'significado arr atr', 'glossario customer 360', 'o que e csat', 'o que e nps', 'o que e mrr', 'o que e csm'],
            "• ARR / MRR: receita recorrente anual / mensal (ARR ÷ 12) dos contratos ativos.\n• ATR: valor disponível para renovar, ou seja, o ARR dos contratos ativos que vencem na janela (90 dias por padrão).\n• GRR: retenção da receita = (receita inicial − cancelamentos − reduções) ÷ receita inicial; não conta expansão.\n• NRR: valor renovado ÷ ATR, já com expansão e contração.\n• CSAT / NPS: satisfação (nota de 1 a 5) e Net Promoter Score (% promotores − % detratores).\n• CSM: Customer Success Manager, dono do relacionamento depois da venda.\n• SKU: código do produto/serviço vendido.");

        // ---- acesso
        $add('permissoes', 'acesso', 'Quais são as permissões do Customer 360?', ['permissoes customer 360', 'direitos do customer 360', 'quem pode customer 360', 'aba customer 360 no perfil', 'acesso ao customer 360', 'nao vejo menu customer 360', 'liberar customer 360', 'quem deve ter permissao'],
            "O plugin cria o direito Customer 360, na aba de mesmo nome em Administração → Perfis:\n• Ler: ver menu, painel, contas, contratos e renovações.\n• Criar: cadastrar contas e contratos e criar conta/contrato a partir de uma venda do CRM.\n• Atualizar: editar contas, avaliar o Health Score, itens, renovações, importar arquivos e abrir as Configurações.\n• Ver valores financeiros: enxergar receita, ARR, ATR e valores de contrato e baixar o PDF.\nNa instalação, administradores recebem tudo e os demais perfis centrais só Ler. Sugestões: CSM (Ler, Criar, Atualizar, financeiro), executivo comercial (Ler e financeiro), SalesOps (tudo), Delivery/NOC (só Ler), diretoria (Ler e financeiro).");
        $add('valores_ocultos', 'acesso', 'Por que os valores aparecem como •••?', ['valores aparecem pontinhos', 'valores ocultos', 'nao vejo valores', 'nao vejo arr', 'nao vejo receita', 'ver valores financeiros', 'botao do relatorio sumiu', 'sem direito financeiro'],
            "Porque o seu perfil não tem o direito \"Ver valores financeiros\". Sem ele, receita, ARR, ATR e valores de contrato aparecem como ••• e o botão do relatório executivo em PDF some. O administrador libera em Administração → Perfis → aba Customer 360.");

        // ---- painel
        $add('painel_o_que', 'painel', 'O que mostra o painel executivo?', ['painel executivo', 'painel do customer 360', 'cartoes do painel', 'indicadores do painel', 'o que mostra painel', 'dashboard customer 360'],
            "Responde, numa tela só, \"como está a carteira, quanto está para renovar e onde agir primeiro\": cartões (contas ativas, ARR, implantação, ATR em 90 dias, ATR em risco, receita no vermelho, GRR/NRR, taxa de renovação, churn de receita, em possível churn, churn de clientes e CSAT da carteira), matriz de priorização, carteira por Health Score e por classe, churn e próximas renovações. Clique em qualquer cartão para abrir a gaveta lateral com a lista por trás do número.", [$painel]);
        $add('matriz', 'painel', 'O que são os quadrantes P1, P2, P3 e P4?', ['quadrantes p1 p2', 'matriz de priorizacao', 'prioridade p1', 'impacto e risco', 'priorizar contas', 'matriz impacto risco', 'o que e p1'],
            "A matriz combina impacto financeiro (ARR igual ou acima de R$ 300 mil, ajustável) com risco (Health Score Amarelo ou Vermelho). Só contas já avaliadas entram:\n• P1 alto impacto, alto risco: ação imediata para proteger a receita (1º foco).\n• P2 alto impacto, baixo risco: expandir e desenvolver oportunidades.\n• P3 baixo impacto, alto risco: monitorar e entender as causas.\n• P4 baixo impacto, baixo risco: automatizar e atender com eficiência.", [$painel]);
        $add('relatorio_pdf', 'painel', 'Como gero o relatório executivo em PDF?', ['relatorio executivo pdf', 'gerar relatorio', 'pdf da carteira', 'baixar relatorio', 'relatorio do customer 360', 'relatorio para diretoria'],
            "No painel, botão Relatório executivo (PDF), visível só para quem tem o direito de ver valores financeiros. Sai um PDF A4 com capa, oito seções (inclui Churn) e o logotipo da OAK em todas as páginas.", [$painel]);

        // ---- contas
        $add('conta_lista', 'contas', 'Como leio a lista de contas?', ['lista de contas', 'tabela de contas', 'filtrar contas', 'colunas das contas', 'estrelas de prioridade', 'tela de contas', 'buscar conta'],
            "Customer 360 → Contas é a Tabela principal agrupada por Health Score, com responsável (CSM), classe ABC, score, próximo vencimento, ARR e prioridade em estrelas (P1 = 5, P3 = 4, P2 = 3, P4 = 2). Filtros: busca (nome, CNPJ ou grupo), classe, Health Score, CSM e grupo econômico, com páginas de 50. Clique na linha para a gaveta com o resumo e no nome para a conta 360°.", [$contas]);
        $add('conta_nova', 'contas', 'Como cadastro uma conta?', ['cadastrar conta', 'nova conta', 'criar conta', 'campos da conta', 'dados da conta', 'registrar cliente customer 360'],
            "Contas → Nova conta (direito Criar). Obrigatório: o nome. O CNPJ (14 dígitos, validado) é a chave com o CRM e o RM. Informe também grupo econômico, segmento, classe ABC, situação (Ativo, Em onboarding ou Inativo), CSM e executivo comercial (recebem os avisos), a Entidade do GLPI (traz chamados e CSAT), contato (usado na oportunidade de renovação), cadência de QBR e o plano de sucesso.", [$contas]);
        $add('conta_entidade', 'contas', 'Como ligo a conta à entidade do GLPI?', ['ligar conta a entidade', 'entidade do glpi na conta', 'conta sem entidade', 'ligar entidade do cliente'],
            "Na ficha da conta, campo Entidade do GLPI (chamados e CSAT). É ele que traz o CSAT e o SLA automáticos para o Health Score; a entidade e as suas filhas entram na conta. Sem a entidade ligada, as notas de Satisfação e Entrega e SLA ficam sem valor automático.");
        $add('conta_classe', 'contas', 'O que é a classe ABC da conta?', ['classe abc', 'classe da conta', 'cobertura da conta', 'top account', 'modelo de cobertura'],
            "A classe define a cobertura: A (Top account) tem CS e TAM dedicados; B Estratégico, CS dedicado; B Padrão, CS compartilhado; C Escalável, modelo digital.");
        $add('vendas_sem_contrato', 'contas', 'Como uma venda ganha no CRM vira conta e contrato?', ['vendas ganhas sem contrato', 'criar conta e contrato', 'venda do crm vira contrato', 'importar venda ganha', 'venda ganha crm', 'contrato a partir do crm'],
            "Em Contas, quando o CRM está ativo, o cartão \"Vendas ganhas no CRM sem contrato\" lista as vendas com empresa, CNPJ, valor e data. Clique em Criar conta e contrato (direito Criar): o plugin acha a conta pelo CNPJ (ou nome) ou cria, e cria o contrato com o valor da venda e, se o CRM já tiver, a vigência e o aviso prévio. Você vai direto à ficha do contrato, com um aviso do que falta completar. Uma venda só vira contrato uma vez, e oportunidades de renovação criadas pelo Customer 360 não aparecem na lista.", [$contas]);
        $add('plano_acao', 'contas', 'Como registro o plano de ação do CSM?', ['plano de acao', 'plano de sucesso', 'acoes do csm', 'registrar qbr', 'check in mitigacao', 'joint action plan'],
            "Na conta 360°, bloco Plano de ação: preencha a linha de baixo com o tipo (Ação, QBR, EBR, Check-in ou Mitigação de risco), responsável e prazo e clique em \"+\". O botão verde conclui e o vermelho exclui; ações atrasadas ficam em vermelho. O Plano de sucesso (texto) é cobrado pela rotina quando uma renovação a 90 dias não tem plano.");

        // ---- health score
        $add('health_o_que', 'health', 'O que é o Health Score e como é calculado?', ['health score', 'como calcula health score', 'calculo do health score', 'score da conta', 'seis dimensoes', 'pesos do health score', 'verde amarelo vermelho', 'nota de saude'],
            "Seis dimensões avaliadas de 1 a 5, com pesos: Entrega e SLA 25% (automática), Adoção e aderência 20%, Relacionamento executivo 20%, Satisfação 15% (automática), Saúde financeira e comercial 10% e Risco de renovação 10%.\nScore = (média ponderada − 1) ÷ 4 × 100. Verde: 70 ou mais; Amarelo: 50 ou mais; Vermelho: abaixo de 50, ou \"Alerta crítico\" marcado. Exemplo: notas 4, 3, 2, 3, 4, 2 dão 51, Amarelo. Os pesos e as faixas são ajustáveis nas Configurações.");
        $add('health_auto', 'health', 'De onde vêm as notas automáticas do Health Score?', ['notas automaticas', 'nota de entrega e sla', 'nota de satisfacao', 'sla automatico', 'csat automatico', 'nota automatica health', 'regra da nota de sla'],
            "• Entrega e SLA: chamados da entidade do GLPI nos últimos 90 dias. Resolvidos no prazo: 95% ou mais = 5; 85% = 4; 70% = 3; 50% = 2; abaixo = 1. Três ou mais chamados vencidos ainda abertos tiram 1 ponto. Exige ao menos 3 chamados com SLA.\n• Satisfação: CSAT médio do plugin Satisfação nos últimos 180 dias (uma casa decimal); exige ao menos 3 respostas.\nA nota digitada pelo CSM sempre vence a automática; deixe em branco para voltar à automática.");
        $add('health_avaliar', 'health', 'Como avalio uma conta e quando o score recalcula?', ['avaliar conta', 'avaliar health score', 'salvar avaliacao', 'recalcular notas', 'quando recalcula', 'historico do score', 'alerta critico', 'preencher notas'],
            "Na conta 360°, preencha as notas das dimensões e clique em Salvar avaliação (marque Alerta crítico para forçar Vermelho). O score recalcula ao salvar, em Recalcular notas automáticas agora e todos os dias na rotina automática (se ligada nas Configurações). Cada mudança de score ou status vai para o histórico, e a passagem para Vermelho avisa o CSM e o comercial.");
        $add('health_sem_avaliacao', 'health', 'Por que a conta está "Sem avaliação"?', ['sem avaliacao', 'conta sem score', 'conta sem health score', 'score nao aparece', 'falta nota', 'fora da matriz'],
            "O Health Score precisa das seis notas. Enquanto faltar alguma, a conta fica Sem avaliação, sem score e fora da matriz de prioridade. Ligue a conta a uma entidade do GLPI (para as notas automáticas) e preencha as demais dimensões na conta 360°.");

        // ---- contratos
        $add('contrato_lista', 'contratos', 'Como leio a lista de contratos?', ['lista de contratos', 'tabela de contratos', 'filtrar contratos', 'contratos por mes', 'situacao do contrato', 'tela de contratos', 'colunas do contrato'],
            "Customer 360 → Contratos agrupa pelo mês do término (Meses anteriores em vermelho, Este mês, Próximo mês… e Sem prazo). A situação é colorida: Vigente, Vence em N d (dentro da janela), Vencido, Sem vigência, Renovado, Encerrado ou Cancelado. Há a etapa da renovação, a linha do tempo da vigência, o ARR e a saúde da conta em estrelas. Filtros: busca, situação (padrão Ativo), vence em e origem (Manual, RM, CRM).", [$contratos]);
        $add('contrato_novo', 'contratos', 'Como cadastro um novo contrato?', ['cadastrar contrato', 'novo contrato', 'criar contrato', 'campos do contrato', 'vigencia do contrato', 'aviso previo contrato', 'receita anual contrato'],
            "Contratos → Novo contrato (ou Novo contrato dentro da conta, que já traz a conta). Obrigatórios: conta e número. Informe tipo (Novo, Renovação, Aditivo), situação, fabricante, periodicidade, início e término da vigência (o término alimenta a janela de renovação e os avisos; não pode ser antes do início), aviso prévio em dias, receita anual recorrente e valor total. Receita só edita quem tem o direito financeiro.", [$contratos]);
        $add('contrato_itens', 'contratos', 'Como cadastro os itens (SKU) do contrato?', ['itens do contrato', 'adicionar item', 'sku do contrato', 'itens sku', 'catalogo de skus contrato', 'soma dos itens', 'valor dos itens', 'cadastrar itens contrato', 'cadastrar item sku contrato'],
            "Na ficha do contrato, use o formulário de baixo: SKU, solução, fabricante, quantidade, unidade, valor e vigência; a lixeira remove. O cabeçalho mostra a soma dos itens e avisa quando ela difere do valor do contrato (regra \"sem duplicar receita\"). Com o plugin Catálogo de SKUs, o SKU sugere os códigos do catálogo, confere o status e preenche descrição, fabricante e unidade.");
        $add('contrato_nativo', 'contratos', 'Como crio o contrato nativo do GLPI?', ['contrato nativo do glpi', 'criar contrato no glpi', 'ligar contrato nativo', 'abrir contrato do glpi', 'contrato nativo'],
            "Na ficha do contrato, botão Criar contrato no GLPI e ligar (direito Atualizar): cria o contrato nativo na entidade do cliente (nome, número, início, duração em meses e aviso prévio) e liga ao cabeçalho. Depois aparece Abrir contrato do GLPI. O nativo dá a ligação com chamados, documentos e outros recursos do GLPI.");
        $add('contrato_vigencia', 'contratos', 'O contrato veio do CRM sem vigência: o que falta?', ['contrato sem vigencia', 'faixa laranja contrato', 'contrato criado do crm', 'falta completar contrato', 'sem termino de vigencia', 'contrato sem termino'],
            "Quando o contrato nasce de uma venda ganha, o plugin preenche o que o CRM sabe (valor, tipo e, desde o CRM 0.8.0, início, duração e aviso prévio). O que faltar aparece numa faixa laranja no topo da ficha e o cursor já fica no campo de término. Complete e clique em Salvar contrato.");
        $add('contrato_cancelar', 'contratos', 'Como cancelo um contrato ou registro uma redução?', ['cancelar contrato', 'registrar reducao', 'reduzir contrato', 'downsell contrato', 'contrato encerrado', 'cliente reduziu'],
            "Na ficha de um contrato ativo: Cancelar contrato (data + motivo) e Registrar redução (novo valor anual + motivo). Os dois alimentam o controle de Churn.");
        $add('contrato_historico', 'contratos', 'Onde vejo o histórico de alterações do contrato?', ['historico do contrato', 'auditoria do contrato', 'quem alterou contrato', 'trilha de auditoria', 'alteracoes do contrato'],
            "No fim da ficha do contrato: toda criação e alteração de valor, vigência ou situação fica registrada com data, usuário e o antes/depois.");

        // ---- renovações
        $add('renov_cadencia', 'renov', 'Como funciona a cadência de renovação D-90, D-60 e D-30?', ['cadencia de renovacao', 'd-90 d-60 d-30', 'renovacao d90', 'mapear propor fechar', 'etapas da renovacao', 'como funciona renovacao', 'quando abre a renovacao', 'renovacao abre sozinha'],
            "A rotina diária abre a renovação quando faltam até 180 dias para o vencimento (ajustável) e avança a etapa sozinha, sem voltar: mais de 60 dias = D-90 Mapear (ATR, saúde e decisores); 31 a 60 = D-60 Propor (revisão do valor entregue e proposta com o Comercial); até 30 = D-30 Fechar (negociação, cotação e renovação antes do vencimento). Você também pode trocar a etapa no seletor da linha. O responsável padrão é o executivo comercial da conta (ou o CSM).", [$renov]);
        $add('renov_renovou', 'renov', 'Como marco uma renovação como renovada?', ['botao renovou', 'renovei o contrato', 'marcar renovada', 'renovacao concluida', 'valor renovado', 'renovou contrato', 'fechar renovacao'],
            "Na linha da renovação, clique em Renovou e informe o valor anual renovado (já vem o ATR). Ao confirmar: o contrato antigo vira Renovado, nasce o novo contrato (vigência seguinte, mesma duração, ligado ao original) e você é levado a ele para conferir e salvar. Quando o CRM marca a oportunidade de renovação como ganha, o plugin avisa o responsável: então clique em Renovou.", [$renov]);
        $add('renov_perdeu', 'renov', 'Como registro que o cliente não renovou?', ['botao perdeu', 'cliente nao renovou', 'renovacao perdida', 'registrar perda', 'motivo da perda renovacao', 'perdeu renovacao'],
            "Na linha da renovação, clique em Perdeu e escolha o motivo padronizado (obrigatório) e uma observação. O contrato vira Encerrado, a perda entra no GRR e vira evento na tela Churn.", [$renov, $churn]);
        $add('renov_crm', 'renov', 'Como crio a oportunidade de renovação no CRM?', ['criar no crm', 'oportunidade de renovacao', 'renovacao no crm', 'renovacao no funil', 'oportunidade de renovacao crm', 'contato obrigatorio renovacao'],
            "Em Renovações, botão Criar no CRM cria a oportunidade de renovação no funil (empresa, CNPJ, contato, ATR como valor e responsável). Exige e-mail ou telefone do contato na conta. Depois aparece o número da oportunidade e, quando ela é ganha no CRM, o selo \"ganha\".", [$renov]);
        $add('renov_taxas', 'renov', 'Como são calculados GRR, NRR e a taxa de renovação?', ['calculo do grr', 'calculo do nrr', 'taxa de renovacao', 'como calcula grr', 'como calcula nrr', 'formula grr', 'retencao de receita'],
            "Sobre as renovações fechadas nos últimos 12 meses: GRR = Σ mín(ATR; valor renovado) ÷ Σ ATR (expansão não conta e uma perda conta como zero retido); NRR = Σ valor renovado ÷ Σ ATR (com expansão e contração); taxa de renovação = renovadas ÷ (renovadas + perdidas). Com poucos dados os cartões mostram \"—\": eles só existem depois da primeira renovação fechada.");

        // ---- churn
        $add('churn_o_que', 'churn', 'O que mostra a tela de Churn?', ['tela de churn', 'o que e churn', 'churn de receita', 'churn de clientes', 'indicadores de churn', 'receita perdida', 'reducoes downsell'],
            "Mede e governa a perda de receita e de clientes: perdas na renovação, cancelamentos, reduções (downsell), contas perdidas e recuperadas (win-back), sempre com motivo padronizado. Cartões: Em possível churn, Churn de receita = (receita perdida + reduções) ÷ ARR no início do período, Receita perdida, Reduções, Churn de clientes = contas perdidas ÷ contas ativas no início, Contas perdidas e Win-back. O período vai de 90 dias a 24 meses (padrão 12 meses).", [$churn]);
        $add('churn_possivel', 'churn', 'O que é "possível churn" e como é calculado?', ['possivel churn', 'clientes em risco', 'sinais de churn', 'nivel de risco churn', 'quais sinais de churn', 'risco alto medio baixo', 'em risco de churn'],
            "São contas ativas com sinais de risco agora. Pesos: Health Score Vermelho 3; contrato vencido e ainda ativo 3; CSAT abaixo do limite 2; chamados vencidos (SLA) 2; renovação próxima com conta amarela/vermelha 2; renovação sem plano de sucesso 1. Nível pela soma: Alto (5 ou mais), Médio (3 a 4) e Baixo. A lista vem por pontos e, em empate, pelo maior ARR. Pergunte \"quais contas estão em possível churn?\" que eu listo.", [$churn]);
        $add('churn_motivos', 'churn', 'Quais são os motivos de churn e como registro?', ['motivos de churn', 'registrar churn', 'motivo padronizado', 'como registrar perda', 'cancelamento reducao registrar', 'motivos padronizados'],
            "Motivos padronizados: preço, concorrente, orçamento/verba, mudança de decisor, insatisfação com o serviço, produto não atende, fim do projeto, fusão/aquisição, inadimplência e outro. Registro: perda na renovação em Renovações → Perdeu; cancelamento e redução na ficha do contrato (Cancelar contrato e Registrar redução).", [$churn]);
        $add('winback', 'churn', 'O que é win-back?', ['win back', 'winback', 'cliente voltou', 'conta recuperada', 'recuperar cliente perdido'],
            "Win-back é uma conta perdida que voltou com um novo contrato ativo. O plugin detecta sozinho quando uma conta que tinha perda ou cancelamento ganha um novo contrato e conta no cartão Win-back da tela Churn.", [$churn]);

        // ---- ligações
        $add('integ_crm', 'integ', 'Como o Customer 360 se liga ao CRM?', ['customer 360 e crm', 'integracao com crm', 'crm e customer 360', 'cnpj liga conta crm', 'crm cria contrato', 'oportunidades da conta no crm', 'ligacao com o crm'],
            "A chave é o CNPJ (ou o nome da empresa). CRM → Customer 360: venda ganha vira conta e contrato (Criar conta e contrato). Customer 360 → CRM: a renovação vira oportunidade no funil (Criar no CRM), e o plugin percebe quando ela é ganha. Na conta 360° o cartão Oportunidades no CRM lista as oportunidades do mesmo CNPJ. Desde o CRM 0.8.0, o fechamento exige CNPJ válido e os dados do contrato. E aqui dentro eu também respondo tudo do CRM: pergunte, por exemplo, \"quais clientes fecharam?\".");
        $add('integ_csat', 'integ', 'De onde vêm o CSAT, o NPS e o SLA?', ['de onde vem csat', 'plugin satisfacao', 'csat e nps', 'sla da conta', 'chamados da entidade', 'pesquisa de satisfacao', 'atendimento da conta'],
            "Do plugin Satisfação (CSAT 1 a 5, NPS 0 a 10 e comentários, por entidade do GLPI, nos últimos 180 dias) e dos chamados do GLPI da entidade (resolvidos no prazo, abertos e vencidos, nos últimos 90 dias). Aparecem na conta 360° quando ela tem entidade ligada e alimentam as notas automáticas do Health Score e o aviso de CSAT baixo.");
        $add('integ_avisos', 'integ', 'Quais avisos o Customer 360 envia?', ['avisos do customer 360', 'plugin avisos', 'vencimento aviso', 'aviso de conta vermelha', 'aviso csat baixo', 'avisos no teams', 'quem recebe avisos'],
            "Pelo plugin Avisos (sino, pop-up e Teams), com origem Customer 360: vencimentos (180, 120, 90, 60 e 30 dias), aviso prévio, contrato vencido, renovação sem plano, renovação ganha, concluída ou perdida, conta que ficou no vermelho e CSAT baixo. Recebem o CSM, o executivo comercial e o responsável da renovação.");
        $add('integ_ciclo', 'integ', 'O Customer 360 conversa com o Ciclo Financeiro?', ['customer 360 e ciclo financeiro', 'ciclo financeiro customer 360', 'ciclo ao ganhar venda', 'ligacao com ciclo'],
            "Só indiretamente: ao ganhar a venda, o CRM abre o ciclo financeiro sozinho, e a mesma venda aparece no Customer 360 para virar conta e contrato. Para saber do ciclo de um cliente, pergunte \"como está o ciclo da <cliente>?\" (resposta do CRM).");

        // ---- configuração e importação
        $add('config_telas', 'config', 'O que posso ajustar nas Configurações?', ['configuracoes do customer 360', 'pesos do health score', 'janela de renovacao', 'marcos de aviso', 'limite de csat', 'rotina diaria', 'executar rotina', 'ajustar customer 360'],
            "Com o direito Atualizar: pesos e faixas do Health Score, receita para alto impacto (R$ 300 mil), janela de renovação (90 dias), dias de abertura da renovação (180), marcos de aviso (180,120,90,60,30), períodos e mínimos do CSAT e do SLA, limite de CSAT baixo, envio pelo Avisos, recálculo diário e a execução manual da rotina diária.", [$cfg]);
        $add('importar', 'config', 'Como importo contratos do RM ou a carteira?', ['importar contratos rm', 'importar carteira', 'importar csv', 'csv do rm', 'fila de excecoes', 'importacao idempotente', 'modelo de csv'],
            "Em Importar (direito Atualizar): envie o CSV da carteira (clientes, classe ABC, CSM, vencimento e as seis notas) e o CSV de contratos e itens exportado do RM. O ID do RM é a chave, então reenviar o arquivo atualiza em vez de duplicar. Linhas sem cliente válido vão para a fila de exceções. A tela traz os modelos de CSV. O RM ainda não tem integração direta.", [$imp]);
        $add('rotina_diaria', 'config', 'O que a rotina diária faz?', ['rotina diaria', 'cron do customer 360', 'acao automatica customer 360', 'o que roda todo dia', 'rotina automatica'],
            "Roda pelas Ações automáticas do GLPI, sem ninguém: abre renovações (180 dias antes), avança a cadência D-90, D-60 e D-30, envia os avisos pelo plugin Avisos, recalcula o Health Score (e guarda o histórico) e confere o win-back. Dá para executar manualmente em Configurações.", [$cfg]);

        // ---- erros
        $add('erro_venda_nao_aparece', 'erros', 'Por que a venda ganha no CRM não aparece em "sem contrato"?', ['venda nao aparece sem contrato', 'venda ganha nao aparece', 'crm venda nao vem', 'nao aparece vendas ganhas', 'venda do crm nao aparece'],
            "Confira: (1) o plugin CRM está ativo; (2) a oportunidade está como Ganha; (3) ela ainda não virou contrato (uma venda só vira contrato uma vez); (4) não é uma oportunidade de renovação criada pelo Customer 360; (5) você tem o direito Criar (o cartão só aparece para quem cria). Se o CRM recusou ganhar, falta CNPJ válido ou os dados do contrato.", [$contas]);
        $add('erro_cnpj', 'erros', 'Por que o CNPJ da conta é recusado?', ['cnpj recusado conta', 'cnpj invalido conta', 'cnpj repetido', 'cnpj ja cadastrado', 'conta duplicada', 'cnpj em outra conta'],
            "O CNPJ precisa ter 14 dígitos com os dígitos verificadores corretos e não pode ser repetido em outra conta (ele é único). Se a conta já existe, abra-a pela lista em vez de criar outra.");
        $add('erro_sem_csat', 'erros', 'Por que o CSAT ou o SLA não aparecem na conta?', ['csat nao aparece', 'sla nao aparece', 'sem csat', 'conta sem csat', 'poucas respostas csat', 'poucos chamados com sla', 'plugin satisfacao nao instalado'],
            "Possíveis causas: a conta não tem Entidade do GLPI ligada; há poucas respostas de CSAT (mínimo 3 em 180 dias) ou poucos chamados com SLA (mínimo 3 em 90 dias); ou o plugin Satisfação não está instalado. Ajuste a entidade na conta ou os mínimos em Configurações.", [$cfg]);
        $add('erro_contrato_vencido', 'erros', 'Por que um contrato aparece como vencido ou sem vigência?', ['contrato vencido ainda ativo', 'contrato sem vigencia', 'contrato vencido', 'vencido e ativo', 'renovar contrato vencido'],
            "Vencido: a data de término passou e ninguém renovou nem encerrou (continua ativo e conta como sinal de churn). Sem vigência: falta a data de término. Renove (Renovou), encerre (Perdeu ou Cancelar contrato) ou ajuste a vigência na ficha do contrato.", [$contratos]);

        // ---- mais (conta, painel, health, renovações, ligações, erros)
        $add('conta_grupo', 'contas', 'O que é o grupo econômico da conta?', ['grupo economico', 'grupo da conta', 'consolidar contas do grupo', 'varios cnpjs do mesmo grupo', 'filtrar por grupo'],
            "É um texto igual para todas as contas do mesmo grupo (por exemplo, \"Grupo Horizonte\"): reúne contas com CNPJs diferentes, permite filtrar a lista e consolidar a visão do cliente.", [$contas]);
        $add('conta_situacao', 'contas', 'O que significam Ativo, Em onboarding e Inativo?', ['situacao da conta', 'conta inativa', 'conta em onboarding', 'conta ativa', 'inativar conta', 'status da conta ativo'],
            "Ativo: conta em acompanhamento normal. Em onboarding: cliente novo, ainda em implantação. Inativo: sai do painel e das rotinas (renovações, avisos e Health Score). Altere em Dados da conta.");
        $add('conta_ficha', 'contas', 'O que mostra a conta 360° (a ficha do cliente)?', ['conta 360', 'ficha da conta', 'ficha do cliente', 'cartoes da conta', 'tela da conta', 'visao 360 do cliente', 'cinco cartoes'],
            "É a tela central do cliente: cinco cartões (Health Score, Receita anual, Próximo vencimento, Prioridade e Cobertura, cada um abre uma gaveta), os Dados da conta, a avaliação do Health Score, os contratos, os cartões de Satisfação (CSAT/NPS) e Atendimento (chamados e SLA), as Oportunidades no CRM e o Plano de ação do CSM.", [$contas]);
        $add('painel_gaveta', 'painel', 'Como funcionam a gaveta lateral e a Tabela principal?', ['gaveta lateral', 'abrir gaveta', 'tabela principal', 'grupos recolhiveis', 'clicar no cartao', 'ver detalhes do cartao', 'paginacao das listas'],
            "Os cartões de indicador são clicáveis: o clique abre a gaveta à direita com a lista por trás do número e botões para abrir a ficha (Esc ou \"×\" fecham). Contas e Contratos usam a Tabela principal: grupos que se recolhem ao clicar no nome, linha com borda colorida, clique na linha para a gaveta e no nome para a ficha. As listas paginam de 50 em 50.");
        $add('painel_csat', 'painel', 'Onde vejo o CSAT da carteira?', ['csat da carteira', 'satisfacao da carteira', 'nps da carteira', 'pior satisfacao', 'cartao de csat'],
            "No painel, o cartão CSAT da carteira mostra a média das contas com respostas suficientes; a gaveta lista as contas da pior para a melhor satisfação, com número de respostas e NPS.", [$painel]);
        $add('health_critico', 'health', 'O que é o "Alerta crítico" do Health Score?', ['alerta critico', 'forcar vermelho', 'conta critica', 'marcar alerta critico', 'health vermelho forcado'],
            "Marcar Alerta crítico na avaliação força o status Vermelho, qualquer que seja o score. A conta entra no cartão Receita no vermelho e nos sinais de possível churn, e a passagem para Vermelho avisa o CSM e o comercial.");
        $add('renov_responsavel', 'renov', 'Como troco o responsável ou a etapa de uma renovação?', ['trocar responsavel renovacao', 'responsavel da renovacao', 'mudar etapa da renovacao', 'seletor da renovacao', 'quem cuida da renovacao'],
            "Na linha da renovação há um seletor de Responsável (troca na hora; padrão: o executivo comercial da conta ou o CSM) e um seletor de Etapa. A rotina nunca volta a etapa sozinha.", [$renov]);
        $add('renov_fechadas', 'renov', 'Onde vejo as renovações já fechadas?', ['renovacoes fechadas', 'fechadas recentemente', 'renovacoes concluidas', 'renovadas e perdidas', 'historico de renovacoes'],
            "No fim da tela Renovações, \"Fechadas recentemente\" lista as últimas 15 renovações (renovadas ou perdidas) com ATR, valor renovado, data e motivo. Os cartões do topo (GRR, NRR e taxa) também abrem a gaveta com elas.", [$renov]);
        $add('integ_vmo', 'integ', 'O Customer 360 está no VMO?', ['customer 360 no vmo', 'iniciativa do customer 360', 'ini-0027', 'vmo customer 360', 'documentacao do plugin'],
            "Sim: o plugin está cadastrado como a iniciativa INI-0027 do VMO (portfólio e roadmap), com a aba Documentação trazendo a especificação, o deck, as planilhas e o manual.");
        $add('erro_renovacao_nao_abre', 'erros', 'Por que a renovação do contrato não abriu?', ['renovacao nao abriu', 'renovacao nao aparece', 'contrato sem renovacao', 'abrir renovacao manual', 'renovacao nao foi criada', 'nao abre renovacao'],
            "A rotina diária abre a renovação quando faltam até 180 dias para o término (ajustável em Configurações). Confira se o contrato está Ativo e tem data de término, se a conta não está Inativa e se a rotina rodou (Configurações permite executar na hora). Na ficha do contrato, o botão Abrir renovação cria manualmente.", [$contratos]);
        $add('erro_criar_crm', 'erros', 'Por que "Criar no CRM" não cria a oportunidade de renovação?', ['criar no crm nao funciona', 'nao consigo criar no crm', 'criar crm recusa', 'contato sem email', 'renovacao crm erro'],
            "O CRM exige e-mail ou telefone do contato: preencha na conta (Contato). Confira também se o plugin CRM está ativo e se você tem o direito de criar no CRM.", [$contas]);
        $add('erro_soma_itens', 'erros', 'Por que a soma dos itens difere do valor do contrato?', ['soma dos itens difere', 'itens diferente do valor', 'aviso de soma dos itens', 'duplicar receita', 'valor do contrato e itens'],
            "O cabeçalho do contrato mostra a soma dos itens e avisa quando ela difere do valor do contrato, para não duplicar receita. Ajuste os itens ou o valor anual do contrato; os dois precisam contar a mesma história.", [$contratos]);

        return $T;
    }

    private static function chips(array $keys, int $max = 6): array
    {
        $T = self::topics();
        $out = [];
        foreach ($keys as $k) {
            if (isset($T[$k]) && count($out) < $max) {
                $out[] = ['label' => $T[$k][1], 'icon' => self::GROUPS[$T[$k][0]][1] ?? 'ti-help-circle', 'ask' => $T[$k][1]];
            }
        }
        return $out;
    }

    /** Saudação do assunto: consultas, como usar e, quando o CRM está ativo, atalhos do CRM. */
    public static function examples(): array
    {
        $groups = [
            ['title' => 'Consultar agora', 'icon' => 'ti-search', 'chips' => [
                ['label' => 'Carteira', 'icon' => 'ti-chart-donut-3', 'ask' => 'Como está a carteira?'],
                ['label' => 'Maiores contas', 'icon' => 'ti-trophy', 'ask' => 'Quais as maiores contas?'],
                ['label' => 'Churn do ano', 'icon' => 'ti-chart-arrows-vertical', 'ask' => 'Qual o churn?'],
                ['label' => 'Renovações abertas', 'icon' => 'ti-refresh', 'ask' => 'Quais renovações estão abertas?'],
                ['label' => 'Contas no vermelho', 'icon' => 'ti-heartbeat', 'ask' => 'Quais contas estão no vermelho?'],
                ['label' => 'Possível churn', 'icon' => 'ti-door-exit', 'ask' => 'Quais contas estão em possível churn?'],
                ['label' => 'Contratos vencendo', 'icon' => 'ti-file-text', 'ask' => 'Quais contratos vencem nos próximos 90 dias?'],
                ['label' => 'Vendas sem contrato', 'icon' => 'ti-file-plus', 'ask' => 'Quais vendas ganhas do CRM ainda não viraram contrato?'],
            ]],
            ['title' => 'Como usar o Customer 360', 'icon' => 'ti-help-circle', 'chips' => self::chips(['health_o_que', 'renov_cadencia', 'matriz', 'conta_entidade', 'churn_possivel', 'glossario'], 6)],
        ];
        if (self::crmReady()) {
            $groups[] = ['title' => 'Do CRM (integrado)', 'icon' => 'ti-message-2', 'chips' => [
                ['label' => 'Clientes fechados', 'icon' => 'ti-circle-check', 'ask' => 'Quais clientes fecharam?'],
                ['label' => 'Ciclos em andamento', 'icon' => 'ti-recycle', 'ask' => 'Quais ciclos financeiros estão em andamento?'],
                ['label' => 'Funil em aberto', 'icon' => 'ti-layout-kanban', 'ask' => 'Quanto tenho em aberto no funil?'],
                ['label' => 'Como fecho uma venda', 'icon' => 'ti-circle-check', 'ask' => 'Como marco a venda como ganha?'],
            ]];
        }
        return $groups;
    }

    // ------------------------------------------------------------------ casamento

    private const HOWTO_RE = '/\b(como|onde|o que|oque|por que|porque|posso|consigo|preciso|devo|para que|significa|quando|qual a regra|quais as regras)\b/';

    private static function topicAnswer(string $q, string $f, bool $strict, bool $lenient = true): ?array
    {
        $qs = self::stems($q);
        if (!$qs) {
            return null;
        }
        $howto = (bool) preg_match(self::HOWTO_RE, $f);
        $best = '';
        $bestScore = 0;
        foreach (self::topics() as $key => [, $title, $words]) {
            $score = 0;
            foreach (array_merge($words, [$title]) as $i => $w) {
                $ws = self::stems($w);
                if (!$ws || array_diff($ws, $qs)) {
                    continue;
                }
                $score = max($score, count($ws) * 2 + ($i === count($words) ? 2 : 0));
            }
            if ($score > $bestScore) {
                [$best, $bestScore] = [$key, $score];
            }
        }
        if ($best === '' && $lenient && ($len = self::lenient($qs))) {
            return self::lenientAnswer($len);
        }
        if ($best === '' || (!$strict && $bestScore < 4 && !($bestScore >= 2 && $howto))) {
            return null;
        }
        return self::render($best);
    }

    private static function lenientAnswer(array $len): array
    {
        [$key, $others] = $len;
        [$text, $actions, $chips] = self::render($key);
        return ['Acho que você quer saber isto:' . "\n\n" . $text, $actions, array_merge(self::chips($others, 2), array_slice($chips, 0, 2))];
    }

    private static function same(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        $n = min(strlen($a), strlen($b));
        $c = 0;
        while ($c < $n && $a[$c] === $b[$c]) {
            $c++;
        }
        return $c >= 4 || ($c >= 3 && $n <= 5);
    }

    /** @return array{0:string,1:array,2:float}|null chave, parecidos e cobertura da pergunta */
    private static function lenient(array $qs): ?array
    {
        $qs = array_values(array_filter($qs, fn ($w) => strlen($w) >= 3));
        if (count($qs) < 2) {
            return null;
        }
        $scored = [];
        $cover = [];
        foreach (self::topics() as $key => [, $title, $words]) {
            $bag = [];
            foreach (array_merge($words, [$title]) as $w) {
                $bag = array_merge($bag, self::stems($w));
            }
            $bag = array_unique($bag);
            $hits = 0;
            foreach ($qs as $q) {
                foreach ($bag as $b) {
                    if (self::same($q, $b)) {
                        $hits++;
                        break;
                    }
                }
            }
            if ($hits >= 2 && $hits / count($qs) >= 0.6) {
                $scored[$key] = $hits / count($qs) + $hits / 100 - count($bag) / 10000;
                $cover[$key] = $hits / count($qs);
            }
        }
        if (!$scored) {
            return null;
        }
        arsort($scored);
        $keys = array_keys($scored);
        return [$keys[0], array_slice($keys, 1, 2), $cover[$keys[0]]];
    }

    private static function render(string $key): array
    {
        $T = self::topics();
        [$group, $title, , $text, $buttons] = $T[$key];
        $actions = [];
        foreach ($buttons as [$label, $icon, $path]) {
            $actions[] = ['kind' => 'app', 'label' => $label, 'icon' => $icon, 'url' => Menu::url($path)];
        }
        $sibs = array_values(array_filter(array_keys($T), fn ($k) => $k !== $key && $T[$k][0] === $group));
        shuffle($sibs);
        return [$title . "\n\n" . $text, $actions, self::chips(array_slice($sibs, 0, 3), 3)];
    }

    // ------------------------------------------------------------------ consultas ao vivo

    private const DATA_RE = '/\b(quais|quantos?|quantas?|quanto|quem|lista\w*|mostr\w*|status|situacao|como (esta|estao|anda|andam|vai|foi)|me (diga|fale|informe)|ver)\b/';

    private static function money(float $v): string
    {
        return Account::canFin() ? 'R$ ' . number_format($v, 2, ',', '.') : '•••';
    }

    private static function day(?string $d): string
    {
        return $d && $d !== '0000-00-00' ? date('d/m/Y', strtotime($d)) : '—';
    }

    private static function accLink(array $a): array
    {
        return ['kind' => 'app', 'label' => mb_substr((string) $a['name'], 0, 28), 'icon' => 'ti-building-community', 'url' => Account::url((int) $a['id'])];
    }

    private static function accountIn(string $f): ?array
    {
        $best = null;
        foreach (Account::portfolio() as $a) {
            $nf = self::fold((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $a['name']));
            if (mb_strlen($nf) >= 4 && str_contains($f, $nf) && (!$best || mb_strlen($nf) > mb_strlen(self::fold((string) $best['name'])))) {
                $best = $a;
            }
        }
        return $best;
    }

    private static function dyn(string $q, string $f): ?array
    {
        $data = (bool) preg_match(self::DATA_RE, $f);
        $howto = !$data && preg_match(self::HOWTO_RE, $f);
        $acc = self::accountIn($f);
        if ($howto && !$acc) {
            return null;
        }
        if ($acc && ($data || !$howto)) {
            return self::byAccount($acc);
        }
        // maior / menor conta, maior receita, principais clientes (também "qual a maior?" curto, dentro do Customer 360)
        if (!$acc && (preg_match('/\b(maior(?:es)?|menor(?:es)?|principais|top|mais importantes?|mais valios[ao]s?)\b.{0,30}\b(contas?|clientes?|receitas?|arr|contratos?|carteira)\b|\b(contas?|clientes?)\b.{0,30}\b(maior|menor) (receita|arr|valor|faturamento)\b|\bmaior (receita|faturamento|arr)\b/', $f)
            || preg_match('/^(qual|quem) (e )?(a |o )?(maior|menor)\W*$/', $f))) {
            return self::biggest($f);
        }
        // taxa de churn, receita perdida, motivos mais comuns
        if (!$acc && preg_match('/\bchurn\b|\breceita perdida\b|\bperda de receita\b|\bclientes? perdid\w*\b.{0,15}\b(quanto|taxa|valor)\b/', $f)
            && preg_match('/\b(qual|quanto|taxa|indice|percentual|valor|motivos? (mais|principais)|principais motivos?|tivemos|resumo|numeros?)\b/', $f) && !preg_match('/\b(como|onde|significa|calcula\w*|registr\w*)\b/', $f)
            && !preg_match('/\b(risco|possivel)\b/', $f)) {
            return self::churnMetrics();
        }
        // riscos (sem a palavra churn)
        if (!$acc && preg_match('/\b(riscos?|em risco|correndo risco|ameacad\w*|vao sair|podem sair|podemos perder)\b/', $f) && !preg_match('/\b(como|onde|significa|calcula\w*)\b/', $f)) {
            return self::atRisk();
        }
        // contas novas
        if (!$acc && preg_match('/\b(contas?|clientes?) (novas?|novos|recentes?)\b|\b(novas?|novos|ultimas?|ultimos) (contas?|clientes?)\b/', $f)) {
            return self::newAccounts();
        }
        // carteira: receita total, quantos clientes
        if (!$acc && preg_match('/\b(receita|arr|mrr|faturamento) (total|da carteira|anual|recorrente)\b|\bquant[oa]s? (clientes?|contas?)\b|\btotal de (clientes?|contas?)\b|\bresumo da carteira\b/', $f)) {
            return self::portfolio();
        }
        if (preg_match('/\b(vendas?|oportunidades?)\b.{0,40}\b(ganh\w*|fechad\w*)\b.{0,40}\b(contrato|conta)\b|\bsem contrato\b/', $f)) {
            return self::wonPending();
        }
        if (preg_match('/\b(grr|nrr|taxa de renovacao)\b/', $f) && $data) {
            return self::rates();
        }
        if (preg_match('/\b(possivel churn|em risco de churn|risco de churn)\b|\bchurn\b.{0,25}\b(contas?|clientes?)\b|\b(contas?|clientes?)\b.{0,25}\bchurn\b/', $f) && $data && !preg_match('/\bperdid\w*|\bperdemos\b/', $f)) {
            return self::atRisk();
        }
        if (preg_match('/\b(contas?|clientes?) (perdid\w*|que (sairam|cancelaram|perdemos))\b|\bperdemos\b|\bchurn\b.{0,20}\b(perdid\w*|sairam)\b/', $f) && $data) {
            return self::lostAccounts();
        }
        if (preg_match('/\brenovac\w*\b|\brenovar\b/', $f) && $data) {
            return self::renewals($f);
        }
        if (preg_match('/\bcontratos?\b/', $f) && preg_match('/\b(vence\w*|vencid\w*|vencimento\w*|expir\w*|terminam?)\b/', $f) && $data) {
            return self::contracts($f);
        }
        if (preg_match('/\b(contas?|clientes?)\b.{0,25}\b(vermelh\w*|amarel\w*|verdes?)\b|\bhealth ?score\b.{0,20}\b(vermelho|amarelo|verde)\b/', $f) && $data) {
            return self::byHealth($f);
        }
        if (preg_match('/\b(prioridade|quadrante)\b.{0,12}\bp[1-4]\b|\bp[1-4]\b/', $f) && $data) {
            return self::byQuadrant($f);
        }
        if (preg_match('/\b(minhas?|meus)\b.{0,15}\b(contas?|clientes?|carteira)\b/', $f)) {
            return self::mine();
        }
        if (preg_match('/\bcarteira\b|\bcontas ativas\b|\barr\b|\batr\b|\bhealth ?score\b/', $f) && $data) {
            return self::portfolio();
        }
        return null;
    }

    /** Consulta ao vivo (protegida contra falha de uma fonte). */
    private static function dynamic(string $q, string $f): ?array
    {
        return self::dyn($q, $f);
    }

    private static function portfolio(): array
    {
        $rows = array_values(array_filter(Account::portfolio(), fn ($a) => $a['status'] !== 'inativo'));
        $by = ['verde' => 0, 'amarelo' => 0, 'vermelho' => 0, 'sem' => 0];
        $arr = 0.0;
        $red = 0.0;
        foreach ($rows as $a) {
            $by[$a['hstatus']] = ($by[$a['hstatus']] ?? 0) + 1;
            $arr += $a['arr'];
            if ($a['hstatus'] === 'vermelho') {
                $red += $a['arr'];
            }
        }
        $rates = Renewal::rates();
        $atr = 0.0;
        $until = date('Y-m-d', strtotime('+' . Settings::int('window_days') . ' days'));
        foreach (Renewal::openList() as $r) {
            if (!empty($r['contract']['date_end']) && $r['contract']['date_end'] <= $until) {
                $atr += (float) $r['atr'];
            }
        }
        $text = 'Carteira: ' . count($rows) . ' conta(s) ativa(s), ARR ' . self::money($arr) . ' (MRR ' . self::money($arr / 12) . ").\n"
            . 'Health Score: ' . $by['verde'] . ' verde, ' . $by['amarelo'] . ' amarelo, ' . $by['vermelho'] . ' vermelho (receita no vermelho ' . self::money($red) . ') e ' . $by['sem'] . " sem avaliação.\n"
            . 'Renovações em aberto na janela de ' . Settings::int('window_days') . ' dias: ATR ' . self::money($atr) . ".\n"
            . ($rates['rate'] !== null ? 'Últimos 12 meses: GRR ' . $rates['grr'] . '%, NRR ' . $rates['nrr'] . '%, taxa de renovação ' . $rates['rate'] . '% (' . $rates['won'] . ' renovada(s), ' . $rates['lost'] . " perdida(s)).\n" : "Ainda não há renovações fechadas para calcular GRR e NRR.\n");
        return [rtrim($text), [['kind' => 'app', 'label' => 'Abrir o painel', 'icon' => 'ti-chart-donut-3', 'url' => Menu::url('/front/painel.php')], ['kind' => 'app', 'label' => 'Abrir as contas', 'icon' => 'ti-building-community', 'url' => Menu::url('/front/contas.php')]]];
    }

    private static function byAccount(array $a): array
    {
        $id = (int) $a['id'];
        $name = trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $a['name']));
        $classes = Account::CLASSES[$a['abc']][0] ?? '';
        $lines = ['Conta ' . $name . ($a['cnpj'] ? ' · CNPJ ' . Account::cnpjMask($a['cnpj']) : '') . ' · ' . (Account::STATUSES[$a['status']][0] ?? $a['status']) . ($classes !== '' ? ' · classe ' . $classes : '')];
        $csm = (int) $a['users_id_csm'] ? getUserName((int) $a['users_id_csm']) : 'sem CSM';
        $com = (int) $a['users_id_commercial'] ? getUserName((int) $a['users_id_commercial']) : 'sem executivo';
        $lines[] = 'CSM: ' . $csm . ' · comercial: ' . $com;
        $h = Health::STATUSES[$a['hstatus']][0] ?? '—';
        $lines[] = 'Health Score: ' . $h . ($a['score'] !== null ? ' (' . number_format((float) $a['score'], 0) . ')' : '') . ($a['hstatus'] !== 'sem' ? ' · prioridade ' . ($a['quadrant'] ?? '—') : '');
        $days = $a['next_end'] ? (int) (new \DateTime(date('Y-m-d')))->diff(new \DateTime($a['next_end']))->format('%r%a') : null;
        $lines[] = 'ARR ' . self::money((float) $a['arr']) . ' · ' . (int) $a['n_contracts'] . ' contrato(s) ativo(s)' . ($a['next_end'] ? ' · próximo vencimento ' . self::day($a['next_end']) . ($days !== null ? ($days < 0 ? ' (vencido há ' . abs($days) . ' dias)' : ' (em ' . $days . ' dias)') : '') : '');
        foreach (Renewal::openList() as $r) {
            if ((int) $r['plugin_customer360_accounts_id'] === $id) {
                $lines[] = 'Renovação em aberto: ' . (Renewal::STAGES[$r['stage']][0] ?? $r['stage']) . ' · contrato ' . ($r['contract']['number'] ?? '') . ' vence ' . self::day($r['contract']['date_end'] ?? null) . ' · ATR ' . self::money((float) $r['atr']);
            }
        }
        foreach (Churn::atRisk() as $r) {
            if ((int) $r['account']['id'] === $id) {
                $lines[] = 'Possível churn: risco ' . Churn::LEVELS[$r['level']][0] . ' (' . implode('; ', array_map(fn ($k, $v) => (Churn::SIGNALS[$k][0] ?? $k) . ' — ' . $v, array_keys($r['why']), $r['why'])) . ')';
            }
        }
        $opps = Crm::forAccount($a, 8);
        if ($opps) {
            $won = count(array_filter($opps, fn ($o) => (int) $o['status'] === \GlpiPlugin\Crm\Conversa::WON));
            $lines[] = 'No CRM: ' . count($opps) . ' oportunidade(s), ' . $won . ' ganha(s). Pergunte "como está o cliente ' . $name . '?" para ver as oportunidades e o ciclo financeiro.';
        }
        return [implode("\n", $lines), [array_merge(self::accLink($a), ['label' => 'Abrir a conta 360°'])]];
    }

    private static function listAccounts(string $title, array $rows, int $limit = 8): array
    {
        $text = $title . "\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, $limit) as $i => $a) {
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $a['name'])) . ' · ' . (Health::STATUSES[$a['hstatus']][0] ?? '—') . ($a['score'] !== null ? ' (' . number_format((float) $a['score'], 0) . ')' : '')
                . ' · ARR ' . self::money((float) $a['arr']) . ($a['next_end'] ? ' · vence ' . self::day($a['next_end']) : '') . "\n";
            if ($i < 4) {
                $actions[] = self::accLink($a);
            }
        }
        if (count($rows) > $limit) {
            $text .= '… e mais ' . (count($rows) - $limit) . ".\n";
        }
        return [rtrim($text), $actions];
    }

    private static function byHealth(string $f): array
    {
        $st = preg_match('/vermelh/', $f) ? 'vermelho' : (preg_match('/amarel/', $f) ? 'amarelo' : 'verde');
        $rows = array_values(array_filter(Account::portfolio(), fn ($a) => $a['status'] !== 'inativo' && $a['hstatus'] === $st));
        usort($rows, fn ($x, $y) => $y['arr'] <=> $x['arr']);
        if (!$rows) {
            return ['Nenhuma conta ativa com Health Score ' . $st . '.', []];
        }
        return self::listAccounts('Contas com Health Score ' . mb_strtolower(Health::STATUSES[$st][0]) . ': ' . count($rows) . ' (ARR ' . self::money(array_sum(array_column($rows, 'arr'))) . ').', $rows);
    }

    private static function byQuadrant(string $f): array
    {
        preg_match('/p([1-4])/', $f, $m);
        $qd = 'P' . ($m[1] ?? '1');
        $rows = array_values(array_filter(Account::portfolio(), fn ($a) => $a['status'] !== 'inativo' && ($a['quadrant'] ?? '') === $qd));
        usort($rows, fn ($x, $y) => $y['arr'] <=> $x['arr']);
        if (!$rows) {
            return ['Nenhuma conta avaliada no quadrante ' . $qd . '.', []];
        }
        return self::listAccounts('Quadrante ' . Health::QUADRANTS[$qd][0] . ': ' . count($rows) . ' conta(s). ' . Health::QUADRANTS[$qd][1], $rows);
    }

    private static function mine(): array
    {
        $me = (int) \Session::getLoginUserID();
        $rows = array_values(array_filter(Account::portfolio(), fn ($a) => $a['status'] !== 'inativo' && ((int) $a['users_id_csm'] === $me || (int) $a['users_id_commercial'] === $me)));
        usort($rows, fn ($x, $y) => $y['arr'] <=> $x['arr']);
        if (!$rows) {
            return ['Você não é CSM nem executivo comercial de nenhuma conta ativa.', []];
        }
        return self::listAccounts('Suas contas (como CSM ou comercial): ' . count($rows) . ' (ARR ' . self::money(array_sum(array_column($rows, 'arr'))) . ').', $rows);
    }

    /** Contas ativas por receita anual (ARR): maiores ou menores. */
    private static function biggest(string $f): array
    {
        $rows = array_values(array_filter(Account::portfolio(), fn ($a) => $a['status'] !== 'inativo' && $a['arr'] > 0));
        $small = (bool) preg_match('/\bmenor(es)?\b/', $f);
        usort($rows, fn ($a, $b) => $small ? $a['arr'] <=> $b['arr'] : $b['arr'] <=> $a['arr']);
        if (!$rows) {
            return ['Não há contas ativas com contrato e receita para comparar.', []];
        }
        $total = array_sum(array_column($rows, 'arr'));
        $text = ($small ? 'Menores contas' : 'Maiores contas') . ' por receita anual (ARR de contratos ativos):' . "\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $a) {
            $share = $total > 0 && Account::canFin() ? ' (' . round(100 * $a['arr'] / $total, 1) . '% da carteira)' : '';
            $text .= ($i + 1) . '. ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $a['name'])) . ' · ARR ' . self::money($a['arr']) . $share
                . ' · Health Score ' . (Health::STATUSES[$a['hstatus']][0] ?? 'sem avaliação') . ($a['score'] !== null && $a['score'] !== '' ? ' (' . (int) $a['score'] . ')' : '')
                . ' · ' . (int) $a['n_contracts'] . ' contrato(s)' . (!empty($a['next_end']) ? ' · próximo vencimento ' . self::day($a['next_end']) : '') . "\n";
            if ($i < 4) {
                $actions[] = self::accLink($a);
            }
        }
        $text .= "\nCarteira: " . count($rows) . ' conta(s) com receita, ARR total ' . self::money($total) . '.';
        return [$text, $actions];
    }

    /** Churn dos últimos 12 meses: taxas, receita perdida, contas perdidas, motivos e win-back. */
    private static function churnMetrics(): array
    {
        $m = Churn::metrics(365);
        $text = 'Churn dos últimos 12 meses (base ' . self::money((float) $m['base']) . ' de ARR em ' . self::day($m['since']) . "):\n"
            . '• Churn de receita: ' . ($m['revenue_churn'] ?? '—') . '% (perdas ' . self::money((float) $m['lost']) . ' + reduções ' . self::money((float) $m['reduction']) . ")\n"
            . '• Churn de clientes (logos): ' . ($m['logo_churn'] ?? '—') . '% · ' . $m['logos_lost'] . ' conta(s) perdida(s) · ' . $m['winback'] . " recuperada(s) (win-back)\n";
        foreach ($m['by_kind'] as $k => $v) {
            if ($v['n']) {
                $text .= '• ' . Churn::KINDS[$k][0] . ': ' . $v['n'] . ' · ' . self::money((float) $v['value']) . "\n";
            }
        }
        if ($m['by_reason']) {
            $text .= "\nPrincipais motivos:\n";
            foreach (array_slice($m['by_reason'], 0, 5, true) as $r => $v) {
                $text .= '• ' . Churn::reasonLabel((string) $r) . ': ' . $v['n'] . ' · ' . self::money((float) $v['value']) . "\n";
            }
        }
        $risk = Churn::atRisk();
        if ($risk) {
            $text .= "\nAgora há " . count($risk) . ' conta(s) em possível churn (pergunte "quais clientes estão em risco?").';
        }
        return [rtrim($text), [['kind' => 'app', 'label' => 'Abrir o churn', 'icon' => 'ti-door-exit', 'url' => Menu::url('/front/churn.php')]]];
    }

    /** Contas criadas mais recentemente. */
    private static function newAccounts(): array
    {
        $rows = Account::portfolio();
        usort($rows, fn ($a, $b) => strcmp((string) ($b['date_creation'] ?? ''), (string) ($a['date_creation'] ?? '')));
        if (!$rows) {
            return ['Ainda não há contas cadastradas.', []];
        }
        $text = "Contas mais recentes:\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $a) {
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $a['name'])) . ' · desde ' . self::day($a['date_creation'] ?? null) . ' · ARR ' . self::money($a['arr'])
                . ' · Health Score ' . (Health::STATUSES[$a['hstatus']][0] ?? 'sem avaliação') . "\n";
            if ($i < 4) {
                $actions[] = self::accLink($a);
            }
        }
        return [rtrim($text), $actions];
    }

    private static function atRisk(): array
    {
        $rows = Churn::atRisk();
        if (!$rows) {
            return ['Nenhuma conta ativa com sinais de risco agora.', []];
        }
        $by = ['alto' => 0, 'medio' => 0, 'baixo' => 0];
        foreach ($rows as $r) {
            $by[$r['level']]++;
        }
        $text = 'Em possível churn: ' . count($rows) . ' conta(s): ' . $by['alto'] . ' de risco alto, ' . $by['medio'] . ' médio e ' . $by['baixo'] . " baixo.\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $r) {
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $r['account']['name'])) . ' · risco ' . mb_strtolower(Churn::LEVELS[$r['level']][0]) . ' (' . $r['points'] . ' pts) · ARR ' . self::money((float) $r['account']['arr'])
                . ' · ' . implode('; ', array_map(fn ($k, $v) => (Churn::SIGNALS[$k][0] ?? $k) . ' (' . $v . ')', array_keys($r['why']), $r['why'])) . "\n";
            if ($i < 4) {
                $actions[] = self::accLink($r['account']);
            }
        }
        $actions[] = ['kind' => 'app', 'label' => 'Abrir o churn', 'icon' => 'ti-door-exit', 'url' => Menu::url('/front/churn.php')];
        return [rtrim($text), $actions];
    }

    private static function lostAccounts(): array
    {
        $rows = Churn::lostAccounts();
        if (!$rows) {
            return ['Não há contas perdidas (todas as contas com perda ou cancelamento têm contrato ativo).', []];
        }
        $text = 'Contas perdidas: ' . count($rows) . ".\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $r) {
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $r['account']['name'])) . ' · ' . self::money((float) $r['lost']) . ' perdidos · último evento em ' . self::day($r['last']['event_date'] ?? null) . ' (' . Churn::reasonLabel((string) ($r['last']['reason'] ?? '')) . ")\n";
            if ($i < 4) {
                $actions[] = self::accLink($r['account']);
            }
        }
        $actions[] = ['kind' => 'app', 'label' => 'Abrir o churn', 'icon' => 'ti-door-exit', 'url' => Menu::url('/front/churn.php')];
        return [rtrim($text), $actions];
    }

    private static function renewals(string $f): array
    {
        $rows = Renewal::openList();
        if (preg_match('/\bproxim\w*\s+(\d{1,3})\s+dias\b|\b(\d{1,3})\s+dias\b/', $f, $m)) {
            $n = (int) ($m[1] ?: $m[2]);
            $rows = array_values(array_filter($rows, fn ($r) => ($d = Contract::daysLeft($r['contract'])) !== null && $d <= $n));
        }
        if (preg_match('/\b(d-?30|fechar)\b/', $f)) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['stage'] === 'fechar'));
        } elseif (preg_match('/\b(d-?60|propor)\b/', $f)) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['stage'] === 'propor'));
        } elseif (preg_match('/\b(d-?90|mapear)\b/', $f)) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['stage'] === 'mapear'));
        }
        if (!$rows) {
            return ['Não há renovações em aberto com esse critério.', [['kind' => 'app', 'label' => 'Abrir as renovações', 'icon' => 'ti-refresh', 'url' => Menu::url('/front/renovacoes.php')]]];
        }
        $text = 'Renovações em aberto: ' . count($rows) . ' (ATR ' . self::money(array_sum(array_map(fn ($r) => (float) $r['atr'], $rows))) . ").\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $r) {
            $d = Contract::daysLeft($r['contract']);
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) $r['account']['name'])) . ' · ' . (Renewal::STAGES[$r['stage']][0] ?? $r['stage']) . ' · contrato ' . $r['contract']['number'] . ' vence ' . self::day($r['contract']['date_end'])
                . ($d !== null ? ($d < 0 ? ' (vencido há ' . abs($d) . ' d)' : ' (em ' . $d . ' d)') : '') . ' · ATR ' . self::money((float) $r['atr']) . "\n";
            if ($i < 3) {
                $actions[] = self::accLink($r['account']);
            }
        }
        $actions[] = ['kind' => 'app', 'label' => 'Abrir as renovações', 'icon' => 'ti-refresh', 'url' => Menu::url('/front/renovacoes.php')];
        return [rtrim($text), $actions];
    }

    private static function contracts(string $f): array
    {
        global $DB;
        $n = preg_match('/\b(\d{1,3})\s+dias\b/', $f, $m) ? (int) $m[1] : Settings::int('window_days');
        $expired = (bool) preg_match('/\bvencid\w*\b/', $f) && !preg_match('/\bvence\w*\b/', $f);
        $today = date('Y-m-d');
        $where = ['status' => 'ativo', ['NOT' => ['date_end' => null]]];
        $where[] = $expired ? ['date_end' => ['<', $today]] : [['date_end' => ['>=', $today]], ['date_end' => ['<=', date('Y-m-d', strtotime("+$n days"))]]];
        $rows = iterator_to_array($DB->request(['FROM' => Contract::getTable(), 'WHERE' => $where, 'ORDER' => ['date_end ASC'], 'LIMIT' => 100]), false);
        $label = $expired ? 'Contratos vencidos e ainda ativos' : 'Contratos que vencem nos próximos ' . $n . ' dias';
        if (!$rows) {
            return ['Nenhum contrato ' . ($expired ? 'vencido e ainda ativo.' : 'vence nos próximos ' . $n . ' dias.'), []];
        }
        $text = $label . ': ' . count($rows) . ' (ARR ' . self::money(array_sum(array_map(fn ($c) => (float) $c['value_annual'], $rows))) . ").\n\n";
        $actions = [];
        foreach (array_slice($rows, 0, 8) as $i => $c) {
            $a = Account::get((int) $c['plugin_customer360_accounts_id']);
            $d = Contract::daysLeft($c);
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) ($a['name'] ?? '—'))) . ' · contrato ' . $c['number'] . ' · ' . self::day($c['date_end']) . ($d !== null ? ($d < 0 ? ' (vencido há ' . abs($d) . ' d)' : ' (em ' . $d . ' d)') : '') . ' · ARR ' . self::money((float) $c['value_annual']) . "\n";
            if ($i < 3) {
                $actions[] = ['kind' => 'app', 'label' => 'Contrato ' . mb_substr((string) $c['number'], 0, 18), 'icon' => 'ti-file-text', 'url' => Contract::url((int) $c['id'])];
            }
        }
        $actions[] = ['kind' => 'app', 'label' => 'Abrir os contratos', 'icon' => 'ti-file-text', 'url' => Menu::url('/front/contratos.php')];
        return [rtrim($text), $actions];
    }

    private static function rates(): array
    {
        $r = Renewal::rates();
        if ($r['rate'] === null) {
            return ['Ainda não há renovações fechadas nos últimos 12 meses: GRR, NRR e taxa de renovação só existem depois da primeira renovação fechada (Renovou ou Perdeu).', []];
        }
        return ['Últimos 12 meses (' . ($r['won'] + $r['lost']) . ' renovação(ões) fechada(s)): GRR ' . $r['grr'] . '%, NRR ' . $r['nrr'] . '%, taxa de renovação ' . $r['rate'] . '% (' . $r['won'] . ' renovada(s) e ' . $r['lost'] . ' perdida(s)). ATR fechado ' . self::money($r['atr']) . ', renovado ' . self::money($r['renewed']) . '.',
            [['kind' => 'app', 'label' => 'Abrir as renovações', 'icon' => 'ti-refresh', 'url' => Menu::url('/front/renovacoes.php')]]];
    }

    private static function wonPending(): array
    {
        if (!Crm::available()) {
            return ['O plugin CRM não está ativo neste GLPI, por isso não há vendas ganhas para virar contrato.', []];
        }
        $rows = Crm::wonPending(50);
        if (!$rows) {
            return ['Não há vendas ganhas no CRM esperando contrato.', []];
        }
        $text = 'Vendas ganhas no CRM ainda sem contrato: ' . count($rows) . ".\n\n";
        foreach (array_slice($rows, 0, 8) as $o) {
            $text .= '• ' . trim((string) preg_replace('/^\[Demo\]\s*/u', '', (string) ($o['company'] ?: $o['name']))) . ' · ' . self::money((float) $o['value']) . ' · ganha em ' . self::day($o['date_closed']) . "\n";
        }
        return [rtrim($text) . "\n\nEm Contas, use Criar conta e contrato na linha da venda (precisa do direito Criar).", [['kind' => 'app', 'label' => 'Abrir as contas', 'icon' => 'ti-building-community', 'url' => Menu::url('/front/contas.php')]]];
    }
}
