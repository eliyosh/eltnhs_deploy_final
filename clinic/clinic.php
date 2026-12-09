<?php
chdir(dirname(__DIR__));

session_start();

require_once 'dbconn.php';
require_once 'includes/functions.php';
require_once 'includes/flash.php';
require_once 'includes/print_view.php';
require_once 'includes/notify.php';

requireRole(['Clinic Personnel']);

const DISPOSITIONS = ['Stayed in Clinic', 'Returned to Class', 'Sent Home'];

$day = (string)($_GET['date'] ?? date('Y-m-d'));
$dayDate = DateTimeImmutable::createFromFormat('!Y-m-d', $day);
if (!$dayDate || $dayDate->format('Y-m-d') !== $day) {
    $day = date('Y-m-d');
}
$search = trim((string)($_GET['q'] ?? ''));

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    try {
        $lrn = trim((string)($_POST['learner'] ?? ''));
        $reason = trim((string)($_POST['reason'] ?? ''));
        $medicine = trim((string)($_POST['medicine'] ?? ''));
        $disposition = (string)($_POST['disposition'] ?? '');
        $visitTime = (string)($_POST['visit_date'] ?? '');

        if (!preg_match('/^\d{12}$/', $lrn)) {
            throw new RuntimeException('Choose a learner from the list or type a 12-digit LRN.');
        }
        if ($reason === '' || mb_strlen($reason) > 255 || mb_strlen($medicine) > 255) {
            throw new RuntimeException('Enter the reason for the visit (up to 255 characters).');
        }
        if (!in_array($disposition, DISPOSITIONS, true)) {
            throw new RuntimeException('Choose what happened after the visit.');
        }
        $visitAt = DateTimeImmutable::createFromFormat('Y-m-d\TH:i', $visitTime);
        if (!$visitAt || $visitAt > new DateTimeImmutable('+5 minutes')) {
            throw new RuntimeException('Enter a valid visit date and time that is not in the future.');
        }

        $q = $pdo->prepare(
            "SELECT s.student_lrn, s.first_name, s.last_name, cs.section_id, cs.section_name, cs.grade_level, t.user_id AS adviser_user_id
             FROM students s
             LEFT JOIN enrollments e ON e.student_lrn = s.student_lrn
                  AND e.school_year_id = (SELECT school_year_id FROM school_years WHERE year_status = 'Current' LIMIT 1)
                  AND e.enrollment_status NOT IN ('Rejected', 'Withdrawn')
             LEFT JOIN class_sections cs ON cs.section_id = e.section_id
             LEFT JOIN teachers t ON t.teacher_id = cs.adviser_teacher_id
             WHERE s.student_lrn = ? LIMIT 1"
        );
        $q->execute([$lrn]);
        $student = $q->fetch(PDO::FETCH_ASSOC);
        if (!$student) {
            throw new RuntimeException('No learner has that LRN.');
        }

        $pdo->beginTransaction();
        $pdo->prepare(
            'INSERT INTO clinic_visits (student_lrn, visit_date, reason, medicine, disposition, recorded_by) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$lrn, $visitAt->format('Y-m-d H:i:s'), $reason, $medicine !== '' ? $medicine : null, $disposition, $_SESSION['user_id']]);

        $name = $student['last_name'] . ', ' . $student['first_name'];
        if ($disposition === 'Sent Home' && $student['adviser_user_id']) {
            notifyUsers($pdo, [(int)$student['adviser_user_id']], 'Learner sent home from the clinic',
                $name . ' (' . $student['grade_level'] . ' · ' . $student['section_name'] . ') was sent home on '
                . $visitAt->format('M j, g:i A') . '. Reason: ' . $reason . '.',
                '../advisers/advisory_class.php');
        }
        $pdo->commit();

        flashRedirect('clinic.php?date=' . $visitAt->format('Y-m-d'), 'success',
            'Visit of ' . $name . ' recorded.' . ($disposition === 'Sent Home' && $student['adviser_user_id'] ? ' The adviser was notified.' : ''));
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException) {
            error_log('Clinic visit: ' . $e->getMessage());
        }
        flashRedirect('clinic.php?date=' . $day, 'danger', $e instanceof PDOException ? 'Unable to save the visit. Please try again.' : $e->getMessage());
    }
}

$learners = $pdo->query(
    "SELECT s.student_lrn, s.first_name, s.last_name, e.grade_level, cs.section_name
     FROM enrollments e
     JOIN students s ON s.student_lrn = e.student_lrn
     JOIN school_years sy ON sy.school_year_id = e.school_year_id AND sy.year_status = 'Current'
     LEFT JOIN class_sections cs ON cs.section_id = e.section_id
     WHERE e.enrollment_status IN ('Temporarily Enrolled', 'Officially Enrolled')
     ORDER BY s.last_name, s.first_name"
)->fetchAll(PDO::FETCH_ASSOC);

$sql = "SELECT v.*, s.first_name, s.last_name, s.emergency_contact_name, s.emergency_contact_number,
               COALESCE(CONCAT_WS(' ', sp.first_name, sp.last_name), u.username) AS recorder,
               (SELECT CONCAT(e.grade_level, ' · ', COALESCE(cs.section_name, 'No section'))
                FROM enrollments e JOIN school_years sy ON sy.school_year_id = e.school_year_id
                LEFT JOIN class_sections cs ON cs.section_id = e.section_id
                WHERE e.student_lrn = v.student_lrn ORDER BY sy.school_year_name DESC, e.enrollment_id DESC LIMIT 1) AS placement
        FROM clinic_visits v
        JOIN students s ON s.student_lrn = v.student_lrn
        LEFT JOIN users u ON u.user_id = v.recorded_by
        LEFT JOIN staff_profiles sp ON sp.user_id = v.recorded_by
        WHERE 1 = 1";
$params = [];
if ($search !== '') {
    $sql .= " AND (s.student_lrn LIKE ? OR CONCAT_WS(' ', s.first_name, s.last_name) LIKE ? OR CONCAT_WS(' ', s.last_name, s.first_name) LIKE ?)";
    array_push($params, ...array_fill(0, 3, '%' . $search . '%'));
} else {
    $sql .= ' AND DATE(v.visit_date) = ?';
    $params[] = $day;
}
$q = $pdo->prepare($sql . ' ORDER BY v.visit_date DESC LIMIT 200');
$q->execute($params);
$visits = $q->fetchAll(PDO::FETCH_ASSOC);
$counts = array_count_values(array_column($visits, 'disposition'));
$badges = ['Stayed in Clinic' => 'info', 'Returned to Class' => 'success', 'Sent Home' => 'warning'];

require 'includes/header.php';
?>

<div class="page-heading">
    <div>
        <h1>Clinic Visits</h1>
    </div>
</div>

<form method="post" class="card p-3 mb-3 no-print">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
    <h5>Record a Visit</h5>
    <div class="row g-2 align-items-end">
        <div class="col-md-3">
            <label class="form-label" for="learner">Learner</label>
            <input class="form-control" id="learner" name="learner" list="learner-list" placeholder="Type a name or LRN" autocomplete="off" required>
            <datalist id="learner-list">
                <?php foreach ($learners as $l): ?>
                    <option value="<?= e($l['student_lrn']) ?>"><?= e($l['last_name'] . ', ' . $l['first_name'] . ' · ' . $l['grade_level'] . ($l['section_name'] ? ' ' . $l['section_name'] : '')) ?></option>
                <?php endforeach; ?>
            </datalist>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="visit_date">Date and Time</label>
            <input class="form-control" type="datetime-local" id="visit_date" name="visit_date" value="<?= e(date('Y-m-d\TH:i')) ?>" max="<?= e(date('Y-m-d\T23:59')) ?>" required>
        </div>
        <div class="col-md-3">
            <label class="form-label" for="reason">Reason</label>
            <input class="form-control" id="reason" name="reason" maxlength="255" required>
        </div>
        <div class="col-md-2">
            <label class="form-label" for="medicine">Medicine / Care Given</label>
            <input class="form-control" id="medicine" name="medicine" maxlength="255">
        </div>
        <div class="col-md-2">
            <label class="form-label" for="disposition">Outcome</label>
            <select class="form-select" id="disposition" name="disposition" required>
                <option value="">Select</option>
                <?php foreach (DISPOSITIONS as $d): ?><option><?= e($d) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-12"><button class="btn btn-primary">Save Visit</button></div>
    </div>
</form>

<div class="card p-3">
    <div class="d-flex justify-content-between align-items-end flex-wrap gap-2 mb-3 no-print">
        <form method="get" class="d-flex gap-2 flex-wrap align-items-end">
            <div>
                <label class="form-label" for="date">Date</label>
                <input class="form-control" type="date" id="date" name="date" value="<?= e($day) ?>" max="<?= e(date('Y-m-d')) ?>" onchange="this.form.submit()">
            </div>
            <div>
                <label class="form-label" for="q">Learner</label>
                <input class="form-control" id="q" name="q" value="<?= e($search) ?>" placeholder="Name or LRN (all dates)" maxlength="100">
            </div>
            <button class="btn btn-outline-primary">Search</button>
            <?php if ($search !== ''): ?><a class="btn btn-outline-secondary" href="clinic.php?date=<?= e($day) ?>">Clear</a><?php endif; ?>
        </form>
        <?php printButton(); ?>
    </div>

    <h5 class="mb-1"><?= $search !== '' ? 'Visits of "' . e($search) . '"' : 'Visits on ' . e(date('F j, Y', strtotime($day))) ?></h5>
    <div class="d-flex flex-wrap gap-2 mb-2">
        <span class="badge text-bg-secondary"><?= count($visits) ?> visit(s)</span>
        <?php foreach ($badges as $label => $color): ?>
            <?php if (!empty($counts[$label])): ?><span class="badge text-bg-<?= $color ?>"><?= e($label) ?>: <?= (int)$counts[$label] ?></span><?php endif; ?>
        <?php endforeach; ?>
    </div>

    <?php if (!$visits): ?>
        <p class="text-muted mb-0">No clinic visits recorded.</p>
    <?php else: ?>
        <div class="table-responsive">
            <table class="table table-sm align-middle mb-0">
                <thead class="table-light">
                    <tr><th>Time</th><th>Learner</th><th>Reason</th><th>Medicine / Care</th><th>Outcome</th><th>Emergency Contact</th><th>Recorded by</th></tr>
                </thead>
                <tbody>
                    <?php foreach ($visits as $v): ?>
                        <tr>
                            <td class="text-nowrap"><?= e(date($search !== '' ? 'M j, Y g:i A' : 'g:i A', strtotime($v['visit_date']))) ?></td>
                            <td>
                                <?= e($v['last_name'] . ', ' . $v['first_name']) ?>
                                <div class="small text-muted"><?= e($v['student_lrn'] . ' · ' . ($v['placement'] ?? '—')) ?></div>
                            </td>
                            <td><?= e($v['reason']) ?></td>
                            <td><?= e($v['medicine'] ?? '—') ?></td>
                            <td><span class="badge text-bg-<?= $badges[$v['disposition']] ?? 'secondary' ?>"><?= e($v['disposition']) ?></span></td>
                            <td class="small"><?= e(trim(($v['emergency_contact_name'] ?? '') . ' ' . ($v['emergency_contact_number'] ?? '')) ?: '—') ?></td>
                            <td class="small"><?= e($v['recorder'] ?? '—') ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
    <?php endif; ?>
</div>

<?php require 'includes/footer.php'; ?>
