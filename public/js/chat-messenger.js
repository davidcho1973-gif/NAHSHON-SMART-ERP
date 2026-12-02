/* Shared chat interactions. Messages and memberships always come from the server. */
(function () {
    'use strict';
    document.querySelectorAll('[data-room-filter]').forEach(function (input) {
        input.addEventListener('input', function () {
            var query = input.value.trim().toLocaleLowerCase();
            var visible = 0;
            document.querySelectorAll('[data-room-label]').forEach(function (room) {
                room.hidden = !room.dataset.roomLabel.toLocaleLowerCase().includes(query);
                if (!room.hidden) visible++;
            });
            var empty = document.getElementById('room-filter-empty');
            if (empty) empty.hidden = visible > 0 || !query;
        });
    });
    var roomForm = document.getElementById('new-room');
    var roomButton = document.getElementById('btn-new-room');
    function openRoom() {
        if (!roomForm) return;
        roomForm.hidden = false;
        roomForm.scrollIntoView({ behavior: 'smooth', block: 'center' });
        roomForm.querySelector('[name=name]').focus({ preventScroll: true });
    }
    if (roomButton) roomButton.addEventListener('click', openRoom);
    if (roomForm && (location.hash === '#new-room' || document.querySelector('.chat-error'))) openRoom();
    document.getElementById('new-room-cancel')?.addEventListener('click', function () { roomForm.hidden = true; });
    document.querySelectorAll('[data-chat-close]').forEach(function (button) {
        button.addEventListener('click', function () { document.getElementById('sheet-back')?.click(); });
    });
    document.addEventListener('keydown', function (event) {
        if (event.key === 'Escape') document.getElementById('sheet-back')?.click();
    });

    var Recognition = window.SpeechRecognition || window.webkitSpeechRecognition;
    var active = null;
    var leaving = false;
    var buttons = Array.from(document.querySelectorAll('[data-chat-mic]'));
    var statuses = Array.from(document.querySelectorAll('[data-mic-status]'));
    function announce(text) {
        statuses.forEach(function (status) { status.hidden = !text; status.textContent = text; });
    }
    function stop() { if (active) { try { active.stop(); } catch (_) {} } }
    buttons.forEach(function (button) {
        if (!Recognition) {
            button.title = '휴대폰 키보드의 마이크로 입력할 수 있습니다.';
            button.addEventListener('click', function () {
                announce('이 브라우저는 음성 입력을 지원하지 않습니다. 휴대폰 키보드의 마이크를 이용해 주세요.');
                document.getElementById(button.dataset.chatMic)?.focus();
            });
            return;
        }
        button.addEventListener('click', function () {
            if (active) { stop(); return; }
            var input = document.getElementById(button.dataset.chatMic);
            if (!input || input.disabled) return;
            var rec;
            try { rec = new Recognition(); } catch (_) {
                announce('마이크를 시작하지 못했습니다. 키보드로 입력하거나 다시 눌러 주세요.');
                return;
            }
            var base = input.value;
            var finalText = '';
            var wasReadOnly = input.readOnly;
            var disabledStates = buttons.map(function (b) { return b.disabled; });
            rec.lang = ({ ko: 'ko-KR', en: 'en-US', es: 'es-US' })[document.documentElement.lang] || 'ko-KR';
            rec.interimResults = true;
            rec.continuous = true;
            active = rec;
            input.readOnly = true;
            button.setAttribute('aria-pressed', 'true');
            buttons.forEach(function (b) { b.disabled = b !== button; });
            announce('듣고 있습니다. 마이크를 다시 누르면 멈춥니다. 내용을 확인한 뒤 전송해 주세요.');
            function write(text) {
                input.value = (base + (base && text ? ' ' : '') + text).slice(0, input.maxLength > 0 ? input.maxLength : 4000);
                input.dispatchEvent(new Event('input', { bubbles: true }));
            }
            rec.onresult = function (event) {
                if (active !== rec) return;
                var interim = '';
                for (var i = event.resultIndex; i < event.results.length; i++) {
                    if (event.results[i].isFinal) finalText += event.results[i][0].transcript;
                    else interim += event.results[i][0].transcript;
                }
                write(finalText + interim);
            };
            var error = false;
            rec.onerror = function (event) {
                error = true;
                announce(event.error === 'not-allowed' || event.error === 'service-not-allowed'
                    ? '마이크 권한이 꺼져 있습니다. 브라우저 설정에서 마이크를 허용해 주세요.'
                    : event.error === 'no-speech' ? '음성이 들리지 않았습니다. 다시 눌러 주세요.'
                    : '음성 입력을 마쳤습니다. 입력 내용을 확인하거나 키보드로 작성해 주세요.');
            };
            rec.onend = function () {
                if (active !== rec) return;
                active = null;
                input.readOnly = wasReadOnly;
                button.setAttribute('aria-pressed', 'false');
                buttons.forEach(function (b, index) { b.disabled = disabledStates[index]; });
                if (!error) announce('입력 내용을 확인한 뒤 전송해 주세요.');
                if (!document.hidden && !leaving) input.focus();
            };
            try { rec.start(); } catch (_) { rec.onend(); announce('마이크를 시작하지 못했습니다. 다시 눌러 주세요.'); }
        });
    });
    // Dictation is a draft only. Never send while a recognizer can still change it.
    ['composer-form', 'thread-form'].forEach(function (id) {
        document.getElementById(id)?.addEventListener('submit', function (event) {
            if (active) {
                event.preventDefault(); event.stopImmediatePropagation(); stop();
                announce('음성 입력을 멈췄습니다. 내용을 확인한 뒤 전송을 다시 눌러 주세요.');
            }
        }, true);
    });
    document.getElementById('btn-ai')?.addEventListener('click', function (event) {
        if (active) {
            event.preventDefault(); event.stopImmediatePropagation(); stop();
            announce('음성 입력을 멈췄습니다. 내용을 확인한 뒤 AI 버튼을 다시 눌러 주세요.');
        }
    }, true);
    window.addEventListener('pagehide', function () { leaving = true; stop(); });
    window.addEventListener('pageshow', function () { leaving = false; });
    document.addEventListener('visibilitychange', function () { if (document.hidden) stop(); });
})();
