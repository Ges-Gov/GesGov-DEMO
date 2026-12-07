<?php
/**
 * Documentos do Balcão Virtual (CORE, 07/12/2026): o que o freguês pode pedir no site. Cada documento é gratuito ou
 * tem uma taxa ESCOLHIDA da tabela de taxas da Faturação da junta — o preço e o IVA vivem só na Faturação (taxas novas
 * ou preços novos criam-se lá); aqui guarda-se uma cópia para mostrar no site, atualizada com «Atualizar preços».
 */
$adminPageTitle = "Documentos do Balcão Virtual";
$adminActive = "balcao";
require_once "includes/header.php";
require_once __DIR__ . "/../includes/faturacao_api.php";
require_once __DIR__ . "/includes/balcao_abas.php";

$erro = '';
$msg = isset($_GET['ok']) ? 'Gravado.' : '';
$taxas = faturacaoLigada() ? faturacaoTaxas(isset($_GET['precos'])) : [];

if (isset($_GET['precos']) && $taxas) {
    // Atualiza a cópia da designação e do valor de todas as taxas usadas
    $n = 0;
    foreach ($pdo->query("SELECT id, taxa_codigo FROM balcao_documentos WHERE taxa_codigo IS NOT NULL")->fetchAll(PDO::FETCH_ASSOC) as $d) {
        if (isset($taxas[$d['taxa_codigo']])) {
            $pdo->prepare("UPDATE balcao_documentos SET taxa_designacao = ?, taxa_valor = ? WHERE id = ?")
                ->execute([$taxas[$d['taxa_codigo']]['designacao'], $taxas[$d['taxa_codigo']]['valor'], $d['id']]);
            $n++;
        }
    }
    $msg = "Preços atualizados a partir da Faturação ($n documentos com taxa).";
}

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $id = (int)($_POST['id'] ?? 0);
    $nome = trim((string)($_POST['nome'] ?? ''));
    $taxa = trim((string)($_POST['taxa_codigo'] ?? ''));
    if ($nome === '') {
        $erro = 'Indique o nome do documento (ex.: «Atestado de residência»).';
    } elseif ($taxa !== '' && !isset($taxas[$taxa])) {
        $erro = 'A taxa escolhida não existe (ou já não está em vigor) na Faturação. Escolha outra ou «Gratuito».';
    } else {
        $valores = [$nome, trim((string)($_POST['descricao'] ?? '')) ?: null, trim((string)($_POST['requisitos'] ?? '')) ?: null,
            trim((string)($_POST['prazo_estimado'] ?? '')) ?: null, $taxa ?: null, $taxa ? $taxas[$taxa]['designacao'] : null,
            $taxa ? $taxas[$taxa]['valor'] : null, (int)($_POST['ordem'] ?? 0), !empty($_POST['ativo']) ? 1 : 0];
        if ($id) {
            $pdo->prepare("UPDATE balcao_documentos SET nome = ?, descricao = ?, requisitos = ?, prazo_estimado = ?, taxa_codigo = ?, taxa_designacao = ?,
                           taxa_valor = ?, ordem = ?, ativo = ? WHERE id = ?")->execute(array_merge($valores, [$id]));
        } else {
            $pdo->prepare("INSERT INTO balcao_documentos (nome, descricao, requisitos, prazo_estimado, taxa_codigo, taxa_designacao, taxa_valor, ordem, ativo)
                           VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)")->execute($valores);
        }
        header('Location: balcao-documentos.php?ok=1');
        exit;
    }
}

if (isset($_GET['alternar'])) {
    $pdo->prepare("UPDATE balcao_documentos SET ativo = 1 - ativo WHERE id = ?")->execute([(int)$_GET['alternar']]);
    header('Location: balcao-documentos.php');
    exit;
}

$editar = null;
if (isset($_GET['editar'])) {
    $s = $pdo->prepare("SELECT * FROM balcao_documentos WHERE id = ?");
    $s->execute([(int)$_GET['editar']]);
    $editar = $s->fetch(PDO::FETCH_ASSOC) ?: null;
}
$f = $_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : ($editar ?? ['ativo' => 1, 'ordem' => 0]);
$docs = $pdo->query("SELECT d.*, (SELECT COUNT(*) FROM requerimentos r WHERE r.documento_balcao_id = d.id) AS pedidos FROM balcao_documentos d ORDER BY d.ordem, d.nome")->fetchAll(PDO::FETCH_ASSOC);
$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
?>

<?php if (!faturacaoLigada()): ?>
    <div class="alerta-erro">O Balcão Virtual ainda não está ligado à Faturação: só se podem criar documentos gratuitos. A GesGov faz a ligação.</div>
<?php elseif (!$taxas): ?>
    <div class="alerta-erro">Não foi possível ler as taxas da Faturação agora. Tente mais tarde.</div>
<?php endif; ?>
<?php if ($msg): ?><div class="alerta-sucesso"><?= $h($msg) ?></div><?php endif; ?>

<div class="content-box">
    <h2><?= $editar ? 'Editar documento' : 'Novo documento' ?></h2>
    <?php if ($erro): ?><div class="alerta-erro"><?= $h($erro) ?></div><?php endif; ?>
    <form method="POST" action="balcao-documentos.php">
        <input type="hidden" name="id" value="<?= (int)($editar['id'] ?? $_POST['id'] ?? 0) ?>">
        <label for="bd-nome">Nome do documento *</label>
        <input type="text" id="bd-nome" name="nome" maxlength="150" required value="<?= $h($f['nome'] ?? '') ?>" placeholder="Ex.: Atestado de residência">

        <label for="bd-taxa">Taxa (da Faturação)</label>
        <select id="bd-taxa" name="taxa_codigo"<?= $taxas ? '' : ' disabled' ?>>
            <option value="">Gratuito</option>
            <?php foreach ($taxas as $codigo => $t): ?>
                <option value="<?= $h($codigo) ?>"<?= (string)($f['taxa_codigo'] ?? '') === (string)$codigo ? ' selected' : '' ?>><?= $h($t['designacao']) ?> — <?= $h(balcaoEuros($t['valor'])) ?></option>
            <?php endforeach; ?>
        </select>
        <p class="ajuda">Taxas e preços novos criam-se na Faturação (Tabelas → Taxas e preços) e aparecem aqui.</p>

        <label for="bd-descricao">Descrição</label>
        <textarea id="bd-descricao" name="descricao" rows="2"><?= $h($f['descricao'] ?? '') ?></textarea>
        <label for="bd-requisitos">O que o freguês precisa (documentos, condições)</label>
        <textarea id="bd-requisitos" name="requisitos" rows="2"><?= $h($f['requisitos'] ?? '') ?></textarea>
        <label for="bd-prazo">Prazo</label>
        <input type="text" id="bd-prazo" name="prazo_estimado" maxlength="100" value="<?= $h($f['prazo_estimado'] ?? '') ?>" placeholder="Ex.: 3 a 5 dias úteis">
        <label for="bd-ordem">Ordem na lista (1 = primeiro)</label>
        <input type="number" id="bd-ordem" name="ordem" value="<?= (int)($f['ordem'] ?? 0) ?>">
        <label><input type="checkbox" name="ativo" value="1"<?= !empty($f['ativo']) ? ' checked' : '' ?>> Visível no Balcão Virtual</label>

        <button class="btn" type="submit">Gravar</button>
        <?php if ($editar): ?><a class="btn secondary" href="balcao-documentos.php">Cancelar</a><?php endif; ?>
    </form>
</div>

<div class="admin-actions" style="margin-top:20px">
    <?php if ($taxas): ?><a class="btn secondary" href="balcao-documentos.php?precos=1">Atualizar preços da Faturação</a><?php endif; ?>
    <a class="btn secondary" href="/balcao-virtual.php" target="_blank" rel="noopener">Ver no site</a>
</div>

<div class="table-box">
    <table>
        <tr><th>Documento</th><th>Valor</th><th>Prazo</th><th>Pedidos</th><th>Estado</th><th>Ações</th></tr>
        <?php foreach ($docs as $d): ?>
            <?php $mudou = $d['taxa_codigo'] && isset($taxas[$d['taxa_codigo']]) && abs($taxas[$d['taxa_codigo']]['valor'] - (float)$d['taxa_valor']) > 0.004; ?>
            <tr>
                <td><strong><?= $h($d['nome']) ?></strong><?= $d['taxa_designacao'] ? '<br><small>' . $h($d['taxa_designacao']) . '</small>' : '' ?></td>
                <td><?= $d['taxa_codigo'] ? $h(balcaoEuros($d['taxa_valor'])) : 'Gratuito' ?>
                    <?= $mudou ? '<br><small style="color:#b91c1c">Na Faturação: ' . $h(balcaoEuros($taxas[$d['taxa_codigo']]['valor'])) . '</small>' : '' ?>
                    <?= $d['taxa_codigo'] && $taxas && !isset($taxas[$d['taxa_codigo']]) ? '<br><small style="color:#b91c1c">Taxa já não existe na Faturação</small>' : '' ?></td>
                <td><?= $h($d['prazo_estimado'] ?? '—') ?></td>
                <td><?= (int)$d['pedidos'] ?></td>
                <td><?= $d['ativo'] ? 'Visível' : 'Escondido' ?></td>
                <td>
                    <a class="btn secondary" href="balcao-documentos.php?editar=<?= (int)$d['id'] ?>">Editar</a>
                    <a class="btn secondary" href="balcao-documentos.php?alternar=<?= (int)$d['id'] ?>"><?= $d['ativo'] ? 'Esconder' : 'Mostrar' ?></a>
                </td>
            </tr>
        <?php endforeach; ?>
        <?php if (!$docs): ?><tr><td colspan="6">Ainda não há documentos. Crie o primeiro acima.</td></tr><?php endif; ?>
    </table>
</div>

<?php require_once "includes/footer.php"; ?>
