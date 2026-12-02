// Comportamiento común del panel. Sin dependencias.
(function () {
    'use strict';

    var csrf = (document.querySelector('meta[name="csrf-token"]') || {}).content || '';

    /** fetch con token CSRF y JSON. Uso: App.api('../api/materias.php', {method:'PUT', body:{...}}) */
    function api(url, opts) {
        opts = opts || {};
        var headers = { 'X-CSRF-Token': csrf, 'Accept': 'application/json' };
        var body = opts.body;
        if (body && !(body instanceof FormData) && typeof body !== 'string') {
            headers['Content-Type'] = 'application/json';
            body = JSON.stringify(body);
        }
        return fetch(url, { method: opts.method || 'GET', headers: headers, body: body, credentials: 'same-origin' })
            .then(function (res) {
                return res.text().then(function (txt) {
                    var data;
                    try { data = txt ? JSON.parse(txt) : {}; } catch (e) { data = { status: 'error', message: 'Respuesta inesperada del servidor.' }; }
                    if (!res.ok || data.status === 'error') {
                        var err = new Error(data.message || ('Error ' + res.status));
                        err.data = data;
                        throw err;
                    }
                    return data;
                });
            });
    }

    function escapeHtml(s) {
        return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
            return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
        });
    }

    var ICONOS = { danger: 'alert-triangle', warning: 'alert-triangle', info: 'info', success: 'check-circle' };
    var spriteUrl = (function () {
        var use = document.querySelector('svg.icon use');
        return use ? use.getAttribute('href').split('#')[0] : '';
    })();
    function iconSvg(name) {
        if (!spriteUrl) { var u = document.querySelector('svg.icon use'); spriteUrl = u ? u.getAttribute('href').split('#')[0] : ''; }
        return spriteUrl ? '<svg class="icon" aria-hidden="true"><use href="' + spriteUrl + '#' + name + '"></use></svg>' : '';
    }

    /**
     * Ventana de diálogo propia (reemplaza confirm/alert del navegador). Devuelve una promesa.
     * App.dialog({ title, message, confirmText, cancelText, tone: 'danger'|'warning'|'info'|'success', alert: bool })
     */
    function dialog(opts) {
        opts = opts || {};
        var tone = opts.tone || 'info';
        return new Promise(function (resolve) {
            var dlg = document.createElement('dialog');
            dlg.className = 'modal modal-dialog tone-' + tone;
            dlg.setAttribute('aria-labelledby', 'dlg-title');
            dlg.innerHTML =
                '<div class="dialog-body">' +
                    '<div class="dialog-icon">' + iconSvg(ICONOS[tone] || 'info') + '</div>' +
                    '<h2 id="dlg-title"></h2>' +
                    '<p class="dialog-message"></p>' +
                '</div>' +
                '<div class="dialog-actions">' +
                    (opts.alert ? '' : '<button type="button" class="btn btn-secondary" data-r="0"></button>') +
                    '<button type="button" class="btn ' + (tone === 'danger' ? 'btn-danger' : 'btn-primary') + '" data-r="1"></button>' +
                '</div>';
            dlg.querySelector('h2').textContent = opts.title || (opts.alert ? 'Aviso' : 'Confirmar acción');
            dlg.querySelector('.dialog-message').textContent = opts.message || '';
            var ok = dlg.querySelector('[data-r="1"]');
            ok.textContent = opts.confirmText || (opts.alert ? 'Entendido' : 'Aceptar');
            var cancel = dlg.querySelector('[data-r="0"]');
            if (cancel) cancel.textContent = opts.cancelText || 'Cancelar';

            var done = false;
            function close(result) {
                if (done) return;
                done = true;
                dlg.close();
                dlg.remove();
                resolve(result);
            }
            dlg.addEventListener('click', function (e) {
                var b = e.target.closest('[data-r]');
                if (b) close(b.getAttribute('data-r') === '1');
                else if (e.target === dlg) close(false);
            });
            dlg.addEventListener('cancel', function (e) { e.preventDefault(); close(false); });
            document.body.appendChild(dlg);
            dlg.showModal();
            (opts.alert || tone !== 'danger' ? ok : cancel).focus();
        });
    }
    function confirmar(message, opts) { opts = opts || {}; opts.message = message; return dialog(opts); }
    function avisar(message, opts) { opts = opts || {}; opts.message = message; opts.alert = true; return dialog(opts); }

    window.App = { api: api, csrf: csrf, escapeHtml: escapeHtml, dialog: dialog, confirm: confirmar, alert: avisar };

    document.addEventListener('DOMContentLoaded', function () {
        var body = document.body;

        // Menú lateral en celular
        var toggle = document.querySelector('[data-sidebar-toggle]');
        function setOpen(open) {
            body.classList.toggle('sidebar-open', open);
            if (toggle) toggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        }
        if (toggle) toggle.addEventListener('click', function () { setOpen(!body.classList.contains('sidebar-open')); });
        document.querySelectorAll('[data-sidebar-close]').forEach(function (el) { el.addEventListener('click', function () { setOpen(false); }); });
        document.addEventListener('keydown', function (e) { if (e.key === 'Escape') setOpen(false); });

        // Cerrar alertas
        document.addEventListener('click', function (e) {
            var btn = e.target.closest('[data-dismiss]');
            if (btn) { var a = btn.closest('.alert'); if (a) a.remove(); }
        });

        // Confirmación antes de enviar: <form data-confirm="¿Seguro?"> o <button data-confirm="...">
        // Opcionales: data-confirm-title, data-confirm-ok, data-confirm-tone="danger|warning|info".
        document.addEventListener('submit', function (e) {
            var form = e.target;
            if (form.dataset.confirmed === '1') { delete form.dataset.confirmed; return; }
            var sub = e.submitter || null;
            var src = sub && sub.hasAttribute('data-confirm') ? sub : form;
            var msg = src.getAttribute('data-confirm');
            if (!msg) return;
            e.preventDefault();

            var peligroso = (sub && (sub.classList.contains('btn-danger') || sub.classList.contains('danger'))) ||
                            /eliminar|borrar|cancelar|retirar|quitar|desactivar/i.test(msg + ' ' + (sub ? sub.textContent : ''));
            var textoBoton = sub ? (sub.getAttribute('aria-label') || sub.getAttribute('title') || sub.textContent || '').replace(/\s+/g, ' ').trim() : '';
            var botonUtil = textoBoton.length > 1 && textoBoton.length <= 28;
            confirmar(msg, {
                title: src.getAttribute('data-confirm-title') || (botonUtil ? textoBoton : 'Confirmar acción'),
                confirmText: src.getAttribute('data-confirm-ok') || (botonUtil ? textoBoton : 'Aceptar'),
                tone: src.getAttribute('data-confirm-tone') || (peligroso ? 'danger' : 'warning')
            }).then(function (ok) {
                if (!ok) return;
                form.dataset.confirmed = '1';
                if (form.requestSubmit) {
                    form.requestSubmit(sub && sub.form === form ? sub : undefined);
                } else {
                    if (sub && sub.name) {
                        var h = document.createElement('input');
                        h.type = 'hidden'; h.name = sub.name; h.value = sub.value;
                        form.appendChild(h);
                    }
                    form.submit();
                }
            });
        });

        // Abrir/cerrar modales: <button data-open="idDialog">, <button data-close>
        document.addEventListener('click', function (e) {
            var opener = e.target.closest('[data-open]');
            if (opener) {
                var dlg = document.getElementById(opener.getAttribute('data-open'));
                if (dlg && dlg.showModal) dlg.showModal();
            }
            var closer = e.target.closest('[data-close]');
            if (closer) { var d = closer.closest('dialog'); if (d) d.close(); }
        });
        document.querySelectorAll('dialog.modal').forEach(function (d) {
            d.addEventListener('click', function (e) { if (e.target === d) d.close(); });
        });

        // Filtro de tablas: <input data-filter="#idTabla">
        document.querySelectorAll('[data-filter]').forEach(function (input) {
            var table = document.querySelector(input.getAttribute('data-filter'));
            if (!table) return;
            input.addEventListener('input', function () {
                var q = input.value.trim().toLowerCase();
                table.querySelectorAll('tbody tr').forEach(function (tr) {
                    tr.style.display = !q || tr.textContent.toLowerCase().indexOf(q) !== -1 ? '' : 'none';
                });
            });
        });

        // Tablas -> tarjetas en celular: cada celda recibe la etiqueta de su columna.
        // Se excluyen las tablas con celdas combinadas por filas (rowspan) o con class="table-keep".
        document.querySelectorAll('table.table').forEach(function (table) {
            if (table.classList.contains('table-keep')) return;
            var heads = Array.prototype.map.call(table.querySelectorAll('thead th'), function (th) { return th.textContent.trim(); });
            if (!heads.length) return;
            // Celdas agrupadas por filas (p. ej. el día en un horario): se copian a las filas siguientes
            // como .rs-clone, ocultas en escritorio y visibles en celular, para que cada tarjeta tenga su dato.
            table.querySelectorAll('tbody td[rowspan]').forEach(function (td) {
                var span = parseInt(td.getAttribute('rowspan'), 10) || 1;
                if (span < 2) return;
                var col = Array.prototype.indexOf.call(td.parentNode.children, td);
                var tr = td.parentNode;
                for (var k = 1; k < span; k++) {
                    tr = tr.nextElementSibling;
                    if (!tr) break;
                    var clone = td.cloneNode(true);
                    clone.removeAttribute('rowspan');
                    clone.classList.add('rs-clone');
                    tr.insertBefore(clone, tr.children[col] || null);
                }
            });
            table.classList.add('table-stack');
            table.querySelectorAll('tbody tr, tfoot tr').forEach(function (tr) {
                Array.prototype.forEach.call(tr.children, function (td, i) {
                    if (heads[i] && td.colSpan === 1 && !td.hasAttribute('data-label')) td.setAttribute('data-label', heads[i]);
                    // Agrupa el contenido para que en celular quede a la derecha y apilado
                    if (!td.classList.contains('actions') && td.childNodes.length > 1 && !td.querySelector(':scope > .cell')) {
                        var cell = document.createElement('div');
                        cell.className = 'cell';
                        while (td.firstChild) cell.appendChild(td.firstChild);
                        td.appendChild(cell);
                    }
                });
            });
            var wrap = table.closest('.table-wrap');
            if (wrap) wrap.classList.add('has-stack');
        });

        // Envío automático de selects: <select data-autosubmit>
        document.querySelectorAll('[data-autosubmit]').forEach(function (el) {
            el.addEventListener('change', function () { if (el.form) el.form.submit(); });
        });

        // Imprimir: <button data-print>
        document.querySelectorAll('[data-print]').forEach(function (el) {
            el.addEventListener('click', function () { window.print(); });
        });
    });
})();
