<?php
/**
 * Pedidos do Balcão Virtual / requerimentos (07/12/2026, aspeto novo): separadores por estado — «Para tratar»
 * (novos e em análise, já pagos ou gratuitos), «À espera de pagamento», «Concluídos» e «Todos» —, uma só etiqueta
 * com o estado do pedido e do pagamento, e «Abrir». Eliminar passou para dentro do pedido.
 */
$adminPageTitle = "Pedidos";
$adminActive = "balcao";
require_once "includes/header.php";
require_once __DIR__ . "/../includes/faturacao_api.php";
require_once __DIR__ . "/includes/balcao_abas.php";

$h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');

// Condições de cada separador (pagamento_estado NULL ou '' = sem pagamento)
$semPag = "(pagamento_estado IS NULL OR pagamento_estado = '')";
$separadores = [
    'tratar' => ['Para tratar', "estado IN ('pendente','em_analise') AND ($semPag OR pagamento_estado = 'PAGO')",
                 'Não há pedidos para tratar. Os pedidos novos (gratuitos ou já pagos) aparecem aqui.'],
    'pagamento' => ['À espera de pagamento', "estado IN ('pendente','em_analise') AND pagamento_estado IN ('ERRO','A_AGUARDAR_PAGAMENTO','PENDENTE')",
                 'Nenhum pedido à espera de pagamento.'],
    'fechados' => ['Concluídos', "(estado IN ('deferido','indeferido','concluido','cancelado') OR pagamento_estado IN ('CANCELADO','RECUSADO'))",
                 'Ainda não há pedidos concluídos.'],
    'todos' => ['Todos', '1=1', 'Ainda não há pedidos.'],
];

// Ligações antigas (painel): ?estado=pendente abre «Para tratar»; outro estado filtra dentro de «Todos»
$estadosValidos = ['pendente' => 'Pendente', 'em_analise' => 'Em análise', 'deferido' => 'Deferido', 'indeferido' => 'Recusado',
    'concluido' => 'Concluído', 'cancelado' => 'Cancelado'];
$filtroEstado = isset($estadosValidos[$_GET['estado'] ?? '']) ? $_GET['estado'] : '';
$ver = $_GET['ver'] ?? '';
if (!isset($separadores[$ver])) {
    $ver = $filtroEstado === 'pendente' ? 'tratar' : ($filtroEstado !== '' ? 'todos' : 'tratar');
}
if ($ver === 'tratar' && $filtroEstado === 'pendente') $filtroEstado = '';
$q = trim((string)($_GET['q'] ?? ''));

// Contagens dos separadores
$contas = [];
$somas = implode(', ', array_map(fn($k, $s) => "SUM(CASE WHEN {$s[1]} THEN 1 ELSE 0 END) AS `$k`", array_keys($separadores), $separadores));
$contas = $pdo->query("SELECT $somas FROM requerimentos")->fetch(PDO::FETCH_ASSOC) ?: [];

$where = [$separadores[$ver][1]];
$params = [];
if ($filtroEstado !== '') {
    $where[] = "estado = ?";
    $params[] = $filtroEstado;
}
if ($q !== '') {
    $where[] = "(codigo LIKE ? OR nome LIKE ? OR email LIKE ? OR tipo LIKE ? OR assunto LIKE ?)";
    array_push($params, ...array_fill(0, 5, '%' . $q . '%'));
}
$stmt = $pdo->prepare("SELECT * FROM requerimentos WHERE " . implode(' AND ', $where) . " ORDER BY criado_em " . ($ver === 'tratar' ? 'ASC' : 'DESC'));
$stmt->execute($params);
$requerimentos = $stmt->fetchAll(PDO::FETCH_ASSOC);

$urlSeparador = fn($k) => 'requerimentos.php?ver=' . $k . ($q !== '' ? '&q=' . rawurlencode($q) : '');
$diasDesde = function ($d) {
    $dias = (int)floor((strtotime('today') - strtotime(date('Y-m-d', strtotime($d)))) / 86400);
    return $dias <= 0 ? 'hoje' : ($dias === 1 ? 'ontem' : 'há ' . $dias . ' dias');
};
?>

<div class="bva-lista">
    <div class="bva-barra">
        <nav class="bva-sep" aria-label="Filtrar os pedidos">
            <?php foreach ($separadores as $k => [$rotulo]): ?>
                <a class="bva-sep__item<?= $k === $ver ? ' bva-sep__item--ativo' : '' ?>" href="<?= $h($urlSeparador($k)) ?>"<?= $k === $ver ? ' aria-current="page"' : '' ?>>
                    <?= $h($rotulo) ?> <span class="bva-sep__num<?= $k === 'tratar' && (int)($contas[$k] ?? 0) > 0 ? ' bva-sep__num--forte' : '' ?>"><?= (int)($contas[$k] ?? 0) ?></span>
                </a>
            <?php endforeach; ?>
        </nav>
        <form class="bva-procurar" method="get" action="requerimentos.php" role="search">
            <input type="hidden" name="ver" value="<?= $h($ver) ?>">
            <label class="adm-sr" for="bva-q">Procurar por código, nome, email ou documento</label>
            <i class="bi bi-search" aria-hidden="true"></i>
            <input type="search" id="bva-q" name="q" value="<?= $h($q) ?>" placeholder="Código, nome, email…">
            <button type="submit" class="adm-sr">Procurar</button>
        </form>
    </div>

    <?php if ($filtroEstado !== '' || $q !== ''): ?>
        <p class="bva-filtro">
            <?php if ($filtroEstado !== ''): ?>Só os pedidos «<?= $h($estadosValidos[$filtroEstado]) ?>».<?php endif; ?>
            <?php if ($q !== ''): ?>A procurar «<?= $h($q) ?>».<?php endif; ?>
            <a href="<?= $h('requerimentos.php?ver=' . $ver) ?>">Ver tudo<span class="adm-sr"> neste separador</span></a>
        </p>
    <?php endif; ?>

    <?php if (empty($requerimentos)): ?>
        <div class="bva-vazio">
            <i class="bi bi-inbox" aria-hidden="true"></i>
            <p><?= $h($q !== '' ? 'Nenhum pedido encontrado com «' . $q . '».' : $separadores[$ver][2]) ?></p>
        </div>
    <?php else: ?>
        <div class="bva-tabela-caixa">
            <?php /* data-sem-filtro / data-sem-cartoes: esta lista já tem a sua procura e o seu aspeto no telemóvel */ ?>
            <table class="bva-tabela" data-sem-filtro data-sem-cartoes>
                <caption class="adm-sr"><?= $h($separadores[$ver][0]) ?>: <?= count($requerimentos) ?> pedido(s)</caption>
                <thead>
                    <tr>
                        <th scope="col">Pedido</th>
                        <th scope="col">Freguês</th>
                        <th scope="col">Estado</th>
                        <th scope="col">Data</th>
                        <th scope="col"><span class="adm-sr">Abrir</span></th>
                    </tr>
                </thead>
                <tbody>
                <?php foreach ($requerimentos as $r):
                    [$rotEst, $clsEst, $icoEst] = balcaoEstadoPedido($r);
                    $ligacao = 'ver_requerimento.php?id=' . (int)$r['id']; ?>
                    <tr class="bva-tabela__linha">
                        <td class="bva-tabela__pedido">
                            <a class="bva-tabela__tipo" href="<?= $h($ligacao) ?>"><?= $h($r['tipo']) ?></a>
                            <span class="bva-tabela__codigo"><?= $h($r['codigo']) ?></span>
                            <?php if (!empty($r['assunto']) && trim((string)$r['assunto']) !== trim((string)$r['tipo'])): ?>
                                <span class="bva-tabela__assunto"><?= $h($r['assunto']) ?></span>
                            <?php endif; ?>
                        </td>
                        <td class="bva-tabela__fregues">
                            <span class="bva-tabela__nome"><?= $h($r['nome']) ?></span>
                            <span class="bva-tabela__email"><?= $h($r['email']) ?></span>
                        </td>
                        <td>
                            <span class="bva-pilula bva-pilula--<?= $h($clsEst) ?>"><i class="bi <?= $h($icoEst) ?>" aria-hidden="true"></i> <?= $h($rotEst) ?></span>
                            <?php if (!empty($r['valor']) && (float)$r['valor'] > 0): ?><span class="bva-tabela__valor"><?= $h(balcaoEuros($r['valor'])) ?></span><?php endif; ?>
                        </td>
                        <td class="bva-tabela__data">
                            <span><?= $h(date('d/m/Y', strtotime($r['criado_em']))) ?></span>
                            <span class="bva-tabela__ha"><?= $h($diasDesde($r['criado_em'])) ?>, <?= $h(date('H:i', strtotime($r['criado_em']))) ?></span>
                        </td>
                        <td class="bva-tabela__abrir">
                            <a class="bva-botao bva-botao--suave" href="<?= $h($ligacao) ?>" aria-label="Abrir o pedido <?= $h($r['codigo']) ?>">Abrir <i class="bi bi-chevron-right" aria-hidden="true"></i></a>
                        </td>
                    </tr>
                <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php if ($ver === 'tratar'): ?><p class="bva-nota">Do mais antigo para o mais recente: o primeiro é o que espera há mais tempo.</p><?php endif; ?>
    <?php endif; ?>
</div>

<?php require_once "includes/footer.php"; ?>
