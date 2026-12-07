/* Telemóvel com país (CORE, 07/12/2026): ao escolher outro país na lista (invisível, por cima da bandeira), troca a
   bandeira e o indicativo. Avisa o resto da página com o evento «tel-pais» (ex.: o MB WAY só aceita números
   portugueses). Sem este ficheiro o campo funciona na mesma: só a bandeira não muda. */
(function () {
    'use strict';
    document.querySelectorAll('[data-tel-pais]').forEach(function (caixa) {
        var lista = caixa.querySelector('select');
        var bandeira = caixa.querySelector('[data-bandeira]');
        var indicativo = caixa.querySelector('[data-indicativo]');
        if (!lista) return;
        lista.addEventListener('change', function () {
            var op = lista.options[lista.selectedIndex];
            if (!op) return;
            if (bandeira) bandeira.src = '/assets/img/bandeiras/' + op.value + '.svg';
            var m = op.textContent.match(/\(\+(\d+)\)\s*$/);
            if (indicativo && m) indicativo.textContent = '+' + m[1];
            caixa.dataset.pais = op.value;
            caixa.dispatchEvent(new CustomEvent('tel-pais', { bubbles: true, detail: { pais: op.value } }));
            // No telemóvel, depois de escolher o país, o cursor passa para o número
            var numero = caixa.querySelector('input[type="tel"]');
            if (numero && window.matchMedia('(pointer: coarse)').matches) numero.focus();
        });
        caixa.dataset.pais = lista.value;
    });
})();
