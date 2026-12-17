(function () {
    'use strict';
    var dialog = document.getElementById('assistant-workspace-dialog');
    var open = document.getElementById('assistant-workspace-open');
    var close = document.getElementById('assistant-workspace-close');
    if (!dialog || !open || !close) return;

    // Keep the existing form mounted: closing or Escape must not lose an unsaved draft.
    open.addEventListener('click', function () {
        if (!dialog.open) dialog.showModal();
    });
    close.addEventListener('click', function () { dialog.close(); });
    dialog.addEventListener('close', function () { open.focus(); });
})();
