/* Balcão Virtual (CORE, 07/12/2026): telemóvel do MB WAY só quando se escolhe MB WAY, botão «A enviar…», copiar a
   referência e acompanhar o pagamento (a página recarrega quando o estado muda na Faturação). */
(function () {
    'use strict';

    // Revelação progressiva: o campo do telemóvel MB WAY só aparece com «MB WAY» escolhido
    document.querySelectorAll('form').forEach(function (form) {
        var campo = form.querySelector('#bv-mbway-campo');
        var radios = form.querySelectorAll('input[name="metodo"]');
        if (!campo || !radios.length) return;
        var atualizar = function () {
            var mbway = form.querySelector('input[name="metodo"][value="MBWAY"]:checked');
            campo.hidden = !mbway && !campo.querySelector('[aria-invalid="true"]');
        };
        radios.forEach(function (r) { r.addEventListener('change', atualizar); });
        atualizar();
    });

    // «Pagar de outra forma»: recolhido atrás de um botão enquanto há um pagamento ativo (sem JavaScript fica aberto)
    document.querySelectorAll('[data-recolher="1"]').forEach(function (bloco) {
        var titulo = bloco.querySelector('.balcao-outro__titulo');
        var corpo = bloco.querySelector('.balcao-outro__corpo');
        if (!titulo || !corpo) return;
        var b = document.createElement('button');
        b.type = 'button';
        b.className = 'balcao-outro__botao';
        b.setAttribute('aria-expanded', 'false');
        b.setAttribute('aria-controls', corpo.id);
        b.textContent = titulo.textContent;
        var seta = document.createElement('i');
        seta.className = 'bi bi-chevron-down';
        seta.setAttribute('aria-hidden', 'true');
        b.appendChild(seta);
        titulo.textContent = '';
        titulo.appendChild(b);
        corpo.hidden = true;
        b.addEventListener('click', function () {
            var abrir = corpo.hidden;
            corpo.hidden = !abrir;
            b.setAttribute('aria-expanded', abrir ? 'true' : 'false');
            if (abrir) {
                var primeiro = corpo.querySelector('input:checked, input:not([type="hidden"])');
                if (primeiro) primeiro.focus();
            }
        });
    });

    // Botão «A enviar…» (evita dois pedidos com dois cliques)
    document.querySelectorAll('button[data-a-enviar]').forEach(function (b) {
        var form = b.form;
        if (!form) return;
        form.addEventListener('submit', function () {
            if (form.dataset.enviado) return;
            form.dataset.enviado = '1';
            setTimeout(function () { b.disabled = true; b.textContent = b.dataset.aEnviar; }, 0);
        });
    });

    // Copiar a referência Multibanco
    document.querySelectorAll('[data-copiar]').forEach(function (b) {
        b.addEventListener('click', function () {
            var aviso = b.parentNode.querySelector('.balcao-copiado');
            var feito = function () { if (aviso) aviso.textContent = 'Referência copiada.'; };
            if (navigator.clipboard) {
                navigator.clipboard.writeText(b.dataset.copiar).then(feito, function () { if (aviso) aviso.textContent = 'Não foi possível copiar.'; });
            }
        });
    });

    // Acompanhar o pagamento: pergunta ao site (que pergunta à Faturação) e recarrega quando o estado muda
    var caixa = document.querySelector('[data-acompanhar]');
    if (caixa) {
        var url = caixa.dataset.acompanhar, chave = caixa.dataset.chave;
        var intervalo = parseInt(caixa.dataset.intervalo, 10) || 20000;
        var tentativas = 0;
        var perguntar = function () {
            if (document.hidden) { setTimeout(perguntar, intervalo); return; }
            fetch(url, { credentials: 'same-origin', cache: 'no-store' })
                .then(function (r) { return r.ok ? r.json() : null; })
                .then(function (d) {
                    if (d && d.chave && d.chave !== chave) { window.location.reload(); return; }
                    tentativas++;
                    // MB WAY: 4 minutos a 4 s; depois mais devagar
                    setTimeout(perguntar, tentativas > 75 ? Math.max(intervalo, 20000) : intervalo);
                })
                .catch(function () { setTimeout(perguntar, Math.max(intervalo, 20000)); });
        };
        setTimeout(perguntar, intervalo);
    }
})();
