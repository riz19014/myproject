<script src="https://cdn.jsdelivr.net/npm/flatpickr@4.6.13/dist/flatpickr.min.js"></script>
<script>
(function () {
    /**
     * Focus a text input and set a collapsed selection so the caret shows.
     * Do not re-focus while the field already has focus — that resets the blink timer and looks “stuck”.
     * Use scheduleEnsure when opening from the project/party dropdown so we win any focus race after it closes.
     */
    function daybookModalFocusText(el, options) {
        if (!el || el.disabled) return;
        options = options || {};
        function attach() {
            el.focus();
            try {
                if (typeof el.setSelectionRange === 'function') {
                    var n = (el.value || '').length;
                    el.setSelectionRange(n, n);
                }
            } catch (ignore) {}
        }
        function ensure() {
            if (document.activeElement !== el) {
                attach();
            }
        }
        attach();
        if (options.scheduleEnsure) {
            requestAnimationFrame(function () {
                ensure();
                requestAnimationFrame(ensure);
            });
            setTimeout(ensure, 0);
            setTimeout(ensure, 80);
            setTimeout(ensure, 250);
            setTimeout(ensure, 450);
        }
    }
    window.daybookModalFocusText = daybookModalFocusText;
})();

(function () {
    var form = document.getElementById('daybook-entry-form');
    var saveBtn = document.getElementById('daybook-save-record-btn');
    if (!form || !saveBtn) return;
    form.addEventListener('submit', function () {
        if (saveBtn.classList.contains('is-loading')) return;
        saveBtn.classList.add('is-loading');
        saveBtn.disabled = true;
        saveBtn.setAttribute('aria-busy', 'true');
        saveBtn.setAttribute('aria-label', 'Saving…');
    });
})();

(function () {
    var projectHidden = document.getElementById('daybook_form_project_id');
    var projectSearch = document.getElementById('daybook_form_project_search');
    var projectList = document.getElementById('daybook_form_project_listbox');
    var projectWrap = projectSearch ? projectSearch.closest('.daybook-form-combo') : null;
    var projectJsonEl = document.getElementById('daybook-form-projects-json');
    var projectResetBtn = document.getElementById('daybook_form_project_reset');
    var purchaseFileHidden = document.getElementById('daybook_form_purchase_file_id');
    var purchaseFileSearch = document.getElementById('daybook_form_purchase_file_search');
    var purchaseFileList = document.getElementById('daybook_form_purchase_file_listbox');
    var purchaseFileWrap = purchaseFileSearch ? purchaseFileSearch.closest('.daybook-form-combo') : null;
    var fileResetBtn = document.getElementById('daybook_form_file_reset');
    var fileCreateBtn = document.getElementById('daybook_form_file_create');
    var purchaseFileDefaultEl = document.getElementById('daybook-form-purchase-file-default');
    var currentSaleFileRows = [];

    var partyHidden = document.getElementById('daybook_form_party_id');
    var partySearch = document.getElementById('daybook_form_party_search');
    var partyList = document.getElementById('daybook_form_party_listbox');
    var partyWrap = partySearch ? partySearch.closest('.daybook-form-combo') : null;
    var partyJsonEl = document.getElementById('daybook-form-parties-json');
    var partyCreateBtn = document.getElementById('daybook_form_party_create');
    var partyResetBtn = document.getElementById('daybook_form_party_reset');

    var subHidden = document.getElementById('daybook_form_party_sub_category_id');
    var subSearch = document.getElementById('daybook_form_party_sub_search');
    var subList = document.getElementById('daybook_form_party_sub_listbox');
    var subWrap = subSearch ? subSearch.closest('.daybook-form-combo') : null;
    var subJsonEl = document.getElementById('daybook-form-party-sub-json');
    var subResetBtn = document.getElementById('daybook_form_party_sub_reset');

    if (!projectHidden || !projectSearch || !projectList || !partyHidden || !partySearch || !partyList) return;

    function toggleResetBtn(btn, visible) {
        if (!btn) return;
        btn.classList.toggle('d-none', !visible);
        btn.setAttribute('aria-hidden', visible ? 'false' : 'true');
    }

    function syncProjectResetVisibility() {
        if (!projectResetBtn || !projectHidden) return;
        toggleResetBtn(projectResetBtn, String(projectHidden.value || '').trim() !== '');
    }

    function syncPartyResetVisibility() {
        if (!partyResetBtn || !partyHidden) return;
        toggleResetBtn(partyResetBtn, String(partyHidden.value || '').trim() !== '');
    }

    function plotBookingHiddenEl() {
        return document.getElementById('daybook_form_plot_booking_id');
    }

    function selectedSocietyBookingId() {
        var el = plotBookingHiddenEl();
        return el ? String(el.value || '').trim() : '';
    }

    function clearSocietyBookingSelection() {
        var el = plotBookingHiddenEl();
        if (el) el.value = '';
    }

    function syncFileResetVisibility() {
        if (!fileResetBtn || !purchaseFileHidden) return;
        var hasProject = projectHidden && String(projectHidden.value || '').trim() !== '';
        var hasPurchaseFile = String(purchaseFileHidden.value || '').trim() !== '';
        var hasSocietyFile = selectedSocietyBookingId() !== '';
        var hasFile = hasProject && purchaseFileSearch && !purchaseFileSearch.disabled && (hasPurchaseFile || hasSocietyFile);
        toggleResetBtn(fileResetBtn, hasFile);
    }

    function syncFileCreateVisibility() {
        if (!fileCreateBtn) return;
        var hasProject = projectHidden && String(projectHidden.value || '').trim() !== '';
        var project = hasProject
            ? formProjectRows.find(function (r) { return String(r.id) === String(projectHidden.value); })
            : null;
        var showCreate = hasProject && projectIsDha(project);
        fileCreateBtn.classList.toggle('d-none', !showCreate);
        fileCreateBtn.disabled = !showCreate;
        fileCreateBtn.setAttribute('aria-hidden', showCreate ? 'false' : 'true');
    }

    function syncSubResetVisibility() {
        if (!subResetBtn || !subHidden) return;
        toggleResetBtn(subResetBtn, String(subHidden.value || '').trim() !== '');
    }

    function syncAllFieldResetVisibility() {
        syncProjectResetVisibility();
        syncPartyResetVisibility();
        syncFileResetVisibility();
        syncFileCreateVisibility();
        syncSubResetVisibility();
    }

    window.__daybookSyncAllFieldResetVisibility = syncAllFieldResetVisibility;

    var formProjectRows = [];
    if (projectJsonEl) {
        try {
            formProjectRows = JSON.parse(projectJsonEl.textContent) || [];
        } catch (e) {
            formProjectRows = [];
        }
    }
    var formPartyRows = [];
    if (partyJsonEl) {
        try {
            formPartyRows = JSON.parse(partyJsonEl.textContent) || [];
        } catch (e) {
            formPartyRows = [];
        }
    }

    var formSubRows = [];
    if (subJsonEl && subHidden && subSearch && subList) {
        try {
            formSubRows = JSON.parse(subJsonEl.textContent) || [];
        } catch (e) {
            formSubRows = [];
        }
    }

    window.__daybookFormProjectRows = formProjectRows;
    window.__daybookFormPartyRows = formPartyRows;

    var purchaseFileDefault = '';
    if (purchaseFileDefaultEl) {
        try {
            purchaseFileDefault = JSON.parse(purchaseFileDefaultEl.textContent) || '';
        } catch (e) {
            purchaseFileDefault = '';
        }
    }

    function saleFileLabel(file) {
        if (!file) return '';
        if (file.source === 'society_booking') {
            var label = file.label || ('File #' + file.id);
            if (file.outstanding != null) {
                label += ' · Due Rs ' + Math.round(Number(file.outstanding) || 0).toLocaleString('en-PK');
            }
            return label;
        }
        var label = file.label || file.file_name || ('File #' + file.id);
        if (file.is_fully_sold) {
            label += ' — Fully Sold';
        } else if (file.remaining_label && file.remaining_label !== '—') {
            label += ' (Avail: ' + file.remaining_label + ')';
        }
        return label;
    }

    function applySocietyBookingSelection(row) {
        clearSocietyBookingSelection();
        if (purchaseFileHidden) purchaseFileHidden.value = '';
        if (!row || row.source !== 'society_booking') return;
        var bookingEl = plotBookingHiddenEl();
        if (bookingEl) bookingEl.value = String(row.id);
        if (row.party_id) {
            var partyHiddenEl = document.getElementById('daybook_form_party_id');
            var partySearchEl = document.getElementById('daybook_form_party_search');
            var partyRow = (window.__daybookFormPartyRows || []).find(function (r) {
                return String(r.id) === String(row.party_id);
            });
            if (partyHiddenEl) partyHiddenEl.value = String(row.party_id);
            if (partySearchEl && partyRow) {
                partySearchEl.value = partyRow.label || partyRow.name || '';
            }
            if (typeof window.__daybookSyncAllFieldResetVisibility === 'function') {
                window.__daybookSyncAllFieldResetVisibility();
            }
        }
    }

    function hidePurchaseFileList() {
        if (!purchaseFileList || !purchaseFileSearch) return;
        purchaseFileList.classList.add('d-none');
        purchaseFileList.setAttribute('hidden', '');
        purchaseFileSearch.setAttribute('aria-expanded', 'false');
        setComboOpen(purchaseFileWrap, false);
    }

    function showPurchaseFileList() {
        if (!purchaseFileList || !purchaseFileSearch) return;
        purchaseFileList.classList.remove('d-none');
        purchaseFileList.removeAttribute('hidden');
        purchaseFileSearch.setAttribute('aria-expanded', 'true');
        setComboOpen(purchaseFileWrap, true);
    }

    function filterSaleFileRows(q) {
        var nq = (q || '').toLowerCase();
        if (!nq) return currentSaleFileRows.slice();
        return currentSaleFileRows.filter(function (row) {
            return saleFileLabel(row).toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderPurchaseFileList(rows) {
        if (!purchaseFileList || !purchaseFileSearch || !purchaseFileHidden) return;
        purchaseFileList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = currentSaleFileRows.length ? 'No sale files match.' : 'No sale files for this project.';
            purchaseFileList.appendChild(li0);
            showPurchaseFileList();
            return;
        }
        rows.forEach(function (row) {
            var selectedPurchaseId = String(purchaseFileHidden.value || '').trim();
            var selectedBookingId = selectedSocietyBookingId();
            var isSociety = row.source === 'society_booking';
            var isFullySold = !!row.is_fully_sold;
            var isSelected = isSociety
                ? (selectedBookingId !== '' && String(row.id) === selectedBookingId)
                : (selectedPurchaseId !== '' && String(row.id) === selectedPurchaseId);
            if (isFullySold && !isSelected && !isSociety) {
                var liDisabled = document.createElement('li');
                liDisabled.setAttribute('role', 'presentation');
                liDisabled.className = 'daybook-form-combo-empty';
                liDisabled.textContent = saleFileLabel(row);
                purchaseFileList.appendChild(liDisabled);
                return;
            }
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            btn.textContent = saleFileLabel(row);
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                if (isSociety) {
                    applySocietyBookingSelection(row);
                } else {
                    clearSocietyBookingSelection();
                    purchaseFileHidden.value = String(row.id);
                }
                purchaseFileSearch.value = saleFileLabel(row);
                clearSoldAreaInputs();
                syncSaleFileMeta(currentSaleFile());
                hidePurchaseFileList();
                syncFileResetVisibility();
            });
            li.appendChild(btn);
            purchaseFileList.appendChild(li);
        });
        showPurchaseFileList();
    }

    function openFilteredPurchaseFileList() {
        if (!purchaseFileSearch || purchaseFileSearch.disabled) return;
        renderPurchaseFileList(filterSaleFileRows(purchaseFileSearch.value));
    }

    function syncPurchaseFileSelect(projectId, selectedFileId, selectedBookingId) {
        if (!purchaseFileHidden || !purchaseFileSearch) return;
        var pid = String(projectId || '').trim();
        var selected = String(selectedFileId != null ? selectedFileId : '').trim();
        var selectedBooking = String(
            selectedBookingId != null && selectedBookingId !== ''
                ? selectedBookingId
                : selectedSocietyBookingId()
        ).trim();
        hidePurchaseFileList();

        if (!pid) {
            currentSaleFileRows = [];
            purchaseFileHidden.value = '';
            clearSocietyBookingSelection();
            purchaseFileSearch.value = '';
            purchaseFileSearch.placeholder = 'Select project first…';
            purchaseFileSearch.disabled = true;
            syncSaleFileMeta(null);
            syncFileResetVisibility();
            syncFileCreateVisibility();
            return;
        }

        var project = formProjectRows.find(function (r) { return String(r.id) === pid; });
        if (project && !projectIsDha(project) && Array.isArray(project.society_sale_files)) {
            currentSaleFileRows = project.society_sale_files.slice();
        } else {
            currentSaleFileRows = (project && (project.sale_files || project.purchase_files))
                ? (project.sale_files || project.purchase_files).slice()
                : [];
            clearSocietyBookingSelection();
        }

        purchaseFileSearch.disabled = false;
        purchaseFileSearch.placeholder = currentSaleFileRows.length
            ? (project && !projectIsDha(project) ? 'Search society sales file…' : 'Search sale file…')
            : 'No sale files for this project';

        var match = null;
        if (selectedBooking) {
            match = currentSaleFileRows.find(function (f) {
                return f.source === 'society_booking' && String(f.id) === selectedBooking;
            }) || null;
        }
        if (!match && selected) {
            match = currentSaleFileRows.find(function (f) { return String(f.id) === selected; }) || null;
        }

        if (match && match.source === 'society_booking') {
            applySocietyBookingSelection(match);
            purchaseFileSearch.value = saleFileLabel(match);
        } else if (match) {
            clearSocietyBookingSelection();
            purchaseFileHidden.value = String(match.id);
            purchaseFileSearch.value = saleFileLabel(match);
        } else {
            purchaseFileHidden.value = '';
            if (!selectedBooking) clearSocietyBookingSelection();
            purchaseFileSearch.value = '';
        }

        syncSaleFileMeta(currentSaleFile());
        syncFileResetVisibility();
        syncFileCreateVisibility();
    }
    window.__daybookSyncPurchaseFileSelect = syncPurchaseFileSelect;

    /**
     * Apply Sale wizard result onto the New Entry form
     * (project, optional file + sold area, amount, description, type).
     */
    window.__daybookApplySaleToForm = function (payload) {
        payload = payload || {};
        var project = formProjectRows.find(function (r) { return String(r.id) === String(payload.projectId); });
        if (!project || !projectHidden || !projectSearch) return false;

        projectHidden.value = String(project.id);
        projectSearch.value = projectLabeledName(project);
        clearSoldAreaInputs();
        if (payload.societySaleFile && !projectIsDha(project)) {
            if (!Array.isArray(project.society_sale_files)) project.society_sale_files = [];
            var exists = project.society_sale_files.some(function (f) {
                return String(f.id) === String(payload.societySaleFile.id);
            });
            if (!exists) project.society_sale_files.push(payload.societySaleFile);
        }
        syncPurchaseFileSelect(
            project.id,
            payload.purchaseFileId || '',
            payload.plotBookingId || ''
        );
        syncProjectResetVisibility();
        if (typeof window.__daybookSyncFactoryMode === 'function') window.__daybookSyncFactoryMode();
        if (typeof window.__daybookSyncAllFieldResetVisibility === 'function') window.__daybookSyncAllFieldResetVisibility();

        var typeSelect = document.getElementById('entry_type');
        if (typeSelect) {
            typeSelect.value = payload.type || 'cash_in';
            typeSelect.dispatchEvent(new Event('change', { bubbles: true }));
        }

        if (payload.soldAreaQty != null && payload.soldAreaQty !== '') {
            var qtyEl = document.getElementById('daybook_sold_area_qty');
            var unitEl = document.getElementById('daybook_sold_area_unit');
            if (qtyEl) qtyEl.value = String(payload.soldAreaQty);
            if (unitEl && payload.soldAreaUnit) unitEl.value = String(payload.soldAreaUnit);
            syncSaleFileMeta(currentSaleFile());
        }

        if (payload.amount != null && payload.amount !== '') {
            var amountEl = document.getElementById('entry_amount');
            if (amountEl) {
                amountEl.value = String(payload.amount);
                amountEl.dispatchEvent(new Event('input', { bubbles: true }));
            }
        }

        if (payload.description != null && payload.description !== '') {
            var descEl = document.getElementById('entry_description');
            if (descEl) descEl.value = String(payload.description);
        }

        if (payload.partyId != null && payload.partyId !== '') {
            var partyHiddenEl = document.getElementById('daybook_form_party_id');
            var partySearchEl = document.getElementById('daybook_form_party_search');
            var partyRow = (window.__daybookFormPartyRows || []).find(function (r) {
                return String(r.id) === String(payload.partyId);
            });
            if (partyHiddenEl) partyHiddenEl.value = String(payload.partyId);
            if (partySearchEl && partyRow) {
                partySearchEl.value = partyRow.label || partyRow.name || '';
                partySearchEl.dispatchEvent(new Event('input', { bubbles: true }));
            }
            if (typeof window.__daybookSyncAllFieldResetVisibility === 'function') {
                window.__daybookSyncAllFieldResetVisibility();
            }
        }

        return true;
    };

    function currentSaleFile() {
        if (!projectHidden) return null;
        var pid = String(projectHidden.value || '').trim();
        if (!pid) return null;
        var bookingId = selectedSocietyBookingId();
        if (bookingId) {
            return currentSaleFileRows.find(function (f) {
                return f.source === 'society_booking' && String(f.id) === bookingId;
            }) || null;
        }
        if (!purchaseFileHidden) return null;
        var fid = String(purchaseFileHidden.value || '').trim();
        if (!fid) return null;
        return currentSaleFileRows.find(function (f) { return String(f.id) === fid; }) || null;
    }

    function syncSaleFileMeta(file) {
        var meta = document.getElementById('daybook_sale_file_meta');
        var areaWrap = document.getElementById('daybook_sold_area_wrap');
        var remainingEl = document.getElementById('daybook_sale_file_remaining');
        var totalsEl = document.getElementById('daybook_sale_file_totals');
        var statusEl = document.getElementById('daybook_sale_file_status');
        var sellersWrap = document.getElementById('daybook_sale_file_sellers_wrap');
        var sellersEl = document.getElementById('daybook_sale_file_sellers');
        var qtyInput = document.getElementById('daybook_sold_area_qty');
        if (!meta || !areaWrap) return;

        if (!file) {
            meta.classList.add('d-none');
            areaWrap.classList.add('d-none');
            if (qtyInput && !qtyInput.dataset.keepValue) {
                // leave existing edit values alone until cleared by reset
            }
            return;
        }

        if (file.source === 'society_booking') {
            meta.classList.remove('d-none');
            areaWrap.classList.add('d-none');
            clearSoldAreaInputs();
            var remLabel = document.getElementById('daybook_sale_file_remaining_label');
            var totLabel = document.getElementById('daybook_sale_file_totals_label');
            if (remLabel) remLabel.textContent = 'Outstanding:';
            if (totLabel) totLabel.textContent = 'Sale / Received:';
            if (remainingEl) remainingEl.textContent = file.remaining_label || '—';
            if (totalsEl) {
                totalsEl.textContent = (file.total_label || '—') + ' / ' + (file.sold_label || '—');
            }
            if (statusEl) statusEl.textContent = file.status || '—';
            if (sellersWrap) sellersWrap.classList.add('d-none');
            return;
        }

        var remLabelDefault = document.getElementById('daybook_sale_file_remaining_label');
        var totLabelDefault = document.getElementById('daybook_sale_file_totals_label');
        if (remLabelDefault) remLabelDefault.textContent = 'Available:';
        if (totLabelDefault) totLabelDefault.textContent = 'Total / Sold:';

        if (!file.is_file_sale) {
            meta.classList.add('d-none');
            areaWrap.classList.add('d-none');
            clearSoldAreaInputs();
            return;
        }

        meta.classList.remove('d-none');
        areaWrap.classList.remove('d-none');
        if (remainingEl) remainingEl.textContent = file.remaining_label || '—';
        if (totalsEl) {
            totalsEl.textContent = (file.total_label || '—') + ' / ' + (file.sold_label || '—');
        }
        if (statusEl) statusEl.textContent = file.status || '—';
        if (sellersWrap && sellersEl) {
            var sellers = Array.isArray(file.sellers) ? file.sellers : [];
            if (sellers.length) {
                sellersWrap.classList.remove('d-none');
                sellersEl.textContent = sellers.join(', ');
            } else {
                sellersWrap.classList.add('d-none');
                sellersEl.textContent = '—';
            }
        }
        if (file.is_fully_sold && qtyInput && !String(qtyInput.value || '').trim()) {
            qtyInput.placeholder = 'Fully sold — no further area';
            qtyInput.disabled = true;
        } else if (qtyInput) {
            qtyInput.disabled = false;
            qtyInput.placeholder = '0';
        }
    }

    function setComboOpen(wrap, open) {
        if (!wrap) return;
        wrap.classList.toggle('is-open', !!open);
        var panel = wrap.closest('.daybook-panel');
        if (!panel) return;
        if (open) {
            panel.classList.add('is-combo-open');
            return;
        }
        if (!panel.querySelector('.daybook-form-combo.is-open')) {
            panel.classList.remove('is-combo-open');
        }
    }

    function hideProjectList() {
        projectList.classList.add('d-none');
        projectList.setAttribute('hidden', '');
        projectSearch.setAttribute('aria-expanded', 'false');
        setComboOpen(projectWrap, false);
    }

    function showProjectList() {
        projectList.classList.remove('d-none');
        projectList.removeAttribute('hidden');
        projectSearch.setAttribute('aria-expanded', 'true');
        setComboOpen(projectWrap, true);
    }

    function projectIsDha(row) {
        return !!(row && (row.is_dha === true || row.is_dha === 1 || row.is_dha === '1'));
    }

    function projectLabeledName(row) {
        if (!row) return '';
        return (projectIsDha(row) ? '🟢 ' : '🟡 ') + (row.label || '');
    }

    function appendProjectNameNode(parent, row) {
        var wrap = document.createElement('span');
        wrap.className = 'project-name-with-dot';
        var dot = document.createElement('span');
        dot.className = 'project-dha-dot ' + (projectIsDha(row) ? 'is-dha' : 'is-not-dha');
        dot.setAttribute('aria-hidden', 'true');
        var text = document.createElement('span');
        text.className = 'project-name-with-dot__text';
        text.textContent = row.label || '';
        wrap.appendChild(dot);
        wrap.appendChild(text);
        parent.appendChild(wrap);
    }

    function filterProjectRows(q) {
        var nq = (q || '').toLowerCase().replace(/[🟢🟡]/g, '').trim();
        if (!nq) return formProjectRows.slice();
        return formProjectRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderProjectList(rows) {
        projectList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = formProjectRows.length ? 'No projects match.' : 'No projects yet.';
            projectList.appendChild(li0);
            showProjectList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            appendProjectNameNode(btn, row);
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                projectHidden.value = String(row.id);
                projectSearch.value = projectLabeledName(row);
                clearSoldAreaInputs();
                syncPurchaseFileSelect(row.id, '');
                hideProjectList();
                syncProjectResetVisibility();
                if (typeof window.__daybookSyncFactoryMode === 'function') window.__daybookSyncFactoryMode();
            });
            li.appendChild(btn);
            projectList.appendChild(li);
        });
        showProjectList();
    }

    function openFilteredProjectList() {
        renderProjectList(filterProjectRows(projectSearch.value));
    }

    function hidePartyFormList() {
        partyList.classList.add('d-none');
        partyList.setAttribute('hidden', '');
        partySearch.setAttribute('aria-expanded', 'false');
        setComboOpen(partyWrap, false);
    }

    function showPartyFormList() {
        partyList.classList.remove('d-none');
        partyList.removeAttribute('hidden');
        partySearch.setAttribute('aria-expanded', 'true');
        setComboOpen(partyWrap, true);
    }

    function filterPartyFormRows(q) {
        var nq = (q || '').toLowerCase();
        if (!nq) return formPartyRows.slice();
        return formPartyRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderPartyFormList(rows) {
        partyList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = formPartyRows.length ? 'No parties match.' : 'No parties yet.';
            partyList.appendChild(li0);
            showPartyFormList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                partyHidden.value = String(row.id);
                partySearch.value = row.label;
                hidePartyFormList();
                if (subHidden && subSearch) {
                    if (row.sub_category_id) {
                        var sc = formSubRows.find(function (r) { return String(r.id) === String(row.sub_category_id); });
                        if (sc) {
                            subHidden.value = String(sc.id);
                            subSearch.value = sc.label;
                        } else {
                            subHidden.value = '';
                            subSearch.value = '';
                        }
                    } else {
                        subHidden.value = '';
                        subSearch.value = '';
                    }
                    syncSubResetVisibility();
                }
                syncPartyResetVisibility();
            });
            li.appendChild(btn);
            partyList.appendChild(li);
        });
        showPartyFormList();
    }

    function openFilteredPartyFormList() {
        renderPartyFormList(filterPartyFormRows(partySearch.value));
    }

    function hideSubFormList() {
        if (!subList || !subSearch) return;
        subList.classList.add('d-none');
        subList.setAttribute('hidden', '');
        subSearch.setAttribute('aria-expanded', 'false');
        setComboOpen(subWrap, false);
    }

    function showSubFormList() {
        if (!subList || !subSearch) return;
        subList.classList.remove('d-none');
        subList.removeAttribute('hidden');
        subSearch.setAttribute('aria-expanded', 'true');
        setComboOpen(subWrap, true);
    }

    function filterSubFormRows(q) {
        var nq = (q || '').toLowerCase();
        if (!nq) return formSubRows.slice();
        return formSubRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderSubFormList(rows) {
        if (!subList || !subSearch || !subHidden) return;
        subList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = formSubRows.length ? 'No sub categories match.' : 'No sub categories yet.';
            subList.appendChild(li0);
            showSubFormList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                subHidden.value = String(row.id);
                subSearch.value = row.label;
                hideSubFormList();
                syncSubResetVisibility();
            });
            li.appendChild(btn);
            subList.appendChild(li);
        });
        showSubFormList();
    }

    function openFilteredSubFormList() {
        renderSubFormList(filterSubFormRows(subSearch.value));
    }

    (function syncOldValues() {
        if (projectHidden.value) {
            var pr = formProjectRows.find(function (r) { return String(r.id) === String(projectHidden.value); });
            if (pr) projectSearch.value = projectLabeledName(pr);
            syncPurchaseFileSelect(projectHidden.value, purchaseFileDefault);
        } else {
            syncPurchaseFileSelect('', '');
        }
        if (partyHidden.value) {
            var py = formPartyRows.find(function (r) { return String(r.id) === String(partyHidden.value); });
            if (py) partySearch.value = py.label;
        }
        if (subHidden && subHidden.value && subSearch) {
            var sb = formSubRows.find(function (r) { return String(r.id) === String(subHidden.value); });
            if (sb) subSearch.value = sb.label;
        }
        syncAllFieldResetVisibility();
        if (typeof window.__daybookSyncFactoryMode === 'function') window.__daybookSyncFactoryMode();
    })();

    if (purchaseFileHidden && purchaseFileSearch && purchaseFileList) {
        purchaseFileSearch.addEventListener('focus', function () {
            openFilteredPurchaseFileList();
        });
        purchaseFileSearch.addEventListener('input', function () {
            purchaseFileHidden.value = '';
            clearSoldAreaInputs();
            syncSaleFileMeta(null);
            syncFileResetVisibility();
            openFilteredPurchaseFileList();
        });
        purchaseFileSearch.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hidePurchaseFileList();
            }
        });
    }

    function clearSoldAreaInputs() {
        var qtyInput = document.getElementById('daybook_sold_area_qty');
        var unitSelect = document.getElementById('daybook_sold_area_unit');
        if (qtyInput) {
            qtyInput.value = '';
            qtyInput.disabled = false;
            qtyInput.placeholder = '0';
        }
        if (unitSelect) unitSelect.value = 'marla';
    }

    var soldAreaFillBtn = document.getElementById('daybook_sold_area_fill_remaining');
    if (soldAreaFillBtn) {
        soldAreaFillBtn.addEventListener('click', function () {
            var file = currentSaleFile();
            var qtyInput = document.getElementById('daybook_sold_area_qty');
            var unitSelect = document.getElementById('daybook_sold_area_unit');
            if (!file || !qtyInput || !unitSelect) return;
            if (file.is_fully_sold || !(file.remaining_marla > 0)) return;
            unitSelect.value = 'marla';
            var rem = Number(file.remaining_marla) || 0;
            qtyInput.value = String(Math.round(rem * 10000) / 10000);
            qtyInput.disabled = false;
            qtyInput.focus();
        });
    }

    projectSearch.addEventListener('focus', function () {
        openFilteredProjectList();
    });
    projectSearch.addEventListener('input', function () {
        projectHidden.value = '';
        clearSoldAreaInputs();
        syncPurchaseFileSelect('', '');
        syncProjectResetVisibility();
        openFilteredProjectList();
        if (typeof window.__daybookSyncFactoryMode === 'function') window.__daybookSyncFactoryMode();
    });
    projectSearch.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hideProjectList();
        }
    });

    partySearch.addEventListener('focus', function () {
        openFilteredPartyFormList();
    });
    partySearch.addEventListener('input', function () {
        partyHidden.value = '';
        if (subHidden && subSearch) {
            subHidden.value = '';
            subSearch.value = '';
            syncSubResetVisibility();
        }
        syncPartyResetVisibility();
        openFilteredPartyFormList();
    });
    partySearch.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hidePartyFormList();
        }
    });

    if (subHidden && subSearch && subList) {
        subSearch.addEventListener('focus', function () {
            openFilteredSubFormList();
        });
        subSearch.addEventListener('input', function () {
            subHidden.value = '';
            syncSubResetVisibility();
            openFilteredSubFormList();
        });
        subSearch.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hideSubFormList();
            }
        });
    }

    if (subResetBtn && subHidden && subSearch) {
        subResetBtn.addEventListener('click', function () {
            subHidden.value = '';
            subSearch.value = '';
            hideSubFormList();
            syncSubResetVisibility();
            subSearch.focus();
        });
    }

    if (projectResetBtn && projectHidden && projectSearch) {
        projectResetBtn.addEventListener('click', function () {
            projectHidden.value = '';
            projectSearch.value = '';
            clearSoldAreaInputs();
            syncPurchaseFileSelect('', '');
            hideProjectList();
            syncProjectResetVisibility();
            if (typeof window.__daybookSyncFactoryMode === 'function') window.__daybookSyncFactoryMode();
            projectSearch.focus();
        });
    }

    if (partyResetBtn && partyHidden && partySearch) {
        partyResetBtn.addEventListener('click', function () {
            partyHidden.value = '';
            partySearch.value = '';
            if (subHidden && subSearch) {
                subHidden.value = '';
                subSearch.value = '';
                syncSubResetVisibility();
            }
            hidePartyFormList();
            syncPartyResetVisibility();
            partySearch.focus();
        });
    }

    if (fileResetBtn && purchaseFileHidden && purchaseFileSearch) {
        fileResetBtn.addEventListener('click', function () {
            if (!purchaseFileSearch.disabled) {
                purchaseFileHidden.value = '';
                clearSocietyBookingSelection();
                purchaseFileSearch.value = '';
            }
            clearSoldAreaInputs();
            syncSaleFileMeta(null);
            hidePurchaseFileList();
            syncFileResetVisibility();
            purchaseFileSearch.focus();
        });
    }

    document.addEventListener('click', function (e) {
        if (projectWrap && !projectWrap.contains(e.target)) hideProjectList();
        if (partyWrap && !partyWrap.contains(e.target)) hidePartyFormList();
        if (subWrap && !subWrap.contains(e.target)) hideSubFormList();
        if (purchaseFileWrap && !purchaseFileWrap.contains(e.target)) hidePurchaseFileList();
    });

    window.__daybookPushPartySubCategory = function (row) {
        if (!row || row.id == null || !row.label) return;
        var nid = String(row.id);
        if (!formSubRows.some(function (r) { return String(r.id) === nid; })) {
            formSubRows.push({ id: row.id, label: row.label });
        }
        if (subHidden && subSearch) {
            subHidden.value = nid;
            subSearch.value = row.label;
            syncSubResetVisibility();
        }
        if (typeof window.__daybookPartyModalSubRowsPush === 'function') {
            window.__daybookPartyModalSubRowsPush(row);
        }
    };
})();

(function () {
    var projectFormHidden = document.getElementById('daybook_form_project_id');
    var projectFormSearch = document.getElementById('daybook_form_project_search');
    var projectFormCreateBtn = document.getElementById('daybook_form_project_create');
    var modalEl = document.getElementById('daybookCreateProjectModal');
    var nameInput = document.getElementById('daybook_modal_project_name');
    var landTypeHidden = document.getElementById('daybook_modal_project_land_type_id');
    var landTypeSearch = document.getElementById('daybook_modal_project_land_type_search');
    var landTypeList = document.getElementById('daybook_modal_project_land_type_listbox');
    var landTypesJsonEl = document.getElementById('daybook-land-types-json');
    var primaryBtn = document.getElementById('daybook_modal_project_primary');
    var primaryLabel = document.getElementById('daybook_modal_project_primary_label');
    var errEl = document.getElementById('daybook_modal_project_error');
    var token = document.querySelector('meta[name="csrf-token"]');
    if (!projectFormHidden || !projectFormSearch || !projectFormCreateBtn || !modalEl || !token || typeof bootstrap === 'undefined') return;

    var modal = bootstrap.Modal.getOrCreateInstance(modalEl, { focus: false });

    var landTypeRows = [];
    if (landTypesJsonEl) {
        try {
            landTypeRows = JSON.parse(landTypesJsonEl.textContent) || [];
        } catch (e) {
            landTypeRows = [];
        }
    }

    function hideLandTypeList() {
        if (!landTypeList) return;
        landTypeList.classList.add('d-none');
        landTypeList.setAttribute('hidden', '');
        if (landTypeSearch) landTypeSearch.setAttribute('aria-expanded', 'false');
    }

    function showLandTypeList() {
        if (!landTypeList) return;
        landTypeList.classList.remove('d-none');
        landTypeList.removeAttribute('hidden');
        if (landTypeSearch) landTypeSearch.setAttribute('aria-expanded', 'true');
    }

    function filterLandTypeRows(q) {
        var nq = (q || '').toLowerCase();
        if (!nq) return landTypeRows.slice();
        return landTypeRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderLandTypeList(rows) {
        if (!landTypeList) return;
        landTypeList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-project-lt-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = landTypeRows.length ? 'No land types match.' : 'No land types yet. Add them under Manage land types.';
            landTypeList.appendChild(li0);
            showLandTypeList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                if (landTypeHidden) landTypeHidden.value = String(row.id);
                if (landTypeSearch) landTypeSearch.value = row.label;
                hideLandTypeList();
            });
            li.appendChild(btn);
            landTypeList.appendChild(li);
        });
        showLandTypeList();
    }

    function openFilteredLandTypeList() {
        renderLandTypeList(filterLandTypeRows(landTypeSearch ? landTypeSearch.value : ''));
    }

    function clearLandTypePicker() {
        if (landTypeHidden) landTypeHidden.value = '';
        if (landTypeSearch) {
            landTypeSearch.value = '';
            landTypeSearch.setAttribute('aria-expanded', 'false');
        }
        hideLandTypeList();
    }

    function resetProjectModalFields() {
        if (nameInput) nameInput.value = '';
        clearLandTypePicker();
    }

    function clearPrimaryLoading() {
        if (!primaryBtn) return;
        primaryBtn.classList.remove('is-loading');
        primaryBtn.disabled = false;
        primaryBtn.removeAttribute('aria-busy');
    }

    function setPrimaryLoading(loading) {
        if (!primaryBtn) return;
        if (loading) {
            primaryBtn.classList.add('is-loading');
            primaryBtn.disabled = true;
            primaryBtn.setAttribute('aria-busy', 'true');
            primaryBtn.setAttribute('aria-label', 'Saving…');
        } else {
            clearPrimaryLoading();
        }
    }

    function showModalErr(msg) {
        if (!errEl) return;
        errEl.textContent = msg || '';
        errEl.classList.toggle('d-none', !msg);
    }

    function validateModal() {
        var name = (nameInput && (nameInput.value || '').trim()) || '';
        if (!name) {
            showModalErr('Please enter a project name.');
            if (nameInput && window.daybookModalFocusText) window.daybookModalFocusText(nameInput);
            return false;
        }
        if (!landTypeHidden || !landTypeHidden.value) {
            showModalErr('Please select a land type from the list.');
            if (landTypeSearch && window.daybookModalFocusText) window.daybookModalFocusText(landTypeSearch);
            openFilteredLandTypeList();
            return false;
        }
        var still = landTypeRows.some(function (r) {
            return String(r.id) === landTypeHidden.value && landTypeSearch && r.label === landTypeSearch.value;
        });
        if (!still) {
            showModalErr('Choose a valid land type from the search results.');
            if (landTypeSearch && window.daybookModalFocusText) window.daybookModalFocusText(landTypeSearch);
            openFilteredLandTypeList();
            return false;
        }
        return true;
    }

    projectFormCreateBtn.addEventListener('click', function () {
        showModalErr('');
        resetProjectModalFields();
        if (primaryLabel) primaryLabel.textContent = 'Create project';
        projectFormCreateBtn.blur();
        modal.show();
    });

    modalEl.addEventListener('shown.bs.modal', function () {
        if (nameInput && window.daybookModalFocusText) {
            window.daybookModalFocusText(nameInput, { scheduleEnsure: true });
        } else if (nameInput) {
            nameInput.focus();
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        showModalErr('');
        resetProjectModalFields();
        clearPrimaryLoading();
    });

    if (landTypeSearch && landTypeList) {
        landTypeSearch.addEventListener('focus', function () {
            openFilteredLandTypeList();
        });
        landTypeSearch.addEventListener('input', function () {
            if (landTypeHidden) {
                var still = landTypeRows.some(function (r) {
                    return String(r.id) === landTypeHidden.value && r.label === landTypeSearch.value;
                });
                if (!still) landTypeHidden.value = '';
            }
            openFilteredLandTypeList();
        });
        landTypeSearch.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hideLandTypeList();
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (!modalEl.classList.contains('show') || !landTypeList || landTypeList.classList.contains('d-none')) return;
        var ltWrap = modalEl.querySelector('.daybook-project-lt-combo');
        if (ltWrap && !ltWrap.contains(e.target)) hideLandTypeList();
    });

    modalEl.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        if (e.target && e.target.closest && e.target.closest('a')) return;
        if (primaryBtn && !primaryBtn.disabled) primaryBtn.click();
    });

    if (primaryBtn) {
        primaryBtn.addEventListener('click', function () {
            if (primaryBtn.classList.contains('is-loading')) return;
            showModalErr('');
            if (!validateModal()) return;

            var payload = {
                simple: true,
                name: (nameInput.value || '').trim(),
                land_type_id: parseInt(landTypeHidden.value, 10)
            };

            setPrimaryLoading(true);
            fetch('{{ route('projects.quick-store') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token.getAttribute('content'),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify(payload)
            })
                .then(function (res) {
                    return res.json().then(function (data) {
                        return { ok: res.ok, data: data };
                    }).catch(function () {
                        return { ok: false, data: {} };
                    });
                })
                .then(function (result) {
                    setPrimaryLoading(false);
                    if (result.ok && result.data && result.data.id) {
                        var rows = window.__daybookFormProjectRows || [];
                        var nid = String(result.data.id);
                        var row = {
                            id: result.data.id,
                            label: result.data.name,
                            is_dha: result.data.is_dha !== undefined ? !!result.data.is_dha : true,
                            purchase_files: [],
                            sale_files: [],
                            party_areas: result.data.party_areas || {},
                            parties_total_marla: result.data.parties_total_marla || 0,
                            parties_total_label: result.data.parties_total_label || ''
                        };
                        if (!rows.some(function (r) { return String(r.id) === nid; })) {
                            rows.push(row);
                        } else {
                            rows.forEach(function (r) {
                                if (String(r.id) === nid) {
                                    r.label = result.data.name;
                                    r.is_dha = row.is_dha;
                                    r.party_areas = row.party_areas;
                                    r.parties_total_marla = row.parties_total_marla;
                                    r.parties_total_label = row.parties_total_label;
                                }
                            });
                        }
                        projectFormHidden.value = nid;
                        projectFormSearch.value = (row.is_dha ? '🟢 ' : '🟡 ') + result.data.name;
                        if (typeof window.__daybookSyncPurchaseFileSelect === 'function') {
                            window.__daybookSyncPurchaseFileSelect(nid, '');
                        }
                        if (typeof window.__daybookSyncAllFieldResetVisibility === 'function') {
                            window.__daybookSyncAllFieldResetVisibility();
                        }
                        resetProjectModalFields();
                        showModalErr('');
                        modal.hide();
                    } else {
                        var msg = 'Could not create project.';
                        if (result.data && result.data.errors) {
                            var keys = Object.keys(result.data.errors);
                            if (keys.length && result.data.errors[keys[0]] && result.data.errors[keys[0]][0]) {
                                msg = result.data.errors[keys[0]][0];
                            }
                        } else if (result.data && result.data.message) {
                            msg = result.data.message;
                        }
                        showModalErr(msg);
                    }
                })
                .catch(function () {
                    setPrimaryLoading(false);
                    showModalErr('Something went wrong. Try again.');
                });
        });
    }
})();

(function () {
    var projectHidden = document.getElementById('daybook_form_project_id');
    var projectSearch = document.getElementById('daybook_form_project_search');
    var fileCreateBtn = document.getElementById('daybook_form_file_create');
    var modalEl = document.getElementById('daybookCreatePurchaseFileModal');
    var projectIdInput = document.getElementById('daybook_modal_file_project_id');
    var projectNameInput = document.getElementById('daybook_modal_file_project_name');
    var nameInput = document.getElementById('daybook_modal_file_name');
    var dateInput = document.getElementById('daybook_modal_file_date');
    var primaryBtn = document.getElementById('daybook_modal_file_primary');
    var errEl = document.getElementById('daybook_modal_file_error');
    var token = document.querySelector('meta[name="csrf-token"]');
    if (!projectHidden || !fileCreateBtn || !modalEl || !nameInput || !dateInput || !primaryBtn || !token || typeof bootstrap === 'undefined') return;

    var modal = bootstrap.Modal.getOrCreateInstance(modalEl, { focus: false });

    function showModalErr(msg) {
        if (!errEl) return;
        errEl.textContent = msg || '';
        errEl.classList.toggle('d-none', !msg);
    }

    function resetFileModalFields() {
        if (nameInput) nameInput.value = '';
        if (dateInput) dateInput.value = "{{ now()->toDateString() }}";
        if (projectIdInput) projectIdInput.value = '';
        if (projectNameInput) projectNameInput.value = '';
    }

    function clearPrimaryLoading() {
        primaryBtn.classList.remove('is-loading');
        primaryBtn.disabled = false;
        primaryBtn.removeAttribute('aria-busy');
        primaryBtn.setAttribute('aria-label', 'Create sale file');
    }

    function setPrimaryLoading(loading) {
        if (loading) {
            primaryBtn.classList.add('is-loading');
            primaryBtn.disabled = true;
            primaryBtn.setAttribute('aria-busy', 'true');
            primaryBtn.setAttribute('aria-label', 'Saving…');
        } else {
            clearPrimaryLoading();
        }
    }

    function validateModal() {
        var projectId = (projectIdInput && (projectIdInput.value || '').trim()) || '';
        if (!projectId) {
            showModalErr('Select a project first.');
            return false;
        }
        var name = (nameInput.value || '').trim();
        if (!name) {
            showModalErr('Please enter a file name.');
            if (window.daybookModalFocusText) window.daybookModalFocusText(nameInput);
            else nameInput.focus();
            return false;
        }
        if (!(dateInput.value || '').trim()) {
            showModalErr('Please select a file date.');
            dateInput.focus();
            return false;
        }
        return true;
    }

    function pushSaleFileToProject(projectId, filePayload) {
        var rows = window.__daybookFormProjectRows || [];
        var project = rows.find(function (r) { return String(r.id) === String(projectId); });
        if (!project || !filePayload || filePayload.id == null) return;
        if (!Array.isArray(project.sale_files)) project.sale_files = [];
        if (!Array.isArray(project.purchase_files)) project.purchase_files = [];
        var fid = String(filePayload.id);
        if (!project.sale_files.some(function (f) { return String(f.id) === fid; })) {
            project.sale_files.push(filePayload);
        }
        if (!project.purchase_files.some(function (f) { return String(f.id) === fid; })) {
            project.purchase_files.push({
                id: filePayload.id,
                label: filePayload.label || filePayload.file_name || ('File #' + filePayload.id)
            });
        }
    }

    fileCreateBtn.addEventListener('click', function () {
        showModalErr('');
        var pid = String(projectHidden.value || '').trim();
        if (!pid) {
            showModalErr('Select a project first.');
            return;
        }
        var rows = window.__daybookFormProjectRows || [];
        var project = rows.find(function (r) { return String(r.id) === pid; });
        if (!project) {
            showModalErr('Select a valid project first.');
            return;
        }
        resetFileModalFields();
        if (projectIdInput) projectIdInput.value = pid;
        if (projectNameInput) projectNameInput.value = project.label || (projectSearch ? projectSearch.value : '') || ('Project #' + pid);
        fileCreateBtn.blur();
        modal.show();
    });

    modalEl.addEventListener('shown.bs.modal', function () {
        if (nameInput && window.daybookModalFocusText) {
            window.daybookModalFocusText(nameInput, { scheduleEnsure: true });
        } else if (nameInput) {
            nameInput.focus();
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        showModalErr('');
        resetFileModalFields();
        clearPrimaryLoading();
    });

    modalEl.addEventListener('keydown', function (e) {
        if (e.key !== 'Enter') return;
        if (e.target && e.target.closest && e.target.closest('a')) return;
        if (primaryBtn && !primaryBtn.disabled) primaryBtn.click();
    });

    primaryBtn.addEventListener('click', function () {
        if (primaryBtn.classList.contains('is-loading')) return;
        showModalErr('');
        if (!validateModal()) return;

        var payload = {
            project_id: parseInt(projectIdInput.value, 10),
            file_name: (nameInput.value || '').trim(),
            file_date: (dateInput.value || '').trim()
        };

        setPrimaryLoading(true);
        fetch(@json(route('purchase.files.quick-store')), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token.getAttribute('content'),
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(payload)
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, data: data };
                }).catch(function () {
                    return { ok: false, data: {} };
                });
            })
            .then(function (result) {
                setPrimaryLoading(false);
                if (result.ok && result.data && result.data.id) {
                    var pid = String(payload.project_id);
                    pushSaleFileToProject(pid, result.data);
                    if (typeof window.__daybookSyncPurchaseFileSelect === 'function') {
                        window.__daybookSyncPurchaseFileSelect(pid, result.data.id);
                    }
                    if (typeof window.__daybookSyncAllFieldResetVisibility === 'function') {
                        window.__daybookSyncAllFieldResetVisibility();
                    }
                    resetFileModalFields();
                    showModalErr('');
                    modal.hide();
                } else {
                    var msg = 'Could not create sale file.';
                    if (result.data && result.data.errors) {
                        var keys = Object.keys(result.data.errors);
                        if (keys.length && result.data.errors[keys[0]] && result.data.errors[keys[0]][0]) {
                            msg = result.data.errors[keys[0]][0];
                        }
                    } else if (result.data && result.data.message) {
                        msg = result.data.message;
                    }
                    showModalErr(msg);
                }
            })
            .catch(function () {
                setPrimaryLoading(false);
                showModalErr('Something went wrong. Try again.');
            });
    });
})();

(function () {
    var partyFormHidden = document.getElementById('daybook_form_party_id');
    var partyFormSearch = document.getElementById('daybook_form_party_search');
    var partyFormCreateBtn = document.getElementById('daybook_form_party_create');
    var modalEl = document.getElementById('daybookCreatePartyModal');
    var nameInput = document.getElementById('daybook_modal_party_name');
    var subHidden = document.getElementById('daybook_modal_party_sub_category');
    var subSearch = document.getElementById('daybook_modal_party_sub_search');
    var subList = document.getElementById('daybook_party_sc_listbox');
    var subJsonEl = document.getElementById('daybook-party-sub-json');
    var phoneInput = document.getElementById('daybook_modal_party_phone');
    var cnicInput = document.getElementById('daybook_modal_party_cnic');
    var addressInput = document.getElementById('daybook_modal_party_address');
    var saveBtn = document.getElementById('daybook_modal_party_submit');
    var errEl = document.getElementById('daybook_modal_party_error');
    var token = document.querySelector('meta[name="csrf-token"]');
    var PF = window.PartyFormFields;
    if (!partyFormHidden || !partyFormSearch || !partyFormCreateBtn || !modalEl || !token || typeof bootstrap === 'undefined') return;

    if (PF) {
        PF.bindCnicInput(cnicInput);
        PF.bindPhoneInput(phoneInput, 11);
    }

    var partySubRows = [];
    if (subJsonEl) {
        try {
            partySubRows = JSON.parse(subJsonEl.textContent) || [];
        } catch (e) {
            partySubRows = [];
        }
    }

    window.__daybookPartyModalSubRowsPush = function (row) {
        if (!row || row.id == null || !row.label) return;
        var nid = String(row.id);
        if (!partySubRows.some(function (r) { return String(r.id) === nid; })) {
            partySubRows.push({ id: row.id, label: row.label });
        }
    };

    var modal = bootstrap.Modal.getOrCreateInstance(modalEl, { focus: false });

    function showPartyErr(msg) {
        if (!errEl) return;
        errEl.textContent = msg || '';
        errEl.classList.toggle('d-none', !msg);
    }

    function clearSubCategoryPicker() {
        if (subHidden) subHidden.value = '';
        if (subSearch) {
            subSearch.value = '';
            subSearch.setAttribute('aria-expanded', 'false');
        }
        hideSubList();
    }

    function clearPartyModalFields() {
        if (nameInput) nameInput.value = '';
        clearSubCategoryPicker();
        if (phoneInput) phoneInput.value = '';
        if (cnicInput) cnicInput.value = '';
        if (addressInput) addressInput.value = '';
    }

    function hideSubList() {
        if (!subList) return;
        subList.classList.add('d-none');
        subList.setAttribute('hidden', '');
        if (subSearch) subSearch.setAttribute('aria-expanded', 'false');
    }

    function showSubList() {
        if (!subList) return;
        subList.classList.remove('d-none');
        subList.removeAttribute('hidden');
        if (subSearch) subSearch.setAttribute('aria-expanded', 'true');
    }

    function norm(s) {
        return (s || '').toLowerCase();
    }

    function filterSubRows(q) {
        var nq = norm(q);
        if (!nq) return partySubRows.slice();
        return partySubRows.filter(function (row) {
            return norm(row.label).indexOf(nq) !== -1;
        });
    }

    function renderSubList(rows) {
        if (!subList) return;
        subList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-party-sc-empty';
            li0.textContent = 'No sub categories match.';
            subList.appendChild(li0);
            showSubList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                if (subHidden) subHidden.value = String(row.id);
                if (subSearch) subSearch.value = row.label;
                hideSubList();
            });
            li.appendChild(btn);
            subList.appendChild(li);
        });
        showSubList();
    }

    function openFilteredList() {
        renderSubList(filterSubRows(subSearch ? subSearch.value : ''));
    }

    if (subSearch && subList) {
        subSearch.addEventListener('focus', function () {
            openFilteredList();
        });
        subSearch.addEventListener('input', function () {
            if (subHidden) {
                var still = partySubRows.some(function (r) {
                    return String(r.id) === subHidden.value && r.label === subSearch.value;
                });
                if (!still) subHidden.value = '';
            }
            openFilteredList();
        });
        subSearch.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hideSubList();
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (!modalEl.classList.contains('show') || !subList || subList.classList.contains('d-none')) return;
        var wrap = modalEl.querySelector('.daybook-party-sc-combo');
        if (wrap && !wrap.contains(e.target)) hideSubList();
    });

    partyFormCreateBtn.addEventListener('click', function () {
        showPartyErr('');
        clearPartyModalFields();
        partyFormCreateBtn.blur();
        modal.show();
    });

    modalEl.addEventListener('shown.bs.modal', function () {
        if (nameInput && window.daybookModalFocusText) {
            window.daybookModalFocusText(nameInput, { scheduleEnsure: true });
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        showPartyErr('');
        if (saveBtn) saveBtn.disabled = false;
        clearPartyModalFields();
    });

    if (nameInput) {
        nameInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (saveBtn && !saveBtn.disabled) saveBtn.click();
            }
        });
    }

    if (saveBtn && nameInput && subHidden && subSearch) {
        saveBtn.addEventListener('click', function () {
            showPartyErr('');
            var name = (nameInput.value || '').trim();
            var subId = subHidden.value;
            var phone = (phoneInput && phoneInput.value || '').trim();
            var cnicDigitsVal = PF ? PF.cnicDigits(cnicInput && cnicInput.value) : (cnicInput && cnicInput.value || '').replace(/\D/g, '');
            var address = (addressInput && addressInput.value || '').trim();
            if (!name) {
                showPartyErr('Please enter a party name.');
                if (window.daybookModalFocusText) window.daybookModalFocusText(nameInput);
                return;
            }
            if (!subId) {
                showPartyErr('Please select a sub category.');
                if (window.daybookModalFocusText) window.daybookModalFocusText(subSearch);
                openFilteredList();
                return;
            }
            if (phone && phone.length !== 11) {
                showPartyErr('Phone must be exactly 11 digits.');
                if (window.daybookModalFocusText) window.daybookModalFocusText(phoneInput);
                return;
            }
            if (cnicDigitsVal && PF && cnicDigitsVal.length !== PF.cnicMaxDigits) {
                showPartyErr('CNIC must be 13 digits in format 23012-2321373-1.');
                if (window.daybookModalFocusText) window.daybookModalFocusText(cnicInput);
                return;
            }
            if (cnicDigitsVal && !PF && cnicDigitsVal.length !== 13) {
                showPartyErr('CNIC must be 13 digits in format 23012-2321373-1.');
                if (window.daybookModalFocusText) window.daybookModalFocusText(cnicInput);
                return;
            }
            saveBtn.disabled = true;
            fetch('{{ route('parties.quick-store') }}', {
                method: 'POST',
                headers: {
                    'Content-Type': 'application/json',
                    'Accept': 'application/json',
                    'X-CSRF-TOKEN': token.getAttribute('content'),
                    'X-Requested-With': 'XMLHttpRequest'
                },
                body: JSON.stringify({
                    name: name,
                    sub_category_id: parseInt(subId, 10),
                    phone: phone || null,
                    cnic: cnicDigitsVal || null,
                    address: address || null
                })
            })
                .then(function (res) {
                    return res.json().then(function (data) {
                        return { ok: res.ok, data: data };
                    }).catch(function () {
                        return { ok: false, data: {} };
                    });
                })
                .then(function (result) {
                    saveBtn.disabled = false;
                    if (result.ok && result.data && result.data.id) {
                        var rows = window.__daybookFormPartyRows || [];
                        var nid = String(result.data.id);
                        if (!rows.some(function (r) { return String(r.id) === nid; })) {
                            rows.push({ id: result.data.id, label: result.data.name });
                        }
                        partyFormHidden.value = nid;
                        partyFormSearch.value = result.data.name;
                        if (typeof window.__daybookProjectModalPartyRowsPush === 'function') {
                            window.__daybookProjectModalPartyRowsPush(result.data.id, result.data.name);
                        }
                        if (typeof window.__daybookSyncAllFieldResetVisibility === 'function') {
                            window.__daybookSyncAllFieldResetVisibility();
                        }
                        clearPartyModalFields();
                        showPartyErr('');
                        modal.hide();
                    } else {
                        var msg = 'Could not create party.';
                        if (result.data && result.data.errors) {
                            var parts = [];
                            Object.keys(result.data.errors).forEach(function (k) {
                                parts = parts.concat(result.data.errors[k]);
                            });
                            if (parts.length) msg = parts.join(' ');
                            else if (result.data.errors.name) msg = result.data.errors.name[0];
                            else if (result.data.errors.sub_category_id) msg = result.data.errors.sub_category_id[0];
                        } else if (result.data && result.data.message) {
                            msg = result.data.message;
                        }
                        showPartyErr(msg);
                    }
                })
                .catch(function () {
                    saveBtn.disabled = false;
                    showPartyErr('Something went wrong. Try again.');
                });
        });
    }
})();

(function () {
    var formSubCreateBtn = document.getElementById('daybook_form_party_sub_create');
    var modalEl = document.getElementById('daybookCreatePartySubCategoryModal');
    var categorySelect = document.getElementById('daybook_modal_party_sub_cat_category_id');
    var nameInput = document.getElementById('daybook_modal_party_sub_cat_name');
    var saveBtn = document.getElementById('daybook_modal_party_sub_cat_submit');
    var errEl = document.getElementById('daybook_modal_party_sub_cat_error');
    var token = document.querySelector('meta[name="csrf-token"]');
    if (!formSubCreateBtn || !modalEl || !categorySelect || !nameInput || !saveBtn || !token || typeof bootstrap === 'undefined') return;

    var modal = bootstrap.Modal.getOrCreateInstance(modalEl, { focus: false });

    function showErr(msg) {
        if (!errEl) return;
        errEl.textContent = msg || '';
        errEl.classList.toggle('d-none', !msg);
    }

    function clearFields() {
        categorySelect.value = '';
        nameInput.value = '';
        showErr('');
    }

    formSubCreateBtn.addEventListener('click', function () {
        clearFields();
        formSubCreateBtn.blur();
        modal.show();
    });

    modalEl.addEventListener('shown.bs.modal', function () {
        if (window.daybookModalFocusText) {
            window.daybookModalFocusText(nameInput, { scheduleEnsure: true });
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        saveBtn.disabled = false;
        clearFields();
    });

    if (nameInput) {
        nameInput.addEventListener('keydown', function (e) {
            if (e.key === 'Enter') {
                e.preventDefault();
                if (!saveBtn.disabled) saveBtn.click();
            }
        });
    }

    saveBtn.addEventListener('click', function () {
        showErr('');
        var categoryId = categorySelect.value;
        var name = (nameInput.value || '').trim();
        if (!categoryId) {
            showErr('Please select a party category.');
            categorySelect.focus();
            return;
        }
        if (!name) {
            showErr('Please enter a name.');
            if (window.daybookModalFocusText) window.daybookModalFocusText(nameInput);
            return;
        }
        saveBtn.disabled = true;
        fetch('{{ route('party-sub-categories.quick-store') }}', {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token.getAttribute('content'),
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({
                category_id: parseInt(categoryId, 10),
                name: name
            })
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, data: data };
                }).catch(function () {
                    return { ok: false, data: {} };
                });
            })
            .then(function (result) {
                saveBtn.disabled = false;
                if (result.ok && result.data && result.data.id) {
                    if (typeof window.__daybookPushPartySubCategory === 'function') {
                        window.__daybookPushPartySubCategory({
                            id: result.data.id,
                            label: result.data.label
                        });
                    }
                    clearFields();
                    modal.hide();
                } else {
                    var msg = 'Could not create sub category.';
                    if (result.data && result.data.errors) {
                        var parts = [];
                        Object.keys(result.data.errors).forEach(function (k) {
                            parts = parts.concat(result.data.errors[k]);
                        });
                        if (parts.length) msg = parts.join(' ');
                    } else if (result.data && result.data.message) {
                        msg = result.data.message;
                    }
                    showErr(msg);
                }
            })
            .catch(function () {
                saveBtn.disabled = false;
                showErr('Something went wrong. Try again.');
            });
    });
})();

(function () {
    var input = document.getElementById('entry_date_input');
    if (!input || typeof flatpickr === 'undefined') return;
    flatpickr(input, {
        dateFormat: 'Y-m-d',
        defaultDate: input.value || null,
        allowInput: false,
        disableMobile: true,
        clickOpens: true
    });
})();

(function () {
    var input = document.getElementById('entry_amount');
    var wordsEl = document.getElementById('entry_amount_words');
    var form = document.getElementById('daybook-entry-form');
    if (!input) return;

    /** Compact scale: cr (crore), lac, k (thousand); two decimals; no "rupees" suffix. */
    function scale2(x) {
        return (Math.round(x * 100) / 100).toFixed(2);
    }

    function compactMainLabel(intPart) {
        if (intPart < 0) return '';
        if (intPart >= 10000000) {
            return scale2(intPart / 10000000) + ' cr';
        }
        if (intPart >= 100000) {
            return scale2(intPart / 100000) + ' lac';
        }
        if (intPart >= 1000) {
            return scale2(intPart / 1000) + ' k';
        }
        return String(intPart);
    }

    function paiseLabel(p) {
        if (p <= 0) return '';
        return String(p) + (p === 1 ? ' paisa' : ' paise');
    }

    function sanitizeAmountString(raw) {
        var s = String(raw || '').replace(/,/g, '').replace(/[^\d.]/g, '');
        if (!s) return '';
        var firstDot = s.indexOf('.');
        if (firstDot === -1) {
            s = s.replace(/^0+(\d)/, '$1');
            return s;
        }
        var intp = s.slice(0, firstDot).replace(/\./g, '');
        intp = intp.replace(/^0+(\d)/, '$1');
        if (intp === '') intp = '0';
        var frac = s.slice(firstDot + 1).replace(/\./g, '').replace(/\D/g, '').slice(0, 2);
        if (frac.length === 0) return intp + '.';
        return intp + '.' + frac;
    }

    /** Indian-style grouping: last 3 digits, then groups of 2 (e.g. 12,34,567). */
    function addIndianCommas(intDigits) {
        var s = String(intDigits || '').replace(/\D/g, '');
        if (s === '') s = '0';
        s = s.replace(/^0+(?=\d)/, '') || '0';
        if (s === '0') return '0';
        if (s.length <= 3) return s;
        var last3 = s.slice(-3);
        var head = s.slice(0, -3);
        while (head.length > 2) {
            last3 = head.slice(-2) + ',' + last3;
            head = head.slice(0, -2);
        }
        if (head.length) {
            last3 = head + ',' + last3;
        }
        return last3;
    }

    /** Pretty-print amount with commas (integer part only); `sanitized` must be from sanitizeAmountString. */
    function formatIndianDisplay(sanitized) {
        if (!sanitized) return '';
        var dot = sanitized.indexOf('.');
        var intRaw = dot === -1 ? sanitized : sanitized.slice(0, dot);
        var fracRaw = dot === -1 ? '' : sanitized.slice(dot + 1);
        intRaw = intRaw.replace(/\D/g, '');
        if (intRaw === '') intRaw = '0';
        var frac = fracRaw.replace(/\D/g, '').slice(0, 2);
        var out = addIndianCommas(intRaw);
        if (dot !== -1 && frac.length > 0) return out + '.' + frac;
        if (dot !== -1 && (fracRaw.length === 0 || sanitized.endsWith('.'))) return out + '.';
        return out;
    }

    function parseAmount(s) {
        var t = sanitizeAmountString(s);
        if (!t || t === '.') return null;
        if (t.endsWith('.')) t = t.slice(0, -1);
        var v = parseFloat(t);
        if (!isFinite(v) || v < 0) return null;
        return v;
    }

    function updateWords() {
        if (!wordsEl) return;
        var v = parseAmount(input.value);
        if (v === null || input.value.trim() === '') {
            wordsEl.textContent = '';
            return;
        }
        var intPart = Math.floor(v + 1e-9);
        var dec = Math.round((v - intPart) * 100);
        if (dec >= 100) {
            intPart += 1;
            dec -= 100;
        }
        var bits = [];
        if (intPart > 0 || dec === 0) {
            bits.push(compactMainLabel(intPart));
        }
        if (dec > 0) {
            bits.push(paiseLabel(dec));
        }
        wordsEl.textContent = bits.join(', ');
    }

    input.addEventListener('keydown', function (e) {
        if (e.ctrlKey || e.metaKey || e.altKey) return;
        var k = e.key;
        if (k === 'Backspace' || k === 'Delete' || k === 'Tab' || k === 'Escape' || k === 'Enter' || k === 'ArrowLeft' || k === 'ArrowRight' || k === 'Home' || k === 'End') return;
        if (k === '.' || k === ',') {
            if (k === ',') e.preventDefault();
            if (input.value.indexOf('.') !== -1) e.preventDefault();
            return;
        }
        if (/\d/.test(k)) return;
        e.preventDefault();
    });

    input.addEventListener('input', function () {
        var cur = input.value;
        var next = sanitizeAmountString(cur);
        var display = formatIndianDisplay(next);
        if (display !== cur) {
            input.value = display;
            try {
                input.setSelectionRange(display.length, display.length);
            } catch (ignore) {}
        }
        updateWords();
    });

    input.addEventListener('paste', function (e) {
        e.preventDefault();
        var paste = (e.clipboardData || window.clipboardData).getData('text') || '';
        var next = sanitizeAmountString(paste);
        input.value = formatIndianDisplay(next);
        try {
            input.setSelectionRange(input.value.length, input.value.length);
        } catch (ignore) {}
        updateWords();
    });

    input.addEventListener('blur', function () {
        var t = sanitizeAmountString(input.value);
        if (t.endsWith('.')) t = t.slice(0, -1);
        input.value = formatIndianDisplay(t);
        updateWords();
    });

    if (form) {
        form.addEventListener('submit', function () {
            var t = sanitizeAmountString(input.value);
            if (t.endsWith('.')) t = t.slice(0, -1);
            input.value = t;
        });
    }

    (function initAmountDisplay() {
        var t = sanitizeAmountString(input.value);
        if (t) input.value = formatIndianDisplay(t);
    })();

    updateWords();
})();

(function () {
    var methodEl = document.getElementById('entry_payment_method');
    var bankRow = document.getElementById('entry_payment_bank_row');
    var accountRow = document.getElementById('entry_payment_account_row');
    var refRow = document.getElementById('entry_payment_reference_row');
    var refLabel = document.getElementById('entry_payment_reference_label');
    var refInput = document.getElementById('entry_payment_reference');
    if (!methodEl || !bankRow || !refRow) return;

    function sync() {
        var m = methodEl.value;
        var showBank = m === 'online' || m === 'cheque' || m === 'payorder' || m === 'cash_deposit';
        var showRef = m === 'online' || m === 'cheque' || m === 'payorder' || m === 'cash_deposit';
        bankRow.classList.toggle('d-none', !showBank);
        if (accountRow) accountRow.classList.toggle('d-none', !showBank);
        refRow.classList.toggle('d-none', !showRef);
        if (refLabel) {
            if (m === 'online') {
                refLabel.textContent = 'Transaction ref # (optional)';
            } else if (m === 'payorder') {
                refLabel.textContent = 'Pay order reference #';
            } else if (m === 'cash_deposit') {
                refLabel.textContent = 'Deposit reference #';
            } else {
                refLabel.textContent = 'Cheque #';
            }
        }
        if (refInput) {
            if (m === 'online') {
                refInput.placeholder = 'TID / transaction reference';
            } else if (m === 'payorder') {
                refInput.placeholder = 'Reference number';
            } else if (m === 'cash_deposit') {
                refInput.placeholder = 'Deposit slip / reference number';
            } else {
                refInput.placeholder = 'Cheque number';
            }
        }
    }

    methodEl.addEventListener('change', sync);
    sync();
})();

(function () {
    var hidden = document.getElementById('entry_payment_bank');
    var search = document.getElementById('entry_payment_bank_search');
    var list = document.getElementById('entry_payment_bank_listbox');
    var wrap = search ? search.closest('.daybook-form-combo') : null;
    var jsonEl = document.getElementById('daybook-form-banks-json');
    var methodEl = document.getElementById('entry_payment_method');
    if (!hidden || !search || !list || !jsonEl) return;

    var bankRows = [];
    try {
        bankRows = JSON.parse(jsonEl.textContent) || [];
    } catch (e) {
        bankRows = [];
    }

    function hideBankList() {
        list.classList.add('d-none');
        list.setAttribute('hidden', '');
        search.setAttribute('aria-expanded', 'false');
        if (wrap) {
            wrap.classList.remove('is-open');
            var panel = wrap.closest('.daybook-panel');
            if (panel && !panel.querySelector('.daybook-form-combo.is-open')) {
                panel.classList.remove('is-combo-open');
            }
        }
    }

    function showBankList() {
        list.classList.remove('d-none');
        list.removeAttribute('hidden');
        search.setAttribute('aria-expanded', 'true');
        if (wrap) {
            wrap.classList.add('is-open');
            var panel = wrap.closest('.daybook-panel');
            if (panel) panel.classList.add('is-combo-open');
        }
    }

    function filterBankRows(q) {
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return bankRows.slice();
        return bankRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function notifyBankChanged() {
        document.dispatchEvent(new CustomEvent('daybook:payment-bank-changed', {
            detail: { bankName: hidden.value || '' }
        }));
    }

    function renderBankList(rows) {
        list.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = bankRows.length ? 'No banks match.' : 'No banks configured.';
            list.appendChild(li0);
            showBankList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                hidden.value = row.id;
                search.value = row.label;
                hideBankList();
                notifyBankChanged();
            });
            li.appendChild(btn);
            list.appendChild(li);
        });
        showBankList();
    }

    function openFilteredBankList() {
        renderBankList(filterBankRows(search.value));
    }

    function syncBankSearchFromHidden() {
        if (!hidden.value) {
            search.value = '';
            return;
        }
        var match = bankRows.find(function (r) {
            return String(r.id) === String(hidden.value);
        });
        search.value = match ? match.label : hidden.value;
    }

    syncBankSearchFromHidden();

    search.addEventListener('focus', function () {
        openFilteredBankList();
    });
    search.addEventListener('input', function () {
        hidden.value = '';
        openFilteredBankList();
        notifyBankChanged();
    });
    search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hideBankList();
        }
    });

    document.addEventListener('click', function (e) {
        if (!wrap || wrap.contains(e.target)) return;
        hideBankList();
    });

    if (methodEl) {
        methodEl.addEventListener('change', function () {
            if (methodEl.value === 'cash' || methodEl.value === 'adjustment') {
                hidden.value = '';
                search.value = '';
                hideBankList();
                notifyBankChanged();
            }
        });
    }
})();

(function () {
    var hidden = document.getElementById('entry_payment_account_id');
    var search = document.getElementById('entry_payment_account_search');
    var list = document.getElementById('entry_payment_account_listbox');
    var wrap = search ? search.closest('.daybook-form-combo') : null;
    var resetBtn = document.getElementById('entry_payment_account_reset');
    var jsonEl = document.getElementById('daybook-form-accounts-json');
    var bankHidden = document.getElementById('entry_payment_bank');
    var bankSearch = document.getElementById('entry_payment_bank_search');
    var banksJsonEl = document.getElementById('daybook-form-banks-json');
    var methodEl = document.getElementById('entry_payment_method');
    if (!hidden || !search || !list || !jsonEl) return;

    var accountRows = [];
    var bankRows = [];
    try {
        accountRows = JSON.parse(jsonEl.textContent) || [];
    } catch (e) {
        accountRows = [];
    }
    if (banksJsonEl) {
        try {
            bankRows = JSON.parse(banksJsonEl.textContent) || [];
        } catch (e2) {
            bankRows = [];
        }
    }

    function selectedBankName() {
        return bankHidden ? String(bankHidden.value || '').trim() : '';
    }

    function selectedBankId() {
        var name = selectedBankName();
        if (!name) return null;
        var match = bankRows.find(function (r) {
            return String(r.id) === name || String(r.label) === name;
        });
        return match ? match.bank_id : null;
    }

    function hideAccountList() {
        list.classList.add('d-none');
        list.setAttribute('hidden', '');
        search.setAttribute('aria-expanded', 'false');
        if (wrap) {
            wrap.classList.remove('is-open');
            var panel = wrap.closest('.daybook-panel');
            if (panel && !panel.querySelector('.daybook-form-combo.is-open')) {
                panel.classList.remove('is-combo-open');
            }
        }
    }

    function showAccountList() {
        list.classList.remove('d-none');
        list.removeAttribute('hidden');
        search.setAttribute('aria-expanded', 'true');
        if (wrap) {
            wrap.classList.add('is-open');
            var panel = wrap.closest('.daybook-panel');
            if (panel) panel.classList.add('is-combo-open');
        }
    }

    function syncResetBtn() {
        if (!resetBtn) return;
        resetBtn.classList.toggle('d-none', !hidden.value);
    }

    function clearAccount() {
        hidden.value = '';
        search.value = '';
        hideAccountList();
        syncResetBtn();
    }

    function selectAccountRow(row) {
        if (!row || row.id == null) return;
        var nid = String(row.id);
        if (!accountRows.some(function (r) { return String(r.id) === nid; })) {
            accountRows.push({
                id: row.id,
                label: row.label,
                bank_id: row.bank_id,
                bank_name: row.bank_name || ''
            });
        }
        if (bankHidden && row.bank_name) {
            bankHidden.value = row.bank_name;
            if (bankSearch) bankSearch.value = row.bank_name;
        }
        hidden.value = nid;
        search.value = row.label || '';
        hideAccountList();
        syncResetBtn();
    }

    window.__daybookFormAccountRows = accountRows;
    window.__daybookSelectPaymentAccount = selectAccountRow;

    function accountsForSelectedBank() {
        var bankId = selectedBankId();
        if (!bankId) return [];
        return accountRows.filter(function (row) {
            return String(row.bank_id) === String(bankId);
        });
    }

    function filterAccountRows(q) {
        var rows = accountsForSelectedBank();
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return rows.slice();
        return rows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderAccountList(rows) {
        list.innerHTML = '';
        if (!selectedBankId()) {
            var liNeed = document.createElement('li');
            liNeed.className = 'daybook-form-combo-empty';
            liNeed.setAttribute('role', 'presentation');
            liNeed.textContent = 'Select a bank first.';
            list.appendChild(liNeed);
            showAccountList();
            return;
        }
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = accountsForSelectedBank().length ? 'No accounts match.' : 'No accounts for this bank.';
            list.appendChild(li0);
            showAccountList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                hidden.value = String(row.id);
                search.value = row.label;
                if (bankHidden && row.bank_name) {
                    bankHidden.value = row.bank_name;
                    if (bankSearch) bankSearch.value = row.bank_name;
                }
                hideAccountList();
                syncResetBtn();
            });
            li.appendChild(btn);
            list.appendChild(li);
        });
        showAccountList();
    }

    function openFilteredAccountList() {
        renderAccountList(filterAccountRows(search.value));
    }

    function syncAccountSearchFromHidden() {
        if (!hidden.value) {
            search.value = '';
            syncResetBtn();
            return;
        }
        var match = accountRows.find(function (r) {
            return String(r.id) === String(hidden.value);
        });
        if (!match) {
            clearAccount();
            return;
        }
        var bankId = selectedBankId();
        if (bankId && String(match.bank_id) !== String(bankId)) {
            clearAccount();
            return;
        }
        search.value = match.label;
        syncResetBtn();
    }

    syncAccountSearchFromHidden();

    search.addEventListener('focus', openFilteredAccountList);
    search.addEventListener('input', function () {
        hidden.value = '';
        syncResetBtn();
        openFilteredAccountList();
    });
    search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hideAccountList();
        }
    });

    document.addEventListener('click', function (e) {
        if (!wrap || wrap.contains(e.target)) return;
        hideAccountList();
    });

    if (resetBtn) {
        resetBtn.addEventListener('click', function () {
            clearAccount();
            search.focus();
        });
    }

    document.addEventListener('daybook:payment-bank-changed', function () {
        syncAccountSearchFromHidden();
        hideAccountList();
    });

    if (methodEl) {
        methodEl.addEventListener('change', function () {
            if (methodEl.value === 'cash' || methodEl.value === 'adjustment') {
                clearAccount();
            }
        });
    }
})();

(function () {
    var createBtn = document.getElementById('entry_payment_account_create');
    var modalEl = document.getElementById('daybookCreateAccountModal');
    var nameInput = document.getElementById('daybook_modal_account_name');
    var bankHidden = document.getElementById('daybook_modal_account_bank_id');
    var bankSearch = document.getElementById('daybook_modal_account_bank_search');
    var bankList = document.getElementById('daybook_modal_account_bank_listbox');
    var numberInput = document.getElementById('daybook_modal_account_number');
    var saveBtn = document.getElementById('daybook_modal_account_submit');
    var errEl = document.getElementById('daybook_modal_account_error');
    var banksJsonEl = document.getElementById('daybook-form-banks-json');
    var paymentBankHidden = document.getElementById('entry_payment_bank');
    var token = document.querySelector('meta[name="csrf-token"]');
    if (!createBtn || !modalEl || !nameInput || !bankHidden || !bankSearch || !bankList || !saveBtn || !token || typeof bootstrap === 'undefined') return;

    var bankRows = [];
    if (banksJsonEl) {
        try {
            bankRows = JSON.parse(banksJsonEl.textContent) || [];
        } catch (e) {
            bankRows = [];
        }
    }

    var modal = bootstrap.Modal.getOrCreateInstance(modalEl, { focus: false });
    var bankWrap = bankSearch.closest('.daybook-form-combo');

    function showErr(msg) {
        if (!errEl) return;
        errEl.textContent = msg || '';
        errEl.classList.toggle('d-none', !msg);
    }

    function hideBankList() {
        bankList.classList.add('d-none');
        bankList.setAttribute('hidden', '');
        bankSearch.setAttribute('aria-expanded', 'false');
        if (bankWrap) bankWrap.classList.remove('is-open');
    }

    function showBankList() {
        bankList.classList.remove('d-none');
        bankList.removeAttribute('hidden');
        bankSearch.setAttribute('aria-expanded', 'true');
        if (bankWrap) bankWrap.classList.add('is-open');
    }

    function filterBankRows(q) {
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return bankRows.slice();
        return bankRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderBankList(rows) {
        bankList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = bankRows.length ? 'No banks match.' : 'No banks configured.';
            bankList.appendChild(li0);
            showBankList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                bankHidden.value = String(row.bank_id || '');
                bankSearch.value = row.label || '';
                hideBankList();
            });
            li.appendChild(btn);
            bankList.appendChild(li);
        });
        showBankList();
    }

    function openFilteredBankList() {
        renderBankList(filterBankRows(bankSearch.value));
    }

    function clearModalFields() {
        nameInput.value = '';
        bankHidden.value = '';
        bankSearch.value = '';
        if (numberInput) numberInput.value = '';
        hideBankList();
        showErr('');
    }

    function prefillBankFromSettlement() {
        var bankName = paymentBankHidden ? String(paymentBankHidden.value || '').trim() : '';
        if (!bankName) return;
        var match = bankRows.find(function (r) {
            return String(r.id) === bankName || String(r.label) === bankName;
        });
        if (!match) return;
        bankHidden.value = String(match.bank_id || '');
        bankSearch.value = match.label || '';
    }

    bankSearch.addEventListener('focus', openFilteredBankList);
    bankSearch.addEventListener('input', function () {
        bankHidden.value = '';
        openFilteredBankList();
    });
    bankSearch.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hideBankList();
        }
    });

    document.addEventListener('click', function (e) {
        if (!modalEl.classList.contains('show') || !bankWrap) return;
        if (!bankWrap.contains(e.target)) hideBankList();
    });

    createBtn.addEventListener('click', function () {
        clearModalFields();
        prefillBankFromSettlement();
        createBtn.blur();
        modal.show();
    });

    modalEl.addEventListener('shown.bs.modal', function () {
        if (window.daybookModalFocusText) {
            window.daybookModalFocusText(nameInput, { scheduleEnsure: true });
        } else {
            nameInput.focus();
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        clearModalFields();
        saveBtn.disabled = false;
    });

    nameInput.addEventListener('input', function () {
        var cleaned = (nameInput.value || '').replace(/[^\p{L}\s]/gu, '');
        if (cleaned !== nameInput.value) nameInput.value = cleaned;
    });

    nameInput.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') {
            e.preventDefault();
            if (!saveBtn.disabled) saveBtn.click();
        }
    });

    saveBtn.addEventListener('click', function () {
        showErr('');
        var name = (nameInput.value || '').trim();
        var bankId = bankHidden.value;
        var accountNumber = numberInput ? (numberInput.value || '').trim() : '';
        if (!name) {
            showErr('Please enter an account name.');
            nameInput.focus();
            return;
        }
        if (!/^[\p{L}\s]+$/u.test(name)) {
            showErr('Account name may only contain letters and spaces.');
            nameInput.focus();
            return;
        }
        if (!bankId) {
            showErr('Please choose a bank.');
            bankSearch.focus();
            openFilteredBankList();
            return;
        }

        saveBtn.disabled = true;
        fetch(@json(route('accounts.quick-store')), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': token.getAttribute('content'),
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify({
                name: name,
                bank_id: parseInt(bankId, 10),
                account_number: accountNumber || null
            })
        })
            .then(function (res) {
                return res.json().then(function (data) {
                    return { ok: res.ok, status: res.status, data: data };
                }).catch(function () {
                    return { ok: false, status: 0, data: {} };
                });
            })
            .then(function (result) {
                saveBtn.disabled = false;
                if (result.ok && result.data && result.data.id) {
                    if (typeof window.__daybookSelectPaymentAccount === 'function') {
                        window.__daybookSelectPaymentAccount({
                            id: result.data.id,
                            label: result.data.label,
                            bank_id: result.data.bank_id,
                            bank_name: result.data.bank_name || ''
                        });
                    }
                    modal.hide();
                    return;
                }

                var msg = 'Could not create account.';
                if (result.data && result.data.errors) {
                    var firstKey = Object.keys(result.data.errors)[0];
                    if (firstKey && result.data.errors[firstKey] && result.data.errors[firstKey][0]) {
                        msg = result.data.errors[firstKey][0];
                    }
                } else if (result.data && result.data.message) {
                    msg = result.data.message;
                }
                showErr(msg);
            })
            .catch(function () {
                saveBtn.disabled = false;
                showErr('Could not create account.');
            });
    });
})();

/* Paid by temporarily hidden from daybook UI
(function () {
    var hidden = document.getElementById('entry_paid_by_party_id');
    var search = document.getElementById('entry_paid_by_party_search');
    var list = document.getElementById('entry_paid_by_party_listbox');
    var wrap = search ? search.closest('.daybook-form-combo') : null;
    var resetBtn = document.getElementById('entry_paid_by_party_reset');
    var jsonEl = document.getElementById('daybook-form-parties-json');
    if (!hidden || !search || !list || !jsonEl) return;

    var partyRows = [];
    try {
        partyRows = JSON.parse(jsonEl.textContent) || [];
    } catch (e) {
        partyRows = [];
    }

    function toggleReset(visible) {
        if (!resetBtn) return;
        resetBtn.classList.toggle('d-none', !visible);
        resetBtn.setAttribute('aria-hidden', visible ? 'false' : 'true');
    }

    function syncReset() {
        toggleReset(String(hidden.value || '').trim() !== '');
    }

    function hideList() {
        list.classList.add('d-none');
        list.setAttribute('hidden', '');
        search.setAttribute('aria-expanded', 'false');
    }

    function showList() {
        list.classList.remove('d-none');
        list.removeAttribute('hidden');
        search.setAttribute('aria-expanded', 'true');
    }

    function filterRows(q) {
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return partyRows.slice();
        return partyRows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderList(rows) {
        list.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = partyRows.length ? 'No parties match.' : 'No parties yet.';
            list.appendChild(li0);
            showList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            btn.textContent = row.label;
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                hidden.value = String(row.id);
                search.value = row.label;
                hideList();
                syncReset();
            });
            li.appendChild(btn);
            list.appendChild(li);
        });
        showList();
    }

    function openFiltered() {
        renderList(filterRows(search.value));
    }

    function syncFromHidden() {
        if (!hidden.value) {
            search.value = '';
            syncReset();
            return;
        }
        var match = partyRows.find(function (r) {
            return String(r.id) === String(hidden.value);
        });
        search.value = match ? match.label : '';
        if (!match) {
            hidden.value = '';
        }
        syncReset();
    }

    syncFromHidden();

    search.addEventListener('focus', openFiltered);
    search.addEventListener('input', function () {
        hidden.value = '';
        syncReset();
        openFiltered();
    });
    search.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hideList();
        }
    });

    if (resetBtn) {
        resetBtn.addEventListener('click', function () {
            hidden.value = '';
            search.value = '';
            hideList();
            syncReset();
            search.focus();
        });
    }

    document.addEventListener('click', function (e) {
        if (!wrap || wrap.contains(e.target)) return;
        if (resetBtn && resetBtn.contains(e.target)) return;
        hideList();
    });
})();
*/
(function () {
    var projectHidden = document.getElementById('daybook_form_project_id');
    var partySubWrap = document.getElementById('daybook_party_sub_category_wrap');
    var factoryWrap = document.getElementById('daybook_factory_fields');
    var constructionToggle = document.getElementById('daybook_construction_builder');
    var constructionFields = document.getElementById('daybook_construction_builder_fields');
    var subHidden = document.getElementById('daybook_factory_sub_category_id');
    var subSearch = document.getElementById('daybook_factory_sub_search');
    var subList = document.getElementById('daybook_factory_sub_listbox');
    var subWrap = subSearch ? subSearch.closest('.daybook-form-combo') : null;
    var unitInput = document.getElementById('daybook_factory_unit');
    var unitList = document.getElementById('daybook_factory_unit_listbox');
    var unitWrap = unitInput ? unitInput.closest('.daybook-form-combo') : null;
    var unitJsonEl = document.getElementById('daybook-form-units-json');
    var qtyInput = document.getElementById('daybook_factory_quantity');
    var priceInput = document.getElementById('daybook_factory_unit_price');
    var amountInput = document.getElementById('entry_amount');
    var factoryJsonEl = document.getElementById('daybook-form-factory-sub-json');
    if (!projectHidden || !factoryWrap || !subHidden || !subSearch || !subList || !qtyInput || !priceInput || !amountInput) return;

    var factorySubRows = [];
    if (factoryJsonEl) {
        try {
            factorySubRows = JSON.parse(factoryJsonEl.textContent) || [];
        } catch (e) {
            factorySubRows = [];
        }
    }

    var unitOptions = [];
    if (unitJsonEl) {
        try {
            unitOptions = JSON.parse(unitJsonEl.textContent) || [];
        } catch (e) {
            unitOptions = [];
        }
    }

    function setFactoryComboOpen(wrap, open) {
        if (!wrap) return;
        wrap.classList.toggle('is-open', !!open);
        var panel = wrap.closest('.daybook-panel');
        if (!panel) return;
        if (open) {
            panel.classList.add('is-combo-open');
            return;
        }
        if (!panel.querySelector('.daybook-form-combo.is-open')) {
            panel.classList.remove('is-combo-open');
        }
    }

    function hasProjectSelected() {
        return String(projectHidden.value || '').trim() !== '';
    }

    function isConstructionBuilderOn() {
        return !!(constructionToggle && constructionToggle.checked);
    }

    function hideFactorySubList() {
        subList.classList.add('d-none');
        subList.setAttribute('hidden', '');
        subSearch.setAttribute('aria-expanded', 'false');
        setFactoryComboOpen(subWrap, false);
    }

    function showFactorySubList() {
        subList.classList.remove('d-none');
        subList.removeAttribute('hidden');
        subSearch.setAttribute('aria-expanded', 'true');
        setFactoryComboOpen(subWrap, true);
    }

    function filterFactorySubRows(q) {
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return factorySubRows.slice();
        return factorySubRows.filter(function (row) {
            return String(row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderFactorySubList(rows) {
        subList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = factorySubRows.length ? 'No sub categories match.' : 'No sub categories yet.';
            subList.appendChild(li0);
            showFactorySubList();
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.dataset.id = String(row.id);
            btn.textContent = row.label || ('#' + row.id);
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                subHidden.value = String(row.id);
                subSearch.value = row.label || ('#' + row.id);
                hideFactorySubList();
                setUnitFromSubCategoryId(row.id, true);
            });
            li.appendChild(btn);
            subList.appendChild(li);
        });
        showFactorySubList();
    }

    function openFilteredFactorySubList() {
        renderFactorySubList(filterFactorySubRows(subSearch.value));
    }

    function syncFactoryOptionList(selectedId) {
        var selected = String(selectedId || '').trim();
        var match = selected
            ? factorySubRows.find(function (r) { return String(r.id) === selected; })
            : null;
        if (match) {
            subHidden.value = String(match.id);
            subSearch.value = match.label || ('#' + match.id);
        } else {
            subHidden.value = '';
            subSearch.value = '';
        }
    }

    function setRequired(el, on) {
        if (!el) return;
        if (on) el.setAttribute('required', '');
        else el.removeAttribute('required');
    }

    function normalizeUnsignedInt(raw) {
        var m = String(raw || '').trim().match(/^\d+/);
        var n = m ? parseInt(m[0], 10) : NaN;
        if (!isFinite(n) || n < 1) return null;
        return n;
    }

    function normalizePositiveNumber(raw) {
        var s = String(raw || '').trim();
        if (!s) return null;
        var v = parseFloat(s);
        if (!isFinite(v) || v <= 0) return null;
        return v;
    }

    function setUnitFromSubCategoryId(id, force) {
        if (!unitInput) return;
        var sid = String(id || '').trim();
        var row = factorySubRows.find(function (r) { return String(r.id) === sid; }) || null;
        var unit = row ? (row.unit || '') : '';
        if (force || String(unitInput.value || '').trim() === '') {
            unitInput.value = unit;
        }
    }

    function updateAmountFromQtyPrice() {
        if (!hasProjectSelected() || !isConstructionBuilderOn()) return;
        var q = normalizeUnsignedInt(qtyInput.value);
        var p = normalizePositiveNumber(priceInput.value);
        if (q === null || p === null) return;
        amountInput.value = (q * p).toFixed(2);
        amountInput.dispatchEvent(new Event('input', { bubbles: true }));
    }

    function enforceQtyInput() {
        if (qtyInput.value === '') return;
        var q = normalizeUnsignedInt(qtyInput.value);
        if (q === null) {
            qtyInput.value = '';
            return;
        }
        qtyInput.value = String(q);
    }

    function hideUnitList() {
        if (!unitList || !unitInput) return;
        unitList.classList.add('d-none');
        unitList.setAttribute('hidden', '');
        unitInput.setAttribute('aria-expanded', 'false');
        setFactoryComboOpen(unitWrap, false);
    }

    function showUnitList() {
        if (!unitList || !unitInput) return;
        unitList.classList.remove('d-none');
        unitList.removeAttribute('hidden');
        unitInput.setAttribute('aria-expanded', 'true');
        setFactoryComboOpen(unitWrap, true);
    }

    function filterUnitOptions(q) {
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return unitOptions.slice();
        return unitOptions.filter(function (u) {
            return String(u).toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderUnitList(rows) {
        if (!unitList) return;
        unitList.innerHTML = '';
        if (!rows.length) {
            var li0 = document.createElement('li');
            li0.className = 'daybook-form-combo-empty';
            li0.setAttribute('role', 'presentation');
            li0.textContent = unitOptions.length ? 'No units match. Type to add your own.' : 'No units configured.';
            unitList.appendChild(li0);
            showUnitList();
            return;
        }
        rows.forEach(function (u) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.textContent = String(u);
            btn.addEventListener('mousedown', function (e) {
                e.preventDefault();
            });
            btn.addEventListener('click', function () {
                unitInput.value = String(u);
                hideUnitList();
            });
            li.appendChild(btn);
            unitList.appendChild(li);
        });
        showUnitList();
    }

    function openFilteredUnitList() {
        renderUnitList(filterUnitOptions(unitInput ? unitInput.value : ''));
    }

    function clearConstructionFields() {
        hideFactorySubList();
        hideUnitList();
        if (subHidden) subHidden.value = '';
        if (subSearch) subSearch.value = '';
        if (qtyInput) qtyInput.value = '';
        if (priceInput) priceInput.value = '';
        if (unitInput) unitInput.value = '';
    }

    function syncConstructionFields() {
        var projectOn = hasProjectSelected();
        var constructionOn = projectOn && isConstructionBuilderOn();

        if (constructionFields) {
            constructionFields.classList.toggle('d-none', !constructionOn);
        }

        setRequired(subHidden, constructionOn);
        setRequired(qtyInput, constructionOn);
        setRequired(priceInput, constructionOn);
        amountInput.readOnly = false;
        amountInput.setAttribute('aria-readonly', 'false');
        subSearch.disabled = !constructionOn;
        if (unitInput) unitInput.disabled = !constructionOn;
        qtyInput.disabled = !constructionOn;
        priceInput.disabled = !constructionOn;

        if (!constructionOn) {
            clearConstructionFields();
            return;
        }

        var oldSelected = "{{ old('sub_category_id', $daybookFactorySubCategoryIdDefault ?? '') }}";
        var oldQty = "{{ old('quantity', $daybookFactoryQuantityDefault ?? '') }}";
        var oldPrice = "{{ old('unit_price', $daybookFactoryUnitPriceDefault ?? '') }}";

        var keepSelected = String(subHidden.value || '').trim() || oldSelected;
        syncFactoryOptionList(keepSelected);
        if (String(qtyInput.value || '').trim() === '' && oldQty !== '') qtyInput.value = oldQty;
        if (String(priceInput.value || '').trim() === '' && oldPrice !== '') priceInput.value = oldPrice;
        setUnitFromSubCategoryId(subHidden.value, false);
        if (String(amountInput.value || '').trim() === '') {
            updateAmountFromQtyPrice();
        }
    }

    function syncMode() {
        var projectOn = hasProjectSelected();
        factoryWrap.classList.toggle('d-none', !projectOn);
        if (partySubWrap) partySubWrap.classList.remove('d-none');

        if (!projectOn) {
            if (constructionToggle) constructionToggle.checked = false;
            syncConstructionFields();
            return;
        }

        syncConstructionFields();
    }

    window.__daybookSyncFactoryMode = syncMode;

    syncMode();

    if (constructionToggle) {
        constructionToggle.addEventListener('change', function () {
            syncConstructionFields();
        });
    }

    subSearch.addEventListener('focus', function () {
        if (subSearch.disabled) return;
        openFilteredFactorySubList();
    });
    subSearch.addEventListener('input', function () {
        subHidden.value = '';
        openFilteredFactorySubList();
    });
    subSearch.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') {
            e.stopPropagation();
            hideFactorySubList();
        }
    });

    if (unitInput && unitList) {
        unitInput.addEventListener('focus', function () {
            if (unitInput.disabled) return;
            openFilteredUnitList();
        });
        unitInput.addEventListener('input', function () {
            if (unitInput.disabled) return;
            openFilteredUnitList();
        });
        unitInput.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hideUnitList();
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (subWrap && !subWrap.contains(e.target)) hideFactorySubList();
        if (unitWrap && !unitWrap.contains(e.target)) hideUnitList();
    });

    qtyInput.addEventListener('input', function () {
        enforceQtyInput();
        updateAmountFromQtyPrice();
    });
    priceInput.addEventListener('input', function () {
        updateAmountFromQtyPrice();
    });
})();

(function () {
    var openBtn = document.getElementById('daybook_form_sale_open');
    var modalEl = document.getElementById('daybookSaleWizardModal');
    if (!openBtn || !modalEl || typeof bootstrap === 'undefined') return;

    var modal = bootstrap.Modal.getOrCreateInstance(modalEl, { focus: false });
    var csrf = document.querySelector('meta[name="csrf-token"]');
    var csrfToken = csrf ? csrf.getAttribute('content') : '';

    var step = 1;
    var selectedProject = null;
    var selectedItem = null;
    var itemRows = [];
    var fileDetails = null;
    var selectedPlotOption = null;
    var selectedDocuments = [];
    var busy = false;
    var fileDetailsUrl = @json(route('daybook.sale.file-details'));
    var fileSaleStoreUrl = @json(route('daybook.sale.file'));

    var projectHidden = document.getElementById('daybook_sale_project_id');
    var projectSearch = document.getElementById('daybook_sale_project_search');
    var projectList = document.getElementById('daybook_sale_project_listbox');
    var projectWrap = projectSearch ? projectSearch.closest('.daybook-form-combo') : null;

    var itemHidden = document.getElementById('daybook_sale_item_id');
    var itemSearch = document.getElementById('daybook_sale_item_search');
    var itemList = document.getElementById('daybook_sale_item_listbox');
    var itemWrap = itemSearch ? itemSearch.closest('.daybook-form-combo') : null;

    var partyHidden = document.getElementById('daybook_sale_party_id');
    var partySearch = document.getElementById('daybook_sale_party_search');
    var partyList = document.getElementById('daybook_sale_party_listbox');
    var partyWrap = partySearch ? partySearch.closest('.daybook-form-combo') : null;

    var errEl = document.getElementById('daybook_sale_wizard_error');
    var subtitleEl = document.getElementById('daybook_sale_wizard_subtitle');
    var step2Label = document.getElementById('daybook_sale_step2_label');
    var itemLabel = document.getElementById('daybook_sale_item_label');
    var modeBadge = document.getElementById('daybook_sale_mode_badge');
    var backBtn = document.getElementById('daybook_sale_wizard_back');
    var primaryBtn = document.getElementById('daybook_sale_wizard_primary');
    var primaryLabel = document.getElementById('daybook_sale_wizard_primary_label');

    function projectRows() {
        return Array.isArray(window.__daybookFormProjectRows) ? window.__daybookFormProjectRows : [];
    }

    function isDha(row) {
        return !!(row && (row.is_dha === true || row.is_dha === 1 || row.is_dha === '1'));
    }

    function projectLabeledName(row) {
        if (!row) return '';
        return (isDha(row) ? '🟢 ' : '🟡 ') + (row.label || '');
    }

    function appendProjectNameNode(parent, row) {
        var wrap = document.createElement('span');
        wrap.className = 'project-name-with-dot';
        var dot = document.createElement('span');
        dot.className = 'project-dha-dot ' + (isDha(row) ? 'is-dha' : 'is-not-dha');
        dot.setAttribute('aria-hidden', 'true');
        var text = document.createElement('span');
        text.className = 'project-name-with-dot__text';
        text.textContent = row.label || '';
        wrap.appendChild(dot);
        wrap.appendChild(text);
        parent.appendChild(wrap);
    }

    function setBusy(on) {
        busy = !!on;
        modalEl.classList.toggle('is-busy', busy);
        if (primaryBtn) primaryBtn.disabled = busy;
        if (backBtn) backBtn.disabled = busy || step <= 1;
    }

    function showError(msg) {
        if (!errEl) return;
        if (!msg) {
            errEl.textContent = '';
            errEl.classList.add('d-none');
            return;
        }
        errEl.textContent = msg;
        errEl.classList.remove('d-none');
    }

    function setComboOpen(wrap, open) {
        if (!wrap) return;
        wrap.classList.toggle('is-open', !!open);
    }

    function hideList(list, search, wrap) {
        if (!list || !search) return;
        list.classList.add('d-none');
        list.setAttribute('hidden', '');
        search.setAttribute('aria-expanded', 'false');
        setComboOpen(wrap, false);
    }

    function showList(list, search, wrap) {
        if (!list || !search) return;
        list.classList.remove('d-none');
        list.removeAttribute('hidden');
        search.setAttribute('aria-expanded', 'true');
        setComboOpen(wrap, true);
    }

    function resetWizard() {
        step = 1;
        selectedProject = null;
        selectedItem = null;
        itemRows = [];
        if (projectHidden) projectHidden.value = '';
        if (projectSearch) projectSearch.value = '';
        if (itemHidden) itemHidden.value = '';
        if (itemSearch) itemSearch.value = '';
        fileDetails = null;
        selectedPlotOption = null;
        clearSelectedDocuments();
        var fileAmount = document.getElementById('daybook_sale_file_amount');
        var fileNote = document.getElementById('daybook_sale_file_note');
        var eStamp = document.getElementById('daybook_sale_e_stamp_id');
        var purchaser = document.getElementById('daybook_sale_purchaser_name');
        var landOwner = document.getElementById('daybook_sale_land_owner');
        var landProvider = document.getElementById('daybook_sale_land_provider');
        var statusEl = document.getElementById('daybook_sale_status');
        var plotQty = document.getElementById('daybook_sale_plot_qty');
        var componentEl = document.getElementById('daybook_sale_component');
        var plotTypeEl = document.getElementById('daybook_sale_plot_type');
        var acre = document.getElementById('daybook_sale_plot_acre');
        var kanal = document.getElementById('daybook_sale_plot_kanal');
        var marla = document.getElementById('daybook_sale_plot_marla');
        var sqft = document.getElementById('daybook_sale_plot_sqft');
        var plotRate = document.getElementById('daybook_sale_plot_rate');
        var plotRateKanal = document.getElementById('daybook_sale_plot_rate_kanal');
        var plotRateAcre = document.getElementById('daybook_sale_plot_rate_acre');
        var plotAmount = document.getElementById('daybook_sale_plot_amount');
        if (fileAmount) fileAmount.value = '';
        if (fileNote) fileNote.value = '';
        if (eStamp) eStamp.value = '';
        if (purchaser) purchaser.value = '';
        if (landOwner) landOwner.value = '';
        if (landProvider) landProvider.value = '';
        if (statusEl) statusEl.value = 'complete';
        if (plotQty) plotQty.value = '1';
        if (componentEl) componentEl.value = '';
        if (plotTypeEl) plotTypeEl.value = '';
        if (partyHidden) partyHidden.value = '';
        if (partySearch) partySearch.value = '';
        if (acre) acre.value = '';
        if (kanal) kanal.value = '';
        if (marla) marla.value = '';
        if (sqft) sqft.value = '';
        if (plotRate) plotRate.value = '';
        if (plotRateKanal) plotRateKanal.value = '';
        if (plotRateAcre) plotRateAcre.value = '';
        if (plotAmount) plotAmount.value = '';
        updateSaleAmountWords(fileAmount);
        updateSaleAmountWords(plotAmount);
        if (typeof syncPlotSaleAmountFromRate === 'function') syncPlotSaleAmountFromRate();
        clearFileDetailsUi();
        hideList(projectList, projectSearch, projectWrap);
        hideList(itemList, itemSearch, itemWrap);
        hideList(partyList, partySearch, partyWrap);
        showError('');
        renderStep();
    }

    function saleAmountShortLabel(raw) {
        var amount = parseFloat(String(raw || '').replace(/,/g, ''));
        if (!isFinite(amount) || amount <= 0) return '';
        var intPart = Math.round(amount);
        function scale2(x) {
            return (Math.round(x * 100) / 100).toFixed(2);
        }
        if (intPart >= 10000000) return scale2(intPart / 10000000) + ' cr';
        if (intPart >= 100000) return scale2(intPart / 100000) + ' lac';
        if (intPart >= 1000) return scale2(intPart / 1000) + ' th';
        return '';
    }

    function updateSaleAmountWords(inputEl) {
        if (!inputEl) return;
        var wordsId = inputEl.id === 'daybook_sale_plot_amount'
            ? 'daybook_sale_plot_amount_words'
            : 'daybook_sale_file_amount_words';
        var wordsEl = document.getElementById(wordsId);
        if (!wordsEl) return;
        wordsEl.textContent = saleAmountShortLabel(inputEl.value);
    }

    ['daybook_sale_file_amount', 'daybook_sale_plot_amount'].forEach(function (id) {
        var el = document.getElementById(id);
        if (!el) return;
        el.addEventListener('input', function () { updateSaleAmountWords(el); });
        el.addEventListener('change', function () { updateSaleAmountWords(el); });
        updateSaleAmountWords(el);
    });

    var plotAmountManual = false;
    var plotRateSyncing = false;

    function plotAkmsNum(id) {
        var el = document.getElementById(id);
        if (!el) return 0;
        var v = String(el.value || '').trim();
        if (v === '') return 0;
        var n = parseInt(v, 10);
        return isNaN(n) || n < 0 ? 0 : n;
    }

    function plotSaleTotalMarla() {
        return plotAkmsNum('daybook_sale_plot_acre') * 160
            + plotAkmsNum('daybook_sale_plot_kanal') * 20
            + plotAkmsNum('daybook_sale_plot_marla')
            + plotAkmsNum('daybook_sale_plot_sqft') / 225;
    }

    function formatPlotSaleMarlaHint(totalMarla) {
        var eps = 1e-6;
        if (totalMarla <= eps) return 'Total land: —';
        var whole = Math.floor(totalMarla + eps);
        var a = Math.floor(whole / 160);
        var r = whole - a * 160;
        var k = Math.floor(r / 20);
        var m = r - k * 20;
        var frac = totalMarla - whole;
        if (frac < 0) frac = 0;
        var sqft = frac > eps ? Math.round(frac * 225) : 0;
        return 'Total land: A ' + a + ' — K ' + k + ' — M ' + m + ' — SQFT ' + sqft
            + '  (' + (Math.round(totalMarla * 10000) / 10000) + ' marla)';
    }

    function parsePlotRateValue(el) {
        if (!el) return NaN;
        var rate = parseFloat(String(el.value || '').replace(/,/g, ''));
        return isFinite(rate) ? rate : NaN;
    }

    function setPlotRateField(el, value) {
        if (!el) return;
        if (!isFinite(value) || value <= 0) {
            el.value = '';
            return;
        }
        el.value = (Math.round(value * 100) / 100).toFixed(2);
    }

    /** Keep per marla / kanal / acre rates aligned (1 kanal = 20 marla, 1 acre = 160 marla). */
    function syncPlotSaleRateFields(sourceUnit) {
        var marlaEl = document.getElementById('daybook_sale_plot_rate');
        var kanalEl = document.getElementById('daybook_sale_plot_rate_kanal');
        var acreEl = document.getElementById('daybook_sale_plot_rate_acre');
        if (!marlaEl) return NaN;

        var marlaRate = NaN;
        if (sourceUnit === 'kanal') {
            var kanalRate = parsePlotRateValue(kanalEl);
            marlaRate = isFinite(kanalRate) && kanalRate > 0 ? (kanalRate / 20) : NaN;
        } else if (sourceUnit === 'acre') {
            var acreRate = parsePlotRateValue(acreEl);
            marlaRate = isFinite(acreRate) && acreRate > 0 ? (acreRate / 160) : NaN;
        } else {
            marlaRate = parsePlotRateValue(marlaEl);
        }

        plotRateSyncing = true;
        try {
            if (!isFinite(marlaRate) || marlaRate <= 0) {
                if (sourceUnit !== 'marla') setPlotRateField(marlaEl, NaN);
                if (sourceUnit !== 'kanal') setPlotRateField(kanalEl, NaN);
                if (sourceUnit !== 'acre') setPlotRateField(acreEl, NaN);
                return NaN;
            }
            if (sourceUnit !== 'marla') setPlotRateField(marlaEl, marlaRate);
            if (sourceUnit !== 'kanal') setPlotRateField(kanalEl, marlaRate * 20);
            if (sourceUnit !== 'acre') setPlotRateField(acreEl, marlaRate * 160);
            return marlaRate;
        } finally {
            plotRateSyncing = false;
        }
    }

    function syncPlotSaleAmountFromRate() {
        var rateEl = document.getElementById('daybook_sale_plot_rate');
        var amountEl = document.getElementById('daybook_sale_plot_amount');
        var hintEl = document.getElementById('daybook_sale_plot_area_hint');
        var totalMarla = plotSaleTotalMarla();
        if (hintEl) hintEl.textContent = formatPlotSaleMarlaHint(totalMarla);
        if (!rateEl || !amountEl) return;
        var rate = parsePlotRateValue(rateEl);
        if (!isFinite(rate) || rate <= 0 || totalMarla <= 0) {
            if (!plotAmountManual) {
                amountEl.value = '';
                updateSaleAmountWords(amountEl);
            }
            return;
        }
        if (plotAmountManual) return;
        var amount = Math.round(totalMarla * rate * 100) / 100;
        amountEl.value = amount.toFixed(2);
        updateSaleAmountWords(amountEl);
    }

    (function bindPlotSaleRateCalc() {
        ['daybook_sale_plot_acre', 'daybook_sale_plot_kanal', 'daybook_sale_plot_marla', 'daybook_sale_plot_sqft'].forEach(function (id) {
            var el = document.getElementById(id);
            if (!el) return;
            el.addEventListener('input', function () {
                plotAmountManual = false;
                syncPlotSaleAmountFromRate();
            });
            el.addEventListener('change', function () {
                plotAmountManual = false;
                syncPlotSaleAmountFromRate();
            });
        });

        document.querySelectorAll('.daybook-sale-plot-rate').forEach(function (el) {
            el.addEventListener('input', function () {
                if (plotRateSyncing) return;
                plotAmountManual = false;
                syncPlotSaleRateFields(el.getAttribute('data-rate-unit') || 'marla');
                syncPlotSaleAmountFromRate();
            });
            el.addEventListener('change', function () {
                if (plotRateSyncing) return;
                plotAmountManual = false;
                syncPlotSaleRateFields(el.getAttribute('data-rate-unit') || 'marla');
                syncPlotSaleAmountFromRate();
            });
        });

        var amountEl = document.getElementById('daybook_sale_plot_amount');
        if (amountEl) {
            amountEl.addEventListener('input', function () {
                plotAmountManual = true;
            });
        }
    })();

    function syncModeLabels() {
        var dha = isDha(selectedProject);
        if (step2Label) step2Label.textContent = dha ? 'File' : 'Area';
        if (itemLabel) itemLabel.textContent = dha ? 'Sale file' : 'Area (optional step skipped)';
        if (modeBadge) {
            modeBadge.textContent = dha ? 'File sale (DHA)' : 'Open land sale';
            modeBadge.className = 'daybook-sale-mode-badge ' + (dha ? 'is-dha' : 'is-plot');
        }
        if (itemSearch) {
            itemSearch.placeholder = dha ? 'Search sale file…' : 'Not used for non-DHA';
        }
        // Hide step-2 chrome for non-DHA free sale
        modalEl.querySelectorAll('.daybook-sale-steps__item[data-step="2"], .daybook-sale-steps__connector').forEach(function (el, idx) {
            // Keep first connector before step 2 and step 2 itself hidden for non-DHA
            if (el.classList.contains('daybook-sale-steps__item') && el.getAttribute('data-step') === '2') {
                el.classList.toggle('d-none', !dha && !!selectedProject);
            }
        });
        var connectors = modalEl.querySelectorAll('.daybook-sale-steps__connector');
        if (connectors.length >= 1) {
            // First connector sits between 1 and 2 — hide when skipping step 2
            connectors[0].classList.toggle('d-none', !dha && !!selectedProject);
        }
    }

    function loadItemRows() {
        if (!selectedProject) {
            itemRows = [];
            return;
        }
        if (isDha(selectedProject)) {
            itemRows = (selectedProject.sale_files || selectedProject.purchase_files || []).slice();
        } else {
            itemRows = (selectedProject.plot_files || []).slice();
        }
    }

    function currentItem() {
        if (!itemHidden) return null;
        var id = String(itemHidden.value || '').trim();
        if (!id) return null;
        return itemRows.find(function (r) { return String(r.id) === id; }) || null;
    }

    function itemLabelText(row) {
        if (!row) return '';
        var base = row.label || row.file_name || row.file_number || ('#' + row.id);
        if (row.is_fully_sold) return base + ' · Fully sold';
        if (isDha(selectedProject) && row.is_file_sale === false) return base + ' · Not in File Sale';
        return base;
    }

    function syncItemMeta(row) {
        var meta = document.getElementById('daybook_sale_item_meta');
        var remainingEl = document.getElementById('daybook_sale_item_remaining');
        var totalsEl = document.getElementById('daybook_sale_item_totals');
        var statusWrap = document.getElementById('daybook_sale_item_status_wrap');
        var statusEl = document.getElementById('daybook_sale_item_status');
        if (!meta) return;
        if (!row) {
            meta.classList.add('d-none');
            return;
        }
        meta.classList.remove('d-none');
        if (remainingEl) remainingEl.textContent = row.remaining_label || '—';
        if (totalsEl) totalsEl.textContent = (row.total_label || '—') + ' / ' + (row.sold_label || '—');
        if (statusWrap && statusEl) {
            if (row.status) {
                statusWrap.classList.remove('d-none');
                statusEl.textContent = row.status;
            } else if (isDha(selectedProject)) {
                statusWrap.classList.remove('d-none');
                statusEl.textContent = row.is_file_sale ? 'In File Sale' : 'Not moved to File Sale';
            } else {
                statusWrap.classList.add('d-none');
                statusEl.textContent = '—';
            }
        }
    }

    function setText(id, value) {
        var el = document.getElementById(id);
        if (el) el.textContent = value == null || value === '' ? '—' : String(value);
    }

    function formatDocSize(bytes) {
        var n = Number(bytes) || 0;
        if (n < 1024) return n + ' B';
        if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
        return (n / (1024 * 1024)).toFixed(1) + ' MB';
    }

    function docIconClass(file) {
        var name = (file && file.name ? file.name : '').toLowerCase();
        if (/\.(png|jpe?g|webp|gif)$/.test(name)) return 'bi-file-earmark-image';
        if (/\.pdf$/.test(name)) return 'bi-file-earmark-pdf';
        if (/\.docx?$/.test(name)) return 'bi-file-earmark-word';
        return 'bi-file-earmark';
    }

    function fileIdentity(file) {
        return [file.name, file.size, file.lastModified].join('::');
    }

    function syncDocumentsInput() {
        var docsEl = document.getElementById('daybook_sale_documents');
        if (!docsEl) return;
        try {
            var dt = new DataTransfer();
            selectedDocuments.forEach(function (file) { dt.items.add(file); });
            docsEl.files = dt.files;
        } catch (e) {
            // Some browsers may not allow assigning FileList; FormData still uses selectedDocuments.
        }
    }

    function renderSelectedDocuments() {
        var listEl = document.getElementById('daybook_sale_documents_list');
        if (!listEl) return;
        listEl.innerHTML = '';
        if (!selectedDocuments.length) {
            listEl.classList.add('d-none');
            return;
        }
        listEl.classList.remove('d-none');
        selectedDocuments.forEach(function (file, index) {
            var li = document.createElement('li');
            li.className = 'daybook-sale-docs__item';

            var iconWrap = document.createElement('span');
            iconWrap.className = 'daybook-sale-docs__icon';
            iconWrap.setAttribute('aria-hidden', 'true');
            var icon = document.createElement('i');
            icon.className = 'bi ' + docIconClass(file);
            iconWrap.appendChild(icon);

            var meta = document.createElement('div');
            meta.className = 'daybook-sale-docs__meta';
            var name = document.createElement('span');
            name.className = 'daybook-sale-docs__name';
            name.textContent = file.name || ('Document ' + (index + 1));
            name.title = file.name || '';
            var size = document.createElement('span');
            size.className = 'daybook-sale-docs__size';
            size.textContent = formatDocSize(file.size);
            meta.appendChild(name);
            meta.appendChild(size);

            var removeBtn = document.createElement('button');
            removeBtn.type = 'button';
            removeBtn.className = 'daybook-sale-docs__remove';
            removeBtn.setAttribute('aria-label', 'Remove ' + (file.name || 'document'));
            removeBtn.title = 'Remove';
            removeBtn.innerHTML = '<i class="bi bi-x-lg" aria-hidden="true"></i>';
            removeBtn.addEventListener('click', function () {
                removeSelectedDocument(index);
            });

            li.appendChild(iconWrap);
            li.appendChild(meta);
            li.appendChild(removeBtn);
            listEl.appendChild(li);
        });
    }

    function clearSelectedDocuments() {
        selectedDocuments = [];
        var docsEl = document.getElementById('daybook_sale_documents');
        if (docsEl) docsEl.value = '';
        renderSelectedDocuments();
    }

    function removeSelectedDocument(index) {
        if (index < 0 || index >= selectedDocuments.length) return;
        selectedDocuments.splice(index, 1);
        syncDocumentsInput();
        renderSelectedDocuments();
    }

    function addSelectedDocuments(fileList) {
        var incoming = Array.prototype.slice.call(fileList || []);
        if (!incoming.length) return;
        var maxBytes = 10 * 1024 * 1024;
        var existing = {};
        selectedDocuments.forEach(function (f) { existing[fileIdentity(f)] = true; });
        var skipped = 0;
        incoming.forEach(function (file) {
            if (!file) return;
            if (file.size > maxBytes) {
                skipped += 1;
                return;
            }
            var key = fileIdentity(file);
            if (existing[key]) return;
            existing[key] = true;
            selectedDocuments.push(file);
        });
        syncDocumentsInput();
        renderSelectedDocuments();
        var docsEl = document.getElementById('daybook_sale_documents');
        if (docsEl) docsEl.value = '';
        if (skipped) {
            showError(skipped + ' file(s) skipped (over 10 MB).');
        } else {
            showError('');
        }
    }

    function clearFileDetailsUi() {
        setText('daybook_sale_info_total_land', '—');
        setText('daybook_sale_info_remaining', '—');
        setText('daybook_sale_info_moza', '—');
        setText('daybook_sale_info_khewat', '—');
        setText('daybook_sale_info_khatooni', '—');
        setText('daybook_sale_info_khasra', '—');
        setText('daybook_sale_selected_plot_label', '—');
        setText('daybook_sale_exemption_summary', '—');
        setText('daybook_sale_exemption_source', '—');
        setText('daybook_sale_exemption_acres', '—');
        setText('daybook_sale_exemption_land', '—');
        setText('daybook_sale_plot_calc', 'Select a plot type');
        setText('daybook_sale_plot_left_now', '—');
        setText('daybook_sale_plot_left_after', '—');
        var hint = document.getElementById('daybook_sale_plot_qty_hint');
        if (hint) hint.textContent = '';
        var optionsEl = document.getElementById('daybook_sale_plot_options');
        if (optionsEl) optionsEl.innerHTML = '';
        renderBalanceTable([]);
    }

    function formatFilesCount(value) {
        var n = Number(value);
        if (!isFinite(n)) return '0';
        var rounded = Math.round(n * 10000) / 10000;
        if (Math.abs(rounded - Math.round(rounded)) < 1e-9) return String(Math.round(rounded));
        return String(rounded);
    }

    function updateSellBalance() {
        var option = selectedPlotOption;
        var qtyEl = document.getElementById('daybook_sale_plot_qty');
        var hint = document.getElementById('daybook_sale_plot_qty_hint');
        var leftNow = Number(option && option.remaining_files != null ? option.remaining_files : 0) || 0;
        var qty = qtyEl ? (parseInt(qtyEl.value, 10) || 0) : 0;
        var leftAfter = Math.max(0, leftNow - qty);

        setText('daybook_sale_plot_left_now', option ? (option.remaining_display || formatFilesCount(leftNow)) : '—');
        setText('daybook_sale_plot_left_after', option ? formatFilesCount(leftAfter) : '—');
        setText(
            'daybook_sale_plot_calc',
            option
                ? ((option.code ? String(option.code).replace(/\./g, '') + ' · ' : '') +
                    (option.calculation_display || 'Formula on this file') +
                    (option.share_display ? ' · Share ' + option.share_display : ''))
                : 'Select a plot type'
        );

        if (hint) {
            if (!option) {
                hint.textContent = '';
            } else if (qty > leftNow) {
                hint.textContent = 'Cannot sell more than ' + (option.remaining_display || formatFilesCount(leftNow)) + ' left.';
                hint.classList.add('text-danger');
            } else {
                hint.classList.remove('text-danger');
                hint.textContent = (option.component_label || '') +
                    (option.marla_per_plot ? ' · ' + option.marla_per_plot + 'M each' : '') +
                    ' · Selling ' + formatFilesCount(qty) +
                    ' · Remaining after sale ' + formatFilesCount(leftAfter);
            }
        }
    }

    function selectPlotOption(option) {
        selectedPlotOption = option || null;
        var componentEl = document.getElementById('daybook_sale_component');
        var plotTypeEl = document.getElementById('daybook_sale_plot_type');
        var qtyEl = document.getElementById('daybook_sale_plot_qty');
        var labelEl = document.getElementById('daybook_sale_selected_plot_label');
        if (componentEl) componentEl.value = option ? (option.component_slug || '') : '';
        if (plotTypeEl) plotTypeEl.value = option ? (option.plot_slug || '') : '';
        if (labelEl) {
            labelEl.textContent = option
                ? ((option.code ? String(option.code).replace(/\./g, '') + ' ' : '') +
                    (option.label || option.plot_label || option.plot_slug || 'Plot'))
                : '—';
        }
        if (qtyEl && option) {
            var maxQty = Math.max(1, Math.floor(Number(option.remaining_files) || 0));
            qtyEl.max = String(maxQty);
            var current = parseInt(qtyEl.value, 10) || 1;
            if (current > maxQty) qtyEl.value = String(maxQty);
            if (current < 1) qtyEl.value = '1';
            qtyEl.disabled = !!option.disabled || maxQty < 1;
        } else if (qtyEl) {
            qtyEl.disabled = true;
        }
        var optionsEl = document.getElementById('daybook_sale_plot_options');
        if (optionsEl) {
            optionsEl.querySelectorAll('.daybook-sale-plot-option').forEach(function (btn) {
                var key = btn.getAttribute('data-plot-key');
                btn.classList.toggle('is-selected', !!(option && key === String(option.plot_key)));
            });
        }
        var balanceRows = document.querySelectorAll('#daybook_sale_balance_tbody tr[data-plot-key]');
        balanceRows.forEach(function (row) {
            row.classList.toggle('is-selected', !!(option && row.getAttribute('data-plot-key') === String(option.plot_key)));
        });
        updateSellBalance();
    }

    function renderBalanceTable(options) {
        var tbody = document.getElementById('daybook_sale_balance_tbody');
        if (!tbody) return;
        tbody.innerHTML = '';
        var list = Array.isArray(options) ? options : [];
        if (!list.length) {
            var emptyRow = document.createElement('tr');
            emptyRow.innerHTML = '<td colspan="5" class="text-muted small">No formula plot sizes on this file.</td>';
            tbody.appendChild(emptyRow);
            return;
        }
        list.forEach(function (option) {
            var tr = document.createElement('tr');
            tr.setAttribute('data-plot-key', option.plot_key || '');
            if (option.disabled) tr.classList.add('is-disabled');
            tr.innerHTML =
                '<td class="fw-semibold">' + (option.code ? String(option.code).replace(/\./g, '') : '—') + '</td>' +
                '<td><span class="fw-semibold">' + (option.label || option.plot_label || '—') + '</span>' +
                    '<span class="daybook-sale-balance-table__sub">' + (option.component_label || '') + '</span></td>' +
                '<td class="text-end">' + (option.available_display || '0') + '</td>' +
                '<td class="text-end">' + (option.sold_display || '—') + '</td>' +
                '<td class="text-end fw-semibold">' + (option.remaining_display || '0') + '</td>';
            if (!option.disabled) {
                tr.style.cursor = 'pointer';
                tr.addEventListener('click', function () {
                    selectPlotOption(option);
                    showError('');
                });
            }
            tbody.appendChild(tr);
        });
    }

    function renderPlotOptions(options) {
        var optionsEl = document.getElementById('daybook_sale_plot_options');
        if (!optionsEl) return;
        optionsEl.innerHTML = '';
        var list = Array.isArray(options) ? options : [];
        renderBalanceTable(list);
        if (!list.length) {
            var empty = document.createElement('div');
            empty.className = 'daybook-sale-plot-options__empty';
            empty.textContent = 'No formula plot sizes are available for this file.';
            optionsEl.appendChild(empty);
            selectPlotOption(null);
            return;
        }
        list.forEach(function (option) {
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.className = 'daybook-sale-plot-option' + (option.disabled ? ' is-disabled' : '');
            btn.setAttribute('role', 'option');
            btn.setAttribute('data-plot-key', option.plot_key || '');
            btn.disabled = !!option.disabled;
            var title = document.createElement('span');
            title.className = 'daybook-sale-plot-option__title';
            title.textContent = (option.code ? String(option.code).replace(/\./g, '') + ' · ' : '') +
                (option.label || option.plot_label || option.plot_slug || 'Plot');
            var meta = document.createElement('span');
            meta.className = 'daybook-sale-plot-option__meta';
            meta.textContent = (option.component_label || option.component_slug || '') +
                ' · Left ' + (option.remaining_display || '0') +
                (option.share_display ? ' · ' + option.share_display : '');
            btn.appendChild(title);
            btn.appendChild(meta);
            btn.addEventListener('click', function () {
                if (option.disabled) return;
                selectPlotOption(option);
                showError('');
            });
            optionsEl.appendChild(btn);
        });
        var first = list.find(function (o) { return !o.disabled; }) || null;
        selectPlotOption(first);
    }

    function applyExemptionDetails(details) {
        var exemption = details && details.exemption ? details.exemption : null;
        setText('daybook_sale_exemption_summary', exemption ? (exemption.summary || '—') : '—');
        setText(
            'daybook_sale_exemption_source',
            exemption
                ? ((exemption.source_type === 'collective' ? 'Applied on ' : '') + (exemption.source || '—'))
                : '—'
        );
        setText('daybook_sale_exemption_acres', exemption ? (exemption.acres_display || '—') : '—');
        setText('daybook_sale_exemption_land', exemption ? (exemption.total_land || '—') : '—');
    }

    function applyFileDetails(details) {
        fileDetails = details || null;
        var landOwner = document.getElementById('daybook_sale_land_owner');
        var landProvider = document.getElementById('daybook_sale_land_provider');
        if (landOwner) landOwner.value = details && details.land_owner ? details.land_owner : '';
        if (landProvider) landProvider.value = details && details.land_provider ? details.land_provider : '';
        setText('daybook_sale_info_total_land', details ? details.total_land : '—');
        setText('daybook_sale_info_remaining', details ? details.remaining_land : '—');
        setText('daybook_sale_info_moza', details ? details.moza : '—');
        setText('daybook_sale_info_khewat', details ? details.khewat_no : '—');
        setText('daybook_sale_info_khatooni', details ? details.khatooni_no : '—');
        setText('daybook_sale_info_khasra', details ? details.khasra : '—');
        applyExemptionDetails(details);
        renderPlotOptions(details ? details.plot_options : []);
    }

    function loadFileDetails() {
        if (!selectedProject || !selectedItem) {
            return Promise.reject(new Error('Select a project and file first.'));
        }
        setBusy(true);
        showError('');
        var url = fileDetailsUrl +
            '?project_id=' + encodeURIComponent(selectedProject.id) +
            '&purchase_file_id=' + encodeURIComponent(selectedItem.id);
        return fetch(url, {
            method: 'GET',
            headers: {
                'Accept': 'application/json',
                'X-Requested-With': 'XMLHttpRequest'
            }
        }).then(function (res) {
            return res.json().then(function (data) {
                return { ok: res.ok, data: data };
            });
        }).then(function (result) {
            setBusy(false);
            if (!result.ok || !result.data || !result.data.file) {
                var msg = 'Could not load file details.';
                if (result.data && result.data.errors) {
                    var key = Object.keys(result.data.errors)[0];
                    if (key && result.data.errors[key] && result.data.errors[key][0]) {
                        msg = result.data.errors[key][0];
                    }
                } else if (result.data && result.data.message) {
                    msg = result.data.message;
                }
                throw new Error(msg);
            }
            applyFileDetails(result.data.file);
            return result.data.file;
        }).catch(function (err) {
            setBusy(false);
            clearFileDetailsUi();
            fileDetails = null;
            selectedPlotOption = null;
            throw err;
        });
    }

    function syncDetailsSummaries() {
        var fileSum = document.getElementById('daybook_sale_file_summary');
        var plotSum = document.getElementById('daybook_sale_plot_summary');
        var filePanel = document.getElementById('daybook_sale_details_file');
        var plotPanel = document.getElementById('daybook_sale_details_plot');
        var dha = isDha(selectedProject);
        if (filePanel) filePanel.classList.toggle('d-none', !dha);
        if (plotPanel) plotPanel.classList.toggle('d-none', dha);
        var projName = selectedProject ? (selectedProject.label || '') : '—';
        var itemName = selectedItem ? (selectedItem.label || selectedItem.file_name || selectedItem.file_number || '') : '—';
        var avail = (fileDetails && fileDetails.remaining_land)
            ? fileDetails.remaining_land
            : (selectedItem ? (selectedItem.remaining_label || '—') : '—');
        if (fileSum) {
            fileSum.innerHTML = 'Project: <strong></strong> · File: <strong></strong> · Remaining: <strong></strong>';
            var strongs = fileSum.querySelectorAll('strong');
            if (strongs[0]) strongs[0].textContent = projName;
            if (strongs[1]) strongs[1].textContent = itemName;
            if (strongs[2]) strongs[2].textContent = avail;
        }
        if (plotSum) {
            plotSum.innerHTML = 'Project: <strong></strong> · Enter any area you want to sell';
            var ps = plotSum.querySelectorAll('strong');
            if (ps[0]) ps[0].textContent = projName;
        }
    }

    function renderStep() {
        modalEl.querySelectorAll('[data-sale-panel]').forEach(function (panel) {
            var n = parseInt(panel.getAttribute('data-sale-panel'), 10);
            panel.classList.toggle('d-none', n !== step);
        });
        modalEl.querySelectorAll('.daybook-sale-steps__item').forEach(function (el) {
            var n = parseInt(el.getAttribute('data-step'), 10);
            el.classList.toggle('is-active', n === step);
            el.classList.toggle('is-done', n < step);
        });
        if (backBtn) backBtn.disabled = busy || step <= 1;
        if (primaryLabel) {
            var dhaNow = isDha(selectedProject);
            if (step === 1) primaryLabel.textContent = 'Next';
            else if (step === 2) primaryLabel.textContent = 'Next';
            else primaryLabel.textContent = dhaNow ? 'Save file sale' : 'Save sale';
        }
        if (subtitleEl) {
            if (step === 1) subtitleEl.textContent = 'Select a project to begin.';
            else if (step === 2) subtitleEl.textContent = 'Choose a sale file for this DHA project.';
            else subtitleEl.textContent = isDha(selectedProject)
                ? 'Confirm stamp, purchaser, and formula plot size.'
                : 'Choose buyer party, enter any area (A/K/M/Sqft), and amount.';
        }
        syncModeLabels();
        syncItemMeta(selectedItem);
        syncDetailsSummaries();
    }

    function partyRows() {
        return Array.isArray(window.__daybookFormPartyRows) ? window.__daybookFormPartyRows : [];
    }

    function filterProjects(q) {
        var nq = (q || '').toLowerCase().replace(/[🟢🟡]/g, '').trim();
        var rows = projectRows();
        if (!nq) return rows.slice();
        return rows.filter(function (row) {
            return (row.label || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function filterItems(q) {
        var nq = (q || '').toLowerCase().trim();
        if (!nq) return itemRows.slice();
        return itemRows.filter(function (row) {
            var label = (row.label || row.file_name || row.file_number || '').toLowerCase();
            return label.indexOf(nq) !== -1;
        });
    }

    function filterParties(q) {
        var nq = (q || '').toLowerCase().trim();
        var rows = partyRows();
        if (!nq) return rows.slice();
        return rows.filter(function (row) {
            return (row.label || row.name || '').toLowerCase().indexOf(nq) !== -1;
        });
    }

    function renderProjectList(rows) {
        if (!projectList) return;
        projectList.innerHTML = '';
        if (!rows.length) {
            var empty = document.createElement('li');
            empty.className = 'daybook-form-combo-empty';
            empty.setAttribute('role', 'presentation');
            empty.textContent = projectRows().length ? 'No projects match.' : 'No projects yet.';
            projectList.appendChild(empty);
            showList(projectList, projectSearch, projectWrap);
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            appendProjectNameNode(btn, row);
            var hint = document.createElement('span');
            hint.className = 'daybook-sale-option-hint';
            hint.textContent = isDha(row) ? 'File sale' : 'Open land sale';
            btn.appendChild(hint);
            btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
            btn.addEventListener('click', function () {
                selectedProject = row;
                selectedItem = null;
                if (projectHidden) projectHidden.value = String(row.id);
                if (projectSearch) projectSearch.value = projectLabeledName(row);
                if (itemHidden) itemHidden.value = '';
                if (itemSearch) itemSearch.value = '';
                loadItemRows();
                hideList(projectList, projectSearch, projectWrap);
                showError('');
                syncModeLabels();
            });
            li.appendChild(btn);
            projectList.appendChild(li);
        });
        showList(projectList, projectSearch, projectWrap);
    }

    function renderItemList(rows) {
        if (!itemList) return;
        itemList.innerHTML = '';
        if (!rows.length) {
            var empty = document.createElement('li');
            empty.className = 'daybook-form-combo-empty';
            empty.setAttribute('role', 'presentation');
            empty.textContent = itemRows.length
                ? 'No matches.'
                : (isDha(selectedProject) ? 'No purchase files on this project.' : 'No available plots on this project. Import or create plots first.');
            itemList.appendChild(empty);
            showList(itemList, itemSearch, itemWrap);
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            var disabled = !!row.is_fully_sold || (isDha(selectedProject) && row.is_file_sale === false);
            if (disabled) btn.classList.add('is-disabled');
            btn.textContent = itemLabelText(row);
            btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
            btn.addEventListener('click', function () {
                if (row.is_fully_sold) {
                    showError('This item is fully sold.');
                    return;
                }
                if (isDha(selectedProject) && row.is_file_sale === false) {
                    showError('Move this file to File Sale first before recording a file sale here.');
                    return;
                }
                selectedItem = row;
                if (itemHidden) itemHidden.value = String(row.id);
                if (itemSearch) itemSearch.value = row.label || row.file_name || row.file_number || '';
                hideList(itemList, itemSearch, itemWrap);
                showError('');
                syncItemMeta(row);
            });
            li.appendChild(btn);
            itemList.appendChild(li);
        });
        showList(itemList, itemSearch, itemWrap);
    }

    function renderPartyList(rows) {
        if (!partyList) return;
        partyList.innerHTML = '';
        if (!rows.length) {
            var empty = document.createElement('li');
            empty.className = 'daybook-form-combo-empty';
            empty.setAttribute('role', 'presentation');
            empty.textContent = partyRows().length ? 'No parties match.' : 'No parties yet.';
            partyList.appendChild(empty);
            showList(partyList, partySearch, partyWrap);
            return;
        }
        rows.forEach(function (row) {
            var li = document.createElement('li');
            li.setAttribute('role', 'none');
            var btn = document.createElement('button');
            btn.type = 'button';
            btn.setAttribute('role', 'option');
            btn.textContent = row.label || row.name || ('#' + row.id);
            btn.addEventListener('mousedown', function (e) { e.preventDefault(); });
            btn.addEventListener('click', function () {
                if (partyHidden) partyHidden.value = String(row.id);
                if (partySearch) partySearch.value = row.label || row.name || '';
                hideList(partyList, partySearch, partyWrap);
                showError('');
            });
            li.appendChild(btn);
            partyList.appendChild(li);
        });
        showList(partyList, partySearch, partyWrap);
    }

    function goNext() {
        showError('');
        if (step === 1) {
            if (!selectedProject && projectHidden && projectHidden.value) {
                selectedProject = projectRows().find(function (r) { return String(r.id) === String(projectHidden.value); }) || null;
            }
            if (!selectedProject) {
                showError('Select a project first.');
                return;
            }
            selectedItem = null;
            if (itemHidden) itemHidden.value = '';
            if (itemSearch) itemSearch.value = '';
            syncItemMeta(null);

            // Non-DHA: skip file/plot pick — sell any area you enter
            if (!isDha(selectedProject)) {
                var acreEl = document.getElementById('daybook_sale_plot_acre');
                var kanalEl = document.getElementById('daybook_sale_plot_kanal');
                var marlaEl = document.getElementById('daybook_sale_plot_marla');
                var sqftEl = document.getElementById('daybook_sale_plot_sqft');
                var rateEl = document.getElementById('daybook_sale_plot_rate');
                var rateKanalEl = document.getElementById('daybook_sale_plot_rate_kanal');
                var rateAcreEl = document.getElementById('daybook_sale_plot_rate_acre');
                var amountEl = document.getElementById('daybook_sale_plot_amount');
                if (acreEl) acreEl.value = '';
                if (kanalEl) kanalEl.value = '';
                if (marlaEl) marlaEl.value = '';
                if (sqftEl) sqftEl.value = '';
                if (rateEl) rateEl.value = '';
                if (rateKanalEl) rateKanalEl.value = '';
                if (rateAcreEl) rateAcreEl.value = '';
                if (amountEl) amountEl.value = '';
                plotAmountManual = false;
                syncPlotSaleAmountFromRate();
                step = 3;
                renderStep();
                return;
            }

            loadItemRows();
            step = 2;
            renderStep();
            return;
        }
        if (step === 2) {
            selectedItem = currentItem() || selectedItem;
            if (!selectedItem) {
                showError('Select a sale file.');
                return;
            }
            if (selectedItem.is_fully_sold) {
                showError('This item is fully sold.');
                return;
            }
            if (selectedItem.is_file_sale === false) {
                showError('Move this file to File Sale first before recording a file sale here.');
                return;
            }
            loadFileDetails().then(function () {
                step = 3;
                renderStep();
            }).catch(function (err) {
                showError((err && err.message) ? err.message : 'Could not load file details.');
            });
            return;
        }
        if (step === 3) {
            if (isDha(selectedProject)) {
                saveFileSale();
            } else {
                savePlotSale();
            }
        }
    }

    function goBack() {
        showError('');
        if (step <= 1) return;
        // Non-DHA: details → project (skip hidden step 2)
        if (!isDha(selectedProject) && step === 3) {
            step = 1;
            renderStep();
            return;
        }
        step -= 1;
        renderStep();
    }

    function saveFileSale() {
        var eStampEl = document.getElementById('daybook_sale_e_stamp_id');
        var purchaserEl = document.getElementById('daybook_sale_purchaser_name');
        var amountEl = document.getElementById('daybook_sale_file_amount');
        var noteEl = document.getElementById('daybook_sale_file_note');
        var statusEl = document.getElementById('daybook_sale_status');
        var qtyEl = document.getElementById('daybook_sale_plot_qty');
        var eStamp = eStampEl ? eStampEl.value.trim() : '';
        var purchaser = purchaserEl ? purchaserEl.value.trim() : '';
        var amount = amountEl ? parseFloat(amountEl.value) : 0;
        var qty = qtyEl ? parseInt(qtyEl.value, 10) || 0 : 0;
        var status = statusEl ? statusEl.value : 'complete';
        var note = noteEl && noteEl.value ? noteEl.value.trim() : '';

        var landOwnerEl = document.getElementById('daybook_sale_land_owner');
        var landProviderEl = document.getElementById('daybook_sale_land_provider');
        var landOwner = landOwnerEl ? landOwnerEl.value.trim() : '';
        var landProvider = landProviderEl ? landProviderEl.value.trim() : '';

        if (!selectedPlotOption) {
            showError('Select a plot size from the available formula options.');
            return;
        }
        if (!(qty >= 1)) {
            showError('Enter a plot quantity of at least 1.');
            return;
        }
        var maxQty = Math.floor(Number(selectedPlotOption.remaining_files) || 0);
        if (qty > maxQty) {
            showError('Only ' + (selectedPlotOption.remaining_display || maxQty) + ' available for this plot size.');
            return;
        }
        if (!(amount > 0)) {
            showError('Enter a sale amount greater than zero.');
            return;
        }

        var formData = new FormData();
        formData.append('project_id', String(selectedProject.id));
        formData.append('purchase_file_id', String(selectedItem.id));
        formData.append('e_stamp_id', eStamp);
        formData.append('purchaser_name', purchaser);
        formData.append('land_owner', landOwner);
        formData.append('land_provider', landProvider);
        formData.append('component', selectedPlotOption.component_slug || '');
        formData.append('plot_type', selectedPlotOption.plot_slug || '');
        formData.append('plot_quantity', String(qty));
        formData.append('total_amount', String(amount));
        formData.append('status', status);
        if (note) formData.append('notes', note);
        selectedDocuments.forEach(function (file, index) {
            formData.append('documents[' + index + ']', file, file.name || ('document-' + (index + 1)));
        });

        setBusy(true);
        showError('');
        fetch(fileSaleStoreUrl, {
            method: 'POST',
            headers: {
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: formData
        }).then(function (res) {
            return res.json().then(function (data) {
                return { ok: res.ok, status: res.status, data: data };
            }).catch(function () {
                return { ok: res.ok, status: res.status, data: null };
            });
        }).then(function (result) {
            setBusy(false);
            if (!result.ok) {
                var msg = 'Could not save file sale.';
                if (result.data && result.data.errors) {
                    var firstKey = Object.keys(result.data.errors)[0];
                    if (firstKey && result.data.errors[firstKey] && result.data.errors[firstKey][0]) {
                        msg = result.data.errors[firstKey][0];
                    }
                } else if (result.data && result.data.message) {
                    msg = result.data.message;
                } else if (result.status === 413) {
                    msg = 'Upload too large for the server. Try fewer or smaller documents.';
                }
                showError(msg);
                return;
            }

            if (result.data && result.data.sale_file && selectedProject) {
                var updated = result.data.sale_file;
                var lists = [selectedProject.sale_files, selectedProject.purchase_files];
                lists.forEach(function (list) {
                    if (!Array.isArray(list)) return;
                    var idx = list.findIndex(function (f) { return String(f.id) === String(updated.id); });
                    if (idx >= 0) list[idx] = Object.assign({}, list[idx], updated);
                });
                selectedItem = Object.assign({}, selectedItem, updated);
                if (Array.isArray(window.__daybookFormProjectRows)) {
                    var prow = window.__daybookFormProjectRows.find(function (r) {
                        return String(r.id) === String(selectedProject.id);
                    });
                    if (prow) {
                        ['sale_files', 'purchase_files'].forEach(function (key) {
                            if (!Array.isArray(prow[key])) return;
                            var i = prow[key].findIndex(function (f) { return String(f.id) === String(updated.id); });
                            if (i >= 0) prow[key][i] = Object.assign({}, prow[key][i], updated);
                        });
                    }
                }
            }

            var record = result.data && result.data.record ? result.data.record : null;
            var plotLabel = selectedPlotOption.label || selectedPlotOption.plot_label || '';
            var areaLabel = record && record.land_area_label ? record.land_area_label : '';
            var desc = note || (
                'File sale — ' + (selectedItem.label || selectedItem.file_name || '') +
                (purchaser ? ' · ' + purchaser : '') +
                (plotLabel ? ' · ' + plotLabel + (qty > 1 ? ' ×' + qty : '') : '') +
                (areaLabel ? ' · ' + areaLabel : '') +
                (eStamp ? ' · Letter ' + eStamp : '')
            );

            var applied = typeof window.__daybookApplySaleToForm === 'function' && window.__daybookApplySaleToForm({
                projectId: selectedProject.id,
                purchaseFileId: selectedItem.id,
                amount: amount.toFixed(2),
                description: desc,
                type: 'cash_in'
            });
            if (!applied) {
                showError('Sale saved, but could not fill the entry form.');
                return;
            }
            clearSelectedDocuments();
            modal.hide();
            var amountField = document.getElementById('entry_amount');
            if (amountField) amountField.focus();
        }).catch(function () {
            setBusy(false);
            showError('Network error while saving file sale.');
        });
    }

    function savePlotSale() {
        var acreEl = document.getElementById('daybook_sale_plot_acre');
        var kanalEl = document.getElementById('daybook_sale_plot_kanal');
        var marlaEl = document.getElementById('daybook_sale_plot_marla');
        var sqftEl = document.getElementById('daybook_sale_plot_sqft');
        var amountEl = document.getElementById('daybook_sale_plot_amount');
        var partyId = partyHidden ? String(partyHidden.value || '').trim() : '';
        var acre = acreEl ? parseInt(acreEl.value, 10) || 0 : 0;
        var kanal = kanalEl ? parseInt(kanalEl.value, 10) || 0 : 0;
        var marla = marlaEl ? parseInt(marlaEl.value, 10) || 0 : 0;
        var sqft = sqftEl ? parseInt(sqftEl.value, 10) || 0 : 0;
        var amount = amountEl ? parseFloat(amountEl.value) : 0;
        if (!partyId) {
            showError('Select a buyer party.');
            if (partySearch) partySearch.focus();
            return;
        }
        if (acre + kanal + marla + sqft <= 0) {
            showError('Enter at least one positive area value (acre, kanal, marla, or sq ft).');
            return;
        }
        if (!(amount > 0)) {
            showError('Enter a sale amount greater than zero.');
            return;
        }

        var body = {
            project_id: selectedProject.id,
            party_id: parseInt(partyId, 10),
            area_acre: acre,
            area_kanal: kanal,
            area_marla: marla,
            area_sqft: sqft,
            total_amount: amount,
            booking_date: (function () {
                var dateInput = document.getElementById('entry_date');
                return dateInput && dateInput.value ? dateInput.value : null;
            })()
        };

        setBusy(true);
        showError('');
        fetch(@json(route('daybook.sale.plot')), {
            method: 'POST',
            headers: {
                'Content-Type': 'application/json',
                'Accept': 'application/json',
                'X-CSRF-TOKEN': csrfToken,
                'X-Requested-With': 'XMLHttpRequest'
            },
            body: JSON.stringify(body)
        }).then(function (res) {
            return res.json().then(function (data) {
                return { ok: res.ok, status: res.status, data: data };
            });
        }).then(function (result) {
            setBusy(false);
            if (!result.ok) {
                var msg = 'Could not save sale.';
                if (result.data && result.data.errors) {
                    var firstKey = Object.keys(result.data.errors)[0];
                    if (firstKey && result.data.errors[firstKey] && result.data.errors[firstKey][0]) {
                        msg = result.data.errors[firstKey][0];
                    }
                } else if (result.data && result.data.message) {
                    msg = result.data.message;
                }
                showError(msg);
                return;
            }

            var saleInfo = result.data && result.data.sale ? result.data.sale : {};
            var partyRow = partyRows().find(function (r) { return String(r.id) === String(partyId); });
            var partyName = partyRow
                ? (partyRow.label || partyRow.name || '')
                : (partySearch ? String(partySearch.value || '').trim() : '');
            var areaLabel = saleInfo.area_label || '';
            var plotNo = saleInfo.plot_number || '';
            var desc = 'Land sale — ' + (selectedProject.label || '') +
                (plotNo ? ' · File ' + plotNo : '') +
                (partyName ? ' · ' + partyName : '') +
                (areaLabel ? ' · ' + areaLabel : '');

            var societySaleFile = saleInfo.plot_booking_id ? {
                id: saleInfo.plot_booking_id,
                source: 'society_booking',
                plot_booking_id: saleInfo.plot_booking_id,
                label: 'File ' + (saleInfo.plot_number || '') +
                    (partyName ? ' · ' + partyName : '') +
                    (areaLabel ? ' · ' + areaLabel : ''),
                file_number: saleInfo.plot_number || '',
                party_id: parseInt(partyId, 10),
                project_id: selectedProject.id,
                sale_price: amount,
                received: Number(saleInfo.received_amount || 0),
                outstanding: Number(saleInfo.outstanding != null ? saleInfo.outstanding : amount),
                total_label: 'Rs ' + Math.round(amount).toLocaleString('en-PK'),
                sold_label: 'Rs ' + Math.round(Number(saleInfo.received_amount || 0)).toLocaleString('en-PK'),
                remaining_label: 'Rs ' + Math.round(Number(saleInfo.outstanding != null ? saleInfo.outstanding : amount)).toLocaleString('en-PK'),
                status: 'Active',
                is_fully_sold: false,
                is_file_sale: false
            } : null;

            var applied = typeof window.__daybookApplySaleToForm === 'function' && window.__daybookApplySaleToForm({
                projectId: selectedProject.id,
                purchaseFileId: null,
                partyId: parseInt(partyId, 10),
                plotBookingId: saleInfo.plot_booking_id || null,
                societySaleFile: societySaleFile,
                amount: amount.toFixed(2),
                description: desc,
                type: 'cash_in'
            });
            if (!applied) {
                showError('Sale and society file saved, but could not fill the entry form.');
                return;
            }
            modal.hide();
            var amountField = document.getElementById('entry_amount');
            if (amountField) amountField.focus();
        }).catch(function () {
            setBusy(false);
            showError('Network error while saving sale.');
        });
    }

    openBtn.addEventListener('click', function () {
        resetWizard();
        modal.show();
        if (projectSearch && window.daybookModalFocusText) {
            window.daybookModalFocusText(projectSearch, { scheduleEnsure: true });
        }
    });

    modalEl.addEventListener('hidden.bs.modal', function () {
        setBusy(false);
        hideList(projectList, projectSearch, projectWrap);
        hideList(itemList, itemSearch, itemWrap);
        hideList(partyList, partySearch, partyWrap);
    });

    if (backBtn) backBtn.addEventListener('click', goBack);
    if (primaryBtn) primaryBtn.addEventListener('click', goNext);

    var docsInput = document.getElementById('daybook_sale_documents');
    if (docsInput) {
        docsInput.addEventListener('change', function () {
            addSelectedDocuments(docsInput.files);
        });
    }

    var plotQtyInput = document.getElementById('daybook_sale_plot_qty');
    if (plotQtyInput) {
        plotQtyInput.addEventListener('input', updateSellBalance);
        plotQtyInput.addEventListener('change', updateSellBalance);
    }

    if (projectSearch) {
        projectSearch.addEventListener('focus', function () {
            renderProjectList(filterProjects(projectSearch.value));
        });
        projectSearch.addEventListener('input', function () {
            selectedProject = null;
            if (projectHidden) projectHidden.value = '';
            renderProjectList(filterProjects(projectSearch.value));
        });
        projectSearch.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hideList(projectList, projectSearch, projectWrap);
            }
        });
    }

    if (itemSearch) {
        itemSearch.addEventListener('focus', function () {
            loadItemRows();
            renderItemList(filterItems(itemSearch.value));
        });
        itemSearch.addEventListener('input', function () {
            selectedItem = null;
            if (itemHidden) itemHidden.value = '';
            syncItemMeta(null);
            renderItemList(filterItems(itemSearch.value));
        });
        itemSearch.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hideList(itemList, itemSearch, itemWrap);
            }
        });
    }

    if (partySearch) {
        partySearch.addEventListener('focus', function () {
            renderPartyList(filterParties(partySearch.value));
        });
        partySearch.addEventListener('input', function () {
            if (partyHidden) partyHidden.value = '';
            renderPartyList(filterParties(partySearch.value));
        });
        partySearch.addEventListener('keydown', function (e) {
            if (e.key === 'Escape') {
                e.stopPropagation();
                hideList(partyList, partySearch, partyWrap);
            }
        });
    }

    document.addEventListener('click', function (e) {
        if (projectWrap && !projectWrap.contains(e.target)) hideList(projectList, projectSearch, projectWrap);
        if (itemWrap && !itemWrap.contains(e.target)) hideList(itemList, itemSearch, itemWrap);
        if (partyWrap && !partyWrap.contains(e.target)) hideList(partyList, partySearch, partyWrap);
    });
})();
</script>
