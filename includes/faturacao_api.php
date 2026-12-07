<?php
/**
 * Balcão Virtual ↔ Faturação GesGov (CORE, 07/12/2026).
 *
 * O site nunca fala com a ifthenpay: pede a cobrança à Faturação da junta (API /api/v1, chave da junta) e mostra ao
 * freguês a referência Multibanco ou o pedido MB WAY. Quando o freguês paga, a Faturação emite a fatura-recibo e toca
 * no api/faturacao-aviso.php deste site; o site confirma SEMPRE com GET /api/v1/pedidos/{id} (o toque não traz estado,
 * por isso um aviso falso não marca nada como pago).
 *
 *   balcao_config.faturacao_url    endereço da Faturação (ex.: https://faturacao.gesgov.pt)
 *   balcao_config.faturacao_chave  chave da API da junta (Faturação → Configuração → Integrações) — só a GesGov a põe
 *   tema_config.balcao_virtual_ativo  interruptor do Balcão Virtual (desligado por omissão)
 *
 * Estados do pagamento (requerimentos.pagamento_estado), os da Faturação:
 *   NULL gratuito · ERRO a Faturação não gerou o pagamento (o freguês tenta de novo) · A_AGUARDAR_PAGAMENTO ·
 *   PAGO · CANCELADO (não pago em 30 dias, ou recusado antes de pagar) · RECUSADO (pago e recusado: nota de crédito)
 */

require_once __DIR__ . '/db.php';

function balcaoConfig(string $chave, $padrao = null)
{
    global $pdo;
    static $cache = null;
    if ($cache === null) {
        $cache = [];
        try {
            foreach ($pdo->query("SELECT chave, valor FROM balcao_config") as $l) {
                $cache[$l['chave']] = $l['valor'];
            }
        } catch (Throwable $e) {
            // migração 097 ainda não correu
        }
    }
    if (func_num_args() === 3) {   // balcaoConfig($chave, null, $novo): só para atualizar a cache depois de gravar
        $cache[$chave] = func_get_arg(2);
    }
    return array_key_exists($chave, $cache) && $cache[$chave] !== null && $cache[$chave] !== '' ? $cache[$chave] : $padrao;
}

function balcaoGravarConfig(string $chave, ?string $valor): void
{
    global $pdo;
    $pdo->prepare("INSERT INTO balcao_config (chave, valor) VALUES (?, ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)")->execute([$chave, $valor]);
    balcaoConfig($chave, null, $valor);
}

function balcaoAtivo(): bool
{
    return function_exists('temaConfig') && temaConfig('balcao_virtual_ativo', '0') === '1';
}

function faturacaoLigada(): bool
{
    return balcaoConfig('faturacao_url') !== null && balcaoConfig('faturacao_chave') !== null;
}

/**
 * Pedido à API da Faturação. Devolve ['http' => código (0 = sem ligação), 'dados' => JSON, 'erro' => frase para mostrar].
 */
function faturacaoApi(string $metodo, string $caminho, ?array $corpo = null, int $timeout = 15): array
{
    if (!faturacaoLigada()) {
        return ['http' => 0, 'dados' => null, 'erro' => 'O Balcão Virtual ainda não está ligado à Faturação.'];
    }
    $url = rtrim((string)balcaoConfig('faturacao_url'), '/') . '/api/v1' . $caminho;
    $cab = "Accept: application/json\r\nAuthorization: Bearer " . balcaoConfig('faturacao_chave') . "\r\n";
    $http = ['method' => $metodo, 'timeout' => $timeout, 'ignore_errors' => true, 'follow_location' => 0, 'max_redirects' => 0];
    if ($corpo !== null) {
        $cab .= "Content-Type: application/json\r\n";
        $http['content'] = json_encode($corpo, JSON_UNESCAPED_UNICODE);
    }
    $http['header'] = $cab;
    $resposta = @file_get_contents($url, false, stream_context_create(['http' => $http]));
    $codigo = 0;
    foreach ($http_response_header ?? [] as $linha) {
        if (preg_match('#^HTTP/\S+\s+(\d{3})#', $linha, $m)) {
            $codigo = (int)$m[1];   // o último (sem seguir redirecionamentos, há só um)
        }
    }
    $dados = is_string($resposta) ? json_decode($resposta, true) : null;

    if ($resposta === false || $codigo === 0) {
        error_log('faturacao_api: sem ligação a ' . $url);
        return ['http' => 0, 'dados' => null, 'erro' => 'Não foi possível contactar o serviço de pagamentos. Tente de novo dentro de momentos.'];
    }
    if ($codigo >= 300) {
        $msg = is_array($dados) ? ($dados['erro'] ?? $dados['message'] ?? null) : null;
        if ($codigo === 422 && is_array($dados['errors'] ?? null)) {
            $msg = (string)(array_values($dados['errors'])[0][0] ?? $msg);
        }
        error_log("faturacao_api: {$metodo} {$caminho} → HTTP {$codigo}: " . substr((string)$resposta, 0, 300));
        return ['http' => $codigo, 'dados' => $dados, 'erro' => $codigo === 401 || $codigo === 403
            ? 'A ligação à Faturação não está autorizada (chave da API errada ou revogada).'
            : ($msg ?: 'O serviço de pagamentos respondeu com um erro (' . $codigo . ').')];
    }
    return ['http' => $codigo, 'dados' => is_array($dados) ? $dados : [], 'erro' => null];
}

/** Taxas em vigor na Faturação (código => [designacao, valor]), guardadas 10 minutos. */
function faturacaoTaxas(bool $forcar = false): array
{
    $cache = json_decode((string)balcaoConfig('taxas_cache', ''), true);
    if (!$forcar && is_array($cache) && ($cache['em'] ?? 0) > time() - 600) {
        return $cache['taxas'];
    }
    $r = faturacaoApi('GET', '/taxas');
    if ($r['erro']) {
        return is_array($cache) ? $cache['taxas'] : [];
    }
    $taxas = [];
    foreach ($r['dados']['taxas'] ?? [] as $t) {
        $taxas[(string)$t['codigo']] = ['designacao' => (string)$t['designacao'], 'valor' => (float)$t['valor']];
    }
    balcaoGravarConfig('taxas_cache', json_encode(['em' => time(), 'taxas' => $taxas], JSON_UNESCAPED_UNICODE));
    return $taxas;
}

function balcaoEuros($valor): string
{
    return number_format((float)$valor, 2, ',', ' ') . ' €';
}

/** NIF português (9 algarismos e dígito de controlo). */
function nifValido(string $nif): bool
{
    $nif = preg_replace('/\s+/', '', $nif);
    if (!preg_match('/^[125689]\d{8}$/', $nif) && !preg_match('/^(45|70|71|72|74|75|77|79|90|91|98|99)\d{7}$/', $nif)) {
        return false;
    }
    $soma = 0;
    for ($i = 0; $i < 8; $i++) {
        $soma += (int)$nif[$i] * (9 - $i);
    }
    $controlo = 11 - ($soma % 11);
    return ($controlo >= 10 ? 0 : $controlo) === (int)$nif[8];
}

/** Telemóvel português para MB WAY (9 algarismos começados por 9; aceita +351 / 00351). */
function telemovelMbway(string $numero): ?string
{
    $d = preg_replace('/\D/', '', $numero);
    if (str_starts_with($d, '00351')) $d = substr($d, 5);
    elseif (strlen($d) === 12 && str_starts_with($d, '351')) $d = substr($d, 3);
    return preg_match('/^9\d{8}$/', $d) ? $d : null;
}

/** Endereço onde a Faturação avisa este site (só https: a Faturação não avisa endereços http). */
function balcaoAvisoUrl(): ?string
{
    $https = ($_SERVER['HTTPS'] ?? '') === 'on' || ($_SERVER['HTTP_X_FORWARDED_PROTO'] ?? '') === 'https';
    $host = (string)($_SERVER['HTTP_HOST'] ?? '');
    return $https && $host !== '' ? 'https://' . $host . '/api/faturacao-aviso.php' : null;
}

/** Página do pagamento de um requerimento (código + token: o freguês não precisa de conta). */
function balcaoUrlPagamento(array $req): string
{
    return '/balcao-pedido.php?c=' . rawurlencode($req['codigo']) . '&t=' . rawurlencode((string)$req['token_acesso']);
}

function balcaoDados(array $req): array
{
    $d = json_decode((string)($req['pagamento_dados'] ?? ''), true);
    return is_array($d) ? $d : [];
}

/**
 * Grava no requerimento o estado devolvido pela Faturação. Na passagem a PAGO avisa a junta por email.
 * Devolve o requerimento atualizado.
 */
function balcaoAplicarEstado(PDO $pdo, array $req, array $api): array
{
    $antes = $req['pagamento_estado'];
    $estado = (string)($api['estado'] ?? $antes);
    $dados = balcaoDados($req);
    $dados['api'] = $api;
    $metodo = $api['pagamento']['metodo'] ?? $req['pagamento_metodo'];
    $novoEstadoReq = $req['estado'];
    if ($estado === 'CANCELADO' && in_array($req['estado'], ['pendente', 'em_analise'], true)) {
        $novoEstadoReq = 'cancelado';   // não pago no prazo: o pedido fecha sozinho
    }
    $json = json_encode($dados, JSON_UNESCAPED_UNICODE);
    $pdo->prepare("UPDATE requerimentos SET pagamento_estado = ?, pagamento_metodo = ?, pagamento_dados = ?, pagamento_atualizado_em = NOW(),
                   estado = ?, faturacao_pedido_id = COALESCE(faturacao_pedido_id, ?), valor = COALESCE(?, valor) WHERE id = ?")
        ->execute([$estado, $metodo, $json, $novoEstadoReq, $api['id'] ?? null, $api['total'] ?? null, $req['id']]);

    $req = array_merge($req, ['pagamento_estado' => $estado, 'pagamento_metodo' => $metodo, 'pagamento_dados' => $json, 'valor' => $api['total'] ?? $req['valor'],
        'estado' => $novoEstadoReq, 'faturacao_pedido_id' => $req['faturacao_pedido_id'] ?: ($api['id'] ?? null),
        'pagamento_atualizado_em' => date('Y-m-d H:i:s')]);

    if ($estado === 'PAGO' && $antes !== 'PAGO') {
        balcaoAvisarJunta('Pagamento recebido: ' . $req['codigo'],
            '<p>O pedido <strong>' . htmlspecialchars($req['codigo']) . '</strong> (' . htmlspecialchars($req['tipo']) . ') de '
            . htmlspecialchars($req['nome']) . ' foi pago (' . balcaoEuros($api['total'] ?? $req['valor']) . ').'
            . (!empty($api['documento']['numero']) ? ' Fatura-recibo ' . htmlspecialchars($api['documento']['numero']) . '.' : '')
            . '</p><p>Já pode tratar do pedido no backoffice (Junta Virtual › Requerimentos).</p>');
    }
    return $req;
}

/** Pergunta à Faturação o estado do pagamento (no máximo de 10 em 10 segundos, salvo $forcar). */
function balcaoAtualizarPagamento(PDO $pdo, array $req, bool $forcar = false): array
{
    if (empty($req['faturacao_pedido_id'])) {
        return $req;
    }
    if (!$forcar && !empty($req['pagamento_atualizado_em']) && strtotime($req['pagamento_atualizado_em']) > time() - 10) {
        return $req;
    }
    $r = faturacaoApi('GET', '/pedidos/' . (int)$req['faturacao_pedido_id']);
    return $r['erro'] ? $req : balcaoAplicarEstado($pdo, $req, $r['dados']);
}

/**
 * Pede (ou volta a pedir) o pagamento à Faturação: referência Multibanco ou MB WAY. Idempotente pelo código do
 * requerimento — se já há uma referência válida, a Faturação devolve a mesma.
 * Devolve ['req' => requerimento atualizado, 'erro' => frase ou null].
 */
function balcaoPedirPagamento(PDO $pdo, array $req, string $metodo, ?string $telemovelMbway = null): array
{
    $dados = balcaoDados($req);
    $taxa = $dados['taxa_codigo'] ?? null;
    if (!$taxa) {
        return ['req' => $req, 'erro' => 'Este pedido não tem nada a pagar.'];
    }
    $corpo = [
        'referencia_origem' => $req['codigo'],
        'descricao' => mb_substr($req['tipo'] . ' (' . $req['codigo'] . ')', 0, 255),
        'cliente' => array_filter([
            'nome' => $req['nome'], 'nif' => $req['nif'] ?: null, 'email' => $req['email'] ?: null,
            'telemovel' => $req['telefone'] ?: null, 'autoriza_sms' => !empty($dados['autoriza_sms']),
        ], fn($v) => $v !== null),
        // a Faturação junta a descrição à designação da taxa na linha da fatura-recibo («Taxa — Atestado de residência»)
        'linhas' => [['taxa' => (string)$taxa, 'quantidade' => 1, 'descricao' => mb_substr($req['tipo'], 0, 120)]],
        'metodo' => $metodo === 'MBWAY' ? 'MBWAY' : 'MULTIBANCO',
        'telemovel_mbway' => $metodo === 'MBWAY' ? $telemovelMbway : null,
        'callback_url' => balcaoAvisoUrl(),
    ];
    $corpo = array_filter($corpo, fn($v) => $v !== null);

    $r = faturacaoApi('POST', '/pedidos', $corpo, 25);
    if ($r['erro']) {
        if (empty($req['faturacao_pedido_id'])) {
            $pdo->prepare("UPDATE requerimentos SET pagamento_estado = 'ERRO', pagamento_metodo = ?, pagamento_atualizado_em = NOW() WHERE id = ?")
                ->execute([$corpo['metodo'], $req['id']]);
            $req['pagamento_estado'] = 'ERRO';
            $req['pagamento_metodo'] = $corpo['metodo'];
        }
        if ($corpo['metodo'] === 'MBWAY' && $r['http'] === 422 && stripos($r['erro'], 'MB WAY') !== false) {
            // A mensagem da ifthenpay (às vezes em inglês) não ajuda o freguês
            return ['req' => $req, 'erro' => 'Não foi possível enviar o pedido MB WAY para o telemóvel '
                . preg_replace('/^(\d{3})(\d{3})(\d{3})$/', '$1 $2 $3', (string)$telemovelMbway)
                . '. Confirme que o número tem a app MB WAY ativa, ou pague por referência Multibanco.'];
        }
        // Erros técnicos (chave da API, ifthenpay em baixo) ficam no log e no backoffice; o freguês lê uma frase simples
        if ($r['http'] === 401 || $r['http'] === 403) {
            return ['req' => $req, 'erro' => 'O pagamento online está indisponível neste momento. O seu pedido ficou registado: tente pagar mais tarde nesta página ou contacte a Junta de Freguesia.'];
        }
        if ($r['http'] >= 500 || stripos((string)$r['erro'], 'ifthenpay') !== false) {
            return ['req' => $req, 'erro' => 'O serviço de pagamentos não respondeu. O seu pedido ficou registado: tente de novo dentro de momentos.'];
        }
        return ['req' => $req, 'erro' => $r['erro']];
    }
    $pdo->prepare("UPDATE requerimentos SET faturacao_pedido_id = ? WHERE id = ?")->execute([(int)$r['dados']['id'], $req['id']]);
    $req['faturacao_pedido_id'] = (int)$r['dados']['id'];
    return ['req' => balcaoAplicarEstado($pdo, $req, $r['dados']), 'erro' => null];
}

/** A junta recusou (indeferiu) um pedido com pagamento: por pagar cancela; pago emite a nota de crédito na Faturação. */
function balcaoRecusar(PDO $pdo, array $req, string $motivo): array
{
    if (empty($req['faturacao_pedido_id'])) {
        return ['req' => $req, 'erro' => null];
    }
    $r = faturacaoApi('POST', '/pedidos/' . (int)$req['faturacao_pedido_id'] . '/recusar', ['motivo' => mb_substr($motivo, 0, 200)], 25);
    if ($r['erro']) {
        return ['req' => $req, 'erro' => $r['erro']];
    }
    return ['req' => balcaoAplicarEstado($pdo, $req, $r['dados']), 'erro' => null];
}

/** Rótulo e classe do estado do pagamento, para o freguês e para o backoffice. */
function balcaoEstadoPagamento(array $req): array
{
    $api = balcaoDados($req)['api'] ?? [];
    switch ($req['pagamento_estado'] ?? null) {
        case null: case '': return ['Sem pagamento', 'neutro'];
        case 'ERRO': return ['Pagamento por gerar', 'erro'];
        case 'A_AGUARDAR_PAGAMENTO':
        case 'PENDENTE': return [empty($api['pagamento']) ? 'Por pagar (sem pagamento ativo)' : 'A aguardar pagamento', 'aviso'];
        case 'PAGO': return [!empty($api['pago_sem_documento']) ? 'Pago (fatura-recibo por emitir)' : 'Pago', 'ok'];
        case 'CANCELADO': return [!empty($api['recusa']) ? 'Cancelado (recusado antes de pagar)' : 'Cancelado (não pago no prazo)', 'neutro'];
        case 'RECUSADO':
            return ($api['recusa']['devolucao']['estado'] ?? '') === 'DEVOLVIDO'
                ? ['Recusado — valor devolvido', 'neutro']   // assunto fechado
                : ['Recusado — valor a devolver', 'erro'];
    }
    return [(string)$req['pagamento_estado'], 'neutro'];
}

/**
 * Estado do pedido e do pagamento numa só etiqueta, para a lista do backoffice (07/12/2026).
 * Devolve [texto, classe, ícone]; classes: novo · info · aviso · ok · erro · neutro.
 */
function balcaoEstadoPedido(array $req): array
{
    $pag = (string)($req['pagamento_estado'] ?? '');
    $estado = (string)($req['estado'] ?? '');
    $aberto = in_array($estado, ['pendente', 'em_analise'], true);
    if ($pag === 'RECUSADO') {
        return (balcaoDados($req)['api']['recusa']['devolucao']['estado'] ?? '') === 'DEVOLVIDO'
            ? ['Recusado · valor devolvido', 'neutro', 'bi-x-circle'] : ['Recusado · valor a devolver', 'erro', 'bi-arrow-counterclockwise'];
    }
    if ($estado === 'cancelado' || $pag === 'CANCELADO') return ['Cancelado', 'neutro', 'bi-slash-circle'];
    if ($aberto && $pag === 'ERRO') return ['Pagamento por gerar', 'erro', 'bi-exclamation-triangle'];
    if ($aberto && in_array($pag, ['A_AGUARDAR_PAGAMENTO', 'PENDENTE'], true)) return ['À espera de pagamento', 'aviso', 'bi-hourglass-split'];
    $pago = $pag === 'PAGO' ? ' · pago' : '';
    switch ($estado) {
        case 'pendente': return ['Por tratar' . $pago, 'novo', 'bi-inbox'];
        case 'em_analise': return ['Em análise' . $pago, 'info', 'bi-search'];
        case 'deferido': return ['Deferido', 'ok', 'bi-check-circle'];
        case 'concluido': return ['Concluído', 'ok', 'bi-check2-all'];
        case 'indeferido': return ['Recusado', 'neutro', 'bi-x-circle'];
    }
    return [str_replace('_', ' ', $estado), 'neutro', 'bi-circle'];
}

/** Email à junta (endereço das notificações do site). Sem SMTP configurado não faz nada. */
function balcaoAvisarJunta(string $assunto, string $html): void
{
    try {
        require_once __DIR__ . '/config.php';
        require_once __DIR__ . '/mail_helper.php';
        $para = siteConfig('email_notificacoes', siteConfig('email'));
        if (!empty($para)) {
            enviarEmailSistema($para, $assunto, $html);
        }
    } catch (Throwable $e) {
        error_log('balcao: aviso à junta falhou: ' . $e->getMessage());
    }
}
