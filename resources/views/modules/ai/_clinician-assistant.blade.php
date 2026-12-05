@if(config('hmis.ai.enabled', false) && auth()->user()?->can('viewClinicalProfile', $patient))
<div class="hmis-card border-primary border-opacity-25 p-3 mb-3 no-print" id="lingsante-ai-assistant">
    <div class="d-flex flex-wrap justify-content-between align-items-center gap-2">
        <div class="d-flex align-items-center gap-2">
            <span class="badge bg-primary"><i class="bi bi-stars me-1"></i>LingSante AI</span>
            <span class="small fw-bold">Clinician Draft Assistant</span>
            <span class="badge bg-success-subtle text-success border border-success-subtle" title="HIPAA Safe Harbor & GDPR Art. 9/25: Patient name, MRN, CNIC, phone, address, and exact DOB are stripped before AI inference.">
                <i class="bi bi-shield-check me-1"></i>Zero-PHI Protected
            </span>
        </div>
        <button class="btn btn-sm btn-outline-primary" type="button" data-bs-toggle="collapse" data-bs-target="#lingsanteAiBody" aria-expanded="false" aria-controls="lingsanteAiBody">
            <i class="bi bi-chevron-expand me-1"></i>Toggle AI Tools
        </button>
    </div>

    <div class="collapse mt-3" id="lingsanteAiBody">
        <div class="d-flex flex-wrap gap-2 mb-2">
            <button type="button" class="btn btn-sm btn-outline-primary fw-semibold ls-ai-trigger" data-tool="summarize_patient_history">
                <i class="bi bi-file-medical me-1"></i>Summarize History
            </button>
            <button type="button" class="btn btn-sm btn-outline-primary fw-semibold ls-ai-trigger" data-tool="summarize_lab_trends">
                <i class="bi bi-graph-up me-1"></i>Lab Trends
            </button>
            <button type="button" class="btn btn-sm btn-outline-primary fw-semibold ls-ai-trigger" data-tool="check_missing_documentation">
                <i class="bi bi-check2-square me-1"></i>Check Missing Docs
            </button>
            <button type="button" class="btn btn-sm btn-outline-primary fw-semibold ls-ai-trigger" data-tool="draft_discharge_summary">
                <i class="bi bi-journal-text me-1"></i>Draft Discharge Summary
            </button>
        </div>

        <div class="input-group input-group-sm mb-2">
            <input type="text" id="ls-ai-prompt" class="form-control" maxlength="500" placeholder="Optional instruction (e.g., Focus on cardiac risk & allergies — do not type patient name/CNIC)...">
            <button type="button" id="ls-ai-ask-btn" class="btn btn-primary fw-semibold">
                <i class="bi bi-send me-1"></i>Ask LingSante
            </button>
        </div>

        <div id="ls-ai-status" class="small text-muted d-none mb-2"></div>

        <div id="ls-ai-result-wrap" class="d-none">
            <div class="alert alert-warning py-2 px-3 small mb-2">
                <i class="bi bi-exclamation-triangle-fill me-1"></i>
                <strong>Clinician Review Required:</strong> AI drafts are never auto-saved or auto-signed. Verify clinically before inserting into the chart.
            </div>
            <textarea id="ls-ai-draft-output" rows="5" class="form-control form-control-sm font-monospace mb-2"></textarea>
            <div class="d-flex flex-wrap gap-2">
                <button type="button" id="ls-ai-insert-hpi" class="btn btn-sm btn-success fw-semibold">
                    <i class="bi bi-box-arrow-in-down me-1"></i>Insert into HPI / Assessment
                </button>
                <button type="button" id="ls-ai-insert-plan" class="btn btn-sm btn-outline-success fw-semibold">
                    <i class="bi bi-box-arrow-in-down me-1"></i>Insert into Plan
                </button>
                <button type="button" id="ls-ai-copy" class="btn btn-sm btn-outline-secondary">
                    <i class="bi bi-clipboard me-1"></i>Copy
                </button>
                <button type="button" id="ls-ai-discard" class="btn btn-sm btn-outline-danger ms-auto">
                    Discard
                </button>
            </div>
        </div>
    </div>
</div>

<script>
(function () {
    const endpoint = @json(route('encounters.ai-draft', $encounter));
    const csrfToken = @json(csrf_token());
    const statusEl = document.getElementById('ls-ai-status');
    const resultWrap = document.getElementById('ls-ai-result-wrap');
    const outputEl = document.getElementById('ls-ai-draft-output');
    const promptEl = document.getElementById('ls-ai-prompt');

    async function runAiTool(toolName) {
        statusEl.classList.remove('d-none', 'text-danger');
        statusEl.classList.add('text-muted');
        statusEl.innerHTML = '<span class="spinner-border spinner-border-sm me-1"></span>Generating de-identified draft via LingSante...';

        try {
            const resp = await fetch(endpoint, {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': csrfToken
                },
                body: JSON.stringify({
                    tool_name: toolName,
                    additional_prompt: promptEl ? promptEl.value.trim() : null
                })
            });

            const data = await resp.json();
            if (!resp.ok || !data.allowed) {
                statusEl.classList.remove('text-muted');
                statusEl.classList.add('text-danger');
                statusEl.textContent = data.message || 'Unable to generate AI draft.';
                return;
            }

            statusEl.textContent = data.message + ' (' + (data.model || 'LingSante') + ')';
            outputEl.value = data.draft || '';
            resultWrap.classList.remove('d-none');
        } catch (err) {
            statusEl.classList.remove('text-muted');
            statusEl.classList.add('text-danger');
            statusEl.textContent = 'Network error while contacting AI service.';
        }
    }

    document.querySelectorAll('.ls-ai-trigger').forEach(function (btn) {
        btn.addEventListener('click', function () {
            runAiTool(btn.getAttribute('data-tool'));
        });
    });

    document.getElementById('ls-ai-ask-btn')?.addEventListener('click', function () {
        runAiTool('summarize_patient_history');
    });

    document.getElementById('ls-ai-insert-hpi')?.addEventListener('click', function () {
        const target = document.getElementById('history_of_present_illness') || document.getElementById('rapid_assessment');
        if (target && outputEl.value) {
            target.value = (target.value ? target.value + "\n\n" : '') + outputEl.value;
            target.focus();
        }
    });

    document.getElementById('ls-ai-insert-plan')?.addEventListener('click', function () {
        const target = document.getElementById('treatment_plan') || document.getElementById('rapid_plan');
        if (target && outputEl.value) {
            target.value = (target.value ? target.value + "\n\n" : '') + outputEl.value;
            target.focus();
        }
    });

    document.getElementById('ls-ai-copy')?.addEventListener('click', function () {
        if (outputEl.value && navigator.clipboard) {
            navigator.clipboard.writeText(outputEl.value);
        }
    });

    document.getElementById('ls-ai-discard')?.addEventListener('click', function () {
        outputEl.value = '';
        resultWrap.classList.add('d-none');
        statusEl.classList.add('d-none');
    });
})();
</script>
@endif
