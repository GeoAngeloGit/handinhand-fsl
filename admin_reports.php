<?php
declare(strict_types=1);

require_once __DIR__ . '/includes/db_connect.php';

if (!defined('ROLE_ADMIN')) {
    define('ROLE_ADMIN', 1);
}

require_login([ROLE_ADMIN]);

$current_account_id = (int)($_SESSION['account_id'] ?? 0);
$coordinator_name   = 'Albay Coordinator';
$coordinator_hub    = 'Legazpi Hub';

if (isset($conn) && $conn instanceof mysqli) {
    try {
        if ($current_account_id > 0) {
            $stmt = $conn->prepare("SELECT first_name, last_name FROM administrators WHERE account_id = ? LIMIT 1");
            $stmt->bind_param('i', $current_account_id);
            $stmt->execute();
            $adm = $stmt->get_result()->fetch_assoc();
            $stmt->close();
        } else {
            $res = $conn->query("SELECT account_id, first_name, last_name FROM administrators ORDER BY admin_id ASC LIMIT 1");
            $adm = $res ? $res->fetch_assoc() : null;
        }
        if (!empty($adm)) {
            $coordinator_name = trim(($adm['first_name'] ?? '') . ' ' . ($adm['last_name'] ?? '')) ?: $coordinator_name;
        }
    } catch (Throwable $e) {
        // Keep defaults
    }
}

$name_parts = preg_split('/\s+/', trim($coordinator_name));
$initials   = strtoupper(substr($name_parts[0] ?? 'A', 0, 1) . substr($name_parts[1] ?? 'C', 0, 1));

// ==================== FETCH PROVINCIAL REPORTS DATA ====================
$reports_list  = [];
$teachers_list = [];

$total_reports    = 0;
$for_review_count = 0;
$reviewed_count   = 0;
$revision_count   = 0;

if (isset($conn) && $conn instanceof mysqli) {
    // Active Teachers for filter dropdown
    try {
        $res = $conn->query("
            SELECT teacher_id, first_name, middle_name, last_name
            FROM teachers
            ORDER BY last_name ASC, first_name ASC
        ");
        if ($res) {
            while ($t = $res->fetch_assoc()) {
                $mid = !empty($t['middle_name']) ? ' ' . strtoupper(substr(trim((string)$t['middle_name']), 0, 1)) . '.' : '';
                $teachers_list[] = [
                    'teacher_id' => (int)$t['teacher_id'],
                    'code'       => sprintf('TCH-%05d', (int)$t['teacher_id']),
                    'full_name'  => trim($t['last_name'] . ', ' . $t['first_name'] . $mid)
                ];
            }
        }
    } catch (Throwable $e) {
        error_log("Teachers dropdown fetch error: " . $e->getMessage());
    }

    // Fetch Post-Class Reports using post_class_report, vw_session_attendance_summary, report_photos & vw_session_attendance_grades
    try {
        $has_admin_remarks = false;
        if ($chk = $conn->query("SHOW COLUMNS FROM post_class_report LIKE 'admin_remarks'")) {
            $has_admin_remarks = ($chk->num_rows > 0);
        }
        $remarks_col = $has_admin_remarks ? 'pcr.admin_remarks,' : "'' AS admin_remarks,";

        $sql = "
            SELECT 
                pcr.report_id,
                pcr.schedule_id,
                pcr.submitted_by,
                pcr.status,
                pcr.summary_notes,
                {$remarks_col}
                pcr.submission_timestamp,
                s.class_id,
                s.class_title,
                s.session_date,
                s.start_time,
                s.venue,
                s.total_recorded,
                s.present_count,
                s.late_count,
                t.first_name AS t_first,
                t.middle_name AS t_mid,
                t.last_name AS t_last,
                (SELECT rp.photo_file_path FROM report_photos rp WHERE rp.report_id = pcr.report_id ORDER BY rp.photo_id DESC LIMIT 1) AS photo_path
            FROM post_class_report pcr
            JOIN vw_session_attendance_summary s ON s.report_id = pcr.report_id
            LEFT JOIN teachers t ON t.teacher_id = pcr.submitted_by
            ORDER BY pcr.submission_timestamp DESC, pcr.report_id DESC
        ";
        $res = $conn->query($sql);

        if ($res) {
            while ($r = $res->fetch_assoc()) {
                $rid      = (int)$r['report_id'];
                $sched_id = (int)($r['schedule_id'] ?? 0);
                $cid      = (int)$r['class_id'];
                $tid      = (int)($r['submitted_by'] ?? 0);

                $mid = !empty($r['t_mid']) ? ' ' . strtoupper(substr(trim((string)$r['t_mid']), 0, 1)) . '.' : '';
                $teacher_display = $tid > 0
                    ? trim(($r['t_last'] ?? 'Educator') . ', ' . ($r['t_first'] ?? '') . $mid)
                    : 'Pending Submission';
                $teacher_code    = $tid > 0 ? sprintf('TCH-%05d', $tid) : 'TCH-00000';

                $location_label = trim((string)($r['venue'] ?? '')) ?: 'Albay Hub';

                $sess_date = $r['session_date'] ?? '';
                $sess_time = !empty($r['start_time']) ? date('h:i A', strtotime($r['start_time'])) : '09:00 AM';
                $sess_date_fmt = !empty($sess_date) ? date('Y-m-d', strtotime($sess_date)) : '—';

                $raw_sub = $r['submission_timestamp'] ?? '';
                $submitted_label = !empty($raw_sub) ? date('m/d/Y h:i A', strtotime($raw_sub)) : '—';

                $status_label = (string)($r['status'] ?? 'Pending');
                if ($status_label === 'Verified') {
                    $reviewed_count++;
                } elseif ($status_label === 'For Revision') {
                    $revision_count++;
                } else {
                    $for_review_count++;
                }

                // Fetch attendance & grades from vw_session_attendance_grades
                $att_present  = (int)($r['present_count'] ?? 0) + (int)($r['late_count'] ?? 0);
                $att_total    = (int)($r['total_recorded'] ?? 0);
                $learner_logs = [];
                $grade_logs   = [];

                $a_stmt = $conn->prepare("
                    SELECT learner_id, learner_name, attendance_status, session_rating, remarks
                    FROM vw_session_attendance_grades
                    WHERE report_id = ?
                    ORDER BY learner_name ASC
                ");
                if ($a_stmt) {
                    $a_stmt->bind_param('i', $rid);
                    $a_stmt->execute();
                    $a_res = $a_stmt->get_result();
                    while ($ar = $a_res->fetch_assoc()) {
                        $st = ucfirst(strtolower((string)($ar['attendance_status'] ?? 'present')));
                        $l_code = sprintf('LRN-%05d', (int)$ar['learner_id']);
                        $learner_logs[] = [
                            'code'    => $l_code,
                            'name'    => $ar['learner_name'],
                            'status'  => $st,
                            'remarks' => $ar['remarks'] ?? ''
                        ];
                        if (!empty($ar['session_rating'])) {
                            $grade_logs[] = [
                                'code'       => $l_code,
                                'name'       => $ar['learner_name'],
                                'assessment' => 'Session Rating',
                                'score'      => $ar['session_rating']
                            ];
                        }
                    }
                    $a_stmt->close();
                }

                $photos = [];
                $p_stmt = $conn->prepare("SELECT photo_file_path FROM report_photos WHERE report_id = ? ORDER BY photo_id ASC");
                if ($p_stmt) {
                    $p_stmt->bind_param('i', $rid);
                    $p_stmt->execute();
                    $p_res = $p_stmt->get_result();
                    while ($pr = $p_res->fetch_assoc()) {
                        $pp = trim((string)($pr['photo_file_path'] ?? ''));
                        if ($pp !== '') {
                            $photos[] = $pp;
                        }
                    }
                    $p_stmt->close();
                }
                $photo_path = $photos[0] ?? trim((string)($r['photo_path'] ?? ''));
                $summary_text = trim((string)($r['summary_notes'] ?? '')) ?: 'Session summary pending completion.';

                $reports_list[] = [
                    'report_id'        => $rid,
                    'code'             => sprintf('RPT-%05d', $rid),
                    'schedule_code'    => $sched_id > 0 ? sprintf('SCH-%03d', $sched_id) : sprintf('CLS-%03d', $cid),
                    'class_title'      => $r['class_title'] ?? 'FSL Session',
                    'location_label'   => $location_label,
                    'session_date_fmt' => $sess_date_fmt,
                    'session_time'     => $sess_time,
                    'teacher_id'       => $tid,
                    'teacher_display'  => $teacher_display,
                    'teacher_code'     => $teacher_code,
                    'summary'          => $summary_text,
                    'coordinator_note' => $r['admin_remarks'] ?? '',
                    'status'           => $status_label,
                    'has_photo'        => !empty($photos) || $photo_path !== '',
                    'photo_url'        => $photo_path,
                    'photos'           => $photos,
                    'att_summary'      => "{$att_present}/{$att_total} Present",
                    'submitted_label'  => $submitted_label,
                    'learner_logs'     => $learner_logs,
                    'grade_logs'       => $grade_logs
                ];
            }
        }
    } catch (Throwable $e) {
        error_log("Provincial reports query error: " . $e->getMessage());
    }
}

$total_reports = count($reports_list);

// ==================== REPORT 2: CLASS FILL RATES & CAPACITY ====================
$fill_rates_list = [];
if (isset($conn) && $conn instanceof mysqli) {
    try {
        $sql_fill = "
            SELECT c.class_id,
                   c.class_title,
                   c.current_enrolled,
                   c.max_capacity,
                   c.status,
                   CONCAT(t.first_name, ' ', IFNULL(CONCAT(LEFT(t.middle_name, 1), '. '), ''), t.last_name) AS lead_instructor
            FROM class c
            LEFT JOIN class_teacher ct ON ct.class_id = c.class_id AND ct.assigned_role = 'Lead Instructor'
            LEFT JOIN teachers t ON t.teacher_id = ct.teacher_id
            ORDER BY c.class_id ASC
        ";
        if ($res = $conn->query($sql_fill)) {
            while ($r = $res->fetch_assoc()) {
                $enrolled = (int)($r['current_enrolled'] ?? 0);
                $cap      = max(0, (int)($r['max_capacity'] ?? 0));
                $avail    = max(0, $cap - $enrolled);
                $pct      = $cap > 0 ? round(($enrolled / $cap) * 100, 1) : 0.0;
                $fill_rates_list[] = [
                    'code'      => sprintf('CLS-%04d', (int)$r['class_id']),
                    'title'     => (string)$r['class_title'],
                    'lead'      => trim((string)($r['lead_instructor'] ?? '')) ?: 'Unassigned',
                    'enrolled'  => $enrolled,
                    'capacity'  => $cap,
                    'available' => $avail,
                    'fill_pct'  => $pct,
                    'status'    => (string)($r['status'] ?? 'Open'),
                ];
            }
        }
    } catch (Throwable $e) {
        error_log("Fill rates report error: " . $e->getMessage());
    }
}

// ==================== REPORT 3: TEACHER ASSIGNED SCHEDULES ====================
$teacher_schedules_list = [];
if (isset($conn) && $conn instanceof mysqli) {
    try {
        $sql_ts = "
            SELECT teacher_id, teacher_name, assigned_role, class_id, class_title,
                   schedule_id, session_date, start_time, end_time, venue, session_status
            FROM vw_teacher_assigned_schedules
            ORDER BY session_date ASC, start_time ASC
        ";
        if ($res = $conn->query($sql_ts)) {
            while ($r = $res->fetch_assoc()) {
                $st = !empty($r['start_time']) ? date('g:i A', strtotime((string)$r['start_time'])) : '—';
                $et = !empty($r['end_time']) ? date('g:i A', strtotime((string)$r['end_time'])) : '—';
                $teacher_schedules_list[] = [
                    'sched_code'     => sprintf('SCH-%03d', (int)$r['schedule_id']),
                    'teacher_name'   => (string)$r['teacher_name'],
                    'teacher_code'   => sprintf('TCH-%05d', (int)$r['teacher_id']),
                    'assigned_role'  => (string)$r['assigned_role'],
                    'class_title'    => (string)$r['class_title'],
                    'session_date'   => (string)$r['session_date'],
                    'time_range'     => "{$st} – {$et}",
                    'venue'          => trim((string)($r['venue'] ?? '')) ?: 'TBA Venue',
                    'session_status' => ucfirst(strtolower((string)($r['session_status'] ?? 'scheduled'))),
                ];
            }
        }
    } catch (Throwable $e) {
        error_log("Teacher schedules report error: " . $e->getMessage());
    }
}

// ==================== REPORT 4: REGISTERED PARTICIPANTS ROSTER ====================
$enrolled_learners_list = [];
if (isset($conn) && $conn instanceof mysqli) {
    try {
        $sql_el = "
            SELECT r.learner_id,
                   r.full_name,
                   r.hearing_status,
                   r.speech_status,
                   r.barangay_name,
                   r.municipality_name,
                   r.class_id,
                   c.class_title,
                   DATE_FORMAT(ce.enrollment_date, '%Y-%m-%d') AS enrollment_date
            FROM class_enrollments ce
            JOIN vw_class_enrolled_rosters r
              ON r.class_id = ce.class_id AND r.learner_id = ce.learner_id
            JOIN class c ON c.class_id = ce.class_id
            WHERE ce.status = 'enrolled'
            ORDER BY c.class_title ASC, r.full_name ASC
        ";
        if ($res = $conn->query($sql_el)) {
            while ($r = $res->fetch_assoc()) {
                $brgy = trim((string)($r['barangay_name'] ?? ''));
                $muni = trim((string)($r['municipality_name'] ?? ''));
                $loc  = trim($brgy . ($brgy !== '' && $muni !== '' ? ', ' : '') . $muni) ?: 'Albay';
                $enrolled_learners_list[] = [
                    'learner_code'    => sprintf('LRN-%05d', (int)$r['learner_id']),
                    'full_name'       => (string)$r['full_name'],
                    'hearing_status'  => (string)$r['hearing_status'],
                    'speech_status'   => (string)$r['speech_status'],
                    'location'        => $loc,
                    'class_label'     => sprintf('CLS-%04d', (int)$r['class_id']) . ' • ' . (string)$r['class_title'],
                    'enrollment_date' => (string)($r['enrollment_date'] ?? '—'),
                ];
            }
        }
    } catch (Throwable $e) {
        error_log("Enrolled learners report error: " . $e->getMessage());
    }
}

// ==================== REPORT 5: ATTENDANCE & PERFORMANCE SUMMARY ====================
$attendance_summary_list = [];
if (isset($conn) && $conn instanceof mysqli) {
    try {
        $sql_att = "
            SELECT s.report_id,
                   s.schedule_id,
                   s.class_title,
                   s.session_date,
                   s.total_recorded,
                   s.present_count,
                   s.late_count,
                   s.absent_count,
                   s.excused_count,
                   pcr.status AS report_status,
                   COALESCE(sa_agg.satisfactory_cnt, 0) AS satisfactory_cnt,
                   COALESCE(sa_agg.rated_cnt, 0) AS rated_cnt
            FROM vw_session_attendance_summary s
            JOIN post_class_report pcr ON pcr.report_id = s.report_id
            LEFT JOIN (
                SELECT report_id,
                       SUM(CASE WHEN session_rating = 'Satisfactory' THEN 1 ELSE 0 END) AS satisfactory_cnt,
                       SUM(CASE WHEN session_rating IS NOT NULL THEN 1 ELSE 0 END) AS rated_cnt
                FROM session_attendance
                GROUP BY report_id
            ) sa_agg ON sa_agg.report_id = s.report_id
            ORDER BY s.session_date DESC, s.report_id DESC
        ";
        if ($res = $conn->query($sql_att)) {
            while ($r = $res->fetch_assoc()) {
                $total_rec = (int)($r['total_recorded'] ?? 0);
                $pres      = (int)($r['present_count'] ?? 0);
                $late      = (int)($r['late_count'] ?? 0);
                $abs       = (int)($r['absent_count'] ?? 0);
                $exc       = (int)($r['excused_count'] ?? 0);
                $rate      = $total_rec > 0 ? round((($pres + $late) / $total_rec) * 100, 1) : 0.0;
                $attendance_summary_list[] = [
                    'report_code'      => sprintf('RPT-%05d', (int)$r['report_id']),
                    'sched_code'       => sprintf('SCH-%03d', (int)$r['schedule_id']),
                    'class_title'      => (string)$r['class_title'],
                    'session_date'     => (string)$r['session_date'],
                    'present_late'     => "{$pres} Present, {$late} Late",
                    'absent_excused'   => "{$abs} Absent" . ($exc > 0 ? ", {$exc} Excused" : '') . " / {$total_rec} Total",
                    'attendance_rate'  => $rate,
                    'satisfactory_cnt' => (int)$r['satisfactory_cnt'],
                    'rated_cnt'        => (int)$r['rated_cnt'],
                    'report_status'    => (string)($r['report_status'] ?? 'Pending'),
                ];
            }
        }
    } catch (Throwable $e) {
        error_log("Attendance summary report error: " . $e->getMessage());
    }
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Provincial Reports | HandInHand FSL</title>
    <meta name="csrf-token" content="<?php echo htmlspecialchars(csrf_token(), ENT_QUOTES); ?>">

    <link rel="preconnect" href="https://fonts.googleapis.com">
    <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
    <link href="https://fonts.googleapis.com/css2?family=Playfair+Display:ital,wght@0,600;0,700;1,400;1,500;1,600&family=Plus+Jakarta+Sans:wght@400;500;600;700&display=swap" rel="stylesheet">

    <link rel="stylesheet" href="assets/css/admin.css?v=14">
</head>
<body>

<div class="admin-layout">

    <!-- ==================== LEFT SIDEBAR ==================== -->
    <aside class="sidebar" id="adminSidebar">
        <div class="sidebar-top">
            <div class="brand-header">
                <div class="brand-row">
                    <a href="admin_dashboard.php" class="brand-title">HandInHand</a>
                    <span class="admin-pill">ADMIN</span>
                </div>
                <span class="brand-region">Albay Province &bull; Bicol Region</span>
            </div>

            <div class="menu-section">
                <span class="menu-label">MAIN MENU</span>
                <nav class="sidebar-nav" aria-label="Admin Navigation">
                    <a href="admin_dashboard.php" class="nav-item">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <rect x="3" y="3" width="7" height="7" rx="1"></rect>
                            <rect x="14" y="3" width="7" height="7" rx="1"></rect>
                            <rect x="14" y="14" width="7" height="7" rx="1"></rect>
                            <rect x="3" y="14" width="7" height="7" rx="1"></rect>
                        </svg>
                        <span>Dashboard</span>
                    </a>

                    <a href="admin_users.php" class="nav-item">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M20 21v-2a4 4 0 0 0-4-4H8a4 4 0 0 0-4 4v2"></path>
                            <circle cx="12" cy="7" r="4"></circle>
                        </svg>
                        <span>User Accounts</span>
                    </a>

                    <a href="admin_directory.php" class="nav-item">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M22 19a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h5l2 3h9a2 2 0 0 1 2 2z"></path>
                        </svg>
                        <span>Directory</span>
                    </a>

                    <a href="admin_classes.php" class="nav-item">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <path d="M2 3h6a4 4 0 0 1 4 4v14a3 3 0 0 0-3-3H2z"></path>
                            <path d="M22 3h-6a4 4 0 0 0-4 4v14a3 3 0 0 1 3-3h7z"></path>
                        </svg>
                        <span>Class</span>
                    </a>

                    <a href="admin_reports.php" class="nav-item active">
                        <svg width="17" height="17" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                            <line x1="18" y1="20" x2="18" y2="10"></line>
                            <line x1="12" y1="20" x2="12" y2="4"></line>
                            <line x1="6" y1="20" x2="6" y2="14"></line>
                        </svg>
                        <span>Reports</span>
                    </a>
                </nav>
            </div>
        </div>

        <div class="sidebar-footer">
            <div class="coordinator-card">
                <div class="coord-avatar"><?php echo htmlspecialchars($initials); ?></div>
                <div class="coord-info">
                    <strong><?php echo htmlspecialchars($coordinator_name); ?></strong>
                    <span><?php echo htmlspecialchars($coordinator_hub); ?> &bull; <a href="actions/logout.php" class="logout-link">Log out</a></span>
                </div>
            </div>
        </div>
    </aside>

    <!-- ==================== MAIN CONTENT AREA ==================== -->
    <main class="main-content">

        <!-- Page Header -->
        <header class="page-header">
            <div class="header-titles">
                <span class="portal-eyebrow">ADMIN PORTAL &bull; ANALYTICS &amp; EVALUATIONS</span>
                <h1 class="page-title">Provincial <em>Reports</em></h1>
            </div>
            <button type="button" class="mobile-menu-btn" id="mobileMenuBtn" aria-label="Toggle Menu">&#9776;</button>
        </header>

        <!-- 4 KPI Cards -->
        <section class="kpi-grid-4">
            <article class="kpi-card">
                <div class="kpi-top">
                    <span class="kpi-label">TOTAL POST-CLASS REPORTS</span>
                    <span class="mini-role-pill pill-neutral">ALL</span>
                </div>
                <div class="kpi-value"><?php echo number_format($total_reports); ?></div>
                <p class="kpi-sub">Teacher session reports submitted</p>
            </article>

            <article class="kpi-card">
                <div class="kpi-top">
                    <span class="kpi-label">FOR REVIEW</span>
                    <span class="mini-role-pill pill-lrn">FOR REVIEW</span>
                </div>
                <div class="kpi-value"><?php echo number_format($for_review_count); ?></div>
                <p class="kpi-sub">Awaiting coordinator review</p>
            </article>

            <article class="kpi-card">
                <div class="kpi-top">
                    <span class="kpi-label">REVIEWED REPORTS</span>
                    <span class="mini-role-pill pill-adm">VERIFIED</span>
                </div>
                <div class="kpi-value"><?php echo number_format($reviewed_count); ?></div>
                <p class="kpi-sub">Verified by Albay Coordinator</p>
            </article>

            <article class="kpi-card">
                <div class="kpi-top">
                    <span class="kpi-label">NEEDS REVISION</span>
                    <span class="mini-role-pill pill-tch">FLAGGED</span>
                </div>
                <div class="kpi-value"><?php echo number_format($revision_count); ?></div>
                <p class="kpi-sub">Returned for teacher updates</p>
            </article>
        </section>

        <!-- Submissions & Operational Reports Control Card -->
        <section class="dir-control-card" style="padding: 18px 20px;">
            <div class="dir-tabs-bar" style="margin-bottom: 14px; padding-bottom: 14px; border-bottom: 1px solid var(--border-soft);">
                <div class="dir-segmented-tabs" role="tablist" aria-label="Provincial Report Types" style="flex-wrap: wrap;">
                    <button type="button" class="dir-tab-btn active" data-rpt-tab="post-class" role="tab" aria-selected="true">
                        <span>Post-Class Reports</span>
                        <span class="tab-count-badge"><?php echo count($reports_list); ?></span>
                    </button>
                    <button type="button" class="dir-tab-btn" data-rpt-tab="fill-rates" role="tab" aria-selected="false">
                        <span>Class Fill Rates</span>
                        <span class="tab-count-badge"><?php echo count($fill_rates_list); ?></span>
                    </button>
                    <button type="button" class="dir-tab-btn" data-rpt-tab="teacher-schedules" role="tab" aria-selected="false">
                        <span>Teacher Schedules</span>
                        <span class="tab-count-badge"><?php echo count($teacher_schedules_list); ?></span>
                    </button>
                    <button type="button" class="dir-tab-btn" data-rpt-tab="enrolled-learners" role="tab" aria-selected="false">
                        <span>Registered Learners</span>
                        <span class="tab-count-badge"><?php echo count($enrolled_learners_list); ?></span>
                    </button>
                    <button type="button" class="dir-tab-btn" data-rpt-tab="attendance-summary" role="tab" aria-selected="false">
                        <span>Attendance Summary</span>
                        <span class="tab-count-badge"><?php echo count($attendance_summary_list); ?></span>
                    </button>
                </div>
            </div>

            <div class="prov-rpt-header-row">
                <div>
                    <span class="portal-eyebrow" id="provControlEyebrow" style="margin-bottom: 3px;">SUBMISSIONS &amp; ATTENDANCE LOGS</span>
                    <h2 class="prov-rpt-subhead" id="provControlTitle">Teacher Post-Class Reports</h2>
                    <p class="prov-rpt-subdesc" id="provControlDesc">Inspect all teacher-submitted post-class reports, session photos, summary notes, and learner attendance &amp; grades.</p>
                </div>

                <button type="button" class="btn-new-admin" id="exportProvincialCsvBtn">
                    <svg width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>
                        <polyline points="7 10 12 15 17 10"></polyline>
                        <line x1="12" y1="15" x2="12" y2="3"></line>
                    </svg>
                    Export CSV
                </button>
            </div>

            <div class="prov-rpt-filter-grid" id="provFilterGrid">
                <div class="dir-search-box" style="width: 100%;">
                    <svg width="13" height="13" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2.2" stroke-linecap="round" stroke-linejoin="round">
                        <circle cx="11" cy="11" r="8"></circle>
                        <line x1="21" y1="21" x2="16.65" y2="16.65"></line>
                    </svg>
                    <input type="text" id="provSearchInput" placeholder="Search report ID, schedule, class, or teacher...">
                </div>

                <select id="provStatusFilter" class="prov-select">
                    <option value="ALL">All Statuses</option>
                    <option value="Finished">Finished (For Review)</option>
                    <option value="Pending">Pending</option>
                    <option value="Verified">Verified</option>
                    <option value="For Revision">For Revision</option>
                </select>

                <select id="provTeacherFilter" class="prov-select">
                    <option value="ALL">All Teachers</option>
                    <?php foreach ($teachers_list as $t): ?>
                        <option value="<?php echo (int)$t['teacher_id']; ?>">
                            <?php echo htmlspecialchars($t['full_name'] . ' (' . $t['code'] . ')'); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
        </section>

        <!-- 2-Column Provincial Report Cards Grid -->
        <section class="prov-cards-grid" id="provReportsGrid">
            <?php if (empty($reports_list)): ?>
                <div class="empty-filter-state" style="grid-column: span 2;">
                    No post-class reports submitted yet. Reports submitted by educators will appear here for coordinator verification.
                </div>
            <?php else: ?>
                <?php foreach ($reports_list as $rpt): ?>
                    <?php
                        $status_pill_class = match ($rpt['status']) {
                            'Verified'     => 'rpt-badge-reviewed',
                            'For Revision' => 'rpt-badge-revision',
                            default        => 'rpt-badge-review',
                        };
                        $payload_json = htmlspecialchars(json_encode($rpt), ENT_QUOTES, 'UTF-8');
                    ?>
                    <article class="prov-report-card"
                             data-search="<?php echo htmlspecialchars(strtolower($rpt['code'] . ' ' . $rpt['schedule_code'] . ' ' . $rpt['class_title'] . ' ' . $rpt['location_label'] . ' ' . $rpt['teacher_display'] . ' ' . $rpt['teacher_code'])); ?>"
                             data-status="<?php echo htmlspecialchars($rpt['status']); ?>"
                             data-teacher-id="<?php echo (int)$rpt['teacher_id']; ?>"
                             data-report="<?php echo $payload_json; ?>">

                        <div class="prov-card-top">
                            <div class="prov-card-codes">
                                <span class="dir-id-pill pill-lrn"><?php echo htmlspecialchars($rpt['code']); ?></span>
                                <span class="prov-sched-code">&bull; <?php echo htmlspecialchars($rpt['schedule_code']); ?></span>
                            </div>

                            <div class="prov-card-badges">
                                <?php if ($rpt['has_photo']): ?>
                                    <?php $p_cnt = count($rpt['photos'] ?? []); ?>
                                    <span class="prov-photo-pill">&#128247; <?php echo $p_cnt > 1 ? "{$p_cnt} Photos" : 'Photo Attached'; ?></span>
                                <?php endif; ?>
                                <span class="prov-status-pill <?php echo $status_pill_class; ?>">
                                    <?php echo htmlspecialchars($rpt['status']); ?>
                                </span>
                            </div>
                        </div>

                        <h3 class="prov-card-title"><?php echo htmlspecialchars($rpt['class_title']); ?></h3>

                        <p class="prov-card-meta">
                            <?php echo htmlspecialchars($rpt['location_label']); ?> &bull;
                            <?php echo htmlspecialchars($rpt['session_date_fmt']); ?> (<?php echo htmlspecialchars($rpt['session_time']); ?>) &bull;
                            By <?php echo htmlspecialchars($rpt['teacher_display']); ?> (<?php echo htmlspecialchars($rpt['teacher_code']); ?>)
                        </p>

                        <p class="prov-card-summary"><?php echo htmlspecialchars($rpt['summary']); ?></p>

                        <div class="prov-card-footer">
                            <div class="prov-card-att">
                                <strong><?php echo htmlspecialchars($rpt['att_summary']); ?></strong>
                                <span>&bull; <?php echo htmlspecialchars($rpt['submitted_label']); ?></span>
                            </div>
                            <span class="prov-view-link">View Report &rarr;</span>
                        </div>
                    </article>
                <?php endforeach; ?>
            <?php endif; ?>
        </section>

        <!-- ==================== TAB 2: CLASS FILL RATES & CAPACITY ==================== -->
        <section class="rpt-table-scroll" id="rptPane-fill-rates" style="display: none;">
            <div class="dir-table-header rpt-grid-fill-rates">
                <span class="col-head-active">CLASS ID</span>
                <span>CLASS TITLE</span>
                <span>LEAD INSTRUCTOR</span>
                <span>ENROLLED / CAPACITY</span>
                <span>AVAILABLE</span>
                <span>FILL RATE</span>
                <span class="align-right">STATUS</span>
            </div>
            <div class="dir-rows-stack">
                <?php if (empty($fill_rates_list)): ?>
                    <div class="empty-filter-state">No classes found in the database.</div>
                <?php else: ?>
                    <?php foreach ($fill_rates_list as $fr): ?>
                        <?php
                            $is_open = in_array($fr['status'], ['Open', 'Ongoing'], true);
                            $csv_row = htmlspecialchars(json_encode([
                                $fr['code'],
                                $fr['title'],
                                $fr['lead'],
                                "{$fr['enrolled']} / {$fr['capacity']}",
                                "{$fr['available']} slots",
                                "{$fr['fill_pct']}%",
                                $fr['status'],
                            ]), ENT_QUOTES, 'UTF-8');
                        ?>
                        <article class="dir-row-card rpt-grid-fill-rates <?php echo $is_open ? 'accent-green' : 'accent-muted'; ?>"
                                 style="cursor: default;"
                                 data-search="<?php echo htmlspecialchars(strtolower($fr['code'] . ' ' . $fr['title'] . ' ' . $fr['lead'] . ' ' . $fr['status'])); ?>"
                                 data-csv="<?php echo $csv_row; ?>">
                            <div><span class="dir-id-pill pill-adm"><?php echo htmlspecialchars($fr['code']); ?></span></div>
                            <div class="dir-fullname"><?php echo htmlspecialchars($fr['title']); ?></div>
                            <div class="dir-spec-text"><?php echo htmlspecialchars($fr['lead']); ?></div>
                            <div class="dir-muted-text"><strong><?php echo $fr['enrolled']; ?></strong> / <?php echo $fr['capacity']; ?></div>
                            <div><span class="dir-class-pill pill-lrn"><?php echo $fr['available']; ?> left</span></div>
                            <div class="rpt-progress-wrap">
                                <span class="rpt-progress-label"><?php echo number_format($fr['fill_pct'], 1); ?>%</span>
                                <div class="rpt-progress-bar">
                                    <div class="rpt-progress-fill <?php echo $fr['fill_pct'] >= 75 ? 'fill-high' : ''; ?>"
                                         style="width: <?php echo min(100, max(0, $fr['fill_pct'])); ?>%;"></div>
                                </div>
                            </div>
                            <div class="align-right">
                                <span class="dir-status-badge <?php echo $is_open ? 'status-active' : 'status-inactive'; ?>">
                                    &bull; <?php echo htmlspecialchars($fr['status']); ?>
                                </span>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <!-- ==================== TAB 3: TEACHER ASSIGNED SCHEDULES ==================== -->
        <section class="rpt-table-scroll" id="rptPane-teacher-schedules" style="display: none;">
            <div class="dir-table-header rpt-grid-teacher-sched">
                <span class="col-head-active">SCHEDULE ID</span>
                <span>EDUCATOR</span>
                <span>ASSIGNED ROLE</span>
                <span>CLASS TITLE</span>
                <span>DATE &amp; TIME</span>
                <span>VENUE</span>
                <span class="align-right">SESSION STATUS</span>
            </div>
            <div class="dir-rows-stack">
                <?php if (empty($teacher_schedules_list)): ?>
                    <div class="empty-filter-state">No teacher schedule assignments found.</div>
                <?php else: ?>
                    <?php foreach ($teacher_schedules_list as $ts): ?>
                        <?php
                            $st_active = in_array(strtolower($ts['session_status']), ['scheduled', 'ongoing', 'completed'], true);
                            $csv_row = htmlspecialchars(json_encode([
                                $ts['sched_code'],
                                $ts['teacher_name'],
                                $ts['teacher_code'],
                                $ts['assigned_role'],
                                $ts['class_title'],
                                $ts['session_date'],
                                $ts['time_range'],
                                $ts['venue'],
                                $ts['session_status'],
                            ]), ENT_QUOTES, 'UTF-8');
                        ?>
                        <article class="dir-row-card rpt-grid-teacher-sched <?php echo $st_active ? 'accent-green' : 'accent-muted'; ?>"
                                 style="cursor: default;"
                                 data-search="<?php echo htmlspecialchars(strtolower($ts['sched_code'] . ' ' . $ts['teacher_name'] . ' ' . $ts['teacher_code'] . ' ' . $ts['assigned_role'] . ' ' . $ts['class_title'] . ' ' . $ts['venue'] . ' ' . $ts['session_status'])); ?>"
                                 data-csv="<?php echo $csv_row; ?>">
                            <div><span class="dir-id-pill pill-tch"><?php echo htmlspecialchars($ts['sched_code']); ?></span></div>
                            <div class="dir-contact-stack">
                                <strong><?php echo htmlspecialchars($ts['teacher_name']); ?></strong>
                                <span><?php echo htmlspecialchars($ts['teacher_code']); ?></span>
                            </div>
                            <div><span class="dir-class-pill pill-tch"><?php echo htmlspecialchars($ts['assigned_role']); ?></span></div>
                            <div class="dir-fullname"><?php echo htmlspecialchars($ts['class_title']); ?></div>
                            <div class="dir-contact-stack">
                                <strong><?php echo htmlspecialchars($ts['session_date']); ?></strong>
                                <span><?php echo htmlspecialchars($ts['time_range']); ?></span>
                            </div>
                            <div class="dir-muted-text"><?php echo htmlspecialchars($ts['venue']); ?></div>
                            <div class="align-right">
                                <span class="dir-status-badge <?php echo $st_active ? 'status-active' : 'status-inactive'; ?>">
                                    &bull; <?php echo htmlspecialchars($ts['session_status']); ?>
                                </span>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <!-- ==================== TAB 4: REGISTERED PARTICIPANTS ROSTER ==================== -->
        <section class="rpt-table-scroll" id="rptPane-enrolled-learners" style="display: none;">
            <div class="dir-table-header rpt-grid-enrolled">
                <span class="col-head-active">LEARNER ID</span>
                <span>LEARNER NAME</span>
                <span>COMMUNICATION PROFILE</span>
                <span>BARANGAY &amp; MUNICIPALITY</span>
                <span>ENROLLED CLASS</span>
                <span class="align-right">ENROLLMENT DATE</span>
            </div>
            <div class="dir-rows-stack">
                <?php if (empty($enrolled_learners_list)): ?>
                    <div class="empty-filter-state">No active learner enrollments found.</div>
                <?php else: ?>
                    <?php foreach ($enrolled_learners_list as $el): ?>
                        <?php
                            $csv_row = htmlspecialchars(json_encode([
                                $el['learner_code'],
                                $el['full_name'],
                                $el['hearing_status'] . ' / ' . $el['speech_status'],
                                $el['location'],
                                $el['class_label'],
                                $el['enrollment_date'],
                            ]), ENT_QUOTES, 'UTF-8');
                        ?>
                        <article class="dir-row-card rpt-grid-enrolled accent-green"
                                 style="cursor: default;"
                                 data-search="<?php echo htmlspecialchars(strtolower($el['learner_code'] . ' ' . $el['full_name'] . ' ' . $el['hearing_status'] . ' ' . $el['speech_status'] . ' ' . $el['location'] . ' ' . $el['class_label'])); ?>"
                                 data-csv="<?php echo $csv_row; ?>">
                            <div><span class="dir-id-pill pill-lrn"><?php echo htmlspecialchars($el['learner_code']); ?></span></div>
                            <div class="dir-fullname"><?php echo htmlspecialchars($el['full_name']); ?></div>
                            <div class="dir-comm-stack">
                                <span class="comm-badge comm-hearing"><?php echo htmlspecialchars($el['hearing_status']); ?></span>
                                <span class="comm-badge comm-speech"><?php echo htmlspecialchars($el['speech_status']); ?></span>
                            </div>
                            <div class="dir-muted-text"><?php echo htmlspecialchars($el['location']); ?></div>
                            <div class="dir-spec-text"><?php echo htmlspecialchars($el['class_label']); ?></div>
                            <div class="align-right dir-muted-text"><?php echo htmlspecialchars($el['enrollment_date']); ?></div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <!-- ==================== TAB 5: ATTENDANCE & PERFORMANCE SUMMARY ==================== -->
        <section class="rpt-table-scroll" id="rptPane-attendance-summary" style="display: none;">
            <div class="dir-table-header rpt-grid-att-summary">
                <span class="col-head-active">REPORT / SCHED</span>
                <span>CLASS &amp; DATE</span>
                <span>PRESENT / LATE</span>
                <span>ABSENT / EXCUSED</span>
                <span>ATTENDANCE RATE</span>
                <span>SATISFACTORY RATINGS</span>
                <span class="align-right">REPORT STATUS</span>
            </div>
            <div class="dir-rows-stack">
                <?php if (empty($attendance_summary_list)): ?>
                    <div class="empty-filter-state">No session attendance summaries recorded yet.</div>
                <?php else: ?>
                    <?php foreach ($attendance_summary_list as $as): ?>
                        <?php
                            $is_ver = $as['report_status'] === 'Verified';
                            $csv_row = htmlspecialchars(json_encode([
                                $as['report_code'] . ' • ' . $as['sched_code'],
                                $as['class_title'],
                                $as['session_date'],
                                $as['present_late'],
                                $as['absent_excused'],
                                $as['attendance_rate'] . '%',
                                "{$as['satisfactory_cnt']} / {$as['rated_cnt']}",
                                $as['report_status'],
                            ]), ENT_QUOTES, 'UTF-8');
                        ?>
                        <article class="dir-row-card rpt-grid-att-summary <?php echo $is_ver ? 'accent-green' : 'accent-muted'; ?>"
                                 style="cursor: default;"
                                 data-search="<?php echo htmlspecialchars(strtolower($as['report_code'] . ' ' . $as['sched_code'] . ' ' . $as['class_title'] . ' ' . $as['session_date'] . ' ' . $as['report_status'])); ?>"
                                 data-csv="<?php echo $csv_row; ?>">
                            <div class="dir-contact-stack">
                                <span class="dir-id-pill pill-lrn" style="width: fit-content;"><?php echo htmlspecialchars($as['report_code']); ?></span>
                                <span><?php echo htmlspecialchars($as['sched_code']); ?></span>
                            </div>
                            <div class="dir-contact-stack">
                                <strong><?php echo htmlspecialchars($as['class_title']); ?></strong>
                                <span><?php echo htmlspecialchars($as['session_date']); ?></span>
                            </div>
                            <div class="dir-muted-text"><?php echo htmlspecialchars($as['present_late']); ?></div>
                            <div class="dir-muted-text"><?php echo htmlspecialchars($as['absent_excused']); ?></div>
                            <div><span class="exp-pill"><?php echo number_format($as['attendance_rate'], 1); ?>%</span></div>
                            <div><span class="dir-class-pill pill-tch"><?php echo $as['satisfactory_cnt']; ?> / <?php echo $as['rated_cnt']; ?> Satisfactory</span></div>
                            <div class="align-right">
                                <span class="dir-status-badge <?php echo $is_ver ? 'status-active' : 'status-inactive'; ?>">
                                    &bull; <?php echo htmlspecialchars($as['report_status']); ?>
                                </span>
                            </div>
                        </article>
                    <?php endforeach; ?>
                <?php endif; ?>
            </div>
        </section>

        <div class="empty-filter-state" id="provEmptyFilter" style="display: none; margin-top: 14px;">
            No report records match your current search or filter selection.
        </div>

    </main>
</div>

<!-- ==================== MODAL: INSPECT & VERIFY POST-CLASS REPORT ==================== -->
<div class="dir-modal-backdrop" id="provReportModal" aria-hidden="true">
    <div class="dir-modal-card roster-modal-card" role="dialog" aria-modal="true" aria-labelledby="prmTitle">
        <div class="roster-modal-head">
            <div>
                <div style="display: flex; align-items: center; gap: 8px; margin-bottom: 4px;">
                    <span class="portal-eyebrow" id="prmEyebrow" style="margin-bottom: 0;">RPT-00001 &bull; SCH-101</span>
                    <span class="prov-status-pill rpt-badge-review" id="prmStatusBadge">For Review</span>
                </div>
                <h2 class="roster-modal-title" id="prmTitle">Class Title</h2>
                <p class="prov-card-meta" id="prmMetaLine" style="margin-top: 4px; margin-bottom: 0;">—</p>
            </div>
            <button type="button" class="modal-close-circle" id="closePrmBtn" aria-label="Close">&times;</button>
        </div>

        <div class="roster-modal-scroll">
            <!-- Session Photo & Summary Sub-Card -->
            <section class="roster-subcard">
                <h3 class="roster-subcard-title">Session Summary &amp; Documentation</h3>
                <p id="prmSummaryText" style="font-size: 0.78rem; color: var(--maroon-deep); line-height: 1.55; margin-bottom: 10px;">—</p>

                <div id="prmPhotoWrap" style="display: none; margin-top: 10px;">
                    <span class="menu-label" style="color: var(--text-muted); padding: 0; margin-bottom: 6px;">ATTACHED SESSION PHOTOS (CLICK TO ENLARGE)</span>
                    <div class="rpt-photos-grid" id="prmPhotosGrid"></div>
                </div>
            </section>

            <!-- Learner Attendance Sub-Card -->
            <section class="roster-subcard">
                <div style="display: flex; justify-content: space-between; align-items: center; margin-bottom: 10px;">
                    <h3 class="roster-subcard-title" style="margin-bottom: 0;">Learner Attendance</h3>
                    <span class="dir-class-pill pill-lrn" id="prmAttBadge">0/0 Present</span>
                </div>
                <div class="modal-fields-stack" id="prmAttendanceList" style="padding-bottom: 0;"></div>
            </section>

            <!-- Learner Grades Sub-Card -->
            <section class="roster-subcard">
                <h3 class="roster-subcard-title">Learner Assessments &amp; Grades</h3>
                <div class="modal-fields-stack" id="prmGradesList" style="padding-bottom: 0;"></div>
            </section>

            <!-- Coordinator Review Action Sub-Card -->
            <section class="roster-subcard" style="margin-bottom: 0;">
                <h3 class="roster-subcard-title">Coordinator Verification</h3>
                <div class="roster-grid-2" style="margin-bottom: 0;">
                    <div class="roster-field" style="margin-bottom: 0;">
                        <label for="prmReviewStatusSelect">Review Decision</label>
                        <select id="prmReviewStatusSelect">
                            <option value="Finished">Finished (For Review)</option>
                            <option value="Pending">Pending</option>
                            <option value="Verified">Verified</option>
                            <option value="For Revision">For Revision</option>
                        </select>
                    </div>
                    <div class="roster-field" style="margin-bottom: 0;">
                        <label for="prmCoordinatorNotes">Coordinator Remarks</label>
                        <input type="text" id="prmCoordinatorNotes" placeholder="Optional feedback for teacher...">
                    </div>
                </div>
            </section>
        </div>

        <div class="dir-modal-footer" style="margin-top: 14px;">
            <div></div>
            <div class="modal-footer-right">
                <button type="button" class="btn-modal-close" id="cancelPrmBtn">Close</button>
                <button type="button" class="btn-modal-edit" id="savePrmReviewBtn">Save Review Status</button>
            </div>
        </div>
    </div>
</div>

<!-- ==================== PHOTO LIGHTBOX MODAL ==================== -->
<div class="photo-lightbox-backdrop" id="provPhotoLightbox" aria-hidden="true">
    <button type="button" class="photo-lightbox-close" id="closeProvLightboxBtn" aria-label="Close enlarged photo">&times;</button>
    <button type="button" class="photo-lightbox-nav prev" id="prevProvLightboxBtn" aria-label="Previous photo">&#8249;</button>
    <img id="provLightboxImg" class="photo-lightbox-img" src="" alt="Enlarged Session Photo">
    <button type="button" class="photo-lightbox-nav next" id="nextProvLightboxBtn" aria-label="Next photo">&#8250;</button>
    <div class="photo-lightbox-counter" id="provLightboxCounter"></div>
</div>

<?php include __DIR__ . '/includes/logout_modal.php'; ?>
<script src="assets/js/admin_reports.js?v=5"></script>

</body>
</html>