<?php
/**
 * Aviso da Faturação GesGov (CORE, 07/12/2026): «o pedido de cobrança X mudou» (pago, cancelado, devolvido…).
 *
 * A Faturação faz POST JSON {"evento":"pedido.atualizado","pedido_id":123,"referencia_origem":"REQ-2026-ABC123"}.
 * O aviso NÃO traz o estado nem segredo nenhum: este endpoint só procura o requerimento e pergunta o estado à
 * Faturação com a chave da junta (GET /api/v1/pedidos/{id}). Um aviso falso, no pior caso, faz uma consulta a mais.
 * Resposta sempre 200 com {"ok": true|false} (um pedido desconhecido não deve ficar a ser repetido).
 */
header('Content-Type: application/json; charset=UTF-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    http_response_code(405);
    echo json_encode(['ok' => false, 'erro' => 'Só POST.']);
    exit;
}

require_once __DIR__ . '/../includes/db.php';
require_once __DIR__ . '/../includes/tema.php';
require_once __DIR__ . '/../includes/faturacao_api.php';

$corpo = json_decode((string)file_get_contents('php://input'), true);
$pedidoId = (int)($corpo['pedido_id'] ?? 0);
$codigo = (string)($corpo['referencia_origem'] ?? '');
if ($pedidoId <= 0 || $codigo === '' || !faturacaoLigada()) {
    echo json_encode(['ok' => false]);
    exit;
}

// O id do pedido pode ainda não estar guardado (a Faturação criou o pedido mas respondeu com erro, ex.: o MB WAY falhou)
$s = $pdo->prepare("SELECT * FROM requerimentos WHERE codigo = ? AND (faturacao_pedido_id = ? OR faturacao_pedido_id IS NULL)");
$s->execute([$codigo, $pedidoId]);
$req = $s->fetch(PDO::FETCH_ASSOC);
if (!$req) {
    echo json_encode(['ok' => false]);
    exit;
}

$r = faturacaoApi('GET', '/pedidos/' . $pedidoId);
if ($r['erro'] || ($r['dados']['referencia_origem'] ?? null) !== $req['codigo']) {
    echo json_encode(['ok' => false]);
    exit;
}
balcaoAplicarEstado($pdo, $req, $r['dados']);
echo json_encode(['ok' => true]);
