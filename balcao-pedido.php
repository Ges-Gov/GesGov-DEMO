<?php
/**
 * Balcão Virtual (CORE, 07/12/2026): página de um pedido — dados do pagamento (referência Multibanco ou MB WAY), estado
 * e, depois de pago, a fatura-recibo. Abre-se pela ligação do email (código + token), sem conta.
 * O estado vem sempre da Faturação (GET /api/v1/pedidos/{id}); com o pagamento por fazer, a página pergunta de novo
 * sozinha (?estado=json) e recarrega quando muda.
 */
require_once "includes/db.php";
require_once __DIR__ . "/includes/tema.php";
require_once __DIR__ . "/includes/faturacao_api.php";
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

$codigo = (string)($_GET['c'] ?? $_POST['c'] ?? '');
$token = (string)($_GET['t'] ?? $_POST['t'] ?? '');
$req = null;
if ($codigo !== '' && $token !== '') {
    $s = $pdo->prepare("SELECT r.*, d.prazo_estimado FROM requerimentos r LEFT JOIN balcao_documentos d ON d.id = r.documento_balcao_id WHERE r.codigo = ?");
    $s->execute([$codigo]);
    $req = $s->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($req && (empty($req['token_acesso']) || !hash_equals((string)$req['token_acesso'], $token))) {
        $req = null;
    }
}

/** Assinatura do estado (a página recarrega quando muda). */
function balcaoAssinatura(array $req): string
{
    $api = balcaoDados($req)['api'] ?? [];
    return md5(json_encode([$req['estado'], $req['pagamento_estado'], $api['pagamento']['estado'] ?? null, $api['pagamento']['referencia'] ?? null,
        $api['pagamento']['telemovel'] ?? null, $api['documento']['numero'] ?? null, $api['recusa']['devolucao']['estado'] ?? null]));
}

$porPagar = $req && in_array($req['pagamento_estado'], ['A_AGUARDAR_PAGAMENTO', 'PENDENTE'], true);

if ($req && isset($_GET['estado'])) {
    if ($porPagar || $req['pagamento_estado'] === 'PAGO') {
        $req = balcaoAtualizarPagamento($pdo, $req);
    }
    header('Content-Type: application/json');
    header('Cache-Control: no-store');
    echo json_encode(['chave' => balcaoAssinatura($req)]);
    exit;
}

$erros = [];
if ($req && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? '';
    $voltar = balcaoUrlPagamento($req);
    if ($acao === 'pagar' && in_array($req['pagamento_estado'], ['ERRO', 'A_AGUARDAR_PAGAMENTO', 'PENDENTE'], true) && !in_array($req['estado'], ['indeferido', 'cancelado'], true)) {
        $metodo = ($_POST['metodo'] ?? '') === 'MBWAY' ? 'MBWAY' : 'MULTIBANCO';
        $numero = null;
        if ($metodo === 'MBWAY') {
            $numero = trim((string)($_POST['telemovel_mbway'] ?? ''));
            $numero = telemovelMbway($numero !== '' ? $numero : (string)$req['telefone']);   // em branco: o telemóvel do pedido
            if (!$numero) {
                $_SESSION['balcao_aviso'] = 'Indique o telemóvel português que tem a app MB WAY (9 algarismos, ex.: 912 345 678).';
                header('Location: ' . $voltar . '#pagamento');
                exit;
            }
        }
        $r = balcaoPedirPagamento($pdo, $req, $metodo, $numero);
        if ($r['erro']) {
            $_SESSION['balcao_aviso'] = $r['erro'];
        }
    } elseif ($acao === 'atualizar') {
        balcaoAtualizarPagamento($pdo, $req, true);
    }
    header('Location: ' . $voltar . '#pagamento');
    exit;
}

if ($req && ($porPagar || ($req['pagamento_estado'] === 'PAGO' && !empty(balcaoDados($req)['api']['pago_sem_documento'])) || $req['pagamento_estado'] === 'RECUSADO')) {
    $req = balcaoAtualizarPagamento($pdo, $req);
    $porPagar = in_array($req['pagamento_estado'], ['A_AGUARDAR_PAGAMENTO', 'PENDENTE'], true);
}
$aviso = $_SESSION['balcao_aviso'] ?? null;
unset($_SESSION['balcao_aviso']);

$meta_titulo = $req ? 'Pedido ' . $req['codigo'] : 'Pedido não encontrado';
if (!$req) {
    http_response_code(404);
}
header('Cache-Control: no-store');
require_once "includes/header.php";
$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
$api = $req ? (balcaoDados($req)['api'] ?? []) : [];
$pag = $api['pagamento'] ?? null;
[$rotuloPag, $classePag] = $req ? balcaoEstadoPagamento($req) : ['', ''];
$estadosPedido = ['pendente' => 'Recebido', 'em_analise' => 'Em análise', 'deferido' => 'Deferido', 'indeferido' => 'Recusado', 'concluido' => 'Concluído', 'cancelado' => 'Cancelado'];
$dataPt = fn($d) => $d ? date('d/m/Y', strtotime($d)) : '';
$valor = $api['total'] ?? $req['valor'] ?? null;
?>
<link rel="stylesheet" href="/assets/css/balcao.css?v=20261207">

<section class="balcao-hero">
    <div class="container">
        <span class="balcao-kicker">Balcão Virtual</span>
        <h1><?= $req ? 'Pedido ' . $h($req['codigo']) : 'Pedido não encontrado' ?></h1>
        <p><?= $req ? $h($req['tipo']) : 'A ligação está incompleta ou já não é válida. Use a ligação que recebeu por email.' ?></p>
    </div>
</section>

<section class="balcao-shell">
    <div class="container">
<?php if (!$req): ?>
        <div class="balcao-card"><p>Se precisar de ajuda, contacte a Junta de Freguesia e indique o código do pedido.</p>
            <p><a class="balcao-botao" href="/balcao-virtual.php">Ir para o Balcão Virtual</a></p></div>
<?php else: ?>
        <div class="balcao-grelha">
            <div class="balcao-card" id="pagamento"
                 <?php if ($porPagar): ?>data-acompanhar="<?= $h(balcaoUrlPagamento($req) . '&estado=1') ?>" data-chave="<?= $h(balcaoAssinatura($req)) ?>"
                 data-intervalo="<?= ($pag['metodo'] ?? '') === 'MBWAY' ? 4000 : 20000 ?>"<?php endif; ?>>

                <?php if ($aviso): ?><div class="balcao-alerta balcao-alerta--erro" role="alert"><?= $h($aviso) ?></div><?php endif; ?>

                <?php if ($req['pagamento_estado'] === null || $req['pagamento_estado'] === ''): ?>
                    <div class="balcao-estado balcao-estado--ok"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                        <div><h2>Pedido recebido</h2><p>A Junta de Freguesia vai tratar do seu pedido e responde-lhe por email.</p></div></div>

                <?php elseif ($req['pagamento_estado'] === 'PAGO'): ?>
                    <div class="balcao-estado balcao-estado--ok"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                        <div><h2>Pagamento recebido</h2>
                            <p>Obrigado. A Junta de Freguesia já pode tratar do seu pedido e responde-lhe por email.</p></div></div>
                    <?php if (!empty($api['documento'])): ?>
                        <p><a class="balcao-botao" href="<?= $h($api['documento']['ligacao']) ?>" target="_blank" rel="noopener">
                            <i class="bi bi-receipt" aria-hidden="true"></i> Ver a fatura-recibo <?= $h($api['documento']['numero']) ?><span class="sr-only"> (abre numa nova janela)</span></a></p>
                        <p class="balcao-nota">A fatura-recibo também seguiu para o seu email.</p>
                    <?php else: ?>
                        <p class="balcao-nota">A fatura-recibo está a ser emitida e segue para o seu email.</p>
                    <?php endif; ?>

                <?php elseif ($req['pagamento_estado'] === 'RECUSADO'): ?>
                    <?php $rec = $api['recusa'] ?? []; $dev = $rec['devolucao'] ?? []; ?>
                    <div class="balcao-estado balcao-estado--erro"><i class="bi bi-x-circle-fill" aria-hidden="true"></i>
                        <div><h2>A Junta recusou o pedido</h2>
                            <?php if (!empty($rec['motivo'])): ?><p>Motivo: <?= $h($rec['motivo']) ?></p><?php endif; ?></div></div>
                    <?php if (($dev['estado'] ?? '') === 'DEVOLVIDO'): ?>
                        <p>O valor pago (<?= $h(balcaoEuros($dev['valor'])) ?>) foi-lhe devolvido em <?= $h($dataPt($dev['devolvido_em'])) ?>.</p>
                    <?php else: ?>
                        <p>A Junta vai devolver-lhe o valor pago (<?= $h(balcaoEuros($dev['valor'] ?? $valor)) ?>).
                            <?= ($dev['metodo'] ?? '') === 'MBWAY' ? 'A devolução é feita para o MB WAY de onde pagou.' : 'Como pagou por Multibanco, a devolução é por transferência bancária: a Junta vai pedir-lhe o IBAN.' ?></p>
                    <?php endif; ?>
                    <?php if (!empty($rec['nota_credito'])): ?>
                        <p><a href="<?= $h($rec['nota_credito']['ligacao']) ?>" target="_blank" rel="noopener">Nota de crédito <?= $h($rec['nota_credito']['numero']) ?><span class="sr-only"> (abre numa nova janela)</span></a>
                            <?php if (!empty($api['documento'])): ?> · <a href="<?= $h($api['documento']['ligacao']) ?>" target="_blank" rel="noopener">fatura-recibo <?= $h($api['documento']['numero']) ?><span class="sr-only"> (abre numa nova janela)</span></a><?php endif; ?></p>
                    <?php endif; ?>

                <?php elseif ($req['pagamento_estado'] === 'CANCELADO'): ?>
                    <div class="balcao-estado balcao-estado--neutro"><i class="bi bi-slash-circle" aria-hidden="true"></i>
                        <div><h2>Pedido cancelado</h2>
                            <p><?= !empty($api['recusa']) ? 'A Junta recusou o pedido antes do pagamento' . (!empty($api['recusa']['motivo']) ? ': ' . $h($api['recusa']['motivo']) : '.') . ' Já não precisa de pagar.'
                                : 'O pagamento não foi feito até ' . $h($dataPt($api['pagar_ate'] ?? null)) . '. Se ainda precisar do documento, faça um pedido novo.' ?></p></div></div>
                    <p><a class="balcao-botao" href="/balcao-virtual.php">Fazer um pedido novo</a></p>

                <?php else: /* ERRO, A_AGUARDAR_PAGAMENTO, PENDENTE */ ?>
                    <?php if ($pag && ($pag['estado'] ?? '') === 'PENDENTE' && $pag['metodo'] === 'MULTIBANCO'): ?>
                        <h2>Pague por referência Multibanco</h2>
                        <p>No multibanco ou no homebanking, escolha «Pagamentos de serviços» e use estes dados:</p>
                        <dl class="balcao-ref">
                            <div><dt>Entidade</dt><dd><?= $h($pag['entidade']) ?></dd></div>
                            <div><dt>Referência</dt><dd><?= $h(trim(chunk_split((string)$pag['referencia'], 3, ' '))) ?></dd></div>
                            <div><dt>Valor</dt><dd><?= $h(balcaoEuros($pag['valor'])) ?></dd></div>
                        </dl>
                        <p><button type="button" class="balcao-botao balcao-botao--sec" data-copiar="<?= $h($pag['referencia']) ?>">
                            <i class="bi bi-clipboard" aria-hidden="true"></i> Copiar a referência</button>
                            <span class="balcao-copiado" role="status"></span></p>
                        <p class="balcao-nota">Pague até <?= $h($dataPt($pag['validade'] ?? $api['pagar_ate'] ?? null)) ?>. Depois de pagar, esta página atualiza-se sozinha
                            (pode demorar alguns minutos) e recebe a fatura-recibo por email.</p>
                        <p class="sr-only" role="status" aria-live="polite" data-estado-vivo>A aguardar o pagamento.</p>

                    <?php elseif ($pag && ($pag['estado'] ?? '') === 'PENDENTE' && $pag['metodo'] === 'MBWAY'): ?>
                        <div class="balcao-estado balcao-estado--aviso"><span class="balcao-girar" aria-hidden="true"></span>
                            <div><h2>Aceite o pagamento na app MB WAY</h2>
                                <p>Enviámos um pedido de <?= $h(balcaoEuros($pag['valor'])) ?> para o telemóvel
                                    <?= $h(preg_replace('/^351#?(\d{3})(\d{3})(\d{3})$/', '$1 $2 $3', (string)$pag['telemovel'])) ?>.
                                    Abra a app MB WAY e aceite em 4 minutos.</p></div></div>
                        <p class="balcao-nota" role="status" aria-live="polite" data-estado-vivo>A aguardar a confirmação do MB WAY…</p>

                    <?php else: ?>
                        <?php if ($req['pagamento_estado'] === 'ERRO'): ?>
                            <h2>Falta o pagamento</h2>
                            <p>O seu pedido foi registado, mas não foi possível preparar o pagamento. Escolha como quer pagar e tente de novo.</p>
                        <?php elseif (($req['pagamento_metodo'] ?? '') === 'MBWAY'): ?>
                            <h2>O pagamento MB WAY não foi concluído</h2>
                            <p>O pedido MB WAY expirou ou foi recusado na app. Pode tentar outra vez ou pagar por referência Multibanco.</p>
                        <?php else: ?>
                            <h2>Falta o pagamento</h2>
                            <p>Escolha como quer pagar.</p>
                        <?php endif; ?>
                    <?php endif; ?>

                    <?php if (!in_array($req['estado'], ['indeferido', 'cancelado'], true)): ?>
                        <?php $outraForma = $pag && ($pag['estado'] ?? '') === 'PENDENTE'; ?>
                        <?php /* Sem JavaScript fica aberto; com JavaScript, havendo pagamento ativo, recolhe atrás de um botão
                                 (aria-expanded). Não é <details>: o avaliador da AMA penaliza campos dentro de um <details> fechado. */ ?>
                        <div class="balcao-outro" data-recolher="<?= $outraForma && !$aviso ? '1' : '0' ?>">
                            <h3 class="balcao-outro__titulo"><?= $outraForma ? 'Pagar de outra forma' : 'Escolher como pagar' ?></h3>
                            <div class="balcao-outro__corpo" id="bp-outro">
                            <form method="post" action="<?= $h(balcaoUrlPagamento($req)) ?>" class="balcao-form">
                                <input type="hidden" name="c" value="<?= $h($req['codigo']) ?>">
                                <input type="hidden" name="t" value="<?= $h($req['token_acesso']) ?>">
                                <input type="hidden" name="acao" value="pagar">
                                <fieldset class="balcao-metodos">
                                    <legend>Como quer pagar? <?= marcaObrigatorio() ?></legend>
                                    <?php $sugerido = ($pag && ($pag['estado'] ?? '') === 'PENDENTE')   /* a pagar: sugere o outro método */
                                        ? ($pag['metodo'] === 'MBWAY' ? 'MULTIBANCO' : 'MBWAY') : (($req['pagamento_metodo'] ?? '') === 'MBWAY' ? 'MBWAY' : 'MULTIBANCO'); ?>
                                    <label class="balcao-metodo" for="bp-mb"><input type="radio" id="bp-mb" name="metodo" value="MULTIBANCO" required<?= $sugerido === 'MULTIBANCO' ? ' checked' : '' ?>>
                                        <span><span class="negrito">Referência Multibanco</span></span></label>
                                    <label class="balcao-metodo" for="bp-mbway"><input type="radio" id="bp-mbway" name="metodo" value="MBWAY"<?= $sugerido === 'MBWAY' ? ' checked' : '' ?>>
                                        <span><span class="negrito">MB WAY</span></span></label>
                                </fieldset>
                                <div class="campo" id="bv-mbway-campo">
                                    <?= rotulo('bp-telemovel', 'Telemóvel com MB WAY', false) ?>
                                    <input type="tel" id="bp-telemovel" name="telemovel_mbway" maxlength="20" inputmode="tel" autocomplete="tel" value="<?= $h($req['telefone']) ?>">
                                </div>
                                <button type="submit" class="balcao-botao" data-a-enviar="A preparar…">Pagar <?= $h(balcaoEuros($valor)) ?></button>
                            </form>
                            </div>
                        </div>
                        <?php if ($pag && ($pag['estado'] ?? '') === 'PENDENTE'): /* só quando há alguma coisa para pagar */ ?>
                        <form method="post" action="<?= $h(balcaoUrlPagamento($req)) ?>" class="balcao-atualizar">
                            <input type="hidden" name="c" value="<?= $h($req['codigo']) ?>">
                            <input type="hidden" name="t" value="<?= $h($req['token_acesso']) ?>">
                            <input type="hidden" name="acao" value="atualizar">
                            <button type="submit" class="balcao-botao balcao-botao--sec"><i class="bi bi-arrow-clockwise" aria-hidden="true"></i> Já paguei: atualizar</button>
                        </form>
                        <?php endif; ?>
                    <?php endif; ?>
                <?php endif; ?>
            </div>

            <div class="balcao-lado">
                <h2 class="titulo-h3">O seu pedido</h2>
                <dl class="balcao-doc__dados">
                    <dt>Código</dt><dd><?= $h($req['codigo']) ?></dd>
                    <dt>Documento</dt><dd><?= $h($req['tipo']) ?></dd>
                    <dt>Data</dt><dd><?= $h(date('d/m/Y H:i', strtotime($req['criado_em']))) ?></dd>
                    <?php if ($valor !== null): ?><dt>Valor</dt><dd><?= $h(balcaoEuros($valor)) ?></dd><?php endif; ?>
                    <?php if ($req['pagamento_estado'] !== null && $req['pagamento_estado'] !== ''): ?>
                        <dt>Pagamento</dt><dd><span class="balcao-etq balcao-etq--<?= $h($classePag) ?>"><?= $h($rotuloPag) ?></span></dd>
                    <?php endif; ?>
                    <dt>Estado</dt><dd><?= $h($estadosPedido[$req['estado']] ?? $req['estado']) ?></dd>
                    <?php if (!empty($req['prazo_estimado'])): ?><dt>Prazo</dt><dd><?= $h($req['prazo_estimado']) ?><?= $porPagar ? ', depois de pago' : '' ?></dd><?php endif; ?>
                </dl>
                <?php if (!empty($req['resposta'])): ?>
                    <h3>Resposta da Junta</h3>
                    <?= function_exists('textoParagrafos') ? textoParagrafos($req['resposta']) : '<p>' . nl2br($h($req['resposta'])) . '</p>' ?>
                <?php endif; ?>
                <p class="balcao-nota">Guarde esta página: a ligação também está no email que recebeu.</p>
            </div>
        </div>
<?php endif; ?>
    </div>
</section>

<script src="/assets/js/balcao.js?v=20261207" defer></script>
<?php require_once "includes/footer.php"; ?>
