<?php
/**
 * Balcão Virtual (CORE, 07/12/2026): página de um pedido — dados do pagamento (referência Multibanco ou MB WAY), estado
 * e, depois de pago, a fatura-recibo. Abre-se pela ligação do email (código + token), sem conta.
 * O estado vem sempre da Faturação (GET /api/v1/pedidos/{id}); com o pagamento por fazer, a página pergunta de novo
 * sozinha (?estado=json) e recarrega quando muda.
 * Aspeto (07/12/2026): talão Multibanco com «Copiar» em cada valor, telemóvel com o anel dos 4 minutos do MB WAY e a
 * linha do tempo do pedido ao lado.
 */
require_once "includes/db.php";
require_once __DIR__ . "/includes/tema.php";
require_once __DIR__ . "/includes/faturacao_api.php";
require_once __DIR__ . "/includes/telefone_pais.php";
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
$dataPt = fn($d) => $d ? date('d/m/Y', strtotime($d)) : '';
$dataHoraPt = fn($d) => $d ? date('d/m/Y, H:i', strtotime($d)) : '';
$valor = $api['total'] ?? $req['valor'] ?? null;
$pagEstado = $req ? (string)($req['pagamento_estado'] ?? '') : '';
$pagAtivo = $pag && ($pag['estado'] ?? '') === 'PENDENTE';

// Telemóvel do pedido: só um número português serve para o MB WAY
[$paisPedido, $telPedido] = $req ? telefoneSeparar($req['telefone'] ?? '') : ['pt', ''];
$telMbwayPedido = $paisPedido === 'pt' ? $telPedido : '';

/** Campos escondidos de todos os formulários desta página (código + token). */
$ocultos = fn(string $acao) => '<input type="hidden" name="c" value="' . $h($req['codigo']) . '">'
    . '<input type="hidden" name="t" value="' . $h($req['token_acesso']) . '">'
    . '<input type="hidden" name="acao" value="' . $h($acao) . '">';

// ---- Linha do tempo do pedido (ok · agora · futuro · falhou · saltado) ----
$passos = [];
if ($req) {
    $passos[] = ['Pedido recebido', $dataHoraPt($req['criado_em']), 'ok'];
    $estado = $req['estado'];
    $fechado = in_array($estado, ['deferido', 'indeferido', 'concluido', 'cancelado'], true);
    $pagoOuGratis = $pagEstado === '' || in_array($pagEstado, ['PAGO', 'RECUSADO'], true);
    if ($pagEstado !== '') {
        if (in_array($pagEstado, ['PAGO', 'RECUSADO'], true)) {
            $passos[] = ['Pagamento recebido', $dataHoraPt($pag['pago_em'] ?? null), 'ok'];
        } elseif ($pagEstado === 'CANCELADO') {
            $passos[] = !empty($api['recusa']) ? ['Pagamento', 'Já não é preciso pagar', 'saltado'] : ['Pagamento', 'Não foi pago a tempo', 'falhou'];
        } else {
            $metodoTxt = ($pag['metodo'] ?? '') === 'MBWAY' ? 'MB WAY' : (($pag['metodo'] ?? '') === 'MULTIBANCO' ? 'Multibanco' : '');
            $passos[] = ['À espera do pagamento', $metodoTxt, 'agora'];
        }
    }
    if ($estado === 'cancelado' || $pagEstado === 'CANCELADO') {
        $passos[] = ['Tratamento na Junta', '', 'saltado'];
    } elseif ($fechado) {
        $passos[] = ['Tratamento na Junta', '', 'ok'];
    } elseif ($pagoOuGratis) {
        $passos[] = ['Em tratamento na Junta', !empty($req['prazo_estimado']) ? 'Prazo: ' . $req['prazo_estimado'] : 'A Junta responde por email', 'agora'];
    } else {
        $passos[] = ['Tratamento na Junta', !empty($req['prazo_estimado']) ? 'Prazo: ' . $req['prazo_estimado'] . ', depois de pago' : '', 'futuro'];
    }
    if ($estado === 'deferido') {
        $passos[] = ['Pedido aceite', '', 'ok'];
    } elseif ($estado === 'concluido') {
        $passos[] = ['Concluído', '', 'ok'];
    } elseif ($estado === 'indeferido') {
        $passos[] = ['A Junta recusou o pedido', '', 'falhou'];
    } elseif ($estado === 'cancelado' || $pagEstado === 'CANCELADO') {
        $passos[] = ['Pedido cancelado', '', 'falhou'];
    } else {
        $passos[] = ['Resposta da Junta', '', 'futuro'];
    }
    if ($pagEstado === 'RECUSADO') {
        $dev = $api['recusa']['devolucao'] ?? [];
        $passos[] = ($dev['estado'] ?? '') === 'DEVOLVIDO'
            ? ['Valor devolvido', $dataPt($dev['devolvido_em'] ?? null), 'ok']
            : ['Devolução do valor pago', 'Em curso', 'agora'];
    }
}
$passoIcone = ['ok' => 'bi-check-lg', 'agora' => 'bi-hourglass-split', 'futuro' => '', 'falhou' => 'bi-x-lg', 'saltado' => 'bi-dash-lg'];
$passoFalado = ['ok' => 'feito', 'agora' => 'passo atual', 'futuro' => 'por fazer', 'falhou' => 'não aconteceu', 'saltado' => 'não se aplica'];
?>
<link rel="stylesheet" href="/assets/css/balcao.css?v=20261207d">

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

                <?php if ($pagEstado === ''): ?>
                    <div class="balcao-estado balcao-estado--ok"><i class="bi bi-check-circle-fill" aria-hidden="true"></i>
                        <div><h2>Pedido recebido</h2><p>A Junta de Freguesia vai tratar do seu pedido e responde-lhe por email.</p></div></div>

                <?php elseif ($pagEstado === 'PAGO'): ?>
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

                <?php elseif ($pagEstado === 'RECUSADO'): ?>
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

                <?php elseif ($pagEstado === 'CANCELADO'): ?>
                    <div class="balcao-estado balcao-estado--neutro"><i class="bi bi-slash-circle" aria-hidden="true"></i>
                        <div><h2>Pedido cancelado</h2>
                            <p><?= !empty($api['recusa']) ? 'A Junta recusou o pedido antes do pagamento' . (!empty($api['recusa']['motivo']) ? ': ' . $h($api['recusa']['motivo']) : '.') . ' Já não precisa de pagar.'
                                : 'O pagamento não foi feito até ' . $h($dataPt($api['pagar_ate'] ?? null)) . '. Se ainda precisar do documento, faça um pedido novo.' ?></p></div></div>
                    <p><a class="balcao-botao" href="/balcao-virtual.php">Fazer um pedido novo</a></p>

                <?php else: /* ERRO, A_AGUARDAR_PAGAMENTO, PENDENTE */ ?>
                    <?php if ($pagAtivo && $pag['metodo'] === 'MULTIBANCO'): ?>
                        <?php $refTxt = trim(chunk_split((string)$pag['referencia'], 3, ' ')); $valorTxt = number_format((float)$pag['valor'], 2, ',', ''); ?>
                        <h2>Pague por referência Multibanco</h2>
                        <p>No multibanco ou no homebanking, escolha <strong>Pagamentos de serviços</strong> e use estes dados:</p>
                        <div class="balcao-talao">
                            <div class="balcao-talao__topo">
                                <img src="/assets/img/pagamentos/multibanco.svg" alt="Multibanco" width="114" height="24">
                                <span>Pagamento de serviços</span>
                            </div>
                            <dl class="balcao-talao__dados">
                                <?php foreach ([['Entidade', $pag['entidade'], (string)$pag['entidade']], ['Referência', $refTxt, (string)$pag['referencia']], ['Valor', balcaoEuros($pag['valor']), $valorTxt]] as [$rot, $ver, $copiar]): ?>
                                    <div class="balcao-talao__linha">
                                        <dt><?= $h($rot) ?></dt>
                                        <dd><span class="balcao-talao__valor"><?= $h($ver) ?></span>
                                            <button type="button" class="balcao-copiar" data-copiar="<?= $h($copiar) ?>" data-copiar-nome="<?= $h($rot) ?>" hidden><i class="bi bi-copy" aria-hidden="true"></i><span class="balcao-copiar__txt">Copiar</span><span class="sr-only"> (<?= $h(mb_strtolower($rot)) ?>)</span></button></dd>
                                    </div>
                                <?php endforeach; ?>
                            </dl>
                            <p class="balcao-talao__prazo"><i class="bi bi-calendar-event" aria-hidden="true"></i> Pague até <strong><?= $h($dataPt($pag['validade'] ?? $api['pagar_ate'] ?? null)) ?></strong></p>
                        </div>
                        <p class="sr-only" role="status" data-copiar-aviso></p>
                        <p class="balcao-vivo"><span class="balcao-vivo__ponto" aria-hidden="true"></span>
                            À espera do pagamento. Esta página atualiza-se sozinha (pode demorar alguns minutos depois de pagar) e a fatura-recibo segue para o seu email.</p>

                    <?php elseif ($pagAtivo && $pag['metodo'] === 'MBWAY'): ?>
                        <?php $restam = !empty($pag['validade']) ? max(0, min(240, strtotime($pag['validade']) - time())) : 240;
                              $telMbway = preg_replace('/^351#?/', '', (string)$pag['telemovel']); ?>
                        <div class="balcao-mbway">
                            <div class="balcao-mbway__tel" aria-hidden="true">
                                <div class="balcao-mbway__ecra">
                                    <img src="/assets/img/pagamentos/mbway.svg" alt="" width="67" height="28">
                                    <span class="balcao-mbway__pedido">Pedido de pagamento</span>
                                    <strong class="balcao-mbway__valor"><?= $h(balcaoEuros($pag['valor'])) ?></strong>
                                    <span class="balcao-mbway__aceitar">Aceitar</span>
                                </div>
                            </div>
                            <div class="balcao-mbway__texto">
                                <h2>Aceite o pagamento na app MB WAY</h2>
                                <p>Enviámos um pedido de <strong><?= $h(balcaoEuros($pag['valor'])) ?></strong> para o telemóvel
                                    <strong><?= $h(trim(chunk_split($telMbway, 3, ' '))) ?></strong>. Abra a app MB WAY e carregue em «Aceitar».</p>
                                <div class="balcao-anel" data-mbway-restam="<?= (int)$restam ?>" data-total="240">
                                    <svg viewBox="0 0 120 120" width="112" height="112" aria-hidden="true" focusable="false">
                                        <circle class="balcao-anel__fundo" cx="60" cy="60" r="52"></circle>
                                        <circle class="balcao-anel__progresso" cx="60" cy="60" r="52"></circle>
                                    </svg>
                                    <span class="balcao-anel__tempo" aria-hidden="true"><span data-tempo><?= intdiv($restam, 60) . ':' . str_pad((string)($restam % 60), 2, '0', STR_PAD_LEFT) ?></span><small>para aceitar</small></span>
                                    <span class="sr-only" role="status" data-tempo-falado></span>
                                </div>
                                <p class="balcao-vivo" data-mbway-espera><span class="balcao-vivo__ponto" aria-hidden="true"></span> À espera da confirmação do MB WAY…</p>
                                <div class="balcao-mbway__fim" data-mbway-expirado hidden>
                                    <p><strong>O tempo acabou.</strong> Se não chegou a aceitar, peça outra vez ou pague por referência Multibanco.</p>
                                    <div class="balcao-acoes">
                                        <form method="post" action="<?= $h(balcaoUrlPagamento($req)) ?>">
                                            <?= $ocultos('pagar') ?>
                                            <input type="hidden" name="metodo" value="MBWAY">
                                            <input type="hidden" name="telemovel_mbway" value="<?= $h($telMbway) ?>">
                                            <button type="submit" class="balcao-botao" data-a-enviar="A enviar…"><i class="bi bi-arrow-repeat" aria-hidden="true"></i> Enviar outra vez para o MB WAY</button>
                                        </form>
                                        <form method="post" action="<?= $h(balcaoUrlPagamento($req)) ?>">
                                            <?= $ocultos('pagar') ?>
                                            <input type="hidden" name="metodo" value="MULTIBANCO">
                                            <button type="submit" class="balcao-botao balcao-botao--sec" data-a-enviar="A preparar…">Pagar por referência Multibanco</button>
                                        </form>
                                    </div>
                                </div>
                            </div>
                        </div>

                    <?php else: ?>
                        <?php if ($pagEstado === 'ERRO'): ?>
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
                        <?php /* Sem JavaScript fica aberto; com JavaScript, havendo pagamento ativo, recolhe atrás de um botão
                                 (aria-expanded). Não é <details>: o avaliador da AMA penaliza campos dentro de um <details> fechado. */ ?>
                        <div class="balcao-outro" data-recolher="<?= $pagAtivo && !$aviso ? '1' : '0' ?>">
                            <h3 class="balcao-outro__titulo"><?= $pagAtivo ? 'Pagar de outra forma' : 'Escolher como pagar' ?></h3>
                            <div class="balcao-outro__corpo" id="bp-outro">
                            <form method="post" action="<?= $h(balcaoUrlPagamento($req)) ?>" class="balcao-form">
                                <?= $ocultos('pagar') ?>
                                <fieldset class="balcao-metodos">
                                    <legend>Como quer pagar? <?= marcaObrigatorio() ?></legend>
                                    <?php $sugerido = $pagAtivo   /* a pagar: sugere o outro método */
                                        ? ($pag['metodo'] === 'MBWAY' ? 'MULTIBANCO' : 'MBWAY') : (($req['pagamento_metodo'] ?? '') === 'MBWAY' ? 'MBWAY' : 'MULTIBANCO'); ?>
                                    <label class="balcao-metodo" for="bp-mb">
                                        <input type="radio" id="bp-mb" name="metodo" value="MULTIBANCO" required<?= $sugerido === 'MULTIBANCO' ? ' checked' : '' ?>>
                                        <img src="/assets/img/pagamentos/multibanco.svg" alt="" class="balcao-metodo__logo" width="133" height="28">
                                        <span class="balcao-metodo__nome">Referência Multibanco</span>
                                        <span class="balcao-metodo__nota">No multibanco ou no homebanking.</span>
                                    </label>
                                    <label class="balcao-metodo" for="bp-mbway">
                                        <input type="radio" id="bp-mbway" name="metodo" value="MBWAY"<?= $sugerido === 'MBWAY' ? ' checked' : '' ?>>
                                        <img src="/assets/img/pagamentos/mbway.svg" alt="" class="balcao-metodo__logo" width="67" height="28">
                                        <span class="balcao-metodo__nome">MB WAY</span>
                                        <span class="balcao-metodo__nota">Aceita na app, em 4 minutos.</span>
                                    </label>
                                </fieldset>
                                <div class="campo" id="bv-mbway-campo">
                                    <?= rotulo('bp-telemovel', 'Telemóvel do MB WAY', false) ?>
                                    <input type="tel" id="bp-telemovel" name="telemovel_mbway" maxlength="20" inputmode="tel" autocomplete="tel-national" aria-describedby="bp-telemovel-ajuda" value="<?= $h($telMbwayPedido) ?>">
                                    <p class="balcao-ajuda" id="bp-telemovel-ajuda">Número português com a app MB WAY (9 algarismos).</p>
                                </div>
                                <button type="submit" class="balcao-botao" data-a-enviar="A preparar…">Pagar <?= $h(balcaoEuros($valor)) ?></button>
                            </form>
                            </div>
                        </div>
                        <?php if ($pagAtivo): /* só quando há alguma coisa para pagar */ ?>
                        <form method="post" action="<?= $h(balcaoUrlPagamento($req)) ?>" class="balcao-atualizar">
                            <?= $ocultos('atualizar') ?>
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
                    <?php if ($valor !== null): ?><dt>Valor</dt><dd><?= $h(balcaoEuros($valor)) ?></dd><?php endif; ?>
                </dl>
                <h3>Em que ponto está</h3>
                <ol class="balcao-linha">
                    <?php foreach ($passos as [$titulo, $detalhe, $tipo]): ?>
                        <li class="balcao-linha__passo balcao-linha__passo--<?= $h($tipo) ?>"<?= $tipo === 'agora' ? ' aria-current="step"' : '' ?>>
                            <span class="balcao-linha__marca" aria-hidden="true"><?php if ($passoIcone[$tipo]): ?><i class="bi <?= $h($passoIcone[$tipo]) ?>"></i><?php endif; ?></span>
                            <span class="balcao-linha__texto"><span class="balcao-linha__titulo"><?= $h($titulo) ?></span><span class="sr-only"> (<?= $h($passoFalado[$tipo]) ?>)</span>
                                <?php if ($detalhe !== ''): ?><span class="balcao-linha__detalhe"><?= $h($detalhe) ?></span><?php endif; ?></span>
                        </li>
                    <?php endforeach; ?>
                </ol>
                <?php if ($pagEstado === 'PAGO' && !empty($api['documento'])): ?>
                    <p class="balcao-nota"><a href="<?= $h($api['documento']['ligacao']) ?>" target="_blank" rel="noopener">Fatura-recibo <?= $h($api['documento']['numero']) ?><span class="sr-only"> (abre numa nova janela)</span></a></p>
                <?php endif; ?>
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

<script src="/assets/js/balcao.js?v=20261207c" defer></script>
<?php require_once "includes/footer.php"; ?>
