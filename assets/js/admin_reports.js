document.addEventListener('DOMContentLoaded', () => {
    const csrfToken = document.querySelector('meta[name="csrf-token"]')?.content || '';

    // Mobile sidebar toggle
    const sidebar = document.getElementById('adminSidebar');
    const mobileBtn = document.getElementById('mobileMenuBtn');
    if (mobileBtn && sidebar) {
        mobileBtn.addEventListener('click', () => sidebar.classList.toggle('open'));
    }

    const searchInput = document.getElementById('provSearchInput');
    const statusFilter = document.getElementById('provStatusFilter');
    const teacherFilter = document.getElementById('provTeacherFilter');
    const filterGrid = document.getElementById('provFilterGrid');
    const grid = document.getElementById('provReportsGrid');
    const emptyFilter = document.getElementById('provEmptyFilter');
    const exportCsvBtn = document.getElementById('exportProvincialCsvBtn');
    const tabBtns = document.querySelectorAll('[data-rpt-tab]');
    const eyebrowEl = document.getElementById('provControlEyebrow');
    const titleEl = document.getElementById('provControlTitle');
    const descEl = document.getElementById('provControlDesc');

    const TAB_META = {
        'post-class': {
            eyebrow: 'SUBMISSIONS & ATTENDANCE LOGS',
            title: 'Teacher Post-Class Reports',
            desc: 'Inspect all teacher-submitted post-class reports, session photos, summary notes, and learner attendance & grades.',
            placeholder: 'Search report ID, schedule, class, or teacher...',
            paneId: 'provReportsGrid',
            filename: 'handinhand_post_class_reports',
            headers: ['Report ID', 'Schedule ID', 'Class Title', 'Location', 'Session Date', 'Teacher', 'Attendance', 'Status', 'Summary']
        },
        'fill-rates': {
            eyebrow: 'CAPACITY & ENROLLMENT UTILIZATION',
            title: 'Class Fill Rates & Capacity',
            desc: 'Monitor enrolled counts, remaining open slots, and seat utilization percentages across all Albay FSL classes.',
            placeholder: 'Search class ID, title, lead instructor, or status...',
            paneId: 'rptPane-fill-rates',
            filename: 'handinhand_class_fill_rates',
            headers: ['Class ID', 'Class Title', 'Lead Instructor', 'Enrolled / Capacity', 'Available Slots', 'Fill Rate', 'Status']
        },
        'teacher-schedules': {
            eyebrow: 'EDUCATOR DEPLOYMENT',
            title: 'Teacher Assigned Schedules',
            desc: 'View every educator schedule assignment, instructional role, session date/time, venue, and session status.',
            placeholder: 'Search schedule ID, educator, role, class, or venue...',
            paneId: 'rptPane-teacher-schedules',
            filename: 'handinhand_teacher_schedules',
            headers: ['Schedule ID', 'Educator Name', 'Educator ID', 'Assigned Role', 'Class Title', 'Session Date', 'Time', 'Venue', 'Session Status']
        },
        'enrolled-learners': {
            eyebrow: 'PARTICIPANT REGISTRY',
            title: 'Registered Participants Roster',
            desc: 'Review all actively enrolled FSL learners, communication profiles, Albay barangay/municipality, and class enrollment dates.',
            placeholder: 'Search learner ID, name, communication profile, location, or class...',
            paneId: 'rptPane-enrolled-learners',
            filename: 'handinhand_registered_learners',
            headers: ['Learner ID', 'Learner Name', 'Communication Profile', 'Barangay & Municipality', 'Enrolled Class', 'Enrollment Date']
        },
        'attendance-summary': {
            eyebrow: 'SESSION PERFORMANCE ANALYTICS',
            title: 'Attendance & Performance Summary',
            desc: 'Track session-level attendance rates, present/late/absent breakdowns, and Satisfactory learner evaluation counts.',
            placeholder: 'Search report ID, schedule ID, class title, date, or status...',
            paneId: 'rptPane-attendance-summary',
            filename: 'handinhand_attendance_summary',
            headers: ['Report / Schedule', 'Class Title', 'Session Date', 'Present / Late', 'Absent / Excused', 'Attendance Rate', 'Satisfactory Ratings', 'Report Status']
        }
    };

    let activeReportTab = 'post-class';

    function filterActiveReport() {
        const query = searchInput ? searchInput.value.trim().toLowerCase() : '';

        if (activeReportTab === 'post-class') {
            if (!grid) return;
            const status = statusFilter ? statusFilter.value : 'ALL';
            const teacherId = teacherFilter ? teacherFilter.value : 'ALL';
            const cards = Array.from(grid.querySelectorAll('.prov-report-card'));

            if (cards.length === 0) {
                if (emptyFilter) emptyFilter.style.display = 'none';
                return;
            }

            let visible = 0;
            cards.forEach(card => {
                const hay = card.dataset.search || '';
                const cardStatus = card.dataset.status || '';
                const cardTeacher = card.dataset.teacherId || '';

                const matchSearch = !query || hay.includes(query);
                const matchStatus = status === 'ALL' || cardStatus === status;
                const matchTeacher = teacherId === 'ALL' || cardTeacher === teacherId;

                const show = matchSearch && matchStatus && matchTeacher;
                card.style.display = show ? '' : 'none';
                if (show) visible++;
            });

            if (emptyFilter) emptyFilter.style.display = visible === 0 ? 'block' : 'none';
            return;
        }

        const meta = TAB_META[activeReportTab];
        const pane = meta ? document.getElementById(meta.paneId) : null;
        if (!pane) return;
        const rows = Array.from(pane.querySelectorAll('.dir-row-card'));
        if (rows.length === 0) {
            if (emptyFilter) emptyFilter.style.display = 'none';
            return;
        }

        let visible = 0;
        rows.forEach(row => {
            const hay = row.dataset.search || '';
            const show = !query || hay.includes(query);
            row.style.display = show ? '' : 'none';
            if (show) visible++;
        });

        if (emptyFilter) emptyFilter.style.display = visible === 0 ? 'block' : 'none';
    }

    tabBtns.forEach(btn => {
        btn.addEventListener('click', () => {
            const nextTab = btn.dataset.rptTab || 'post-class';
            if (!TAB_META[nextTab]) return;
            activeReportTab = nextTab;

            tabBtns.forEach(b => {
                const isActive = b === btn;
                b.classList.toggle('active', isActive);
                b.setAttribute('aria-selected', String(isActive));
            });

            const meta = TAB_META[activeReportTab];
            if (eyebrowEl) eyebrowEl.textContent = meta.eyebrow;
            if (titleEl) titleEl.textContent = meta.title;
            if (descEl) descEl.textContent = meta.desc;
            if (searchInput) searchInput.placeholder = meta.placeholder;

            const isPostClass = activeReportTab === 'post-class';
            if (statusFilter) statusFilter.style.display = isPostClass ? '' : 'none';
            if (teacherFilter) teacherFilter.style.display = isPostClass ? '' : 'none';
            if (filterGrid) filterGrid.classList.toggle('search-only', !isPostClass);

            Object.entries(TAB_META).forEach(([key, cfg]) => {
                const el = document.getElementById(cfg.paneId);
                if (el) el.style.display = (key === activeReportTab) ? '' : 'none';
            });

            filterActiveReport();
        });
    });

    if (searchInput) searchInput.addEventListener('input', filterActiveReport);
    if (statusFilter) statusFilter.addEventListener('change', filterActiveReport);
    if (teacherFilter) teacherFilter.addEventListener('change', filterActiveReport);

    // ==================== REPORT INSPECTION MODAL ====================
    const modal = document.getElementById('provReportModal');
    const closeBtn = document.getElementById('closePrmBtn');
    const cancelBtn = document.getElementById('cancelPrmBtn');
    const saveReviewBtn = document.getElementById('savePrmReviewBtn');

    let activeReport = null;

    function closeModal() {
        if (!modal) return;
        modal.classList.remove('open');
        modal.setAttribute('aria-hidden', 'true');
        activeReport = null;
    }

    if (closeBtn) closeBtn.addEventListener('click', closeModal);
    if (cancelBtn) cancelBtn.addEventListener('click', closeModal);
    if (modal) {
        modal.addEventListener('click', e => {
            if (e.target === modal) closeModal();
        });
    }

    let provLightboxPhotos = [];
    let provLightboxIndex = 0;
    const pLightbox = document.getElementById('provPhotoLightbox');
    const pLightboxImg = document.getElementById('provLightboxImg');
    const pLightboxCounter = document.getElementById('provLightboxCounter');
    const pLightboxPrev = document.getElementById('prevProvLightboxBtn');
    const pLightboxNext = document.getElementById('nextProvLightboxBtn');
    const pLightboxClose = document.getElementById('closeProvLightboxBtn');

    function renderProvLightbox() {
        if (!pLightbox || !pLightboxImg || provLightboxPhotos.length === 0) return;
        pLightboxImg.src = provLightboxPhotos[provLightboxIndex];
        if (pLightboxCounter) {
            pLightboxCounter.textContent = `${provLightboxIndex + 1} / ${provLightboxPhotos.length}`;
        }
        const multi = provLightboxPhotos.length > 1;
        if (pLightboxPrev) pLightboxPrev.style.display = multi ? 'flex' : 'none';
        if (pLightboxNext) pLightboxNext.style.display = multi ? 'flex' : 'none';
    }

    function openProvLightbox(photos, startIdx = 0) {
        if (!pLightbox || !Array.isArray(photos) || photos.length === 0) return;
        provLightboxPhotos = photos;
        provLightboxIndex = Math.max(0, Math.min(startIdx, photos.length - 1));
        renderProvLightbox();
        pLightbox.classList.add('open');
        pLightbox.setAttribute('aria-hidden', 'false');
    }

    function closeProvLightbox() {
        if (!pLightbox) return;
        pLightbox.classList.remove('open');
        pLightbox.setAttribute('aria-hidden', 'true');
    }

    if (pLightboxClose) pLightboxClose.addEventListener('click', closeProvLightbox);
    if (pLightboxPrev) {
        pLightboxPrev.addEventListener('click', (e) => {
            e.stopPropagation();
            provLightboxIndex = (provLightboxIndex - 1 + provLightboxPhotos.length) % provLightboxPhotos.length;
            renderProvLightbox();
        });
    }
    if (pLightboxNext) {
        pLightboxNext.addEventListener('click', (e) => {
            e.stopPropagation();
            provLightboxIndex = (provLightboxIndex + 1) % provLightboxPhotos.length;
            renderProvLightbox();
        });
    }
    if (pLightbox) {
        pLightbox.addEventListener('click', (e) => {
            if (e.target === pLightbox) closeProvLightbox();
        });
    }
    document.addEventListener('keydown', (e) => {
        if (!pLightbox || !pLightbox.classList.contains('open')) return;
        if (e.key === 'Escape') closeProvLightbox();
        if (e.key === 'ArrowLeft' && provLightboxPhotos.length > 1) {
            provLightboxIndex = (provLightboxIndex - 1 + provLightboxPhotos.length) % provLightboxPhotos.length;
            renderProvLightbox();
        }
        if (e.key === 'ArrowRight' && provLightboxPhotos.length > 1) {
            provLightboxIndex = (provLightboxIndex + 1) % provLightboxPhotos.length;
            renderProvLightbox();
        }
    });

    document.querySelectorAll('.prov-report-card').forEach(card => {
        card.addEventListener('click', () => {
            const raw = card.dataset.report;
            if (!raw || !modal) return;
            const rpt = JSON.parse(raw);
            activeReport = rpt;

            document.getElementById('prmEyebrow').textContent = `${rpt.code} • ${rpt.schedule_code}`;
            document.getElementById('prmTitle').textContent = rpt.class_title;
            document.getElementById('prmMetaLine').textContent =
                `${rpt.location_label} • ${rpt.session_date_fmt} (${rpt.session_time}) • By ${rpt.teacher_display} (${rpt.teacher_code})`;

            const badge = document.getElementById('prmStatusBadge');
            badge.textContent = rpt.status;
            badge.className = 'prov-status-pill ' + (
                rpt.status === 'Verified' ? 'rpt-badge-reviewed' :
                rpt.status === 'For Revision' ? 'rpt-badge-revision' : 'rpt-badge-review'
            );

            document.getElementById('prmSummaryText').textContent = rpt.summary;
            document.getElementById('prmAttBadge').textContent = rpt.att_summary;
            document.getElementById('prmReviewStatusSelect').value = rpt.status;
            document.getElementById('prmCoordinatorNotes').value = rpt.coordinator_note || '';

            const photoWrap = document.getElementById('prmPhotoWrap');
            const photosGrid = document.getElementById('prmPhotosGrid');
            const photos = Array.isArray(rpt.photos) && rpt.photos.length > 0
                ? rpt.photos
                : (rpt.photo_url ? [rpt.photo_url] : []);
            if (photoWrap && photosGrid) {
                photosGrid.innerHTML = '';
                if (photos.length > 0) {
                    photos.forEach((src, idx) => {
                        const img = document.createElement('img');
                        img.src = src;
                        img.alt = `Session Photo ${idx + 1}`;
                        img.className = 'rpt-photo-thumb';
                        img.addEventListener('click', () => openProvLightbox(photos, idx));
                        photosGrid.appendChild(img);
                    });
                    photoWrap.style.display = 'block';
                } else {
                    photoWrap.style.display = 'none';
                }
            }

            // Render Attendance List
            const attList = document.getElementById('prmAttendanceList');
            attList.innerHTML = '';
            if (!rpt.learner_logs || rpt.learner_logs.length === 0) {
                attList.innerHTML = '<div class="empty-filter-state">No attendance logs recorded for this session.</div>';
            } else {
                rpt.learner_logs.forEach(item => {
                    const row = document.createElement('div');
                    row.className = 'modal-field-row';
                    row.innerHTML = `
                        <span class="modal-field-value" style="text-align:left;">${item.code} — ${item.name}</span>
                        <span class="dir-status-badge ${item.status === 'Present' ? 'status-active' : 'status-inactive'}">&bull; ${item.status}</span>
                    `;
                    attList.appendChild(row);
                });
            }

            // Render Grades List
            const grdList = document.getElementById('prmGradesList');
            grdList.innerHTML = '';
            if (!rpt.grade_logs || rpt.grade_logs.length === 0) {
                grdList.innerHTML = '<div class="empty-filter-state">No assessment grades recorded for this class yet.</div>';
            } else {
                rpt.grade_logs.forEach(g => {
                    const row = document.createElement('div');
                    row.className = 'modal-field-row';
                    row.innerHTML = `
                        <span class="modal-field-value" style="text-align:left;">${g.name} <small style="color:var(--text-muted);">(${g.assessment})</small></span>
                        <span class="dir-class-pill pill-tch">${g.score}</span>
                    `;
                    grdList.appendChild(row);
                });
            }

            modal.classList.add('open');
            modal.setAttribute('aria-hidden', 'false');
        });
    });

    // Save Coordinator Review Status
    if (saveReviewBtn) {
        saveReviewBtn.addEventListener('click', async () => {
            if (!activeReport) return;
            const review_status = document.getElementById('prmReviewStatusSelect').value;
            const coordinator_notes = document.getElementById('prmCoordinatorNotes').value.trim();

            saveReviewBtn.disabled = true;
            saveReviewBtn.textContent = 'Saving...';

            try {
                const res = await fetch('actions/admin_review_report.php', {
                    method: 'POST',
                    headers: { 'Content-Type': 'application/json' },
                    body: JSON.stringify({
                        csrf_token: csrfToken,
                        report_id: activeReport.report_id,
                        review_status,
                        coordinator_notes
                    })
                });
                const out = await res.json();
                if (out.ok) {
                    window.location.reload();
                } else {
                    alert(out.message || 'Could not update report review status.');
                }
            } catch (err) {
                alert('Network error while saving review status.');
            } finally {
                saveReviewBtn.disabled = false;
                saveReviewBtn.textContent = 'Save Review Status';
            }
        });
    }

    // ==================== EXPORT CSV (DYNAMIC BY ACTIVE TAB) ====================
    if (exportCsvBtn) {
        exportCsvBtn.addEventListener('click', () => {
            const meta = TAB_META[activeReportTab];
            if (!meta) return;

            const lines = [meta.headers.map(h => `"${h}"`).join(',')];
            let exportedCount = 0;

            if (activeReportTab === 'post-class') {
                if (!grid) return;
                const visibleCards = Array.from(grid.querySelectorAll('.prov-report-card'))
                    .filter(c => c.style.display !== 'none');

                visibleCards.forEach(card => {
                    const r = JSON.parse(card.dataset.report || '{}');
                    const row = [
                        r.code || '',
                        r.schedule_code || '',
                        r.class_title || '',
                        r.location_label || '',
                        `${r.session_date_fmt || ''} ${r.session_time || ''}`.trim(),
                        `${r.teacher_display || ''} (${r.teacher_code || ''})`,
                        r.att_summary || '',
                        r.status || '',
                        r.summary || ''
                    ].map(val => `"${String(val).replace(/"/g, '""')}"`);
                    lines.push(row.join(','));
                    exportedCount++;
                });
            } else {
                const pane = document.getElementById(meta.paneId);
                if (!pane) return;
                const visibleRows = Array.from(pane.querySelectorAll('.dir-row-card'))
                    .filter(r => r.style.display !== 'none');

                visibleRows.forEach(rowEl => {
                    const cols = JSON.parse(rowEl.dataset.csv || '[]');
                    lines.push(cols.map(val => `"${String(val).replace(/"/g, '""')}"`).join(','));
                    exportedCount++;
                });
            }

            if (exportedCount === 0) {
                alert('No visible records to export for this report.');
                return;
            }

            const blob = new Blob([lines.join('\n')], { type: 'text/csv;charset=utf-8;' });
            const url = URL.createObjectURL(blob);
            const a = document.createElement('a');
            a.href = url;
            a.download = `${meta.filename}_${new Date().toISOString().slice(0, 10)}.csv`;
            document.body.appendChild(a);
            a.click();
            a.remove();
            URL.revokeObjectURL(url);
        });
    }
});