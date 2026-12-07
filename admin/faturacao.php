<?php
/**
 * Pagamentos do Balcão Virtual (CORE, 07/12/2026): os pedidos com taxa, o estado do pagamento (vindo da Faturação GesGov)
 * e a fatura-recibo. A emissão, as notas de crédito e a conferência ficam na Faturação; aqui só se acompanha.
 */
$adminPageTitle = "Pagamentos do Balcão Virtual";
$adminActive = "balcao";
require_once "includes/header.php";
require_once __DIR__ . "/../includes/faturacao_api.php";
require_once __DIR__ . "/includes/balcao_abas.php";

$filtro = $_GET['estado'] ?? '';
$filtros = ['' => 'Todos', 'A_AGUARDAR_PAGAMENTO' => 'Por pagar', 'PAGO' => 'Pagos', 'RECUSADO' => 'Recusados', 'CANCELADO' => 'Cancelados', 'ERRO' => 'Por gerar'];

// «Atualizar» pergunta à Faturação o estado dos que ainda podem mudar
if (isset($_GET['atualizar'])) {
    $n = 0;
    foreach ($pdo->query("SELECT * FROM requerimentos WHERE faturacao_pedido_id IS NOT NULL AND (pagamento_estado IN ('A_AGUARDAR_PAGAMENTO','PENDENTE','RECUSADO')
                          OR (pagamento_estado = 'PAGO' AND pagamento_dados LIKE '%\"pago_sem_documento\":true%')) LIMIT 100")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        balcaoAtualizarPagamento($pdo, $r, true);
        $n++;
    }
    header('Location: faturacao.php?atualizados=' . $n . ($filtro !== '' ? '&estado=' . urlencode($filtro) : ''));
    exit;
}

$where = "WHERE r.pagamento_estado IS NOT NULL";
$params = [];
if ($filtro !== '' && isset($filtros[$filtro])) {
    $where .= $filtro === 'A_AGUARDAR_PAGAMENTO' ? " AND r.pagamento_estado IN ('A_AGUARDAR_PAGAMENTO','PENDENTE')" : " AND r.pagamento_estado = ?";
    if ($filtro !== 'A_AGUARDAR_PAGAMENTO') $params[] = $filtro;
}
$s = $pdo->prepare("SELECT r.* FROM requerimentos r $where ORDER BY r.criado_em DESC LIMIT 300");
$s->execute($params);
$linhas = $s->fetchAll(PDO::FETCH_ASSOC);

$tot = $pdo->query("SELECT
    SUM(CASE WHEN pagamento_estado = 'PAGO' AND criado_em >= DATE_FORMAT(NOW(), '%Y-%m-01') THEN valor ELSE 0 END) AS mes,
    SUM(CASE WHEN pagamento_estado IN ('A_AGUARDAR_PAGAMENTO','PENDENTE') THEN valor ELSE 0 END) AS por_pagar,
    SUM(CASE WHEN pagamento_estado = 'RECUSADO' AND pagamento_dados NOT LIKE '%\"DEVOLVIDO\"%' THEN valor ELSE 0 END) AS a_devolver
    FROM requerimentos")->fetch(PDO::FETCH_ASSOC);
$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
?>

<?php if (!faturacaoLigada()): ?><div class="alerta-erro">O Balcão Virtual não está ligado à Faturação: não há pagamentos online.</div><?php endif; ?>
<?php if (isset($_GET['atualizados'])): ?><div class="alerta-sucesso">Estado confirmado na Faturação (<?= (int)$_GET['atualizados'] ?> pedidos).</div><?php endif; ?>

<div class="content-box">
    <p style="margin:0">Recebido este mês: <strong><?= $h(balcaoEuros($tot['mes'] ?? 0)) ?></strong> ·
        Por pagar: <strong><?= $h(balcaoEuros($tot['por_pagar'] ?? 0)) ?></strong> ·
        A devolver: <strong><?= $h(balcaoEuros($tot['a_devolver'] ?? 0)) ?></strong></p>
    <p style="margin:8px 0 0;color:#475569">As faturas-recibo e as notas de crédito emitem-se sozinhas na Faturação GesGov. Um pedido recusado depois de pago
        fica «a devolver»: a devolução regista-se na Faturação (Configuração → Integrações).</p>
</div>

<div class="admin-actions">
    <?php foreach ($filtros as $k => $rot): ?>
        <a class="btn <?= $filtro === $k ? '' : 'secondary' ?>" href="faturacao.php<?= $k !== '' ? '?estado=' . $h($k) : '' ?>"><?= $h($rot) ?></a>
    <?php endforeach; ?>
    <a class="btn secondary" href="faturacao.php?atualizar=1<?= $filtro !== '' ? '&estado=' . $h($filtro) : '' ?>">Confirmar na Faturação</a>
</div>

<div class="table-box">
    <table>
        <tr><th>Data</th><th>Código</th><th>Freguês</th><th>Documento</th><th>Valor</th><th>Método</th><th>Pagamento</th><th>Fatura-recibo</th><th></th></tr>
        <?php foreach ($linhas as $r): ?>
            <?php [$rot, $classe] = balcaoEstadoPagamento($r); $api = balcaoDados($r)['api'] ?? []; ?>
            <tr>
                <td><?= $h(date('d/m/Y H:i', strtotime($r['criado_em']))) ?></td>
                <td><?= $h($r['codigo']) ?></td>
                <td><?= $h($r['nome']) ?><?= $r['nif'] ? '<br><small>NIF ' . $h($r['nif']) . '</small>' : '' ?></td>
                <td><?= $h($r['tipo']) ?></td>
                <td><?= $h(balcaoEuros($r['valor'])) ?></td>
                <td><?= $r['pagamento_metodo'] === 'MBWAY' ? 'MB WAY' : ($r['pagamento_metodo'] === 'MULTIBANCO' ? 'Multibanco' : '—') ?></td>
                <td><span class="estado-badge estado-pag-<?= $h($classe) ?>"><?= $h($rot) ?></span></td>
                <td><?php if (!empty($api['documento'])): ?><a href="<?= $h($api['documento']['ligacao']) ?>" target="_blank" rel="noopener"><?= $h($api['documento']['numero']) ?></a><?php endif; ?>
                    <?php if (!empty($api['recusa']['nota_credito'])): ?><br><a href="<?= $h($api['recusa']['nota_credito']['ligacao']) ?>" target="_blank" rel="noopener"><?= $h($api['recusa']['nota_credito']['numero']) ?></a><?php endif; ?></td>
                <td><a class="btn secondary" href="ver_requerimento.php?id=<?= (int)$r['id'] ?>">Ver</a></td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$linhas): ?><tr><td colspan="9">Sem pagamentos<?= $filtro !== '' ? ' neste estado' : '' ?>.</td></tr><?php endif; ?>
    </table>
</div>

<?php require_once "includes/footer.php"; ?>
