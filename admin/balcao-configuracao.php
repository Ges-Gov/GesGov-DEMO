<?php
/**
 * Balcão Virtual — ligação à Faturação GesGov (CORE, 07/12/2026). Só a GesGov: liga/desliga o Balcão Virtual do site
 * (tema_config.balcao_virtual_ativo) e põe o endereço da Faturação e a chave da API da junta (criada na Faturação em
 * Configuração → Integrações, aplicação «Balcão Virtual»). A chave fica só na base de dados do site e nunca se mostra.
 */
$adminPageTitle = "Balcão Virtual — ligação à Faturação";
$adminActive = "balcao";
require_once "includes/header.php";
require_once __DIR__ . "/../includes/faturacao_api.php";
requireGesGov();
require_once __DIR__ . "/includes/balcao_abas.php";

$msg = '';
$erro = '';
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $acao = $_POST['acao'] ?? 'gravar';
    if ($acao === 'gravar') {
        $url = rtrim(trim((string)($_POST['faturacao_url'] ?? '')), '/');
        if ($url !== '' && !preg_match('#^https?://[a-z0-9.-]+(:\d+)?(/[A-Za-z0-9._/-]*)?$#i', $url)) {
            $erro = 'Endereço da Faturação inválido (ex.: https://faturacao.gesgov.pt).';
        } else {
            balcaoGravarConfig('faturacao_url', $url !== '' ? $url : null);
            $chave = trim((string)($_POST['faturacao_chave'] ?? ''));
            if ($chave !== '') balcaoGravarConfig('faturacao_chave', $chave);
            if (!empty($_POST['apagar_chave'])) balcaoGravarConfig('faturacao_chave', null);
            balcaoGravarConfig('taxas_cache', null);
            $ativo = !empty($_POST['ativo']) ? '1' : '0';
            $pdo->prepare("INSERT INTO tema_config (chave, valor) VALUES ('balcao_virtual_ativo', ?) ON DUPLICATE KEY UPDATE valor = VALUES(valor)")->execute([$ativo]);
            header('Location: balcao-configuracao.php?ok=1');
            exit;
        }
    } elseif ($acao === 'testar') {
        $r = faturacaoApi('GET', '/taxas');
        $msg = $r['erro'] ? '' : 'Ligação a funcionar: a Faturação devolveu ' . count($r['dados']['taxas'] ?? []) . ' taxas em vigor.';
        $erro = $r['erro'] ?? '';
    }
}
if (isset($_GET['ok'])) $msg = 'Configuração gravada.';
$ativo = temaConfig('balcao_virtual_ativo', '0') === '1';
$temChave = balcaoConfig('faturacao_chave') !== null;
$aviso = balcaoAvisoUrl() ?? ('https://' . ($_SERVER['HTTP_HOST'] ?? 'site') . '/api/faturacao-aviso.php');
?>

<div class="content-box">
    <h2>Ligação à Faturação GesGov</h2>
    <p>O Balcão Virtual pede os pagamentos à Faturação da junta (referência Multibanco ou MB WAY). Quando o freguês paga,
        a Faturação emite a fatura-recibo e avisa este site. Desligado, o Balcão Virtual não aparece no site nem no menu.</p>

    <?php if ($msg): ?><div class="alerta-sucesso" role="status"><?= htmlspecialchars($msg) ?></div><?php endif; ?>
    <?php if ($erro): ?><div class="alerta-erro" role="alert"><?= htmlspecialchars($erro) ?></div><?php endif; ?>

    <form method="POST">
        <input type="hidden" name="acao" value="gravar">
        <label><input type="checkbox" name="ativo" value="1"<?= $ativo ? ' checked' : '' ?>> Balcão Virtual ligado neste site</label>

        <label for="faturacao_url">Endereço da Faturação</label>
        <input type="url" id="faturacao_url" name="faturacao_url" placeholder="https://faturacao.gesgov.pt" value="<?= htmlspecialchars((string)balcaoConfig('faturacao_url', '')) ?>">

        <label for="faturacao_chave">Chave da API da junta</label>
        <input type="password" id="faturacao_chave" name="faturacao_chave" autocomplete="new-password"
               placeholder="<?= $temChave ? 'Guardada — em branco mantém a atual' : 'ggf_… (Faturação → Configuração → Integrações)' ?>">
        <?php if ($temChave): ?><label><input type="checkbox" name="apagar_chave" value="1"> Apagar a chave guardada</label><?php endif; ?>

        <button class="btn" type="submit">Gravar</button>
    </form>

    <form method="POST" style="margin-top:14px">
        <input type="hidden" name="acao" value="testar">
        <button class="btn secondary" type="submit"<?= faturacaoLigada() ? '' : ' disabled' ?>>Testar a ligação</button>
    </form>

    <h3 style="margin-top:24px">Endereço de aviso deste site</h3>
    <p>A Faturação avisa este endereço quando um pagamento entra (só funciona em https):<br><code><?= htmlspecialchars($aviso) ?></code></p>
</div>

<?php require_once "includes/footer.php"; ?>
