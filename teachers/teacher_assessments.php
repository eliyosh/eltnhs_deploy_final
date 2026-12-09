<?php
chdir(dirname(__DIR__));

session_start();

require_once 'dbconn.php';
require_once 'includes/functions.php';
require_once 'includes/flash.php';
require_once 'includes/print_view.php';

requireRole(['Subject Teacher', 'Teacher Adviser']);

const ASSESSMENT_RESULTS = ['Pending', 'Passed', 'Failed'];

$userId = (int)$_SESSION['user_id'];
$q = $pdo->prepare("SELECT teacher_id FROM teachers WHERE user_id = ? AND employment_status = 'Active'");
$q->execute([$userId]);
$teacherId = (int)$q->fetchColumn();

$assignments = [];
if ($teacherId) {
    $q = $pdo->prepare(
        "SELECT DISTINCT ss.section_subject_id, cs.section_id, cs.grade_level, cs.section_name, cs.school_year_id, s.subject_name,
                CASE WHEN s.subject_name REGEXP '^(english|filipino)' THEN 'Reading' ELSE 'Numeracy' END AS assessment_type
         FROM section_subjects ss
         JOIN subjects s ON s.subject_id = ss.subject_id
         JOIN class_sections cs ON cs.section_id = ss.section_id
         JOIN school_years sy ON sy.school_year_id = cs.school_year_id
         WHERE ss.teacher_id = ? AND sy.year_status = 'Current' AND s.subject_name REGEXP '^(english|filipino|math)'
         ORDER BY cs.grade_level + 0, cs.section_name, s.subject_name"
    );
    $q->execute([$teacherId]);
    $assignments = array_column($q->fetchAll(PDO::FETCH_ASSOC), null, 'section_subject_id');
}

$selectedId = (int)($_POST['assignment_id'] ?? $_GET['assignment_id'] ?? array_key_first($assignments) ?? 0);
$selected = $assignments[$selectedId] ?? null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();
    $back = 'teacher_assessments.php?assignment_id=' . $selectedId;

    try {
        if (!$selected) {
            throw new RuntimeException('Choose one of your classes.');
        }
        $results = (array)($_POST['result'] ?? []);
        $notes = (array)($_POST['notes'] ?? []);

        $pdo->beginTransaction();
        $valid = $pdo->prepare(
            "SELECT enrollment_id FROM enrollments
             WHERE section_id = ? AND school_year_id = ? AND enrollment_status NOT IN ('Rejected', 'Withdrawn')"
        );
        $valid->execute([$selected['section_id'], $selected['school_year_id']]);
        $allowed = array_map('intval', $valid->fetchAll(PDO::FETCH_COLUMN));

        $save = $pdo->prepare(
            'INSERT INTO learner_assessments (enrollment_id, assessment_type, assessment_status, assessed_by, notes)
             VALUES (?, ?, ?, ?, ?)
             ON DUPLICATE KEY UPDATE assessment_status = VALUES(assessment_status), assessed_by = VALUES(assessed_by),
                                     notes = VALUES(notes), assessed_at = CURRENT_TIMESTAMP'
        );
        $saved = 0;
        foreach ($results as $enrollmentId => $result) {
            $enrollmentId = (int)$enrollmentId;
            $note = trim((string)($notes[$enrollmentId] ?? ''));
            if (!in_array($enrollmentId, $allowed, true) || !in_array($result, ASSESSMENT_RESULTS, true)) {
                continue;
            }
            if (mb_strlen($note) > 500) {
                throw new RuntimeException('Keep each comment within 500 characters.');
            }
            $save->execute([$enrollmentId, $selected['assessment_type'], $result, $userId, $note !== '' ? $note : null]);
            $saved++;
        }
        $pdo->commit();

        flashRedirect($back, 'success', $selected['assessment_type'] . ' results saved for ' . $saved . ' learner(s).');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException) {
            error_log('Assessments: ' . $e->getMessage());
        }
        flashRedirect($back, 'danger', $e instanceof PDOException ? 'Unable to save the results. Check that alter_tables.sql was applied.' : $e->getMessage());
    }
}

$learners = [];
if ($selected) {
    $q = $pdo->prepare(
        "SELECT e.enrollment_id, e.student_lrn, st.first_name, st.last_name, st.sex, la.assessment_status, la.notes
         FROM enrollments e
         JOIN students st ON st.student_lrn = e.student_lrn
         LEFT JOIN learner_assessments la ON la.enrollment_id = e.enrollment_id AND la.assessment_type = ?
         WHERE e.section_id = ? AND e.school_year_id = ? AND e.enrollment_status NOT IN ('Rejected', 'Withdrawn')
         ORDER BY CASE WHEN st.sex = 'Male' THEN 0 ELSE 1 END, st.last_name, st.first_name"
    );
    $q->execute([$selected['assessment_type'], $selected['section_id'], $selected['school_year_id']]);
    $learners = $q->fetchAll(PDO::FETCH_ASSOC);
}
$tally = array_count_values(array_map(static fn($l) => $l['assessment_status'] ?? 'Pending', $learners));
$badge = ['Passed' => 'success', 'Failed' => 'danger', 'Pending' => 'warning'];
$printing = isPrintView();

require 'includes/header.php';
?>

<div class="page-heading">
    <div>
        <h1>Reading &amp; Numeracy</h1>
    </div>
    <?php if ($selected): ?><?php printButton(); ?><?php endif; ?>
</div>

<?php if (!$assignments): ?>
    <div class="alert alert-info">You have no English, Filipino or Mathematics class this school year.</div>
<?php else: ?>
    <form method="get" class="card p-3 mb-3 no-print">
        <label class="form-label" for="assignment_id">Class</label>
        <select class="form-select" id="assignment_id" name="assignment_id" onchange="this.form.submit()">
            <?php foreach ($assignments as $id => $a): ?>
                <option value="<?= (int)$id ?>" <?= $id === $selectedId ? 'selected' : '' ?>>
                    <?= e($a['grade_level'] . ' · ' . $a['section_name'] . ' · ' . $a['subject_name'] . ' — ' . $a['assessment_type']) ?>
                </option>
            <?php endforeach; ?>
        </select>
    </form>

    <?php if ($selected): ?>
        <?php if ($printing): ?><div class="card p-3"><?php else: ?><form method="post" class="card p-3"><?php endif; ?>
            <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">
            <input type="hidden" name="assignment_id" value="<?= (int)$selectedId ?>">

            <div class="d-flex justify-content-between align-items-center flex-wrap gap-2 mb-2">
                <h5 class="mb-0"><?= e($selected['assessment_type'] . ' · ' . $selected['grade_level'] . ' · ' . $selected['section_name']) ?></h5>
                <div class="d-flex gap-2">
                    <?php foreach ($badge as $label => $color): ?>
                        <span class="badge text-bg-<?= $color ?>"><?= e($label) ?>: <?= (int)($tally[$label] ?? 0) ?></span>
                    <?php endforeach; ?>
                </div>
            </div>

            <?php if (!$learners): ?>
                <p class="text-muted mb-0">No learners in this section yet.</p>
            <?php else: ?>
                <div class="table-responsive">
                    <table class="table table-sm align-middle">
                        <thead class="table-light">
                            <tr><th>Learner</th><th style="width: 160px;">Result</th><th>Comments</th></tr>
                        </thead>
                        <tbody>
                            <?php foreach ($learners as $l): $eid = (int)$l['enrollment_id']; $current = $l['assessment_status'] ?? 'Pending'; ?>
                                <tr>
                                    <td><?= e($l['last_name'] . ', ' . $l['first_name']) ?><div class="small text-muted"><?= e($l['student_lrn']) ?></div></td>
                                    <?php if ($printing): ?>
                                        <td><?= e($current) ?></td>
                                        <td><?= e((string)$l['notes']) ?></td>
                                    <?php else: ?>
                                        <td>
                                            <select class="form-select form-select-sm" name="result[<?= $eid ?>]" aria-label="Result for <?= e($l['first_name'] . ' ' . $l['last_name']) ?>">
                                                <?php foreach (ASSESSMENT_RESULTS as $r): ?><option <?= $current === $r ? 'selected' : '' ?>><?= e($r) ?></option><?php endforeach; ?>
                                            </select>
                                        </td>
                                        <td><input class="form-control form-control-sm" name="notes[<?= $eid ?>]" maxlength="500" value="<?= e((string)$l['notes']) ?>" aria-label="Comments"></td>
                                    <?php endif; ?>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
                <button class="btn btn-primary no-print">Save Results</button>
            <?php endif; ?>
        <?php if ($printing): ?></div><?php else: ?></form><?php endif; ?>
    <?php endif; ?>
<?php endif; ?>

<?php require 'includes/footer.php'; ?>
