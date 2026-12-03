/**
 * Ambiente Seguro — SPA Controller (MVP)
 * Views: Painel · Boletins (revisão) · Alertas
 *
 * Regras:
 *  - Sem innerHTML com dados do servidor (usar createTextEl / createTextNode)
 *  - CSRF obrigatório em todos os POSTs/DELETEs
 *  - O Painel reflete apenas o último boletim aprovado (nunca rascunhos)
 *  - Alertas aprovados aparecem somente na aba "Alertas" (24h)
 *  - Sem labels técnicos na interface (estados humanizados)
 */
document.addEventListener('DOMContentLoaded', () => {
    /* =====================================================================
     * ESTADO GLOBAL
     * ================================================================== */
    let currentUser        = null;
    let csrfToken          = null;
    let currentView        = 'painel';
    let selectedBulletinId = null;

    /* =====================================================================
     * HELPERS DE DOM SEGUROS (sem innerHTML com dados externos)
     * ================================================================== */

    function createTextEl(tag, text, className = '') {
        const el = document.createElement(tag);
        if (className) el.className = className;
        el.textContent = (text === null || text === undefined) ? '' : String(text);
        return el;
    }

    function displayBulletinTitle(title, fallback) {
        const cleanTitle = String(title || '').replace(/^\s*\[SIMULADO\]\s*/i, '').trim();
        return cleanTitle || fallback;
    }

    function clear(node) {
        if (node) node.replaceChildren();
    }

    /* =====================================================================
     * ESTADOS E VARIÁVEIS (nomes amigáveis, sem termos técnicos)
     * ================================================================== */

    // Mapeamento dos 8 nomes amigáveis → campo de valor na dimensão do RiskEngine.
    // Nenhum nome técnico de variável, ID ou tabela é exibido ao usuário.
    // `classified`: indica se a variável possui regra de classificação aprovada.
    // As sem regra (temperatura/umidade do ar) mostram apenas o valor, sem estado.
    const VARIABLE_DEFS = [
        { key: 'rain',          label: 'Chuva',           field: 'rate_mm_h',        unit: 'mm/h',       decimals: 1, classified: true },
        { key: 'temp_humidity', label: 'Temperatura',     field: 'temperature_c',    unit: '°C',         decimals: 1, classified: false },
        { key: 'temp_humidity', label: 'Umidade do ar',   field: 'rh_pct',           unit: '%',          decimals: 0, classified: false },
        { key: 'air_quality',   label: 'Qualidade do ar', field: 'index',            unit: 'índice',     decimals: 0, classified: true },
        { key: 'smoke',         label: 'Fumaça',          field: 'ringelmann_grade', unit: 'escala 0–5', decimals: 0, classified: true },
        { key: 'river',         label: 'Nível do rio',    field: 'level_cm',         unit: 'cm',         decimals: 0, classified: true },
        { key: 'soil',          label: 'Umidade do solo', field: 'vwc_pct',          unit: '%',          decimals: 0, classified: true },
        { key: 'wind',          label: 'Vento',           field: 'avg_m_s',          unit: 'm/s',        decimals: 1, classified: true },
    ];

    /**
     * Converte o estado discreto do sistema em rótulo, tom de cor e ícone.
     *  - Normal                → verde  (ok)
     *  - Observação / Atenção  → âmbar  (warn)
     *  - Alerta / Crítico      → vermelho (crit)
     *  - Desconhecido/incompleto/sem leitura → cinza neutro (muted) — nunca verde.
     * O texto acompanha sempre a cor (nunca comunica o estado apenas por cor).
     */
    function stateMeta(state) {
        switch (state) {
            case 'NORMAL':      return { label: 'Normal',   tone: 'ok',    icon: '✓' };
            case 'OBSERVATION': return { label: 'Observação', tone: 'warn', icon: '!' };
            case 'ATTENTION':   return { label: 'Atenção',  tone: 'warn',  icon: '!' };
            case 'ALERT':       return { label: 'Alerta',   tone: 'crit',  icon: '⚠' };
            case 'CRITICAL':    return { label: 'Crítico',  tone: 'crit',  icon: '⚠' };
            default:            return { label: 'Sem dados suficientes', tone: 'muted', icon: '–' };
        }
    }

    function formatNumber(value, decimals) {
        const n = Number(value);
        if (!isFinite(n)) return String(value);
        return n.toLocaleString('pt-BR', {
            minimumFractionDigits: decimals,
            maximumFractionDigits: decimals
        });
    }

    /** Extrai as dimensões do alerta (aceita objeto decodificado ou JSON em string). */
    function parseDetails(b) {
        if (b && b.details && typeof b.details === 'object') return b.details;
        if (b && typeof b.details_json === 'string' && b.details_json) {
            try { return JSON.parse(b.details_json); } catch (e) { return null; }
        }
        return null;
    }

    /** Cria o indicador de gravidade/estado com cor + ícone + texto. */
    function buildStateIndicator(state, prefix) {
        const meta = stateMeta(state);
        const el = document.createElement('span');
        el.className = `severity-indicator tone-${meta.tone}`;
        const icon = createTextEl('span', meta.icon, 'severity-icon');
        icon.setAttribute('aria-hidden', 'true');
        el.appendChild(icon);
        el.appendChild(createTextEl('span', prefix ? `${prefix}: ${meta.label}` : meta.label, 'severity-text'));
        return el;
    }

    /* =====================================================================
     * HTTP HELPERS
     * ================================================================== */

    async function postJson(url, payload = {}) {
        const headers = { 'Content-Type': 'application/json' };
        if (csrfToken) headers['X-CSRF-Token'] = csrfToken;
        return fetch(url, {
            method : 'POST',
            headers,
            body   : JSON.stringify(payload)
        });
    }

    /* =====================================================================
     * AUTENTICAÇÃO E RBAC
     * ================================================================== */

    async function checkAuth() {
        try {
            const res = await fetch('/api/v1/auth/me');
            if (res.status === 401) { redirect('/login.html'); return false; }
            const data = await res.json();
            if (data.authenticated && data.user) {
                currentUser = data.user;
                csrfToken   = data.user.csrf_token || null;
                document.getElementById('username-display').textContent = currentUser.username;
                document.getElementById('user-role-badge').textContent =
                    currentUser.role === 'responsible' ? 'Responsável' : 'Visualizador';
                document.getElementById('btn-logout').style.display = 'inline-block';
                // Simulador acessível a qualquer usuário autenticado.
                const linkSim = document.getElementById('link-simulator');
                if (linkSim) linkSim.style.display = 'inline-block';
                return true;
            }
            redirect('/login.html');
            return false;
        } catch (e) {
            console.error('Falha ao verificar autenticação:', e);
            redirect('/login.html');
            return false;
        }
    }

    function redirect(url) {
        window.location.href = url;
    }

    /* =====================================================================
     * NAVEGAÇÃO SPA (Painel · Boletins · Alertas)
     * ================================================================== */

    function activateView(viewName) {
        currentView = viewName;

        document.querySelectorAll('.nav-tab[data-view]').forEach(btn => {
            btn.classList.toggle('active', btn.dataset.view === viewName);
        });
        document.querySelectorAll('.view-section').forEach(sec => {
            sec.classList.toggle('active', sec.id === `view-${viewName}`);
        });

        // Fechar menu mobile se aberto
        const nav = document.getElementById('main-nav');
        if (nav) nav.classList.remove('open');
        const toggle = document.getElementById('btn-nav-toggle');
        if (toggle) toggle.setAttribute('aria-expanded', 'false');

        if (viewName === 'painel')        loadPanel();
        else if (viewName === 'boletins') loadBoletins();
        else if (viewName === 'alertas')  loadAlerts();
    }

    /* =====================================================================
     * VIEW: PAINEL — resumo do último boletim aprovado do usuário
     *
     * O resumo é derivado SOMENTE da execução vinculada ao boletim APROVADO
     * pertencente ao usuário autenticado. Rascunhos e boletins recusados nunca
     * aparecem aqui; o alerta completo continua apenas na aba "Alertas".
     * ================================================================== */

    async function loadPanel() {
        // Dois conjuntos SEPARADOS:
        //  1. resumo do último boletim aprovado do usuário (dados simulados);
        //  2. previsão meteorológica REAL de Matão-SP (fonte externa verificável).
        // Nunca misturamos um no outro nem usamos o simulador como previsão.
        await Promise.all([fetchLastApproved(), fetchWeather()]);
    }

    async function fetchLastApproved() {
        try {
            const res = await fetch('/api/v1/dashboard/approved-summary');
            if (res.status === 401) { redirect('/login.html'); return; }
            if (!res.ok) { renderLastApproved(null); return; }
            const data = await res.json();
            renderLastApproved(data);
        } catch (e) {
            console.error('Erro ao buscar o resumo do último boletim aprovado:', e);
        }
    }

    function renderLastApproved(data) {
        const card    = document.getElementById('last-approved-card');
        const badge   = document.getElementById('last-approved-badge');
        const title   = document.getElementById('last-approved-title');
        const subinfo = document.getElementById('last-approved-subinfo');
        const summary = document.getElementById('last-approved-summary');
        const when    = document.getElementById('last-approved-when');
        const expires = document.getElementById('last-approved-expires');

        clear(summary);
        if (card) card.removeAttribute('data-tone');

        if (!data || !data.has_approved) {
            badge.textContent = 'Nenhum';
            badge.className = 'badge badge-muted';
            title.textContent = 'Nenhum boletim aprovado ainda';
            subinfo.textContent = 'Aprove um boletim na aba Boletins para que o resumo apareça aqui.';
            when.textContent = '--';
            expires.textContent = '--';
            return;
        }

        const overall = stateMeta(data.overall_state || 'INDETERMINATE');
        if (card) card.setAttribute('data-tone', overall.tone);

        // "Aprovado" é um status de fluxo — neutro, nunca herda a cor da gravidade.
        badge.textContent = 'Aprovado';
        badge.className = 'badge badge-neutral';
        title.textContent = data.title || 'Boletim aprovado';
        subinfo.textContent = 'Resumo das informações aprovadas. O alerta completo está na aba Alertas.';

        // Gravidade geral do boletim aprovado (cor aplicada ao indicador de gravidade).
        const sevRow = document.createElement('div');
        sevRow.className = 'panel-severity-row';
        sevRow.appendChild(buildStateIndicator(data.overall_state || 'INDETERMINATE', 'Gravidade'));
        summary.appendChild(sevRow);

        // Resumo das leituras aprovadas: cards com nomes amigáveis, um por variável,
        // com valor, unidade e estado — sempre da EXECUÇÃO deste boletim aprovado.
        summary.appendChild(createTextEl('h3', 'Variáveis da execução aprovada', 'panel-subheading'));
        const cards = buildVariableCards(data.dimensions);
        if (cards) {
            summary.appendChild(cards);
        } else {
            summary.appendChild(createTextEl('p',
                'Os dados desta execução não possuem detalhamento por variável.', 'muted-note'));
        }

        // Origem honesta (IA só quando real; apoio documental só com fontes aprovadas).
        summary.appendChild(createTextEl('p', originSummary(data), 'muted-note'));

        when.textContent = data.approved_at
            ? new Date(data.approved_at.replace(' ', 'T')).toLocaleString('pt-BR')
            : '--';
        expires.textContent = data.expires_at
            ? `até ${new Date(data.expires_at.replace(' ', 'T')).toLocaleString('pt-BR')}`
            : '24h';
    }

    /* =====================================================================
     * VIEW: PAINEL — previsão meteorológica REAL (fonte externa)
     *
     * Este bloco é totalmente INDEPENDENTE dos dados simulados acima:
     *  - os valores vêm de uma API meteorológica no backend (nunca do simulador);
     *  - nada é calculado/inventado por IA ou RAG;
     *  - se a fonte falhar, informamos claramente em vez de exibir números.
     * ================================================================== */

    async function fetchWeather() {
        try {
            const res = await fetch('/api/v1/weather/current');
            if (res.status === 401) { redirect('/login.html'); return; }
            if (!res.ok) { renderWeather(null); return; }
            const data = await res.json();
            renderWeather(data);
        } catch (e) {
            console.error('Erro ao buscar a previsão do tempo real:', e);
            renderWeather(null);
        }
    }

    function renderWeather(data) {
        const badge      = document.getElementById('weather-status-badge');
        const wrap       = document.getElementById('weather-content');
        const unavailable = document.getElementById('weather-unavailable');
        const unavailMsg = document.getElementById('weather-unavailable-msg');

        clear(document.getElementById('weather-metrics'));
        clear(document.getElementById('weather-hourly-chart'));
        clear(document.getElementById('weather-daily'));
        clear(document.getElementById('weather-alerts'));
        clear(document.getElementById('weather-provenance'));
        document.getElementById('weather-hourly-note').textContent = '';

        if (!data || !data.available) {
            wrap.hidden = true;
            unavailable.hidden = false;
            badge.className = 'badge badge-muted';
            badge.textContent = 'Indisponível';
            unavailMsg.textContent = (data && data.message)
                ? data.message
                : 'A previsão do tempo real não está disponível no momento.';
            return;
        }

        unavailable.hidden = true;
        wrap.hidden = false;

        if (data.stale) {
            badge.className = 'badge badge-warn';
            badge.textContent = 'Desatualizado';
        } else {
            badge.className = 'badge badge-ok';
            badge.textContent = 'Atualizado';
        }

        document.getElementById('weather-source-badge').textContent =
            (data.source && data.source.name) || 'Fonte externa';

        const cur = data.current || {};
        document.getElementById('weather-temp').textContent =
            (cur.temperature_c === null || cur.temperature_c === undefined)
                ? '-- °C' : `${formatNumber(cur.temperature_c, 1)} °C`;
        document.getElementById('weather-condition').textContent = cur.condition || 'Condição não informada';
        document.getElementById('weather-now-icon').textContent = weatherIcon(cur.weather_code);

        const metrics = document.getElementById('weather-metrics');
        metrics.appendChild(buildWeatherMetric('Probabilidade de chuva',
            fmtWithUnit(cur.precipitation_probability_pct, '%', 0)));
        metrics.appendChild(buildWeatherMetric('Umidade do ar',
            fmtWithUnit(cur.humidity_pct, '%', 0)));
        metrics.appendChild(buildWeatherMetric('Vento',
            fmtWithUnit(cur.wind_speed_kmh, 'km/h', 1)));

        renderHourlyChart(data.hourly || []);
        renderDaily(data.daily || []);
        renderWeatherAlerts(data);
        renderWeatherProvenance(data, false);
    }

    function buildWeatherMetric(label, value) {
        const el = document.createElement('div');
        el.className = 'weather-metric';
        el.appendChild(createTextEl('span', label, 'weather-metric-label'));
        el.appendChild(createTextEl('span', value, 'weather-metric-value'));
        return el;
    }

    function fmtWithUnit(v, unit, decimals) {
        if (v === null || v === undefined || v === '') return 'Indisponível';
        const n = Number(v);
        if (!isFinite(n)) return 'Indisponível';
        return unit ? `${formatNumber(n, decimals)} ${unit}` : formatNumber(n, decimals);
    }

    function fmtDeg(v) {
        if (v === null || v === undefined || v === '') return '--';
        return `${formatNumber(v, 0)}°`;
    }

    function hourLabel(iso) {
        if (typeof iso !== 'string') return '';
        const m = iso.match(/T(\d{2})/);
        return m ? `${m[1]}h` : '';
    }

    function dayLabel(dateStr) {
        if (typeof dateStr !== 'string' || !dateStr) return '—';
        const d = new Date(`${dateStr}T12:00:00`);
        if (isNaN(d.getTime())) return dateStr;
        return d.toLocaleDateString('pt-BR', { weekday: 'short', day: '2-digit', month: '2-digit' });
    }

    function fmtObserved(iso) {
        if (typeof iso !== 'string' || !iso) return '—';
        return iso.replace('T', ' ');
    }

    function weatherIcon(code) {
        const c = Number(code);
        if (!isFinite(c)) return '–';
        if (c === 0) return '☀';
        if (c === 1 || c === 2) return '🌤';
        if (c === 3) return '☁';
        if (c === 45 || c === 48) return '🌫';
        if (c >= 51 && c <= 57) return '🌦';
        if (c >= 61 && c <= 67) return '🌧';
        if (c >= 71 && c <= 77) return '❄';
        if (c >= 80 && c <= 82) return '🌧';
        if (c === 85 || c === 86) return '🌨';
        if (c >= 95) return '⛈';
        return '–';
    }

    /** Gráfico (SVG) da previsão por hora: linha de temperatura + barras de chuva. */
    function renderHourlyChart(hours) {
        const host = document.getElementById('weather-hourly-chart');
        const note = document.getElementById('weather-hourly-note');

        if (!Array.isArray(hours) || !hours.length) {
            host.appendChild(createTextEl('p', 'Previsão por hora indisponível na fonte.', 'muted-note'));
            return;
        }

        const W = 480, H = 160, padL = 34, padR = 12, padT = 18, padB = 26;
        const temps = hours.map(h =>
            (h.temperature_c === null || h.temperature_c === undefined) ? null : Number(h.temperature_c));
        const valid = temps.filter(t => t !== null && isFinite(t));
        const min = valid.length ? Math.min(...valid) : 0;
        const max = valid.length ? Math.max(...valid) : 1;
        const span = (max - min) || 1;
        const n = hours.length;
        const x = i => padL + (W - padL - padR) * (n <= 1 ? 0.5 : i / (n - 1));
        const y = t => padT + (H - padT - padB) * (1 - ((t - min) / span));

        const ns = 'http://www.w3.org/2000/svg';
        const svg = document.createElementNS(ns, 'svg');
        svg.setAttribute('viewBox', `0 0 ${W} ${H}`);
        svg.setAttribute('class', 'weather-svg');
        svg.setAttribute('role', 'img');
        svg.setAttribute('aria-label',
            `Gráfico da temperatura prevista para as próximas ${n} horas, entre `
            + `${formatNumber(min, 0)} e ${formatNumber(max, 0)} graus Celsius, `
            + `com a probabilidade de chuva de 0 a 100 por cento.`);

        const bandW = (W - padL - padR) / n;

        hours.forEach((h, i) => {
            const p = Number(h.precipitation_probability_pct);
            if (!isFinite(p)) return;
            const bh = (H - padT - padB) * (Math.max(0, Math.min(100, p)) / 100);
            const rect = document.createElementNS(ns, 'rect');
            rect.setAttribute('x', String(x(i) - bandW * 0.28));
            rect.setAttribute('y', String(H - padB - bh));
            rect.setAttribute('width', String(Math.max(3, bandW * 0.56)));
            rect.setAttribute('height', String(bh));
            rect.setAttribute('rx', '2');
            rect.setAttribute('class', 'weather-bar');
            svg.appendChild(rect);
        });

        let d = '';
        let started = false;
        temps.forEach((t, i) => {
            if (t === null || !isFinite(t)) { started = false; return; }
            d += (started ? ' L ' : ' M ') + x(i).toFixed(1) + ' ' + y(t).toFixed(1);
            started = true;
        });
        if (d) {
            const path = document.createElementNS(ns, 'path');
            path.setAttribute('d', d.trim());
            path.setAttribute('class', 'weather-line');
            path.setAttribute('fill', 'none');
            svg.appendChild(path);

            temps.forEach((t, i) => {
                if (t === null || !isFinite(t)) return;
                const dot = document.createElementNS(ns, 'circle');
                dot.setAttribute('cx', x(i).toFixed(1));
                dot.setAttribute('cy', y(t).toFixed(1));
                dot.setAttribute('r', '2');
                dot.setAttribute('class', 'weather-dot');
                svg.appendChild(dot);
            });
        }

        hours.forEach((h, i) => {
            if (i % 6 !== 0 && i !== hours.length - 1) return;
            const label = document.createElementNS(ns, 'text');
            label.setAttribute('x', String(x(i)));
            label.setAttribute('y', String(H - 8));
            label.setAttribute('text-anchor', 'middle');
            label.setAttribute('class', 'weather-axis-label');
            label.textContent = hourLabel(h.time);
            svg.appendChild(label);
        });

        host.appendChild(svg);
        note.textContent = 'Linha: temperatura (°C). Barras: probabilidade de chuva (%).';
    }

    function renderDaily(days) {
        const host = document.getElementById('weather-daily');
        if (!Array.isArray(days) || !days.length) {
            host.appendChild(createTextEl('p', 'Previsão diária indisponível na fonte.', 'muted-note'));
            return;
        }
        days.forEach((d, i) => {
            const cell = document.createElement('div');
            cell.className = 'weather-day';

            const icon = createTextEl('span', weatherIcon(d.weather_code), 'weather-day-icon');
            icon.setAttribute('aria-hidden', 'true');
            cell.appendChild(icon);

            cell.appendChild(createTextEl('span', i === 0 ? 'Hoje' : dayLabel(d.date), 'weather-day-name'));
            cell.appendChild(createTextEl('span', d.condition || 'Condição não informada', 'weather-day-cond'));

            const min = fmtDeg(d.temp_min_c);
            const max = fmtDeg(d.temp_max_c);
            cell.appendChild(createTextEl('span', `${min} / ${max}`, 'weather-day-range'));

            const prob = (d.precipitation_probability_pct === null || d.precipitation_probability_pct === undefined)
                ? 'Chuva: —'
                : `Chuva: ${formatNumber(d.precipitation_probability_pct, 0)}%`;
            cell.appendChild(createTextEl('span', prob, 'weather-day-prob'));

            host.appendChild(cell);
        });
    }

    function renderWeatherAlerts(data) {
        const host = document.getElementById('weather-alerts');
        const alerts = Array.isArray(data.alerts) ? data.alerts : [];
        if (!alerts.length) {
            host.appendChild(createTextEl('p',
                data.alerts_note || 'Nenhum aviso meteorológico oficial disponível pela fonte.', 'muted-note'));
            return;
        }
        alerts.forEach(a => {
            const el = document.createElement('div');
            el.className = 'weather-alert-item';
            el.appendChild(createTextEl('strong', a.event || a.title || 'Aviso meteorológico'));
            if (a.description) el.appendChild(createTextEl('p', a.description, 'muted-note'));
            el.appendChild(createTextEl('span',
                `Fonte: ${a.source || (data.source && data.source.name) || 'fonte externa'}`, 'weather-alert-source'));
            host.appendChild(el);
        });
    }

    function renderWeatherProvenance(data, unavailable) {
        const host = document.getElementById('weather-provenance');
        const src = data.source || {};
        const ts  = data.timestamps || {};
        const loc = data.location || {};

        const row = (label, value) => {
            const el = document.createElement('div');
            el.appendChild(createTextEl('span', label));
            el.appendChild(createTextEl('strong', value || '—'));
            host.appendChild(el);
        };

        row('Fonte', src.name || 'Fonte externa');
        row('Local', loc.name || 'Matão-SP');
        if (!unavailable) {
            row('Observação', fmtObserved(ts.observed_at));
            row('Emissão da previsão', ts.forecast_issued_at ? fmtObserved(ts.forecast_issued_at) : 'Não informado pela fonte');
            row('Última atualização', ts.last_updated_local || fmtObserved(ts.last_updated));
            row('Situação', data.stale ? 'Desatualizado — fonte indisponível' : 'Atualizado');
        }

        if (src.attribution) {
            const attr = document.createElement('div');
            attr.className = 'weather-attribution';
            attr.appendChild(createTextEl('span', src.attribution));
            host.appendChild(attr);
        }
        if (src.url) {
            const link = document.createElement('a');
            link.href = src.url;
            link.target = '_blank';
            link.rel = 'noopener noreferrer';
            link.className = 'weather-source-link';
            link.textContent = src.url;
            host.appendChild(link);
        }
    }


    /* =====================================================================
     * VIEW: ALERTAS — boletins aprovados (24h)
     * ================================================================== */

    async function loadAlerts() {
        await fetchAlerts();
    }

    async function fetchAlerts() {
        const list = document.getElementById('alerts-list');
        try {
            const res = await fetch('/api/v1/alerts');
            if (res.status === 401) { redirect('/login.html'); return; }
            if (!res.ok) {
                clear(list);
                list.appendChild(createTextEl('p', 'Não foi possível carregar os alertas.', 'page-subtitle'));
                return;
            }
            const alerts = await res.json();
            if (!Array.isArray(alerts)) return;

            clear(list);
            if (!alerts.length) {
                const empty = createTextEl('div', '', 'card');
                empty.appendChild(createTextEl('p',
                    'Nenhum alerta ativo. Ao aceitar um boletim no Simulador, o alerta aparece aqui por 24 horas.',
                    'page-subtitle'));
                list.appendChild(empty);
                return;
            }

            alerts.forEach(b => list.appendChild(buildAlertCard(b)));
        } catch (e) {
            console.error('Erro ao buscar alertas:', e);
        }
    }

    function buildAlertCard(b) {
        const details = parseDetails(b);
        const overallState = (details && details.overall_state) || b.risk_level || 'INDETERMINATE';
        const overall = stateMeta(overallState);
        const bodyId = `alert-body-${b.id}`;

        const card = document.createElement('article');
        card.className = 'card alert-card';
        card.setAttribute('data-tone', overall.tone);

        // ---------- CABEÇALHO (sempre visível) ----------
        const head = document.createElement('div');
        head.className = 'alert-card-head';

        const headMain = document.createElement('div');
        headMain.className = 'alert-head-main';
        headMain.appendChild(createTextEl('h3', displayBulletinTitle(b.title, `Alerta #${b.id}`), 'alert-title'));

        const metaRow = document.createElement('div');
        metaRow.className = 'alert-meta-row';

        // Gravidade geral — a cor do estado é aplicada AQUI, não ao "Ativo".
        metaRow.appendChild(buildStateIndicator(overallState, 'Gravidade'));

        // Estado do alerta — "Ativo" é um status separado e NEUTRO.
        const activeBadge = createTextEl('span', 'Ativo', 'badge badge-neutral');
        metaRow.appendChild(activeBadge);

        // Tempo para expiração (sempre visível quando minimizado).
        const expWrap = createTextEl('span', '', 'alert-expiry');
        const expIcon = createTextEl('span', '⏱', 'alert-expiry-icon');
        expIcon.setAttribute('aria-hidden', 'true');
        expWrap.appendChild(expIcon);
        const expText = createTextEl('span', '', 'alert-countdown');
        if (b.expires_at) {
            expText.dataset.expiresAt = b.expires_at;
            expText.textContent = `Expira em: ${formatExpirationCountdown(b.expires_at)}`;
        } else {
            expText.textContent = 'Disponível por 24h';
        }
        expWrap.appendChild(expText);
        metaRow.appendChild(expWrap);

        headMain.appendChild(metaRow);

        // Botão acessível de minimizar/expandir (rótulos "Minimizar"/"Expandir").
        const toggleBtn = createTextEl('button', 'Expandir', 'btn btn-outline btn-sm alert-toggle');
        toggleBtn.type = 'button';
        toggleBtn.setAttribute('aria-expanded', 'false');
        toggleBtn.setAttribute('aria-controls', bodyId);

        head.appendChild(headMain);
        head.appendChild(toggleBtn);
        card.appendChild(head);

        // ---------- CORPO (colapsável) ----------
        const body = document.createElement('div');
        body.className = 'alert-body';
        body.id = bodyId;
        body.hidden = true;

        if (b.content) {
            body.appendChild(createTextEl('p', b.content, 'alert-content'));
        }

        // Cards separados, um por variável, com nome amigável + valor + unidade + estado.
        const grid = buildVariableCards(details);
        if (grid) {
            body.appendChild(grid);
        } else {
            body.appendChild(createTextEl('p',
                'Não há detalhamento por variável para este alerta.', 'muted-note'));
        }

        // Origem da geração (honesta; nunca inventa IA/RAG).
        body.appendChild(createTextEl('p', originSummary(b), 'muted-note'));

        // Fontes documentais recuperadas (quando existirem).
        const citations = Array.isArray(b.citations) ? b.citations : [];
        if (citations.length) {
            body.appendChild(createTextEl('p', 'Fontes documentais consultadas:', 'muted-note'));
            const ul = document.createElement('ul');
            ul.className = 'source-list';
            citations.forEach(c => ul.appendChild(createTextEl('li', citationLabel(c))));
            body.appendChild(ul);
        }

        const footerRow = document.createElement('div');
        footerRow.className = 'alert-actions';
        const btnDel = createTextEl('button', 'Excluir alerta', 'btn btn-danger-outline btn-sm');
        btnDel.type = 'button';
        btnDel.addEventListener('click', () => deleteAlertById(b.id));
        footerRow.appendChild(btnDel);
        body.appendChild(footerRow);

        toggleBtn.addEventListener('click', () => {
            const next = toggleBtn.getAttribute('aria-expanded') !== 'true';
            toggleBtn.setAttribute('aria-expanded', String(next));
            toggleBtn.textContent = next ? 'Minimizar' : 'Expandir';
            body.hidden = !next;
        });

        card.appendChild(body);
        return card;
    }

    /** Cards separados por variável (nome amigável, valor, unidade e estado). */
    function buildVariableCards(details) {
        const dims = details && details.dimensions ? details.dimensions : null;
        if (!dims) return null;

        const grid = document.createElement('div');
        grid.className = 'variable-grid';

        VARIABLE_DEFS.forEach(def => {
            const dim = dims[def.key] || null;
            const raw = dim ? dim[def.field] : null;
            const hasValue = raw !== null && raw !== undefined && raw !== '';
            const isClassified = def.classified !== false;
            // Estado só é exibido quando há classificação definida; caso contrário
            // a variável mostra apenas o valor, em tom neutro.
            let meta;
            if (!hasValue) {
                meta = stateMeta('INDETERMINATE');
            } else if (!isClassified) {
                meta = { label: 'Sem classificação definida', tone: 'muted', icon: '–' };
            } else {
                meta = stateMeta(dim.state || 'NORMAL');
            }

            const cell = document.createElement('div');
            cell.className = `variable-card tone-${meta.tone}`;

            const top = document.createElement('div');
            top.className = 'variable-card-top';
            top.appendChild(createTextEl('span', def.label, 'variable-label'));

            const stateBadge = document.createElement('span');
            stateBadge.className = `variable-state tone-${meta.tone}`;
            const icon = createTextEl('span', meta.icon, 'variable-state-icon');
            icon.setAttribute('aria-hidden', 'true');
            stateBadge.appendChild(icon);
            stateBadge.appendChild(createTextEl('span', hasValue ? meta.label : 'Sem leitura'));
            top.appendChild(stateBadge);
            cell.appendChild(top);

            const valueRow = document.createElement('div');
            valueRow.className = 'variable-value';
            if (hasValue) {
                valueRow.appendChild(createTextEl('span', formatNumber(raw, def.decimals), 'variable-value-number'));
                if (def.unit) valueRow.appendChild(createTextEl('span', def.unit, 'variable-unit'));
            } else {
                valueRow.appendChild(createTextEl('span', 'Sem leitura', 'variable-value-missing'));
            }
            cell.appendChild(valueRow);

            // Categoria de intensidade da chuva (escala em mm/h). É exibida
            // separada do estado geral do alerta — a escala de chuva não define,
            // por si só, o risco geral.
            if (def.key === 'rain' && dim && dim.category) {
                cell.appendChild(createTextEl('span', `Intensidade: ${dim.category}`, 'variable-category'));
            }

            grid.appendChild(cell);
        });

        return grid;
    }

    async function deleteAlertById(alertId) {
        if (!confirm('Deseja excluir este alerta?')) return;
        try {
            const res = await fetch(`/api/v1/alerts/${alertId}`, {
                method: 'DELETE',
                headers: {
                    'Content-Type': 'application/json',
                    'X-CSRF-Token': csrfToken || ''
                },
                body: JSON.stringify({ csrf_token: csrfToken })
            });
            const data = await res.json();
            if (!res.ok) {
                alert(data.message || 'Erro ao excluir alerta.');
                return;
            }
            await fetchAlerts();
            await fetchLastApproved();
        } catch (e) {
            alert('Falha de rede ao excluir alerta.');
        }
    }

    function formatExpirationCountdown(expiresAt) {
        if (!expiresAt) return '—';
        const target = new Date(expiresAt.replace(' ', 'T')).getTime();
        const diffSec = Math.max(0, Math.floor((target - Date.now()) / 1000));
        if (diffSec <= 0) return 'Expirado';
        const hours = Math.floor(diffSec / 3600);
        const mins  = Math.floor((diffSec % 3600) / 60);
        const secs  = diffSec % 60;
        return `${String(hours).padStart(2, '0')}h ${String(mins).padStart(2, '0')}m ${String(secs).padStart(2, '0')}s`;
    }

    setInterval(() => {
        document.querySelectorAll('.alert-countdown[data-expires-at]').forEach(el => {
            el.textContent = `Expira em: ${formatExpirationCountdown(el.dataset.expiresAt)}`;
        });
    }, 1000);

    /* =====================================================================
     * VIEW: BOLETINS — revisão (Aceitar / Recusar)
     * ================================================================== */

    async function loadBoletins() {
        await fetchBulletins();
    }

    async function fetchBulletins() {
        try {
            const res = await fetch('/api/v1/bulletins');
            if (!res.ok) return;
            const bulletins = await res.json();
            if (!Array.isArray(bulletins)) return;

            const tbody = document.getElementById('bulletins-tbody');
            clear(tbody);

            if (!bulletins.length) {
                const tr = document.createElement('tr');
                const td = createTextEl('td', 'Nenhum boletim gerado ainda. Envie dados no Simulador.');
                td.colSpan = 3;
                td.style.textAlign = 'center';
                tr.appendChild(td);
                tbody.appendChild(tr);
                return;
            }

            bulletins.forEach(b => {
                const tr = document.createElement('tr');
                tr.className = 'clickable-row';
                if (b.id === selectedBulletinId) tr.classList.add('selected-row');

                const tdId = createTextEl('td', `#${b.id}`);
                tdId.setAttribute('data-label', 'N°');
                const tdTitle = createTextEl('td', displayBulletinTitle(b.title, `Boletim #${b.id}`));
                tdTitle.setAttribute('data-label', 'Título');

                const tdStatus = document.createElement('td');
                tdStatus.setAttribute('data-label', 'Situação');
                tdStatus.appendChild(buildStatusBadge(b.status));

                tr.appendChild(tdId);
                tr.appendChild(tdTitle);
                tr.appendChild(tdStatus);
                tr.addEventListener('click', () => selectBulletin(b));
                tbody.appendChild(tr);
            });

            if (selectedBulletinId) {
                const stillExists = bulletins.find(b => b.id === selectedBulletinId);
                if (stillExists) selectBulletin(stillExists);
            }
        } catch (e) {
            console.error('Erro ao carregar boletins:', e);
        }
    }

    function statusInfo(status) {
        switch (status) {
            case 'GENERATED': return { label: 'Aguardando revisão', cls: 'badge-muted' };
            case 'ACCEPTED':  return { label: 'Aprovado',           cls: 'badge-ok' };
            default:          return { label: 'Em revisão',         cls: 'badge-muted' };
        }
    }

    function buildStatusBadge(status) {
        const info = statusInfo(status);
        return createTextEl('span', info.label, `badge ${info.cls}`);
    }

    /**
     * Origem da geração, em linguagem simples.
     *  - "gerado com apoio de IA" somente quando generation_source === 'ai'
     *    (isto é, uma chamada real ao provedor foi concluída com sucesso);
     *  - "com apoio documental" somente quando há fontes aprovadas recuperadas.
     * Nunca combina em "IA + RAG" quando parte da origem está indisponível.
     */
    function originSummary(b) {
        const citations = Array.isArray(b.citations) ? b.citations : [];
        const hasRag = citations.length > 0 || b.has_rag_support === true;
        const aiText = (b.generation_source === 'ai')
            ? 'Gerado com apoio de IA'
            : 'Geração com IA indisponível — resumo automático dos dados';
        const ragText = hasRag
            ? 'com apoio documental aprovado'
            : 'sem apoio documental aprovado';
        return `${aiText} · ${ragText}`;
    }

    /** Fonte documental exibida em linguagem simples, sem códigos internos. */
    function citationLabel(c) {
        const parts = [];
        if (c.title) parts.push(c.title);
        else if (c.citation) parts.push(c.citation);
        else parts.push('Fonte documental');
        if (c.section) parts.push(c.section);
        if (c.printed_page) parts.push(`p. ${c.printed_page}`);
        return parts.join(' — ');
    }

    function selectBulletin(b) {
        selectedBulletinId = b.id;

        document.querySelectorAll('#bulletins-tbody tr').forEach(tr => {
            tr.classList.toggle('selected-row',
                tr.querySelector('td')?.textContent === `#${b.id}`);
        });

        document.getElementById('detail-bulletin-title').textContent = displayBulletinTitle(b.title, `Boletim #${b.id}`);

        const statusEl = document.getElementById('detail-bulletin-status');
        const info = statusInfo(b.status);
        statusEl.textContent = info.label;
        statusEl.className = `badge ${info.cls}`;

        const parts = [];
        if (b.created_at) parts.push(`Gerado em ${new Date(b.created_at.replace(' ', 'T')).toLocaleString('pt-BR')}`);
        parts.push(originSummary(b));
        document.getElementById('detail-bulletin-meta').textContent = parts.join(' · ');

        document.getElementById('detail-bulletin-content').textContent =
            b.content || 'Texto ainda não gerado.';

        const srcEl = document.getElementById('detail-bulletin-sources');
        const citations = Array.isArray(b.citations) ? b.citations : [];
        if (citations.length) {
            srcEl.textContent = citations.map(c => '• ' + citationLabel(c)).join('\n');
        } else {
            srcEl.textContent = 'Sem suporte documental aprovado encontrado para esta execução.';
        }

        document.getElementById('bulletin-conflict-banner').classList.remove('show');
        renderBulletinActions(b);
    }

    function renderBulletinActions(b) {
        const container = document.getElementById('bulletin-actions-container');
        const hint      = document.getElementById('bulletin-role-hint');
        clear(container);
        hint.textContent = '';

        if (!currentUser) {
            hint.textContent = 'Faça login para revisar boletins.';
            return;
        }

        const addBtn = (label, cls, handler) => {
            const btn = createTextEl('button', label, `btn ${cls}`);
            btn.type = 'button';
            btn.addEventListener('click', handler);
            container.appendChild(btn);
        };

        if (b.status === 'GENERATED') {
            addBtn('Aceitar', 'btn-success', () => actionAccept(b.id, b.version));
            addBtn('Recusar', 'btn-danger-outline', () => actionDecline(b.id));
        } else if (b.status === 'ACCEPTED') {
            hint.textContent = b.expires_at
                ? `Boletim aprovado e disponível em Alertas por 24h (expira em ${formatExpirationCountdown(b.expires_at)}).`
                : 'Boletim aprovado e disponível em Alertas por 24h.';
        }
    }

    async function actionAccept(id, version) {
        const res = await postJson('/api/v1/bulletins/accept', { bulletin_id: id, expected_version: version });
        const d = await res.json();
        if (res.ok) {
            window.alert('Boletim aceito. O alerta está disponível na aba Alertas por 24 horas.');
            await fetchBulletins();
            await fetchLastApproved();
        } else if (res.status === 409) {
            document.getElementById('bulletin-conflict-banner').classList.add('show');
            await fetchBulletins();
        } else {
            window.alert(`Erro ao aceitar: ${d.message || d.error || res.statusText}`);
        }
    }

    async function actionDecline(id) {
        const res = await postJson('/api/v1/bulletins/decline', { bulletin_id: id });
        const d = await res.json();
        if (res.ok) {
            selectedBulletinId = null;
            window.alert('Boletim recusado. O boletim e os dados desta execução foram descartados.');
            await fetchBulletins();
            await fetchLastApproved();
        } else {
            window.alert(`Erro ao recusar: ${d.message || d.error || res.statusText}`);
        }
    }

    /* =====================================================================
     * EVENT LISTENERS
     * ================================================================== */

    document.querySelectorAll('.nav-tab[data-view]').forEach(btn => {
        btn.addEventListener('click', () => activateView(btn.dataset.view));
    });

    const navToggle = document.getElementById('btn-nav-toggle');
    if (navToggle) {
        navToggle.addEventListener('click', () => {
            const nav = document.getElementById('main-nav');
            const expanded = nav.classList.toggle('open');
            navToggle.setAttribute('aria-expanded', String(expanded));
        });
    }

    document.getElementById('btn-logout').addEventListener('click', async () => {
        try { await postJson('/api/v1/auth/logout', {}); } finally { redirect('/login.html'); }
    });

    const btnGoAlerts = document.getElementById('btn-go-alerts');
    if (btnGoAlerts) btnGoAlerts.addEventListener('click', () => activateView('alertas'));

    /* =====================================================================
     * BOOTSTRAP
     * ================================================================== */
    checkAuth().then(authenticated => {
        if (!authenticated) return;
        const hash = (window.location.hash || '').replace('#', '');
        const initial = ['painel', 'boletins', 'alertas'].includes(hash) ? hash : 'painel';
        activateView(initial);
    });
});
