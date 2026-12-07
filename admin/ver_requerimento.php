<?php
/**
 * Um pedido do Balcão Virtual / requerimento. Aspeto novo (07/12/2026): ficha (freguês, pedido, anexos, pagamento) e
 * o painel «Decidir» ao lado — «Deferir e avisar o freguês», «Recusar» (o motivo é a resposta) e, por baixo, mudar só
 * o estado. As regras são as de antes: com pagamento, só se defere ou conclui depois de pago; recusar cancela a
 * cobrança (por pagar) ou emite a nota de crédito (já pago).
 */
$adminPageTitle = "Pedido";
$adminActive = "balcao";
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

// Botões do painel «Decidir»: «decisao» = deferido | indeferido | outro (o estado escolhido na lista «estado_outro»)
$estadosPermitidos = ['pendente', 'em_analise', 'deferido', 'indeferido', 'concluido', 'cancelado'];
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['decisao'])) {
    $_POST['estado'] = $_POST['decisao'] === 'outro' ? ($_POST['estado_outro'] ?? '') : $_POST['decisao'];
}
if ($_SERVER['REQUEST_METHOD'] === 'POST' && isset($_POST['estado']) && !in_array($_POST['estado'], $estadosPermitidos, true)) {
    $_POST['estado'] = $req['estado'];
}

// Balcão Virtual (07/12/2026): estado do pagamento confirmado na Faturação GesGov; recusar um pedido com pagamento
// cancela a cobrança (por pagar) ou emite a nota de crédito (já pago) — ver includes/faturacao_api.php
require_once __DIR__ . "/../includes/faturacao_api.php";
require_once __DIR__ . "/../includes/telefone_pais.php";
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

    $_SESSION['aviso_admin'] = 'Pedido guardado' . (!empty($req['email']) ? ' e o freguês foi avisado por email.' : '.');
    header("Location: ver_requerimento.php?id=" . $id);
    exit;
}

require_once __DIR__ . "/includes/balcao_abas.php";
$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
[$rotEst, $clsEst, $icoEst] = balcaoEstadoPedido($req);
$aberto = in_array($req['estado'], ['pendente', 'em_analise'], true);
$pago = $req['pagamento_estado'] === 'PAGO';
$porPagar = $temPagamento && in_array($req['pagamento_estado'], ['A_AGUARDAR_PAGAMENTO', 'PENDENTE', 'ERRO'], true);
$podeDeferir = $aberto && (!$temPagamento || $pago);
$nomesEstado = ['pendente' => 'Por tratar', 'em_analise' => 'Em análise', 'deferido' => 'Deferido', 'indeferido' => 'Recusado',
    'concluido' => 'Concluído', 'cancelado' => 'Cancelado'];
$iconeFicheiro = function (string $nome): string {
    $ext = strtolower(pathinfo($nome, PATHINFO_EXTENSION));
    return $ext === 'pdf' ? 'bi-file-earmark-pdf' : (in_array($ext, ['doc', 'docx'], true) ? 'bi-file-earmark-word'
        : (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true) ? 'bi-file-earmark-image' : 'bi-file-earmark'));
};
?>

<p class="bva-voltar"><a href="requerimentos.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Todos os pedidos</a></p>

<div class="bva-cabeca">
    <div>
        <h2 class="bva-cabeca__titulo"><?= $h($req['tipo']) ?></h2>
        <p class="bva-cabeca__sub"><span class="bva-cabeca__codigo"><?= $h($req['codigo']) ?></span> · recebido a <?= $h(date('d/m/Y \à\s H:i', strtotime($req['criado_em']))) ?></p>
    </div>
    <span class="bva-pilula bva-pilula--<?= $h($clsEst) ?> bva-pilula--grande"><i class="bi <?= $h($icoEst) ?>" aria-hidden="true"></i> <?= $h($rotEst) ?></span>
</div>

<?php if ($erroPagamento): ?><div class="alerta-erro" role="alert"><?= $h($erroPagamento) ?></div><?php endif; ?>

<div class="bva-ficha">
    <div class="bva-ficha__dados">
        <section class="bva-cartao" aria-labelledby="bva-t-fregues">
            <h3 class="bva-cartao__titulo" id="bva-t-fregues"><i class="bi bi-person" aria-hidden="true"></i> Freguês</h3>
            <dl class="bva-dados">
                <div><dt>Nome</dt><dd><?= $h($req['nome']) ?></dd></div>
                <div><dt>Email</dt><dd><?php if (!empty($req['email'])): ?><a href="mailto:<?= $h($req['email']) ?>"><?= $h($req['email']) ?></a><?php else: ?>—<?php endif; ?></dd></div>
                <div><dt>Telemóvel</dt><dd><?php if (!empty($req['telefone'])): ?><a href="tel:<?= $h(preg_replace('/[^\d+]/', '', (string)$req['telefone'])) ?>"><?= $h(telefoneMostrar($req['telefone'])) ?></a><?php else: ?>—<?php endif; ?></dd></div>
                <?php if ($temPagamento): ?><div><dt>NIF</dt><dd><?= $h($req['nif'] ?: 'Consumidor final') ?></dd></div><?php endif; ?>
            </dl>
        </section>

        <section class="bva-cartao" aria-labelledby="bva-t-pedido">
            <h3 class="bva-cartao__titulo" id="bva-t-pedido"><i class="bi bi-file-earmark-text" aria-hidden="true"></i> Pedido</h3>
            <dl class="bva-dados">
                <div><dt>Documento</dt><dd><?= $h($req['tipo']) ?></dd></div>
                <?php if (!empty($req['assunto']) && trim((string)$req['assunto']) !== trim((string)$req['tipo'])): ?><div><dt>Assunto</dt><dd><?= $h($req['assunto']) ?></dd></div><?php endif; ?>
                <div><dt>Estado</dt><dd><?= $h($nomesEstado[$req['estado']] ?? $req['estado']) ?></dd></div>
            </dl>
            <?php if (!empty($req['mensagem'])): ?>
                <h4 class="bva-cartao__sub">Observações do freguês</h4>
                <p class="bva-mensagem"><?= nl2br($h($req['mensagem'])) ?></p>
            <?php endif; ?>
            <h4 class="bva-cartao__sub">Anexos</h4>
            <?php if (!empty($ficheiros)): ?>
                <ul class="bva-anexos">
                    <?php foreach ($ficheiros as $f): $nomeF = $f['nome_original'] ?: $f['ficheiro']; ?>
                        <li>
                            <i class="bi <?= $h($iconeFicheiro($nomeF)) ?>" aria-hidden="true"></i>
                            <span class="bva-anexos__nome"><?= $h($nomeF) ?></span>
                            <a class="bva-botao bva-botao--suave" href="ficheiro_requerimento.php?id=<?= (int)$req['id'] ?>&amp;f=<?= (int)$f['id'] ?>" target="_blank" rel="noopener">Abrir<span class="adm-sr"> <?= $h($nomeF) ?> (abre numa nova janela)</span></a>
                        </li>
                    <?php endforeach; ?>
                </ul>
            <?php else: ?>
                <p class="bva-nada">Sem anexos.</p>
            <?php endif; ?>
        </section>

        <?php if ($temPagamento): /* Balcão Virtual (07/12/2026) */ ?>
            <?php [$rotPag, $clsPag] = balcaoEstadoPagamento($req); $apiPag = balcaoDados($req)['api'] ?? []; $p = $apiPag['pagamento'] ?? null; ?>
            <section class="bva-cartao" aria-labelledby="bva-t-pag">
                <h3 class="bva-cartao__titulo" id="bva-t-pag"><i class="bi bi-credit-card" aria-hidden="true"></i> Pagamento
                    <span class="bva-pilula bva-pilula--<?= $h($clsPag === 'ok' ? 'ok' : ($clsPag === 'erro' ? 'erro' : ($clsPag === 'aviso' ? 'aviso' : 'neutro'))) ?>"><?= $h($rotPag) ?></span></h3>
                <dl class="bva-dados">
                    <div><dt>Valor</dt><dd class="bva-dados__forte"><?= $h(balcaoEuros($req['valor'])) ?></dd></div>
                    <div><dt>Método</dt><dd class="bva-metodo">
                        <?php if ($req['pagamento_metodo'] === 'MBWAY'): ?><img src="/assets/img/pagamentos/mbway.svg" alt="" width="48" height="20"> MB WAY
                        <?php elseif ($req['pagamento_metodo'] === 'MULTIBANCO'): ?><img src="/assets/img/pagamentos/multibanco.svg" alt="" width="95" height="20"> Referência Multibanco
                        <?php else: ?>—<?php endif; ?></dd></div>
                    <?php if ($p && !empty($p['referencia']) && $req['pagamento_metodo'] === 'MULTIBANCO'): ?>
                        <div><dt>Referência</dt><dd>Entidade <?= $h($p['entidade']) ?> · <?= $h(trim(chunk_split((string)$p['referencia'], 3, ' '))) ?></dd></div>
                    <?php endif; ?>
                    <?php if (!empty($p['pago_em'])): ?><div><dt>Pago em</dt><dd><?= $h(date('d/m/Y H:i', strtotime($p['pago_em']))) ?></dd></div><?php endif; ?>
                    <?php if (!empty($apiPag['documento'])): ?>
                        <div><dt>Fatura-recibo</dt><dd><a href="<?= $h($apiPag['documento']['ligacao']) ?>" target="_blank" rel="noopener"><?= $h($apiPag['documento']['numero']) ?><span class="adm-sr"> (abre numa nova janela)</span></a></dd></div>
                    <?php endif; ?>
                    <?php if (!empty($apiPag['recusa']['nota_credito'])): ?>
                        <div><dt>Nota de crédito</dt><dd><a href="<?= $h($apiPag['recusa']['nota_credito']['ligacao']) ?>" target="_blank" rel="noopener"><?= $h($apiPag['recusa']['nota_credito']['numero']) ?><span class="adm-sr"> (abre numa nova janela)</span></a></dd></div>
                    <?php endif; ?>
                    <?php if (!empty($apiPag['recusa']['devolucao'])): $dv = $apiPag['recusa']['devolucao']; ?>
                        <div><dt>Devolução</dt><dd><?= $dv['estado'] === 'DEVOLVIDO' ? 'Devolvido em ' . $h(date('d/m/Y', strtotime($dv['devolvido_em'])))
                            : 'Por devolver: ' . $h(balcaoEuros($dv['valor'])) . ($dv['metodo'] === 'MBWAY' ? ' (MB WAY: pode devolver-se no backoffice da ifthenpay)' : ' (Multibanco: por transferência para o IBAN do freguês)')
                            . '. Depois de devolver, marque-o na Faturação (Configurações → Integrações).' ?></dd></div>
                    <?php endif; ?>
                </dl>
                <form method="POST" class="bva-form bva-cartao__rodape">
                    <input type="hidden" name="acao" value="atualizar_pagamento">
                    <span class="bva-nota"><?= !empty($req['pagamento_atualizado_em']) ? 'Última verificação na Faturação: ' . $h(date('d/m/Y H:i', strtotime($req['pagamento_atualizado_em']))) : 'Ainda não verificado na Faturação.' ?></span>
                    <button class="bva-botao bva-botao--suave" type="submit"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Atualizar com a Faturação</button>
                </form>
            </section>
        <?php endif; ?>
    </div>

    <aside class="bva-ficha__decidir" aria-labelledby="bva-t-decidir">
        <?php /* data-sem-aviso: aqui não há «Guardar» genérico — cada botão é uma decisão (e avisa o freguês por email) */ ?>
        <form method="POST" class="bva-form bva-decidir" data-sem-aviso>
            <h3 class="bva-cartao__titulo" id="bva-t-decidir"><i class="bi bi-check2-square" aria-hidden="true"></i> Decidir</h3>

            <?php if ($porPagar && $aberto): ?>
                <p class="bva-aviso bva-aviso--espera"><i class="bi bi-hourglass-split" aria-hidden="true"></i>
                    <span>Ainda não está pago: só pode deferir depois do pagamento. Se recusar agora, a referência deixa de valer.</span></p>
            <?php elseif ($pago && $aberto): ?>
                <p class="bva-aviso bva-aviso--ok"><i class="bi bi-check-circle" aria-hidden="true"></i>
                    <span>Pago. Se recusar, sai sozinha a nota de crédito da fatura-recibo e o valor fica por devolver ao freguês.</span></p>
            <?php elseif (!$aberto): ?>
                <p class="bva-aviso"><i class="bi bi-info-circle" aria-hidden="true"></i>
                    <span>Este pedido está «<?= $h($nomesEstado[$req['estado']] ?? $req['estado']) ?>». Ainda pode mudar a resposta ou o estado em baixo.</span></p>
            <?php endif; ?>

            <label class="bva-rotulo" for="bva-resposta">Resposta ao freguês</label>
            <textarea id="bva-resposta" name="resposta" rows="5" aria-describedby="bva-resposta-ajuda"><?= $h($req['resposta'] ?? '') ?></textarea>
            <p class="bva-ajuda" id="bva-resposta-ajuda">Segue por email com o estado. Para recusar é obrigatória: é o motivo<?= $temPagamento ? ' (também vai para a nota de crédito, se já estiver pago)' : '' ?>.</p>

            <?php if ($aberto): ?>
                <div class="bva-decidir__botoes">
                    <?php if ($podeDeferir): ?>
                        <button type="submit" name="decisao" value="deferido" class="bva-botao bva-botao--ok"><i class="bi bi-check-lg" aria-hidden="true"></i> Deferir e avisar o freguês</button>
                    <?php endif; ?>
                    <button type="submit" name="decisao" value="indeferido" class="bva-botao bva-botao--perigo"
                        onclick="var r=document.getElementById('bva-resposta');if(!r.value.trim()){r.focus();r.setAttribute('aria-invalid','true');alert('Escreva o motivo na resposta ao freguês antes de recusar.');return false;}return confirm('<?= $pago ? 'Recusar este pedido já pago? Sai a nota de crédito e o valor fica por devolver.' : 'Recusar este pedido?' ?>');">
                        <i class="bi bi-x-lg" aria-hidden="true"></i> Recusar</button>
                </div>
            <?php endif; ?>

            <div class="bva-decidir__outro">
                <label class="bva-rotulo" for="bva-estado-outro"><?= $aberto ? 'Ou mudar só o estado' : 'Mudar o estado' ?></label>
                <div class="bva-decidir__linha">
                    <select id="bva-estado-outro" name="estado_outro">
                        <?php foreach ($nomesEstado as $valorE => $nomeE):
                            if ($valorE === 'cancelado' && $req['estado'] !== 'cancelado') continue; ?>
                            <option value="<?= $h($valorE) ?>"<?= $req['estado'] === $valorE ? ' selected' : '' ?>><?= $h($nomeE) ?></option>
                        <?php endforeach; ?>
                    </select>
                    <button type="submit" name="decisao" value="outro" class="bva-botao bva-botao--suave">Guardar e avisar</button>
                </div>
            </div>
        </form>

        <?php if (!$temPagamento): /* com pagamento não se elimina: a fatura-recibo e o pagamento ficam ligados a este código */ ?>
            <p class="bva-eliminar"><a href="eliminar_requerimento.php?id=<?= (int)$req['id'] ?>" onclick="return confirm('Eliminar este pedido e os ficheiros anexados?')"><i class="bi bi-trash" aria-hidden="true"></i> Eliminar este pedido</a></p>
        <?php endif; ?>
    </aside>
</div>

<?php require_once "includes/footer.php"; ?>
