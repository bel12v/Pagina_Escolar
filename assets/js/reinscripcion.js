// Selección de materias en la reinscripción del alumno.
(function () {
    'use strict';
    var form = document.getElementById('form-reinscripcion');
    if (!form) return;
    var checks = Array.prototype.slice.call(form.querySelectorAll('input[name="materias[]"]'));
    var contador = document.getElementById('ri-contador');

    function actualizar() {
        if (contador) contador.textContent = checks.filter(function (c) { return c.checked; }).length;
    }

    // Una materia solo puede elegirse en un grupo
    function exclusiva(c) {
        if (!c.checked) return;
        checks.forEach(function (o) {
            if (o !== c && o.getAttribute('data-materia') === c.getAttribute('data-materia')) o.checked = false;
        });
    }

    checks.forEach(function (c) {
        c.addEventListener('change', function () { exclusiva(c); actualizar(); });
    });

    form.querySelectorAll('[data-elegir-grupo]').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var g = btn.getAttribute('data-elegir-grupo');
            checks.forEach(function (c) {
                if (c.getAttribute('data-grupo') === g && !c.disabled) { c.checked = true; exclusiva(c); }
            });
            actualizar();
        });
    });

    form.addEventListener('submit', function (e) {
        if (!checks.some(function (c) { return c.checked; })) {
            e.preventDefault();
            e.stopImmediatePropagation();
            if (window.App && App.alert) {
                App.alert('Marca al menos una materia de la oferta para enviar tu solicitud.', { title: 'Selecciona tus materias', tone: 'info' });
            } else {
                window.alert('Selecciona al menos una materia.');
            }
        }
    }, true);

    actualizar();
})();
