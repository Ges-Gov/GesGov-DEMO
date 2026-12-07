<?php
/**
 * Telemóvel com país (CORE, 07/12/2026): campo com a bandeira e o indicativo à esquerda e, por baixo, uma lista
 * normal do browser (invisível) — no telemóvel abre o seletor do sistema, no computador escolhe-se também a escrever.
 * Portugal vem escolhido. Os números portugueses guardam-se como antes (9 algarismos); os outros com «+indicativo».
 * A lista dos países e as bandeiras: includes/paises_telefone.php e assets/img/bandeiras/ (flag-icons, MIT).
 * O JavaScript (assets/js/telefone-pais.js) só troca a bandeira; sem ele o campo funciona na mesma.
 */
require_once __DIR__ . '/validacao.php';

const TELEFONE_PAISES_PRIMEIRO = ['pt', 'es', 'fr', 'ch', 'lu', 'gb', 'de', 'br'];

/** [código => [nome, indicativo]], por ordem alfabética (pt-PT). */
function paisesTelefone(): array
{
    static $paises = null;
    return $paises ??= require __DIR__ . '/paises_telefone.php';
}

/** Separa um número guardado em [país, número nacional] para voltar a mostrar no campo. */
function telefoneSeparar(?string $telefone): array
{
    $t = telefoneLimpo((string)$telefone);
    if ($t === '' || !str_starts_with($t, '+')) return ['pt', $t];
    $d = substr($t, 1);
    $melhor = null;
    // Os mais usados primeiro: num indicativo partilhado (+1, +44, +7…) fica o país mais provável
    $ordem = array_unique(array_merge(TELEFONE_PAISES_PRIMEIRO, ['us', 'ru'], array_keys(paisesTelefone())));
    foreach ($ordem as $c) {
        $ind = paisesTelefone()[$c][1] ?? null;
        if ($ind !== null && str_starts_with($d, $ind) && ($melhor === null || strlen($ind) > strlen(paisesTelefone()[$melhor][1]))) {
            $melhor = $c;
        }
    }
    return $melhor ? [$melhor, substr($d, strlen(paisesTelefone()[$melhor][1]))] : ['pt', $t];
}

/** Junta o país e o número escrito. Se a pessoa escreveu o indicativo («+44…», «0044…»), vale o que escreveu. */
function telefoneJuntar(string $pais, string $numero): string
{
    $n = telefoneLimpo($numero);
    if ($n === '' || str_starts_with($n, '+')) return $n;
    $p = paisesTelefone()[$pais] ?? null;
    if ($p === null || $pais === 'pt') return $n;
    return '+' . $p[1] . ltrim($n, '0');   // o 0 nacional (ex.: 07… no Reino Unido) não entra no número internacional
}

/** País escolhido no formulário (código válido ou «pt»). */
function telefonePaisPedido(?string $valor): string
{
    $c = strtolower(trim((string)$valor));
    return isset(paisesTelefone()[$c]) ? $c : 'pt';
}

/**
 * O campo: bandeira + indicativo + número. $nome é o name do número; o país vai em «{$nome}_pais».
 * $atributos: atributos extra do <input> do número (required, aria-*, autocomplete…), já escapados.
 */
function campoTelefonePais(string $id, string $nome, string $numero, string $pais, string $atributos = ''): string
{
    $h = fn($t) => htmlspecialchars((string)$t, ENT_QUOTES, 'UTF-8');
    $paises = paisesTelefone();
    $pais = isset($paises[$pais]) ? $pais : 'pt';
    $opcao = fn($c) => '<option value="' . $h($c) . '"' . ($c === $pais ? ' selected' : '') . '>' . $h($paises[$c][0] . ' (+' . $paises[$c][1] . ')') . '</option>';
    $primeiros = array_values(array_filter(TELEFONE_PAISES_PRIMEIRO, fn($c) => isset($paises[$c])));
    $todos = array_keys($paises);
    $selecionadoNosPrimeiros = in_array($pais, $primeiros, true);
    // Um país só aparece com «selected» uma vez (se estiver nos mais usados, não se marca outra vez na lista toda)
    $opcaoTodos = fn($c) => '<option value="' . $h($c) . '"' . ($c === $pais && !$selecionadoNosPrimeiros ? ' selected' : '') . '>'
        . $h($paises[$c][0] . ' (+' . $paises[$c][1] . ')') . '</option>';

    return '<div class="tel-pais" data-tel-pais>'
        . '<span class="tel-pais__pais">'
        . '<img src="/assets/img/bandeiras/' . $h($pais) . '.svg" alt="" width="24" height="18" class="tel-pais__bandeira" data-bandeira>'
        . '<span class="tel-pais__indicativo" data-indicativo aria-hidden="true">+' . $h($paises[$pais][1]) . '</span>'
        . '<i class="bi bi-chevron-down" aria-hidden="true"></i>'
        . '<select id="' . $h($id) . '-pais" name="' . $h($nome) . '_pais" class="tel-pais__lista" aria-label="País do telemóvel">'
        . '<optgroup label="Mais usados">' . implode('', array_map($opcao, $primeiros)) . '</optgroup>'
        . '<optgroup label="Todos os países">' . implode('', array_map($opcaoTodos, $todos)) . '</optgroup>'
        . '</select></span>'
        . '<input type="tel" id="' . $h($id) . '" name="' . $h($nome) . '" maxlength="20" inputmode="tel" autocomplete="tel-national" value="' . $h($numero) . '"' . $atributos . '>'
        . '</div>';
}

/** Número para mostrar: «935 251 558» (português) ou «+44 7700 900123» tal como está. */
function telefoneMostrar(?string $telefone): string
{
    [$pais, $n] = telefoneSeparar($telefone);
    if ($pais === 'pt' && preg_match('/^\d{9}$/', $n)) return trim(chunk_split($n, 3, ' '));
    return $pais === 'pt' ? (string)$telefone : '+' . paisesTelefone()[$pais][1] . ' ' . $n;
}
