/* Balcão Virtual (CORE, 07/12/2026): pesquisa na lista dos documentos, zona de arrastar os anexos, telemóvel do MB WAY
   só quando se escolhe MB WAY, botão «A enviar…», copiar os dados do pagamento, contagem dos 4 minutos do MB WAY e
   acompanhar o pagamento (a página recarrega quando o estado muda na Faturação). Sem JavaScript tudo funciona: a lista
   aparece toda, o campo dos anexos é o do browser e a página do pedido tem o botão «Já paguei: atualizar». */
(function () {
    'use strict';

    var semAcentos = function (t) {
        return (t || '').normalize('NFD').replace(/[̀-ͯ]/g, '').toLowerCase();
    };
    var el = function (tag, classe, texto) {
        var e = document.createElement(tag);
        if (classe) e.className = classe;
        if (texto !== undefined) e.textContent = texto;
        return e;
    };
    var icone = function (nome) {
        var i = el('i', 'bi ' + nome);
        i.setAttribute('aria-hidden', 'true');
        return i;
    };

    // ---- Pesquisa na lista dos documentos ----
    var busca = document.querySelector('[data-busca]');
    var lista = document.getElementById('bv-lista');
    if (busca && lista) {
        var campo = busca.querySelector('input');
        var resultado = document.getElementById('bv-busca-res');
        var vazio = document.getElementById('bv-vazio');
        var itens = Array.prototype.slice.call(lista.children);
        var espera = null;
        if (itens.length > 4) busca.hidden = false;
        campo.addEventListener('input', function () {
            var q = semAcentos(campo.value.trim());
            var vistos = 0;
            itens.forEach(function (li) {
                var ok = !q || semAcentos(li.textContent).indexOf(q) !== -1;
                li.hidden = !ok;
                if (ok) vistos++;
            });
            if (vazio) vazio.hidden = vistos > 0;
            clearTimeout(espera);
            espera = setTimeout(function () {
                if (resultado) resultado.textContent = q ? (vistos === 1 ? '1 documento encontrado.' : vistos + ' documentos encontrados.') : '';
            }, 500);
        });
    }

    // ---- Anexos: zona de arrastar + lista com «Tirar» ----
    var EXTENSOES = ['pdf', 'jpg', 'jpeg', 'png', 'webp', 'doc', 'docx'];
    var MAXIMO = 10 * 1024 * 1024;
    document.querySelectorAll('[data-zona]').forEach(function (zona) {
        var input = zona.querySelector('input[type="file"]');
        var listaFich = zona.parentNode.querySelector('[data-ficheiros]');
        if (!input || !listaFich || typeof DataTransfer === 'undefined') return;
        try { new DataTransfer(); } catch (e) { return; }
        var escolhidos = [];
        var aviso = el('p', 'balcao-ficheiros__aviso');
        aviso.setAttribute('role', 'status');
        listaFich.parentNode.insertBefore(aviso, listaFich.nextSibling);
        zona.classList.add('balcao-zona--js');
        var texto = zona.querySelector('.balcao-zona__texto');
        if (texto) texto.hidden = false;

        var tamanho = function (b) {
            return b < 1024 * 1024 ? Math.max(1, Math.round(b / 1024)) + ' KB' : (b / 1024 / 1024).toFixed(1).replace('.', ',') + ' MB';
        };
        var iconeFich = function (nome) {
            var ext = nome.split('.').pop().toLowerCase();
            if (ext === 'pdf') return 'bi-file-earmark-pdf';
            if (ext === 'doc' || ext === 'docx') return 'bi-file-earmark-word';
            return 'bi-file-earmark-image';
        };
        var aplicar = function () {
            var dt = new DataTransfer();
            escolhidos.forEach(function (f) { dt.items.add(f); });
            input.files = dt.files;
            listaFich.textContent = '';
            escolhidos.forEach(function (f, n) {
                var li = el('li', 'balcao-ficheiros__item');
                li.appendChild(icone(iconeFich(f.name) + ' balcao-ficheiros__ico'));
                var info = el('span', 'balcao-ficheiros__info');
                info.appendChild(el('span', 'balcao-ficheiros__nome', f.name));
                info.appendChild(el('span', 'balcao-ficheiros__tam', tamanho(f.size)));
                li.appendChild(info);
                var tirar = el('button', 'balcao-ficheiros__tirar');
                tirar.type = 'button';
                tirar.appendChild(icone('bi-x-lg'));
                tirar.appendChild(document.createTextNode(' Tirar'));
                tirar.appendChild(el('span', 'sr-only', ' ' + f.name));
                tirar.addEventListener('click', function () {
                    escolhidos.splice(n, 1);
                    aplicar();
                    aviso.textContent = 'Tirou ' + f.name + '.';
                    input.focus();
                });
                li.appendChild(tirar);
                listaFich.appendChild(li);
            });
            listaFich.hidden = escolhidos.length === 0;
        };
        var juntar = function (novos) {
            var recusados = [];
            Array.prototype.forEach.call(novos, function (f) {
                var ext = f.name.split('.').pop().toLowerCase();
                if (EXTENSOES.indexOf(ext) === -1) { recusados.push(f.name + ' (tipo de ficheiro não aceite)'); return; }
                if (f.size > MAXIMO) { recusados.push(f.name + ' (tem mais de 10 MB)'); return; }
                var repetido = escolhidos.some(function (g) { return g.name === f.name && g.size === f.size; });
                if (!repetido) escolhidos.push(f);
            });
            aplicar();
            aviso.textContent = recusados.length ? 'Não juntámos: ' + recusados.join('; ') + '.'
                : (escolhidos.length === 1 ? '1 ficheiro escolhido.' : escolhidos.length + ' ficheiros escolhidos.');
            aviso.classList.toggle('balcao-ficheiros__aviso--erro', recusados.length > 0);
        };
        input.addEventListener('change', function () { juntar(input.files); });
        ['dragenter', 'dragover'].forEach(function (ev) {
            zona.addEventListener(ev, function (e) { e.preventDefault(); zona.classList.add('balcao-zona--por-cima'); });
        });
        ['dragleave', 'drop'].forEach(function (ev) {
            zona.addEventListener(ev, function (e) {
                if (ev === 'dragleave' && zona.contains(e.relatedTarget)) return;
                zona.classList.remove('balcao-zona--por-cima');
            });
        });
        zona.addEventListener('drop', function (e) {
            e.preventDefault();
            if (e.dataTransfer && e.dataTransfer.files.length) juntar(e.dataTransfer.files);
        });
    });

    // ---- MB WAY: o campo do telemóvel só aparece com «MB WAY» escolhido ----
    document.querySelectorAll('form').forEach(function (form) {
        var campo = form.querySelector('#bv-mbway-campo');
        var radios = form.querySelectorAll('input[name="metodo"]');
        if (!campo || !radios.length) return;
        var numeroMbway = campo.querySelector('input[type="tel"]');
        var principal = form.querySelector('[data-tel-pais]');
        var avisoPt = document.getElementById('bv-mbway-so-pt');
        var atualizar = function () {
            var mbway = form.querySelector('input[name="metodo"][value="MBWAY"]:checked');
            campo.hidden = !mbway && !campo.querySelector('[aria-invalid="true"]');
            if (!principal) return;
            var pais = principal.dataset.pais || 'pt';
            var numero = principal.querySelector('input[type="tel"]');
            if (avisoPt) avisoPt.hidden = pais === 'pt';
            // Com um número português, o campo do MB WAY mostra qual é o que vai ser usado se ficar em branco
            if (numeroMbway && numero) {
                numeroMbway.placeholder = pais === 'pt' && numero.value.trim() ? numero.value.trim() : '';
            }
        };
        radios.forEach(function (r) { r.addEventListener('change', atualizar); });
        if (principal) {
            principal.addEventListener('tel-pais', atualizar);
            var n = principal.querySelector('input[type="tel"]');
            if (n) n.addEventListener('input', atualizar);
        }
        atualizar();
    });

    // ---- «Pagar de outra forma»: recolhido atrás de um botão enquanto há um pagamento ativo (sem JavaScript fica aberto) ----
    document.querySelectorAll('[data-recolher="1"]').forEach(function (bloco) {
        var titulo = bloco.querySelector('.balcao-outro__titulo');
        var corpo = bloco.querySelector('.balcao-outro__corpo');
        if (!titulo || !corpo) return;
        var b = el('button', 'balcao-outro__botao', titulo.textContent);
        b.type = 'button';
        b.setAttribute('aria-expanded', 'false');
        b.setAttribute('aria-controls', corpo.id);
        b.appendChild(icone('bi-chevron-down'));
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

    // ---- Botão «A enviar…» (evita dois pedidos com dois cliques) ----
    document.querySelectorAll('button[data-a-enviar]').forEach(function (b) {
        var form = b.form;
        if (!form) return;
        form.addEventListener('submit', function () {
            if (form.dataset.enviado) return;
            form.dataset.enviado = '1';
            setTimeout(function () { b.disabled = true; b.textContent = b.dataset.aEnviar; }, 0);
        });
    });

    // ---- Copiar a entidade, a referência e o valor (cada botão diz «Copiado» uns segundos) ----
    var avisoCopia = document.querySelector('[data-copiar-aviso]');
    document.querySelectorAll('[data-copiar]').forEach(function (b) {
        b.hidden = false;
        var rotulo = b.querySelector('.balcao-copiar__txt');
        var ico = b.querySelector('.bi');
        var original = rotulo ? rotulo.textContent : '';
        var volta = null;
        var feito = function () {
            b.classList.add('balcao-copiar--feito');
            if (rotulo) rotulo.textContent = 'Copiado';
            if (ico) ico.className = 'bi bi-check2';
            if (avisoCopia) avisoCopia.textContent = (b.dataset.copiarNome || 'Valor') + ' copiado.';
            clearTimeout(volta);
            volta = setTimeout(function () {
                b.classList.remove('balcao-copiar--feito');
                if (rotulo) rotulo.textContent = original;
                if (ico) ico.className = 'bi bi-copy';
            }, 2500);
        };
        b.addEventListener('click', function () {
            var valor = b.dataset.copiar;
            if (navigator.clipboard && window.isSecureContext) {
                navigator.clipboard.writeText(valor).then(feito, function () {
                    if (avisoCopia) avisoCopia.textContent = 'Não foi possível copiar.';
                });
                return;
            }
            var t = el('textarea');
            t.value = valor;
            t.setAttribute('readonly', '');
            t.style.position = 'fixed';
            t.style.opacity = '0';
            document.body.appendChild(t);
            t.select();
            try { if (document.execCommand('copy')) feito(); } catch (e) { /* sem cópia */ }
            document.body.removeChild(t);
        });
    });

    // ---- MB WAY: anel com os minutos que faltam para aceitar na app ----
    var anel = document.querySelector('[data-mbway-restam]');
    if (anel) {
        var total = parseInt(anel.dataset.total, 10) || 240;
        var fim = Date.now() + (parseInt(anel.dataset.mbwayRestam, 10) || 0) * 1000;
        var circulo = anel.querySelector('.balcao-anel__progresso');
        var tempo = anel.querySelector('[data-tempo]');
        var falado = anel.querySelector('[data-tempo-falado]');
        var expirado = document.querySelector('[data-mbway-expirado]');
        var aEspera = document.querySelector('[data-mbway-espera]');
        var perimetro = circulo ? 2 * Math.PI * parseFloat(circulo.getAttribute('r')) : 0;
        if (circulo) circulo.style.strokeDasharray = perimetro.toFixed(1);
        var avisouMinuto = false;
        var passo = function () {
            var s = Math.max(0, Math.round((fim - Date.now()) / 1000));
            if (tempo) tempo.textContent = Math.floor(s / 60) + ':' + ('0' + (s % 60)).slice(-2);
            if (circulo) circulo.style.strokeDashoffset = (perimetro * (1 - s / total)).toFixed(1);
            if (s <= 60 && s > 0 && !avisouMinuto && falado) { falado.textContent = 'Falta 1 minuto para aceitar na app MB WAY.'; avisouMinuto = true; }
            if (s === 0) {
                anel.classList.add('balcao-anel--fim');
                if (falado) falado.textContent = 'O tempo para aceitar na app MB WAY acabou.';
                if (expirado) expirado.hidden = false;
                if (aEspera) aEspera.hidden = true;
                document.querySelectorAll('.balcao-mbway__tel').forEach(function (t) { t.classList.add('balcao-mbway__tel--parado'); });
                return;
            }
            setTimeout(passo, 1000);
        };
        passo();
    }

    // ---- Acompanhar o pagamento: pergunta ao site (que pergunta à Faturação) e recarrega quando o estado muda ----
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
