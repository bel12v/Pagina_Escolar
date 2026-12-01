// Panel del docente: promedio en vivo, marca de cambios y aviso al salir sin guardar.
(function () {
    'use strict';
    var APROBATORIA = 6;

    function leer(input) {
        var v = String(input.value || '').replace(',', '.').trim();
        if (v === '') return null;
        var n = Number(v);
        return isFinite(n) ? n : NaN;
    }

    function badge(texto, tipo) {
        var s = document.createElement('span');
        s.className = 'badge badge-' + tipo;
        s.textContent = texto;
        return s;
    }

    document.addEventListener('DOMContentLoaded', function () {
        var form = document.querySelector('form[data-calificaciones]');
        if (!form) return;
        var contador = form.querySelector('[data-cambios]');
        var enviando = false;

        form.querySelectorAll('.input-grade').forEach(function (i) { i.dataset.original = i.defaultValue; });

        function recalcular(fila) {
            var vals = [];
            var invalido = false;
            fila.querySelectorAll('.input-grade').forEach(function (i) {
                var n = leer(i);
                var malo = n !== null && (isNaN(n) || n < 0 || n > 10);
                i.classList.toggle('is-invalid', malo);
                if (malo) invalido = true; else if (n !== null) vals.push(n);
            });
            var prom = fila.querySelector('[data-promedio]');
            var est = fila.querySelector('[data-estado]');
            if (!prom || !est) return;
            est.textContent = '';
            if (invalido) { prom.textContent = '—'; est.appendChild(badge('Revisar', 'warning')); return; }
            if (!vals.length) { prom.textContent = '—'; est.appendChild(badge('Sin calificar', 'neutral')); return; }
            var p = Math.round(vals.reduce(function (a, b) { return a + b; }, 0) / vals.length * 100) / 100;
            prom.textContent = p.toFixed(2);
            est.appendChild(p >= APROBATORIA ? badge('Aprobado', 'success') : badge('Reprobado', 'danger'));
        }

        function cambios() {
            var n = 0;
            form.querySelectorAll('.input-grade').forEach(function (i) {
                var c = i.value !== i.dataset.original;
                i.classList.toggle('is-changed', c);
                if (c) n++;
            });
            if (contador) contador.textContent = n ? n + ' cambio(s) sin guardar' : '';
            return n;
        }

        form.addEventListener('input', function (e) {
            if (!e.target.classList.contains('input-grade')) return;
            recalcular(e.target.closest('tr'));
            cambios();
        });
        form.addEventListener('submit', function () { enviando = true; });
        window.addEventListener('beforeunload', function (e) {
            if (!enviando && cambios() > 0) { e.preventDefault(); e.returnValue = ''; }
        });
        form.querySelectorAll('tr[data-alumno]').forEach(function (f) {
            if (f.querySelector('.is-invalid')) recalcular(f);
        });
        cambios();
    });
})();
