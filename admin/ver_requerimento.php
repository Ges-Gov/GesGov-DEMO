<?php
$adminPageTitle = "Ver Requerimento";
$adminActive = "requerimentos";
require_once "includes/header.php";
require_once "../includes/mail_helper.php";

$id = $_GET['id'] ?? null;

$stmt = $pdo->prepare("SELECT * FROM requerimentos WHERE id = ?");
$stmt->execute([$id]);
$req = $stmt->fetch(PDO::FETCH_ASSOC);

if (!$req) {
    die("Requerimento não encontrado.");
}

$stmtFiles = $pdo->prepare("
    SELECT * FROM requerimentos_ficheiros
    WHERE requerimento_id = ?
    ORDER BY id ASC
");
$stmtFiles->execute([$id]);
$ficheiros = $stmtFiles->fetchAll(PDO::FETCH_ASSOC);

// Balcão Virtual (07/12/2026): estado do pagamento confirmado na Faturação GesGov; recusar um pedido com pagamento
// cancela a cobrança (por pagar) ou emite a nota de crédito (já pago) — ver includes/faturacao_api.php
require_once __DIR__ . "/../includes/faturacao_api.php";
$erroPagamento = $_SESSION['balcao_erro_admin'] ?? '';
unset($_SESSION['balcao_erro_admin']);
$temPagamento = ($req['pagamento_estado'] ?? null) !== null && $req['pagamento_estado'] !== '';
if ($temPagamento && $_SERVER['REQUEST_METHOD'] !== 'POST' && in_array($req['pagamento_estado'], ['A_AGUARDAR_PAGAMENTO', 'PENDENTE', 'PAGO', 'RECUSADO'], true)) {
    $req = balcaoAtualizarPagamento($pdo, $req);
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && ($_POST['acao'] ?? '') === 'atualizar_pagamento') {
    balcaoAtualizarPagamento($pdo, $req, true);
    header("Location: ver_requerimento.php?id=" . $id);
    exit;
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && $temPagamento) {
    $estadoNovo = $_POST['estado'] ?? $req['estado'];
    $motivo = trim($_POST['resposta'] ?? '');
    if ($estadoNovo === 'indeferido' && $req['estado'] !== 'indeferido' && in_array($req['pagamento_estado'], ['A_AGUARDAR_PAGAMENTO', 'PENDENTE', 'PAGO', 'ERRO'], true)) {
        if ($motivo === '') {
            $_SESSION['balcao_erro_admin'] = 'Para recusar, escreva o motivo na resposta: segue para o freguês' . ($req['pagamento_estado'] === 'PAGO' ? ' e para a nota de crédito.' : '.');
            header("Location: ver_requerimento.php?id=" . $id);
            exit;
        }
        $r = balcaoRecusar($pdo, $req, $motivo);
        if ($r['erro']) {
            $_SESSION['balcao_erro_admin'] = 'Não foi possível recusar na Faturação: ' . $r['erro'] . ' O pedido não foi alterado.';
            header("Location: ver_requerimento.php?id=" . $id);
            exit;
        }
    } elseif (in_array($estadoNovo, ['deferido', 'concluido'], true) && $req['pagamento_estado'] !== 'PAGO') {
        $_SESSION['balcao_erro_admin'] = 'Este pedido ainda não está pago: só se defere ou conclui depois do pagamento.';
        header("Location: ver_requerimento.php?id=" . $id);
        exit;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $estado = $_POST['estado'] ?? $req['estado'];
    $resposta = trim($_POST['resposta'] ?? '');

    $stmt = $pdo->prepare("
        UPDATE requerimentos
        SET estado = ?, resposta = ?, atualizado_em = NOW()
        WHERE id = ?
    ");
    $stmt->execute([$estado, $resposta, $id]);

    if (!empty($req['email'])) {
        $html = "
            <h2>Atualização do requerimento</h2>
            <p>Olá " . htmlspecialchars((string)$req['nome']) . ",</p>
            <p>O seu requerimento foi atualizado.</p>
            <p><strong>Código:</strong> " . htmlspecialchars((string)$req['codigo']) . "</p>
            <p><strong>Tipo:</strong> " . htmlspecialchars((string)$req['tipo']) . "</p>
            <p><strong>Assunto:</strong> " . htmlspecialchars((string)$req['assunto']) . "</p>
            <p><strong>Estado:</strong> " . str_replace('_', ' ', $estado) . "</p>
            <p><strong>Resposta:</strong><br>" . nl2br(htmlspecialchars($resposta)) . "</p>
            <br>
            <p><strong>" . siteConfig('nome_site') . "</strong></p>
        ";

        enviarEmailSistema($req['email'], "Atualização do seu requerimento", $html);
    }

    header("Location: ver_requerimento.php?id=" . $id);
    exit;
}
?>

<div class="content-box admin-detail-box">
    <h2><?= htmlspecialchars($req['assunto']) ?></h2>

    <p><strong>Código:</strong> <?= htmlspecialchars($req['codigo']) ?></p>
    <p><strong>Nome:</strong> <?= htmlspecialchars($req['nome']) ?></p>
    <p><strong>Email:</strong> <?= htmlspecialchars($req['email']) ?></p>
    <p><strong>Telefone:</strong> <?= htmlspecialchars($req['telefone'] ?? '-') ?></p>
    <p><strong>Tipo:</strong> <?= htmlspecialchars($req['tipo']) ?></p>
    <p><strong>Estado:</strong> <?= htmlspecialchars(str_replace('_', ' ', $req['estado'])) ?></p>
    <p><strong>Data:</strong> <?= date('d/m/Y H:i', strtotime($req['criado_em'])) ?></p>

    <?php if (!empty($req['mensagem'])): ?>
        <hr>
        <h3>Mensagem</h3>
        <p><?= nl2br(htmlspecialchars($req['mensagem'])) ?></p>
    <?php endif; ?>

    <hr>

    <h3>Ficheiros anexados</h3>

    <?php if (!empty($ficheiros)): ?>
        <div class="dash-doc-list">
            <?php foreach ($ficheiros as $f): ?>
                <div class="dash-doc-item">
                    <div class="dash-doc-icon">DOC</div>
                    <div>
                        <strong><?= htmlspecialchars($f['nome_original'] ?: $f['ficheiro']) ?></strong>
                        <span><?= htmlspecialchars($f['ficheiro']) ?></span>
                    </div>
                    <a href="ficheiro_requerimento.php?id=<?= (int)$req['id'] ?>&amp;f=<?= (int)$f['id'] ?>" target="_blank" rel="noopener">Abrir</a>
                </div>
            <?php endforeach; ?>
        </div>
    <?php else: ?>
        <p>Sem ficheiros anexados.</p>
    <?php endif; ?>
</div>

<?php if ($erroPagamento): ?><div class="alerta-erro"><?= htmlspecialchars($erroPagamento) ?></div><?php endif; ?>
<?php if ($temPagamento): /* Balcão Virtual (07/12/2026) */ ?>
    <?php [$rotPag, $clsPag] = balcaoEstadoPagamento($req); $apiPag = balcaoDados($req)['api'] ?? []; $p = $apiPag['pagamento'] ?? null; ?>
    <div class="content-box balcao-pagamento-box">
        <h2>Pagamento</h2>
        <dl>
            <dt>Estado</dt><dd><span class="estado-badge estado-pag-<?= htmlspecialchars($clsPag) ?>"><?= htmlspecialchars($rotPag) ?></span></dd>
            <dt>Valor</dt><dd><?= htmlspecialchars(balcaoEuros($req['valor'])) ?></dd>
            <dt>NIF</dt><dd><?= htmlspecialchars($req['nif'] ?: 'Consumidor final') ?></dd>
            <dt>Método</dt><dd><?= $req['pagamento_metodo'] === 'MBWAY' ? 'MB WAY' : ($req['pagamento_metodo'] === 'MULTIBANCO' ? 'Referência Multibanco' : '—') ?>
                <?php if ($p && !empty($p['referencia'])): ?> (entidade <?= htmlspecialchars($p['entidade']) ?>, referência <?= htmlspecialchars($p['referencia']) ?>)<?php endif; ?></dd>
            <?php if (!empty($apiPag['documento'])): ?>
                <dt>Fatura-recibo</dt><dd><a href="<?= htmlspecialchars($apiPag['documento']['ligacao']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($apiPag['documento']['numero']) ?></a></dd>
            <?php endif; ?>
            <?php if (!empty($apiPag['recusa']['nota_credito'])): ?>
                <dt>Nota de crédito</dt><dd><a href="<?= htmlspecialchars($apiPag['recusa']['nota_credito']['ligacao']) ?>" target="_blank" rel="noopener"><?= htmlspecialchars($apiPag['recusa']['nota_credito']['numero']) ?></a></dd>
            <?php endif; ?>
            <?php if (!empty($apiPag['recusa']['devolucao'])): $dv = $apiPag['recusa']['devolucao']; ?>
                <dt>Devolução</dt><dd><?= $dv['estado'] === 'DEVOLVIDO' ? 'Devolvido em ' . date('d/m/Y', strtotime($dv['devolvido_em']))
                    : 'Por devolver: ' . htmlspecialchars(balcaoEuros($dv['valor'])) . ($dv['metodo'] === 'MBWAY' ? ' (MB WAY: pode devolver-se no backoffice da ifthenpay)' : ' (Multibanco: por transferência para o IBAN do freguês)')
                    . '. Depois de devolver, marque-o na Faturação (Configuração → Integrações).' ?></dd>
            <?php endif; ?>
            <?php if (!empty($req['pagamento_atualizado_em'])): ?><dt>Confirmado</dt><dd><?= date('d/m/Y H:i', strtotime($req['pagamento_atualizado_em'])) ?> (na Faturação)</dd><?php endif; ?>
        </dl>
        <?php if (in_array($req['pagamento_estado'], ['A_AGUARDAR_PAGAMENTO', 'PENDENTE', 'ERRO'], true)): ?>
            <p>Ainda não está pago: trate o pedido só depois do pagamento. Se o recusar agora, a referência deixa de valer.</p>
        <?php elseif ($req['pagamento_estado'] === 'PAGO' && $req['estado'] !== 'indeferido'): ?>
            <p>Se recusar (Indeferido) este pedido já pago, sai sozinha a nota de crédito da fatura-recibo e o valor fica por devolver ao freguês.</p>
        <?php endif; ?>
        <form method="POST" style="margin:0;padding:0;box-shadow:none;background:none">
            <input type="hidden" name="acao" value="atualizar_pagamento">
            <button class="btn secondary" type="submit">Confirmar o pagamento na Faturação</button>
        </form>
    </div>
<?php endif; ?>

<form method="POST">
    <h2>Gerir requerimento</h2>

    <label>Estado</label>
    <select name="estado">
        <option value="pendente" <?= $req['estado'] == 'pendente' ? 'selected' : '' ?>>Pendente</option>
        <option value="em_analise" <?= $req['estado'] == 'em_analise' ? 'selected' : '' ?>>Em análise</option>
        <option value="deferido" <?= $req['estado'] == 'deferido' ? 'selected' : '' ?>>Deferido</option>
        <option value="indeferido" <?= $req['estado'] == 'indeferido' ? 'selected' : '' ?>>Indeferido</option>
        <option value="concluido" <?= $req['estado'] == 'concluido' ? 'selected' : '' ?>>Concluído</option>
        <?php if ($req['estado'] === 'cancelado'): ?><option value="cancelado" selected>Cancelado (não pago)</option><?php endif; ?>
    </select>

    <label>Resposta / observações</label>
    <textarea name="resposta"><?= htmlspecialchars($req['resposta'] ?? '') ?></textarea>

    <button class="btn">Guardar e notificar cidadão</button>
    <a class="btn secondary" href="requerimentos.php">Voltar</a>
    <?php if (!$temPagamento): /* com pagamento não se elimina: a fatura-recibo e o pagamento ficam ligados a este código */ ?>
    <a class="btn danger" href="eliminar_requerimento.php?id=<?= $req['id'] ?>" onclick="return confirm('Eliminar este requerimento e os ficheiros anexados?')">Eliminar</a>
    <?php endif; ?>
</form>

<?php require_once "includes/footer.php"; ?>