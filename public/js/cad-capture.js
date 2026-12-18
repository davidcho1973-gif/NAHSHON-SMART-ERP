(function () {
    "use strict";
    // The drawing stores geometry; field observations alone determine installation colours.
    window.createCADCapture = function (api) {
        const language = (() => { try { return localStorage.getItem("smartCompanyLanguage"); } catch { return "ko"; } })();
        const t = (ko, en, es) => language === "en" ? en : language === "es" ? es : ko;
        const labels = {
            installed: t("설치 완료", "Installed", "Instalado"),
            not_installed: t("미설치", "Not installed", "Sin instalar"),
            unknown: t("미확인", "Unconfirmed", "Sin confirmar"),
        };
        const colors = { installed: "#34d399", not_installed: "#94a3b8", unknown: "#fbbf24" };
        const el = (tag, text, id) => { const n = document.createElement(tag); if (text) n.textContent = text; if (id) n.id = "cc-" + id; return n; };
        const button = (text, fn, id) => { const b = el("button", text, id); b.type = "button"; b.onclick = fn; return b; };
        const field = (parent, label, id, kind = "text") => {
            const wrap = el("label", label), input = el(kind === "select" || kind === "textarea" ? kind : "input", "", id);
            if (!["select", "textarea"].includes(kind)) input.type = kind;
            wrap.append(input); parent.append(wrap); return input;
        };
        const $ = (id) => document.getElementById("cc-" + id);
        const trigger = button(t("360° 현장·배관", "360° Site & piping", "360° Obra y tuberías"), toggle, "open");
        trigger.setAttribute("aria-expanded", "false"); trigger.setAttribute("aria-controls", "cad-capture-panel");
        document.querySelector("header").append(trigger);
        const panel = el("aside"); panel.id = "cad-capture-panel"; panel.hidden = true;
        panel.setAttribute("aria-label", trigger.textContent);
        document.querySelector("main").append(panel);
        const heading = el("div"); heading.className = "cc-heading";
        heading.append(el("h2", trigger.textContent), button(t("닫기", "Close", "Cerrar"), toggle, "close")); panel.append(heading);
        panel.append(el("p", "", "context"), el("p", "", "message")); $("message").setAttribute("role", "status");
        const legend = el("div"); legend.className = "cc-legend";
        for (const [value, label] of Object.entries(labels)) { const item = el("span", "● " + label); item.style.color = colors[value]; legend.append(item); }
        panel.append(legend);
        const mode = field(panel, t("도면 클릭으로 사진·배관 열기", "Open photos and pipes from the drawing", "Abrir fotos y tuberías desde el plano"), "click", "checkbox"); mode.checked = true;
        panel.append(button(t("사진·상태 새로고침", "Refresh photos and status", "Actualizar fotos y estado"), () => run(load), "refresh"), button(t("도면 전체 보기", "Fit drawing", "Ver plano completo"), () => api.fit(), "fit"));
        const setup = el("details"); setup.append(el("summary", t("촬영 지점·배관 등록", "Register camera points and pipes", "Registrar puntos y tuberías"))); panel.append(setup);
        setup.append(el("p", t("번호/기호로 촬영 지점을, 배관 경로로 구간을 그린 뒤 도면을 저장하세요. 저장한 표시를 선택해 등록합니다.", "Draw a numbered pin or pipe route, save the drawing, then register the saved mark.", "Dibuje un marcador o recorrido, guarde el plano y registre la marca guardada.")));
        setup.append(button(t("촬영 지점 찍기", "Draw camera point", "Dibujar punto"), () => startMarkup("pin")), button(t("배관 구간 그리기", "Draw pipe segment", "Dibujar tubería"), () => startMarkup("route")));
        field(setup, t("저장할 도면 표시", "Drawing mark", "Marca del plano"), "mark", "select");
        field(setup, t("이름", "Name", "Nombre"), "title").maxLength = 120;
        setup.append(button(t("선택 표시 등록", "Register selected mark", "Registrar marca seleccionada"), register, "register"));
        field(panel, t("촬영 지점", "Camera point", "Punto de cámara"), "point", "select");
        field(panel, t("촬영 사진·날짜", "Photo and capture date", "Foto y fecha de captura"), "photo", "select");
        const upload = el("details"); upload.append(el("summary", t("이 지점에 360° 사진 올리기", "Upload a 360° photo here", "Subir foto 360° aquí"))); panel.append(upload);
        upload.append(el("p", t("카메라 앱에서 내보낸 2:1 구면 파노라마 JPG를 사용하세요. 일반 사진과 INSP 원본은 지원하지 않습니다.", "Use a 2:1 equirectangular JPEG exported by the camera app. Flat photos and INSP files are not supported.", "Use un JPEG equirectangular 2:1 exportado desde la aplicación. No se admiten fotos planas ni archivos INSP.")));
        const file = field(upload, "JPEG · 2:1 · 1024–8192px · ≤25MB", "file", "file"); file.accept = ".jpg,.jpeg,image/jpeg";
        field(upload, t("현지 촬영 일시", "Local capture time", "Fecha y hora local"), "captured", "datetime-local");
        field(upload, t("촬영 현장 시간대", "Site time zone", "Zona horaria de obra"), "zone").value = Intl.DateTimeFormat().resolvedOptions().timeZone || "America/New_York";
        upload.append(button(t("사진 저장", "Save photo", "Guardar foto"), uploadPhoto, "upload"));
        panel.append(el("p", "", "photo-meta"), el("p", "", "point-warning"));
        const panorama = el("div", "", "panorama"); panorama.setAttribute("aria-label", t("360도 현장 사진", "360-degree site photo", "Foto de obra 360 grados")); panel.append(panorama);
        panel.append(el("p", "", "viewer-message")); $("viewer-message").setAttribute("role", "status");
        panel.append(el("a", t("촬영 원본 다운로드", "Download original photo", "Descargar original"), "original")); $("original").hidden = true;
        field(panel, t("배관 구간", "Pipe segment", "Tramo de tubería"), "segment", "select");
        panel.append(el("p", "", "segment-meta"));
        const form = el("fieldset", "", "observation"); form.append(el("legend", t("설치 상태 확인", "Confirm installation", "Confirmar instalación"))); panel.append(form);
        const status = field(form, t("확인 결과", "Observed status", "Estado observado"), "status", "select");
        for (const [value, label] of Object.entries(labels)) status.add(new Option(label, value));
        field(form, t("사진 기준 확인일", "Photo observation date", "Fecha de la foto"), "observed", "date");
        field(form, t("확인 내용·정정 사유", "Evidence or correction note", "Evidencia o motivo de corrección"), "note", "textarea").maxLength = 2000;
        const reviewed = field(form, t("선택 사진과 현장 기록으로 이 구간의 상태를 확인했습니다.", "I verified this segment using the selected photo and field records.", "He comprobado este tramo con la foto y los registros de obra."), "reviewed", "checkbox");
        form.append(el("p", t("사진을 돌려 배관을 화면 중앙에 맞추면 그 방향을 함께 저장합니다. 가려진 구간은 미확인으로 남기세요.", "Centre the pipe in the panorama to save its viewing direction. Leave hidden pipes unconfirmed.", "Centre la tubería en la panorámica para guardar la dirección. Deje sin confirmar los tramos ocultos.")));
        form.append(button(t("확인 결과 저장", "Save observation", "Guardar observación"), saveObservation, "save"));
        panel.append(el("p", t("설치 상태는 검사·압력시험·기성 승인과 별개입니다. 사진 날짜와 확인일을 각각 확인하세요.", "Installation is separate from inspection, pressure testing and payment approval. Photo and observation dates are shown separately.", "La instalación es independiente de inspección, pruebas de presión y aprobación de pago. Las fechas se muestran por separado.")));
        panel.append(button(t("확인·정정 이력", "Observation history", "Historial"), history, "history"), el("div", "", "history-list"));
        let context = null, key = "", enabled = false, working = false, sequence = 0, viewer = null, viewerKey = "", loadedPhoto = "", selectionKey = "", contextVersion = 0;
        const identity = () => { const s = api.state(); return s.record ? s.record.id + ":" + s.record.revision : ""; };
        const endpoint = () => "/" + api.state().record.id + "/capture";
        const point = () => context?.points.find(p => p.id === $("point").value);
        const photo = () => context?.captures.find(p => p.id === $("photo").value);
        const segment = () => context?.segments.find(p => p.id === $("segment").value);
        const fresh = () => context && key === identity();
        const writable = () => fresh() && context.canManage && api.state().canManage && !api.state().dirty && !api.state().busy && !api.state().pending;
        const message = value => { $("message").textContent = value; };
        const localDay = () => { const d = new Date(); return [d.getFullYear(), String(d.getMonth()+1).padStart(2,"0"), String(d.getDate()).padStart(2,"0")].join("-"); };
        function assertWrite() { if (!writable()) throw Error(t("먼저 도면 변경을 저장하고 새로고침하세요.", "Save drawing changes and refresh first.", "Guarde los cambios del plano y actualice primero.")); }
        function options(select, rows, label, empty) { const old = select.value; select.replaceChildren(new Option(empty, "")); rows.forEach(r => select.add(new Option(label(r), r.id))); if (rows.some(r => r.id === old)) select.value = old; }
        function destroyViewer() { if (viewer) { viewer.destroy(); viewer = null; } viewerKey = ""; loadedPhoto = ""; panorama.replaceChildren(); }
        function toggle() {
            if (working) return;
            enabled = !enabled; panel.hidden = !enabled; document.querySelector("main").classList.toggle("capture-open", enabled); trigger.setAttribute("aria-expanded", String(enabled));
            if (enabled) { run(load); } else { ++sequence; destroyViewer(); }
            requestAnimationFrame(() => api.fit());
        }
        function startMarkup(kind) { if (!api.state().canManage || working) return; mode.checked = false; api.beginMarkup(kind); message(t("도면에 표시한 뒤 상단 저장을 누르고, 여기서 표시를 등록하세요.", "Draw the mark, save at the top, then register it here.", "Dibuje la marca, guarde arriba y regístrela aquí.")); }
        async function run(fn) {
            if (working) return;
            working = true; panel.setAttribute("aria-busy", "true"); controls();
            try { await fn(); } catch (e) { message(e.message); }
            finally { working = false; panel.removeAttribute("aria-busy"); controls(); }
        }
        async function load() {
            if (!api.state().record) return;
            const seq = ++sequence, k = identity(), url = endpoint() + "?revision=" + api.state().record.revision;
            let result;
            try { result = await api.request(url); }
            catch (error) { if (seq === sequence && k === identity()) { context = null; key = ""; destroyViewer(); $("point").replaceChildren(); $("photo").replaceChildren(); $("segment").replaceChildren(); $("history-list").replaceChildren(); api.render(); } throw error; }
            if (!enabled || seq !== sequence || k !== identity()) return;
            context = result; key = k; contextVersion++;
            renderLists(); api.render();
        }
        function renderLists() {
            if (!fresh()) return;
            $("context").textContent = api.state().record.title + " · Rev. " + api.state().record.revision;
            const suffix = r => !r.present ? t(" · 표시 없음", " · missing mark", " · falta marca") : r.needsReview ? t(" · 위치 재검토", " · review geometry", " · revisar geometría") : "";
            options($("point"), context.points, p => p.title + suffix(p), t("촬영 지점 선택", "Select a camera point", "Seleccionar punto"));
            options($("segment"), context.segments, s => s.title + " · " + labels[s.needsReview ? "unknown" : s.status] + suffix(s), t("배관 구간 선택", "Select a pipe", "Seleccionar tubería"));
            refreshMarks(); renderPhotos(); renderSegment(); controls();
        }
        function refreshMarks() {
            const marks = (api.state().doc?.markups || []).filter(m => ["pin","route","pen"].includes(m.kind));
            options($("mark"), marks, m => (m.text || m.label || m.id) + " · " + m.kind, t("표시 선택", "Select mark", "Seleccionar marca"));
        }
        function renderPhotos(prefer) {
            const rows = (context?.captures || []).filter(c => c.pointId === $("point").value).sort((a,b) => b.capturedAt.localeCompare(a.capturedAt));
            options($("photo"), rows, c => c.capturedLocal.replace("T"," ") + " · " + c.timeZone, t("촬영 사진 선택", "Select a photo", "Seleccionar foto"));
            if (prefer && rows.some(c => c.id === prefer)) $("photo").value = prefer;
            else if (!$("photo").value && rows.length) $("photo").value = rows[0].id;
            syncPhotoDate(); renderViewer(); controls();
        }
        function syncPhotoDate() { const p = photo(); $("observed").value = p ? p.capturedLocal.slice(0,10) : localDay(); $("observed").readOnly = !!p; }
        function renderViewer() {
            const p = photo(), s = segment(), target = p?.id || "";
            if (target !== viewerKey) $("reviewed").checked = false;
            $("point-warning").textContent = point()?.needsReview || (point() && !point().present) ? t("이 사진은 이전에 등록한 촬영 위치의 자료입니다. 현재 도면 위치가 달라졌거나 삭제되어 다시 연결해야 합니다. 새 촬영 지점을 등록하세요.", "These photos belong to the previously registered camera location. The current mark changed or was removed. Register a new camera point.", "Estas fotos pertenecen a la ubicación anterior. La marca cambió o se eliminó. Registre un nuevo punto.") : "";
            $("original").hidden = !p?.originalUrl;
            if (p?.originalUrl) $("original").href = p.originalUrl; else $("original").removeAttribute("href");
            $("photo-meta").textContent = p ? t("촬영: ","Captured: ","Captura: ") + p.capturedLocal.replace("T"," ") + " · " + p.timeZone : t("촬영 지점을 선택하고 360도 사진을 등록하세요.","Select a camera point and upload a 360° photo.","Seleccione un punto y suba una foto 360°.");
            if (target === viewerKey && viewer) { if (s?.captureId === p?.id) viewer.lookAt(s.pitch || 0, s.yaw || 0, undefined, false); return; }
            destroyViewer(); $("viewer-message").textContent = "";
            if (!p) return;
            viewerKey = p.id;
            if (!window.pannellum) { $("viewer-message").textContent = t("360도 뷰어를 불러오지 못했습니다. 페이지를 다시 여세요.","The 360° viewer could not load. Reload this page.","No se pudo cargar el visor. Recargue la página."); return; }
            try {
                viewer = window.pannellum.viewer(panorama, { type: "equirectangular", panorama: p.imageUrl, autoLoad: true, escapeHTML: true, crossOrigin: "use-credentials", showControls: true, showFullscreenCtrl: true, mouseZoom: false, yaw: s?.captureId === p.id ? (s.yaw || 0) : 0, pitch: s?.captureId === p.id ? (s.pitch || 0) : 0, hfov: 100 });
                viewer.on("load", () => { if (viewerKey === p.id) { loadedPhoto = p.id; $("viewer-message").textContent = t("드래그로 둘러보기 · +/−로 확대", "Drag to look around · +/− to zoom", "Arrastre para mirar · +/− para ampliar"); controls(); } });
                viewer.on("error", () => { if (viewerKey === p.id) { loadedPhoto = ""; $("viewer-message").textContent = t("사진을 표시하지 못했습니다. 새로고침하거나 원본을 확인하세요.", "The photo could not be displayed. Refresh or check the original.", "No se pudo mostrar la foto. Actualice o revise el original."); controls(); } });
            } catch (e) { $("viewer-message").textContent = t("이 기기에서 360도 화면을 열지 못했습니다.","The 360° view could not open on this device.","No se pudo abrir la vista 360° en este dispositivo."); }
        }
        function renderSegment() {
            const s = segment(); $("history-list").replaceChildren(); $("reviewed").checked = false; $("note").value = ""; syncPhotoDate();
            $("status").value = s && !s.needsReview ? s.status : "unknown";
            $("segment-meta").textContent = !s ? t("도면의 배관을 누르거나 목록에서 선택하세요.","Click a pipe on the drawing or select it above.","Pulse una tubería en el plano o selecciónela arriba.") : s.needsReview ? t("도면 형상이 변경되었습니다. 이전 확인은 현재 위치에 적용하지 않습니다. 새 표시를 등록하세요.","Geometry changed. Previous observations do not apply here. Register a new mark.","Cambió la geometría. Registre una nueva marca; la observación anterior no se aplica.") : s.observedOn ? labels[s.status] + " · " + t("확인일 ","Observed ","Observado ") + s.observedOn + " · " + (s.confirmedBy?.name || s.confirmedBy || "") + (s.confirmedAt ? " · " + t("저장 ","Recorded ","Registrado ") + new Date(s.confirmedAt).toLocaleString() : "") : t("아직 확인 기록이 없습니다.","No observation recorded yet.","Todavía no hay observaciones.");
            controls();
        }
        function controls() {
            const can = writable() && !working, p = point(), s = segment();
            $("register").disabled = !can || !$("mark").value;
            $("upload").disabled = !can || !p || !p.present || p.needsReview;
            $("observation").disabled = !can || !s || !s.present || s.needsReview;
            $("save").disabled = !can || !s || !$("reviewed").checked || ($("status").value !== "unknown" && (loadedPhoto !== photo()?.id || !point()?.present || point()?.needsReview));
            $("history").disabled = working || !s;
            $("refresh").disabled = working;
            for (const id of ["point","photo","segment","mark","title","file","captured","zone","click"]) $(id).disabled = working;
            $("close").disabled = working;
            trigger.disabled = working || !api.state().record || api.state().busy || api.state().pending;
        }
        function selectOnDrawing(row) { if (!row?.present) return; mode.checked = true; api.select([row.markupId]); const m = api.state().doc.markups.find(m => m.id === row.markupId); if (m && m.kind !== "pin") api.focus(window.CADMarkup.bounds(m)); api.render(); }
        $("point").onchange = () => { selectOnDrawing(point()); renderPhotos(); };
        $("photo").onchange = () => { $("reviewed").checked = false; syncPhotoDate(); renderViewer(); controls(); };
        $("segment").onchange = () => { selectOnDrawing(segment()); showSegmentEvidence(); renderSegment(); };
        function showSegmentEvidence() { const s = segment(), p = context?.captures.find(c => c.id === s?.captureId); if (p) { $("point").value = p.pointId; renderPhotos(p.id); } }
        $("mark").onchange = () => { const m = api.state().doc?.markups.find(m => m.id === $("mark").value); if (m) api.select([m.id]); controls(); };
        mode.onchange = () => api.render();
        form.oninput = e => { if (e.target !== reviewed) reviewed.checked = false; controls(); };
        async function register() { await run(async () => {
            assertWrite(); const m = api.state().doc.markups.find(m => m.id === $("mark").value);
            if (!m || !$("title").value.trim()) throw Error(t("표시와 이름을 선택하세요.","Choose a mark and name.","Elija marca y nombre."));
            const type = m.kind === "pin" ? "points" : "segments", k = identity();
            const row = await api.request(endpoint() + "/" + type, { method:"POST", body:JSON.stringify({ id:crypto.randomUUID(), revision:api.state().record.revision, markupId:m.id, title:$("title").value.trim() }) });
            if (k !== identity()) return; await load(); $(type === "points" ? "point" : "segment").value = row.id; type === "points" ? renderPhotos() : renderSegment(); message(t("등록했습니다.","Registered.","Registrado."));
        }); }
        async function uploadPhoto() { await run(async () => {
            assertWrite(); if (!point() || !file.files[0] || !$("captured").value || !$("zone").value.trim()) throw Error(t("촬영 지점·파일·촬영일·시간대를 확인하세요.","Check the point, file, date and time zone.","Revise punto, archivo, fecha y zona horaria."));
            const body = new FormData(), k = identity();
            Object.entries({ id:crypto.randomUUID(), revision:api.state().record.revision, pointId:point().id, capturedAt:$("captured").value, timeZone:$("zone").value.trim() }).forEach(([n,v]) => body.append(n,v)); body.append("file",file.files[0]);
            const result = await api.request(endpoint() + "/photos", { method:"POST",body });
            if (k !== identity()) return; await load(); renderPhotos(result.id); file.value = ""; message(t("360도 사진을 저장했습니다.","360° photo saved.","Foto 360° guardada."));
        }); }
        async function saveObservation() { await run(async () => {
            assertWrite(); const s = segment(), p = photo(), k = identity();
            if (!s || !reviewed.checked || !$("note").value.trim() || !$("observed").value) throw Error(t("확인일·내용을 입력하고 확인란에 체크하세요.","Enter the observation date and note, then confirm.","Introduzca fecha y nota, y confirme."));
            const state = $("status").value;
            if (state !== "unknown" && (!viewer || loadedPhoto !== p?.id || !point()?.present || point()?.needsReview)) throw Error(t("사진이 열린 뒤 배관을 확인하세요.","Wait for the photo and inspect the pipe.","Espere a la foto y revise la tubería."));
            const yaw = viewer && loadedPhoto === p?.id ? ((viewer.getYaw()+180)%360+360)%360-180 : null;
            await api.request(endpoint() + "/segments/" + s.id, { method:"PUT",body:JSON.stringify({ requestKey:crypto.randomUUID(), revision:api.state().record.revision, version:s.version, status:state, captureId:loadedPhoto === p?.id ? p.id : null, yaw, pitch:yaw === null ? null : viewer.getPitch(), note:$("note").value.trim(), observedOn:$("observed").value, reviewed:true }) });
            if (k !== identity()) return; await load(); message(t("확인 결과를 저장했습니다. 도면 색상을 갱신했습니다.","Observation saved; drawing colours updated.","Observación guardada; colores actualizados."));
        }); }
        async function history(before) { if (typeof before !== "number") before = null; await run(async () => {
            const s = segment(), k = identity(); if (!s) return;
            const result = await api.request(endpoint() + "/segments/" + s.id + "/history" + (before ? "?beforeVersion=" + before : ""));
            if (k !== identity() || segment()?.id !== s.id) return;
            if (!before) $("history-list").replaceChildren();
            $("history-more")?.remove();
            for (const entry of result.items) { const row = el("article"); row.append(el("strong", labels[entry.status] + " · " + entry.observedOn + " · v" + entry.version), el("p", entry.note)); const p = context.captures.find(p => p.id === entry.captureId); if (p) row.append(button(p.capturedLocal.replace("T"," ") + " · " + p.timeZone, () => { $("point").value=p.pointId; renderPhotos(p.id); viewer?.lookAt(entry.pitch || 0,entry.yaw || 0,undefined,false); })); $("history-list").append(row); }
            if (result.nextBeforeVersion) $("history-list").append(button(t("이전 기록 더 보기", "More history", "Más historial"), () => history(result.nextBeforeVersion), "history-more"));
            if (!before && !result.items.length) $("history-list").append(el("p",t("확인 이력이 없습니다.","No observations yet.","Sin observaciones.")));
        }); }
        function pick(row, type) {
            if (type === "point") { $("point").value = row.id; renderPhotos(); }
            else { $("segment").value = row.id; showSegmentEvidence(); renderSegment(); }
            api.select([row.markupId]); api.render();
            requestAnimationFrame(() => $("photo-meta").scrollIntoView({ block: "start", behavior: "smooth" }));
        }
        api.canvas.parentElement.addEventListener("pointerdown", event => {
            if (event.target !== api.canvas || !enabled || !mode.checked || !fresh() || working || api.state().dirty || api.state().busy || api.state().pending || event.button !== 0 || event.shiftKey || event.ctrlKey) return;
            const r = api.canvas.getBoundingClientRect(), p = {x:event.clientX-r.left,y:event.clientY-r.top};
            const marks = api.state().doc.markups || [];
            const pointRow = context.points.find(row => { const m = marks.find(m=>m.id===row.markupId); return row.present && m && Math.hypot(api.screen(m.points[0]).x-p.x,api.screen(m.points[0]).y-p.y)<18; });
            const pipeRow = !pointRow && context.segments.find(row=> { const m=marks.find(m=>m.id===row.markupId); return row.present && m && m.points.slice(1).some((b,i)=>window.CADMarkup.segmentDistance(p,api.screen(m.points[i]),api.screen(b))<9); });
            if (!pointRow && !pipeRow) return;
            event.preventDefault(); event.stopImmediatePropagation(); pick(pointRow || pipeRow,pointRow ? "point":"segment");
        },true);
        function refresh() {
            trigger.disabled = working || !api.state().record || api.state().busy || api.state().pending;
            if (!enabled) return;
            if (key && key !== identity()) { context=null; key=""; ++sequence; destroyViewer(); $("point").replaceChildren(); $("photo").replaceChildren(); $("segment").replaceChildren(); $("history-list").replaceChildren(); message(t("도면 개정이 바뀌었습니다. 새로고침하세요.","Drawing revision changed. Refresh to continue.","Cambió la revisión. Actualice para continuar.")); }
            const signature = identity()+":"+api.state().version+":"+api.selected().map(m=>m.id).join()+":"+contextVersion;
            if (signature !== selectionKey) { selectionKey=signature; refreshMarks(); const selected=api.selected(); if(selected.length===1 && ["pin","route","pen"].includes(selected[0].kind)) $("mark").value=selected[0].id; }
            controls();
        }
        function renderOverlay(ctx, screen) {
            if (!enabled || !fresh()) return;
            const marks=api.state().doc.markups || [];
            ctx.save(); ctx.font="12px system-ui"; ctx.lineJoin="round"; ctx.lineCap="round";
            const label=(p,value,color)=>{ctx.fillStyle="#102033";ctx.fillRect(p.x-3,p.y-21,ctx.measureText(value).width+10,18);ctx.fillStyle=color;ctx.fillText(value,p.x+2,p.y-8);};
            for(const s of context.segments){ const m=marks.find(m=>m.id===s.markupId);if(!s.present || !m)continue;const state=api.state().dirty||s.needsReview?"unknown":s.status;ctx.strokeStyle=colors[state];ctx.lineWidth=6;ctx.setLineDash(state==="unknown"?[7,5]:[]);ctx.beginPath();m.points.forEach((p,i)=>{const q=screen(p);i?ctx.lineTo(q.x,q.y):ctx.moveTo(q.x,q.y);});ctx.stroke();label(screen(m.points[0]),s.title+" · "+labels[state],colors[state]); }
            ctx.setLineDash([]);
            for(const p of context.points){ const m=marks.find(m=>m.id===p.markupId);if(!p.present||!m)continue;const q=screen(m.points[0]);ctx.beginPath();ctx.arc(q.x,q.y,12,0,2*Math.PI);ctx.fillStyle=p.needsReview?colors.unknown:"#0891b2";ctx.fill();ctx.strokeStyle="#e0f2fe";ctx.lineWidth=2;ctx.stroke();ctx.fillStyle="#fff";ctx.fillText("360",q.x-10,q.y+4);label({x:q.x+18,y:q.y+8},p.title,"#67e8f9"); }
            ctx.restore();
        }
        return { refresh, renderOverlay };
    };
})();
