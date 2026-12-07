<?php
/**
 * Separadores do Balcão Virtual no backoffice (07/12/2026): uma só entrada no menu («Balcão Virtual») e, dentro dela,
 * Pedidos · Documentos · Pagamentos · Ligação (esta só para a GesGov). Incluído logo a seguir ao header.php nas
 * páginas do balcão. Só aparece com o balcão ligado (ou para a GesGov, que o liga); sem ele, a página de
 * requerimentos fica como estava.
 */
if (!function_exists('balcaoAtivo')) {
    require_once __DIR__ . '/../../includes/faturacao_api.php';
}
$balcaoAbasGesGov = function_exists('isGesGov') && isGesGov();
if (balcaoAtivo() || $balcaoAbasGesGov):
    $balcaoAbasScript = basename($_SERVER['SCRIPT_NAME'] ?? '');
    $balcaoAbas = [
        ['requerimentos.php', 'Pedidos', 'bi-inbox', ['ver_requerimento.php'], (int)($badgeRequerimentos ?? 0)],
        ['balcao-documentos.php', 'Documentos', 'bi-journal-check', [], 0],
        ['faturacao.php', 'Pagamentos', 'bi-receipt', [], (int)($badgeFaturacao ?? 0)],
    ];
    if ($balcaoAbasGesGov) {
        $balcaoAbas[] = ['balcao-configuracao.php', 'Ligação (GesGov)', 'bi-plug', [], 0];
    }
?>
<nav class="bva-abas" aria-label="Balcão Virtual">
    <?php foreach ($balcaoAbas as [$href, $rotulo, $icone, $rel, $badge]):
        if (!is_file(__DIR__ . '/../' . $href)) continue;
        $ativa = $balcaoAbasScript === $href || in_array($balcaoAbasScript, $rel, true); ?>
        <a class="bva-abas__aba<?= $ativa ? ' bva-abas__aba--ativa' : '' ?>" href="<?= htmlspecialchars($href) ?>"<?= $ativa ? ' aria-current="page"' : '' ?>>
            <i class="bi <?= htmlspecialchars($icone) ?>" aria-hidden="true"></i> <?= htmlspecialchars($rotulo) ?>
            <?php if ($badge > 0): ?><span class="bva-abas__num"><?= $badge ?><span class="adm-sr"> por tratar</span></span><?php endif; ?>
        </a>
    <?php endforeach; ?>
</nav>
<?php endif; ?>
