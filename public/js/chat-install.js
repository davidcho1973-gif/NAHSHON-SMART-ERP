(function () {
    'use strict';
    var dialog = document.getElementById('chat-install-dialog');
    if (!dialog) return;
    var nativeButton = document.getElementById('chat-install-native');
    var deferred = null;
    var ios = /iPad|iPhone|iPod/.test(navigator.userAgent)
        || (navigator.platform === 'MacIntel' && navigator.maxTouchPoints > 1);

    function installed() {
        return (window.matchMedia && window.matchMedia('(display-mode: standalone)').matches)
            || navigator.standalone === true;
    }
    function paint() {
        nativeButton.hidden = !deferred || installed();
        document.getElementById('chat-install-ios').hidden = installed() || !!deferred || !ios;
        document.getElementById('chat-install-manual').hidden = installed() || !!deferred || ios;
        document.getElementById('chat-install-summary').textContent = installed()
            ? (dialog.dataset?.installedText || '홈 화면 앱으로 실행 중입니다.')
            : (dialog.dataset?.readyText || '홈 화면에서 바로 대화를 여세요.');
    }
    function show() {
        paint();
        if (!dialog.open) dialog.showModal();
    }
    window.ChatInstall = { show: show, installed: installed };
    if ('serviceWorker' in navigator) {
        navigator.serviceWorker.register('/sw.js', { scope: '/' }).catch(function () {});
    }
    window.addEventListener('beforeinstallprompt', function (event) {
        event.preventDefault();
        deferred = event;
        paint();
    });
    window.addEventListener('appinstalled', function () {
        deferred = null;
        dialog.close();
    });
    nativeButton.addEventListener('click', function () {
        if (!deferred) { paint(); return; }
        var prompt = deferred;
        deferred = null;
        nativeButton.disabled = true;
        Promise.resolve().then(function () { return prompt.prompt(); })
            .then(function () { return prompt.userChoice; })
            .then(function (choice) {
                if (choice && choice.outcome === 'accepted') dialog.close();
                else paint();
            }).catch(function () { paint(); })
            .finally(function () { nativeButton.disabled = false; });
    });
    dialog.addEventListener('click', function (event) {
        if (event.target !== dialog) return;
        var bounds = dialog.getBoundingClientRect();
        if (event.clientX < bounds.left || event.clientX > bounds.right
            || event.clientY < bounds.top || event.clientY > bounds.bottom) dialog.close();
    });
})();
