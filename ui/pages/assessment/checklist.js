/*!
 * ==========================================================
 * SaQshi Open Source
 * Assessment Checklist
 * checklist.js
 * ==========================================================
 */

(function (window, document) {
    "use strict";

    window.SQ = window.SQ || {};
    const SQ = window.SQ;

    const API = {
        assessment: "/assessment/v1/active_assessment.php",
        departments: "/framework/v1/my_departments.php",
        status: "/assessment/v1/department-status/list.php",
        concerns: "/framework/v1/concerns.php",
        subtypes: "/framework/v1/subtypes.php",
        methods: "/framework/v1/assessment_methods.php",
        checkpoints: "/framework/v1/checkpoints.php",
        startDepartment: "/assessment/v1/start_department.php",
        saveResponse: "/assessment/v1/save-response.php",
        saveResponsesBulk: "/assessment/v1/save-responses-bulk.php",
        explainAI: "/ai/v1/explain_checkpoint.php",
        excel: "/assessment/v1/checklist_excel.php",
        excelTemplate: "/assessment/v1/checklist_scorecard_excel.php",
        excelProgress: "/assessment/v1/checklist_excel_progress.php",
        concernProgress: "/assessment/v1/checklist_concern_progress.php"
    };

    const state = {
        assessment: null,
        departments: [],
        concerns: [],
        checklistView: "detailed",
        concernChecklist: [],
        loadingConcernIds: new Set(),
        activeConcernId: 0,
        current: null,
        scopeCheckpoints: [],
        currentIndex: 0,
        departmentStarted: false,
        readOnly: false,
        concernReadOnly: false,
        assessmentLocked: false,
        selected: {
            deptId: 0,
            concernId: 0,
            subtypeId: 0,
            method: "",
            checkpointId: 0
        },
        answered: new Set(),
        importResponses: [],
        importSubmitting: false,
        isLoading: false,
        offlineSync: {
            running: false,
            retryTimer: null,
            retryDelay: 2000
        },
        keepAliveTimer: null
    };

    function $(id) {
        return document.getElementById(id);
    }

    function escapeHtml(value) {
        // Keep a valid numeric zero visible (for example, "0 Non Compliant").
        return String(value ?? "")
            .replace(/&/g, "&amp;")
            .replace(/</g, "&lt;")
            .replace(/>/g, "&gt;")
            .replace(/"/g, "&quot;")
            .replace(/'/g, "&#039;");
    }

    function show(el, visible) {
        if (el) {
            el.classList.toggle("sq-hidden", !visible);
        }
    }

    function notify(type, message) {
        if (SQ.notification && typeof SQ.notification[type] === "function") {
            SQ.notification[type](message);
            return;
        }

        if (SQ.toast) {
            SQ.toast(message, type);
        }
    }

    function startSessionKeepAlive() {
        if (state.keepAliveTimer || !SQ.api?.get) return;

        const ping = async function () {
            if (document.hidden || !navigator.onLine) return;
            try {
                await SQ.api.get("/auth/v1/me.php", {}, {
                    loader: false,
                    showError: false,
                    redirectOnUnauthorized: true,
                    timeout: 15000
                });
            } catch (error) {
                // A real 401 is handled by the common API layer. Temporary
                // network failures should not interrupt checklist entry.
            }
        };

        state.keepAliveTimer = window.setInterval(ping, 5 * 60 * 1000);
        document.addEventListener("visibilitychange", function () {
            if (!document.hidden) ping();
        });
    }

    async function explainCurrentCheckpoint() {
        const data = state.current; const checkpoint = data?.checkpoint || {};
        if (!data) return;
        const button = $("btnExplainWithAI"); if (button) { button.disabled = true; button.textContent = "Generating..."; }
        try {
            const response = await apiPost(API.explainAI, { assessment_id: state.assessment?.assessment_id || 0, checkpoint_code: checkpoint.csqa_reference_id || checkpoint.checkpoint_id || "", checkpoint_text: checkpoint.Checkpoint || checkpoint.Measurable_Element || "", framework: state.assessment?.framework_code || "", facility_type: data.facility?.facilities_type || "", department: data.department?.dept_name || "", language: document.documentElement.lang || "en" });
            if (response.status === "error") throw new Error(response.message);
            const result = response.data || {}; const sources = result.sources || [];
            $("aiGuidance").hidden = false;
            $("aiGuidanceContent").innerHTML = `<div>${escapeHtml(result.answer || "No AI guidance was returned.")}</div><div id="aiSources" hidden>${sources.map(s => `${escapeHtml(s.document_name)}${s.page ? " · p. " + escapeHtml(s.page) : ""}`).join("<br>") || "No source reference available."}</div>`;
            $("btnShowAIReference").hidden = !sources.length;
        } catch (error) { notify("warning", error.message || "SaQshi AI is temporarily unavailable. You can continue the assessment normally."); }
        finally { if (button) { button.disabled = false; button.textContent = "Explain with SaQshi AI"; } }
    }

    function domainLabel(key, fallback) {
        return SQ.deployment?.label ? SQ.deployment.label(key, fallback) : fallback;
    }

    function queueUserId() {
        return Number(SQ.auth?.getUser?.()?.u_id || 0);
    }

    async function updateOfflineStatus() {
        const target = $("offlineSyncStatus");
        if (!target || !SQ.offlineResponseQueue) return;
        const count = await SQ.offlineResponseQueue.count(queueUserId());
        target.hidden = count === 0 && navigator.onLine;
        const sync = state.offlineSync;
        target.textContent = count
            ? (sync.running
                ? `Synchronizing ${count} saved response${count === 1 ? "" : "s"}…`
                : (navigator.onLine && sync.retryTimer
                    ? `${count} saved response${count === 1 ? "" : "s"} are waiting to retry automatically.`
                    : `${count} response${count === 1 ? "" : "s"} saved on this device. They will sync when online.`))
            : "You are offline. New responses will be saved on this device until connectivity returns.";
    }

    function isNetworkFailure(error) {
        const message = String(error?.message || "").toLowerCase();
        return !navigator.onLine || message.includes("network") || message.includes("fetch") || message.includes("timeout");
    }

    function scheduleOfflineSync(delay = 0) {
        const sync = state.offlineSync;
        if (!SQ.offlineResponseQueue || !navigator.onLine || sync.retryTimer || sync.running) return;
        sync.retryTimer = window.setTimeout(function () {
            sync.retryTimer = null;
            syncOfflineResponses();
        }, delay);
    }

    async function syncOfflineResponses() {
        const sync = state.offlineSync;
        if (!navigator.onLine || !SQ.offlineResponseQueue || sync.running) return;
        sync.running = true;
        let retry = false;
        try {
            const sent = await SQ.offlineResponseQueue.flushBatches(queueUserId(), function (responses) {
                const first = responses[0] || {};
                return apiPost(API.saveResponsesBulk, {
                    assessment_id: first.assessment_id,
                    dept_id: first.dept_id,
                    responses: responses
                });
            });
            if (sent) notify("success", `${sent} saved response${sent === 1 ? "" : "s"} synchronized.`);
            sync.retryDelay = 2000;
        } catch (error) {
            // Keep every queued item until the server acknowledges it.
            console.warn("Offline response synchronization paused.", error);
            retry = true;
            sync.retryDelay = Math.min(sync.retryDelay * 2, 60000);
        } finally {
            sync.running = false;
        }
        if (retry && navigator.onLine) scheduleOfflineSync(sync.retryDelay);
        await updateOfflineStatus();
    }

    async function apiGet(endpoint, params = {}) {
        if (SQ.api && typeof SQ.api.get === "function") {
            return SQ.api.get(endpoint, params, { loader: false });
        }

        const url = new URL("/api" + endpoint, window.location.origin);

        Object.keys(params || {}).forEach(function (key) {
            if (params[key] !== null && params[key] !== undefined && params[key] !== "") {
                url.searchParams.set(key, params[key]);
            }
        });

        const response = await fetch(url.toString(), {
            credentials: "same-origin",
            headers: {
                "Accept": "application/json"
            }
        });

        return response.json();
    }

    async function apiPost(endpoint, payload, options = {}) {
        if (SQ.api && typeof SQ.api.post === "function") {
            return SQ.api.post(endpoint, payload, Object.assign({ loader: false }, options));
        }

        const response = await fetch("/api" + endpoint, {
            method: "POST",
            credentials: "same-origin",
            headers: {
                "Accept": "application/json",
                "Content-Type": "application/json"
            },
            body: JSON.stringify(payload)
        });

        return response.json();
    }

    function setOptions(select, placeholder, rows, getValue, getLabel) {
        if (!select) {
            return;
        }

        select.innerHTML = `<option value="">${escapeHtml(placeholder)}</option>`;

        rows.forEach(function (row) {
            const value = getValue(row);
            const label = getLabel(row);

            select.insertAdjacentHTML(
                "beforeend",
                `<option value="${escapeHtml(value)}">${escapeHtml(label)}</option>`
            );
        });
    }

    function getStatusRows(response) {
        return Array.isArray(response?.data) ? response.data : [];
    }

    function selectedScope() {
        return {
            assessment_id: state.assessment?.assessment_id || 0,
            dept_id: state.selected.deptId,
            concern_id: state.selected.concernId,
            subtype_id: state.selected.subtypeId
        };
    }

    function setStateMessage(message) {
        const target = $("checklistState");

        if (!target) {
            return;
        }

        target.innerHTML = `
            <div class="sq-card-body">
                <div class="sq-empty-state">${escapeHtml(message)}</div>
            </div>
        `;
    }

    function isScopeCompleted() {
        const total = state.scopeCheckpoints.length;

        return total > 0 && state.answered.size >= total;
    }

    function checkpointId(checkpoint) {
        return Number(checkpoint?.csqa_id || checkpoint?.checkpoint_id || 0);
    }

    function hasSavedResponse(checkpoint) {
        const value = checkpoint?.saved_response?.response_value;
        return value !== null && value !== undefined && value !== "";
    }

    function firstUnansweredIndex() {
        const index = state.scopeCheckpoints.findIndex(function (checkpoint) {
            const id = checkpointId(checkpoint);
            return id > 0 && !state.answered.has(id);
        });

        return index >= 0 ? index : 0;
    }

    function renderCompletedScopeMessage() {
        const target = $("checklistState");
        const total = state.scopeCheckpoints.length;
        const domain = domainLabel("area_of_concern", "Area of Concern");
        const concern = $("concernSelect")?.selectedOptions?.[0]?.textContent || `this ${domain.toLowerCase()}`;

        if (!target) {
            return;
        }

        target.innerHTML = `
            <div class="sq-card-body">
                <div class="sq-completed-state">
                    <div>
                        <div class="sq-completed-title">You have completed all checkpoints for this ${escapeHtml(domain)}.</div>
                        <p>${escapeHtml(concern)} has ${total} completed checkpoint${total === 1 ? "" : "s"}.</p>
                    </div>
                    <div class="sq-completed-actions">
                        ${state.assessmentLocked ? "" : `<button type="button" class="sq-btn sq-btn-primary" data-sq-edit-completed>
                            Edit / Update Responses
                        </button>`}
                        <button type="button" class="sq-btn sq-btn-light" data-sq-view-completed>
                            View Responses
                        </button>
                        <button type="button" class="sq-btn sq-btn-light" data-sq-reload-scope>
                            Reload Status
                        </button>
                    </div>
                </div>
            </div>
        `;

        show($("checkpointPanel"), false);
        show(target, true);
    }

    function renderLifecycleCompleted(lifecycle) {
        const target = $("checklistState");
        const assessmentCompleted = Boolean(lifecycle?.assessment_completed);

        if (!target) return;

        target.innerHTML = `
            <div class="sq-card-body">
                <div class="sq-completed-state">
                    <div>
                        <div class="sq-completed-title">${assessmentCompleted ? "Assessment completed." : "Department completed."}</div>
                        <p>${assessmentCompleted
                            ? "All active departments and checklist checkpoints are complete. You can start a reassessment from your dashboard when required."
                            : "All checkpoints in this department are complete. Return to the dashboard to continue the next active department."}</p>
                    </div>
                    <div class="sq-completed-actions">
                        <button type="button" class="sq-btn sq-btn-primary" data-sq-back-dashboard>Back to Dashboard</button>
                    </div>
                </div>
            </div>
        `;
        show($("checkpointPanel"), false);
        show(target, true);
    }

    function renderAssessment() {
        const assessment = state.assessment || {};
        const assessmentName = assessment.assessment_name || "";
        const actions = $("sq-page-actions");
        let headerName = document.getElementById("assessmentHeaderName");

        if (actions && !headerName) {
            headerName = document.createElement("strong");
            headerName.id = "assessmentHeaderName";
            headerName.className = "sq-assessment-header-name";
            actions.appendChild(headerName);
        }
        if (headerName) {
            headerName.textContent = assessmentName;
            headerName.hidden = !assessmentName;
            headerName.title = assessmentName || "";
        }
    }

    function resetBelow(level) {
        if (level === "department") {
            setOptions($("concernSelect"), "Select department first", [], function () {}, function () {});
            $("concernSelect").disabled = true;
        }

        if (level === "department" || level === "concern") {
            setOptions($("subtypeSelect"), "Select concern first", [], function () {}, function () {});
            $("subtypeSelect").disabled = true;
        }

        if (level === "department" || level === "concern" || level === "subtype") {
            setOptions($("methodSelect"), "All methods", [], function () {}, function () {});
            $("methodSelect").disabled = true;
        }

        show($("checkpointPanel"), false);
        show($("checklistState"), true);
    }

    async function loadAssessment() {
        const requestedAssessmentId = Number(new URLSearchParams(window.location.search).get("assessment_id") || 0);
        const response = await apiGet(API.assessment, requestedAssessmentId ? {
            assessment_id: requestedAssessmentId
        } : {});
        const assessment = response?.data?.assessment || null;

        if (!assessment || !assessment.assessment_id) {
            state.assessment = null;
            renderAssessment();
            setStateMessage("No active assessment found. Create an assessment first.");
            return false;
        }

        state.assessment = assessment;
        state.assessmentLocked = String(assessment.status || "").toUpperCase() === "COMPLETED";
        renderAssessment();
        if (state.assessmentLocked) {
            setStateMessage("This assessment is completed and its responses are locked.");
            return false;
        }
        if (assessment.is_assessor_led && !assessment.is_assessor_session) {
            setStateMessage("This assessor-led assessment is read-only for facility users. Use Assessment Progress or Reports to view it.");
            return false;
        }

        return true;
    }

    async function loadDepartments() {
        const assessment = state.assessment;

        const deptResponse = await apiGet(API.departments, {
            framework: assessment.framework_code || "saqshi-nqas"
        });

        let statusResponse = { data: [] };
        let statusLoaded = true;
        try {
            statusResponse = await apiGet(API.status, {
                fac_id: assessment.fac_id || assessment.fac_id_fk,
                assessment_id: assessment.assessment_id
            });
        } catch (error) {
            // Show the available Class/Department master list instead of
            // leaving the selector indefinitely in its initial loading state.
            console.warn("Department status could not be loaded.", error);
            statusLoaded = false;
        }

        const allDepartments = (deptResponse?.data?.departments || [])
            .map(function (dept) {
                const deptId = Number(dept.dept_id || dept.fac_dept_id || 0);
                return Object.assign({}, dept, { dept_id: deptId });
            });

        const departmentMap = new Map(allDepartments.map(function (department) {
            return [Number(department.dept_id), department];
        }));

        const activatedDepartments = getStatusRows(statusResponse)
            .filter(function (row) { return Number(row.is_active) === 1; })
            .map(function (row) {
                const deptId = Number(row.dept_id || row.department_id || 0);
                const masterDepartment = departmentMap.get(deptId) || {};

                // Activation status is the assessment's source of truth.  Do
                // not drop an activated department simply because the current
                // framework response does not include a matching master row.
                return Object.assign({}, masterDepartment, row, {
                    dept_id: deptId,
                    dept_name: masterDepartment.dept_name || masterDepartment.department_name || row.dept_name || row.department_name || (`Department ${deptId}`)
                });
            })
            .filter(function (department) { return department.dept_id > 0; });

        state.departments = statusLoaded
            ? activatedDepartments
            : allDepartments;

        setOptions(
            $("deptSelect"),
            state.departments.length ? "Select department" : "No activated departments",
            state.departments,
            function (dept) { return dept.dept_id; },
            function (dept) { return dept.dept_name || "Department"; }
        );

        const queryDeptId = Number(new URLSearchParams(window.location.search).get("dept_id") || 0);

        if (queryDeptId && state.departments.some(function (dept) {
            return Number(dept.dept_id) === queryDeptId;
        })) {
            $("deptSelect").value = String(queryDeptId);
            await loadConcerns();
        }
    }

    async function loadConcerns() {
        state.selected.deptId = Number($("deptSelect").value || 0);
        state.selected.concernId = 0;
        state.selected.subtypeId = 0;
        state.selected.checkpointId = 0;
        state.scopeCheckpoints = [];
        state.currentIndex = 0;
        state.loadingConcernIds.clear();
        state.departmentStarted = false;
        state.readOnly = false;
        state.concernReadOnly = false;
        resetBelow("department");

        if (!state.selected.deptId) {
            setStateMessage(`Select ${domainLabel("department", "department").toLowerCase()} to load ${domainLabel("area_of_concern", "area of concern").toLowerCase()}.`);
            return;
        }

        const response = await apiGet(API.concerns, {
            framework: state.assessment.framework_code || "saqshi-nqas",
            dept_id: state.selected.deptId,
            assessment_id: state.assessment?.assessment_id || 0
        });

        const concerns = response?.data?.concerns || [];
        state.concerns = concerns;
        const select = $("concernSelect");

        setOptions(
            select,
            concerns.length ? `Select ${domainLabel("area_of_concern", "area of concern")}` : `No ${domainLabel("area_of_concern", "area of concern")} found`,
            concerns,
            function (row) { return row.concern_id; },
            function (row) { return row.concern_name || row.concern_des || "Concern"; }
        );

        select.disabled = concerns.length === 0;
        setStateMessage(`Select ${domainLabel("area_of_concern", "area of concern")}.`);

        if (state.checklistView === "concern") {
            await loadConcernChecklist();
        }
    }

    async function loadSubtypes() {
        state.selected.concernId = Number($("concernSelect").value || 0);
        state.selected.subtypeId = 0;
        state.selected.checkpointId = 0;
        state.scopeCheckpoints = [];
        state.currentIndex = 0;
        resetBelow("concern");

        if (!state.selected.concernId) {
            setStateMessage(`Select ${domainLabel("area_of_concern", "area of concern").toLowerCase()} to load subtypes.`);
            return;
        }

        const response = await apiGet(API.subtypes, {
            framework: state.assessment.framework_code || "saqshi-nqas",
            dept_id: state.selected.deptId,
            concern_id: state.selected.concernId
        });

        const subtypes = response?.data?.subtypes || [];
        const select = $("subtypeSelect");

        setOptions(
            select,
            subtypes.length ? "Select subtype" : "No subtype found",
            subtypes,
            function (row) { return row.c_subtype_id; },
            function (row) {
                const ref = row.Reference_No ? row.Reference_No + " - " : "";
                return ref + (row.area_of_con_subtypedeatils || "Subtype");
            }
        );

        select.disabled = subtypes.length === 0;
        setStateMessage("Select subtype.");
    }

    async function loadMethods() {
        state.selected.subtypeId = Number($("subtypeSelect").value || 0);
        state.selected.checkpointId = 0;
        state.scopeCheckpoints = [];
        state.currentIndex = 0;
        resetBelow("subtype");

        if (!state.selected.subtypeId) {
            setStateMessage("Select subtype to load checkpoints.");
            return;
        }

        const response = await apiGet(API.methods, {
            framework: state.assessment.framework_code || "saqshi-nqas",
            dept_id: state.selected.deptId,
            concern_id: state.selected.concernId,
            subtype_id: state.selected.subtypeId
        });

        const methods = response?.data?.assessment_methods || [];
        const select = $("methodSelect");

        setOptions(
            select,
            "All methods",
            methods,
            function (row) { return row.code; },
            function (row) { return row.name || row.code; }
        );

        select.disabled = false;
        setStateMessage("Load checkpoint to begin.");
    }

    function responseDefinition(checkpoint) {
        const definition = checkpoint?.response && typeof checkpoint.response === "object"
            ? checkpoint.response
            : {};

        return Object.assign({
            type: "radio",
            mandatory: true,
            label: "Compliance Score"
        }, definition, {
            type: String(definition.type || "radio").toLowerCase()
        });
    }

    function responseOptions(definition) {
        if (Array.isArray(definition.options) && definition.options.length) {
            return definition.options;
        }

        if (definition.type === "yes_no") {
            return [
                { label: "No", value: "0", score: 0 },
                { label: "Yes", value: "1", score: 1 }
            ];
        }

        return [
            { label: "Non Compliance", value: "0", score: 0 },
            { label: "Partial Compliance", value: "1", score: 1 },
            { label: "Fully Compliance", value: "2", score: 2 }
        ];
    }

    function savedJson(saved) {
        if (!saved || !saved.response_json) {
            return {};
        }

        if (typeof saved.response_json === "object") {
            return saved.response_json || {};
        }

        try {
            return JSON.parse(saved.response_json) || {};
        } catch (error) {
            return {};
        }
    }

    function renderChoiceControl(definition, saved) {
        const savedValue = saved?.response_value ?? "";
        const options = responseOptions(definition);
        const legend = escapeHtml(definition.label || "Response");

        return `
            <fieldset class="sq-score-options" data-response-type="${escapeHtml(definition.type)}">
                <legend>${legend}</legend>
                ${options.map(function (option) {
                    const value = String(option.value ?? "");
                    const checked = String(savedValue) === value ? " checked" : "";
                    const scoreLabel = option.score !== undefined && option.score !== null
                        ? `<strong>${escapeHtml(option.score)}</strong>`
                        : "";

                    return `
                        <label class="sq-score-option">
                            <input type="radio" name="response_value" value="${escapeHtml(value)}"${checked}
                                aria-label="${escapeHtml(option.label || value)}">
                            <span>
                                ${scoreLabel}
                                ${escapeHtml(option.label || value)}
                            </span>
                        </label>
                    `;
                }).join("")}
            </fieldset>
        `;
    }

    function renderDropdownControl(definition, saved) {
        const savedValue = saved?.response_value ?? "";
        const options = responseOptions(definition);

        return `
            <div class="sq-form-group" data-response-type="dropdown">
                <label for="checkpointResponseValue">${escapeHtml(definition.label || "Response")}</label>
                <select id="checkpointResponseValue" class="sq-form-control" data-response-value>
                    <option value="">Select response</option>
                    ${options.map(function (option) {
                        const value = String(option.value ?? "");
                        const selected = String(savedValue) === value ? " selected" : "";
                        return `<option value="${escapeHtml(value)}"${selected}>${escapeHtml(option.label || value)}</option>`;
                    }).join("")}
                </select>
            </div>
        `;
    }

    function renderSimpleInputControl(definition, saved) {
        const json = savedJson(saved);
        const savedValue = saved?.response_value ?? json.value ?? "";
        const type = definition.type === "number" ? "number" : "text";

        if (definition.type === "text" && definition.multiline) {
            return `
                <div class="sq-form-group" data-response-type="text">
                    <label for="checkpointResponseValue">${escapeHtml(definition.label || "Text Response")}</label>
                    <textarea id="checkpointResponseValue" class="sq-form-control" data-response-value>${escapeHtml(savedValue)}</textarea>
                </div>
            `;
        }

        return `
            <div class="sq-form-group" data-response-type="${escapeHtml(definition.type)}">
                <label for="checkpointResponseValue">${escapeHtml(definition.label || "Response")}</label>
                <input id="checkpointResponseValue" type="${type}" class="sq-form-control"
                    value="${escapeHtml(savedValue)}" data-response-value>
            </div>
        `;
    }

    function renderFormControl(definition, saved) {
        const json = savedJson(saved);
        const values = json.fields || json || {};
        const fields = Array.isArray(definition.fields) ? definition.fields : [];

        return `
            <div data-response-type="form">
                <div class="sq-response-title">${escapeHtml(definition.label || "Response Details")}</div>
                <div class="sq-response-inline-grid">
                    ${fields.map(function (field) {
                        const key = String(field.key || "");
                        const fieldType = String(field.type || "text").toLowerCase();
                        const inputType = fieldType === "number" ? "number" : fieldType === "date" ? "date" : "text";
                        const value = values[key] ?? "";
                        return `
                            <div class="sq-form-group">
                                <label for="field_${escapeHtml(key)}">${escapeHtml(field.label || key)}</label>
                                <input id="field_${escapeHtml(key)}" type="${inputType}" class="sq-form-control"
                                    value="${escapeHtml(value)}" data-response-field="${escapeHtml(key)}">
                            </div>
                        `;
                    }).join("")}
                </div>
            </div>
        `;
    }

    function renderResponseControl(checkpoint, saved) {
        const target = $("responseControl");
        const definition = responseDefinition(checkpoint);

        if (!target) {
            return;
        }

        if (definition.type === "dropdown") {
            target.innerHTML = renderDropdownControl(definition, saved);
            return;
        }

        if (definition.type === "number" || definition.type === "text") {
            target.innerHTML = renderSimpleInputControl(definition, saved);
            return;
        }

        if (definition.type === "form") {
            target.innerHTML = renderFormControl(definition, saved);
            return;
        }

        target.innerHTML = renderChoiceControl(definition, saved);
    }

    function currentResponsePayload() {
        const definition = responseDefinition(state.current?.checkpoint || {});
        const type = definition.type;

        if (type === "radio" || type === "yes_no") {
            const checked = document.querySelector('input[name="response_value"]:checked');

            return checked
                ? { ok: true, value: checked.value, json: { value: checked.value } }
                : { ok: false, message: "Please select response." };
        }

        if (type === "dropdown") {
            const input = document.querySelector("[data-response-value]");

            return input && input.value !== ""
                ? { ok: true, value: input.value, json: { value: input.value } }
                : { ok: false, message: "Please select response." };
        }

        if (type === "number" || type === "text") {
            const input = document.querySelector("[data-response-value]");
            const value = input ? String(input.value || "").trim() : "";

            if (definition.mandatory !== false && value === "") {
                return { ok: false, message: "Please enter response." };
            }

            return { ok: true, value, json: { value } };
        }

        if (type === "form") {
            const fields = {};

            document.querySelectorAll("[data-response-field]").forEach(function (input) {
                fields[input.dataset.responseField] = input.value;
            });

            return {
                ok: true,
                value: Object.values(fields).find(function (value) {
                    return String(value || "").trim() !== "";
                }) || "",
                json: { fields }
            };
        }

        return { ok: false, message: "Unsupported response type." };
    }

    async function startDepartment() {
        if (state.departmentStarted) {
            return;
        }

        await apiPost(API.startDepartment, {
            assessment_id: state.assessment.assessment_id,
            dept_id: state.selected.deptId
        });

        state.departmentStarted = true;
    }

    async function loadScopeCheckpoints() {
        if (!state.selected.deptId || !state.selected.concernId || !state.selected.subtypeId) {
            notify("warning", "Please select department, area of concern and subtype.");
            return false;
        }

        state.selected.method = $("methodSelect").value || "";
        setStateMessage("Loading checkpoints...");
        show($("checklistState"), true);
        show($("checkpointPanel"), false);

        try {
            await startDepartment();

            const response = await apiGet(API.checkpoints, Object.assign(selectedScope(), {
                framework: state.assessment.framework_code || "saqshi-nqas",
                assessment_method: state.selected.method
            }));

            state.scopeCheckpoints = response?.data?.checkpoints || [];
            state.currentIndex = 0;
            state.answered = new Set(
                state.scopeCheckpoints
                    .filter(function (checkpoint) {
                        return hasSavedResponse(checkpoint);
                    })
                    .map(function (checkpoint) {
                        return Number(checkpoint.csqa_id || 0);
                    })
            );

            if (!state.scopeCheckpoints.length) {
                state.current = null;
                setStateMessage("No checkpoints found for selected scope.");
                return false;
            }

            if (isScopeCompleted()) {
                if (state.readOnly) {
                    renderCheckpointAt(0);
                    return true;
                }
                state.current = null;
                renderCompletedScopeMessage();
                return true;
            }

            renderCheckpointAt(firstUnansweredIndex());
            return true;

        } catch (error) {
            console.error(error);
            setStateMessage(error.message || "Unable to load checkpoints.");
            notify("error", error.message || "Unable to load checkpoints.");
            return false;
        }
    }

    function renderCheckpointAt(index) {
        const checkpoint = state.scopeCheckpoints[index];

        if (!checkpoint) {
            return;
        }

        const total = state.scopeCheckpoints.length;

        state.currentIndex = index;
        state.current = {
            checkpoint: Object.assign({}, checkpoint, {
                checkpoint_id: Number(checkpoint.csqa_id || checkpoint.checkpoint_id || 0)
            }),
            saved_response: checkpoint.saved_response || null,
            position: {
                current: index + 1,
                total: total,
                previous_checkpoint_id: state.scopeCheckpoints[index - 1]?.csqa_id || null,
                next_checkpoint_id: state.scopeCheckpoints[index + 1]?.csqa_id || null,
                is_first: index === 0,
                is_last: index === total - 1
            },
            concern: {
                concern_name: $("concernSelect")?.selectedOptions?.[0]?.textContent || ""
            },
            subtype: {
                Reference_No: $("subtypeSelect")?.selectedOptions?.[0]?.textContent || ""
            }
        };

        state.selected.checkpointId = Number(state.current.checkpoint.checkpoint_id || 0);
        renderCheckpoint();
    }

    async function loadCheckpoint() {
        if (!state.scopeCheckpoints.length) {
            await loadScopeCheckpoints();
            return;
        }

        renderCheckpointAt(firstUnansweredIndex());
    }

    function renderProgress(position) {
        const current = Number(position?.current || 0);
        const total = Number(position?.total || 0);
        const completed = Math.min(state.answered.size, total);
        const remaining = Math.max(total - completed, 0);
        const completedPercent = total ? Math.round((completed / total) * 100) : 0;

        $("progressText").textContent = `Checkpoint ${current} of ${total} | Completed ${completed}`;
        $("remainingText").textContent = `Remaining ${remaining}`;
        $("progressBar").style.width = completedPercent + "%";
    }

    function renderCheckpoint() {
        const data = state.current;
        const checkpoint = data.checkpoint || {};
        const position = data.position || {};
        const saved = data.saved_response || null;

        if (saved && saved.response_value !== null && saved.response_value !== undefined) {
            state.answered.add(Number(checkpoint.checkpoint_id));
        }

        $("checkpointTitle").textContent = "Checkpoint " + (position.current || "-");
        $("checkpointMeta").textContent = [
            data.concern?.concern_name || "",
            data.subtype?.Reference_No || "",
            checkpoint.Assessment_Method ? "Method: " + checkpoint.Assessment_Method : ""
        ].filter(Boolean).join(" | ");

        $("checkpointReference").textContent = checkpoint.csqa_reference_id || checkpoint.csqa_id || "-";
        const measurableElement = String(checkpoint.Measurable_Element || "").trim();
        $("checkpointMeasurableElementValue").textContent = measurableElement;
        $("checkpointMeasurableElement").hidden = !measurableElement;
        $("checkpointText").textContent = checkpoint.Checkpoint || measurableElement || "-";
        $("checkpointVerification").textContent = checkpoint.Means_of_Verification || "";

        $("checkpointPanel")?.classList.toggle("is-answered", hasSavedResponse(checkpoint));
        $("checkpointPanel")?.classList.toggle("is-unanswered", !hasSavedResponse(checkpoint));
        $("checkpointPanel")?.classList.toggle("is-view-only", state.readOnly);

        renderResponseControl(checkpoint, saved);
        document.querySelectorAll("#responseControl input, #responseControl select, #responseControl textarea").forEach(function (input) {
            input.disabled = state.readOnly;
        });
        renderProgress(position);

        $("btnPreviousCheckpoint").disabled = Boolean(position.is_first);
        $("btnSaveCheckpoint").hidden = state.readOnly;
        const nextButton = $("btnNextCheckpoint");
        const closeView = state.readOnly && position.is_last;
        const finishScope = position.is_last && !state.readOnly;
        nextButton.textContent = closeView ? "Close View" : (finishScope ? "Finish Scope" : "Next");
        nextButton.title = closeView
            ? "Closes this completed, view-only checklist scope."
            : (finishScope
                ? "Saves the final response in this scope. This may complete the department or assessment when all requirements are finished."
                : "Saves the current response and opens the next checkpoint.");
        nextButton.setAttribute("aria-label", nextButton.title);

        show($("checklistState"), false);
        show($("checkpointPanel"), true);
    }

    async function saveCurrentResponse() {
        if (state.assessmentLocked) {
            notify("error", "This assessment is completed and responses cannot be changed.");
            return false;
        }
        if (!state.current || !state.selected.checkpointId) {
            notify("warning", "No checkpoint loaded.");
            return false;
        }

        const payload = currentResponsePayload();

        if (!payload.ok) {
            notify("warning", payload.message || "Please enter response.");
            return false;
        }

        const request = {
            assessment_id: state.assessment.assessment_id,
            dept_id: state.selected.deptId,
            checkpoint_id: state.selected.checkpointId,
            response_value: payload.value,
            response_json: payload.json,
            remarks: "",
            evidence_url: ""
        };

        let response;
        let queued = false;
        try {
            response = await apiPost(API.saveResponse, request);
        } catch (error) {
            if (!isNetworkFailure(error) || !SQ.offlineResponseQueue) throw error;
            await SQ.offlineResponseQueue.enqueue(queueUserId(), request);
            response = { data: { offline_queued: true } };
            queued = true;
            await updateOfflineStatus();
            // Some mobile networks keep navigator.onLine=true during a brief outage.
            // Retry immediately in that case; otherwise the online event will trigger it.
            scheduleOfflineSync();
        }

        state.answered.add(state.selected.checkpointId);
        if (state.scopeCheckpoints[state.currentIndex]) {
            state.scopeCheckpoints[state.currentIndex].saved_response = {
                response_type: response?.data?.response_type || responseDefinition(state.current.checkpoint).type,
                response_value: response?.data?.response_value ?? payload.value,
                response_json: response?.data?.response_json || payload.json,
                score: response?.data?.score ?? null,
                max_score: response?.data?.max_score ?? 0,
                score_status: response?.data?.score_status || "SCORED"
            };
        }
        notify(queued ? "warning" : "success", queued ? "Response saved on this device. It will sync automatically." : (response.message || "Response saved."));
        renderProgress(state.current.position || {});
        return response;
    }

    async function handleSave() {
        if (state.readOnly) return;
        try {
            await saveCurrentResponse();
        } catch (error) {
            console.error(error);
            notify("error", error.message || "Unable to save response.");
        }
    }

    async function handleNext() {
        try {
            if (state.readOnly) {
                if (state.currentIndex >= state.scopeCheckpoints.length - 1) {
                    state.readOnly = false;
                    renderCompletedScopeMessage();
                } else {
                    renderCheckpointAt(state.currentIndex + 1);
                }
                return;
            }
            const saved = await saveCurrentResponse();

            if (!saved) {
                return;
            }

            const lifecycle = saved?.data?.lifecycle || {};
            if (lifecycle.department_completed || lifecycle.assessment_completed) {
                renderLifecycleCompleted(lifecycle);
                notify("success", lifecycle.assessment_completed ? "Assessment completed successfully." : "Department completed successfully.");
                return;
            }

            if (state.currentIndex >= state.scopeCheckpoints.length - 1) {
                renderCompletedScopeMessage();
                notify("success", "All checkpoints in this scope are completed.");
                return;
            }

            renderCheckpointAt(state.currentIndex + 1);

        } catch (error) {
            console.error(error);
            notify("error", error.message || "Unable to load next checkpoint.");
        }
    }

    async function handlePrevious() {
        if (state.currentIndex <= 0) {
            return;
        }

        renderCheckpointAt(state.currentIndex - 1);
    }

    function setChecklistView(view) {
        state.checklistView = ["concern", "excel"].includes(view) ? view : "detailed";
        const concernView = state.checklistView === "concern";
        const excelView = state.checklistView === "excel";

        $("checklistScopeCard")?.classList.toggle("is-aoc-mode", concernView);
        $("checklistScopeCard")?.classList.toggle("is-excel-mode", excelView);
        document.querySelectorAll("[data-checklist-view]").forEach(function (button) {
            const active = button.dataset.checklistView === state.checklistView;
            button.classList.toggle("is-active", active);
            button.setAttribute("aria-selected", String(active));
        });
        show($("concernChecklistPanel"), concernView);
        show($("checklistExcelPanel"), excelView);
        show($("checkpointPanel"), !concernView && !excelView && Boolean(state.current));
        show($("checklistState"), !concernView && !excelView);
        if ($("checklistState")) $("checklistState").hidden = excelView;
        if (excelView) loadExcelImportProgress();

        if (concernView) {
            if (state.selected.deptId) {
                loadConcernChecklist();
            } else {
                renderConcernMessage("Select a department to view its Areas of Concern.");
            }
        }
    }

    function renderConcernMessage(message) {
        const target = $("concernChecklistContent");
        if (target) target.innerHTML = `<div class="sq-empty-state">${escapeHtml(message)}</div>`;
        if ($("concernTabs")) $("concernTabs").innerHTML = "";
    }

    async function loadConcernChecklist() {
        if (!state.selected.deptId || !state.assessment) return;

        const target = $("concernChecklistContent");
        if (target) target.innerHTML = '<div class="sq-empty-state">Loading areas of concern...</div>';

        try {
            const concerns = state.concerns.length ? state.concerns : (await apiGet(API.concerns, {
                framework: state.assessment.framework_code || "saqshi-nqas",
                dept_id: state.selected.deptId,
                assessment_id: state.assessment.assessment_id
            }))?.data?.concerns || [];
            state.concerns = concerns;
            state.concernChecklist = concerns.map(function (concern) {
                // Totals are loaded independently from checklist details so all
                // tabs can show their real workload before they are opened.
                return {
                    concern: concern,
                    groups: [],
                    total: Number(concern.checkpoint_count ?? 0),
                    answered: Number(concern.answered_count ?? 0)
                };
            });
            state.activeConcernId = Number(concerns[0]?.concern_id || 0);
            renderConcernTabs();
            await loadConcernTotals();
            if (state.activeConcernId) await loadConcernGroups(state.activeConcernId);
        } catch (error) {
            console.error(error);
            renderConcernMessage(error.message || "Unable to load Areas of Concern.");
            notify("error", error.message || "Unable to load Areas of Concern.");
        }
    }

    async function loadConcernTotals() {
        if (state.concernChecklist.every(function (item) { return Number.isFinite(item.total); })) {
            renderConcernTabs();
            return;
        }
        const response = await apiGet(API.concernProgress, {
            assessment_id: state.assessment.assessment_id,
            dept_id: state.selected.deptId
        });
        const progressByConcern = new Map((response?.data?.concerns || []).map(function (row) {
            return [Number(row.concern_id), row];
        }));
        state.concernChecklist.forEach(function (item) {
            const progress = progressByConcern.get(Number(item.concern?.concern_id || 0)) || {};
            item.total = Number(progress.total || 0);
            item.answered = Number(progress.answered || 0);
        });
        renderConcernTabs();
    }

    async function loadConcernGroups(concernId) {
        const item = state.concernChecklist.find(function (row) {
            return Number(row.concern?.concern_id) === Number(concernId);
        });
        if (!item || item.groups.length || state.loadingConcernIds.has(Number(concernId))) return;

        state.loadingConcernIds.add(Number(concernId));
        if (Number(state.activeConcernId) === Number(concernId)) {
            const target = $("concernChecklistContent");
            if (target) target.innerHTML = '<div class="sq-empty-state">Loading checklist...</div>';
        }

        try {
            await startDepartment();
            const subtypeResponse = await apiGet(API.subtypes, {
                framework: state.assessment.framework_code || "saqshi-nqas",
                dept_id: state.selected.deptId,
                concern_id: concernId
            });
            const subtypes = subtypeResponse?.data?.subtypes || [];
            item.groups = await Promise.all(subtypes.map(async function (subtype) {
                const response = await apiGet(API.checkpoints, {
                    assessment_id: state.assessment.assessment_id,
                    framework: state.assessment.framework_code || "saqshi-nqas",
                    dept_id: state.selected.deptId,
                    concern_id: concernId,
                    subtype_id: subtype.c_subtype_id
                });
                return { subtype: subtype, checkpoints: response?.data?.checkpoints || [] };
            }));
            renderConcernTabs();
        } catch (error) {
            console.error(error);
            if (Number(state.activeConcernId) === Number(concernId)) {
                renderConcernMessage(error.message || "Unable to load this Area of Concern.");
            }
            notify("error", error.message || "Unable to load Area of Concern.");
        } finally {
            state.loadingConcernIds.delete(Number(concernId));
        }
    }

    function concernProgress(item) {
        const checkpoints = item.groups.flatMap(function (group) { return group.checkpoints; });
        const loaded = item.groups.length > 0;
        const answered = loaded ? checkpoints.filter(function (checkpoint) {
            return hasSavedResponse(checkpoint);
        }).length : Number(item.answered || 0);
        return {
            total: loaded ? checkpoints.length : item.total,
            answered: answered
        };
    }

    function renderConcernTabs() {
        const tabs = $("concernTabs");
        if (!tabs) return;
        if (!state.concernChecklist.length) {
            renderConcernMessage("No Areas of Concern found for this department.");
            return;
        }
        tabs.innerHTML = state.concernChecklist.map(function (item) {
            const concern = item.concern || {};
            const progress = concernProgress(item);
            const active = Number(concern.concern_id) === Number(state.activeConcernId);
            const totalKnown = Number.isFinite(progress.total);
            const completed = totalKnown && progress.total > 0 && progress.answered === progress.total;
            return `<button type="button" class="sq-concern-tab${active ? " is-active" : ""}${completed ? " is-complete" : ""}" data-concern-tab="${escapeHtml(concern.concern_id)}">
                <span>${escapeHtml(concern.concern_name || concern.concern_des || "Area of Concern")}</span>
                <small>${totalKnown ? `${progress.answered}/${progress.total}${progress.total && progress.answered === progress.total ? " Complete" : ""}` : "Loading…"}</small>
            </button>`;
        }).join("");
        if (state.activeConcernId) {
            const activeItem = state.concernChecklist.find(function (item) {
                return Number(item.concern?.concern_id) === Number(state.activeConcernId);
            });
            if (activeItem?.groups.length) {
                renderActiveConcern();
            } else if ($("concernChecklistContent")) {
                $("concernChecklistContent").innerHTML = Number(activeItem?.total) === 0
                    ? '<div class="sq-empty-state">No checkpoints are configured for this Area of Concern.</div>'
                    : '<div class="sq-empty-state">Loading checklist...</div>';
            }
        } else if ($("concernChecklistContent")) {
            $("concernChecklistContent").innerHTML = `<div class="sq-empty-state">${escapeHtml(`Select a ${domainLabel("area_of_concern", "Domain")} tab to load its checklist.`)}</div>`;
        }
    }

    function renderConcernResponse(checkpoint) {
        const definition = responseDefinition(checkpoint);
        const saved = checkpoint.saved_response || {};
        const id = checkpointId(checkpoint);
        const value = saved.response_value ?? "";
        if (definition.type === "radio" || definition.type === "yes_no") {
            return `<div class="sq-aoc-response">${responseOptions(definition).map(function (option) {
                const optionValue = String(option.value ?? "");
                return `<label class="sq-score-option"><input type="radio" name="aoc_${id}" value="${escapeHtml(optionValue)}"${String(value) === optionValue ? " checked" : ""}><span>${escapeHtml(option.label || optionValue)}</span></label>`;
            }).join("")}</div>`;
        }
        if (definition.type === "dropdown") {
            return `<select class="sq-form-control" data-aoc-value><option value="">Select response</option>${responseOptions(definition).map(function (option) {
                const optionValue = String(option.value ?? "");
                return `<option value="${escapeHtml(optionValue)}"${String(value) === optionValue ? " selected" : ""}>${escapeHtml(option.label || optionValue)}</option>`;
            }).join("")}</select>`;
        }
        const json = savedJson(saved);
        if (definition.type === "form") {
            const values = json.fields || json || {};
            return `<div class="sq-response-inline-grid">${(definition.fields || []).map(function (field) {
                const fieldValue = values[field.key] ?? "";
                return `<div class="sq-form-group"><label>${escapeHtml(field.label || field.key)}</label><input class="sq-form-control" type="${field.type === "number" ? "number" : "text"}" value="${escapeHtml(fieldValue)}" data-aoc-field="${escapeHtml(field.key)}"></div>`;
            }).join("")}</div>`;
        }
        const tag = definition.multiline ? "textarea" : "input";
        const inputType = definition.type === "number" ? "number" : "text";
        const content = value ?? json.value ?? "";
        return tag === "textarea"
            ? `<textarea class="sq-form-control" data-aoc-value>${escapeHtml(content)}</textarea>`
            : `<input class="sq-form-control" type="${inputType}" value="${escapeHtml(content)}" data-aoc-value>`;
    }

    function renderActiveConcern() {
        const item = state.concernChecklist.find(function (row) { return Number(row.concern.concern_id) === Number(state.activeConcernId); });
        const target = $("concernChecklistContent");
        if (!target || !item) return;
        const progress = concernProgress(item);
        target.innerHTML = `<div class="sq-aoc-heading"><strong>${escapeHtml(item.concern.concern_name || item.concern.concern_des || "Area of Concern")}</strong><span>${state.concernReadOnly ? "View only · " : ""}${progress.answered} of ${progress.total} answered</span></div>${item.groups.map(function (group) {
            const subtype = group.subtype || {};
            return `<section class="sq-aoc-subtype"><h4>${escapeHtml([subtype.Reference_No, subtype.area_of_con_subtypedeatils].filter(Boolean).join(" - ") || "Checklist")}</h4>${group.checkpoints.map(function (checkpoint, index) {
                const id = checkpointId(checkpoint);
                const answerState = hasSavedResponse(checkpoint) ? " is-answered" : " is-unanswered";
                const measurableElement = String(checkpoint.Measurable_Element || "").trim();
                const measurableMarkup = measurableElement ? `<div class="sq-measurable-element"><strong>Measurable Element:</strong> ${escapeHtml(measurableElement)}</div>` : "";
                return `<article class="sq-aoc-checkpoint${answerState}${state.concernReadOnly ? " is-view-only" : ""}" data-aoc-checkpoint="${id}"><div class="sq-checkpoint-reference">${escapeHtml(checkpoint.csqa_reference_id || id || "-")}</div>${measurableMarkup}<div class="sq-checkpoint-text"><strong>Checkpoint:</strong> ${escapeHtml(checkpoint.Checkpoint || measurableElement || "-")}</div>${checkpoint.Means_of_Verification ? `<div class="sq-checkpoint-verification"><strong>Means of Verification:</strong> ${escapeHtml(checkpoint.Means_of_Verification)}</div>` : ""}<div class="sq-aoc-control">${renderConcernResponse(checkpoint)}</div></article>`;
            }).join("")}</section>`;
        }).join("")}`;
        document.querySelectorAll("#concernChecklistContent input, #concernChecklistContent select, #concernChecklistContent textarea").forEach(function (input) {
            input.disabled = state.concernReadOnly;
        });
        $("btnSaveConcernDraft").hidden = state.concernReadOnly;
        $("btnSubmitConcern").hidden = state.concernReadOnly;
    }

    function concernPayload(card, checkpoint) {
        const definition = responseDefinition(checkpoint);
        if (definition.type === "radio" || definition.type === "yes_no") {
            const input = card.querySelector("input:checked");
            return input ? { value: input.value, json: { value: input.value } } : null;
        }
        if (definition.type === "form") {
            const fields = {};
            card.querySelectorAll("[data-aoc-field]").forEach(function (input) { fields[input.dataset.aocField] = input.value; });
            const value = Object.values(fields).find(function (fieldValue) { return String(fieldValue || "").trim() !== ""; }) || "";
            return value || definition.mandatory === false ? { value: value, json: { fields: fields } } : null;
        }
        const input = card.querySelector("[data-aoc-value]");
        const value = String(input?.value || "").trim();
        return value || definition.mandatory === false ? { value: value, json: { value: value } } : null;
    }

    async function saveActiveConcern(submit) {
        if (state.assessmentLocked) {
            notify("error", "This assessment is completed and responses cannot be changed.");
            return;
        }
        const item = state.concernChecklist.find(function (row) { return Number(row.concern.concern_id) === Number(state.activeConcernId); });
        if (!item) return;
        const entries = item.groups.flatMap(function (group) { return group.checkpoints; }).map(function (checkpoint) {
            return { checkpoint: checkpoint, card: document.querySelector(`[data-aoc-checkpoint="${checkpointId(checkpoint)}"]`) };
        });
        const incomplete = entries.filter(function (entry) { return !concernPayload(entry.card, entry.checkpoint) && responseDefinition(entry.checkpoint).mandatory !== false; });
        if (submit && incomplete.length) {
            notify("warning", `Please answer all mandatory checkpoints before submitting. ${incomplete.length} remaining.`);
            incomplete[0].card?.scrollIntoView({ behavior: "smooth", block: "center" });
            return;
        }
        try {
            await startDepartment();
            const changedEntries = [];
            entries.forEach(function (entry) {
                const payload = concernPayload(entry.card, entry.checkpoint);
                if (!payload) return;
                const saved = entry.checkpoint.saved_response;
                if (saved && String(saved.response_value ?? "") === String(payload.value)) return;
                changedEntries.push({
                    entry: entry,
                    request: { assessment_id: state.assessment.assessment_id, dept_id: state.selected.deptId, checkpoint_id: checkpointId(entry.checkpoint), response_value: payload.value, response_json: payload.json, remarks: "", evidence_url: "" }
                });
            });
            let savedCount = 0;
            let queuedCount = 0;
            if (changedEntries.length) {
                try {
                    const response = await apiPost(API.saveResponsesBulk, {
                        assessment_id: state.assessment.assessment_id,
                        dept_id: state.selected.deptId,
                        responses: changedEntries.map(function (item) { return item.request; })
                    });
                    const savedResponses = response?.data?.responses || [];
                    changedEntries.forEach(function (item) {
                        const saved = savedResponses.find(function (row) { return Number(row.checkpoint_id) === Number(item.request.checkpoint_id); }) || {};
                        item.entry.checkpoint.saved_response = { response_value: saved.response_value ?? item.request.response_value, response_json: saved.response_json || item.request.response_json };
                    });
                    savedCount = changedEntries.length;
                } catch (error) {
                    if (!isNetworkFailure(error) || !SQ.offlineResponseQueue) throw error;
                    for (const item of changedEntries) await SQ.offlineResponseQueue.enqueue(queueUserId(), item.request);
                    queuedCount = changedEntries.length;
                    // The shared queue also covers Area of Concern responses.
                    scheduleOfflineSync();
                }
            }
            if (submit) {
                const next = state.concernChecklist.find(function (candidate) {
                    const progress = concernProgress(candidate);
                    return Number(candidate.concern?.concern_id) !== Number(state.activeConcernId)
                        && progress.total > 0 && progress.answered < progress.total;
                });
                if (next) {
                    state.activeConcernId = Number(next.concern?.concern_id || 0);
                    state.concernReadOnly = false;
                }
            }
            renderConcernTabs();
            await updateOfflineStatus();
            notify(queuedCount ? "warning" : "success", queuedCount
                ? `${queuedCount} response${queuedCount === 1 ? "" : "s"} saved on this device and pending synchronization.`
                : (submit ? `All responses for this ${domainLabel("area_of_concern", "Area of Concern")} were submitted successfully.` : (savedCount ? "Draft saved." : "No changes to save.")));
        } catch (error) {
            console.error(error);
            notify("error", error.message || `Unable to save ${domainLabel("area_of_concern", "Area of Concern")}.`);
        }
    }

    function renderExcelImportPreview(rows) {
        const groups = rows.reduce(function (all, row) {
            const concern = row.area_of_concern || "Uncategorised Area of Concern";
            (all[concern] = all[concern] || []).push(row);
            return all;
        }, {});
        const cell = function (value) { return `<td>${escapeHtml(value)}</td>`; };
        const table = function (items) {
            return `<div class="sq-import-preview-table"><table class="sq-state-table"><thead><tr><th>Area of Concern</th><th>Reference No.</th><th>Area of Concern subtype details</th><th>CSQA Reference ID</th><th>Means of Verification</th><th>Measurable Element</th><th>Checkpoint</th><th>Assessment Method</th><th>Compliance</th></tr></thead><tbody>${items.map(function (row) {
                return `<tr>${cell(row.area_of_concern)}${cell(row.reference_no)}${cell(row.subtype_details)}${cell(row.csqa_reference_id || row.checkpoint_id)}${cell(row.means_of_verification)}${cell(row.measurable_element)}${cell(row.checkpoint)}${cell(row.assessment_method)}${cell(row.response_value)}</tr>`;
            }).join("")}</tbody></table></div>`;
        };
        return `<strong>Preview: ${rows.length} checkpoint responses ready.</strong><p>Review the full checklist below, grouped by Area of Concern. Compliance can be changed only in the Excel file; upload it again to refresh this preview.</p>${Object.keys(groups).map(function (concern) {
            const items = groups[concern];
            return `<details class="sq-import-concern" open><summary>${escapeHtml(concern)} <span>${items.length} checkpoint${items.length === 1 ? "" : "s"}</span></summary>${table(items)}</details>`;
        }).join("")}`;
    }

    async function loadExcelImportProgress() {
        const deptId = Number($("deptSelect")?.value || 0);
        if (!state.assessment?.assessment_id || !deptId) return;
        try {
            const data = await apiGet(API.excelProgress, { assessment_id: state.assessment.assessment_id, dept_id: deptId });
            const progress = data?.data || {}; const saved = Number(progress.saved_count || 0); const total = Number(progress.total_count || 0);
            const track = $("checklistImportProgressTrack"); const bar = $("checklistImportProgressBar");
            if (track && total) { track.hidden = false; bar.style.width = `${Math.min(100, saved * 100 / total)}%`; }
            const staged = Array.isArray(progress.staged_responses) ? progress.staged_responses : [];
            if (staged.length) {
                const savedIds = new Set((progress.saved_checkpoint_ids || []).map(Number));
                state.importResponses = staged.filter(row => !savedIds.has(Number(row.checkpoint_id)));
                $("btnSubmitChecklistImport").disabled = state.importResponses.length === 0;
                $("btnSubmitChecklistImport").textContent = "Resume Submit";
                $("checklistImportProgress").textContent = `Resume ${progress.staged_file_name || "uploaded checklist"}: ${saved} of ${total} saved, ${state.importResponses.length} remaining.`;
                if (total > 0 && saved >= total) {
                    state.importSubmitting = true;
                    $("btnSubmitChecklistImport").textContent = "Upload Complete";
                    $("btnPreviewChecklistImport").disabled = true;
                    $("checklistExcelFile").disabled = true;
                    $("checklistExcelFile").parentElement?.classList.add("is-disabled");
                    $("btnDownloadChecklist").classList.add("is-disabled");
                    $("btnDownloadChecklist").setAttribute("aria-disabled", "true");
                }
            } else if (saved) { $("checklistImportProgress").textContent = `Previously saved: ${saved} of ${total} responses.`; }
            const importedSaved = Number(progress.imported_saved_count || 0);
            if (importedSaved || staged.length) $("btnDeleteExcelImport").hidden = false;
            else { $("btnDeleteExcelImport").hidden = true; }
        } catch (error) { console.warn("Unable to load Excel import progress.", error); }
    }

    function bindEvents() {
        function setButtonBusy(button, busy, label) {
            if (!button) return;
            if (busy) {
                if (!button.dataset.idleHtml) button.dataset.idleHtml = button.innerHTML;
                button.setAttribute("aria-busy", "true");
                button.classList.add("is-disabled");
                if (label) button.innerHTML = `<span class="sq-inline-spinner" aria-hidden="true"></span>${escapeHtml(label)}`;
                return;
            }
            button.removeAttribute("aria-busy");
            button.classList.remove("is-disabled");
            if (button.dataset.idleHtml) {
                button.innerHTML = button.dataset.idleHtml;
                delete button.dataset.idleHtml;
            }
        }
        const excelHelp = document.querySelector("#checklistExcelPanel p");
        if (excelHelp && !document.getElementById("checklistExcelHelpLink")) excelHelp.insertAdjacentHTML("beforeend", ' <a id="checklistExcelHelpLink" class="sq-upload-help-link" href="/ui/pages/assessment/checklist-upload-help.html" target="_blank" rel="noopener">How Excel Upload Works</a>');
        $("checklistExcelFile")?.addEventListener("change", function () {
            const hasFile = Boolean(this.files?.length);
            state.importResponses = [];
            $("btnPreviewChecklistImport").disabled = !hasFile;
            $("btnSubmitChecklistImport").disabled = true;
            $("btnSubmitChecklistImport").textContent = "Final Submit";
            $("checklistImportProgress").textContent = hasFile ? `Selected: ${this.files[0].name}. Preparing preview...` : "";
            if (hasFile) $("btnPreviewChecklistImport")?.click();
        });
        $("btnDownloadChecklist")?.addEventListener("click", async function(e){
            e.preventDefault();
            if(state.importSubmitting)return;
            const d=Number($("deptSelect")?.value||0);
            if(!d)return notify("warning","Select an activated department first.");
            if(!SQ.api||typeof SQ.api.download!=="function")return notify("error","Checklist download is not available.");
            const button=this;
            setButtonBusy(button, true, "Downloading…");
            try{
                state.selected.deptId = d;
                await startDepartment();
                await SQ.api.download(API.excelTemplate,{assessment_id:state.assessment.assessment_id,dept_id:d},`checklist_scorecard_${state.assessment.assessment_id}_${d}.xlsx`);
            }catch(error){
                notify("error",error.message||"Unable to download the checklist. Save assessor information for this department first.");
            }finally{
                setButtonBusy(button, false);
            }
        });
        $("checklistExcelFile")?.addEventListener("click", function (event) { if (state.importSubmitting) event.preventDefault(); });
        $("btnDeleteExcelImport")?.addEventListener("click", async function () {
            const deptId = Number($("deptSelect")?.value || 0);
            if (!deptId || !window.confirm("Delete only the responses saved from the uploaded Excel checklist? Responses entered one-by-one or Area of Concern-wise will remain. This cannot be undone.")) return;
            const button = this;
            button.disabled = true;
            setButtonBusy(button, true, "Deleting…");
            try {
                await apiPost(API.excelProgress, { action: "delete", assessment_id: state.assessment.assessment_id, dept_id: deptId });
                state.importResponses = []; state.importSubmitting = false; $("btnSubmitChecklistImport").disabled = true; $("btnSubmitChecklistImport").textContent = "Final Submit"; $("btnPreviewChecklistImport").disabled = !$("checklistExcelFile").files?.length; $("checklistExcelFile").disabled = false; $("checklistExcelFile").parentElement?.classList.remove("is-disabled"); $("btnDownloadChecklist").classList.remove("is-disabled"); $("btnDownloadChecklist").removeAttribute("aria-disabled"); $("checklistImportPreview").classList.add("sq-hidden");
                await loadExcelImportProgress(); notify("success", "Uploaded Excel responses deleted.");
            } catch (error) { notify("error", error.message || "Unable to delete uploaded Excel responses."); }
            finally { button.disabled = false; setButtonBusy(button, false); }
        });
        $("btnPreviewChecklistImport")?.addEventListener("click", async function () {
            const file = $("checklistExcelFile").files?.[0];
            const deptId = Number($("deptSelect")?.value || 0);
            const progress = $("checklistImportProgress");
            const preview = $("checklistImportPreview");
            if (!file || !deptId) return notify("warning", "Select an activated department and workbook first.");
            const button = this;
            button.disabled = true;
            setButtonBusy(button, true, "Reviewing…");

            try {
                state.selected.deptId = deptId;
                await startDepartment();
            } catch (error) {
                notify("error", error.message || "Unable to start this department for checklist import.");
                button.disabled = false;
                setButtonBusy(button, false);
                return;
            }

            const form = new FormData();
            form.append("file", file);
            form.append("assessment_id", state.assessment.assessment_id);
            form.append("dept_id", deptId);
            const csrf = window.localStorage.getItem("sq_csrf_token") || "";
            if (csrf) form.append("csrf_token", csrf);

            progress.textContent = "Uploading workbook: 0%";
            const request = new XMLHttpRequest();
            request.open("POST", "/api" + API.excel);
            request.withCredentials = true;
            if (csrf) request.setRequestHeader("X-CSRF-TOKEN", csrf);
            request.upload.onprogress = function (event) {
                if (event.lengthComputable) progress.textContent = "Uploading workbook: " + Math.round(event.loaded / event.total * 100) + "%";
            };
            request.onload = async function () {
                try {
                    let result = {};
                    try { result = JSON.parse(request.responseText); } catch (error) { /* response shown below */ }
                    const rows = result.data?.responses || [];
                    const errors = result.data?.errors || result.errors || [];
                    const failed = request.status < 200 || request.status >= 300 || result.status === "error";
                    let pendingRows = rows;
                    if (!failed && !errors.length) {
                        const saved = await apiGet(API.excelProgress, { assessment_id: state.assessment.assessment_id, dept_id: deptId });
                        const savedIds = new Set((saved?.data?.saved_checkpoint_ids || []).map(Number));
                        pendingRows = rows.filter(row => !savedIds.has(Number(row.checkpoint_id)));
                    }
                    state.importResponses = failed || errors.length ? [] : pendingRows;
                    $("btnSubmitChecklistImport").disabled = state.importResponses.length === 0;
                    $("btnSubmitChecklistImport").textContent = "Final Submit";
                    preview.classList.remove("sq-hidden");
                    if (failed) {
                        progress.textContent = "Upload validation failed.";
                        preview.innerHTML = `<strong>Unable to validate this workbook:</strong><p>${escapeHtml(result.message || "The server rejected the upload.")}</p>`;
                        return;
                    }
                    progress.textContent = "Upload validation complete.";
                    preview.innerHTML = errors.length
                        ? `<strong>Fix these issues before import:</strong><ul>${errors.map(escapeHtml).map(error => `<li>${error}</li>`).join("")}</ul>`
                        : renderExcelImportPreview(rows) + (pendingRows.length !== rows.length ? `<p><strong>Resume:</strong> ${rows.length - pendingRows.length} already saved; ${pendingRows.length} remaining to upload.</p>` : "");
                } catch (error) {
                    progress.textContent = "Upload validation failed. Please try again.";
                    notify("error", error.message || "Unable to validate the workbook.");
                } finally {
                    button.disabled = false;
                    setButtonBusy(button, false);
                }
            };
            request.onerror = function () { progress.textContent = "Upload failed. Please try again."; button.disabled = false; setButtonBusy(button, false); };
            request.send(form);
        });
        $("btnSubmitChecklistImport")?.addEventListener("click", async function () {
            const deptId = Number($("deptSelect")?.value || 0);
            if (!deptId || !state.importResponses.length) return notify("warning", "Preview a valid workbook before final submission.");
            const button = this;
            state.importSubmitting = true;
            button.disabled = true;
            setButtonBusy(button, true, "Submitting…");
            const downloadButton = $("btnDownloadChecklist");
            const uploadInput = $("checklistExcelFile");
            downloadButton?.classList.add("is-disabled");
            uploadInput?.parentElement?.classList.add("is-disabled");
            if (downloadButton) downloadButton.setAttribute("aria-disabled", "true");
            if (uploadInput) uploadInput.disabled = true;
            try {
                state.selected.deptId = deptId;
                await startDepartment();
                // Each save also recalculates department progress. Small batches keep
                // the request well below the local server's 30-second timeout.
                const batchSize = 25;
                const batches = [];
                for (let index = 0; index < state.importResponses.length; index += batchSize) {
                    batches.push(state.importResponses.slice(index, index + batchSize));
                }
                for (let index = 0; index < batches.length; index += 1) {
                    const start = index * batchSize + 1;
                    const end = start + batches[index].length - 1;
                    $("checklistImportProgressTrack").hidden = false;
                    $("checklistImportProgressBar").style.width = `${Math.round((start - 1) * 100 / state.importResponses.length)}%`;
                    $("checklistImportProgress").textContent = `Saving responses ${start}–${end} of ${state.importResponses.length} (batch ${index + 1} of ${batches.length})...`;
                    await apiPost(API.saveResponsesBulk, {
                        assessment_id: state.assessment.assessment_id,
                        dept_id: deptId,
                        submission_source: "EXCEL_UPLOAD",
                        responses: batches[index]
                    }, { timeout: 120000 });
                    $("checklistImportProgressBar").style.width = `${Math.round(end * 100 / state.importResponses.length)}%`;
                }
                $("checklistImportProgress").textContent = `${state.importResponses.length} responses saved successfully.`;
                setButtonBusy(button, false);
                button.disabled = true;
                button.textContent = "Upload Complete";
                notify("success", "Excel assessment responses submitted successfully.");
                await loadConcerns();
            } catch (error) {
                notify("error", error.message || "Unable to save Excel assessment responses.");
                state.importSubmitting = false;
                button.disabled = false;
                setButtonBusy(button, false);
                downloadButton?.classList.remove("is-disabled");
                uploadInput?.parentElement?.classList.remove("is-disabled");
                downloadButton?.removeAttribute("aria-disabled");
                if (uploadInput) uploadInput.disabled = false;
            }
        });
        document.querySelectorAll("[data-checklist-view]").forEach(function (button) {
            button.addEventListener("click", function () { setChecklistView(button.dataset.checklistView); });
        });
        $("deptSelect")?.addEventListener("change", function () { loadConcerns(); loadExcelImportProgress(); });
        $("concernSelect")?.addEventListener("change", loadSubtypes);
        $("subtypeSelect")?.addEventListener("change", loadMethods);
        $("methodSelect")?.addEventListener("change", function () {
            state.selected.method = $("methodSelect").value || "";
            state.scopeCheckpoints = [];
            state.currentIndex = 0;
            show($("checkpointPanel"), false);
            show($("checklistState"), true);
            setStateMessage("Load checkpoint to begin.");
        });
        $("btnLoadCheckpoint")?.addEventListener("click", function () {
            state.scopeCheckpoints = [];
            loadCheckpoint();
        });
        $("checklistState")?.addEventListener("click", function (event) {
            const editButton = event.target.closest("[data-sq-edit-completed]");
            const reloadButton = event.target.closest("[data-sq-reload-scope]");
            const dashboardButton = event.target.closest("[data-sq-back-dashboard]");

            if (dashboardButton) {
                if (SQ.router) SQ.router.navigate("assessor/dashboard");
                return;
            }

            if (editButton) {
                state.readOnly = false;
                if (state.scopeCheckpoints.length) {
                    renderCheckpointAt(0);
                    return;
                }

                loadScopeCheckpoints();
            }

            const viewButton = event.target.closest("[data-sq-view-completed]");
            if (viewButton) {
                state.readOnly = true;
                if (state.scopeCheckpoints.length) {
                    renderCheckpointAt(0);
                } else {
                    loadScopeCheckpoints();
                }
            }

            if (reloadButton) {
                state.scopeCheckpoints = [];
                loadScopeCheckpoints();
            }
        });
        $("btnSaveCheckpoint")?.addEventListener("click", handleSave);
        $("btnNextCheckpoint")?.addEventListener("click", handleNext);
        $("btnExplainWithAI")?.addEventListener("click", explainCurrentCheckpoint);
        $("btnShowAIReference")?.addEventListener("click", function () { const node = $("aiSources"); if (node) node.hidden = !node.hidden; });
        $("btnPreviousCheckpoint")?.addEventListener("click", handlePrevious);
        $("concernTabs")?.addEventListener("click", async function (event) {
            const tab = event.target.closest("[data-concern-tab]");
            if (!tab) return;
            state.activeConcernId = Number(tab.dataset.concernTab || 0);
            const item = state.concernChecklist.find(function (row) { return Number(row.concern.concern_id) === state.activeConcernId; });
            const progress = item ? concernProgress(item) : { total: 0, answered: 0 };
            state.concernReadOnly = progress.total > 0 && progress.answered === progress.total
                ? !window.confirm("This Domain is complete. Select OK to Edit / Update responses, or Cancel to View responses only.")
                : false;
            renderConcernTabs();
            await loadConcernGroups(state.activeConcernId);
        });
        $("btnSaveConcernDraft")?.addEventListener("click", function () { saveActiveConcern(false); });
        $("btnSubmitConcern")?.addEventListener("click", function () { saveActiveConcern(true); });
    }

    async function init() {
        if (state.isLoading) {
            return;
        }

        state.isLoading = true;
        if (SQ.deployment?.load) {
            await SQ.deployment.load();
            SQ.deployment.applyLabels(document);
        }
        bindEvents();
        startSessionKeepAlive();
        window.addEventListener("online", function () {
            state.offlineSync.retryDelay = 2000;
            scheduleOfflineSync();
        });
        window.addEventListener("offline", updateOfflineStatus);
        document.addEventListener("visibilitychange", function () {
            if (!document.hidden) scheduleOfflineSync();
        });
        setStateMessage("Loading checklist page...");

        try {
            const hasAssessment = await loadAssessment();

            if (hasAssessment) {
                await loadDepartments();
                setStateMessage(`Select ${domainLabel("department", "department").toLowerCase()} to begin checklist.`);
                await syncOfflineResponses();
                await updateOfflineStatus();
            }

        } catch (error) {
            console.error(error);
            setStateMessage(error.message || "Unable to load checklist page.");
            notify("error", error.message || "Unable to load checklist page.");
        } finally {
            state.isLoading = false;
        }
    }

    SQ.assessmentChecklist = {
        init,
        state
    };

})(window, document);
