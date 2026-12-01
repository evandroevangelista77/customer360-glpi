// Envia o formulário ao trocar um seletor marcado com data-autosubmit (sem atributo inline, por causa da CSP do GLPI)
document.addEventListener('change', function (e) {
    var el = e.target;
    if (el && el.matches && el.matches('[data-autosubmit]') && el.form) {
        el.form.submit();
    }
});

// Tabela principal: recolher e expandir grupos
document.addEventListener('click', function (e) {
    var btn = e.target.closest && e.target.closest('[data-toggle]');
    if (!btn) { return; }
    var grp = btn.closest('.c360-grp');
    if (grp) {
        var closed = grp.classList.toggle('closed');
        btn.setAttribute('aria-expanded', closed ? 'false' : 'true');
    }
});
