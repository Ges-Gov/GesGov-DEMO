<?php
/**
 * Balcão Virtual (CORE, 07/12/2026): o freguês pede um documento e, se tiver taxa, paga logo por referência Multibanco
 * ou MB WAY. A taxa e o pagamento são da Faturação GesGov da junta (includes/faturacao_api.php); o pedido fica em
 * `requerimentos` e trata-se no backoffice como os outros. Só aparece com tema_config.balcao_virtual_ativo = 1.
 *
 * balcao-virtual.php                  lista dos documentos que se podem pedir
 * balcao-virtual.php?documento=ID     formulário do pedido → balcao-pedido.php (referência MB / MB WAY / estado)
 */
require_once "includes/db.php";
require_once __DIR__ . "/includes/seguranca.php";   // nomes aleatórios e verificação dos anexos (09/12/2026)
require_once __DIR__ . "/includes/tema.php";
require_once __DIR__ . "/includes/validacao.php";
require_once __DIR__ . "/includes/faturacao_api.php";
require_once __DIR__ . "/includes/telefone_pais.php";
if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}

/** Ícone da lista, pelo nome do documento (Bootstrap Icons). */
function balcaoIconeDocumento(string $nome): string
{
    $n = mb_strtolower(iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $nome) ?: $nome);
    foreach (['atestado' => 'bi-house-door', 'residencia' => 'bi-house-door', 'certid' => 'bi-patch-check', 'prova de vida' => 'bi-person-check',
              'licen' => 'bi-card-checklist', 'alug' => 'bi-calendar-event', 'reserva' => 'bi-calendar-event', 'tenda' => 'bi-calendar-event',
              'animal' => 'bi-heart', 'canin' => 'bi-heart', 'cemit' => 'bi-flower1', 'declara' => 'bi-file-earmark-text'] as $chave => $icone) {
        if (str_contains($n, $chave)) return $icone;
    }
    return 'bi-file-earmark-text';
}

$ativo = balcaoAtivo();
$documentos = [];
$doc = null;
if ($ativo) {
    try {
        $documentos = $pdo->query("SELECT * FROM balcao_documentos WHERE ativo = 1 ORDER BY ordem, nome")->fetchAll(PDO::FETCH_ASSOC);
    } catch (Throwable $e) {
        $documentos = [];
    }
    // O preço mostrado é o que está em vigor na Faturação (é esse que se paga); a cópia na BD só serve sem ligação
    $taxasEmVigor = faturacaoLigada() ? faturacaoTaxas() : [];
    foreach ($documentos as &$d) {
        if (!empty($d['taxa_codigo']) && isset($taxasEmVigor[$d['taxa_codigo']])) {
            $d['taxa_valor'] = $taxasEmVigor[$d['taxa_codigo']]['valor'];
        }
    }
    unset($d);
    $docId = (int)($_POST['documento'] ?? $_GET['documento'] ?? 0);
    foreach ($documentos as $d) {
        if ((int)$d['id'] === $docId) $doc = $d;
    }
}
$comTaxa = $doc && !empty($doc['taxa_codigo']);

$cidadao = null;
if (!empty($_SESSION['cidadao_id'])) {
    $s = $pdo->prepare("SELECT * FROM cidadaos WHERE id = ? AND ativo = 1");
    $s->execute([$_SESSION['cidadao_id']]);
    $cidadao = $s->fetch(PDO::FETCH_ASSOC) ?: null;
}

[$paisConta, $telConta] = telefoneSeparar($cidadao['telefone'] ?? '');
$campos = ['nome' => $cidadao['nome'] ?? '', 'email' => $cidadao['email'] ?? '', 'telefone' => $telConta, 'telefone_pais' => $paisConta, 'nif' => '',
    'mensagem' => '', 'metodo' => '', 'telemovel_mbway' => ''];
$errosCampo = [];
$erro = '';

if (empty($_SESSION['balcao_token'])) {
    $_SESSION['balcao_token'] = bin2hex(random_bytes(16));
}

if ($ativo && $doc && $_SERVER['REQUEST_METHOD'] === 'POST') {
    foreach ($campos as $k => $v) {
        $campos[$k] = trim(mb_scrub((string)($_POST[$k] ?? ''), 'UTF-8'));   // texto que não é UTF-8 não pode partir o INSERT
    }
    if ($cidadao) {   // com sessão, nome e email vêm da conta
        $campos['nome'] = $cidadao['nome'];
        $campos['email'] = $cidadao['email'];
    }
    $campos['nif'] = preg_replace('/\s+/', '', $campos['nif']);
    $campos['telefone_pais'] = telefonePaisPedido($campos['telefone_pais']);
    $telefoneCompleto = telefoneJuntar($campos['telefone_pais'], $campos['telefone']);   // «935251558» ou «+447700900123»
    $autorizaSms = !empty($_POST['autoriza_sms']);
    $consentimento = !empty($_POST['consentimento']);

    if ($campos['nome'] === '') $errosCampo['nome'] = 'Indique o seu nome completo.';
    elseif (mb_strlen($campos['nome']) > 150) $errosCampo['nome'] = 'O nome é demasiado longo (máximo 150 carateres).';
    if ($campos['email'] === '') $errosCampo['email'] = 'Indique o seu email (ex.: nome@exemplo.pt): é para lá que segue a resposta' . ($comTaxa ? ' e a fatura-recibo.' : '.');
    elseif (!emailValido($campos['email'])) $errosCampo['email'] = 'Indique um email válido e que exista (ex.: nome@exemplo.pt).';
    if ($campos['telefone'] === '') $errosCampo['telefone'] = 'Indique o seu número de telemóvel (ex.: 912 345 678).';
    elseif (!telefoneValido($telefoneCompleto, true)) $errosCampo['telefone'] = $campos['telefone_pais'] === 'pt' && !str_starts_with(telefoneLimpo($campos['telefone']), '+')
        ? 'Indique um número de telemóvel português válido: 9 algarismos, a começar por 9 (ex.: 912 345 678). Se for de outro país, escolha o país na bandeira.'
        : 'Indique um número de telemóvel válido para o país escolhido na bandeira.';
    if ($campos['nif'] !== '' && !nifValido($campos['nif'])) $errosCampo['nif'] = 'O NIF não é válido: confirme os 9 algarismos (ou deixe em branco para a fatura-recibo sair sem NIF).';
    if ($comTaxa && (float)$doc['taxa_valor'] >= 1000 && $campos['nif'] === '') $errosCampo['nif'] = 'Para pagamentos de 1 000 € ou mais, indique o seu NIF (a lei obriga a que conste da fatura).';
    if (mb_strlen($campos['mensagem']) > 3000) $errosCampo['mensagem'] = 'As observações são demasiado longas (máximo 3000 carateres).';
    if ($comTaxa) {
        if (!in_array($campos['metodo'], ['MULTIBANCO', 'MBWAY'], true)) $errosCampo['metodo'] = 'Escolha como quer pagar: referência Multibanco ou MB WAY.';
        elseif ($campos['metodo'] === 'MBWAY') {
            $numero = $campos['telemovel_mbway'] !== '' ? $campos['telemovel_mbway'] : $telefoneCompleto;
            if (!telemovelMbway($numero)) $errosCampo['telemovel_mbway'] = 'Indique o telemóvel português que tem a app MB WAY (9 algarismos, ex.: 912 345 678). O MB WAY só funciona com números portugueses.';
        }
    }
    if (!$consentimento) $errosCampo['consentimento'] = 'Para enviar o pedido, aceite o tratamento dos seus dados (caixa no fim do formulário).';

    $envios = array_filter($_SESSION['balcao_envios'] ?? [], fn($t) => $t > time() - 3600);
    $tokenEnviado = (string)($_POST['token'] ?? '');
    if ($tokenEnviado !== '' && isset($_SESSION['balcao_usados'][$tokenEnviado])) {
        // O mesmo formulário outra vez (duplo clique, F5, «voltar»): não cria um segundo pedido nem uma segunda referência
        header('Location: ' . $_SESSION['balcao_usados'][$tokenEnviado]);
        exit;
    }
    if (!hash_equals($_SESSION['balcao_token'], $tokenEnviado)) {
        $erro = 'A sessão expirou. Volte a carregar a página e tente de novo.';
    } elseif (trim((string)($_POST['website'] ?? '')) !== '') {
        $erro = 'Não foi possível enviar o pedido.';   // robô
    } elseif ($errosCampo) {
        // junto a cada campo e no resumo do topo
    } elseif (count($envios) >= 10) {
        $erro = 'Já fez vários pedidos na última hora. Tente mais tarde ou contacte a Junta.';
    } else {
        do {
            $codigo = 'REQ-' . date('Y') . '-' . strtoupper(substr(bin2hex(random_bytes(4)), 0, 6));
            $s = $pdo->prepare("SELECT id FROM requerimentos WHERE codigo = ?");
            $s->execute([$codigo]);
        } while ($s->fetch());
        $token = bin2hex(random_bytes(20));
        $pdo->prepare("INSERT INTO requerimentos (cidadao_id, codigo, nome, email, telefone, tipo, assunto, mensagem, documento_balcao_id, nif, valor,
                       token_acesso, pagamento_dados) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
            ->execute([$cidadao['id'] ?? null, $codigo, $campos['nome'], $campos['email'], $telefoneCompleto, $doc['nome'], $doc['nome'],
                $campos['mensagem'], $doc['id'], $campos['nif'] ?: null, $comTaxa ? $doc['taxa_valor'] : null, $token,
                $comTaxa ? json_encode(['taxa_codigo' => $doc['taxa_codigo'], 'autoriza_sms' => $autorizaSms]) : null]);
        $reqId = (int)$pdo->lastInsertId();

        // Anexos (opcionais), como nos Requerimentos Online
        if (!empty($_FILES['ficheiros']['name'][0])) {
            $permitidas = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx'];
            $pasta = __DIR__ . '/assets/docs/requerimentos/';
            if (!is_dir($pasta)) mkdir($pasta, 0755, true);
            foreach ($_FILES['ficheiros']['tmp_name'] as $i => $tmp) {
                $original = (string)($_FILES['ficheiros']['name'][$i] ?? '');
                $ext = ($original === '' || $i >= 5) ? null : ficheiroEnviadoValido($tmp, $original, (int)($_FILES['ficheiros']['size'][$i] ?? 0), $permitidas);   // pelo conteúdo, até 10 MB, no máximo 5 (09/12/2026)
                if ($ext === null) continue;
                $novo = nomeFicheiroAleatorio('req', $ext);   // nome impossível de adivinhar; só abre pelo backoffice (09/12/2026)
                if (move_uploaded_file($tmp, $pasta . $novo)) {
                    $pdo->prepare("INSERT INTO requerimentos_ficheiros (requerimento_id, ficheiro, nome_original) VALUES (?, ?, ?)")->execute([$reqId, $novo, $original]);
                }
            }
        }
        $envios[] = time();
        $_SESSION['balcao_envios'] = $envios;
        // Formulário de uso único: o token gasto passa a apontar para este pedido (a sessão fica trancada até ao fim
        // deste pedido, por isso um duplo clique só é tratado depois daqui e cai no redirecionamento lá de cima)
        $_SESSION['balcao_usados'] = array_slice(($_SESSION['balcao_usados'] ?? []) + [$tokenEnviado => balcaoUrlPagamento(['codigo' => $codigo, 'token_acesso' => $token])], -10, null, true);
        $_SESSION['balcao_token'] = bin2hex(random_bytes(16));

        $s = $pdo->prepare("SELECT * FROM requerimentos WHERE id = ?");
        $s->execute([$reqId]);
        $req = $s->fetch(PDO::FETCH_ASSOC);
        $avisoPagamento = null;
        if ($comTaxa) {
            $r = balcaoPedirPagamento($pdo, $req, $campos['metodo'], telemovelMbway($campos['telemovel_mbway'] !== '' ? $campos['telemovel_mbway'] : $telefoneCompleto));
            $req = $r['req'];
            $avisoPagamento = $r['erro'];
        }

        // Emails: à junta (novo pedido) e ao freguês (código e ligação para acompanhar)
        try {
            require_once __DIR__ . '/includes/config.php';
            require_once __DIR__ . '/includes/mail_helper.php';
            $h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
            $ligacao = (($_SERVER['HTTPS'] ?? '') === 'on' ? 'https://' : 'http://') . ($_SERVER['HTTP_HOST'] ?? '') . balcaoUrlPagamento($req);
            $emailJunta = siteConfig('email_notificacoes', siteConfig('email'));
            if (!empty($emailJunta)) {
                enviarEmailSistema($emailJunta, 'Novo pedido no Balcão Virtual: ' . $doc['nome'],
                    "<h2>Novo pedido no Balcão Virtual</h2><p><strong>Código:</strong> {$h($codigo)}<br><strong>Documento:</strong> {$h($doc['nome'])}<br>"
                    . "<strong>Nome:</strong> {$h($campos['nome'])}<br><strong>Email:</strong> {$h($campos['email'])}<br><strong>Telemóvel:</strong> {$h(telefoneMostrar($telefoneCompleto))}</p>"
                    . ($comTaxa ? '<p>Tem taxa de ' . $h(balcaoEuros($doc['taxa_valor'])) . ': trate-o depois de pago (o backoffice mostra o estado do pagamento).</p>' : '')
                    . ($campos['mensagem'] !== '' ? '<p><strong>Observações:</strong><br>' . nl2br($h($campos['mensagem'])) . '</p>' : ''));
            }
            enviarEmailSistema($campos['email'], 'Pedido recebido: ' . $doc['nome'],
                "<p>Olá {$h($campos['nome'])},</p><p>Recebemos o seu pedido de <strong>{$h($doc['nome'])}</strong> com o código <strong>{$h($codigo)}</strong>.</p>"
                . ($comTaxa ? '<p>Para a Junta o tratar, falta o pagamento de ' . $h(balcaoEuros($doc['taxa_valor'])) . '. Veja os dados do pagamento e acompanhe o pedido aqui:</p>'
                    : '<p>Pode acompanhar o pedido aqui:</p>')
                . "<p><a href=\"{$h($ligacao)}\">{$h($ligacao)}</a></p><p><strong>" . $h(siteConfig('nome_site')) . '</strong></p>');
        } catch (Throwable $e) {
            error_log('balcao-virtual: email falhou: ' . $e->getMessage());
        }

        if ($avisoPagamento) {
            $_SESSION['balcao_aviso'] = $avisoPagamento;
        }
        header('Location: ' . balcaoUrlPagamento($req));
        exit;
    }
}

$meta_titulo = $doc ? $doc['nome'] . ' — Balcão Virtual' : 'Balcão Virtual';
$meta_descricao = 'Peça documentos à Junta de Freguesia online e pague por referência Multibanco ou MB WAY.';
require_once "includes/header.php";
$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
?>
<link rel="stylesheet" href="/assets/css/balcao.css?v=20261207d">

<section class="balcao-hero">
    <div class="container">
        <span class="balcao-kicker">Junta Virtual</span>
        <h1><?= $doc ? $h($doc['nome']) : 'Balcão Virtual' ?></h1>
        <p><?= $doc ? 'Preencha o pedido. ' . ($comTaxa ? 'No fim, paga logo por referência Multibanco ou MB WAY e recebe a fatura-recibo por email.' : 'Este documento não tem custos.')
            : 'Peça documentos à Junta de Freguesia sem sair de casa. Quando o documento tem taxa, paga logo por referência Multibanco ou MB WAY.' ?></p>
    </div>
</section>

<section class="balcao-shell">
    <div class="container">
<?php if (!$ativo): ?>
        <div class="balcao-card">
            <h2>O Balcão Virtual ainda não está disponível</h2>
            <p>Para pedir um documento, contacte a Junta de Freguesia ou use os <a href="/requerimentos.php">Requerimentos Online</a>.</p>
        </div>
<?php elseif (!$doc): ?>
        <?php if (!$documentos): ?>
            <div class="balcao-card"><p>Ainda não há documentos para pedir online. Contacte a Junta de Freguesia.</p></div>
        <?php else: ?>
            <div class="balcao-card">
                <h2>Que documento quer pedir?</h2>
                <p class="balcao-intro__texto">Escolha o documento. Os que têm taxa pagam-se logo no fim do pedido, por referência Multibanco ou MB WAY, e a fatura-recibo segue por email.</p>
                <?php /* A pesquisa só aparece com JavaScript (é ele que filtra); sem JavaScript vê-se a lista toda */ ?>
                <div class="balcao-busca" data-busca hidden>
                    <label class="campo-rotulo" for="bv-busca">Procurar um documento</label>
                    <div class="balcao-busca__campo">
                        <i class="bi bi-search" aria-hidden="true"></i>
                        <input type="search" id="bv-busca" autocomplete="off" aria-controls="bv-lista" aria-describedby="bv-busca-res">
                    </div>
                    <p class="sr-only" id="bv-busca-res" role="status" aria-live="polite"></p>
                </div>
                <ul class="balcao-docs" id="bv-lista">
                    <?php foreach ($documentos as $d): ?>
                        <li>
                            <a class="balcao-docs__linha" href="/balcao-virtual.php?documento=<?= (int)$d['id'] ?>">
                                <span class="balcao-docs__ico" aria-hidden="true"><i class="bi <?= $h(balcaoIconeDocumento($d['nome'])) ?>"></i></span>
                                <span class="balcao-docs__texto">
                                    <span class="balcao-docs__nome"><?= $h($d['nome']) ?></span>
                                    <?php if (!empty($d['descricao'])): ?><span class="balcao-docs__desc"><?= $h($d['descricao']) ?></span><?php endif; ?>
                                    <span class="balcao-docs__etq">
                                        <span class="balcao-etq <?= empty($d['taxa_codigo']) ? 'balcao-etq--ok' : 'balcao-etq--preco' ?>"><?= empty($d['taxa_codigo']) ? 'Gratuito' : $h(balcaoEuros($d['taxa_valor'])) ?></span>
                                        <?php if (!empty($d['prazo_estimado'])): ?><span class="balcao-etq balcao-etq--neutro"><i class="bi bi-clock" aria-hidden="true"></i> <?= $h($d['prazo_estimado']) ?></span><?php endif; ?>
                                    </span>
                                </span>
                                <i class="bi bi-chevron-right balcao-docs__seta" aria-hidden="true"></i>
                            </a>
                        </li>
                    <?php endforeach; ?>
                </ul>
                <p class="balcao-docs__vazio" id="bv-vazio" hidden>Nenhum documento com esse nome. Experimente outra palavra ou contacte a Junta de Freguesia.</p>
            </div>
            <p class="balcao-nota">Já fez um pedido? O código e a ligação para o acompanhar seguiram para o seu email. Também pode
                <a href="/consultar-pedido.php">consultar um pedido</a>.</p>
        <?php endif; ?>
<?php else: ?>
        <div class="balcao-grelha">
            <div class="balcao-card">
                <p class="balcao-voltar"><a href="/balcao-virtual.php"><i class="bi bi-arrow-left" aria-hidden="true"></i> Escolher outro documento</a></p>
                <?php if ($erro): ?><div class="balcao-alerta balcao-alerta--erro" role="alert"><?= $h($erro) ?></div><?php endif; ?>

                <form method="post" action="/balcao-virtual.php?documento=<?= (int)$doc['id'] ?>" enctype="multipart/form-data" class="balcao-form" novalidate>
                    <input type="hidden" name="token" value="<?= $h($_SESSION['balcao_token']) ?>">
                    <input type="hidden" name="documento" value="<?= (int)$doc['id'] ?>">
                    <div class="balcao-isco" aria-hidden="true">
                        <label for="bv-website">Não preencher</label>
                        <input type="text" id="bv-website" name="website" tabindex="-1" autocomplete="off">
                    </div>

                    <?= resumoErros($errosCampo, ['nome' => 'bv-nome', 'email' => 'bv-email', 'telefone' => 'bv-telefone', 'nif' => 'bv-nif',
                        'mensagem' => 'bv-mensagem', 'metodo' => 'bv-metodo-mb', 'telemovel_mbway' => 'bv-mbway', 'consentimento' => 'bv-consentimento']) ?>
                    <?= notaObrigatorios() ?>

                    <h2 class="balcao-form__titulo"><span class="balcao-form__num" aria-hidden="true">1</span> Os seus dados</h2>
                    <?php if ($cidadao): ?><p class="balcao-nota">Tem sessão iniciada: o nome e o email vêm da sua conta.</p><?php endif; ?>
                    <div class="campo">
                        <?= rotulo('bv-nome', 'Nome completo', true) ?>
                        <input type="text" id="bv-nome" name="nome" maxlength="150" required autocomplete="name" value="<?= $h($campos['nome']) ?>"<?= $cidadao ? ' readonly' : '' ?><?= erroAttrs($errosCampo, 'nome') ?>>
                        <?= erroCampo($errosCampo, 'nome') ?>
                    </div>
                    <div class="campo">
                        <?= rotulo('bv-email', 'Email', true) ?>
                        <input type="email" id="bv-email" name="email" maxlength="190" required autocomplete="email" value="<?= $h($campos['email']) ?>"<?= $cidadao ? ' readonly' : '' ?><?= erroAttrs($errosCampo, 'email') ?>>
                        <?= erroCampo($errosCampo, 'email') ?>
                    </div>
                    <div class="campo">
                        <?= rotulo('bv-telefone', 'Telemóvel', true) ?>
                        <?= campoTelefonePais('bv-telefone', 'telefone', $campos['telefone'], $campos['telefone_pais'], ' required aria-describedby="bv-telefone-ajuda' . (isset($errosCampo['telefone']) ? ' erro-telefone' : '') . '"' . (isset($errosCampo['telefone']) ? ' aria-invalid="true"' : '')) ?>
                        <p class="balcao-ajuda" id="bv-telefone-ajuda">Ex.: 912 345 678. Se o número for de outro país, escolha-o na bandeira.</p>
                        <?= erroCampo($errosCampo, 'telefone') ?>
                    </div>
                    <?php if ($comTaxa): ?>
                        <div class="campo campo--nif">
                            <?= rotulo('bv-nif', 'NIF', false) ?>
                            <input type="text" id="bv-nif" name="nif" maxlength="11" inputmode="numeric" autocomplete="off" aria-describedby="bv-nif-ajuda<?= isset($errosCampo['nif']) ? ' erro-nif' : '' ?>" value="<?= $h($campos['nif']) ?>"<?= isset($errosCampo['nif']) ? ' aria-invalid="true"' : '' ?>>
                            <p class="balcao-ajuda" id="bv-nif-ajuda">Para a fatura-recibo sair em seu nome. Em branco, sai como «consumidor final».</p>
                            <?= erroCampo($errosCampo, 'nif') ?>
                        </div>
                    <?php endif; ?>

                    <h2 class="balcao-form__titulo"><span class="balcao-form__num" aria-hidden="true">2</span> O pedido</h2>
                    <div class="campo">
                        <?= rotulo('bv-mensagem', 'Observações', false) ?>
                        <textarea id="bv-mensagem" name="mensagem" maxlength="3000" aria-describedby="bv-mensagem-ajuda"<?= erroAttrs($errosCampo, 'mensagem') ?>><?= $h($campos['mensagem']) ?></textarea>
                        <p class="balcao-ajuda" id="bv-mensagem-ajuda">Por exemplo: a entidade a que se destina o documento, ou outra informação útil para a Junta.</p>
                        <?= erroCampo($errosCampo, 'mensagem') ?>
                    </div>
                    <div class="campo">
                        <?= rotulo('bv-ficheiros', 'Documentos anexos', false) ?>
                        <?php /* Sem JavaScript é o campo normal do browser; com JavaScript passa a zona de arrastar com a lista (balcao.js) */ ?>
                        <div class="balcao-zona" data-zona>
                            <i class="bi bi-cloud-arrow-up balcao-zona__ico" aria-hidden="true"></i>
                            <p class="balcao-zona__texto" hidden><strong>Arraste os ficheiros para aqui</strong> ou</p>
                            <input type="file" id="bv-ficheiros" name="ficheiros[]" multiple accept=".pdf,.jpg,.jpeg,.png,.webp,.doc,.docx" aria-describedby="bv-ficheiros-ajuda">
                            <p class="balcao-ajuda" id="bv-ficheiros-ajuda">PDF, imagens ou Word, até 10 MB cada.<?= !empty($doc['requisitos']) ? ' Para este pedido: ' . $h($doc['requisitos']) : '' ?></p>
                        </div>
                        <ul class="balcao-ficheiros" data-ficheiros hidden></ul>
                    </div>

                    <?php if ($comTaxa): ?>
                        <h2 class="balcao-form__titulo"><span class="balcao-form__num" aria-hidden="true">3</span> Pagamento</h2>
                        <fieldset class="balcao-metodos"<?= isset($errosCampo['metodo']) ? ' aria-describedby="erro-metodo"' : '' ?>>
                            <legend>Como quer pagar? <?= marcaObrigatorio() ?></legend>
                            <label class="balcao-metodo" for="bv-metodo-mb">
                                <input type="radio" id="bv-metodo-mb" name="metodo" value="MULTIBANCO" required<?= $campos['metodo'] === 'MULTIBANCO' ? ' checked' : '' ?>>
                                <img src="/assets/img/pagamentos/multibanco.svg" alt="" class="balcao-metodo__logo" width="133" height="28">
                                <span class="balcao-metodo__nome">Referência Multibanco</span>
                                <span class="balcao-metodo__nota">Paga no multibanco ou no homebanking, até 30 dias.</span>
                            </label>
                            <label class="balcao-metodo" for="bv-metodo-mbway">
                                <input type="radio" id="bv-metodo-mbway" name="metodo" value="MBWAY" aria-describedby="bv-mbway-so-pt"<?= $campos['metodo'] === 'MBWAY' ? ' checked' : '' ?>>
                                <img src="/assets/img/pagamentos/mbway.svg" alt="" class="balcao-metodo__logo" width="67" height="28">
                                <span class="balcao-metodo__nome">MB WAY</span>
                                <span class="balcao-metodo__nota">Aceita o pedido na app MB WAY, em 4 minutos.</span>
                            </label>
                        </fieldset>
                        <p class="balcao-ajuda balcao-metodos__aviso" id="bv-mbway-so-pt" hidden>O MB WAY só funciona com números portugueses. Para pagar com o MB WAY de outra pessoa, escolha MB WAY e indique o número dela.</p>
                        <?= erroCampo($errosCampo, 'metodo') ?>
                        <div class="campo" id="bv-mbway-campo">
                            <?= rotulo('bv-mbway', 'Telemóvel do MB WAY', false) ?>
                            <input type="tel" id="bv-mbway" name="telemovel_mbway" maxlength="20" inputmode="tel" autocomplete="tel-national" aria-describedby="bv-mbway-ajuda<?= isset($errosCampo['telemovel_mbway']) ? ' erro-telemovel_mbway' : '' ?>" value="<?= $h($campos['telemovel_mbway']) ?>"<?= isset($errosCampo['telemovel_mbway']) ? ' aria-invalid="true"' : '' ?>>
                            <p class="balcao-ajuda" id="bv-mbway-ajuda">O número português com a app MB WAY. Se ficar em branco, usamos o telemóvel acima.</p>
                            <?= erroCampo($errosCampo, 'telemovel_mbway') ?>
                        </div>
                        <label class="balcao-check">
                            <input type="checkbox" name="autoriza_sms" value="1"<?= !empty($_POST['autoriza_sms']) ? ' checked' : '' ?>>
                            <span>Quero receber por SMS a ligação para a fatura-recibo. <span class="campo-opc">(opcional)</span></span>
                        </label>
                    <?php endif; ?>

                    <label class="balcao-check">
                        <input type="checkbox" id="bv-consentimento" name="consentimento" value="1" required<?= !empty($_POST['consentimento']) ? ' checked' : '' ?><?= erroAttrs($errosCampo, 'consentimento') ?>>
                        <span>Aceito que a Junta de Freguesia trate os dados indicados para dar seguimento a este pedido<?= $comTaxa ? ' e emitir a fatura-recibo' : '' ?>,
                            nos termos da <a href="/politica-privacidade.php">política de privacidade</a>. <?= marcaObrigatorio() ?></span>
                    </label>
                    <?= erroCampo($errosCampo, 'consentimento') ?>

                    <?php /* No telemóvel esta barra fica presa ao fundo do ecrã enquanto se preenche o formulário */ ?>
                    <div class="balcao-enviar">
                        <div class="balcao-enviar__total">
                            <span class="balcao-enviar__doc"><?= $h($doc['nome']) ?></span>
                            <strong><?= $comTaxa ? $h(balcaoEuros($doc['taxa_valor'])) : 'Gratuito' ?></strong>
                        </div>
                        <button type="submit" class="balcao-botao balcao-botao--grande" data-a-enviar="A enviar…"><?= $comTaxa ? 'Enviar e pagar' : 'Enviar pedido' ?></button>
                    </div>
                </form>
            </div>

            <div class="balcao-lado">
                <h2 class="titulo-h3">Resumo</h2>
                <dl class="balcao-doc__dados">
                    <dt>Documento</dt><dd><?= $h($doc['nome']) ?></dd>
                    <dt>Valor</dt><dd><?= $comTaxa ? $h(balcaoEuros($doc['taxa_valor'])) : 'Gratuito' ?></dd>
                    <?php if (!empty($doc['prazo_estimado'])): ?><dt>Prazo</dt><dd><?= $h($doc['prazo_estimado']) ?></dd><?php endif; ?>
                </dl>
                <?php if (!empty($doc['descricao'])): ?><p><?= $h($doc['descricao']) ?></p><?php endif; ?>
                <?php if (!empty($doc['requisitos'])): ?>
                    <h3>O que precisa de juntar</h3>
                    <p><?= $h($doc['requisitos']) ?></p>
                <?php endif; ?>
                <?php if ($comTaxa): ?>
                    <p class="balcao-nota">O pagamento é feito à Junta de Freguesia. A Junta só trata o pedido depois de pago; se o recusar, devolve-lhe o valor.</p>
                <?php endif; ?>
            </div>
        </div>
<?php endif; ?>
    </div>
</section>

<script src="/assets/js/telefone-pais.js?v=20261207c" defer></script>
<script src="/assets/js/balcao.js?v=20261207c" defer></script>
<?php require_once "includes/footer.php"; ?>
