// Ambiente Seguro — Simulador (MVP)
// Fluxo: preencher sensores -> "Enviar dados" -> validação + RAG + geração do
// boletim automaticamente -> revisar e Aceitar/Recusar. Sem cenários, MQTT ou
// envio periódico: apenas edição manual e um único botão de envio.
document.addEventListener('DOMContentLoaded', async () => {
    // Inputs dos 7 tipos de sensores
    const inputRainRate = document.getElementById('input-rain-rate');
    const inputTemperature = document.getElementById('input-temperature');
    const inputHumidity = document.getElementById('input-humidity');
    const checkOmitAirQuality = document.getElementById('check-omit-air-quality');
    const inputPm10 = document.getElementById('input-pm10');
    const inputPm25 = document.getElementById('input-pm25');
    const inputO3 = document.getElementById('input-o3');
    const inputCo = document.getElementById('input-co');
    const inputNo2 = document.getElementById('input-no2');
    const inputSo2 = document.getElementById('input-so2');
    const inputPts = document.getElementById('input-pts');
    const inputRingelmann = document.getElementById('input-ringelmann');
    const inputLevelCm = document.getElementById('input-level-cm');
    const inputVwcPct = document.getElementById('input-vwc-pct');
    const inputWindSpeed = document.getElementById('input-wind-speed');
    const inputWindDir = document.getElementById('input-wind-dir');
    const inputWindGust = document.getElementById('input-wind-gust');

    const btnSendRest = document.getElementById('btn-send-rest');

    // Fluxo de análise
    const analysisMessage = document.getElementById('analysis-message');
    const draftSection = document.getElementById('draft-section');
    const draftStatus = document.getElementById('draft-status');
    const draftTitle = document.getElementById('draft-title');
    const draftBody = document.getElementById('draft-body');
    const draftCitations = document.getElementById('draft-citations');
    const btnAcceptDraft = document.getElementById('btn-accept-draft');
    const btnDeclineDraft = document.getElementById('btn-decline-draft');
    const draftResult = document.getElementById('draft-result');
    const linkAfterAccept = document.getElementById('link-after-accept');

    // Cabeçalho / aviso inicial
    const usernameDisplay = document.getElementById('username-display');
    const btnLogout = document.getElementById('btn-logout');
    const btnNavToggle = document.getElementById('btn-nav-toggle');
    const mainNav = document.getElementById('main-nav');
    const modalNotice = document.getElementById('modal-notice');
    const btnNoticeOk = document.getElementById('btn-notice-ok');

    const NOTICE_KEY = 'ambient_seguro_sim_notice_seen';
    const STEP_ORDER = ['validando', 'consultando', 'gerando'];

    let csrfToken = null;
    let lastAssessmentId = null;
    let currentDraft = null;

    function showNoticeIfNeeded() {
        let seen = false;
        try { seen = localStorage.getItem(NOTICE_KEY) === '1'; } catch { seen = false; }
        if (!seen && modalNotice) {
            modalNotice.classList.add('show');
        }
    }

    async function checkSession() {
        try {
            const res = await fetch('/api/v1/auth/me');
            if (!res.ok) {
                window.location.href = '/login.html';
                return false;
            }
            const data = await res.json();
            // Simulador disponível a todos os usuários autenticados.
            if (!data.authenticated || !data.user) {
                window.location.href = '/index.html';
                return false;
            }
            csrfToken = data.user.csrf_token || null;
            if (usernameDisplay) {
                usernameDisplay.textContent = data.user.username || data.user.email || 'Usuário';
            }
            return true;
        } catch {
            window.location.href = '/login.html';
            return false;
        }
    }

    function generateUuidV4() {
        if (typeof crypto !== 'undefined' && typeof crypto.randomUUID === 'function') {
            return crypto.randomUUID();
        }
        return 'xxxxxxxx-xxxx-4xxx-yxxx-xxxxxxxxxxxx'.replace(/[xy]/g, (c) => {
            const r = (Math.random() * 16) | 0;
            const v = c === 'x' ? r : (r & 0x3) | 0x8;
            return v.toString(16);
        });
    }

    function readCurrentFormValues() {
        const vals = {
            rain_rate_mm_h: parseFloat(inputRainRate.value),
            temperature_c: parseFloat(inputTemperature.value),
            relative_humidity_pct: parseFloat(inputHumidity.value),
            ringelmann_grade: parseInt(inputRingelmann.value, 10),
            level_cm: parseFloat(inputLevelCm.value),
            vwc_pct: parseFloat(inputVwcPct.value),
            wind_speed_m_s: parseFloat(inputWindSpeed.value),
            wind_direction_deg: parseFloat(inputWindDir.value),
            wind_gust_m_s: parseFloat(inputWindGust.value),
        };

        if (!checkOmitAirQuality.checked) {
            vals.pm10_ug_m3 = parseFloat(inputPm10.value);
            vals.pm25_ug_m3 = parseFloat(inputPm25.value);
            vals.o3_ug_m3 = parseFloat(inputO3.value);
            vals.co_ppm = parseFloat(inputCo.value);
            vals.no2_ug_m3 = parseFloat(inputNo2.value);
            vals.so2_ug_m3 = parseFloat(inputSo2.value);
            if (inputPts.value.trim() !== '' && Number.isFinite(parseFloat(inputPts.value))) {
                vals.pts_ug_m3 = parseFloat(inputPts.value);
            }
        }

        return vals;
    }

    function buildPayloads() {
        const s = readCurrentFormValues();
        const measuredAt = new Date().toISOString();
        const stationId = 'STATION-01';
        const runId = generateUuidV4();
        let seq = 0;

        const makeEnvelope = (sensorType, measurements) => {
            seq += 1;
            return {
                schema_version: '1.0',
                run_id: runId,
                measurement_id: generateUuidV4(),
                station_id: stationId,
                sensor_id: `SENSOR-${sensorType.toUpperCase()}-01`,
                sensor_type: sensorType,
                measured_at: measuredAt,
                sequence: seq,
                simulation: true,
                measurements,
            };
        };

        const payloads = [
            makeEnvelope('rain', { rain_rate_mm_h: s.rain_rate_mm_h }),
            makeEnvelope('temp_humidity', {
                temperature_c: s.temperature_c,
                relative_humidity_pct: s.relative_humidity_pct,
            }),
        ];

        if (s.pm10_ug_m3 !== undefined && Number.isFinite(s.pm10_ug_m3)) {
            const aqMeasurements = {
                pm10_ug_m3: s.pm10_ug_m3,
                pm25_ug_m3: s.pm25_ug_m3,
                o3_ug_m3: s.o3_ug_m3,
                co_ppm: s.co_ppm,
                no2_ug_m3: s.no2_ug_m3,
                so2_ug_m3: s.so2_ug_m3,
            };
            if (s.pts_ug_m3 !== undefined && Number.isFinite(s.pts_ug_m3)) {
                aqMeasurements.pts_ug_m3 = s.pts_ug_m3;
            }
            payloads.push(makeEnvelope('air_quality', aqMeasurements));
        }

        payloads.push(
            makeEnvelope('smoke', { ringelmann_grade: s.ringelmann_grade }),
            makeEnvelope('river_level', { level_cm: s.level_cm }),
            makeEnvelope('soil_moisture', { vwc_pct: s.vwc_pct }),
            makeEnvelope('wind', {
                wind_speed_m_s: s.wind_speed_m_s,
                wind_direction_deg: s.wind_direction_deg,
                wind_gust_m_s: s.wind_gust_m_s,
            })
        );

        return payloads;
    }

    /* ---- Estados da análise (linguagem simples, sem termos técnicos) ---- */

    function setStep(step) {
        const targetIdx = STEP_ORDER.indexOf(step);
        document.querySelectorAll('.analysis-step').forEach(el => {
            const myIdx = STEP_ORDER.indexOf(el.dataset.step);
            el.classList.toggle('active', el.dataset.step === step);
            el.classList.toggle('done', targetIdx > -1 && myIdx > -1 && myIdx < targetIdx);
        });
    }

    /** Marca todos os passos como concluídos (resultado pronto). */
    function finishSteps() {
        document.querySelectorAll('.analysis-step').forEach(el => {
            el.classList.remove('active');
            el.classList.add('done');
        });
    }

    /** Cede um quadro ao navegador para que o estado atual seja pintado na tela. */
    function nextFrame() {
        return new Promise(resolve => {
            if (typeof requestAnimationFrame === 'function') {
                requestAnimationFrame(() => requestAnimationFrame(resolve));
            } else {
                setTimeout(resolve, 0);
            }
        });
    }

    function setAnalysisMessage(message) {
        if (analysisMessage) analysisMessage.textContent = message;
    }

    function setDraftStatus(message, type = 'info') {
        if (!draftStatus) return;
        draftStatus.textContent = message;
        draftStatus.className = 'draft-status' + (type === 'error' ? ' is-error' : (type === 'info' ? ' is-info' : ''));
    }

    function showDraftResult(message, type = 'success') {
        if (!draftResult) return;
        draftResult.textContent = message;
        draftResult.className = 'draft-result show ' + (type === 'success' ? 'is-success' : 'is-error');
    }

    function renderCitations(citations) {
        draftCitations.replaceChildren();
        if (!citations || citations.length === 0) {
            const warn = document.createElement('div');
            warn.className = 'draft-status is-error';
            warn.textContent = 'Sem suporte documental aprovado encontrado para esta execução. Não há fundamentação documental nem recomendações operacionais; o texto acima é um resumo factual dos dados simulados.';
            draftCitations.appendChild(warn);
            return;
        }
        const label = document.createElement('div');
        label.style.fontWeight = '700';
        label.style.marginBottom = '6px';
        label.textContent = `Fontes documentais consultadas (${citations.length}):`;
        draftCitations.appendChild(label);

        const ul = document.createElement('ul');
        citations.forEach((c) => {
            const li = document.createElement('li');
            const title = c.title || c.citation || 'Fonte documental';
            const issuer = c.issuer ? ` — ${c.issuer}` : '';
            const page = c.printed_page ? `, p. ${c.printed_page}` : '';
            const section = c.section ? ` (${c.section})` : '';
            li.textContent = `${title}${issuer}${section}${page}`;
            ul.appendChild(li);
        });
        draftCitations.appendChild(ul);
    }

    /**
     * Origem da geração em linguagem simples. Só afirma "com IA" quando a
     * chamada real ao provedor foi concluída com sucesso (source === 'ai') e
     * só afirma apoio documental quando há fontes aprovadas recuperadas.
     */
    function originMessage(bulletin) {
        const citations = Array.isArray(bulletin.citations) ? bulletin.citations : [];
        const aiPart = bulletin.source === 'ai'
            ? 'Boletim gerado com apoio de IA.'
            : 'Geração com IA indisponível; resumo automático dos dados.';
        const ragPart = citations.length
            ? 'Com apoio documental aprovado.'
            : 'Sem suporte documental aprovado.';
        return `${aiPart} ${ragPart} Revise antes de aceitar.`;
    }

    /* ---- Fluxo principal ---- */

    async function sendData() {
        btnSendRest.disabled = true;
        btnSendRest.textContent = 'Enviando...';
        draftSection.style.display = 'none';
        if (linkAfterAccept) linkAfterAccept.style.display = 'none';
        currentDraft = null;
        lastAssessmentId = null;

        setStep('validando');
        setAnalysisMessage('Validando dados...');

        const payloads = buildPayloads();
        const runId = payloads[0]?.run_id || generateUuidV4();

        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;

        try {
            const res = await fetch('/api/v1/simulator/send', {
                method: 'POST',
                headers,
                body: JSON.stringify({ run_id: runId, envelopes: payloads }),
            });
            const data = await res.json();

            if (!res.ok) {
                setStep(null);
                setAnalysisMessage(`Não foi possível enviar os dados: ${data.message || res.statusText}`);
                return;
            }

            lastAssessmentId = data.assessment?.id ?? null;
            if (!lastAssessmentId) {
                setStep(null);
                setAnalysisMessage('Não foi possível validar os dados enviados. Ajuste os valores e tente novamente.');
                return;
            }

            // Geração automática (RAG + IA) logo após o envio — sem botão extra.
            await generateDraft();
        } catch (err) {
            setStep(null);
            setAnalysisMessage(`Falha de rede ao enviar os dados: ${err.message}`);
        } finally {
            btnSendRest.disabled = false;
            btnSendRest.textContent = 'Enviar dados';
        }
    }

    async function generateDraft() {
        setStep('consultando');
        setAnalysisMessage('Consultando materiais...');
        draftSection.style.display = 'block';
        draftTitle.textContent = '';
        draftBody.textContent = '';
        draftCitations.replaceChildren();
        draftResult.className = 'draft-result';
        btnAcceptDraft.disabled = true;
        btnDeclineDraft.disabled = true;
        setDraftStatus('Analisando as informações enviadas...', 'info');

        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;

        try {
            // A mesma chamada cobre a recuperação documental e a geração do boletim.
            // Sinalizamos a geração logo em seguida, cedendo um quadro à interface.
            await nextFrame();
            setStep('gerando');
            setAnalysisMessage('Gerando boletim...');

            const res = await fetch('/api/v1/bulletins/generate', {
                method: 'POST',
                headers,
                body: JSON.stringify({ assessment_id: lastAssessmentId }),
            });
            const data = await res.json();

            if (res.ok && data.bulletin) {
                currentDraft = data.bulletin;
                draftTitle.textContent = data.bulletin.title || 'Boletim';
                draftBody.textContent = data.bulletin.content || '';
                renderCitations(data.bulletin.citations);
                setDraftStatus(originMessage(data.bulletin), 'info');
                btnAcceptDraft.disabled = false;
                btnDeclineDraft.disabled = false;
                finishSteps();
                setAnalysisMessage('Boletim pronto para revisão. Aceite para exibir o alerta ou recuse para descartar os dados.');
            } else {
                currentDraft = null;
                setStep(null);
                setAnalysisMessage('A análise não pôde ser concluída. Tente enviar os dados novamente.');
                setDraftStatus(`Não foi possível gerar o boletim: ${data.message || res.statusText}`, 'error');
            }
        } catch (err) {
            setStep(null);
            setAnalysisMessage(`Erro na análise: ${err.message}`);
            setDraftStatus(`Erro na análise: ${err.message}`, 'error');
        }
    }

    async function acceptDraft() {
        if (!currentDraft) return;
        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
        btnAcceptDraft.disabled = true;
        btnDeclineDraft.disabled = true;
        try {
            const res = await fetch('/api/v1/bulletins/accept', {
                method: 'POST',
                headers,
                body: JSON.stringify({ bulletin_id: currentDraft.id, expected_version: currentDraft.version || 1 }),
            });
            const data = await res.json();
            if (res.ok) {
                showDraftResult('Boletim aceito. O alerta ficou disponível apenas na sua conta, na aba Alertas, por 24 horas.', 'success');
                if (linkAfterAccept) linkAfterAccept.style.display = 'inline-block';
            } else {
                showDraftResult(`Não foi possível aceitar: ${data.message || res.statusText}`, 'error');
                btnAcceptDraft.disabled = false;
                btnDeclineDraft.disabled = false;
            }
        } catch (err) {
            showDraftResult(`Erro ao aceitar: ${err.message}`, 'error');
            btnAcceptDraft.disabled = false;
            btnDeclineDraft.disabled = false;
        }
    }

    async function declineDraft() {
        if (!currentDraft) return;
        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
        btnAcceptDraft.disabled = true;
        btnDeclineDraft.disabled = true;
        try {
            const res = await fetch('/api/v1/bulletins/decline', {
                method: 'POST',
                headers,
                body: JSON.stringify({ bulletin_id: currentDraft.id }),
            });
            const data = await res.json();
            if (res.ok) {
                showDraftResult('Boletim recusado. O boletim e os dados desta execução foram descartados.', 'success');
                currentDraft = null;
                lastAssessmentId = null;
                setStep(null);
                setAnalysisMessage('Boletim recusado e dados descartados. Envie novos dados quando quiser.');
                btnAcceptDraft.disabled = true;
                btnDeclineDraft.disabled = true;
            } else {
                showDraftResult(`Não foi possível recusar: ${data.message || res.statusText}`, 'error');
                btnAcceptDraft.disabled = false;
                btnDeclineDraft.disabled = false;
            }
        } catch (err) {
            showDraftResult(`Erro ao recusar: ${err.message}`, 'error');
            btnAcceptDraft.disabled = false;
            btnDeclineDraft.disabled = false;
        }
    }

    /* ---- Eventos ---- */

    btnSendRest.addEventListener('click', sendData);
    btnAcceptDraft.addEventListener('click', acceptDraft);
    btnDeclineDraft.addEventListener('click', declineDraft);

    if (btnNoticeOk) {
        btnNoticeOk.addEventListener('click', () => {
            try { localStorage.setItem(NOTICE_KEY, '1'); } catch { /* ignore */ }
            modalNotice.classList.remove('show');
        });
    }

    if (btnNavToggle && mainNav) {
        btnNavToggle.addEventListener('click', () => {
            const open = mainNav.classList.toggle('open');
            btnNavToggle.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
    }

    if (btnLogout) {
        btnLogout.addEventListener('click', async () => {
            const headers = { 'Content-Type': 'application/json' };
            if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
            try {
                await fetch('/api/v1/auth/logout', { method: 'POST', headers });
            } catch { /* ignore */ }
            window.location.href = '/login.html';
        });
    }

    showNoticeIfNeeded();
    await checkSession();
});
