(function () {
    'use strict';
    const menus = () => document.querySelectorAll('[data-compose-menu], [data-personal-menu]');
    document.addEventListener('click', event => {
        menus().forEach(menu => {
            if (!menu.contains(event.target) || event.target.closest('button, a')) menu.open = false;
        });
    });
    document.addEventListener('keydown', event => {
        if (event.key !== 'Escape') return;
        menus().forEach(menu => { if (menu.open) { menu.open = false; menu.querySelector('summary')?.focus(); } });
    });
    document.querySelector('[data-purpose-form]')?.addEventListener('submit', async event => {
        event.preventDefault();
        const form = event.currentTarget, status = form.querySelector('[role=status]'), button = form.querySelector('button');
        if (button.disabled) return;
        if (document.getElementById('files')?.files.length || document.getElementById('body')?.value.trim()) {
            status.textContent = form.dataset.unsent; return;
        }
        button.disabled = true;
        try {
            const response = await fetch(form.dataset.url, {method:'PATCH', headers:{'Content-Type':'application/json',Accept:'application/json','X-CSRF-TOKEN':document.querySelector('meta[name="csrf-token"]')?.content || document.querySelector('input[name="_token"]')?.value || ''}, body:JSON.stringify({work_purpose:form.querySelector('select').value})});
            if (!response.ok) throw new Error();
            location.reload();
        } catch (_) { status.textContent = form.dataset.error; button.disabled = false; }
    });
})();
