<?php
chdir(dirname(__DIR__));

session_start();

require_once 'dbconn.php';
require_once 'includes/functions.php';
require_once 'includes/flash.php';
require_once 'includes/ph_address.php';
require_once 'includes/validation.php';
require_once 'includes/enrollment_helpers.php';
require_once 'includes/registration_helpers.php';
require_once 'includes/school_info.php';
require_once 'classes/StudentFiles.php';

requireRole(['School Registrar']);

const CATEGORIES = [
    'Incoming'   => 'Incoming (new student)',
    'Transferee' => 'Transferee',
    'Returning'  => 'Returning (no record in this system yet)',
    'Balik-Aral' => 'Balik-Aral (no record in this system yet)',
];
const SIGNER_ROLES = ['Parent', 'Guardian', 'Student'];
const PRIMARY_CONTACTS = ['Father', 'Mother', 'Guardian'];
const FAMILY_PEOPLE = [
    'Father'   => ['father_first_name', 'father_middle_name', 'father_last_name', 'father_contact_number'],
    'Mother'   => ['mother_maiden_first_name', 'mother_maiden_middle_name', 'mother_maiden_last_name', 'mother_contact_number'],
    'Guardian' => ['guardian_first_name', 'guardian_middle_name', 'guardian_last_name', 'guardian_contact_number'],
];
const FORM_FIELDS = [
    'psa_birth_certificate_no', 'first_name', 'middle_name', 'last_name', 'extension_name', 'birth_date', 'sex',
    'place_of_birth', 'religion', 'mother_tongue', 'is_ip_member', 'is_4ps_beneficiary', 'student_email', 'student_contact_number',
    'father_first_name', 'father_middle_name', 'father_last_name', 'father_contact_number',
    'mother_maiden_first_name', 'mother_maiden_middle_name', 'mother_maiden_last_name', 'mother_contact_number',
    'guardian_first_name', 'guardian_middle_name', 'guardian_last_name', 'guardian_contact_number', 'guardian_relationship',
    'parent_email', 'medical_conditions', 'current_medications', 'special_medical_concerns',
    'emergency_contact_name', 'emergency_contact_relationship', 'emergency_contact_number',
    'previous_school', 'last_grade_completed', 'last_school_year_attended',
];
const LAST_GRADES = ['Grade 6', 'Grade 7', 'Grade 8', 'Grade 9', 'Grade 10', 'Grade 11', 'Grade 12'];
const RETURNING_CATEGORIES = ['Returning', 'Balik-Aral'];
const MODALITIES = ['Blended / Combination', 'Educational Television', 'Homeschooling', 'Modular - Digital', 'Modular - Print', 'Online', 'Radio-Based'];

$schoolName = schoolInfo()['name'];
$startYear = (int)date('Y') - ((int)date('n') < 6 ? 1 : 0);
$schoolYearOptions = [];
for ($y = $startYear; $y >= $startYear - 15; $y--) {
    $schoolYearOptions[] = $y . '-' . ($y + 1);
}

$maxUploadBytes = 5 * 1024 * 1024;
$allowedMimes = ['image/jpeg', 'image/png', 'application/pdf'];

function isRequiredDocument(string $type): bool
{
    return preg_match('/sf\s*-?\s*9|report\s*card|form\s*138|birth\s*cert|psa/i', $type) === 1;
}

function formValue(string $name): string
{
    return is_string($_POST[$name] ?? null) ? trim($_POST[$name]) : '';
}

function isChecked(string $name, bool $default = false): bool
{
    return $_SERVER['REQUEST_METHOD'] === 'POST' ? formValue($name) === '1' : $default;
}

$files = new StudentFiles($pdo);
$documentTypes = $files->types();
$error = '';

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    verifyCsrf();

    try {
        $lrn = formValue('student_lrn');
        if (!validLrnNumber($lrn)) {
            throw new InvalidArgumentException('The LRN must be exactly 12 digits.');
        }
        $category = formValue('enrollment_category');
        if (!array_key_exists($category, CATEGORIES)) {
            throw new InvalidArgumentException('Choose the enrollment category.');
        }

        $data = [];
        foreach (FORM_FIELDS as $field) {
            $data[$field] = formValue($field);
            if (mb_strlen($data[$field]) > 150) {
                throw new InvalidArgumentException('One of the answers is too long.');
            }
        }
        foreach (['first_name', 'last_name', 'birth_date'] as $field) {
            if ($data[$field] === '') {
                throw new InvalidArgumentException('Enter the learner\'s first name, last name and birth date.');
            }
        }
        $birth = DateTimeImmutable::createFromFormat('!Y-m-d', $data['birth_date']);
        if (!$birth || $birth->format('Y-m-d') !== $data['birth_date'] || $birth > new DateTimeImmutable('today')) {
            throw new InvalidArgumentException('Enter a valid birth date.');
        }
        if (!in_array($data['sex'], ['Male', 'Female'], true)) {
            throw new InvalidArgumentException('Choose the learner\'s sex.');
        }

        if (isChecked('last_school_eltnhs', in_array($category, RETURNING_CATEGORIES, true))) {
            $data['previous_school'] = $schoolName;
        }
        if ($data['last_grade_completed'] !== '' && !in_array($data['last_grade_completed'], LAST_GRADES, true)) {
            throw new InvalidArgumentException('Choose the last grade level completed from the list.');
        }
        if ($data['last_school_year_attended'] !== '' && !in_array($data['last_school_year_attended'], $schoolYearOptions, true)) {
            throw new InvalidArgumentException('Choose the last school year attended from the list.');
        }

        $data = validatePersonalFields($data);

        foreach (studentAddressColumns($_POST) as $column => $value) {
            $data[$column] = $value === null ? '' : (string)$value;
        }

        $hasGuardian = isChecked('has_guardian');
        if (!$hasGuardian) {
            foreach ([...FAMILY_PEOPLE['Guardian'], 'guardian_relationship'] as $field) {
                $data[$field] = '';
            }
        }

        $primary = formValue('primary_contact');
        if (!in_array($primary, PRIMARY_CONTACTS, true) || ($primary === 'Guardian' && !$hasGuardian)) {
            throw new InvalidArgumentException('Choose the primary contact person: the father, the mother, or the guardian entered.');
        }
        $person = FAMILY_PEOPLE[$primary];
        if ($data[$person[0]] === '' || $data[$person[2]] === '' || $data[$person[3]] === '') {
            throw new InvalidArgumentException('Enter the first name, last name and contact number of the ' . strtolower($primary) . ', who is the primary contact.');
        }
        if ($primary === 'Guardian' && $data['guardian_relationship'] === '') {
            throw new InvalidArgumentException('Enter the guardian\'s relationship to the learner.');
        }

        $data['primary_contact'] = $primary;
        $data['parent_name'] = implode(' ', array_filter([$data[$person[0]], $data[$person[1]], $data[$person[2]]]));
        $data['parent_relationship'] = $primary === 'Guardian' ? $data['guardian_relationship'] : $primary;
        $data['parent_contact'] = $data[$person[3]];

        if (isChecked('emergency_same_as_primary', true)) {
            $data['emergency_contact_name'] = $data['parent_name'];
            $data['emergency_contact_relationship'] = $data['parent_relationship'];
            $data['emergency_contact_number'] = $data['parent_contact'];
        } elseif ($data['emergency_contact_name'] === '' || $data['emergency_contact_number'] === '') {
            throw new InvalidArgumentException('Enter the emergency contact name and contact number.');
        }

        if (empty($_POST['privacy_consent'])) {
            throw new InvalidArgumentException('The parent or guardian must read and agree to the Data Privacy Consent.');
        }
        if (formValue('privacy_consent_signed_by') === '' || !in_array(formValue('privacy_consent_signer_role'), SIGNER_ROLES, true)) {
            throw new InvalidArgumentException('Enter the name of the person signing the Data Privacy Consent and whether they sign as parent, guardian or student.');
        }
        if (empty($_POST['certify'])) {
            throw new InvalidArgumentException('Confirm the certification that the information is true and correct.');
        }

        $data['distance_learning'] = array_values(array_intersect(MODALITIES, (array)($_POST['distance_learning'] ?? [])));
        $data['certified'] = 1;
        $data['privacy_consent'] = 1;
        $data['privacy_consent_signed_by'] = formValue('privacy_consent_signed_by');
        $data['privacy_consent_signer_role'] = formValue('privacy_consent_signer_role');
        $data['privacy_consent_signed_at'] = date('Y-m-d H:i:s');
        $data['guidance_interview_required'] = guidanceStatusFor($category) === 'Pending' ? 1 : 0;

        $uploads = [];
        $finfo = new finfo(FILEINFO_MIME_TYPE);
        foreach ($documentTypes as $i => $type) {
            $uploadError = $_FILES['docs']['error'][$i] ?? UPLOAD_ERR_NO_FILE;
            if ($uploadError === UPLOAD_ERR_NO_FILE) {
                if (isRequiredDocument($type)) {
                    throw new InvalidArgumentException('Upload the ' . $type . '. It is required for registration.');
                }
                continue;
            }
            if ($uploadError !== UPLOAD_ERR_OK) {
                throw new InvalidArgumentException('The ' . $type . ' could not be uploaded. Please try again.');
            }
            if ($_FILES['docs']['size'][$i] > $maxUploadBytes) {
                throw new InvalidArgumentException('The ' . $type . ' is larger than 5 MB.');
            }
            if (!in_array($finfo->file($_FILES['docs']['tmp_name'][$i]), $allowedMimes, true)) {
                throw new InvalidArgumentException('The ' . $type . ' must be a JPG, PNG or PDF file.');
            }
            $file = [];
            foreach (['name', 'tmp_name', 'size', 'error', 'type'] as $key) {
                $file[$key] = $_FILES['docs'][$key][$i];
            }
            $uploads[$type] = $file;
        }

        $pdo->beginTransaction();

        $q = $pdo->prepare('SELECT COUNT(*) FROM students WHERE student_lrn = ? FOR UPDATE');
        $q->execute([$lrn]);
        if ((int)$q->fetchColumn() > 0) {
            throw new InvalidArgumentException('This LRN already has a student record. Use Returning Learners or Grade Level Assignment instead.');
        }
        $q = $pdo->prepare("SELECT COUNT(*) FROM student_registration_applications WHERE student_lrn = ? AND application_status = 'For Verification'");
        $q->execute([$lrn]);
        if ((int)$q->fetchColumn() > 0) {
            throw new InvalidArgumentException('An online registration for this LRN is waiting in Online Registrations. Review it there instead.');
        }

        $pdo->prepare(
            "INSERT INTO student_registration_applications (student_lrn, enrollment_category, application_data, application_status, reviewed_by, reviewed_at)
             VALUES (?, ?, ?, 'Approved', ?, NOW())"
        )->execute([$lrn, $category, json_encode($data, JSON_UNESCAPED_UNICODE), $_SESSION['user_id']]);

        $values = studentValuesFrom($data);
        $columns = array_merge(['student_lrn'], array_keys($values));
        $pdo->prepare(
            'INSERT INTO students (' . implode(', ', $columns) . ') VALUES (' . implode(', ', array_fill(0, count($columns), '?')) . ')'
        )->execute(array_merge([$lrn], array_values($values)));

        foreach ($uploads as $type => $file) {
            $files->save_file($lrn, $type, $file);
        }
        $pdo->commit();

        flashRedirect('../shared/modules.php?module=enrollments', 'success',
            $data['last_name'] . ', ' . $data['first_name'] . ' was registered. Assign the grade level below.');
    } catch (Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if ($e instanceof PDOException) {
            error_log('Student registration: ' . $e->getMessage());
        }
        $error = $e instanceof PDOException ? 'Unable to save the registration. Please try again.' : $e->getMessage();
    }
}

$pendingOnline = (int)$pdo->query("SELECT COUNT(*) FROM student_registration_applications WHERE application_status = 'For Verification'")->fetchColumn();
$chosenModalities = (array)($_POST['distance_learning'] ?? []);
$personLabels = [
    'Father'   => ['First Name', 'Middle Name', 'Last Name', 'Contact Number'],
    'Mother'   => ['First Name', 'Middle Name', 'Maiden Last Name', 'Contact Number'],
    'Guardian' => ['First Name', 'Middle Name', 'Last Name', 'Contact Number'],
];

require 'includes/header.php';
?>

<div class="page-heading">
    <div>
        <h1>Student Registration</h1>
    </div>
    <?php if ($pendingOnline): ?>
        <a class="btn btn-outline-primary" href="registration_review.php">Online Registrations (<?= $pendingOnline ?>)</a>
    <?php endif; ?>
</div>

<?php if ($error): ?>
    <div class="alert alert-danger"><?= e($error) ?></div>
<?php endif; ?>

<form method="post" enctype="multipart/form-data" class="card p-4">
    <input type="hidden" name="csrf_token" value="<?= e(csrfToken()) ?>">

    <h5>Enrollment Information</h5>
    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label" for="student_lrn">LRN</label>
            <input class="form-control" id="student_lrn" name="student_lrn" value="<?= e(formValue('student_lrn')) ?>" required>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="enrollment_category">Enrollment Category</label>
            <select class="form-select" id="enrollment_category" name="enrollment_category" required>
                <option value="">Select</option>
                <?php foreach (CATEGORIES as $value => $label): ?>
                    <option value="<?= e($value) ?>" <?= formValue('enrollment_category') === $value ? 'selected' : '' ?>><?= e($label) ?></option>
                <?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="psa_birth_certificate_no">PSA Birth Reference No. (BReN)</label>
            <input class="form-control" id="psa_birth_certificate_no" name="psa_birth_certificate_no" value="<?= e(formValue('psa_birth_certificate_no')) ?>">
        </div>
    </div>

    <h5 class="mt-4">Learner Information</h5>
    <div class="row g-3">
        <?php
        $inputs = [
            'first_name' => ['First Name', 'text', true], 'middle_name' => ['Middle Name', 'text', false],
            'last_name' => ['Last Name', 'text', true], 'extension_name' => ['Suffix', 'text', false],
            'birth_date' => ['Birth Date', 'date', true], 'place_of_birth' => ['Place of Birth', 'text', false],
            'religion' => ['Religion', 'text', false], 'mother_tongue' => ['Mother Tongue', 'text', false],
            'student_email' => ['Learner Email', 'email', false], 'student_contact_number' => ['Learner Contact Number', 'tel', false],
        ];
        ?>
        <?php foreach ($inputs as $name => [$label, $type, $required]): ?>
            <div class="col-md-4">
                <label class="form-label" for="<?= $name ?>"><?= e($label) ?></label>
                <input class="form-control" type="<?= $type ?>" id="<?= $name ?>" name="<?= $name ?>" maxlength="60"
                       value="<?= e(formValue($name)) ?>" <?= $type === 'date' ? 'max="' . date('Y-m-d') . '"' : '' ?> <?= $required ? 'required' : '' ?>>
            </div>
        <?php endforeach; ?>
        <div class="col-md-4">
            <label class="form-label" for="sex">Sex</label>
            <select class="form-select" id="sex" name="sex" required>
                <option value="">Select</option>
                <?php foreach (['Male', 'Female'] as $sex): ?><option <?= formValue('sex') === $sex ? 'selected' : '' ?>><?= $sex ?></option><?php endforeach; ?>
            </select>
        </div>
        <?php foreach (['is_ip_member' => 'IP Member', 'is_4ps_beneficiary' => '4Ps Beneficiary'] as $name => $label): ?>
            <div class="col-md-4">
                <label class="form-label" for="<?= $name ?>"><?= $label ?></label>
                <select class="form-select" id="<?= $name ?>" name="<?= $name ?>">
                    <option value="">No</option>
                    <option value="1" <?= formValue($name) === '1' ? 'selected' : '' ?>>Yes</option>
                </select>
            </div>
        <?php endforeach; ?>
    </div>

    <?php renderStudentAddresses($_SERVER['REQUEST_METHOD'] === 'POST' ? $_POST : []); ?>

    <h5 class="mt-4">Parents and Guardian</h5>
    <?php foreach (['Father', 'Mother'] as $role): ?>
        <h6 class="mt-3"><?= $role === 'Mother' ? "Mother's Maiden Name" : "Father's Name" ?></h6>
        <div class="row g-3">
            <?php foreach (FAMILY_PEOPLE[$role] as $i => $field): ?>
                <div class="col-md-3">
                    <label class="form-label" for="<?= $field ?>"><?= e($personLabels[$role][$i]) ?></label>
                    <input class="form-control" id="<?= $field ?>" name="<?= $field ?>" <?= $i === 3 ? 'type="tel"' : 'maxlength="60"' ?> value="<?= e(formValue($field)) ?>">
                </div>
            <?php endforeach; ?>
        </div>
    <?php endforeach; ?>

    <div class="form-check mt-3">
        <input type="hidden" name="has_guardian" value="0">
        <input class="form-check-input" type="checkbox" id="has_guardian" name="has_guardian" value="1" <?= isChecked('has_guardian') ? 'checked' : '' ?>>
        <label class="form-check-label" for="has_guardian">Lives with a guardian who is not a parent</label>
    </div>
    <div class="row g-3 mt-0" data-show-when="has_guardian">
        <?php foreach (FAMILY_PEOPLE['Guardian'] as $i => $field): ?>
            <div class="col-md-3">
                <label class="form-label" for="<?= $field ?>">Guardian <?= e($personLabels['Guardian'][$i]) ?></label>
                <input class="form-control" id="<?= $field ?>" name="<?= $field ?>" <?= $i === 3 ? 'type="tel"' : 'maxlength="60"' ?> value="<?= e(formValue($field)) ?>">
            </div>
        <?php endforeach; ?>
        <div class="col-md-3">
            <label class="form-label" for="guardian_relationship">Relationship to Learner</label>
            <input class="form-control" id="guardian_relationship" name="guardian_relationship" maxlength="60" value="<?= e(formValue('guardian_relationship')) ?>">
        </div>
    </div>

    <div class="row g-3 mt-1">
        <div class="col-md-4">
            <label class="form-label" for="primary_contact">Primary Contact Person</label>
            <select class="form-select" id="primary_contact" name="primary_contact" required>
                <option value="">Select</option>
                <?php foreach (PRIMARY_CONTACTS as $contact): ?><option <?= formValue('primary_contact') === $contact ? 'selected' : '' ?>><?= e($contact) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="parent_email">Parent / Guardian Email</label>
            <input class="form-control" type="email" id="parent_email" name="parent_email" value="<?= e(formValue('parent_email')) ?>">
        </div>
    </div>

    <h5 class="mt-4">Health and Emergency Information</h5>
    <div class="row g-3">
        <?php foreach (['medical_conditions' => 'Medical Conditions', 'current_medications' => 'Current Medications', 'special_medical_concerns' => 'Special Medical Concerns'] as $name => $label): ?>
            <div class="col-md-4">
                <label class="form-label" for="<?= $name ?>"><?= e($label) ?></label>
                <input class="form-control" id="<?= $name ?>" name="<?= $name ?>" maxlength="150" value="<?= e(formValue($name)) ?>">
            </div>
        <?php endforeach; ?>
    </div>
    <div class="form-check mt-3">
        <input type="hidden" name="emergency_same_as_primary" value="0">
        <input class="form-check-input" type="checkbox" id="emergency_same_as_primary" name="emergency_same_as_primary" value="1"
               data-same-as="emergency-contact" <?= isChecked('emergency_same_as_primary', true) ? 'checked' : '' ?>>
        <label class="form-check-label" for="emergency_same_as_primary">Emergency contact is the primary contact</label>
    </div>
    <div class="row g-3 mt-0" id="emergency-contact">
        <div class="col-md-4">
            <label class="form-label" for="emergency_contact_name">Emergency Contact Name</label>
            <input class="form-control" id="emergency_contact_name" name="emergency_contact_name" maxlength="120" value="<?= e(formValue('emergency_contact_name')) ?>" required>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="emergency_contact_relationship">Relationship</label>
            <input class="form-control" id="emergency_contact_relationship" name="emergency_contact_relationship" maxlength="60" value="<?= e(formValue('emergency_contact_relationship')) ?>">
        </div>
        <div class="col-md-4">
            <label class="form-label" for="emergency_contact_number">Contact Number</label>
            <input class="form-control" type="tel" id="emergency_contact_number" name="emergency_contact_number" value="<?= e(formValue('emergency_contact_number')) ?>" required>
        </div>
    </div>

    <h5 class="mt-4">Previous School</h5>
    <?php $lastAtEltnhs = isChecked('last_school_eltnhs', in_array(formValue('enrollment_category'), RETURNING_CATEGORIES, true)); ?>
    <div class="form-check mb-2">
        <input type="hidden" name="last_school_eltnhs" value="0">
        <input class="form-check-input" type="checkbox" id="last_school_eltnhs" name="last_school_eltnhs" value="1" <?= $lastAtEltnhs ? 'checked' : '' ?>>
        <label class="form-check-label" for="last_school_eltnhs">Last attended <?= e($schoolName) ?></label>
    </div>
    <div class="row g-3">
        <div class="col-md-4">
            <label class="form-label" for="previous_school">School Name</label>
            <input class="form-control" id="previous_school" name="previous_school" maxlength="120"
                   value="<?= e($lastAtEltnhs ? $schoolName : formValue('previous_school')) ?>" <?= $lastAtEltnhs ? 'readonly' : '' ?>>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="last_grade_completed">Last Grade Level Completed</label>
            <select class="form-select" id="last_grade_completed" name="last_grade_completed">
                <option value="">Select</option>
                <?php foreach (LAST_GRADES as $g): ?><option <?= formValue('last_grade_completed') === $g ? 'selected' : '' ?>><?= e($g) ?></option><?php endforeach; ?>
            </select>
        </div>
        <div class="col-md-4">
            <label class="form-label" for="last_school_year_attended">Last School Year Attended</label>
            <select class="form-select" id="last_school_year_attended" name="last_school_year_attended">
                <option value="">Select</option>
                <?php foreach ($schoolYearOptions as $sy): ?><option <?= formValue('last_school_year_attended') === $sy ? 'selected' : '' ?>><?= e($sy) ?></option><?php endforeach; ?>
            </select>
        </div>
    </div>

    <h5 class="mt-4">Preferred Distance Learning Modalities</h5>
    <div class="row">
        <?php foreach (MODALITIES as $i => $modality): ?>
            <div class="col-md-3 mb-2 form-check ms-3">
                <input class="form-check-input" type="checkbox" id="modality-<?= $i ?>" name="distance_learning[]" value="<?= e($modality) ?>" <?= in_array($modality, $chosenModalities, true) ? 'checked' : '' ?>>
                <label class="form-check-label" for="modality-<?= $i ?>"><?= e($modality) ?></label>
            </div>
        <?php endforeach; ?>
    </div>

    <h5 class="mt-4">Enrollment Documents <span class="text-muted fw-normal small">(JPG, PNG or PDF, up to 5 MB each)</span></h5>
    <?php if ($error): ?><p class="small text-danger mb-2">Choose the files again before saving.</p><?php endif; ?>
    <div class="row g-3">
        <?php foreach ($documentTypes as $i => $doc): ?>
            <?php $isRequired = isRequiredDocument($doc); ?>
            <div class="col-md-6">
                <label class="form-label" for="doc_<?= (int)$i ?>"><?= e($doc) ?></label>
                <input class="form-control" id="doc_<?= (int)$i ?>" type="file" name="docs[]" accept=".jpg,.jpeg,.png,.pdf" <?= $isRequired ? 'required' : '' ?>>
            </div>
        <?php endforeach; ?>
    </div>

    <h5 class="mt-4">Data Privacy Consent</h5>
    <div class="border rounded p-3 mb-3 small" style="max-height: 260px; overflow-y: auto; background: #f8fafc;">
        <p>
            In compliance with the Data Privacy Act of 2012 (Republic Act No. 10173) and its Implementing Rules and Regulations,
            Eastern La Trinidad National High School (ELTNHS) asks for your consent before collecting and processing the personal
            information in this form.
        </p>
        <p class="mb-1"><strong>What we collect.</strong></p>
        <p>
            The learner's personal details, address, family and guardian contacts, health and emergency information, previous
            school records, 4Ps and IP membership, and the documents submitted.
        </p>
        <p class="mb-1"><strong>Why we collect it.</strong></p>
        <p>
            To process registration and enrollment, create or update the learner's profile in the DepEd Learner Information System,
            keep school records, contact the family, give guidance and health services, and prepare reports required by DepEd.
        </p>
        <p class="mb-1"><strong>Who can see it.</strong></p>
        <p>
            Only authorized school personnel, such as the Registrar, advisers, guidance counselors and clinic personnel, as their
            work requires, and DepEd or other government offices when the law requires it. The school will not sell or share this
            information for any other purpose.
        </p>
        <p class="mb-1"><strong>How we protect and keep it.</strong></p>
        <p>
            Records are stored in the school's information system with access controls and are kept only as long as DepEd
            record-keeping rules require.
        </p>
        <p class="mb-1"><strong>Your rights.</strong></p>
        <p class="mb-0">
            You may ask to see, correct, or update the learner's information, and ask questions or raise concerns about how it is
            handled, by contacting the School Registrar.
        </p>
    </div>
    <div class="form-check mb-3">
        <input class="form-check-input" type="checkbox" name="privacy_consent" value="1" id="privacy_consent" <?= !empty($_POST['privacy_consent']) ? 'checked' : '' ?> required>
        <label class="form-check-label" for="privacy_consent">
            I have read and understood the Data Privacy Consent above, and I agree to the collection and processing of the learner's
            personal information for these purposes.
        </label>
    </div>
    <div class="row g-3">
        <div class="col-md-6">
            <label class="form-label" for="privacy_consent_signed_by">Signature (full name of the person signing)</label>
            <input class="form-control" id="privacy_consent_signed_by" name="privacy_consent_signed_by" maxlength="120" value="<?= e(formValue('privacy_consent_signed_by')) ?>" required>
        </div>
        <div class="col-md-6">
            <label class="form-label" for="privacy_consent_signer_role">Signed as</label>
            <select class="form-select" id="privacy_consent_signer_role" name="privacy_consent_signer_role" required>
                <option value="">Select</option>
                <?php foreach (SIGNER_ROLES as $signerRole): ?><option <?= formValue('privacy_consent_signer_role') === $signerRole ? 'selected' : '' ?>><?= e($signerRole) ?></option><?php endforeach; ?>
            </select>
        </div>
    </div>

    <div class="form-check mt-3">
        <input class="form-check-input" type="checkbox" name="certify" value="1" id="certify" <?= !empty($_POST['certify']) ? 'checked' : '' ?> required>
        <label class="form-check-label" for="certify">
            I certify that the information given is true and correct to the best of my knowledge, and I allow DepEd to use the
            learner's details to create or update their learner profile in the Learner Information System.
        </label>
    </div>

    <div class="mt-4">
        <button class="btn btn-primary" type="submit">Register Learner</button>
    </div>
</form>

<script>
(function () {
    var category = document.getElementById('enrollment_category');
    var sameSchool = document.getElementById('last_school_eltnhs');
    var school = document.getElementById('previous_school');
    var schoolName = <?= json_encode($schoolName) ?>;
    var returning = <?= json_encode(RETURNING_CATEGORIES) ?>;

    function applySchool() {
        if (sameSchool.checked) {
            school.value = schoolName;
            school.readOnly = true;
        } else {
            if (school.value === schoolName) {
                school.value = '';
            }
            school.readOnly = false;
        }
    }

    category.addEventListener('change', function () {
        sameSchool.checked = returning.indexOf(category.value) !== -1;
        applySchool();
    });
    sameSchool.addEventListener('change', applySchool);
})();
</script>
<script src="../assets/ph-address.js"></script>
<?php require 'includes/footer.php'; ?>
